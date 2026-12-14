<?php

namespace App\Services\Polos;

use App\Models\MlbEmpresa;
use App\Models\PolosAgendaRevisao;
use App\Models\PolosAgendaCp;
use App\Models\PolosComentario;
use App\Models\PolosConferenciaCp;
use App\Models\PolosPendenciaConta;
use App\Models\PolosPendenciaContaEvento;
use App\Models\PolosReuniaoMes;
use App\Models\PolosRevisao;
use App\Models\Ppa;
use App\Models\PpaTask;
use App\Models\User;
use App\Support\CustId;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * Relatório diário dos Polos (TKT-0056, DEV-101): o que cada pessoa da equipe devia fazer no
 * dia, o que fez e o que ficou para trás. Só lê o que o sistema já registra; ninguém preenche
 * nada para esta tela.
 *
 * O que não é óbvio:
 *  - **Fila de revisão (Elvis, Jhonatan)**: previsto e feito são os MESMOS da "Minha fila de
 *    hoje" (FilaRevisaoPolos::montar): previstas = as da fila do dia (agenda + atrasadas + sem
 *    agenda) + as revisadas no dia; feitas = as revisadas no dia. Por isso, para hoje, os
 *    números batem com o "X de Y" que o analista vê na fila dele.
 *  - **Feita sem comentário** conta como feita (a fila também a tira da lista), mas a linha
 *    mostra quantas foram marcadas sem comentário — o ticket pede o comentário salvo.
 *  - **Analista de Conta (Bruno)**: previstas = as pendências na lista do dia dele
 *    (planejadas até o dia, ou atrasadas sem dia planejado) + as concluídas no dia; feitas = as
 *    concluídas no dia. Dia anterior: o estado da pendência NAQUELE dia é refeito pelos eventos
 *    (status, dia planejado e prazo mudam depois e o histórico guarda o "de").
 *  - **Dias anteriores** usam a agenda e a carteira de HOJE: o sistema não guarda o histórico
 *    da agenda nem do responsável. Mudou a carteira, muda o passado da tela.
 *  - **"Ficaram para trás"** = previstas não feitas no dia. Inclui as que venceram no próprio
 *    dia (atraso 0, amarelo): a tarefa segue na lista, com o atraso contando, até ser feita.
 *  - **Conferência de CP (Benedita, Carol)**: previsto e feito da agenda semanal de
 *    ConferenciaCpPolos, com a mesma conta da Fila; cada carteira só é cobrada a partir do dia
 *    em que ganhou quem confere.
 *  - **O que foi feito** junta revisões, comentários, reunião do mês, ADS marcado à mão,
 *    tarefas de PPA (activity_log), as ações nas pendências e as conferências de CP. Mudanças
 *    feitas direto na Adman (orçamento, ROAS, campanha) não ficam registradas no sistema e por
 *    isso não aparecem.
 */
class RelatorioDiarioPolos
{
    public const FONTE_FILA           = 'fila';
    public const FONTE_ANALISTA_CONTA = 'analista_conta';
    public const FONTE_CP             = 'cp';

    /** Tipos do "o que foi feito", na ordem da legenda. */
    public const TIPOS = [
        'revisao'    => 'Revisão',
        'comentario' => 'Comentário',
        'reuniao'    => 'Reunião',
        'ads'        => 'ADS',
        'ppa'        => 'PPA',
        'pendencia'  => 'Pendência',
        'cp'         => 'CP',
        'chamado'    => 'Chamado',
    ];

    /** Primeiro dia com fila de revisão (a Seg A do protótipo): antes dele não há o que mostrar. */
    public const PRIMEIRO_DIA = FilaRevisaoPolos::CICLO_INICIO_PADRAO;

    private const TZ = 'America/Sao_Paulo';

    private const DIAS_SEMANA = [1 => 'Segunda', 2 => 'Terça', 3 => 'Quarta', 4 => 'Quinta', 5 => 'Sexta', 6 => 'Sábado', 7 => 'Domingo'];

    public function __construct(private FilaRevisaoPolos $fila, private ConferenciaCpPolos $cp) {}

