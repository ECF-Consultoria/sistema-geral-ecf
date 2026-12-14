<?php

namespace App\Services\Polos;

use App\Models\User;
use App\Services\Digisac\DigisacClient;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Fila do WhatsApp dos Polos no Relatório diário (TKT-0057, DEV-102): quantos sellers foram
 * atendidos no dia no número 9918 e quanto tempo esperaram até alguém atender, contra a meta
 * de 15 minutos. Só lê a Digisac; nada é gravado.
 *
 * Como a fila funciona na Digisac (conferido em 14/12/2026): a mensagem do seller na conexão
 * "Whatsapp Polos" abre um ticket no departamento "Central - Polos" SEM atendente. Quem cuida da
 * fila (a Carol) assume a conversa ou passa para o analista. Cada passo é uma transferência com
 * quem fez (byUserId) e a hora.
 *
 * O que não é óbvio:
 *  - **Atendimento da fila = a primeira ação no ticket depois de aberto**: assumir (transferir
 *    para si), passar para alguém ou encerrar. A espera do seller é da abertura até essa ação.
 *    A demora do analista em responder DEPOIS de receber a conversa não entra: é da fila que a
 *    meta fala.
 *  - **Só o horário de trabalho conta**: das 7h às 16h, de segunda a sexta (horário de Brasília).
 *    Mensagem das 18h atendida às 7h05 do dia seguinte esperou 5 minutos. Feriado não é
 *    descontado. Conversa aberta e atendida inteira fora do horário não entra na média.
 *  - **Encerrar sem assumir** não é atendimento: não entra em sellers nem na média, mas aparece
 *    contado ("encerradas sem atender"), para não esconder conversa fechada sem resposta.
 *  - **O dia é o do atendimento**: a conversa aberta na sexta à noite e atendida na segunda conta
 *    na segunda. Por isso a leitura pega o que foi aberto até 4 dias antes.
 *  - **Seller = contato** (o grupo do WhatsApp da empresa ou o número da pessoa), contado uma vez
 *    por pessoa que atendeu, mesmo que tenha aberto várias conversas no dia.
 *  - A pessoa da Digisac vira usuária do Admin pelo e-mail: é assim que a meta aparece na linha
 *    dela na aba Equipe.
 */
class FilaWhatsappPolos
{
    public const META_MINUTOS = 15;

    public const EXPEDIENTE_INICIO = 7;  // hora, inclusive

    public const EXPEDIENTE_FIM = 16;    // hora, exclusive

    public const ACAO_ASSUMIU = 'assumiu';

    public const ACAO_PASSOU = 'passou';

    public const ACAO_ENCERROU = 'encerrou';

    private const TZ = 'America/Sao_Paulo';

    /** Até quantos dias antes do dia a conversa pode ter sido aberta (fim de semana + folga). */
    private const DIAS_ANTES = 4;

    private const CACHE_HOJE_SEG = 180;

    private const CACHE_PASSADO_SEG = 6 * 3600;

    public function __construct(private DigisacClient $digisac) {}

    /**
     * A fila de um dia, pronta para a tela. Hoje fica em cache por 3 minutos; dias anteriores,
     * por 6 horas. Falha na Digisac não quebra o relatório: vem `disponivel = false`.
     */
    public function montar(CarbonInterface $dia, ?CarbonInterface $agora = null): array
    {
        $agora = CarbonImmutable::instance($agora ?? now())->setTimezone(self::TZ);
        $dia   = CarbonImmutable::parse($dia->format('Y-m-d'), self::TZ)->startOfDay();
        $hoje  = $dia->isSameDay($agora);

        $chave = 'polos:fila-whatsapp:' . $dia->toDateString();
        if (is_array($guardado = Cache::get($chave))) {
            return $guardado;
        }

        try {
            $tickets = $this->digisac->ticketsDaConexao(
                (string) config('digisac.fila_polos_conexao'),
                $this->utc($dia->subDays(self::DIAS_ANTES)),
                $this->utc($dia->addDay()),
            );
            $usuarios      = $this->digisac->usuarios();
            $departamentos = $this->digisac->departamentos();
        } catch (Throwable $e) {
            Log::warning('[FilaWhatsappPolos] leitura da Digisac falhou', ['dia' => $dia->toDateString(), 'erro' => $e->getMessage()]);

            return $this->base($dia, $agora) + [
                'disponivel' => false,
                'erro'       => 'Não deu para ler o Digisac agora. Tente de novo em alguns minutos.',
            ];
        }

        $dados = $this->calcular($tickets, $usuarios, $departamentos, $dia, $agora);
        Cache::put($chave, $dados, $hoje ? self::CACHE_HOJE_SEG : self::CACHE_PASSADO_SEG);

        return $dados;
    }

