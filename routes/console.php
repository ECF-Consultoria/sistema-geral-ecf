<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sync diário Adman às 11:00 BRT (cascata D-1).
// API Adman é D-1: publica dados consolidados às 10h BRT; sync 1h depois
// dá margem ao processamento Adman. Cron resultante: 0 11 * * *.
// No Hostinger: configure o cron: * * * * * php /home/user/public_html/ecf-admin/artisan schedule:run
Schedule::command('adman:sync')
    ->dailyAt('11:00')
    ->name('adman-sync-d1')
    ->withoutOverlapping();

// Aquece o cache do AdmanMetricDiffService (carteira/transparência/desempenho
// lêem daqui). O cache é DIÁRIO (auto-invalida à meia-noite), então sem este
// warm a 1ª carga de carteira do dia dispara N chamadas Adman ao vivo → lenta.
// 11:40 = logo após o sync D-1 (dado fresco); 06:00 = cobre a manhã cedo com o
// dado estável de D-1. Idempotente (cache-hit não custa). Plano de otimização §9.2.
Schedule::command('adman:warm-diff')
    ->dailyAt('11:40')
    ->name('warm-adman-diff-pos-sync')
    ->withoutOverlapping();
Schedule::command('adman:warm-diff')
    ->dailyAt('06:00')
    ->name('warm-adman-diff-manha')
    ->withoutOverlapping();

// Quick 260930-njd (T3) — relê da Adman os últimos 5 dias já coletados. O
// `adman:sync` grava D-1 uma vez e nunca volta; a Adman revisa dias passados
// depois da nossa coleta, para os dois lados (medido em 30/09/2026: o dia 28/09
// estava guardado como R$ 15.933,13 e a Adman já mostrava R$ 17.904,08, +12,4%).
//
// 19:00 = fora da cascata D-1 das 11h de propósito. São ~420 chamadas (5 dias ×
// ~84 empresas) a 7s de intervalo, ~49min — empilhar isso entre 11h e 13h
// competiria pelo mesmo limite de 10 rpm do adman:sync, do ml:sync, do
// adman:sync-margem, do warm-diff e do warm-fechamento. À noite a releitura tem a
// janela toda para si e o dado corrigido está pronto antes do dia seguinte.
//
// Só as MÉTRICAS (o comando passa `incluirCampanhas: false`): com campanhas, um
// dia relido custaria `2 + N` chamadas em vez de 1.
//
// ⚠️ Mexe em `adman_metrics`, que alimenta carteira/desempenho/bônus — desejado.
// Mas NÃO recalcula snapshot de desempenho: competência consolidada só muda por
// `desempenho:consolidar-mes --mes=`, decisão humana.
Schedule::command('adman:reler-dias')
    ->dailyAt('19:00')
    ->name('adman-reler-ultimos-dias')
    ->withoutOverlapping();

// Quick 260930-njd (T2) — aquece o total do período da Adman que a tela do
// fechamento lê no mês EM CURSO. Sem este warm o cache nasce frio todo dia (a
// chave de `fetchGrossBilling` inclui a data BRT) e a tela fica permanentemente
// na soma diária, que envelhece: a Adman revisa dias já passados depois da nossa
// coleta (medido em 30/09/2026: +3,5% numa amostra de 12 empresas).
//
// 11:50 = depois do adman:sync (11:00) e do warm-diff (11:40) — a janela pedida
// vai do dia 1º até ONTEM, então não depende do sync de hoje ter terminado, mas
// empilhar na mesma janela de 10 rpm sem folga jogaria o pool para 429.
// 16:00 = segunda passada, como o warm-diff já faz em dois horários: a Adman
// revisa dados DURANTE o dia, e a rodada da tarde relê de fato (forceRefresh),
// repondo o valor da manhã se a releitura falhar.
//
// Debug fechamento-outubro-fallback (2026-11-04): sem `--mes` aquece também o
// mês ANTERIOR enquanto ele não tiver `fechamento_snapshots` — a tela lê o
// anterior só do cache, e na virada de novembro outubro ficou 100% na soma
// diária porque ninguém o aquecia.
//
// Custo: ~84 chamadas por rodada e por competência (1 por empresa que pode ler
// da Adman), 7s de intervalo → ~10min cada, ~168 chamadas/dia somando as duas.
// Entre a virada do mês e a consolidação do anterior o custo DOBRA: ~168
// chamadas e ~20min por rodada (~336/dia). A rodada das 11:50 termina perto de
// 12:10 nesses dias — ainda bem antes das 16:00.
Schedule::command('adman:warm-fechamento')
    ->dailyAt('11:50')
    ->name('warm-fechamento-pos-sync')
    ->withoutOverlapping();
Schedule::command('adman:warm-fechamento')
    ->dailyAt('16:00')
    ->name('warm-fechamento-tarde')
    ->withoutOverlapping();

// Calcula resultados de metas diariamente às 11:45 BRT (depois do adman:sync D-1)
Schedule::command('goals:calculate')
    ->dailyAt('11:45')
    ->name('calculate-goal-results')
    ->withoutOverlapping();

// DESLIGADO 2026-07-20 — este prune diário apagava TODO link NPS pendente com
// >2 dias sem resposta (mass-delete, sem passar pelo Eloquent → sem activity_log).
// Efeito colateral em produção: links gerados e enviados ao cliente sumiam em 48h
// ("os gerados sumindo"), levando o cliente a uma página quebrada. Decisão do dev:
// nunca apagar pendentes automaticamente — expiram sozinhos por expires_at e o
// admin pode excluir manualmente pela UI (destroy/bulkDestroy). Mantido comentado
// como documentação; reative apenas com uma janela larga (ex.: subDays(30)) se um
// dia a limpeza voltar a fazer sentido.
// Schedule::call(function () {
//     \App\Models\NpsSurvey::where('status', 'pending')
//         ->where('created_at', '<', now()->subDays(2))
//         ->delete();
// })->daily()->name('prune-pending-nps-surveys');