    /**
     * A tela de um dia.
     *
     * @return array{dia: array, resumo: array, pessoas: list<array>, atrasos: list<array>, tipos: array<string,string>}
     */
    public function montar(CarbonInterface $dia, ?CarbonInterface $agora = null): array
    {
        $agora = CarbonImmutable::parse(($agora ?? now())->toDateTimeString(), self::TZ);
        $dia   = CarbonImmutable::parse($dia->toDateString(), self::TZ)->startOfDay();

        $roster = $this->fila->roster();
        [$linhasFila, $atrasosFila]   = $this->daFila($dia, $roster);
        [$linhasConta, $atrasosConta] = $this->doAnalistaDeConta($dia);
        [$linhasCp, $atrasosCp]       = $this->daConferenciaCp($dia, $roster);

        $pessoas = [...$linhasFila, ...$linhasConta, ...$linhasCp];
        $this->distribuirFeitos($pessoas, $dia);

        $atrasos = [...$atrasosFila, ...$atrasosConta, ...$atrasosCp];
        usort($atrasos, fn (array $a, array $b) => $b['dias'] <=> $a['dias']
            ?: strcmp((string) $a['previsto_para_iso'], (string) $b['previsto_para_iso'])
            ?: strcasecmp($a['empresa']['nome'], $b['empresa']['nome']));

        $previstas = array_sum(array_column($pessoas, 'previstas'));
        $feitas    = array_sum(array_column($pessoas, 'feitas'));

        return [
            'dia'     => $this->cabecalho($dia, $agora),
            'resumo'  => [
                'previstas' => $previstas,
                'feitas'    => $feitas,
                'pct'       => $previstas > 0 ? (int) round($feitas / $previstas * 100) : null,
                'para_tras' => count($atrasos),
            ],
            'pessoas' => $pessoas,
            'atrasos' => $atrasos,
            'tipos'   => self::TIPOS,
        ];
    }

    // ═══ Fila de revisão ═══

