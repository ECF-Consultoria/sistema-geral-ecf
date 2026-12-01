<?php

namespace App\Console\Commands;

use App\Models\MlbEmpresa;
use App\Models\PoloRosterSnapshot;
use App\Support\CustId;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Congela o roster de polos de um mês — quem estava ativo e em que fase.
 *
 * Dois modos:
 *   php artisan polos:congelar-roster --apply              → mês corrente, do cadastro ao vivo
 *   php artisan polos:congelar-roster --mes=202608 --do-log --apply
 *                                                          → mês passado, desfazendo o log
 *
 * O modo `--do-log` existe para o backfill: o roster de um mês já encerrado não está mais
 * no cadastro (o time avança todas as fases na virada), mas TODA mudança de fase passa pelo
 * activity_log com data e hora. Reverter os eventos posteriores ao fim do mês devolve o
 * estado exato daquele momento — validado contra a planilha de agosto/2026: 134 ativos
 * reconstruídos (M2=54 M3=37 M4=43) contra os 133 da planilha.
 *
 * O snapshot do mês é a FOTO da última gravação, não a soma de todas: quem saiu do roster
 * desde a gravação anterior (churn, devolvida a M1) é removido do mês. Decisão de 03/11/2026
 * — o congelado de outubro acumulava 27 empresas que saíram no meio do mês e dava 48,9% "no
 * alvo" contra os 55,0% que o painel mostrava em 31/10. Como o agendamento grava às 23:40
 * todo dia, o mês fecha com a foto do último dia.
 *
 * Risco que continua de pé: virada de fases feita no ÚLTIMO dia do mês, antes das 23:40
 * (aconteceu em 30/09/2026), entra na foto do mês que está acabando. O conserto é
 * regravar o mês a partir de um backup ou do log — ver learnings painel-polos §20.
 *
 * Desde 01/12/2026 a foto inclui a coorte M1 (M1/M0), fora da meta: o mês fechado a lia
 * do CSV da Comercial, que parou em 28/10 — novembro fechava sem nenhuma M1. Para completar
 * um mês já congelado só com ela, sem mexer nos ativos:
 *   php artisan polos:congelar-roster --mes=202611 --do-log --fases=M1,M0 --apply
 *
 * Dry-run por padrão: sem --apply só mostra o que gravaria.
 */
class CongelarRosterPolos extends Command
{
    protected $signature = 'polos:congelar-roster
        {--mes= : Mês YYYYMM (padrão: corrente)}
        {--do-log : Reconstrói o roster do mês desfazendo o activity_log (backfill de mês passado)}
        {--fases= : Só estas fases, separadas por vírgula (ex: M1,M0); as demais linhas do mês ficam intactas}
        {--apply : Grava de fato (padrão é dry-run)}';

    protected $description = 'Congela o roster (quem estava ativo e em que fase) dos polos de um mês';

    /**
     * Campos do cadastro que o snapshot preserva e que, portanto, precisam ser revertidos
     * ao reconstruir um mês passado. `projeto` e `arquivado_em` entram porque decidem se a
     * empresa contava como polo ativo — não só como ela aparecia.
     */
    private const CAMPOS_REVERSIVEIS = [
        'fase', 'polo', 'projeto', 'arquivado_em', 'problema', 'problema_desconsidera_meta',
    ];