// Phase 20 — Sincroniza grants via API HTTP do ECF Drive (substitui pipeline SFTP).
// O comando grants:sync-sftp permanece no repo como rollback safety por +1 fase
// mas não é mais invocado pelo schedule.
Schedule::command('grants:sync-ecf')
    ->dailyAt('03:00')
    ->name('sync-ml-grants-ecf')
    ->withoutOverlapping();

// Detecta sugadores (campanhas/anúncios drenando investimento) — depois do adman:sync D-1
Schedule::command('sugadores:analyze')
    ->dailyAt('12:00')
    ->name('analyze-sugadores')
    ->withoutOverlapping();

// Fecha sugadores cuja campanha foi movida pra quarentena (SGI/Sugadores)
// ou pausada — analista já tratou. Roda depois do analyze pra pegar
// adgroups que entraram em quarentena entre a detecção e o cron.
Schedule::command('sugadores:cleanup-quarentena')
    ->dailyAt('12:30')
    ->name('cleanup-sugadores-quarentena')
    ->withoutOverlapping();

// Calcula resultados das metas de setor (publicacoes_mes, etc) — diariamente
Schedule::job(new \App\Jobs\CalculateSetorGoalResults)
    ->dailyAt('11:55')
    ->name('calculate-setor-goal-results')
    ->withoutOverlapping();

// Pre-aquece cache de faturamento bruto (Adman /performance) das 30d.
// Roda 1×/dia às 12:45 BRT (cascata D-1) — antes era 30min/30min, mas com
// throttle de 7s e ~168 empresas o loop leva ~20min e só faz sentido depois
// do adman:sync diário ter rodado. Cache TTL alinhado em 24h (W1-T3).
Schedule::job(new \App\Jobs\RefreshGrossBillingCacheJob)
    ->dailyAt('12:45')
    ->name('refresh-gross-billing-cache-d1')
    ->withoutOverlapping();

// Aquece e PERSISTE o faturamento/ADS dos polos M1–M4 do mês corrente — alimenta o Painel
// Polos e o /polos. Roda 13:00 BRT, no fim da cascata D-1 (depois do adman:sync 11:00 e do
// refresh de gross billing 12:45).
//
// É COMANDO em processo próprio, não Schedule::job (30/09/2026). Na fila, o job esperava
// ~4h atrás dos SyncMlAcervo* na `default` (começava ~17h) e o teto de 25 min do worker
// cortava ~130 de 262 empresas — cada uma era atualizada a cada ~2 dias. Fora da fila não
// há teto: a varredura inteira leva ~50 min. Das 12h às 17h a `default` só chama a API do
// ML (acervo), então a cota da Adman (~10 rpm) está livre nesse horário.
// withoutOverlapping(180): se o processo morrer, o mutex expira em 3h, não em 24h (o default)
// — senão a execução do dia seguinte seria pulada. O resumo de cada dia vai para o log abaixo
// (LOG_LEVEL=error em produção esconde os Log::info do job).
Schedule::command('polos:warm')
    ->dailyAt('13:00')
    ->timezone('America/Sao_Paulo')
    ->name('sync-polos-faturamento-d1')
    ->withoutOverlapping(180)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/polos-warm.log'));

// Segunda leitura do dia do status das campanhas (ADS ligado/desligado, TKT-0003) — a
// primeira vem junto com o polos:warm das 13:00. Uma chamada leve por empresa no ritmo de
// ~10 rpm (~30 min). Usa a MESMA trava do sync de faturamento: se ele ainda estiver rodando,
// esta pula. 17:30 fica fora da cascata da Adman (11:00–13:50).
Schedule::command('polos:ads-status')
    ->dailyAt('17:30')
    ->timezone('America/Sao_Paulo')
    ->name('polos-ads-status-tarde')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/polos-warm.log'));

// Bônus de ADS das empresas dos polos (saldo e dias restantes, TKT-0021) — uma leitura por
// dia basta: o saldo só cai com o gasto. 08:15 fica fora das outras varreduras da Adman
// (06:00 warm-diff, cascata 11:00–13:50, 17:30 acima) e deixa o dado pronto antes do time
// começar. Uma chamada leve por empresa a ~10 rpm (~30 min), com a MESMA trava do sync.
Schedule::command('polos:ads-bonus')
    ->dailyAt('08:15')
    ->timezone('America/Sao_Paulo')
    ->name('polos-ads-bonus-manha')
    ->withoutOverlapping(120)
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/polos-warm.log'));

// Congela o roster de polos do mês corrente (quem está ativo e em que fase). Roda 23:40
// BRT, tarde o bastante para pegar as mudanças de fase do dia — inclusive a cascata que o
// time faz na virada do mês (M0→M1→…→M4→Encerrado). Sem isso o mês fechado precisa ser
// INFERIDO depois, e nenhuma fonte descreve o passado: o cadastro ao vivo já avançou de
// fase e o CSV da Comercial lista toda a base de sellers, não só o programa.
// Cada execução regrava a FOTO do mês corrente (quem saiu do roster sai do mês), então o
// mês fecha com a foto do último dia — e nunca toca meses anteriores.
Schedule::command('polos:congelar-roster --apply')
    ->dailyAt('23:40')
    ->timezone('America/Sao_Paulo')
    ->name('congelar-roster-polos')
    ->withoutOverlapping();

// Sincroniza faturamento bruto mensal via Adman — depois do adman:sync D-1
Schedule::command('adman:sync-faturamento')
    ->dailyAt('11:30')
    ->name('sync-faturamento-mensal')
    ->withoutOverlapping();

// Renova tokens Mercado Livre próximos de expirar (janela: <2h)
Schedule::command('ml:refresh-tokens')
    ->dailyAt('08:00')
    ->name('refresh-ml-tokens')
    ->withoutOverlapping();