    /**
     * Uma linha por analista da fila e o que ficou para trás de cada um.
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function daFila(CarbonImmutable $dia, Collection $roster): array
    {
        $roster = $roster->filter(fn (MlbEmpresa $e) => FilaRevisaoPolos::responsavelId($e) !== null);
        if ($roster->isEmpty()) {
            return [[], []];
        }

        $ids      = $roster->pluck('id')->all();
        $inicio   = FilaRevisaoPolos::cicloInicio();
        $diaCiclo = FilaRevisaoPolos::diaDoCiclo($dia, $inicio);
        $iso      = $dia->toDateString();

        $agenda = PolosAgendaRevisao::whereIn('mlb_empresa_id', $ids)->pluck('dia_ciclo', 'mlb_empresa_id');
        // Última revisão ANTES do dia: a do próprio dia é a "feita" e não pode tirar a empresa da fila.
        $ultimas = PolosRevisao::whereIn('mlb_empresa_id', $ids)
            ->where('data', '<', $iso)
            ->selectRaw('mlb_empresa_id, MAX(data) as ultima')
            ->groupBy('mlb_empresa_id')
            ->pluck('ultima', 'mlb_empresa_id');
        $doDia = PolosRevisao::with('comentario:id,cust_id,texto')
            ->whereIn('mlb_empresa_id', $ids)
            ->whereDate('data', $iso)
            ->get()
            ->keyBy('mlb_empresa_id');
        // Comentário escrito no dia direto no Faturamento Polos também vale como "comentário salvo".
        $custsComentados = PolosComentario::whereBetween('created_at', [$dia, $dia->endOfDay()])
            ->pluck('cust_id')->map(fn ($c) => CustId::normaliza((string) $c))->flip();

        $linhas  = [];
        $atrasos = [];
        foreach ($roster->groupBy(fn (MlbEmpresa $e) => FilaRevisaoPolos::responsavelId($e)) as $analistaId => $carteira) {
            $linha = $this->linha((int) $analistaId, FilaRevisaoPolos::responsavelNome($carteira->first()) ?? "Usuário {$analistaId}",
                self::FONTE_FILA, 'Empresas da agenda da Fila de revisão');
            $linha['carteira'] = $carteira->count();

            foreach ($carteira as $e) {
                $revisao = $doDia[$e->id] ?? null;
                if ($revisao !== null) {
                    $linha['previstas']++;
                    $linha['feitas']++;
                    $cust = CustId::normaliza((string) $e->cust_id);
                    if ($revisao->comentario === null && ! isset($custsComentados[$cust])) {
                        $linha['sem_comentario']++;
                    }
                    continue;
                }

                if ($diaCiclo === null) {
                    continue; // fim de semana: sem fila
                }
                $dc  = isset($agenda[$e->id]) ? (int) $agenda[$e->id] : null;
                $sit = $this->fila->situacao($dc, $dia, $inicio, $ultimas[$e->id] ?? null);
                if ($sit === null) {
                    continue;
                }

                $linha['previstas']++;
                $linha['para_tras']++;

                $previstoPara = match ($sit['situacao']) {
                    FilaRevisaoPolos::SITUACAO_ATRASADA => $dia->subDays((int) $sit['dias_atraso']),
                    FilaRevisaoPolos::SITUACAO_AGENDA   => $dia,
                    default                             => null, // sem agenda: aparece todo dia
                };
                $atrasos[] = $this->atraso($e, $linha, $sit['situacao'] === FilaRevisaoPolos::SITUACAO_SEM_AGENDA
                    ? 'Revisão quinzenal (sem dia na agenda)' : 'Revisão quinzenal', null, $previstoPara, $dia);
            }

            $linhas[] = $linha;
        }

        usort($linhas, fn ($a, $b) => strcasecmp($a['nome'], $b['nome']));

        return [$linhas, $atrasos];
    }

    // ═══ Analista de Conta ═══

    /**
     * Uma linha por Analista de Conta com pendência prevista ou concluída no dia. O estado de
     * cada pendência no fim do dia é refeito pelos eventos (ver estadoNoFimDoDia()).
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function doAnalistaDeConta(CarbonImmutable $dia): array
    {
        $fim = $dia->endOfDay();

        $pendencias = PolosPendenciaConta::with(['empresa:id,nome,cust_id', 'analista:id,name', 'eventos.usuario:id,name'])
            ->where('created_at', '<=', $fim)
            ->where(fn ($q) => $q->whereNotIn('status', PolosPendenciaConta::ENCERRADAS)
                ->orWhere('updated_at', '>=', $dia)
                ->orWhere('concluida_em', '>=', $dia))
            ->get()
            ->filter(fn (PolosPendenciaConta $p) => $p->empresa !== null);

        $linhas  = [];
        $atrasos = [];
        // `$uid` 0 = sem responsável (ninguém planejou nem pegou a pendência).
        $linhaDe = function (int $uid, string $nome) use (&$linhas): void {
            $linhas[$uid] ??= $this->linha($uid === 0 ? null : $uid, $nome, self::FONTE_ANALISTA_CONTA, 'Pendências do Analista de Conta');
        };

        foreach ($pendencias as $p) {
            $estado = self::estadoNoFimDoDia($p, $dia);

            if ($estado['concluida_no_dia'] !== null) {
                [$uid, $nome] = $estado['concluida_no_dia'];
                $linhaDe($uid, $nome);
                $linhas[$uid]['previstas']++;
                $linhas[$uid]['feitas']++;
                continue;
            }

            if (in_array($estado['status'], PolosPendenciaConta::ENCERRADAS, true)) {
                continue;
            }

            $planejada = $estado['data_planejada'];
            $prazo     = $estado['prazo'];
            $previstoPara = match (true) {
                $planejada !== null && $planejada <= $dia->toDateString() => $planejada,
                $planejada === null && $prazo !== null && $prazo < $dia->toDateString() => $prazo,
                default => null,
            };
            if ($previstoPara === null) {
                continue; // não estava na lista do dia
            }

            $uid = $p->analista_id === null ? 0 : (int) $p->analista_id;
            $linhaDe($uid, $p->analista?->name ?? 'Sem responsável');
            $linhas[$uid]['previstas']++;
            $linhas[$uid]['para_tras']++;

            $atrasos[] = $this->atraso($p->empresa, $linhas[$uid], PolosPendenciaConta::TIPOS[$p->tipo] ?? $p->tipo, $p,
                CarbonImmutable::parse($previstoPara, self::TZ), $dia);
        }

        $linhas = array_values($linhas);
        usort($linhas, fn ($a, $b) => ($a['id'] === null) <=> ($b['id'] === null) ?: strcasecmp($a['nome'], $b['nome']));

        return [$linhas, $atrasos];
    }

    /**
     * Status, dia planejado e prazo da pendência no fim do dia, e quem a concluiu no dia (se
     * concluiu e ela ainda estava concluída no fim do dia).
     *
     * Volta no tempo pelos eventos: o primeiro evento DEPOIS do dia guarda, em `de`, o valor que
     * valia no fim do dia; sem evento depois, vale o atual. Pendência criada antes do registro
     * de eventos de planejamento (fatia 2 do TKT-0035) cai no valor atual — o melhor que há.
     *
     * @return array{status: string, data_planejada: ?string, prazo: ?string, concluida_no_dia: ?array{0:int, 1:string}}
     */
    public static function estadoNoFimDoDia(PolosPendenciaConta $p, CarbonInterface $dia): array
    {
        $inicio = CarbonImmutable::parse($dia->toDateString(), self::TZ)->startOfDay();
        $fim    = $inicio->endOfDay();
        $depois = fn (PolosPendenciaContaEvento $ev) => $ev->created_at !== null && $ev->created_at->greaterThan($fim);

        $status    = $p->status;
        $planejada = $p->data_planejada?->toDateString();
        $prazo     = $p->prazo?->toDateString();

        $mudouStatus = $p->eventos->first(fn ($ev) => in_array($ev->tipo, [PolosPendenciaContaEvento::STATUS, PolosPendenciaContaEvento::CONCLUIDA], true) && $depois($ev));
        if ($mudouStatus !== null && $mudouStatus->de !== null) {
            $status = $mudouStatus->de;
        }

        $mudouDia = $p->eventos->first(fn ($ev) => in_array($ev->tipo, [PolosPendenciaContaEvento::DATA_PLANEJADA, PolosPendenciaContaEvento::REPROGRAMADA], true) && $depois($ev));
        if ($mudouDia !== null) {
            $planejada = $mudouDia->tipo === PolosPendenciaContaEvento::REPROGRAMADA
                ? ($mudouDia->meta['data_planejada_de'] ?? null)
                : $mudouDia->de;
        }

        $mudouPrazo = $p->eventos->first(fn ($ev) => $ev->tipo === PolosPendenciaContaEvento::REPROGRAMADA && $depois($ev));
        if ($mudouPrazo !== null) {
            $prazo = $mudouPrazo->de;
        }

        $concluida = null;
        if ($status === PolosPendenciaConta::STATUS_CONCLUIDA) {
            $ev = $p->eventos->last(fn ($ev) => $ev->tipo === PolosPendenciaContaEvento::CONCLUIDA
                && $ev->created_at !== null && $ev->created_at->betweenIncluded($inicio, $fim));
            if ($ev !== null) {
                $concluida = [(int) $ev->user_id, $ev->usuario?->name ?? 'Usuário removido'];
            }
        }

        return [
            'status'           => $status,
            'data_planejada'   => $planejada ? substr($planejada, 0, 10) : null,
            'prazo'            => $prazo ? substr($prazo, 0, 10) : null,
            'concluida_no_dia' => $concluida,
        ];
    }

