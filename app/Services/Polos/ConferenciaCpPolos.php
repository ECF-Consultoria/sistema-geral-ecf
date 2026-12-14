<?php

namespace App\Services\Polos;

use App\Models\Configuracao;
use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\PoloAutomaticosMl;
use App\Models\PolosAgendaCp;
use App\Models\PolosConferenciaCp;
use App\Models\User;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Conferência de CP dos Polos (TKT-0056, DEV-101): a Central de Promoções de cada empresa
 * ativa (M1–M4) é conferida uma vez por semana, num dia fixo (segunda a sexta), por quem
 * confere a carteira do responsável. Nos moldes da Fila de revisão (FilaRevisaoPolos).
 *
 * O que não é óbvio:
 *  - **Quem confere é por carteira**, não por empresa: "a Benedita confere a carteira do
 *    Elvis". Fica em `configuracoes` (chave polos_cp_conferentes), com a data de quando
 *    começou — o Relatório diário não cobra a conferência dos dias antes disso.
 *  - **Semana, não quinzena**: ~16 empresas por dia numa carteira de ~80 (pedido do ticket).
 *  - **Atrasada** = o dia dela passou sem conferência. Conta do PRIMEIRO dia perdido depois
 *    da última conferência — e nunca antes de a empresa ganhar aquele dia na agenda (quem
 *    ganha dia na quarta não fica atrasada pela segunda que já passou).
 *  - **"Está em CP" = ficha "Sim"**: a conferência sobe o campo Central de Promoção da ficha
 *    para "Sim" e nunca rebaixa — a mesma regra da leitura automática do ML (AutomaticosMlPolos).
 *  - Sem dia na agenda, a empresa aparece todo dia (como a Fila); ao definir quem confere,
 *    as empresas sem dia já ganham um (preencherAgenda()).
 */
class ConferenciaCpPolos
{
    /** Índice = `dia_semana`. */
    public const DIAS = ['Segunda', 'Terça', 'Quarta', 'Quinta', 'Sexta'];

    /** Quantas por dia o ticket pede (a régua da carga na agenda). */
    public const POR_DIA = 16;

    public const CHAVE_CONFERENTES = 'polos_cp_conferentes';

    private const TZ = 'America/Sao_Paulo';

    public function __construct(private FilaRevisaoPolos $fila) {}

    // ═══ Quem confere ═══

    /**
     * Dono da carteira (analista da Fila) → quem confere e desde quando.
     *
     * @return array<int, array{conferente:int, desde:string}>
     */
    public static function atribuicoes(): array
    {
        $mapa = json_decode((string) Configuracao::get(self::CHAVE_CONFERENTES, '{}'), true);
        $out  = [];
        foreach (is_array($mapa) ? $mapa : [] as $analista => $a) {
            $conferente = (int) ($a['conferente'] ?? 0);
            $desde      = (string) ($a['desde'] ?? '');
            if ((int) $analista > 0 && $conferente > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/', $desde)) {
                $out[(int) $analista] = ['conferente' => $conferente, 'desde' => $desde];
            }
        }

        return $out;
    }

    /** Quem confere a CP da empresa (pela carteira do responsável), ou null. */
    public static function conferenteDe(MlbEmpresa $e, ?array $atribuicoes = null): ?int
    {
        $responsavel = FilaRevisaoPolos::responsavelId($e);
        if ($responsavel === null) {
            return null;
        }

        return ($atribuicoes ?? self::atribuicoes())[$responsavel]['conferente'] ?? null;
    }

    /** Empresas do roster das carteiras que o conferente confere. */
    public function carteira(int $conferenteId, ?Collection $roster = null): Collection
    {
        $atribuicoes = self::atribuicoes();

        return ($roster ?? $this->fila->roster())
            ->filter(fn (MlbEmpresa $e) => self::conferenteDe($e, $atribuicoes) === $conferenteId)
            ->values();
    }