// Decola automático (TKT-0013): pergunta ao ML, com o token de cada empresa dos polos que
// conectou a conta, se o Programa Decola está ativo, e promove a ficha para "Sim" (nunca
// rebaixa). Depois do ml:refresh-tokens das 08:00, para pegar os tokens já renovados. É uma
// chamada por empresa conectada (dezenas), fora da cota da Adman. O resumo de cada dia vai
// para o log abaixo (LOG_LEVEL=error em produção esconde os Log::info).
Schedule::command('polos:decola-status --apply')
    ->dailyAt('08:30')
    ->timezone('America/Sao_Paulo')
    ->name('polos-decola-status')
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/polos-decola.log'));

// Anúncios ativos no ML (TKT-0044): o total de cada empresa dos polos com conta conectada, para
// o motivo "Seller com poucos produtos" do Modo TV. Uma chamada por empresa, mesmo universo do
// Decola, depois dele.
Schedule::command('polos:anuncios-ativos --apply')
    ->dailyAt('08:40')
    ->timezone('America/Sao_Paulo')
    ->name('polos-anuncios-ativos')
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/polos-anuncios-ativos.log'));

// Central de Promoção, ME1 e Places automáticos (TKT-0050): o ML confirma → a ficha sobe para
// "Sim"/"Ativo" (nunca rebaixa). Mesmo universo do Decola, depois dos anúncios ativos. Por
// empresa: a preferência de envio + as campanhas da Central (em paralelo, DadosMeliPolos).
Schedule::command('polos:automaticos-ml --apply')
    ->dailyAt('08:50')
    ->timezone('America/Sao_Paulo')
    ->name('polos-automaticos-ml')
    ->withoutOverlapping(60)
    ->appendOutputTo(storage_path('logs/polos-automaticos-ml.log'));

// Sync direto ML (D-1) — roda às 11:05 logo após o adman:sync, enquanto migração está em curso
// Só processa empresas com token OAuth ativo; as demais seguem via Adman
Schedule::command('ml:sync')
    ->dailyAt('11:05')
    ->name('sync-ml-direct')
    ->withoutOverlapping();

// Fase 134 ("Meus Anúncios") — D-06: fan-out diário do acervo ML (camada
// barata + camada cara por fatia de rotação, D-23). 11:35 = depois do
// ml:sync (11:05) e do adman:sync-margem (11:20); empilhar um terceiro
// fan-out pesado de ML na mesma janela concentraria pressão de rate limit
// sem necessidade, e o token já foi renovado às 08:00 pelo
// ml:refresh-tokens. withoutOverlapping() é obrigatório: a coleta da base
// inteira leva mais de uma hora na camada cara, e sem isso duas execuções
// se sobreporiam num dia de fila atrasada.
Schedule::command('mlb:sync-acervo')
    ->dailyAt('11:35')
    ->name('sync-ml-acervo')
    ->withoutOverlapping();

// Planejador FULL — estoque no Fulfillment, vendas de 30 dias e chegadas dos envios,
// direto da API do ML (substitui o upload das duas planilhas). 06:30 = o plano do dia
// já está pronto quando o time chega, e fica longe da cascata de ML das 11h. O
// ensureValidToken() renova o token que vencer antes das 08:00 do ml:refresh-tokens.
Schedule::command('full:coletar')
    ->dailyAt('06:30')
    ->name('planejador-full-coleta')
    ->withoutOverlapping();

// Sync direto Shopee (D-1) — 11:15, logo após o ml:sync.
// Só processa empresas com token Shopee ativo; grava em shopee_metrics.
Schedule::command('shopee:sync')
    ->dailyAt('11:15')
    ->name('sync-shopee-direct')
    ->withoutOverlapping();

// Keep-alive dos tokens Shopee (ERP + Ads) — 03:00, independente do sync.
// Renova tokens sem renovação há >12h e tenta reativar revogados recentes;
// falhas ficam em shopee_tokens.last_error (alerta no painel /shopee-oauth).
Schedule::command('shopee:refresh-tokens')
    ->dailyAt('03:00')
    ->name('refresh-shopee-tokens')
    ->withoutOverlapping();

// Sync de Ads Shopee (D-1) — 11:30, logo após o faturamento (shopee:sync).
// Só empresas com token ADS ativo; grava as colunas ad_* em shopee_metrics.
// A Shopee só entrega Ads dos últimos ~6 meses (o comando faz o clamp).
Schedule::command('shopee:sync-ads')
    ->dailyAt('11:30')
    ->name('sync-shopee-ads')
    ->withoutOverlapping();

// Quick 261006-dv3 — relê os últimos dias JÁ coletados da Shopee. O `shopee:sync`
// (11:15) grava D-1 uma vez e nunca volta; o pedido muda de estado depois (UNPAID
// que vira pago, cancelamento, devolução) e para os DOIS lados — medido em
// 06/10/2026: GENUINEAUTOMOTIVE 04/10 +2,5%, MPozenato 20/08 −1,3%. Até aqui cada
// mês ficava congelado no último backfill manual que alguém lembrasse de rodar.
//
// 19:30 = depois do adman:reler-dias (19:00) e longe da janela das 11h, onde já
// competem shopee:sync, shopee:sync-ads, ml:sync, adman:sync e os dois warm.
//
// ⚠️ Mexe em `shopee_metrics`, que alimenta carteira/desempenho/bônus — desejado.
// Mas NÃO recalcula snapshot de desempenho: competência consolidada só muda por
// `desempenho:consolidar-mes --mes=`, decisão humana (mesma regra do Adman).
Schedule::command('shopee:reler-dias')
    ->dailyAt('19:30')
    ->name('reler-dias-shopee')
    ->withoutOverlapping();

// Fase 109 (SHOP-DES-01/02) — aquece o cache do ShopeeMetricDiffService
// (Carteira/Desempenho lêem daqui via MetricDiffDispatcher). Mesmo padrão do
// warm-diff Adman (§9.2) — cache DIÁRIO, auto-invalida à meia-noite. 11:35 =
// logo após o sync Shopee (shopee:sync 11:15 + shopee:sync-ads 11:30), antes
// do warm-diff Adman (11:40). Idempotente (cache-hit não custa).
Schedule::command('shopee:warm-diff')
    ->dailyAt('11:35')
    ->name('warm-shopee-diff-pos-sync')
    ->withoutOverlapping();

