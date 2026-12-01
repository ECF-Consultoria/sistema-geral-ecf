<?php

namespace App\Jobs;

use App\Models\MlbEmpresa;
use App\Models\PoloFaturamentoSnapshot;
use App\Models\PoloRosterSnapshot;
use App\Services\AdmanService;
use App\Services\MlCategoriaService;
use App\Services\Polos\AdsCampanhasPolos;
use App\Services\Polos\CategoriasDaMetaPolos;
use App\Support\CustId;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Aquece faturamento (gross_billing via /performance) + gasto de ADS REAL (soma do
 * investment dos adgroups via /ads/{cust}/adgroups/metrics) da Adman para os polos
 * ativos de um mês, persistindo no PoloFaturamentoSnapshot — alimenta o /polos e o
 * botão "Sincronizar".
 *
 * ADS: o summarizedData.investment do /performance vem 0 p/ a maioria dos polos; o
 * gasto verdadeiro (que bate com a planilha) está nos adgroups → fetchAdsInvestmentTotal.
 * Como isso pagina por adgroup (contas grandes = muitas chamadas), o warm ficou mais
 * pesado: processa por STALENESS (empresas sem snapshot / mais antigas primeiro, p/ o
 * tail de empresas novas não ficar de fora) e com ORÇAMENTO de tempo (para limpo antes
 * do worker --timeout; o que sobrar é coberto no próximo sync).
 *
 * Dois caminhos (30/09/2026):
 *  - FILA (botão "Sincronizar"): orçamento de 1500s, porque o worker mata o job em 1800s.
 *    Cobre ~130 empresas por vez (~11,5s cada, com o ADS).
 *  - AGENDAMENTO DIÁRIO (`polos:warm`, 13:00 BRT): processo próprio, SEM orçamento —
 *    varre o roster inteiro (~262 empresas ≈ 50 min). Antes o agendamento também ia para a
 *    fila: esperava ~4h atrás dos SyncMlAcervo* na `default`, começava ~17h e o teto de 25 min
 *    cortava metade do roster — cada empresa era atualizada a cada ~2 dias.
 *
 * Nunca rodam duas varreduras ao mesmo tempo (lock abaixo): a Adman aceita ~10 rpm e duas
 * instâncias em paralelo viram 429 — o mesmo que já custou 741 erros no RefreshGrossBilling.
 */
class SyncPolosFaturamentoJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    // Warm longo: ~7s/cust_id. 1800s cobre ~250 polos com folga.
    public int $timeout = 1800;

    // Default NA DECLARAÇÃO (não promovido): payload serializado antes desta propriedade
    // existir desserializa com 1500. Promovida, ficaria não inicializada e o job da fila
    // quebraria no primeiro acesso.
    private ?int $orcamento = 1500;

    /**
     * @param  string|null  $de         Início do mês 'YYYY-MM-01' (null = mês corrente)
     * @param  string|null  $ate        Fim do mês 'YYYY-MM-DD' (null = mês corrente)
     * @param  int|null     $orcamento  Teto em segundos; null = varre tudo (só fora da fila)
     */
    public function __construct(
        private ?string $de = null,
        private ?string $ate = null,
        ?int $orcamento = 1500,
    ) {
        $this->orcamento = $orcamento;
    }

    public function handle(AdmanService $adman, MlCategoriaService $categoria): void
    {
        // TTL de 2h: cobre a varredura completa (~50 min) com folga; se o processo morrer,
        // o lock expira sozinho antes do agendamento do dia seguinte.
        $lock = Cache::lock('polos-sync-faturamento:handle', 7200);

        if (! $lock->get()) {
            Log::info('[Polos] Sync: outra varredura já está rodando — pulando esta execução.');
            return;
        }

        try {
            $this->processar($adman, $categoria);
        } finally {
            $lock->release();
        }
    }

    /**
     * Quem o sync de `$mes` aquece (cust_id normalizados, sem repetição).
     *
     * Base: M1–M4 do cadastro ao vivo. Inclui M1 (onboarding): o /polos lê o faturamento de
     * M1 também da Adman, e desde 27/10/2026 também o ADS (o /polos/empresas lista M1).
     *
     * Mês passado soma o roster congelado DELE (M1–M4): a virada de fases tira os M4 do
     * cadastro ao vivo (viram Encerrado), mas o fechamento do mês ainda conta com eles. Sem
     * isso o refazer do mês que fechou (dias 1–2, polos:warm) deixava o último dia de fora
     * justamente para quem estava em M4.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    public static function custsDoMes(string $mes): \Illuminate\Support\Collection
    {
        $fases = ['M1', 'M2', 'M3', 'M4'];

        $custs = MlbEmpresa::whereIn('fase', $fases)
            ->where('projeto', 'POLOS')
            ->whereNull('arquivado_em') // não aquece cache de empresas arquivadas
            ->pluck('cust_id');

        if ($mes < now()->format('Ym')) {
            $custs = $custs->merge(
                PoloRosterSnapshot::where('mes', $mes)->whereIn('fase', $fases)->pluck('cust_id'),
            );
        }

        return $custs
            ->map(fn ($c) => CustId::normaliza((string) $c))
            ->filter(fn ($c) => $c !== '')
            ->unique()
            ->values();
    }

    private function processar(AdmanService $adman, MlCategoriaService $categoria): void
    {
        // Default: mês corrente (usado pelo warm agendado, que roda todo dia).
        // $this->de/$this->ate vêm do construtor (mês selecionado no botão Sincronizar);
        // sem eles o job aquecia sempre o mês corrente, ignorando o mês pedido.
        $de  = $this->de  ?? now()->startOfMonth()->toDateString();
        $ate = $this->ate ?? now()->endOfMonth()->toDateString();

        // Mês de referência no formato 'YYYYMM' (mesmo formato do $mesSel do controller),
        // derivado de $de ('YYYY-MM-01') — chave do snapshot durável.
        $mes = substr(str_replace('-', '', $de), 0, 6);

        $empresas = self::custsDoMes($mes)->map(fn ($c) => ['cust' => $c]);

        if ($empresas->isEmpty()) {
            Log::info('[Polos] Sync: nenhum polo ativo (M1–M4) para aquecer.');
            return;
        }

        // Ordem por STALENESS: sem snapshot do mês (recém-cadastradas) ou synced_at mais
        // antigo primeiro. Garante que o tail (empresas novas) seja aquecido mesmo se o
        // orçamento de tempo cortar a run — antes, o tail nunca era alcançado.
        $sincronizados = PoloFaturamentoSnapshot::where('mes', $mes)->pluck('synced_at', 'cust_id');
        $empresas = $empresas
            ->sortBy(fn ($e) => (string) ($sincronizados[$e['cust']] ?? ''))
            ->values();

        Log::info('[Polos] Sync iniciado: ' . $empresas->count() . " polos ({$de}..{$ate})");

        // Orçamento de tempo: na fila, para LIMPO antes do worker --timeout=1800s matar o
        // job (o ADS por adgroup deixou o warm pesado); o resto fica para o próximo sync — a
        // ordem por staleness faz a fila avançar. Fora da fila (polos:warm) não há teto.
        $inicio    = time();
        $orcamento = $this->orcamento;
        $pausa     = (int) config('services.adman.polos_pausa_ms', 7000) * 1000;

        // Status das campanhas (ADS ligado/desligado, TKT-0003) sai na mesma varredura: uma
        // chamada leve a mais por empresa, dentro do mesmo throttle. Só no mês corrente — é
        // um estado de AGORA, e o botão Sincronizar de um mês passado não deve regravá-lo.
        $campanhas = ($mes === now()->format('Ym')) ? new AdsCampanhasPolos($adman) : null;
        $idsPorCust = $campanhas ? AdsCampanhasPolos::mapaIds() : [];
        $comStatusAds = 0;

        // Categorias do ML que contam para a meta neste mês (TKT-0036): de 202611 em diante,
        // a lista configurável; antes, só Casa, Móveis e Decoração (mês fechado não muda).
        $categoriasDaMeta = CategoriasDaMetaPolos::doMes($mes);

        $ok = 0; $comFat = 0; $comAds = 0; $processados = 0;
        foreach ($empresas as $i => $emp) {
            if ($orcamento !== null && time() - $inicio > $orcamento) {
                Log::info("[Polos] Sync: orçamento de {$orcamento}s atingido em {$processados}/{$empresas->count()} — resto no próximo sync.");
                break;
            }

            $cust = $emp['cust'];

            // Throttle Adman (~10 rpm): 7s entre empresas, exceto a 1ª.
            if ($i > 0 && $pausa > 0) {
                usleep($pausa);
            }

            try {
                // Faturamento via /performance — 1 chamada devolve gross total (conta) +
                // netBilling por categoryId (items[]). Custo Adman zero extra.
                $r = $adman->fetchPerformanceBreakdown($cust, $de, $ate);
                if ($r === null || $r['gross_billing'] === null) {
                    continue; // erro/timeout: NÃO grava (preserva o último valor bom)
                }
                $ok++;

                // Faturamento só das CATEGORIAS DA META (até out/2026, só a raiz "Casa,
                // Móveis e Decoração"): soma o netBilling dos itens que estão dentro de
                // alguma delas. É o valor que o /polos serve no lugar do gross da conta.
                $daMeta = 0.0;
                foreach ($r['net_por_categoria'] as $catId => $net) {
                    if ($categoria->pertenceAAlguma((string) $catId, $categoriasDaMeta)) {
                        $daMeta += $net;
                    }
                }
                if ($daMeta > 0) {
                    $comFat++;
                }

                $dados = [
                    'faturamento'        => $r['gross_billing'], // gross total da conta (referência/auditoria)
                    // A coluna guarda as categorias da meta; o nome ficou de quando era só móveis.
                    'faturamento_moveis' => $daMeta,
                    'synced_at'          => now(),
                ];

                // ADS REAL = soma do investment dos adgroups (fonte correta; bate com a
                // planilha). O summarizedData.investment do /performance vem 0 p/ a maioria
                // dos polos — por isso NÃO usamos $r['investment'].
                //
                // Vale para M1 também (27/10/2026). Antes M1 gravava 0 fixo ("o AdsCard ignora
                // M1") e quem já gastava ADS no onboarding ficava invisível. O saldo de ADS do
                // Cockpit não muda: adsAdmanDoMes() só lê os cust_ids do roster da meta (M2–M4).
                $ads = $adman->fetchAdsInvestmentTotal($cust, $de, $ate);
                if ($ads !== null) {            // erro → não sobrescreve o ADS anterior
                    $dados['ads'] = $ads;
                    if ($ads > 0) {
                        $comAds++;
                    }
                }

                // Persiste SÓ quando a Adman respondeu o faturamento (gross_billing !== null,
                // inclui 0 legítimo). É o snapshot que o controller serve.
                PoloFaturamentoSnapshot::updateOrCreate(['mes' => $mes, 'cust_id' => $cust], $dados);
                $processados++;
            } catch (\Throwable $e) {
                Log::warning("[Polos] Sync: falha cust={$cust}: " . $e->getMessage());
                continue;
            }

            // Depois do snapshot gravado e em try próprio: falhar aqui nunca custa o faturamento.
            if ($campanhas) {
                try {
                    if ($campanhas->atualizar($cust, $idsPorCust[$cust] ?? []) !== null) {
                        $comStatusAds++;
                    }
                } catch (\Throwable $e) {
                    Log::warning("[Polos] Sync: status de ADS falhou cust={$cust}: " . $e->getMessage());
                }
            }
        }

        Log::info("[Polos] Sync concluído: {$processados}/{$empresas->count()} processados · {$comFat} com faturamento>0 · {$comAds} com ADS>0 · {$comStatusAds} com status de campanha ({$de}..{$ate})");
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[Polos] SyncPolosFaturamentoJob falhou: ' . $e->getMessage());
    }
}