    /**
     * Quem confere alguma carteira — o seletor da tela.
     *
     * @return list<array{id:int, nome:string, total:int, carteiras:list<string>}>
     */
    public function conferentes(): array
    {
        $atribuicoes = self::atribuicoes();
        if ($atribuicoes === []) {
            return [];
        }

        $analistas = collect($this->fila->analistas())->keyBy('id');
        $nomes     = User::whereIn('id', array_column($atribuicoes, 'conferente'))->pluck('name', 'id');
        $out       = [];
        foreach ($atribuicoes as $analistaId => $a) {
            $id = $a['conferente'];
            $out[$id] ??= ['id' => $id, 'nome' => $nomes[$id] ?? "Usuário {$id}", 'total' => 0, 'carteiras' => []];
            $out[$id]['total']      += $analistas[$analistaId]['total'] ?? 0;
            $out[$id]['carteiras'][] = $analistas[$analistaId]['nome'] ?? "Usuário {$analistaId}";
        }
        usort($out, fn ($a, $b) => strcasecmp($a['nome'], $b['nome']));

        return $out;
    }

    /**
     * As carteiras da Fila e quem confere cada uma — o quadro "Quem confere" da gestão.
     *
     * @return list<array{id:int, nome:string, total:int, conferente_id:?int, desde:?string}>
     */
    public function carteiras(): array
    {
        $atribuicoes = self::atribuicoes();

        return array_map(fn (array $a) => [
            ...$a,
            'conferente_id' => $atribuicoes[$a['id']]['conferente'] ?? null,
            'desde'         => isset($atribuicoes[$a['id']]) ? self::data($atribuicoes[$a['id']]['desde'])->format('d/m/Y') : null,
        ], $this->fila->analistas());
    }

    /** Quem pode abrir a tela: o mesmo gate da Fila de revisão. */
    public static function podeAbrir(User $u): bool
    {
        return $u->isAdmin() || $u->hasPermission(Permissions::MLB_FATURAMENTO_POLOS);
    }

    /** Admin mexe em qualquer empresa; os demais, só nas carteiras que conferem. */
    public static function podeAtuar(User $user, MlbEmpresa $empresa): bool
    {
        return $user->isAdmin() || self::conferenteDe($empresa) === $user->id;
    }

    /**
     * Quem pode ser escolhido para conferir: ativos que abrem a tela.
     *
     * @return list<array{id:int, nome:string}>
     */
    public static function candidatos(): array
    {
        return User::where('active', true)->orderBy('name')->get()
            ->filter(fn (User $u) => self::podeAbrir($u))
            ->map(fn (User $u) => ['id' => $u->id, 'nome' => $u->name])
            ->values()
            ->all();
    }

    /**
     * Grava quem confere cada carteira. Carteira que ganha conferente (ou troca) começa a
     * contar hoje; a mesma pessoa mantém a data. As empresas sem dia de quem ganhou carteira
     * entram na agenda na hora.
     *
     * @param  array<int|string, int|null>  $mapa  analista (dono da carteira) → conferente, null = ninguém
     * @return array{alteradas:int, distribuidas:int}
     */
    public function salvarConferentes(array $mapa, User $user, CarbonInterface $agora): array
    {
        $validos    = array_column($this->fila->analistas(), 'id');
        $candidatos = array_column(self::candidatos(), 'id');
        $atual      = self::atribuicoes();
        $novo       = $atual;
        $hoje       = $agora->copy()->setTimezone(self::TZ)->toDateString();
        $mudancas   = [];

        foreach ($mapa as $analista => $conferente) {
            $analista   = (int) $analista;
            $conferente = ($conferente === null || $conferente === '') ? null : (int) $conferente;
            if (! in_array($analista, $validos, true) || ($conferente !== null && ! in_array($conferente, $candidatos, true))) {
                continue;
            }

            $antes = $atual[$analista]['conferente'] ?? null;
            if ($antes === $conferente) {
                continue;
            }

            if ($conferente === null) {
                unset($novo[$analista]);
            } else {
                $novo[$analista] = ['conferente' => $conferente, 'desde' => $hoje];
            }
            $mudancas[$analista] = ['de' => $antes, 'para' => $conferente];
        }

        if ($mudancas === []) {
            return ['alteradas' => 0, 'distribuidas' => 0];
        }

        Configuracao::set(self::CHAVE_CONFERENTES, json_encode((object) $novo));
        activity('polos')
            ->causedBy($user)
            ->withProperties(['mudancas' => $mudancas])
            ->log('[Polos] Quem confere a CP: ' . count($mudancas) . ' carteira(s) alterada(s)');

        $distribuidas = 0;
        foreach (array_unique(array_filter(array_column($mudancas, 'para'))) as $conferenteId) {
            $distribuidas += $this->preencherAgenda((int) $conferenteId, $user);
        }

        return ['alteradas' => count($mudancas), 'distribuidas' => $distribuidas];
    }