// Cleanup diário de notificações lidas com >30 dias (POLL-04 — Phase 12).
// Roda às 04:00, antes do calculate-goal-results (06:00) e do sync Adman.
Schedule::command('notifications:cleanup')
    ->dailyAt('04:00')
    ->name('notifications-cleanup')
    ->withoutOverlapping();

// Encerra logs de sync de vendas travados em "running" (worker reiniciado no meio)
// e poda logs encerrados com >30 dias — evita lista infinita no /dev/desenvolvimento.
Schedule::command('mlb:sync-vendas-logs-cleanup')
    ->dailyAt('03:20')
    ->name('cleanup-sync-vendas-logs')
    ->withoutOverlapping();

// Fase 134 ("Meus Anúncios") — D-07: retenção da série diária enxuta do
// acervo ML (ml_acervo_metricas_diarias, ~90 dias). 03:40 = logo depois do
// mlb:sync-vendas-logs-cleanup das 03:20, agrupando as rotinas de retenção
// na mesma janela ociosa.
Schedule::command('mlb:acervo-cleanup')
    ->dailyAt('03:40')
    ->name('cleanup-ml-acervo')
    ->withoutOverlapping();

// Phase 30 Plan 30-04 — Sync de MLBs por adgroup pra tabela local (off-peak).
// Roda às 03:00 BRT: horário sem analistas trabalhando + Adman MCP descongestionada.
// Range default 30 dias (alinhado com revenue_30d do resto do sistema).
// Drilldown do Sugadores lê instantâneo do banco a partir desta tabela.
Schedule::command('sugadores:sync-adgroup-mlbs --all')
    ->dailyAt('03:00')
    ->timezone('America/Sao_Paulo')
    ->name('sync-adgroup-mlbs')
    ->withoutOverlapping();

// Fase 119.1 Plan 01 (D2) — DESLIGADO 2026-07-29 o agendamento diário às
// 09:00 BRT do disparo automático de NPS (era `Schedule::command('nps:disparar-mensal')`,
// desde a Phase 31 Plan 02). "Descontinuar o automático" = desligar SÓ este
// agendamento — o comando `nps:disparar-mensal` continua existindo e 100%
// funcional para uso manual em massa (`php artisan nps:disparar-mensal`).
//
// O que passa a NÃO acontecer mais sozinho, todo dia, sem humano no loop:
//  - nenhum link mensal nasce sozinho — gerar o link vira ato deliberado do
//    responsável (estrategista/analista/admin), nunca mais automático;
//  - o e-mail `NpsMonthlyMail` e o envio Digisac só saem quando alguém
//    invoca `nps:disparar-mensal` à mão;
//  - o gancho de materialização da nota 1 (`NpsImputationService::materializar()`)
//    que rodava DENTRO deste comando, por survey criado, também para. Coberto
//    pela rede de segurança que já existe: `NpsController::generate()` já
//    materializa no disparo manual, e a rotina diária logo abaixo (Fase 116,
//    09:30, materializa não respondidos) varre `nps_surveys`
//    independentemente de quem os criou — NÃO precisa do disparo automático
//    para fazer seu trabalho.
//
// Efeito de tela ESPERADO e ACEITO (não é bug): `NpsPendingService` passará a
// marcar praticamente toda a carteira como pendente depois do dia de
// cobrança, porque nenhum link nasce sozinho. É consequência direta do
// desligamento — a Fase 119.1 fecha o buraco financeiro correspondente via D1
// (empresa elegível sem nenhum link no mês também conta nota 1).
//
// @see app/Console/Commands/NpsDispararMensal.php
// @see app/Services/Nps/NpsElegibilidadeService.php
// @see .planning/phases/119.1-.../119.1-CONTEXT.md (D2)

// Fase 116 (Plan 06 · NPSFLOOR) — materializa diariamente o NPS não respondido
// como nota mínima (1). Continua às 09:30 BRT mesmo após o desligamento do
// `nps-disparar-mensal` (Fase 119.1 Plan 01, D2) — esta rotina NÃO depende
// dele, varre `nps_surveys` de qualquer origem (manual ou automática antiga).
// Roda bem antes do `desempenho-consolidar-mes` (último dia do mês, 14:00), de
// forma que o snapshot mensal do bônus sempre enxergue os não respondidos da
// competência antes de congelar. `--force` porque é execução não interativa
// (sem humano no loop para confirmar); o comando é idempotente por
// construção (a idempotência vive no `NpsImputationService`, não aqui).
//
// ─── JANELA RESTRITA: mês anterior + mês corrente (correção 2026-07-28) ───
// A versão original desta rotina rodava SEM `--mes`, o que varre o histórico
// INTEIRO. Combinado com `--force`, isso executaria sozinho o backfill
// retroativo de todas as competências fechadas — reescrevendo os
// `DesempenhoScoreSnapshot` congelados e mudando quem bateu o bônus — sem o
// relatório antes/depois que o usuário exige aprovar (D1). O backfill
// retroativo é operação MANUAL e ÚNICA, com gate humano; nunca rotina.
//
// A janela é de DOIS meses, não um: a promoção de `provisorio` para
// `definitivo` acontece dentro da varredura (`NpsImputationService::
// materializar`, gate `$competenciaFechada`). Se a rotina só olhasse o mês
// corrente, as linhas do mês recém-fechado jamais seriam promovidas e a
// regra "quando o mês passa, a nota fica valendo 1" (D2) nunca se
// concretizaria. Varrer o mês anterior também é barato e idempotente.
Schedule::call(function () {
    foreach ([now()->subMonthNoOverflow(), now()] as $mes) {
        Artisan::call('nps:materializar-nao-respondidos', [
            '--force' => true,
            '--mes'   => $mes->format('Y-m'),
        ]);
    }
})
    ->dailyAt('09:30')
    ->timezone('America/Sao_Paulo')
    ->name('nps-materializar-nao-respondidos')
    ->onOneServer()
    ->withoutOverlapping();