    // ═══ Conferência de CP ═══

    /**
     * Uma linha por quem confere CP e o que ficou para trás de cada um. A carteira só entra a
     * partir do dia em que ganhou quem confere (antes disso não havia o que cobrar).
     *
     * @return array{0: list<array>, 1: list<array>}
     */
    private function daConferenciaCp(CarbonImmutable $dia, Collection $roster): array
    {
        $iso         = $dia->toDateString();
        $atribuicoes = array_filter(ConferenciaCpPolos::atribuicoes(), fn (array $a) => $a['desde'] <= $iso);
        if ($atribuicoes === []) {
            return [[], []];
        }

        $empresas = $roster->filter(fn (MlbEmpresa $e) => ConferenciaCpPolos::conferenteDe($e, $atribuicoes) !== null);
        $ids      = $empresas->pluck('id')->all();
        $agenda   = PolosAgendaCp::whereIn('mlb_empresa_id', $ids)->get()->keyBy('mlb_empresa_id');
        $ultimas  = $this->cp->ultimasAntesDe($ids, $iso);
        $doDia    = PolosConferenciaCp::whereIn('mlb_empresa_id', $ids)->whereDate('data', $iso)->pluck('id', 'mlb_empresa_id');
        $nomes    = User::whereIn('id', array_column($atribuicoes, 'conferente'))->pluck('name', 'id');
        $donos    = collect($this->fila->analistas())->pluck('nome', 'id');
        $fimDeSemana = ConferenciaCpPolos::diaDaSemana($dia) === null;

        $linhas  = [];
        $atrasos = [];
        foreach ($atribuicoes as $dono => $a) {
            $uid = $a['conferente'];
            $linhas[$uid] ??= $this->linha($uid, $nomes[$uid] ?? "Usuário {$uid}", self::FONTE_CP, 'Conferência de CP');
            $linhas[$uid]['donos'][] = $donos[$dono] ?? "Usuário {$dono}";
        }

        foreach ($empresas as $e) {
            $uid = ConferenciaCpPolos::conferenteDe($e, $atribuicoes);
            $linhas[$uid]['carteira'] = ($linhas[$uid]['carteira'] ?? 0) + 1;

            if (isset($doDia[$e->id])) {
                $linhas[$uid]['previstas']++;
                $linhas[$uid]['feitas']++;
                continue;
            }
            if ($fimDeSemana) {
                continue;
            }

            $a   = $agenda[$e->id] ?? null;
            $sit = $this->cp->situacao($a ? (int) $a->dia_semana : null, $dia, ($ultimas[$e->id] ?? null)?->data?->toDateString(), $a?->updated_at?->toDateString());
            if ($sit === null) {
                continue;
            }

            $linhas[$uid]['previstas']++;
            $linhas[$uid]['para_tras']++;
            $previstoPara = match ($sit['situacao']) {
                FilaRevisaoPolos::SITUACAO_ATRASADA => $dia->subDays((int) $sit['dias_atraso']),
                FilaRevisaoPolos::SITUACAO_AGENDA   => $dia,
                default                             => null,
            };
            $atrasos[] = $this->atraso($e, $linhas[$uid], $sit['situacao'] === FilaRevisaoPolos::SITUACAO_SEM_AGENDA
                ? 'Conferência de CP (sem dia na agenda)' : 'Conferência de CP', null, $previstoPara, $dia);
        }

        foreach ($linhas as &$l) {
            $l['descricao'] = 'Conferência de CP · carteira de ' . implode(' e ', $l['donos']);
            unset($l['donos']);
        }
        unset($l);

        $linhas = array_values($linhas);
        usort($linhas, fn ($a, $b) => strcasecmp($a['nome'], $b['nome']));

        return [$linhas, $atrasos];
    }