    public function handle(): int
    {
        $mes = (string) ($this->option('mes') ?: now()->format('Ym'));
        if (! preg_match('/^\d{6}$/', $mes)) {
            $this->error("Mês inválido: '{$mes}'. Use o formato YYYYMM (ex: 202608).");

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $doLog = (bool) $this->option('do-log');

        // O cadastro ao vivo só descreve o mês corrente. Gravá-lo num mês passado reescreveria
        // aquele mês com as fases de hoje — o mesmo erro que o congelamento existe para evitar.
        if (! $doLog && $mes !== now()->format('Ym')) {
            $this->error("O cadastro ao vivo só congela o mês corrente. Para {$mes} use --do-log.");

            return self::FAILURE;
        }

        // --fases: grava só parte do mês sem tocar no resto. Feito para completar com a coorte
        // M1 (M1,M0) um mês cujos ativos já têm a foto do último dia (novembro/2026).
        $fases    = PoloRosterSnapshot::FASES_CONGELADAS;
        $restrito = false;
        if ($this->option('fases') !== null) {
            $pedidas  = array_values(array_filter(array_map('trim', explode(',', (string) $this->option('fases')))));
            $invalida = array_diff($pedidas, PoloRosterSnapshot::FASES_CONGELADAS);
            if ($pedidas === [] || $invalida !== []) {
                $this->error('Fase inválida em --fases. Use: ' . implode(',', PoloRosterSnapshot::FASES_CONGELADAS) . '.');

                return self::FAILURE;
            }
            $fases    = $pedidas;
            $restrito = true;
        }

        [$roster, $origem] = $doLog ? $this->rosterPeloLog($mes) : $this->rosterAoVivo();
        $roster = array_values(array_filter($roster, fn ($e) => in_array($e['fase'], $fases, true)));

        if ($restrito) {
            // Empresa que já está no mês em outra fase não muda de linha: a foto manda.
            $outras = PoloRosterSnapshot::where('mes', $mes)->whereNotIn('fase', $fases)->pluck('cust_id')->flip();
            $roster = array_values(array_filter($roster, fn ($e) => ! $outras->has($e['cust_id'])));
        }

        if (empty($roster)) {
            $this->warn("Nenhuma empresa encontrada para {$mes} — nada a congelar.");

            return self::SUCCESS;
        }

        $porFase = [];
        foreach ($roster as $e) {
            $porFase[$e['fase']] = ($porFase[$e['fase']] ?? 0) + 1;
        }
        ksort($porFase);

        $this->info(sprintf(
            '%s roster de %s (origem: %s) — %d empresas',
            $apply ? 'Congelando' : '[DRY-RUN] Congelaria',
            $mes,
            $origem,
            count($roster),
        ));
        $this->line('   ' . collect($porFase)->map(fn ($n, $f) => "{$f}={$n}")->implode('  '));

        // Quem está no snapshot do mês e saiu do roster: sai também da foto. Com --fases, só
        // dentro das fases pedidas.
        $custs   = array_column($roster, 'cust_id');
        $daFoto  = fn () => PoloRosterSnapshot::where('mes', $mes)
            ->when($restrito, fn ($q) => $q->whereIn('fase', $fases));
        $sairam  = $daFoto()->whereNotIn('cust_id', $custs)->count();
        if ($sairam > 0) {
            $this->line(sprintf('   %s %d empresa(s) que saíram do roster desde a última gravação',
                $apply ? 'Removendo' : 'Removeria', $sairam));
        }

        if (! $apply) {
            $this->comment('Nada gravado. Rode de novo com --apply.');

            return self::SUCCESS;
        }

        $agora = now();
        DB::transaction(function () use ($roster, $custs, $mes, $origem, $agora, $daFoto) {
            $daFoto()->whereNotIn('cust_id', $custs)->delete();

            foreach ($roster as $e) {
                PoloRosterSnapshot::updateOrCreate(
                    ['mes' => $mes, 'cust_id' => $e['cust_id']],
                    [
                        'mlb_empresa_id' => $e['id'],
                        'nome'           => $e['nome'],
                        'fase'           => $e['fase'],
                        'polo'           => $e['polo'],
                        'problema'       => $e['problema'],
                        'problema_desconsidera_meta' => $e['problema_desconsidera_meta'],
                        'ads_desligado'  => $e['ads_desligado'],
                        'congelado_em'   => $agora,
                        'origem'         => $origem,
                    ],
                );
            }
        });

        $this->info('✔ Roster congelado.');

        return self::SUCCESS;
    }

    /**
     * Roster do mês CORRENTE: o cadastro ao vivo já é a verdade do momento.
     *
     * @return array{0: array<int,array<string,mixed>>, 1: string}
     */
    private function rosterAoVivo(): array
    {
        $roster = MlbEmpresa::whereIn('fase', PoloRosterSnapshot::FASES_CONGELADAS)
            ->where('projeto', 'POLOS')
            ->whereNull('arquivado_em')
            ->get(['id', 'nome', 'cust_id', 'polo', 'fase', 'problema', 'problema_desconsidera_meta', 'ads_desligado'])
            ->sortBy(fn ($e) => $this->prioridade((string) $e->fase)) // cust repetido: a fase da meta vence
            ->map(fn ($e) => [
                'id'       => $e->id,
                'cust_id'  => CustId::normaliza((string) $e->cust_id),
                'nome'     => (string) $e->nome,
                'fase'     => (string) $e->fase,
                'polo'     => $e->polo,
                'problema' => (bool) $e->problema,
                'problema_desconsidera_meta' => (bool) $e->problema_desconsidera_meta,
                'ads_desligado' => $e->ads_desligado,
            ])
            ->filter(fn ($e) => $e['cust_id'] !== '')
            ->unique('cust_id')
            ->values()
            ->all();

        return [$roster, PoloRosterSnapshot::ORIGEM_VIVO];
    }

    /**
     * Roster de um mês PASSADO, reconstruído a partir do estado atual desfazendo, do mais
     * recente para o mais antigo, todo evento do activity_log posterior ao fim do mês.
     *
     * Empresas criadas depois do corte são descartadas: não existiam naquele mês.
     *
     * @return array{0: array<int,array<string,mixed>>, 1: string}
     */
    private function rosterPeloLog(string $mes): array
    {
        $corte = Carbon::createFromFormat('Ym', $mes)->endOfMonth()->endOfDay();

        $estado = MlbEmpresa::query()
            ->get(['id', 'nome', 'cust_id', 'polo', 'fase', 'projeto', 'arquivado_em',
                'problema', 'problema_desconsidera_meta', 'ads_desligado', 'created_at'])
            ->keyBy('id')
            ->map(fn ($e) => $e->getAttributes())
            ->all();

        // Do mais recente para o mais antigo: cada evento devolve o valor que existia ANTES dele.
        $logs = DB::table('activity_log')
            ->where('subject_type', 'like', '%MlbEmpresa%')
            ->where('created_at', '>', $corte)
            ->orderByDesc('id')
            ->get(['subject_id', 'properties']);

        foreach ($logs as $log) {
            $id = (int) $log->subject_id;
            if (! isset($estado[$id])) {
                continue;
            }

            $props = json_decode((string) $log->properties, true);
            if (! isset($props['old']) || ! is_array($props['old'])) {
                continue;
            }

            foreach (self::CAMPOS_REVERSIVEIS as $campo) {
                if (array_key_exists($campo, $props['old'])) {
                    $estado[$id][$campo] = $props['old'][$campo];
                }
            }
        }

        $roster = [];
        foreach ($estado as $e) {
            // Cadastrada depois do mês: não fazia parte dele.
            if (! empty($e['created_at']) && Carbon::parse($e['created_at'])->gt($corte)) {
                continue;
            }
            if (($e['projeto'] ?? null) !== 'POLOS' || ! empty($e['arquivado_em'])) {
                continue;
            }
            if (! in_array($e['fase'] ?? '', PoloRosterSnapshot::FASES_CONGELADAS, true)) {
                continue;
            }

            $cust = CustId::normaliza((string) ($e['cust_id'] ?? ''));
            if ($cust === '') {
                continue;
            }
            // Cust repetido: fica a primeira linha, salvo se esta for da meta e aquela não.
            if (isset($roster[$cust])
                && $this->prioridade((string) $e['fase']) >= $this->prioridade($roster[$cust]['fase'])) {
                continue;
            }

            $roster[$cust] = [
                'id'       => (int) $e['id'],
                'cust_id'  => $cust,
                'nome'     => (string) ($e['nome'] ?? ''),
                'fase'     => (string) $e['fase'],
                'polo'     => $e['polo'] ?? null,
                'problema' => (bool) ($e['problema'] ?? false),
                'problema_desconsidera_meta' => (bool) ($e['problema_desconsidera_meta'] ?? false),
                'ads_desligado' => $e['ads_desligado'] ?? null,
            ];
        }

        return [array_values($roster), PoloRosterSnapshot::ORIGEM_LOG];
    }

    /** 0 = fase da meta (M2–M4, Fechamento); 1 = coorte M1. Menor vence no cust repetido. */
    private function prioridade(string $fase): int
    {
        return in_array($fase, PoloRosterSnapshot::FASES_ATIVAS, true) ? 0 : 1;
    }
}
