<?php

namespace App\Services\Polos;

use App\Models\MlbImplementacao;
use App\Models\PoloAdsBonificacao;
use App\Models\PoloAdsStatus;
use App\Models\PoloAnunciosAtivos;
use App\Models\PolosPendenciaConta;
use App\Models\PolosPendenciaContaEvento;
use App\Support\CustId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * "Empresas fora da meta" — a lista do Modo TV, tela Faturamento (TKT-0044).
 *
 * Entra quem está "Em progresso" ou "Não" no Faturamento Polos do mês (as linhas vêm de
 * PolosController::linhasDaVisaoCompleta, então faturamento, meta e status nunca divergem da
 * tela). Ordem: maior % da meta primeiro — quem está mais perto de bater.
 *
 * Motivos (regras da Débora no ticket):
 *  - Sem vendas no mês: faturamento = 0.
 *  - Sem bônus de publicidade: nenhum crédito `manual-credits` (o Decola R$ 250,
 *    seller-startup-program, não conta). Bônus de R$ X parado: saldo manual-credits ≥ R$ 1.000.
 *  - Ads desligado / Sem campanha de Ads: `ads_campanha` do Faturamento Polos.
 *    Bônus e Ads são estado de AGORA: só no mês corrente (como na tela).
 *  - Conta não autorizada no sistema: OAuth do ML não conectado ou divergente (Onboarding Polos).
 *  - Central de promoções, reputação, risco de churn, cadastro: palavra-chave da anotação do
 *    problema da empresa (`problema_nota`, só com o problema marcado).
 *  - Seller com poucos produtos: menos de 10 anúncios ativos na última leitura do ML
 *    (`polos:anuncios-ativos`); sem leitura, o motivo não aparece.
 *
 * Linha do Analista de Conta: pendências abertas e concluídas nos últimos 15 dias (a mesma
 * janela da fila de revisão). Verde = o registro mais recente (comentário ou conclusão) de quem
 * não abriu a pendência; amarela = pendência aberta sem nenhum registro, com os dias desde que
 * foi aberta; sem pendência, sem linha.
 */
class ForaDaMetaPolos
{
    public const STATUS = ['Em progresso', 'Não'];

    public const BONUS_PARADO_MIN = 1000.0;

    public const POUCOS_ANUNCIOS = 10;

    private const DIAS_CONCLUIDAS = 15;

    private const TZ = 'America/Sao_Paulo';

    /** Palavra-chave (sem acento, minúscula) → motivo. Ordem = ordem das etiquetas. */
    private const PALAVRAS = [
        'central' => ['cp', 'Sem central de promoções'],
        'reputa'  => ['rep', 'Reputação baixa'],
        'churn'   => ['churn', 'Risco de churn'],
        'cadastr' => ['cad', 'Cadastro de produtos incompleto'],
    ];

    /**
     * @param  array<int, array<string,mixed>>  $linhas   linhas do Faturamento Polos do mês
     * @param  bool  $parcial  mês corrente (bônus e Ads só valem nele)
     * @return array{empresas: array<int, array<string,mixed>>, resumo: array<string,int>}
     */
    public function montar(array $linhas, bool $parcial, CarbonInterface $hoje): array
    {
        $hoje = CarbonImmutable::parse($hoje->toDateString(), self::TZ);

        $fora = array_values(array_filter($linhas, fn ($l) => in_array($l['status'] ?? null, self::STATUS, true)));
        usort($fora, fn ($a, $b) => ((float) ($b['pct'] ?? 0) <=> (float) ($a['pct'] ?? 0))
            ?: ((float) ($b['faturamento'] ?? 0) <=> (float) ($a['faturamento'] ?? 0))
            ?: strcmp((string) ($a['nome'] ?? ''), (string) ($b['nome'] ?? '')));

        $ids   = array_values(array_filter(array_map(fn ($l) => (int) ($l['mlb_empresa_id'] ?? 0), $fora)));
        $custs = array_values(array_filter(array_map(fn ($l) => CustId::normaliza((string) ($l['cust_id'] ?? '')), $fora)));

        $bonus    = $parcial ? PoloAdsBonificacao::frescos()->whereIn('cust_id', $custs)->get()->keyBy('cust_id') : collect();
        $fichas   = MlbImplementacao::whereIn('empresa_id', $ids)->get()->keyBy('empresa_id');
        $anuncios = PoloAnunciosAtivos::frescos()->whereIn('mlb_empresa_id', $ids)->get()->keyBy('mlb_empresa_id');
        $analista = $this->analistaPorEmpresa($ids, $hoje);

        $empresas = [];
        foreach ($fora as $l) {
            $id   = (int) ($l['mlb_empresa_id'] ?? 0);
            $cust = CustId::normaliza((string) ($l['cust_id'] ?? ''));
            $fat  = (float) ($l['faturamento'] ?? 0);
            $meta = (float) ($l['meta'] ?? 0);

            $motivos = [];
            if ($fat <= 0) {
                $motivos[] = ['chave' => 'zero', 'texto' => 'Sem vendas no mês'];
            }

            if ($parcial) {
                $b = FilaRevisaoPolos::bonusDoMes($cust !== '' ? ($bonus[$cust] ?? null) : null, $hoje);
                if ($b === null) {
                    $motivos[] = ['chave' => 'bonus', 'texto' => 'Sem bônus de publicidade'];
                } elseif ($b['saldo'] >= self::BONUS_PARADO_MIN) {
                    $vence = CarbonImmutable::parse($b['vence_em'], self::TZ)->format('d/m');
                    $motivos[] = ['chave' => 'sobra', 'texto' => self::brl($b['saldo']) . " de bônus parado (vence {$vence})"];
                }

                $campanha = $l['ads_campanha'] ?? null;
                if ($campanha === PoloAdsStatus::CAMPANHA_DESLIGADA) {
                    $motivos[] = ['chave' => 'ads', 'texto' => 'Ads desligado'];
                } elseif ($campanha === PoloAdsStatus::CAMPANHA_SEM_CAMPANHA) {
                    $motivos[] = ['chave' => 'ads', 'texto' => 'Sem campanha de Ads'];
                }
            }

            $ficha = $fichas[$id] ?? null;
            if ($ficha !== null && ! $ficha->oauthMl()['conectado']) {
                $motivos[] = ['chave' => 'auth', 'texto' => 'Conta não autorizada no sistema'];
            }

            if (! empty($l['problema'])) {
                $nota = Str::of((string) ($l['problema_nota'] ?? ''))->ascii()->lower()->toString();
                foreach (self::PALAVRAS as $palavra => [$chave, $texto]) {
                    if ($nota !== '' && str_contains($nota, $palavra)) {
                        $motivos[] = ['chave' => $chave, 'texto' => $texto];
                    }
                }
            }

            $ativos = $anuncios[$id]->ativos ?? null;
            if ($ativos !== null && $ativos < self::POUCOS_ANUNCIOS) {
                $motivos[] = ['chave' => 'poucos', 'texto' => "Poucos produtos ({$ativos} " . ($ativos === 1 ? 'ativo' : 'ativos') . ')'];
            }

            $empresas[] = [
                'id'          => $id ?: null,
                'nome'        => (string) ($l['nome'] ?? ''),
                'fase'        => $l['fase'] ?? null,
                'polo'        => $l['polo'] ?? null,
                'responsavel' => self::primeiroNome($l['responsavel'] ?? null),
                'status'      => $l['status'],
                'faturamento' => $fat,
                'meta'        => $meta,
                'pct'         => $meta > 0 ? round($fat / $meta * 100, 1) : 0.0,
                'falta'       => max(0.0, round($meta - $fat, 2)),
                'motivos'     => $motivos,
                'analista'    => $id ? ($analista[$id] ?? null) : null,
            ];
        }

        return [
            'empresas' => $empresas,
            'resumo'   => [
                'total'        => count($empresas),
                'em_progresso' => count(array_filter($empresas, fn ($e) => $e['status'] === 'Em progresso')),
                'nao'          => count(array_filter($empresas, fn ($e) => $e['status'] === 'Não')),
                'com_acao'     => count(array_filter($empresas, fn ($e) => ($e['analista']['tipo'] ?? null) === 'ok')),
            ],
        ];
    }