    // ═══ O que foi feito ═══

    /**
     * Junta o que cada pessoa das linhas fez no dia e põe na linha certa: as ações nas
     * pendências vão para a linha do Analista de Conta da pessoa, as conferências de CP para a
     * linha de CP; o resto, para a primeira linha dela (a da fila, quando há mais de uma).
     *
     * @param  list<array>  $pessoas
     */
    private function distribuirFeitos(array &$pessoas, CarbonImmutable $dia): void
    {
        $ids = array_values(array_unique(array_filter(array_column($pessoas, 'id'))));
        if ($ids === []) {
            return;
        }

        $porUsuario = $this->feitosDoDia($ids, $dia);

        // Tipo do item → a linha da fonte dele, quando a pessoa tem essa linha.
        $fonteDoTipo = ['pendencia' => self::FONTE_ANALISTA_CONTA, 'cp' => self::FONTE_CP];
        $primeira    = [];
        $daFonte     = [];
        foreach ($pessoas as $i => $p) {
            if ($p['id'] === null) {
                continue;
            }
            $primeira[$p['id']] ??= $i;
            $daFonte[$p['fonte']][$p['id']] ??= $i;
        }

        foreach ($porUsuario as $uid => $itens) {
            foreach ($itens as $item) {
                $fonte = $fonteDoTipo[$item['tipo']] ?? null;
                $i     = $fonte !== null && isset($daFonte[$fonte][$uid]) ? $daFonte[$fonte][$uid] : ($primeira[$uid] ?? null);
                if ($i !== null) {
                    $pessoas[$i]['feito'][] = $item;
                }
            }
        }

        foreach ($pessoas as &$p) {
            usort($p['feito'], fn ($a, $b) => strcmp($b['em'], $a['em']));
        }
        unset($p);
    }