    /**
     * A conta do dia a partir dos tickets já lidos (separada da leitura para os testes).
     *
     * @param  list<array>  $tickets
     * @param  array<string, array{nome: string, email: string}>  $usuarios
     * @param  array<string, string>  $departamentos
     */
    public function calcular(array $tickets, array $usuarios, array $departamentos, CarbonImmutable $dia, CarbonImmutable $agora): array
    {
        $departamentoFila = (string) config('digisac.fila_polos_departamento');
        $hoje             = $dia->isSameDay($agora);
        $metaSeg          = self::META_MINUTOS * 60;

        $conversas = [];
        $esperando = [];
        foreach ($tickets as $t) {
            $transferencias = array_values(array_filter($t['ticketTransfers'] ?? [], 'is_array'));
            usort($transferencias, fn ($a, $b) => strcmp((string) ($a['createdAt'] ?? ''), (string) ($b['createdAt'] ?? '')));

            // Só a conversa que caiu na fila: aberta no departamento da fila, sem atendente.
            $abertura = $transferencias[0] ?? null;
            if ($abertura === null || ($abertura['action'] ?? '') !== 'opened'
                || (string) ($abertura['toDepartmentId'] ?? '') !== $departamentoFila || ! empty($abertura['toUserId'])) {
                continue;
            }
            $entrada = $this->hora((string) $abertura['createdAt']);
            $contato = is_array($t['contact'] ?? null) ? $t['contact'] : [];
            $seller  = [
                'id'    => (string) ($contato['id'] ?? $t['contactId'] ?? ''),
                'nome'  => trim((string) ($contato['name'] ?? '')) ?: 'Sem nome',
                'grupo' => (bool) ($contato['isGroup'] ?? false),
            ];

            $acao = null;
            foreach (array_slice($transferencias, 1) as $x) {
                if (in_array($x['action'] ?? '', ['transferred', 'closed'], true)) {
                    $acao = $x;
                    break;
                }
            }

            if ($acao === null) {
                if ($hoje && ($t['isOpen'] ?? false) && $entrada->lessThanOrEqualTo($agora)) {
                    $espera = $this->segundosUteis($entrada, $agora);
                    $esperando[] = [
                        'ticket'      => (string) $t['id'],
                        'seller'      => $seller['nome'],
                        'entrada'     => $this->rotuloHora($entrada, $dia),
                        'espera_seg'  => $espera,
                        'acima_meta'  => $espera > $metaSeg,
                    ];
                }
                continue;
            }

            $em = $this->hora((string) $acao['createdAt']);
            if (! $em->isSameDay($dia)) {
                continue;
            }

            $por   = (string) ($acao['byUserId'] ?? '');
            $para  = (string) ($acao['toUserId'] ?? '');
            $tipo  = ($acao['action'] ?? '') === 'closed' ? self::ACAO_ENCERROU
                : ($para !== '' && $para === $por ? self::ACAO_ASSUMIU : self::ACAO_PASSOU);
            $espera = $this->segundosUteis($entrada, $em);
            $fora   = $espera === 0 && ! $this->noExpediente($em);

            $conversas[] = [
                'ticket'     => (string) $t['id'],
                'seller'     => $seller['nome'],
                'seller_id'  => $seller['id'],
                'entrada'    => $this->rotuloHora($entrada, $dia),
                'entrada_iso'=> $entrada->toIso8601String(),
                'hora_acao'  => $em->format('H:i'),
                'por_id'     => $por,
                'quem'       => $por !== '' ? ($usuarios[$por]['nome'] ?? 'Atendente removido') : 'Digisac (automático)',
                'acao'       => $tipo,
                'para'       => $tipo === self::ACAO_PASSOU
                    ? ($para !== '' ? ($usuarios[$para]['nome'] ?? 'outro atendente') : ($departamentos[(string) ($acao['toDepartmentId'] ?? '')] ?? 'outro setor'))
                    : null,
                'espera_seg' => $espera,
                'fora'       => $fora,
                'acima_meta' => ! $fora && $tipo !== self::ACAO_ENCERROU && $espera > $metaSeg,
            ];
        }

        usort($conversas, fn ($a, $b) => strcmp($a['entrada_iso'], $b['entrada_iso']));
        usort($esperando, fn ($a, $b) => $b['espera_seg'] <=> $a['espera_seg']);

        $atendidas = array_values(array_filter($conversas, fn ($c) => $c['acao'] !== self::ACAO_ENCERROU));
        $admin     = $this->usuariosDoAdmin($usuarios);

        $pessoas = [];
        foreach ($conversas as $c) {
            $chave = $c['por_id'] !== '' ? $c['por_id'] : 'digisac';
            $pessoas[$chave] ??= [
                'digisac_id' => $c['por_id'],
                'user_id'    => $admin[$c['por_id']] ?? null,
                'nome'       => $c['quem'],
                'atendidas'  => [],
                'encerradas' => 0,
            ];
            if ($c['acao'] === self::ACAO_ENCERROU) {
                $pessoas[$chave]['encerradas']++;
            } else {
                $pessoas[$chave]['atendidas'][] = $c;
            }
        }
        $pessoas = array_map(function (array $p) {
            $resumo = $this->resumir($p['atendidas']);
            unset($p['atendidas']);

            return $p + $resumo;
        }, array_values($pessoas));
        usort($pessoas, fn ($a, $b) => $b['conversas'] <=> $a['conversas'] ?: strcasecmp($a['nome'], $b['nome']));

        $resumo = $this->resumir($atendidas) + [
            'encerradas'      => count($conversas) - count($atendidas),
            'esperando'       => count($esperando),
            'esperando_acima' => count(array_filter($esperando, fn ($e) => $e['acima_meta'])),
        ];

        return $this->base($dia, $agora) + [
            'disponivel' => true,
            'erro'       => null,
            'resumo'     => $resumo,
            'pessoas'    => $pessoas,
            'conversas'  => array_map(function (array $c) {
                unset($c['entrada_iso'], $c['seller_id']);

                return $c;
            }, $conversas),
            'esperando'  => $esperando,
        ];
    }