// Envio automático mensal do relatório de fechamento.
// Roda a cada minuto para respeitar o dia e hora configurados dinamicamente pelo admin.
// Só dispara quando ativo=1, hoje == dia configurado, hora:minuto == hora configurada.
Schedule::call(function () {
    $ativo = \App\Models\Configuracao::get('email_envio_auto_ativo', '0');
    if ($ativo !== '1') {
        return;
    }

    $dia  = (int) \App\Models\Configuracao::get('email_envio_auto_dia', '5');
    $hora = \App\Models\Configuracao::get('email_envio_auto_hora', '09:00');

    // Compara usando o horário de Brasília — o servidor roda em UTC
    $agora = now()->setTimezone('America/Sao_Paulo');

    if ($agora->day === $dia && $agora->format('H:i') === $hora) {
        \App\Jobs\EnviarRelatorioFechamentoJob::dispatch($agora->format('Y-m'), null);
    }
})->everyMinute()->name('checa-envio-relatorio-fechamento');

// Phase 40 — Shadow mode ML diário às 13h BRT (1h depois do sugadores:analyze das 12h).
// Só dispara pras empresas em SUGADORES_ML_SHADOW_COMPANIES (config/sugadores.php).
// NÃO escreve em `sugadores` — apenas em sugador_provider_runs/items (gate REQ-40-02).
Schedule::command('sugadores:shadow-ml --company=all --days=1')
    ->dailyAt('13:00')
    ->timezone('America/Sao_Paulo')
    ->name('sugadores-shadow-ml-daily')
    ->onOneServer()
    ->withoutOverlapping();

// Phase 46 — Snapshot diário do score de desempenho de cada analista/estrategista.
// Roda às 13:30 BRT, logo após a cascata D-1 terminar (SyncPolosFaturamentoJob 13:00).
// Lê dados já consolidados do dia + persiste em desempenho_score_snapshots para
// alimentar deltas (vs ontem / vs semana passada) e gráfico de evolução temporal.
// Phase 74 D-08 — motor internamente reescrito para o DesempenhoScoreService v2;
// snapshot diário grava mes_referencia=NULL (modo D-02).
Schedule::command('desempenho:snapshot-scores')
    ->dailyAt('13:30')
    ->timezone('America/Sao_Paulo')
    ->name('desempenho-snapshot-scores')
    ->onOneServer()
    ->withoutOverlapping();

// Phase 74 D-08 / DESEMP-09 — Consolida snapshot mensal fechado.
// v18.0 · Fase 105 (D2, NPSWIN-03): congela no ÚLTIMO DIA do mês de coleta
// (fim de M+1), consolidando a competência M cujo NPS acabou de ser
// coletado — não mais no dia 1 (início da coleta de M+1, quando quase
// nenhuma resposta existia ainda). Consequência aceita: o pagamento de
// junho desliza pro fim de julho / início de agosto (não começo de
// julho) — decisão D2, sem snapshot provisório + refechamento.
// Idempotente via updateOrCreate((user_id, mes_referencia)). Aceita
// --mes=YYYY-MM para reprocessamento manual (catch-up pós-incident).
// Users sem carteira são pulados (DESEMP-10).
Schedule::command('desempenho:consolidar-mes')
    ->lastDayOfMonth('14:00')
    ->timezone('America/Sao_Paulo')
    ->name('desempenho-consolidar-mes')
    ->onOneServer()
    ->withoutOverlapping();

// Ajuste 2026-07-10 (audit margem-luiz-ana) — sincroniza custo/margem via Adman
// para empresas com OAuth ML ativo. Após o cutover Adman→ML (commit c85b86f,
// 01/06), essas empresas ficaram sem `contribution_margin` porque a API do ML
// não expõe CMV. Roda 11:20 BRT, 15min após o ml:sync (11:05) — mesmo horário
// da cascata D-1, complementa sem sobrescrever revenue/ad_spend do ML.
Schedule::command('adman:sync-margem')
    ->dailyAt('11:20')
    ->timezone('America/Sao_Paulo')
    ->name('sync-adman-margem-oauth-ml')
    ->onOneServer()
    ->withoutOverlapping();

// Ajuste 2026-07-10 (audit performance-lentidao) — pré-aquece o cache Redis do
// compute() de desempenho a cada 8min. TTL do cache é 10min (mês em curso),
// então 8min garante 2min de margem antes de expirar. Faz o custo pesado
// (~70s cold, ~150+ HTTP calls ao ML) rodar em background e nenhum user cai
// em cold miss. Roda entre 7h e 22h (horário útil) — fora disso deixa o cache
// naturalmente expirar (sem gasto de rate limit).
Schedule::command('desempenho:warm-cache')
    ->cron('*/8 * * * *')
    ->between('7:00', '22:00')
    ->timezone('America/Sao_Paulo')
    ->name('desempenho-warm-cache')
    ->onOneServer()
    ->withoutOverlapping()
    ->runInBackground();

// Fase 135 Plano 07 — reavalia periodicamente os passos automáticos que
// ficaram esperando (aguardando_coleta/indeterminado/aberto-com-auto_fonte,
// D-05/D-09/D-11). Existe porque o resolver do passo 8 (acervo ML) DISPARA
// a coleta e devolve o controle na hora — a cadência de 10min é casada com
// dois limites: o timeout de 30min da camada barata do acervo
// (SyncMlAcervoCompanyJob), dando margem de sobra para reconferir depois
// que o job termina; e o rate limit de 10 rpm da Adman (o throttle de 7s do
// AdmanGrantResolver já respeita a chamada individual — esta cadência evita
// empilhar sondas na fila entre uma passada e outra). A trava de não
// sobreposição abaixo é obrigatória: uma passada atrasada não pode se
// sobrepor à seguinte.
Schedule::command('onboarding:reavaliar-passos')
    ->cron('*/10 * * * *')
    ->timezone('America/Sao_Paulo')
    ->name('onboarding-reavaliar-passos')
    ->withoutOverlapping();