    /**
     * Tudo o que as pessoas registraram no dia, por usuário.
     *
     * @param  list<int>  $ids
     * @return array<int, list<array{em:string, hora:string, tipo:string, tipo_label:string, empresa:?array, texto:string, alerta:bool}>>
     */
    private function feitosDoDia(array $ids, CarbonImmutable $dia): array
    {
        $inicio = $dia->startOfDay();
        $fim    = $dia->endOfDay();
        $out    = [];
        $add    = function (int $uid, ?CarbonInterface $em, string $tipo, ?MlbEmpresa $empresa, string $texto, bool $alerta = false) use (&$out) {
            $em = $em ? CarbonImmutable::parse($em->toDateTimeString(), self::TZ) : null;
            $out[$uid][] = [
                'em'         => $em?->toDateTimeString() ?? '',
                'hora'       => $em?->format('H:i') ?? '',
                'tipo'       => $tipo,
                'tipo_label' => self::TIPOS[$tipo],
                'empresa'    => $empresa ? ['id' => $empresa->id, 'nome' => $empresa->nome] : null,
                'texto'      => trim($texto),
                'alerta'     => $alerta,
            ];
        };
        $empresaDoCust = $this->empresasPorCust();

        // Revisões do dia (com o comentário gravado junto, quando houve).
        $revisoes = PolosRevisao::with(['empresa:id,nome,cust_id', 'comentario:id,texto'])
            ->whereIn('user_id', $ids)->whereDate('data', $dia->toDateString())->get();
        $comentariosDasRevisoes = $revisoes->pluck('polos_comentario_id')->filter()->flip();
        $comentariosDoDia = PolosComentario::whereIn('user_id', $ids)->whereBetween('created_at', [$inicio, $fim])->orderBy('id')->get();
        $custComComentario = $comentariosDoDia->map(fn ($c) => CustId::normaliza((string) $c->cust_id))->flip();

        foreach ($revisoes as $r) {
            $temComentario = $r->comentario !== null || isset($custComComentario[CustId::normaliza((string) $r->empresa?->cust_id)]);
            $add((int) $r->user_id, $r->revisado_em, 'revisao', $r->empresa,
                $r->comentario?->texto ?? ($temComentario ? 'Revisão marcada (comentário salvo à parte).' : 'Revisão marcada sem comentário.'),
                ! $temComentario);
        }

        foreach ($comentariosDoDia as $c) {
            if (isset($comentariosDasRevisoes[$c->id])) {
                continue;
            }
            $add((int) $c->user_id, $c->created_at, 'comentario', $empresaDoCust[CustId::normaliza((string) $c->cust_id)] ?? null, (string) $c->texto);
        }

        PolosReuniaoMes::whereIn('user_id', $ids)->where('feita', true)->whereBetween('marcado_em', [$inicio, $fim])->get()
            ->each(fn ($r) => $add((int) $r->user_id, $r->marcado_em, 'reuniao', $empresaDoCust[CustId::normaliza((string) $r->cust_id)] ?? null, 'Reunião do mês feita.'));

        // ADS marcado à mão no Faturamento Polos (TKT-0003). O que muda direto na Adman não passa por aqui.
        Activity::query()->where('log_name', 'polos')->where('causer_type', (new User)->getMorphClass())->whereIn('causer_id', $ids)
            ->where('description', 'like', '[Polos] ADS de %')->whereBetween('created_at', [$inicio, $fim])->get()
            ->each(function (Activity $a) use ($add) {
                $empresa = $a->subject_type === (new MlbEmpresa)->getMorphClass() ? MlbEmpresa::find($a->subject_id, ['id', 'nome']) : null;
                $de      = $a->properties['de'] ?? null;
                $para    = $a->properties['para'] ?? null;
                $add((int) $a->causer_id, $a->created_at, 'ads', $empresa, $de && $para ? "ADS: {$de} → {$para}." : 'ADS alterado.');
            });

        $this->ppaDoDia($ids, $inicio, $fim, $add);

        // Conferências de CP do dia.
        PolosConferenciaCp::with('empresa:id,nome')->whereIn('user_id', $ids)->whereDate('data', $dia->toDateString())->get()
            ->each(fn (PolosConferenciaCp $c) => $add((int) $c->user_id, $c->conferido_em, 'cp', $c->empresa,
                ($c->em_cp ? 'Conferiu: está na Central de Promoções' : 'Conferiu: não está na Central de Promoções')
                . ($c->ficha_atualizada ? ' (a ficha passou para "Sim")' : '')
                . ($c->texto ? ". {$c->texto}" : '.')));

        // Pendências do Analista de Conta: encaminhar (chamado) e o trabalho nelas.
        PolosPendenciaContaEvento::with('pendencia.empresa:id,nome')
            ->whereIn('user_id', $ids)
            ->whereIn('tipo', [PolosPendenciaContaEvento::CRIADA, PolosPendenciaContaEvento::CONCLUIDA, PolosPendenciaContaEvento::STATUS, PolosPendenciaContaEvento::COMENTARIO])
            ->whereBetween('created_at', [$inicio, $fim])
            ->orderBy('id')
            ->get()
            ->each(function (PolosPendenciaContaEvento $ev) use ($add) {
                $p = $ev->pendencia;
                if ($p === null || ($ev->tipo === PolosPendenciaContaEvento::STATUS && ($ev->meta['automatico'] ?? false))) {
                    return;
                }
                $tipo  = PolosPendenciaConta::TIPOS[$p->tipo] ?? $p->tipo;
                $texto = match ($ev->tipo) {
                    PolosPendenciaContaEvento::CRIADA     => "Encaminhou ao Analista de Conta: {$tipo}. " . $p->descricao,
                    PolosPendenciaContaEvento::CONCLUIDA  => "Concluiu: {$tipo}. " . (string) $ev->texto,
                    PolosPendenciaContaEvento::STATUS     => "{$tipo}: " . (PolosPendenciaConta::STATUS[$ev->de] ?? $ev->de) . ' → ' . (PolosPendenciaConta::STATUS[$ev->para] ?? $ev->para)
                        . ($ev->texto ? ". {$ev->texto}" : '.'),
                    default                               => "Comentou ({$tipo}): " . (string) $ev->texto,
                };
                $add((int) $ev->user_id, $ev->created_at, $ev->tipo === PolosPendenciaContaEvento::CRIADA ? 'chamado' : 'pendencia', $p->empresa, $texto);
            });

        return $out;
    }