    /**
     * Segundos entre dois instantes que caem no horário de trabalho (7h às 16h, segunda a sexta,
     * horário de Brasília).
     */
    public function segundosUteis(CarbonInterface $de, CarbonInterface $ate): int
    {
        $de  = CarbonImmutable::instance($de)->setTimezone(self::TZ);
        $ate = CarbonImmutable::instance($ate)->setTimezone(self::TZ);
        if ($ate->lessThanOrEqualTo($de)) {
            return 0;
        }

        $total = 0;
        for ($d = $de->startOfDay(); $d->lessThan($ate); $d = $d->addDay()) {
            if ($d->isWeekend()) {
                continue;
            }
            $ini = max($de->getTimestamp(), $d->setTime(self::EXPEDIENTE_INICIO, 0)->getTimestamp());
            $fim = min($ate->getTimestamp(), $d->setTime(self::EXPEDIENTE_FIM, 0)->getTimestamp());
            $total += max(0, $fim - $ini);
        }

        return $total;
    }

    // ═══ Apoio ═══

    /** Conversas, sellers, média, maior espera e quantas dentro da meta (fora do horário não entra na média). */
    private function resumir(array $atendidas): array
    {
        $esperas = array_column(array_filter($atendidas, fn ($c) => ! $c['fora']), 'espera_seg');
        $dentro  = count(array_filter($esperas, fn ($s) => $s <= self::META_MINUTOS * 60));
        $media   = $esperas !== [] ? (int) round(array_sum($esperas) / count($esperas)) : null;

        return [
            'conversas'     => count($atendidas),
            'sellers'       => count(array_unique(array_column($atendidas, 'seller_id'))),
            'assumiu'       => count(array_filter($atendidas, fn ($c) => $c['acao'] === self::ACAO_ASSUMIU)),
            'passou'        => count(array_filter($atendidas, fn ($c) => $c['acao'] === self::ACAO_PASSOU)),
            'na_media'      => count($esperas),
            'fora_horario'  => count($atendidas) - count($esperas),
            'media_seg'     => $media,
            'maior_seg'     => $esperas !== [] ? max($esperas) : null,
            'dentro_meta'   => $dentro,
            'pct_meta'      => $esperas !== [] ? (int) round($dentro / count($esperas) * 100) : null,
            'meta_batida'   => $media !== null ? $media <= self::META_MINUTOS * 60 : null,
        ];
    }

    /** Pessoa da Digisac → id do usuário do Admin, pelo e-mail. */
    private function usuariosDoAdmin(array $usuarios): array
    {
        $porEmail = User::query()->get(['id', 'email'])
            ->mapWithKeys(fn (User $u) => [mb_strtolower(trim((string) $u->email)) => $u->id]);

        $saida = [];
        foreach ($usuarios as $id => $u) {
            if (($u['email'] ?? '') !== '' && isset($porEmail[$u['email']])) {
                $saida[$id] = $porEmail[$u['email']];
            }
        }

        return $saida;
    }

    private function base(CarbonImmutable $dia, CarbonImmutable $agora): array
    {
        return [
            'conexao'       => 'Whatsapp Polos (9918)',
            'meta_min'      => self::META_MINUTOS,
            'expediente'    => sprintf('%dh às %dh, de segunda a sexta', self::EXPEDIENTE_INICIO, self::EXPEDIENTE_FIM),
            'hoje'          => $dia->isSameDay($agora),
            'atualizado_em' => $agora->format('H:i'),
        ];
    }

    private function noExpediente(CarbonImmutable $em): bool
    {
        return ! $em->isWeekend() && $em->hour >= self::EXPEDIENTE_INICIO && $em->hour < self::EXPEDIENTE_FIM;
    }

    private function hora(string $iso): CarbonImmutable
    {
        return CarbonImmutable::parse($iso)->setTimezone(self::TZ);
    }

    /** "08:12" no próprio dia; "sex 18:40" quando a conversa chegou antes. */
    private function rotuloHora(CarbonImmutable $em, CarbonImmutable $dia): string
    {
        if ($em->isSameDay($dia)) {
            return $em->format('H:i');
        }
        $dias = [1 => 'seg', 2 => 'ter', 3 => 'qua', 4 => 'qui', 5 => 'sex', 6 => 'sáb', 7 => 'dom'];

        return $dias[$em->dayOfWeekIso] . ' ' . $em->format('H:i');
    }

    private function utc(CarbonImmutable $em): string
    {
        return $em->utc()->format('Y-m-d\TH:i:s.v\Z');
    }
}