// Debug hubspot-handoff-sem-contatos (2026-07-27) — fix sistêmico do race
// condition/eventual consistency do HubSpot: o webhook processa o deal
// fechado quase instantaneamente, mas as associações deal→company/contacts
// só ficam consultáveis via API segundos depois (7s–32s observado). Varre
// companies de origem HubSpot com hubspot_company_id/contact_id vazios e
// reprocessa via o mesmo mecanismo de replay do hubspot:reprocess-event.
// A cada 3min: tempo suficiente pro HubSpot assentar (janela mínima de 2min
// já embutida no comando) sem acumular atraso perceptível pro Comercial.
Schedule::command('hubspot:reenriquecer-handoff')
    ->everyThreeMinutes()
    ->timezone('America/Sao_Paulo')
    ->name('hubspot-reenriquecer-handoff')
    ->onOneServer()
    ->withoutOverlapping();

// ═══ Fase 130 — Rede de segurança Clicksign (REDE-02, REDE-04, D-06/D-09) ═══
//
// Três comandos, três horários distintos, todos cedo — ANTES da cascata D-1
// (adman:sync às 11:00). A varredura de reconciliação enfileira jobs que
// disputam o bucket GLOBAL de 3 chamadas/min da Clicksign
// (`RateLimited('clicksign-webhook')`, ver AppServiceProvider::boot()); rodar
// antes do pico de sync do Adman evita competir por essa janela de fila com
// qualquer outra rotina.
//
// `withoutOverlapping()` é obrigatório nos três: a varredura pode enfileirar
// dezenas de jobs, e nenhuma das três rotinas pode se sobrepor à execução
// anterior de si mesma.
//
// **Limitação estrutural da D-09, repetida aqui por escrito (não escondida):**
// este trio detecta "um destes comandos parou de rodar" (bug, exceção,
// remoção acidental do agendamento). NENHUM dos três detecta o `schedule:run`
// do sistema operacional parar de disparar por inteiro, porque todos os três
// DEPENDEM dele para rodar — inclusive `clicksign:verificar-varredura`, que
// existe justamente para vigiar os outros dois. Monitorar o cron do SO é
// responsabilidade de infraestrutura, fora do escopo desta fase.
//
// Lembrete (Out of Scope de REQUIREMENTS-v22.md): esta reconciliação é REDE
// DE SEGURANÇA, nunca o mecanismo principal — o webhook (Fase 129) é. Não
// aumentar a frequência destes agendamentos para transformar a rede de
// segurança em polling primário.

// 07:00 — a varredura em si (D-07 aguardando_assinaturas / D-08 PDF
// pendente). Primeiro do trio, com folga antes do pico de sync das 11:00.
Schedule::command('clicksign:reconciliar')
    ->dailyAt('07:00')
    ->name('clicksign-reconciliar')
    ->withoutOverlapping();

// 07:30 — alerta de contrato preso (D-02/D-03/D-04). 30min depois da
// varredura, tempo suficiente para os jobs enfileirados às 07:00 já terem
// sido processados pelo bucket de 3/min antes deste comando ler o estado
// local mais atualizado possível.
Schedule::command('clicksign:alertar-presos')
    ->dailyAt('07:30')
    ->name('clicksign-alertar-presos')
    ->withoutOverlapping();

// 08:00 — checagem de ausência (D-09). Roda em horário DIFERENTE e DEPOIS da
// varredura, com 1h de folga: ela existe para ler o carimbo que a varredura
// das 07:00 acabou de gravar em Configuracao (`clicksign_reconciliacao_status`).
Schedule::command('clicksign:verificar-varredura')
    ->dailyAt('08:00')
    ->name('clicksign-verificar-varredura')
    ->withoutOverlapping();

// Fase 160 Plano 04 (FOTO-03, D-02) — varredura diária que recolhe foto de
// referência do Creative Engine esquecida (job morto, operador que
// desistiu). A deleção principal acontece NA HORA da aprovação
// (`MlbAnuncioController::criativoAprovar()`); isto é a rede de segurança.
// Diária, por idade do REGISTRO (não do arquivo) — ver docblock do comando.
Schedule::command('creative:limpar-referencias')
    ->dailyAt('04:10')
    ->name('creative-limpar-referencias')
    ->withoutOverlapping();

// Demandas Dev — o Meet anexa gravação, transcrição e anotações do Gemini ao
// evento alguns minutos depois do fim da reunião. A cada 30 min puxa esses links
// das reuniões dev encerradas nos últimos 3 dias (só preenche link vazio).
Schedule::command('demandas-dev:buscar-gravacoes')
    ->everyThirtyMinutes()
    ->name('demandas-dev-buscar-gravacoes')
    ->withoutOverlapping();

// Publicador — promoção automática pós-publicação (10/10/2026, learnings publicador-ml §19). O
// desconto individual dura no máximo 14 dias: o ciclo ativo cujo fim passou vira o seguinte (de hoje a
// hoje+13) se o anúncio continua ativo e com o mesmo preço; preço mudado ou anúncio encerrado encerram.
// 00:05 de São Paulo: o ciclo anterior acabou às 23:59:59 de ontem. Também reenvia Job perdido.
Schedule::command('publicador:promocoes-renovar')
    ->dailyAt('00:05')
    ->timezone('America/Sao_Paulo')
    ->name('publicador-promocoes-renovar')
    ->withoutOverlapping();

// Publicador — imagens por IA automáticas que o limite diário barrou (22/10/2026): o rascunho marcado num dia
// anterior volta para a avaliação (fila `creative`). 06:05 de São Paulo: o limite do dia já zerou e as imagens
// ficam prontas antes de o time chegar. Fora do minuto 06:00 de propósito: o `adman:warm-diff` das 06:00 roda em
// primeiro plano e segura o resto daquele minuto (em 23/10 levou 1h13 e este comando só rodou às 07:13).
Schedule::command('publicador:imagens-adiadas')
    ->dailyAt('06:05')
    ->timezone('America/Sao_Paulo')
    ->name('publicador-imagens-adiadas')
    ->withoutOverlapping();