    /**
     * Tarefas de PPA mexidas no dia (activity_log da PpaTask), juntas por PPA: "3 tarefas
     * criadas · 1 concluída: título, título". Uma linha por PPA e pessoa, para o dia de quem monta
     * um plano de 30 tarefas não virar 30 linhas.
     *
     * @param  list<int>  $ids
     */
    private function ppaDoDia(array $ids, CarbonImmutable $inicio, CarbonImmutable $fim, callable $add): void
    {
        $logs = Activity::query()
            ->where('subject_type', (new PpaTask)->getMorphClass())
            ->where('causer_type', (new User)->getMorphClass())
            ->whereIn('causer_id', $ids)
            ->whereIn('event', ['created', 'updated', 'deleted'])
            ->whereBetween('created_at', [$inicio, $fim])
            ->orderBy('id')
            ->get();
        if ($logs->isEmpty()) {
            return;
        }

        $tarefas = PpaTask::whereIn('id', $logs->pluck('subject_id')->unique())->get(['id', 'ppa_id', 'title'])->keyBy('id');
        $grupos  = [];
        foreach ($logs as $a) {
            $attrs = $a->properties['attributes'] ?? [];
            $old   = $a->properties['old'] ?? [];
            $ppaId = (int) ($attrs['ppa_id'] ?? $old['ppa_id'] ?? $tarefas[$a->subject_id]->ppa_id ?? 0);
            if ($ppaId === 0) {
                continue;
            }
            $titulo = (string) ($attrs['title'] ?? $old['title'] ?? $tarefas[$a->subject_id]->title ?? '');
            $g      = &$grupos[$a->causer_id . ':' . $ppaId];
            $g ??= ['uid' => (int) $a->causer_id, 'ppa' => $ppaId, 'em' => $a->created_at, 'criadas' => [], 'concluidas' => [], 'outras' => 0, 'excluidas' => 0];
            $g['em'] = $a->created_at;
            match (true) {
                $a->event === 'created'                                         => $g['criadas'][$a->subject_id] = $titulo,
                $a->event === 'deleted'                                         => $g['excluidas']++,
                ($attrs['status'] ?? null) === 'done' && ($old['status'] ?? null) !== 'done' => $g['concluidas'][$a->subject_id] = $titulo,
                default                                                         => $g['outras']++,
            };
            unset($g);
        }

        $ppas = Ppa::with(['mlbEmpresa:id,nome', 'company:id,name'])->whereIn('id', array_column($grupos, 'ppa'))->get()->keyBy('id');
        foreach ($grupos as $g) {
            $ppa     = $ppas[$g['ppa']] ?? null;
            $partes  = array_filter([
                self::plural(count($g['criadas']), 'tarefa criada', 'tarefas criadas'),
                self::plural(count($g['concluidas']), 'concluída', 'concluídas'),
                self::plural($g['outras'], 'atualização', 'atualizações'),
                self::plural($g['excluidas'], 'excluída', 'excluídas'),
            ]);
            $titulos = array_slice(array_values(array_filter([...array_values($g['concluidas']), ...array_values($g['criadas'])])), 0, 3);
            $texto   = implode(' · ', $partes) . ($titulos !== [] ? ': ' . implode('; ', $titulos) : '.');
            $empresa = $ppa?->mlbEmpresa;
            if ($empresa === null && $ppa?->company) {
                // PPA de carteira: mostra o nome da empresa da carteira, sem link para os Polos.
                $texto = "{$ppa->company->name} — {$texto}";
            }
            $add($g['uid'], $g['em'], 'ppa', $empresa, $texto);
        }
    }