    /**
     * Dá dia às empresas do conferente que estão sem dia: cada uma no dia mais leve da semana
     * (empate: o mais cedo), em ordem de nome. Quem já tem dia não muda.
     */
    public function preencherAgenda(int $conferenteId, User $user): int
    {
        $empresas = $this->carteira($conferenteId);
        $atuais   = PolosAgendaCp::whereIn('mlb_empresa_id', $empresas->pluck('id'))->pluck('dia_semana', 'mlb_empresa_id');
        $carga    = array_fill(0, count(self::DIAS), 0);
        foreach ($atuais as $d) {
            if (isset($carga[(int) $d])) {
                $carga[(int) $d]++;
            }
        }

        $novas = 0;
        DB::transaction(function () use ($empresas, $atuais, &$carga, &$novas, $user) {
            foreach ($empresas as $e) {
                if (isset($atuais[$e->id])) {
                    continue;
                }
                $dia = array_search(min($carga), $carga, true);
                PolosAgendaCp::create(['mlb_empresa_id' => $e->id, 'dia_semana' => $dia, 'definido_por' => $user->id]);
                $carga[$dia]++;
                $novas++;
            }
        });

        if ($novas > 0) {
            activity('polos')
                ->causedBy($user)
                ->withProperties(['conferente_id' => $conferenteId, 'distribuidas' => $novas])
                ->log("[Polos] Agenda da conferência de CP de {$conferenteId}: {$novas} empresa(s) sem dia distribuída(s)");
        }

        return $novas;
    }

    // ═══ Semana ═══

    /** 0–4 (segunda … sexta), ou null no sábado e no domingo. */
    public static function diaDaSemana(CarbonInterface $dia): ?int
    {
        $dow = self::data($dia->toDateString())->dayOfWeekIso;

        return $dow > 5 ? null : $dow - 1;
    }

    /** Último dia (≤ $hoje) que cai no dia da semana informado. */
    public static function ultimaOcorrencia(int $diaSemana, CarbonInterface $hoje): CarbonImmutable
    {
        $d = self::data($hoje->toDateString());

        return $d->subDays(((($d->dayOfWeekIso - 1) - $diaSemana) % 7 + 7) % 7);
    }

    /** Primeiro dia DEPOIS de $depoisDe que cai no dia da semana informado. */
    public static function proximaOcorrencia(int $diaSemana, CarbonInterface $depoisDe): CarbonImmutable
    {
        $d = self::data($depoisDe->toDateString())->addDay();

        return $d->addDays((($diaSemana - ($d->dayOfWeekIso - 1)) % 7 + 7) % 7);
    }