// Publicador — releitura diária do estado dos anúncios publicados (R17, 22/10/2026). O ML pausa ou põe em
// revisão DEPOIS de criar, e a lista final do editor seguia "Publicado". Uma vez por dia: os publicados nos
// últimos `dias` que não foram lidos nas últimas `horas`, até `teto` anúncios, em Jobs de `lote` espaçados
// (`publicador.releitura_publicados`). Só GET no ML, só conta liberada do mesmo vendedor. Depois da renovação
// de tokens das 08:00 (fora da janela os tokens dos Polos estão vencidos). `PUBLICADOR_RELEITURA_ATIVO=false` desliga.
Schedule::command('publicador:reler-publicados --aplicar')
    ->dailyAt((string) config('publicador.releitura_publicados.horario', '09:20'))
    ->timezone('America/Sao_Paulo')
    ->name('publicador-reler-publicados')
    ->when(fn () => (bool) config('publicador.releitura_publicados.ativo', true))
    ->withoutOverlapping()
    ->onOneServer();

// Publicador — Jardinagem mensal dos publicados pela árvore do MAG (23/10/2026). Todo dia, analisa só o
// anúncio cujo mês FECHOU hoje (`publicador.jardinagem.dias_do_ciclo`): cada um uma vez por mês, no seu dia.
// Só GET no ML (visitas da janela + `sold_quantity`), só conta liberada do mesmo vendedor. Depois da releitura
// das 09:20 (que diz quem está pausado/encerrado). Nasce DESLIGADA (`PUBLICADOR_JARDINAGEM_ATIVO`, padrão false, 23/10).
Schedule::command('publicador:jardinagem --aplicar')
    ->dailyAt((string) config('publicador.jardinagem.horario', '09:40'))
    ->timezone('America/Sao_Paulo')
    ->name('publicador-jardinagem')
    ->when(fn () => (bool) config('publicador.jardinagem.ativo', true))
    ->withoutOverlapping()
    ->onOneServer();

// ═══ Publicador — fila de publicação em lote (10/10/2026, learnings publicador-ml §20) ═══
//
// Todo minuto: fecha o produto que terminou de publicar e começa os próximos de cada fila ativa — em rodadas
// de `produtos_por_rodada` produtos (Clássico + Premium, todas as cores; padrão 5), uma rodada a cada
// `intervalo_minutos` (padrão 20, os dois ajustáveis na tela) e nunca por cima da anterior, dentro da janela,
// no máximo 2 inícios por minuto somando todas as filas. Nada aqui fala com o ML: a publicação roda no
// `PublicarRascunhoJob` (fila `high`). `withoutOverlapping(10)`: uma passada lenta não se sobrepõe à
// seguinte; `onOneServer`: um servidor só anda a fila.
Schedule::command('publicador:fila-publicacao')
    ->everyMinute()
    ->name('publicador-fila-publicacao')
    ->withoutOverlapping(10)
    ->onOneServer();

// ═══ Publicador — o portão de Aprovação espelha o que a fila FEZ (Fase 193, plano 04) ═══
//
// Todo minuto, LOGO DEPOIS do `publicador:fila-publicacao`: a oferta aprovada que ainda não entrou na fila
// entra (a 2ª chance das decisões 21 e 23); item `publicando` leva a oferta a "publicando" (e aí a edição
// fica bloqueada); item terminado com o anúncio criado grava o MLB e só então leva a "publicado"; sem nada
// criado, leva a "falha" com o erro REAL, preservando a revisão aprovada. Item em voo no ML
// (`PENDING`/`SENT`/`UNKNOWN`) NÃO é tocado — RN-93, mexer nele duplicaria anúncio.
//
// ⚠️⚠️ EM QUE FILA ISSO RODA, E POR QUÊ — a resposta, com a medição que a sustenta:
//
//  · ESTE COMANDO NÃO É FILA. É passo de minuto, idempotente, que só LÊ o banco e move andamento pela
//    única porta (`AndamentoDaOfertaService::mover()`). Zero job despachado, zero requisição ao Mercado
//    Livre — nem leitura. `withoutOverlapping(10)`: uma passada lenta não se sobrepõe à seguinte (duas
//    simultâneas poderiam mover a mesma oferta duas vezes); `onOneServer`: um servidor só anda o portão.
//
//  · A PUBLICAÇÃO EM SI roda no `PublicarRascunhoJob`, fila `high`, e JÁ ERA ASSIM — esta fase não muda a
//    fila de ninguém. A razão está medida no projeto: a fila de produção é REDIS (a tabela `jobs` dá 0 e
//    ENGANA quem a consulta), e em 16/09/2026 179 jobs de acervo do ML na `default` seguraram um webhook da
//    Clicksign POR HORAS. Publicação disparada por quem acabou de aprovar não espera atrás do sync do
//    acervo. Não é `creative` (a fila do outro dev, onde roda geração paga) e não é `default`.
//
//  · DEPOIS DO DEPLOY: o `deploy.sh` só reinicia `ecf-worker:*`. Para pegar `ecf-worker-high` SEM MATAR job
//    em andamento é obrigatório `sudo -u www-data php artisan queue:restart` — `supervisorctl restart`
//    mataria uma publicação (ou uma geração paga) no meio.
//
//  · A ORDEM IMPORTA, e é barata: o portão vem DEPOIS da fila para espelhar o que aquela passada acabou de
//    fechar. Por ser idempotente, inverter a ordem só atrasa um minuto — nunca corrompe.
//
// Rodar à mão é seguro (é o mesmo passo): sem oferta esperando a fila, não faz nada e não imprime nada.
// A trava de "ligar publicar" continua sendo `publicador.contas_liberadas.*` (fail-closed, lista vazia =
// ninguém) — nenhum interruptor novo, que faria duas verdades sobre quem pode publicar.
Schedule::command('publicador:portao-publicacao')
    ->everyMinute()
    ->name('publicador-portao-publicacao')
    ->withoutOverlapping(10)
    ->onOneServer();

