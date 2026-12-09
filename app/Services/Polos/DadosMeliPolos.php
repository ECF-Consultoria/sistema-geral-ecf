<?php

namespace App\Services\Polos;

use App\Models\MlbEmpresa;
use App\Services\MercadoLivreService;
use App\Services\Publicador\Alavancas\DatasDoMl;
use App\Services\Publicador\Alavancas\TiposDePromocao;
use App\Support\CustId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Aba "Dados Meli" da ficha do seller (TKT-0049): o que vem AO VIVO do Mercado Livre, com o
 * token da própria empresa — reputação (termômetro) e a Central de Promoções.
 *
 * Central de Promoções = só campanhas do ML (TiposDePromocao::CONVITES_DO_ML); as criadas pelo
 * vendedor (campanha, cupom, desconto individual) ficam de fora, como o pedido diz.
 *   - Participando: campanha com anúncio do seller já ativo nela (item `started`).
 *   - Disponíveis sem opt-in: campanha com itens elegíveis (`candidate`) e nenhum anúncio do
 *     seller nela, nem ativo nem programado (`pending`).
 *
 * Só leitura (GET). Mesma trava do Decola e dos anúncios ativos: o token precisa ser da MESMA
 * conta do Cust ID cadastrado — conta trocada não mostra a promoção de outra loja.
 *
 * Custo: 1 chamada para as campanhas (até 4 páginas) + 1 por campanha, em paralelo
 * (MercadoLivreService::getMany). Campanha com mais de 50 itens ganha 3 leituras de contagem.
 * O resultado fica em cache por CACHE_MINUTOS; "Atualizar" na tela relê.
 */
class DadosMeliPolos
{
    public const CACHE_MINUTOS = 20;

    /** Teto de campanhas lidas por vez (as de prazo mais curto primeiro). */
    public const MAX_CAMPANHAS = 40;

    private const POR_PAGINA = 50;

    private const MAX_PAGINAS = 4;

    private const ID_VALIDO = '/^[A-Za-z0-9-]{1,40}$/D';

    public function __construct(private MercadoLivreService $ml) {}

    public static function chaveCache(MlbEmpresa $empresa): string
    {
        return "polos:dados-meli:{$empresa->id}";
    }

    /**
     * @return array{situacao: string, ...}
     *   situacao: ok | sem_cust | sem_conta | conta_diferente | erro
     */
    public function ler(MlbEmpresa $empresa, bool $atualizar = false): array
    {
        $cust  = CustId::normaliza((string) $empresa->cust_id);
        $token = $empresa->mlToken;

        if ($cust === '') {
            return ['situacao' => 'sem_cust'];
        }
        if ($token === null || $token->status === 'revoked') {
            return ['situacao' => 'sem_conta'];
        }
        if ((string) $token->ml_user_id !== $cust) {
            return ['situacao' => 'conta_diferente', 'conta' => (string) $token->ml_user_id];
        }

        $chave = self::chaveCache($empresa);
        if ($atualizar) {
            Cache::forget($chave);
        }

        try {
            // Erro LANÇA dentro do remember: o cache nunca guarda uma leitura que falhou.
            return Cache::remember($chave, now()->addMinutes(self::CACHE_MINUTOS), fn () => $this->lerDoMl($empresa, $cust));
        } catch (\Throwable $e) {
            Log::warning("[Polos Dados Meli] empresa #{$empresa->id}: {$e->getMessage()}");

            return ['situacao' => 'erro'];
        }
    }

    private function lerDoMl(MlbEmpresa $empresa, string $cust): array
    {
        $base = ['app_version' => 'v2'];

        $primeira = $this->ml->getMany($empresa, [
            'usuario' => ["/users/{$cust}", []],
            'p0'      => ["/seller-promotions/users/{$cust}", [...$base, 'limit' => self::POR_PAGINA, 'offset' => 0]],
        ]);
        if ($primeira['p0'] instanceof \Throwable) {
            throw $primeira['p0'];
        }

        $convites = (array) ($primeira['p0']['results'] ?? []);
        $total    = (int) ($primeira['p0']['paging']['total'] ?? count($convites));

        $paginas = [];
        for ($p = 1; $p < self::MAX_PAGINAS && $p * self::POR_PAGINA < $total; $p++) {
            $paginas["p{$p}"] = ["/seller-promotions/users/{$cust}", [...$base, 'limit' => self::POR_PAGINA, 'offset' => $p * self::POR_PAGINA]];
        }
        foreach ($paginas ? $this->ml->getMany($empresa, $paginas) : [] as $corpo) {
            if (! $corpo instanceof \Throwable) {
                array_push($convites, ...(array) ($corpo['results'] ?? []));
            }
        }

        // Só campanhas do ML, ainda valendo, com id que pode virar caminho da URL.
        $campanhas = [];
        foreach ($convites as $c) {
            $tipo = (string) ($c['type'] ?? '');
            $id   = (string) ($c['id'] ?? '');
            if (! in_array($tipo, TiposDePromocao::CONVITES_DO_ML, true)
                || in_array($c['status'] ?? null, ['finished', 'canceled', 'cancelled'], true)
                || ! preg_match(self::ID_VALIDO, $id)) {
                continue;
            }
            $campanhas["{$tipo}|{$id}"] = [
                'id'     => $id,
                'tipo'   => $tipo,
                'rotulo' => TiposDePromocao::ROTULOS[$tipo] ?? $tipo,
                'nome'   => $c['name'] ?? null,
                'inicio' => $c['start_date'] ?? null,
                'fim'    => $c['finish_date'] ?? null,
                'prazo'  => $c['deadline_date'] ?? null,
            ];
        }

        // Prazo mais curto primeiro: se passar do teto, o que sai da lista é o que vence depois.
        $campanhas = array_values($campanhas);
        usort($campanhas, fn ($a, $b) => ($a['prazo'] ?? $a['fim'] ?? '9999') <=> ($b['prazo'] ?? $b['fim'] ?? '9999'));
        $truncado  = count($campanhas) > self::MAX_CAMPANHAS;
        $campanhas = array_slice($campanhas, 0, self::MAX_CAMPANHAS);

        $contagens = $this->contarItens($empresa, $campanhas, $base);

        $participando = [];
        $disponiveis  = [];
        $semLeitura   = 0;
        foreach ($campanhas as $i => $c) {
            $n = $contagens[$i] ?? null;
            if ($n === null) {
                $semLeitura++;
                continue;
            }
            if ($n['started'] > 0) {
                $participando[] = [...$c, 'anuncios' => $n['started'], 'programados' => $n['pending'], 'elegiveis' => $n['candidate'],
                    'dias_para_terminar' => DatasDoMl::diasAte($c['fim'])];
            } elseif ($n['pending'] === 0 && $n['candidate'] > 0) {
                $prazo = $c['prazo'] ?? $c['fim'];
                $disponiveis[] = [...$c, 'elegiveis' => $n['candidate'], 'dias_para_aderir' => DatasDoMl::diasAte($prazo)];
            }
        }

        usort($participando, fn ($a, $b) => ($a['fim'] ?? '9999') <=> ($b['fim'] ?? '9999'));
        usort($disponiveis, fn ($a, $b) => ($a['prazo'] ?? $a['fim'] ?? '9999') <=> ($b['prazo'] ?? $b['fim'] ?? '9999'));

        return [
            'situacao'     => 'ok',
            'reputacao'    => $primeira['usuario'] instanceof \Throwable ? null : self::reputacao($primeira['usuario']),
            'participando' => $participando,
            'disponiveis'  => $disponiveis,
            'sem_leitura'  => $semLeitura,
            'truncado'     => $truncado,
            'lido_em'      => now()->format('d/m/Y H:i'),
        ];
    }