    /**
     * Por que a empresa está na conferência do dia — ou null se não está. A regra da Fila
     * (FilaRevisaoPolos::situacao) com semana no lugar da quinzena e uma trava a mais: dia
     * que passou antes de a empresa ganhar aquele dia na agenda não a atrasa.
     *
     * @param  ?string  $ultima      dia da última conferência ANTES de $hoje
     * @param  ?string  $definidaEm  dia em que a empresa ganhou o dia atual na agenda
     * @return array{situacao:string, dias_atraso:?int}|null
     */
    public function situacao(?int $dia, CarbonInterface $hoje, ?string $ultima = null, ?string $definidaEm = null): ?array
    {
        $hoje    = self::data($hoje->toDateString());
        $diaHoje = self::diaDaSemana($hoje);
        if ($diaHoje === null) {
            return null;
        }

        if ($dia === null) {
            return ['situacao' => FilaRevisaoPolos::SITUACAO_SEM_AGENDA, 'dias_atraso' => null];
        }

        $definida = $definidaEm ? self::data($definidaEm) : null;
        if ($definida !== null && $definida->greaterThan($hoje)) {
            return null; // o dia na agenda é de depois do dia olhado (Relatório diário)
        }

        if ($dia === $diaHoje) {
            return ['situacao' => FilaRevisaoPolos::SITUACAO_AGENDA, 'dias_atraso' => null];
        }

        // O primeiro dia dela depois da última conferência e de quando ganhou o dia.
        $base = $ultima ? self::data($ultima) : null;
        if ($definida !== null && ($base === null || $definida->subDay()->greaterThan($base))) {
            $base = $definida->subDay();
        }

        $prevista = self::ultimaOcorrencia($dia, $hoje);
        $perdida  = $base === null ? ($dia < $diaHoje ? $prevista : null) : self::proximaOcorrencia($dia, $base);
        if ($perdida === null || $perdida->greaterThan($prevista)) {
            return null; // o dia dela ainda não passou sem conferência
        }

        return [
            'situacao'    => FilaRevisaoPolos::SITUACAO_ATRASADA,
            'dias_atraso' => intdiv($hoje->getTimestamp() - $perdida->getTimestamp(), 86400),
        ];
    }

    // ═══ A conferência do dia ═══