// Agente ECF Publicador (AG-03, 20/10/2026): o que o agente terminou de preparar entra na fila de Aprovação.
// Só lê o banco e cria a oferta `aguardando_aprovacao` — não aprova, não publica, não chama IA nem ML. Sem conta
// com o agente ligado, não há execução `preparando` e a passada não faz nada.
Schedule::command('publicador:agente-encaminhar')
    ->everyMinute()
    ->name('publicador-agente-encaminhar')
    ->withoutOverlapping(5)
    ->onOneServer();

// Agente (AG-06): a varredura limitada — produto novo nas lojas com o agente ligado e ativo, no máximo 5 por loja
// por passada, dentro da janela, do limite diário e do teto da fila da loja. Também retoma execução `admitida`
// que parou. A IA só é chamada pelo preparo de sempre (fila `publicador-ia`).
Schedule::command('publicador:agente-varrer')
    ->everyFifteenMinutes()
    ->name('publicador-agente-varrer')
    ->withoutOverlapping(15)
    ->onOneServer();

// Trilha de produtos (2ª entrega, 02/11/2026): a data da onda solta o robô — a onda do dia D começa às 00h07 de São
// Paulo, e cada passada pede o preparo de até `trilha.ondas.lote` produtos por empresa (o resto vai na seguinte).
// Minutos 7/22/37/52: fora do 06:00 (o `adman:warm-diff` segura o agendador naquele minuto) e dos agendamentos
// das :05. Só roda com empresa na trilha de trabalho (`TRILHA_TRABALHO_EMPRESAS`, nasce vazia). O log em arquivo
// próprio porque `LOG_LEVEL=error` em produção esconde o `Log::info`.
Schedule::command('trilha:soltar-ondas --aplicar')
    ->cron('7,22,37,52 * * * *')
    ->timezone('America/Sao_Paulo')
    ->name('trilha-soltar-ondas')
    ->when(fn () => \App\Support\Trilha\TrilhaDeTrabalho::empresas() !== [])
    ->withoutOverlapping(10)
    ->onOneServer()
    ->appendOutputTo(storage_path('logs/trilha-ondas.log'));

// Fase 184 (BLING-13) — keep-alive ESPALHADO dos tokens do Bling. De hora em
// hora, e NUNCA uma rajada diária: o access_token do Bling dura ~6h e o
// refresh_token 30 dias, então uma rodada por hora já espalha a carga
// naturalmente, enquanto uma rodada diária única reproduziria a mesma rajada
// do `ml:refresh-tokens` (que renova tudo de uma vez). 20 chamadas a
// /oauth/token em 60s bloqueiam o IP da VPS por 60 minutos, para TODOS os
// clientes do Bling — não só o desta fase. `withoutOverlapping(55)` deixa o
// mutex expirar antes da rodada seguinte se o processo morrer no meio.
Schedule::command('bling:renovar-tokens')
    ->hourly()
    ->timezone('America/Sao_Paulo')
    ->name('bling-renovar-tokens')
    ->withoutOverlapping(55)
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/bling.log'));

// Fase 184 (BLING-25, BLING-26) — a varredura periódica do estoque do Bling. Os quatro
// motivos de cada parte, para ninguém "simplificar" depois:
// - 30 MIN porque não existe "alterado desde" no saldo do Bling: sem webhook (Fase 2), a
//   varredura é o único caminho para o estoque chegar sozinho; custo medido de 8-16
//   chamadas por varredura, para 500 produtos / 800 SKUs.
// - withoutOverlapping(25) porque a rodada seguinte vem em 30 min: um mutex de 25 min
//   expira ANTES dela, então um processo morto não deixa o estoque parado para sempre
//   (mesma lição do withoutOverlapping(180) do polos:warm, acima).
// - onOneServer() porque a varredura consome a cota DO CLIENTE, e duas máquinas rodando
//   juntas a dobrariam.
// - runInBackground() porque a fila default de produção vive congestionada (mesmo motivo
//   do bling:renovar-tokens acima) e a fila que atende quem está esperando resposta na
//   hora não é lugar para uma varredura de catálogo inteiro.
Schedule::command('bling:estoque')
    ->everyThirtyMinutes()
    ->timezone('America/Sao_Paulo')
    ->name('bling-estoque')
    ->withoutOverlapping(25)
    ->onOneServer()
    ->runInBackground()
    ->appendOutputTo(storage_path('logs/bling.log'));

// Fase 202-08 — lê os contratos ASSINADOS da Clicksign (prazo + data da assinatura), fonte da verdade do
// término. Só grava na tabela do acervo; incremental. 07:05, antes do `renovacao:verificar` (07:35).
Schedule::command('contratos:ler-clicksign')
    ->dailyAt('07:05')
    ->timezone('America/Sao_Paulo')
    ->name('contratos-ler-clicksign')
    ->withoutOverlapping()
    ->runInBackground();

// Fase 202-08 — recalcula o término dos contratos ativos com o que a leitura das 07:05 trouxe (contrato
// assinado > HubSpot > 12 meses; renovação automática do contrato). `manual` e `renovacao` nunca mudam.
// Antes do `renovacao:verificar` (07:35), que corrige/dispensa os ciclos cujo término mudou.
// Autorizado pelo usuário em 09/11/2026, depois de conferir a primeira rodada em produção.
Schedule::command('contratos:calcular-termino --aplicar')
    ->dailyAt('07:15')
    ->timezone('America/Sao_Paulo')
    ->name('contratos-calcular-termino')
    ->withoutOverlapping();

// Fase 202 — renovação contratual: verificação diária dos contratos na janela de renovação. O próprio
// comando respeita a chave `renovacao_automatica_ativa` (nasce DESLIGADA) e o modo simulação; cada ciclo
// vira um job na fila `high`. 07:35 fica fora do minuto 06:00 (o `adman:warm-diff` segura aquele minuto).
Schedule::command('renovacao:verificar')
    ->dailyAt('07:35')
    ->timezone('America/Sao_Paulo')
    ->name('renovacao-contratos-verificar')
    ->withoutOverlapping();