    /**
     * Itens por status em cada campanha. Uma página de 50 sem filtro resolve quase todas; a
     * campanha maior que isso ganha uma contagem por status (paging.total de 1 item).
     *
     * @param  list<array>  $campanhas
     * @return array<int, array{started:int, pending:int, candidate:int}|null>  null = não leu
     */
    private function contarItens(MlbEmpresa $empresa, array $campanhas, array $base): array
    {
        $caminho = fn (array $c) => '/seller-promotions/promotions/' . rawurlencode($c['id']) . '/items';

        $pedidos = [];
        foreach ($campanhas as $i => $c) {
            $pedidos[$i] = [$caminho($c), [...$base, 'promotion_type' => $c['tipo'], 'limit' => self::POR_PAGINA]];
        }
        $respostas = $pedidos ? $this->ml->getMany($empresa, $pedidos) : [];

        $contagens = [];
        $grandes   = [];
        foreach ($respostas as $i => $corpo) {
            if ($corpo instanceof \Throwable) {
                $contagens[$i] = null;
                continue;
            }
            $itens = array_filter((array) ($corpo['results'] ?? []), 'is_array');
            $n     = ['started' => 0, 'pending' => 0, 'candidate' => 0];
            foreach ($itens as $item) {
                $s = (string) ($item['status'] ?? '');
                if (isset($n[$s])) {
                    $n[$s]++;
                }
            }
            $contagens[$i] = $n;

            $total = (int) ($corpo['paging']['total'] ?? count($itens));
            if ($total > count($itens)) {
                foreach (array_keys($n) as $status) {
                    $grandes["{$i}|{$status}"] = [$caminho($campanhas[$i]), [...$base, 'promotion_type' => $campanhas[$i]['tipo'], 'status' => $status, 'limit' => 1]];
                }
            }
        }

        foreach ($grandes ? $this->ml->getMany($empresa, $grandes) : [] as $chave => $corpo) {
            [$i, $status] = explode('|', (string) $chave, 2);
            if (! $corpo instanceof \Throwable && isset($corpo['paging']['total']) && $contagens[(int) $i] !== null) {
                $contagens[(int) $i][$status] = (int) $corpo['paging']['total'];
            }
        }

        return $contagens;
    }

    /**
     * Termômetro do ML a partir de `seller_reputation` do /users/{id}: nível 1 (vermelho) a 5
     * (verde), medalha MercadoLíder e as três taxas que derrubam a reputação, em %.
     * Conta nova ou com poucas vendas vem sem nível (null).
     *
     * @return array{nivel: ?int, level_id: ?string, medalha: ?string, reclamacoes: ?float, atrasos: ?float, cancelamentos: ?float, vendas: ?int}
     */
    public static function reputacao(array $usuario): array
    {
        $rep     = (array) ($usuario['seller_reputation'] ?? []);
        $levelId = isset($rep['level_id']) && is_string($rep['level_id']) ? $rep['level_id'] : null;
        $nivel   = $levelId !== null && preg_match('/^([1-5])_/', $levelId, $m) ? (int) $m[1] : null;
        $taxa    = fn (string $k) => isset($rep['metrics'][$k]['rate']) && is_numeric($rep['metrics'][$k]['rate'])
            ? round((float) $rep['metrics'][$k]['rate'] * 100, 2) : null;

        return [
            'nivel'         => $nivel,
            'level_id'      => $levelId,
            'medalha'       => $rep['power_seller_status'] ?? null,
            'reclamacoes'   => $taxa('claims'),
            'atrasos'       => $taxa('delayed_handling_time'),
            'cancelamentos' => $taxa('cancellations'),
            'vendas'        => isset($rep['metrics']['sales']['completed']) ? (int) $rep['metrics']['sales']['completed'] : null,
        ];
    }
}