    // ═══ Apoio ═══

    /** Linha de uma pessoa, zerada. */
    private function linha(?int $id, string $nome, string $fonte, string $descricao): array
    {
        return [
            'chave'          => $fonte . ':' . ($id ?? 0),
            'id'             => $id,
            'nome'           => $nome,
            'fonte'          => $fonte,
            'descricao'      => $descricao,
            'previstas'      => 0,
            'feitas'         => 0,
            'para_tras'      => 0,
            'sem_comentario' => 0,
            'carteira'       => null,
            'feito'          => [],
        ];
    }

    /** Uma linha da aba "Atrasos e pendências". `$previstoPara` nulo = sem dia (conta como hoje). */
    private function atraso(MlbEmpresa $e, array $linha, string $previsto, ?PolosPendenciaConta $p, ?CarbonImmutable $previstoPara, CarbonImmutable $dia): array
    {
        $dias = $previstoPara === null ? 0 : max(0, intdiv($dia->startOfDay()->getTimestamp() - $previstoPara->startOfDay()->getTimestamp() + 3600, 86400));

        return [
            'chave'             => $linha['fonte'] . ':' . ($p?->id ?? 'e' . $e->id),
            'empresa'           => ['id' => $e->id, 'nome' => $e->nome],
            'responsavel'       => ['id' => $linha['id'], 'nome' => $linha['nome'], 'chave' => $linha['chave']],
            'fonte'             => $linha['fonte'],
            'previsto'          => $previsto,
            'detalhe'           => $p?->descricao,
            'pendencia_id'      => $p?->id,
            'previsto_para'     => $previstoPara?->format('d/m'),
            'previsto_para_iso' => $previstoPara?->toDateString(),
            'dias'              => $dias,
        ];
    }

    /** Cabeçalho e navegação entre dias. */
    private function cabecalho(CarbonImmutable $dia, CarbonImmutable $agora): array
    {
        $hoje = $agora->startOfDay();
        // "Ontem" para quem abre na segunda é a sexta: fim de semana não tem fila.
        $anteriorUtil = $hoje->subDay();
        while ($anteriorUtil->dayOfWeekIso > 5) {
            $anteriorUtil = $anteriorUtil->subDay();
        }
        $diaCiclo = FilaRevisaoPolos::diaDoCiclo($dia);

        return [
            'iso'            => $dia->toDateString(),
            'data'           => $dia->format('d/m/Y'),
            'dia_semana'     => self::DIAS_SEMANA[$dia->dayOfWeekIso],
            'ciclo'          => FilaRevisaoPolos::rotuloDoDia($diaCiclo),
            'fim_de_semana'  => $diaCiclo === null,
            'hoje'           => $dia->toDateString() === $hoje->toDateString(),
            'hoje_iso'       => $hoje->toDateString(),
            'ontem_iso'      => $anteriorUtil->toDateString(),
            'ontem_rotulo'   => $anteriorUtil->toDateString() === $hoje->subDay()->toDateString() ? 'Ontem' : self::DIAS_SEMANA[$anteriorUtil->dayOfWeekIso],
            'primeiro_iso'   => self::PRIMEIRO_DIA,
        ];
    }

    /** cust_id normalizado → empresa Polos (a não arquivada primeiro). */
    private function empresasPorCust(): array
    {
        return MlbEmpresa::query()->whereNotNull('cust_id')->orderByRaw('arquivado_em IS NOT NULL')->orderBy('id')
            ->get(['id', 'nome', 'cust_id', 'arquivado_em'])
            ->reduce(function (array $mapa, MlbEmpresa $e) {
                $cust = CustId::normaliza((string) $e->cust_id);
                if ($cust !== '' && ! isset($mapa[$cust])) {
                    $mapa[$cust] = $e;
                }

                return $mapa;
            }, []);
    }

    private static function plural(int $n, string $um, string $varios): ?string
    {
        return $n === 0 ? null : $n . ' ' . ($n === 1 ? $um : $varios);
    }
}