    /**
     * A tela de quem confere: para conferir hoje (atrasadas, do dia e sem dia), conferidas
     * hoje e o resto da carteira.
     *
     * @return array{hoje: array, resumo: array, pendentes: list<array>, feitas: list<array>, em_dia: list<array>}
     */
    public function montar(int $conferenteId, CarbonInterface $agora): array
    {
        $hoje     = self::data($agora->copy()->setTimezone(self::TZ)->toDateString());
        $iso      = $hoje->toDateString();
        $diaHoje  = self::diaDaSemana($hoje);
        $empresas = $this->carteira($conferenteId);
        $ids      = $empresas->pluck('id')->all();

        $agenda  = PolosAgendaCp::whereIn('mlb_empresa_id', $ids)->get()->keyBy('mlb_empresa_id');
        $ultimas = $this->ultimasAntesDe($ids, $iso);
        $doDia   = PolosConferenciaCp::with('usuario:id,name')->whereIn('mlb_empresa_id', $ids)->whereDate('data', $iso)->get()->keyBy('mlb_empresa_id');
        $fichas  = MlbImplementacao::whereIn('empresa_id', $ids)->pluck('central_promocao', 'empresa_id');
        $ml      = PoloAutomaticosMl::whereIn('mlb_empresa_id', $ids)->get()->keyBy('mlb_empresa_id');

        $pendentes = [];
        $feitas    = [];
        $emDia     = [];
        foreach ($empresas as $e) {
            $a       = $agenda[$e->id] ?? null;
            $dia     = $a ? (int) $a->dia_semana : null;
            $ultima  = $ultimas[$e->id] ?? null;
            $leitura = $ml[$e->id] ?? null;
            $card    = [
                'id'               => $e->id,
                'nome'             => $e->nome,
                'fase'             => $e->fase,
                'carteira'         => FilaRevisaoPolos::responsavelNome($e),
                'tem_ficha'        => $fichas->has($e->id),
                'central_promocao' => $fichas[$e->id] ?? null,
                // O que o ML leu hoje cedo (08:50), quando a leitura é fresca.
                'ml'               => $leitura && $leitura->fresca() && $leitura->central_promocao !== null
                    ? ['em_cp' => (bool) $leitura->central_promocao, 'lido_em' => $leitura->verificado_em?->format('d/m H:i')]
                    : null,
                'dia_semana'       => $dia,
                'dia_label'        => $dia === null ? null : self::DIAS[$dia],
                'ultima'           => $ultima ? [
                    'data'  => $ultima->data->format('d/m'),
                    'em_cp' => $ultima->em_cp,
                    'texto' => $ultima->texto,
                    'por'   => $ultima->usuario?->name,
                ] : null,
            ];

            $conf = $doDia[$e->id] ?? null;
            if ($conf !== null) {
                $card['conferencia'] = [
                    'por'              => $conf->usuario?->name ?? 'Usuário removido',
                    'hora'             => $conf->conferido_em?->setTimezone(self::TZ)->format('H:i'),
                    'em_cp'            => $conf->em_cp,
                    'texto'            => $conf->texto,
                    'ficha_atualizada' => $conf->ficha_atualizada,
                    'proxima'          => $dia === null ? null : self::proximaOcorrencia($dia, $hoje)->format('d/m'),
                ];
                $feitas[] = $card;
                continue;
            }

            $sit = $this->situacao($dia, $hoje, $ultima?->data?->toDateString(), $a?->updated_at?->toDateString());
            if ($sit === null) {
                $proxima              = $dia === null ? null : ($dia === $diaHoje ? $hoje : self::proximaOcorrencia($dia, $hoje));
                $card['situacao']     = $dia === null ? FilaRevisaoPolos::SITUACAO_SEM_AGENDA : FilaRevisaoPolos::SITUACAO_EM_DIA;
                $card['proxima']      = $proxima?->format('d/m');
                $card['proxima_iso']  = $proxima?->toDateString();
                $emDia[]              = $card;
                continue;
            }

            $card['situacao']    = $sit['situacao'];
            $card['dias_atraso'] = $sit['dias_atraso'];
            $pendentes[]         = $card;
        }

        $ordem = [FilaRevisaoPolos::SITUACAO_ATRASADA => 0, FilaRevisaoPolos::SITUACAO_AGENDA => 1, FilaRevisaoPolos::SITUACAO_SEM_AGENDA => 2];
        usort($pendentes, fn ($a, $b) => $ordem[$a['situacao']] <=> $ordem[$b['situacao']]
            ?: ($b['dias_atraso'] ?? 0) <=> ($a['dias_atraso'] ?? 0)
            ?: strcasecmp($a['nome'], $b['nome']));
        usort($feitas, fn ($a, $b) => strcmp((string) $b['conferencia']['hora'], (string) $a['conferencia']['hora']));
        usort($emDia, fn ($a, $b) => strcmp((string) $a['proxima_iso'], (string) $b['proxima_iso']) ?: strcasecmp($a['nome'], $b['nome']));

        $contar = fn (string $s) => count(array_filter($pendentes, fn ($c) => $c['situacao'] === $s));

        return [
            'hoje' => [
                'data'          => $hoje->format('d/m/Y'),
                'dia_semana'    => [1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado', 7 => 'Domingo'][$hoje->dayOfWeekIso],
                'fim_de_semana' => $diaHoje === null,
            ],
            'resumo' => [
                'para_conferir' => count($pendentes),
                'atrasadas'     => $contar(FilaRevisaoPolos::SITUACAO_ATRASADA),
                'agenda_hoje'   => $contar(FilaRevisaoPolos::SITUACAO_AGENDA),
                'sem_agenda'    => $contar(FilaRevisaoPolos::SITUACAO_SEM_AGENDA),
                'feitas'        => count($feitas),
                'total_dia'     => count($pendentes) + count($feitas),
                'carteira'      => $empresas->count(),
                'em_cp'         => $fichas->filter(fn ($v) => $v === 'Sim')->count(),
            ],
            'pendentes' => $pendentes,
            'feitas'    => $feitas,
            'em_dia'    => $emDia,
        ];
    }

    /**
     * A agenda do conferente, uma linha por empresa — a aba "Agenda".
     *
     * @return list<array{id:int, nome:string, fase:?string, carteira:?string, central_promocao:?string, dia_semana:?int}>
     */
    public function linhasDaAgenda(int $conferenteId): array
    {
        $empresas = $this->carteira($conferenteId);
        $ids      = $empresas->pluck('id')->all();
        $dias     = PolosAgendaCp::whereIn('mlb_empresa_id', $ids)->pluck('dia_semana', 'mlb_empresa_id');
        $fichas   = MlbImplementacao::whereIn('empresa_id', $ids)->pluck('central_promocao', 'empresa_id');

        return $empresas->map(fn (MlbEmpresa $e) => [
            'id'               => $e->id,
            'nome'             => $e->nome,
            'fase'             => $e->fase,
            'carteira'         => FilaRevisaoPolos::responsavelNome($e),
            'central_promocao' => $fichas[$e->id] ?? null,
            'dia_semana'       => isset($dias[$e->id]) ? (int) $dias[$e->id] : null,
        ])->values()->all();
    }

    /**
     * A última conferência de cada empresa ANTES do dia (a do próprio dia é a "feita").
     *
     * @param  list<int>  $ids
     * @return Collection<int, PolosConferenciaCp>  por mlb_empresa_id
     */
    public function ultimasAntesDe(array $ids, string $iso): Collection
    {
        if ($ids === []) {
            return collect();
        }

        // Uma conferência por empresa por dia e sempre com o dia de hoje: o maior id é a mais recente.
        return PolosConferenciaCp::with('usuario:id,name')
            ->whereIn('id', fn ($q) => $q->from('polos_conferencias_cp')->selectRaw('MAX(id)')
                ->whereIn('mlb_empresa_id', $ids)->where('data', '<', $iso)->groupBy('mlb_empresa_id'))
            ->get()
            ->keyBy('mlb_empresa_id');
    }

    // ═══ Gravação ═══

    /**
     * Registra a conferência do dia (de novo no mesmo dia = corrige). "Está em CP" sobe a ficha
     * para "Sim" — nunca rebaixa; empresa sem ficha só registra a conferência.
     */
    public function registrar(MlbEmpresa $empresa, User $user, bool $emCp, ?string $texto, CarbonInterface $agora): PolosConferenciaCp
    {
        $texto = trim((string) $texto);
        $dia   = $agora->copy()->setTimezone(self::TZ)->toDateString();

        return DB::transaction(function () use ($empresa, $user, $emCp, $texto, $agora, $dia) {
            $conf = PolosConferenciaCp::where('mlb_empresa_id', $empresa->id)->whereDate('data', $dia)->lockForUpdate()->first()
                ?? new PolosConferenciaCp(['mlb_empresa_id' => $empresa->id, 'data' => $dia]);

            $mudouFicha = false;
            if ($emCp) {
                $ficha = MlbImplementacao::where('empresa_id', $empresa->id)->lockForUpdate()->first();
                if ($ficha !== null && $ficha->central_promocao !== 'Sim') {
                    $anterior                = $ficha->central_promocao;
                    $ficha->central_promocao = 'Sim';
                    $ficha->save();
                    $mudouFicha = true;

                    activity('implementacao')
                        ->causedBy($user)
                        ->withProperties([
                            'empresa'  => $empresa->nome,
                            'mudancas' => ['central_promocao' => ['anterior' => $anterior, 'novo' => 'Sim']],
                            'origem'   => 'conferencia_cp',
                        ])
                        ->log('[Onboarding] Central de Promoção = "Sim" — conferência de CP de "' . $empresa->nome . '"');
                }
            }

            $conf->fill([
                'user_id'          => $user->id,
                'conferido_em'     => $agora,
                'em_cp'            => $emCp,
                // Corrigir a conferência do dia não apaga que ela já mudou a ficha.
                'ficha_atualizada' => $mudouFicha || ($conf->exists && $conf->ficha_atualizada),
                'texto'            => $texto !== '' ? $texto : null,
            ])->save();

            activity('polos')
                ->causedBy($user)
                ->performedOn($empresa)
                ->withProperties(['data' => $dia, 'em_cp' => $emCp, 'ficha_atualizada' => $mudouFicha])
                ->log("[Polos] Conferência de CP feita (empresa {$empresa->id} — {$empresa->nome}): "
                    . ($emCp ? 'está' : 'não está') . ' na Central de Promoções');

            return $conf;
        });
    }

    /** Desfaz a conferência do dia. A ficha continua como está (não rebaixa). */
    public function desfazer(MlbEmpresa $empresa, User $user, CarbonInterface $agora): bool
    {
        $dia      = $agora->copy()->setTimezone(self::TZ)->toDateString();
        $apagadas = PolosConferenciaCp::where('mlb_empresa_id', $empresa->id)->whereDate('data', $dia)->delete();

        if ($apagadas > 0) {
            activity('polos')
                ->causedBy($user)
                ->performedOn($empresa)
                ->withProperties(['data' => $dia])
                ->log("[Polos] Conferência de CP desfeita (empresa {$empresa->id} — {$empresa->nome})");
        }

        return $apagadas > 0;
    }

    /**
     * Grava a agenda de um conferente. Só mexe nas empresas das carteiras dele; dia null limpa.
     *
     * @param  array<int|string, int|null>  $dias  mlb_empresa_id → dia_semana (0–4) ou null
     * @return array{alteradas:int, ignoradas:int}
     */
    public function salvarAgenda(int $conferenteId, array $dias, User $user): array
    {
        $carteira  = $this->carteira($conferenteId)->keyBy('id');
        $atuais    = PolosAgendaCp::whereIn('mlb_empresa_id', $carteira->keys())->get()->keyBy('mlb_empresa_id');
        $alteradas = 0;
        $ignoradas = 0;

        DB::transaction(function () use ($dias, $carteira, $atuais, $user, &$alteradas, &$ignoradas) {
            foreach ($dias as $empresaId => $dia) {
                $empresaId = (int) $empresaId;
                if (! $carteira->has($empresaId)) {
                    $ignoradas++;
                    continue;
                }

                $atual = $atuais[$empresaId] ?? null;
                if ($dia === null) {
                    if ($atual) {
                        $atual->delete();
                        $alteradas++;
                    }
                    continue;
                }

                $dia = (int) $dia;
                if ($atual && (int) $atual->dia_semana === $dia) {
                    continue;
                }

                PolosAgendaCp::updateOrCreate(
                    ['mlb_empresa_id' => $empresaId],
                    ['dia_semana' => $dia, 'definido_por' => $user->id],
                );
                $alteradas++;
            }
        });

        if ($alteradas > 0) {
            activity('polos')
                ->causedBy($user)
                ->withProperties(['conferente_id' => $conferenteId, 'alteradas' => $alteradas])
                ->log("[Polos] Agenda da conferência de CP de {$conferenteId}: {$alteradas} empresa(s) alterada(s)");
        }

        return ['alteradas' => $alteradas, 'ignoradas' => $ignoradas];
    }

    // ═══ Apoio ═══

    /** Data pura (meia-noite em UTC) — conta de dias sem fuso no caminho. */
    private static function data(string $ymd): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10), 'UTC');
    }
}