    /**
     * @param  array<int, int>  $ids
     * @return array<int, array<string,mixed>>  por mlb_empresa_id
     */
    private function analistaPorEmpresa(array $ids, CarbonImmutable $hoje): array
    {
        if ($ids === []) {
            return [];
        }

        $grupos = PolosPendenciaConta::with(['eventos.usuario:id,name', 'analista:id,name'])
            ->whereIn('mlb_empresa_id', $ids)
            ->where(fn ($q) => $q->whereNotIn('status', PolosPendenciaConta::ENCERRADAS)
                ->orWhere(fn ($q2) => $q2->where('status', PolosPendenciaConta::STATUS_CONCLUIDA)
                    ->where('concluida_em', '>=', $hoje->subDays(self::DIAS_CONCLUIDAS))))
            ->get()
            ->groupBy('mlb_empresa_id');

        $saida = [];
        foreach ($grupos as $empresaId => $pendencias) {
            $registro = $pendencias
                ->flatMap(fn (PolosPendenciaConta $p) => $p->eventos->filter(fn (PolosPendenciaContaEvento $ev) => in_array($ev->tipo, [PolosPendenciaContaEvento::COMENTARIO, PolosPendenciaContaEvento::CONCLUIDA], true)
                    && (int) $ev->user_id !== (int) $p->solicitante_id
                    && trim((string) $ev->texto) !== ''))
                ->sortByDesc(fn ($ev) => [$ev->created_at?->getTimestamp() ?? 0, $ev->id])
                ->first();

            if ($registro !== null) {
                $saida[(int) $empresaId] = [
                    'tipo'  => 'ok',
                    'autor' => self::primeiroNome($registro->usuario?->name) ?? 'Analista de Conta',
                    'em'    => $registro->created_at?->setTimezone(self::TZ)->format('d/m'),
                    'texto' => Str::limit(Str::squish((string) $registro->texto), 160),
                ];
                continue;
            }

            $aberta = $pendencias->reject(fn (PolosPendenciaConta $p) => $p->encerrada())
                ->sortBy(fn ($p) => $p->created_at?->getTimestamp() ?? 0)
                ->first();
            if ($aberta !== null) {
                $desde = CarbonImmutable::parse($aberta->created_at->setTimezone(self::TZ)->toDateString(), self::TZ);
                $saida[(int) $empresaId] = [
                    'tipo'  => 'pendente',
                    'autor' => self::primeiroNome($aberta->analista?->name) ?? 'Analista de Conta',
                    'dias'  => max(0, (int) $desde->diffInDays($hoje)),
                ];
            }
        }

        return $saida;
    }

    private static function primeiroNome(?string $nome): ?string
    {
        $nome = trim((string) $nome);

        return $nome === '' ? null : Str::before($nome, ' ');
    }

    /** "R$ 1.881" — inteiro, como na referência da TV. */
    private static function brl(float $v): string
    {
        return 'R$ ' . number_format(round($v), 0, ',', '.');
    }
}
