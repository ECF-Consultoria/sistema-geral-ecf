# Painel Polos — status, meta e as armadilhas de mexer nisso

Leitura obrigatória antes de tocar em **status de empresa**, **Distribuição de status**,
**meta por polo** ou no **flag de problema**. Concentra o que não é dedutível do código.

---

## 1. "Problema" não é mais sinônimo de "fora da meta" (quick 260805-dzu, 2026-08-05)

Até 05/08/2026 `mlb_empresas.problema = true` tinha **precedência máxima** em
`PolosController::calcularStatus()`: a empresa caía no status `Problema` e sumia da meta
do polo. Na prática o time usava o flag para qualquer coisa — inclusive problemas básicos
— e isso distorcia a Distribuição de status.

Hoje quem decide é **`problema_desconsidera_meta`** (bool, default `false`):

- `false` → a empresa **continua contando**: No alvo / Em progresso / Não, conforme faturamento.
- `true`  → status `Problema`, fora da meta (comportamento antigo).

Regras que **não** são óbvias lendo o código:

- **O default `false` é intencional e retroativo.** A migration fez as 30 empresas já
  marcadas voltarem a contar pra meta — foi decisão do usuário ("problemas básicos não
  deveriam desconsiderar da meta"), não descuido. Não "conserte" isso invertendo o default.
- **Só existe um ponto de decisão**: `PolosController::desconsideraDaMeta()`. Todo call site
  de `calcularStatus()` passa por ele. Se aparecer um cálculo novo de status, use o helper —
  ler `$ativo['problema']` direto reintroduz o bug.
- ~~**Roster de mês fechado não tem os flags.**~~ **CADUCO desde 02/09** — ver §12.3:
  `polos_roster_snapshots` congela `problema` e `problema_desconsidera_meta` todo dia às
  23:40, e `montarAtivosDoMes()` prefere o congelado. O flag **sobrevive** ao fechamento do
  mês (vale o estado da última congelada). A reconstrução pelo CSV, que de fato perde os
  flags, virou fallback para mês sem roster congelado.
- `statusAgregado()` (pior status do polo) continua com `Problema` no topo da prioridade —
  vale para quem realmente saiu da meta.

### 1.1 ⚠️ "Desconsiderar da meta" NÃO tira ninguém da aritmética do polo (2026-09-21)

O nome engana, e a abertura desta seção ("sumia da meta do polo") descreve a **intenção**,
não a mecânica. Em `agregarPorPolo()` os três acumuladores são **incondicionais** —
`desconsideraDaMeta()` só alimenta `calcularStatus()`:

```php
$grupos[$localidade]['faturamentos'][] = $tgmv;   // numerador do polo
$grupos[$localidade]['limiares'][]     = $limiar; // DENOMINADOR do polo
$grupos[$localidade]['statuses'][]     = $status;
```

Para uma empresa com `problema_desconsidera_meta = true`: o limiar dela **continua inflando
a meta do polo**, o faturamento **continua somando** no `pct`, ela **continua no total** do
donut (`distribuicaoStatus()` faz `$contadores['total'] = count($ativos)`) e, como `Problema`
tem prioridade máxima no `statusAgregado()`, **o polo inteiro passa a exibir badge
"Problema"** por causa dela.

O flag é mecanismo de **rotulagem**, não de exclusão. Não existe hoje forma de tirar uma
empresa da meta sem `arquivar()` — que significa "saiu do programa" e foi o que custou
R$ 900 mil/mês invisíveis no caso Spinella (§11.1). Quando pedirem "a empresa X não deveria
contar", não prometa que o toggle resolve: ou é código novo, ou é a métrica (§12.4).

## 2. A suíte de Polos tem falhas antigas — não as confunda com regressão sua

Em 2026-08-05, rodando `origin/main` num worktree limpo, `tests/Feature/Phase38/PolosControllerTest.php`
e `tests/Feature/Polos/PolosFaturamentoSnapshotTest.php` já davam **10 falhas**:

- os testes montam faturamento pelo **CSV** (`TGMV_LC`), mas o cálculo migrou para a **Adman**
  (`gross_billing`, sem fallback CSV) — todo teste de status dá `Não` onde espera `Sim`;
- `SyncPolosFaturamentoJob` mudou de assinatura → `ArgumentCountError` nos 2 últimos.

Antes de atribuir qualquer falha dessas suítes ao seu trabalho, **rode o baseline** (worktree
de `origin/main` + junction do `vendor/`). E cuidado: `git worktree remove --force` sobre uma
junction do Windows já apagou o `vendor/` real do repo principal (incidente 260731) — remova a
junção com `rmdir` **antes** de remover o worktree.

## 3. "Empresa polo" é `MlbEmpresa`, não `Company`

Das **285** empresas do projeto POLOS ativas, apenas **3** têm `company_id` preenchido
(medido em 2026-08-05). Qualquer módulo novo que precise listar "as empresas polos" e for
amarrado a `companies` **nasce vazio**. Foi por isso que o PPA Polos passou a apontar para
`mlb_empresas` (`ppas.mlb_empresa_id`, com `company_id` nullable).

O recorte de POLOS é `projeto = 'POLOS'` com fallback em `MlbEmpresa::FASE_PARA_PROJETO`
(campo `projeto` é canônico desde a migration 000010) — e **sempre** com `scopeAtivas()`:
empresa arquivada não conta em meta, faturamento nem listagem.

## 3b. Coluna nova no Painel Polos: onde o campo mora decide tudo (quick 260810-dv6)

As colunas da planilha se dividem em duas famílias, e escolher a errada custa um endpoint:

- **`mlb_empresas`** — só `fase` e `polo` (`SEM_FICHA_OK` no `Painel.jsx`). Salvam via
  `mlb.empresas.update`, que **zera campos omitidos** — por isso o painel manda o
  `payload_empresa` inteiro junto. Campo novo aqui exige um PATCH dedicado (foi o que o
  `cust_id` ganhou).
- **`mlb_implementacoes`** — todo o resto. Salva por bloco (`BLOCO_DE[campo]` →
  `mlb.implementacao.bloco.{identificacao,acessos,produtos,logistica}`), PATCH parcial, sem
  rota nova: basta uma entrada em `BLOCO_DE`, a validação no bloco e a prop em
  `PolosController::painel`. **Custo**: empresa sem ficha mostra "criar ficha" na célula —
  eram **15 de 284** POLOS ativas em 2026-08-10 (95% têm ficha).

**Não reaproveite `grupo_whatsapp` para outra coisa.** É `boolean` e `MetasPanel` /
`EntrantesM0Panel` derivam o realizado da aba Metas dele (`e.grupo_whatsapp === true`) —
mudar o tipo quebra a contagem de entrantes **sem erro nenhum**. Quando faltou guardar o
link do grupo, entrou campo separado (`link_whatsapp`) em vez de alargar o boolean.

Ao acrescentar coluna, três lugares têm de andar juntos ou o cabeçalho desalinha do corpo:
`COLUNAS` (defs do AutoFiltro), `COLS_POR_LENTE` (ordem por lente) e o fragmento de célula
correspondente em `LinhaPainel`. E confira o `colSpan` do drawer — é um número fixo que já
ficou defasado duas vezes.

## 4. Página React que só delega precisa ser componente de verdade

`export { default } from '../../Ppa/Index'` **não entra no manifest do Vite**: o bundler
elimina o módulo e a página morre em runtime com *"Unable to locate file in Vite manifest"*.
O erro não aparece no build — só quando a rota é acessada (ou num teste Inertia).

Use um wrapper real:

```jsx
import PpaIndex from '../../Ppa/Index';
export default function PolosPpaIndex(props) { return <PpaIndex {...props} />; }
```

Motivo de existir a página delegante: o menu (`AppLayout.isActive`) casa o item ativo por
**prefixo do nome do componente**. `Polos/Ppa/Index` não colide com o item PPA (`page: 'Ppa'`);
reusar `Ppa/Index` direto deixaria os dois itens acesos ao mesmo tempo.

## 5. "% da meta" do polo não é comparável entre polos (2026-08-26)

`polo.pct` = `faturamento ÷ meta`, e **a meta do polo é a soma dos limiares dos seus ativos**
(D-13: M2=1.000, M3=4.000, M4=8.000) — não um alvo fixo. Consequência que só aparece na tela:
um polo com **um único ativo M2** tem meta de R$ 1.000, então qualquer faturamento real vira
percentual absurdo. Em produção o "Ranking de % da meta" mostrava **Serra Gaúcha 5.668%**
(R$ 57K ÷ R$ 1K) acima de Rio Preto 605% (R$ 1,14M ÷ R$ 189K) — o ranking premiava o polo
menor. Não era bug de cálculo: é a régua fazendo o que foi desenhada para fazer.

Por isso a barra do `RankingProgresso` passou a ser a **Distribuição de status recortada por
região** (% de empresas no alvo, 0–100), com o faturamento rebaixado a linha de apoio.

**O contrato que sustenta isso, e que não está escrito em lugar nenhum do código:**
`agregarPorPolo()` e `distribuicaoStatus()` varrem a **mesma** lista de `$ativos`, chamam o
**mesmo** `calcularStatus($this->desconsideraDaMeta($ativo), ...)`, e cada ativo cai em
**exatamente um** polo (`localidade` do CSV, com fallback em `MlbEmpresa.polo`). É só por isso
que somar `empresas[].status` de todos os polos reproduz o `statusDist` do donut. Se algum dia
`agregarPorPolo()` passar a **descartar** ativo (ex.: exigir presença no CSV), o ranking para de
fechar com o donut **sem erro nenhum** — `tests/js/polosRankingStatus.test.js` existe para travar
essa invariante.

Duas armadilhas de leitura que **sobrevivem** à mudança e não são regressão:

- O `StatusBadge` da linha é `statusAgregado()` — o **pior** status do polo (§1). Um polo com
  90% no alvo continua exibindo badge "Não" se uma única empresa estiver fora. É a régua
  documentada, não inconsistência da tela nova.
- Em `Polos/Index` os chips filtram polos, e o donut "independe do filtro de chips". Com chip
  ativo o rodapé do ranking soma **o subconjunto visível**, não o donut. No Cockpit do
  `Polos/Painel` os dois sempre batem (`polosCk` = todos os polos).

## 6. Fase nova na coluna Fase: 5 lugares, e o sync da planilha pode desfazer (2026-08-27)

`mlb_empresas.fase` é `string(50)` livre — **não existe enum no banco** e `MlbController::updateEmpresa`
valida só `nullable|string|max:80`. Então "adicionar um valor de fase" nunca é migration; é sincronizar
listas espalhadas. Quando "Protocolo Churn" entrou (26/08 → 27/08), foram estes:

1. `MlbImplementacao::ONB_FASE_OPCOES` — **fonte única**. Alimenta o prop `opcoes.fase` do
   `PolosController@painel` e o `Rule::in` do `MlbImplementacaoController` (bloco `identificacao`).
   Sem isso o PATCH da ficha devolve 422.
2. `Polos/Painel.jsx` — `ORDEM_FASE` (ordem do select e da grade), `COR_FASE`, `TONE_FASE`, `VAL_NEG`.
   Faltar em `COR_FASE`/`TONE_FASE` não quebra (tem `?? 'text-white/70'` / `'neutral'`), só fica sem cor.
3. `Polos/Painel.jsx` — `FASES_TERMINAIS`. Só liga o `window.confirm` antes de mover. Vale incluir
   toda fase **fora de `FASES_ESCOPO` (M1–M4)**, porque a empresa desaparece do painel por default
   e sem o confirm isso parece que a linha sumiu.
4. `Mlb/OnboardingFicha.jsx` (`ONB_FASE_OPCOES`) e `Mlb/Empresas.jsx` (`DEFAULT_STATUS`) — são
   **fallback**, mas precisam do valor: select com `value` fora das opções apaga o campo ao salvar.
5. `MlbEmpresa::FASE_PARA_PROJETO` — **não** recebeu. Coerente: `Churn`/`Encerrado` também não estão
   lá. Só importa para empresa **sem** `projeto` gravado, e desde a migration `000010` `projeto` é canônico.

**A armadilha que sobra:** `SyncPolosPlanilha::FASE_MAP` mantém `'PROTOCOLO CHURN' => 'Churn'`.
A fase existe na tela, mas o próximo `polos:sync-planilha --apply` **reverte para "Churn"** toda
empresa cuja célula na planilha diga "Protocolo Churn". Mudar o mapa é uma decisão de dado
(reclassifica linhas já gravadas), não de UI — foi deixada fora do commit de propósito.

**Truque que dispensa `npm ci` no worktree de deploy:** para conferir sintaxe de JSX editado num
worktree sem `node_modules`, reuse o esbuild do checkout principal —
`node_modules/.bin/esbuild --loader:.jsx=jsx --outfile=/dev/null <arquivo>`. Valida parse em ~25ms
(o `--loader=jsx` sem extensão só funciona via stdin). Não substitui `vite build`, mas pega o erro
de sintaxe **antes** do `git reset --hard` da VPS, que é onde ele custaria caro.

## 9. Duas réguas de "entrante" convivem no painel — e uma delas contava churn

Descoberto em 27/08/2026, com dados de produção.

**Régua CANÔNICA (desde 26/08, commit `74280fc6`)**: entrante = `fase === 'M0'`, string
exata da coluna "Fase" da planilha. O checklist **Cust ID + Acesso colaborador + Grupo
WhatsApp deixou de definir entrante** — virou "prontidão de setup", indicador operacional.
Seguem essa régua: `EntrantesM0Panel.jsx` e `ModoTV.jsx`.

**Régua LEGADA (só `MetasPanel.jsx`, a aba "Visão geral")**: entrante = os 3 itens juntos,
recortado pelo mês de `data_solicitacao`, **sem olhar `fase`**. A própria mensagem do
`74280fc6` assume: "MetasPanel intacto — alinhá-lo é follow-up". O follow-up nunca foi feito.

Consequências medidas em agosto/2026 (produção):

| | Visão geral | Entrantes (M0) / Modo TV |
|---|---|---|
| Número | **101** | **95** |
| Composição | 64 M0 + 26 M1 + 2 M2 + 2 M3 + **7 Churn** | 95 em fase M0 |
| Recorte | mês de `data_solicitacao` | estoque acumulado |

As três telas dividem o **mesmo denominador** (`polos_meta_entrada` do mês) com numeradores
diferentes: o semáforo da Visão geral pode acender vermelho enquanto a TV mostra meta batida.

**Corrigido em 27/08 (`c04d2d06`)**: `MetasPanel` filtra fases terminais na ENTRADA
(`semTerminais(empresasProp)`), o que limpa todos os indicadores derivados de uma vez —
antes o churn também inflava evolução mensal, projeção, ranking por polo, contador de
alertas e o card de gargalos (empresa churnada virava pendência acionável "sem Cust ID").
A régua de fase terminal (`Encerrado`, `Protocolo Churn`, `Churn`) foi para
`resources/js/lib/polosEntrantes.js` **com teste** — cópia de régua espalhada por tela foi
o que criou a divergência.

**O que continua divergente e é decisão de produto**: a Visão geral ainda usa os 3 itens +
janela do mês. Alinhá-la à fase M0 muda a série histórica inteira do gráfico de evolução.

**Ao ler "Prontidão de setup" (ex.: Acesso 73/95)**: não é inconsistência com o 95 da meta.
São 22 empresas que a planilha marcou como M0 e ainda não têm acesso de colaborador —
backlog operacional visível de propósito. Só `MetasPanel` ainda trata isso como régua.


## 10. A meta de entrantes FECHA DIA 27 — competência ≠ mês do calendário (2026-08-28)

Regra do time, dita em 28/08/2026 e **não dedutível de lugar nenhum do código ou da planilha**:
o ciclo de entrantes não é o mês corrido. **A competência de agosto vai de 28/07 a 27/08.**
Quem entra do dia 28 em diante já é do mês seguinte.

Até então `MetasPanel` atribuía a empresa ao mês por `data_solicitacao.slice(0, 7)` — mês do
calendário puro. Hoje a régua está em **`resources/js/lib/polosEntrantes.js`**
(`DIA_CORTE_ENTRANTES = 27`, `competenciaDe`, `competenciaDeISO`, `janelaDaCompetencia`,
`diasCorridosNaCompetencia`), travada em `tests/js/polosEntrantes.test.js`.

O que **não** é óbvio:

- **Só vale para entrantes.** M1 e faturamento continuam no mês do calendário. No `ModoTV` isso
  virou código: existem **dois** rótulos de mês (`mesNome`, da competência, e
  `mesNomeCalendario`, do mês corrido) e o fallback de faturamento usa o segundo. Fundir os dois
  faz a parede anunciar "Agosto" enquanto cobra a meta de setembro.
- **Três telas dividem `competenciaDe`**: `MetasPanel`, `EntrantesM0Panel` e `ModoTV`. Mudar a
  semântica da função sem acertar o **rótulo** de cada uma é o pior tipo de erro — a tela fica
  internamente consistente e mente para quem lê. Duas delas tiravam o nome do mês de
  `getMonth()`. Há teste de fiação para isso; ele existe por causa desse risco, não por zelo.
- **É retroativo e não tem snapshot.** A atribuição é derivada de `data_solicitacao` a cada
  render; não existe tabela de fechamento. Mudar `DIA_CORTE_ENTRANTES` reescreve o histórico
  inteiro do gráfico "Evolução de entrantes". O lado bom: entrada lançada com a régua velha
  migra sozinha ao subir o código. O lado ruim: se algum dia isso virar base de pagamento,
  precisa de snapshot **antes**.
- **Virado o dia 27, é a meta do MÊS SEGUINTE que tem de estar cadastrada.** Em 28/08 o painel
  abre em setembro; sem `polos_meta_entrada` para `2026-09` o card perde a fração "32/90" e cai
  no número seco, e o semáforo vira "Sem dados". Não é bug — é o fallback existente batendo numa
  meta que ninguém lançou ainda.
- **Nunca derive a competência de `new Date('YYYY-MM-DD')`.** Isso é meia-noite **UTC** — em
  Brasília volta para o dia anterior e joga toda empresa do dia 28 na competência errada
  exatamente na virada. Por isso existe `competenciaDeISO()`, que lê os dígitos da string.
- **Ritmo e projeção medem dentro da janela 28..27.** Em 28/08 a competência de setembro está no
  dia **1** de 31, não no dia 28 de 31. Com a conta antiga a projeção do `MetasPanel` multiplicava
  o realizado por ~1,1 em vez de ~31, e o "Ritmo/dia" do `ModoTV` contava só os dias úteis que
  sobravam de agosto — exigindo da parede um ritmo dez vezes maior que o real.

Relacionado: §9 (as duas réguas de "entrante" e o filtro de fases terminais) — o corte de
competência é **ortogonal** a ela: `semTerminais()` decide QUEM conta, o corte decide EM QUAL MÊS.

---

## 11. Arquivamento automático já apagou R$ 900 mil/mês do painel (2026-08-31)

O `/polos` divergia da "Planilha de Evolução V4" em **R$ 1,07 milhão** em agosto/2026.
A reconciliação empresa-a-empresa fecha na unha e decompõe assim (ativos M2–M4):

| Ponte planilha → painel | R$ |
|---|---:|
| Planilha M2–M4 (132 custs) | 4.906.830 |
| − filtro de categoria Móveis (**por design**) | −581.752 |
| − Spinella Decor arquivada em 18/07 | −445.381 |
| − defasagem de timing planilha × Adman (131 empresas) | −67.216 |
| − Mabile (M2) sem snapshot do mês | −9.624 |
| + 2 ativas no sistema ausentes da planilha | +34.052 |
| **= painel (faturamento_moveis)** | **3.836.909** |

Três coisas aqui **não** são dedutíveis do código.

### 11.1 O `--arquivar-ausentes` confiava numa planilha editada à mão

`polos:sync-planilha --apply --arquivar-ausentes` arquivou 12 empresas em 18/07 com motivo
"Ausente na planilha V2". Uma delas, **Spinella Decor** (`id=60`, cust `3223656591`),
faturava R$ 898 mil em junho e R$ 604 mil em julho. Sumiu do painel e **ninguém percebeu por
6 semanas** — arquivada não entra no roster do warm, então nem snapshot novo ela gerava; o
rastro era só a divergência com a planilha.

Ausência de uma planilha que a equipe edita à mão **não é evidência de churn**. Corrigido em
`5b2268ce`: a trava `faturamentoRecente()` pula (e reporta) quem tem `faturamento > 0` em
`polos_faturamento_snapshots` nos últimos 3 meses. A trava olha `faturamento` (gross) e não
`faturamento_moveis` de propósito — o critério é "está viva?", e polo que vende fora de
Casa/Móveis continua vivo.

Ao investigar "empresa sumiu do painel", consultar sempre:
`SELECT nome, fase, arquivado_em, arquivado_motivo FROM mlb_empresas WHERE arquivado_em IS NOT NULL`.

### 11.2 O painel mostra só Móveis, mas a UI diz "Faturamento total"

Desde 260707 o painel serve `faturamento_moveis` (net dos itens de raiz `MLB1574`), não o
`grossBilling`. **O rótulo nunca foi trocado** — `Polos/Index.jsx:220` e `Polos/Painel.jsx:1078`
seguem dizendo "Faturamento total". É a maior fonte de "o sistema está errado": o número mudou
de definição e o nome não. Ordem de grandeza: **~13% abaixo do gross** (86,8% em agosto/2026).

O filtro em si é sadio — 90 dos 103 ativos com faturamento têm ≥70% em Móveis. Os outliers são
reais, não bug: JHOLP MIX MAGAZINE é 99% **Pet Shop** e Primus Haus é 83% **Acessórios para
Veículos**. Antes de acusar o filtro, resolver as categorias ao vivo com
`MlCategoriaService::raizId()` — em agosto/2026 resolveu 100%.

**Fragilidade latente:** `raizId()` devolve `null` em qualquer falha da API pública do ML
(timeout/HTTP≠200) → `ehCasaMoveisDecoracao` vira false → o netBilling do item é **descartado
calado** e congela assim no snapshot até o próximo warm. Não há contador de "categoria não
resolvida". Ao investigar subcontagem, ler o log `[MlCategoria]` da janela do warm.

### 11.3 A planilha também erra — não a trate como verdade absoluta

A col. H da aba do mês é `=SUM(K,M,O,Q)` com `VLOOKUP` **por NOME** nas abas semanais
`Agosto-S1..S4` (que têm `CustId` na col. B, ignorado pela fórmula). Em agosto o VLOOKUP não
falhou (H bateu exato com a soma por cust), mas **a Spinella tinha S2=S3=S4 idênticos**
(82.068 colado três vezes): a planilha marcava R$ 445.381 quando a Adman dava **R$ 892.093**.
A planilha subnotificava a própria empresa em R$ 447 mil.

Outras armadilhas da planilha, todas por edição manual: colunas **D e E trocadas** em algumas
linhas (loja no lugar do cust — detectar por "cust é numérico de 6+ dígitos"), cust corrompido
para texto (`Renna Decor` veio com cust `ethan`, resgatável pelo nome nas abas semanais), e
nomes embaralhados na col. A (`gfhadbec bcadeghf`).

### 11.4 Receita de auditoria

Ler o .xlsx com `getOldCalculatedValue()` (lê o cache de fórmula sem recalcular). Cruzar por
cust_id normalizado contra `polos_faturamento_snapshots` (`mes='YYYYMM'`) + `mlb_empresas`
POLOS não-arquivadas. Existe `php artisan polos:audit-faturamento` (read-only).

**O banco local está meses atrás** (só snapshot 202606) — auditar sempre contra a VPS. E o
sync **na fila** (botão "Sincronizar") tem **orçamento de 1500s** a ~11s/empresa: quem não
couber fica sem snapshot e conta **R$ 0 sem erro visível**. (Desde 30/09 o agendamento diário
roda `polos:warm` sem teto — ver §15.) Conferir cobertura antes de concluir qualquer coisa:
`roster M1–M4` vs `COUNT(*) de polos_faturamento_snapshots WHERE mes=...`.

---

## 12. A virada do mês reescrevia o passado — e a métrica tinha trocado sem ninguém decidir (2026-09-02)

Em 48h agosto/2026 foi lido de quatro jeitos: R$ 2,74 mi, R$ 4,73 mi, R$ 4,83 mi e
R$ 5,52 mi. Nenhum era erro de cálculo — eram quatro definições diferentes convivendo.
Quatro correções empilhadas resolveram, e cada uma tem uma lição que não é dedutível do
código.

### 12.1 O time avança TODAS as fases na virada — e o painel lia o passado com elas

Em 01/09 a cascata rodou à mão em uma hora: **M0→M1 100, M1→M2 82, M2→M3 54, M3→M4 37,
M4→Encerrado 43** (324 mudanças, `activity_log`). Como `montarAtivosDoMes()` usava o
cadastro AO VIVO para mês "parcial", agosto passou a ser somado com as fases de setembro
e as 43 empresas que eram M4 (R$ 3,1 mi) sumiram por estarem em `Encerrado`.

**Gatilho:** o CSV publica o mês recém-encerrado DUAS vezes — agosto veio com 547 linhas
`FECHADO` e 547 `PARCIAL`. A regra era `$mapa[$mes] = ... || $parcial`, então uma linha
parcial vencia todas as fechadas. Hoje: o mês é fechado assim que aparece **qualquer**
linha `FECHADO`. A janela se abria em toda virada e ia acumulando — medido no mesmo dia,
julho daria R$ 1,04 mi em vez de R$ 2,71 mi e junho R$ 167 mil em vez de R$ 1,46 mi.

### 12.2 O CSV da Comercial não é o roster do programa

A reconstrução de mês fechado pegava todo seller com `MESES_NO_PROGRAMA` 1/2/3 e chamava
de M2/M3/M4: **185 "ativos" contra os 133 da planilha**. As 40 excedentes são apelidos
crus do ML (`PISA20240413123113`, `DACA20240228101723`) que nunca foram onboardadas —
sem snapshot, entravam no gráfico como "Não vendeu" e derrubavam o "no alvo" de 57,7%
para 43,8%. **Não venderam zero: nunca foram medidas.** Distinguir as duas coisas importa
mais que o total, porque o total não muda (ausente soma R$ 0) mas o percentual afunda.

### 12.3 A correção definitiva: congelar o roster, não inferi-lo

`polos_roster_snapshots` + `polos:congelar-roster` (agendado 23:40 BRT). O mês fechado lê
o próprio roster; a reconstrução do CSV virou fallback para o histórico antigo.

**Receita de backfill, que vale para qualquer módulo:** `--do-log` reconstrói um mês
passado partindo do estado ATUAL e desfazendo, do mais recente para o mais antigo, todo
evento do `activity_log` posterior ao fim do mês (revertendo para `properties.old`), e
descartando quem foi criado depois do corte. Validado contra agosto: 134 ativos
reconstruídos (M2=54 M3=37 M4=43) contra os 133 da planilha. Reverter `arquivado_em`
junto é obrigatório — arquivar é evento de HOJE e não apaga o mês (§11).

### 12.4 O filtro de Móveis trouxe de carona uma troca de métrica

Revertido em 02/09 para o gross da conta. O filtro (raiz `MLB1574`) **não estava bugado** —
a resolução de categoria acerta, JHOLP MIX MAGAZINE é mesmo 99% Pet Shop. O problema era
outro, em três camadas:

- **A Adman só entrega `netBilling` POR ITEM**; o gross existe só no total da conta. Para
  fatiar por categoria foi preciso trocar de métrica junto. Dos ~13% de queda, **~11
  pontos são gross→net e só ~3 são categoria** — a Lutz Home Decor é 100% móvel e mesmo
  assim aparecia R$ 74 mil menor.
- **Os limiares M2=1.000/M3=4.000/M4=8.000 vêm da planilha** ("defaults da planilha",
  D-07), que sempre usou gross, e ninguém os recalibrou. A meta ficou ~13% mais difícil
  por efeito colateral; a Negri Decor ficou a **R$ 49** do limiar por isso.
- **A planilha de Evolução NÃO filtra categoria.** Testado linha a linha: JHOLP entra lá
  com R$ 50.818 (a conta inteira), não com os R$ 396 de móveis; Inova magazine, Millenium
  e Marjorie batem com o gross até o real. Quando alguém disser "a planilha só pega
  móveis", peça a JHOLP: é o caso que separa as duas hipóteses em 30 segundos.

Com gross, agosto reproduz a planilha com **0,1% de resíduo** (R$ 5.524.153 × R$ 5.060.135;
a diferença de R$ 464 mil é 98,9% a Spinella subnotificada NA PLANILHA — §11.3).
`faturamento_moveis` segue calculado e virou a coluna **"% móveis"** da exportação:
"vende ração num polo moveleiro" é decisão de ROSTER, não de métrica.

### 12.5 Armadilha de teste: `vendor` junctionado faz o app bootar na árvore errada

Já sabíamos que junction de `vendor` atrapalha (o autoloader guarda paths absolutos). O
modo novo é pior porque **os testes passam a medir um Frankenstein**:
`Application::inferBasePath()` deriva o base path do diretório do autoloader REGISTRADO —
com `vendor` apontando para o checkout principal, o app boota com o basePath **dele**
(sem os comandos e migrations do worktree) enquanto as classes vêm do worktree pelo
`autoload_psr4`. Sintoma: `artisan list` enxerga o comando novo, mas o teste diz
`CommandNotFoundException`, e a migration nova vira `no such table`.

Solução: `APP_BASE_PATH="C:/caminho/do/worktree" php vendor/bin/phpunit ...`.

Dois avisos de higiene: rodar `composer dump-autoload` de dentro do worktree **reescreve o
autoloader do checkout principal** apontando para `/tmp` — restaure com um `dump-autoload`
rodado do principal e confirme com `grep baseDir vendor/composer/autoload_psr4.php`. E o
`platform_check.php` do repo pode estar desatualizado mascarando que o `vendor/` instalado
já exige PHP mais novo que o da máquina; se o dump quebrar tudo com "requires PHP >= 8.3",
use `--ignore-platform-reqs`.

### 12.6 Miscelânea que custou tempo

- **`created_at` não é fillable no `MlbEmpresa`.** O Eloquent carimba `now()` e descarta o
  valor passado — em teste de backfill toda empresa "nasce hoje" e some do mês passado.
  Gravar à parte com `DB::table()->update()`.
- **Baseline da suíte de Polos em `origin/main`: 2 erros + 9 falhas** (`PolosFaturamentoSnapshotTest`,
  `PainelRespostasChecklistTest`, `PolosPpaTest`). Medir com as mudanças em `git stash`
  antes de caçar regressão.
- **`deploy.sh` exit 1 com "Network error: Software caused connection abort"** depois dos
  caches = queda do plink, não falha do deploy. Conferir por `git log -1`, `stat -c %U app`
  e o uptime dos workers antes de refazer.

---

## 8. Fase nova no painel são SETE lugares — e o sétimo é o que reverte (2026-09-09)

Acrescentar um valor à coluna **Fase** parece uma linha em `MlbImplementacao::ONB_FASE_OPCOES`.
Não é. "Desistência" (09/09/2026) precisou de:

`ONB_FASE_OPCOES` (model) · `ORDEM_FASE`, `FASES_TERMINAIS`, `COR_FASE`/`BADGE_FASE`,
`TONE_FASE`, `VAL_NEG` (`Polos/Painel.jsx`) · `FASES_TERMINAIS` de `lib/polosEntrantes.js` ·
`ONB_FASE_OPCOES`/`negativos` de `Mlb/OnboardingFicha.jsx` · `DEFAULT_STATUS` de
`Mlb/Empresas.jsx` — **e `SyncPolosPlanilha::FASE_MAP`**.

O `FASE_MAP` é o que morde. Ele fundia `'DESISTÊNCIA' => 'Churn'` e
`'PROTOCOLO CHURN' => 'Churn'`: a planilha já trazia as duas palavras, a tela oferecia as
fases separadas, e **todo `polos:sync-planilha --apply` desfazia calado** o que o time
marcava. Não há erro, log nem contador — a fase simplesmente volta para Churn no próximo
sync. É o mesmo estrago que "Aceite no Projeto" e "Encaminhar Comercial" já tinham sofrido
(§ do CHANGELOG da planilha V2).

**Regra:** fase que a UI oferece separada NUNCA pode estar fundida no `FASE_MAP`. Ao
adicionar uma, conferir `mb_strtoupper` da grafia da planilha — com e sem acento.

Fase terminal (`FASES_TERMINAIS`) também muda comportamento: entra no `confirm` da edição
em massa e sai do escopo M1–M4 do AutoFiltro. "Desistência" é terminal, como Churn.

**"Acompanhamento" (TKT-0005, 08/10/2026)** — 30 dias de acompanhamento gratuito de empresa
com problema; o pedido era "não conta na meta". Fora da meta de faturamento ela fica **de
graça**, porque todo roster de meta é lista branca (`M2–M4 + Fechamento` no `PolosController`
e em `PoloRosterSnapshot::FASES_ATIVAS`). Para a meta de entrantes ela entrou em
`FASES_TERMINAIS` de `lib/polosEntrantes.js`, que é o recorte de meta da "Visão geral" —
o nome da constante diz "terminal", mas o papel dela é "fora da meta". Efeitos colaterais
aceitos de propósito, iguais aos de Encerrado: **sem faturamento** enquanto está na fase
(o `polos:warm` só aquece M1–M4), fora do card de faturamento M1–M4 e **fora de
`FASE_PARA_PROJETO`** (só pesa para empresa sem `projeto` gravado). A volta para a fase
anterior é manual — não existe vencimento automático dos 30 dias.

## 9. O "% da meta" de /polos/empresas está travado em 100 de propósito (2026-09-09)

A meta por empresa é **limiar de entrada** (D-13: M2=1.000, M3=4.000, M4=8.000), não alvo
proporcional. Dividir faturamento por limiar produzia números como **MS Decor 2.104,2%** e
**LGN Móveis 1.016,7%** — a coluna deixava de informar. Desde 09/09/2026 a exibição é
`Math.min(pct, 100)`, com o valor real no `title` e uma seta ↑ marcando o estouro.

O que **não** mudou, e não deve mudar junto: `agregarPorPolo()` segue devolvendo o `pct`
cru, a **ordenação da tabela usa o cru** (senão o topo da lista embaralha em empates de
100%), e o `pct` do POLO continua sem teto — ali o problema é outro, e está no §5.

## 10. Comentários de performance: cust_id + mês, nunca `mlb_empresa_id` (2026-09-09)

`polos_comentarios` (migration `2026_09_09_140000`) guarda a explicação do número do mês
("caiu porque ficou sem estoque na S3"), visível só em `/polos/empresas`.

A chave é **`cust_id` normalizado + `mes`**. Amarrar em `mlb_empresas.id` parece mais
correto e é a armadilha: a lista da tela é montada por cust normalizado e, em **mês
fechado**, o roster vem do CSV/`polos_roster_snapshots` — não há `MlbEmpresa` garantida do
outro lado (§3: das 285 POLOS ativas, 3 têm `company_id`). O comentário sumiria exatamente
nos meses históricos, que é quando alguém volta para entender o que aconteceu.

Duas decisões que parecem redundância e não são: `autor_nome` é **snapshot** ao lado do
`user_id` (autoria não pode virar "—" quando o usuário é desativado), e `editado_em` é
coluna **explícita** em vez de comparar `updated_at != created_at` — qualquer `touch()`
futuro marcaria o comentário como editado sem ninguém ter editado nada.

**Desde 08/10/2026 (TKT-0007) o comentário é permanente.** A tela lista os comentários da
empresa de **todos os meses**, o mais recente primeiro, cada um com o mês em que foi escrito
(`mes_label`). O pedido veio da operação, e os dados confirmavam: o time reescrevia todo mês
a mesma anotação ("foi pra consultoria" em setembro e de novo em outubro) e seguia comentando
em setembro já em outubro. **Sem mudança de schema**: `mes` continua obrigatório e gravado
com o mês selecionado, mas virou só referência — a leitura (`comentariosDasEmpresas`) não
filtra mais por ele, só pelos `cust_id` da lista. O docblock da migration ainda descreve a
regra antiga ("comentário de agosto não polui setembro"); vale este parágrafo. Se um dia
pedirem de volta "só deste mês", é filtro no front pelo `mes`, não tabela nova.

## 13. A gaveta da linha é uma célula `colSpan` — ela tem a largura da TABELA, não da tela (2026-09-29)

A gaveta que abre na seta da linha é um `<td colSpan={40}>`. Na Geral a tabela passa de
**5.600 px** (medido na tela local), então a gaveta também passava: o grid de 3 cards dava
~1.500 px para cada um, e a gaveta rolava para o lado junto com as colunas — metade dela
fora da tela. O "Semanal do mês" parecia quebrado: o `SparkSemanal` tinha viewBox fixo
280×92 com `width="100%"`, então a **altura** crescia com a largura (500+ px de gráfico,
pontos de 30 px).

Hoje o conteúdo da gaveta é `sticky left-0` com `width: var(--painel-largura-visivel)`,
variável que um ResizeObserver grava na caixa rolável da tabela (`refCaixaTabela` em
`Painel.jsx`). É CSS var, e não estado, de propósito: estado re-renderizaria as ~300
linhas memoizadas a cada redimensionamento. O `SparkSemanal` passou a medir a própria
largura e manter altura fixa — em qualquer contexto, não só na gaveta.

O que vale para quem mexer ali:

- **Card novo na gaveta herda a largura certa de graça** — desde que fique DENTRO do div
  sticky. Fora dele, volta a ter 5.600 px.
- **SVG responsivo: não use viewBox fixo com `width="100%"`** se a altura não pode crescer.
  E não use `width={px}` fixo: trava o card no tamanho antigo quando a janela encolhe (o
  ResizeObserver nunca vê a largura menor). O padrão do `SparkSemanal` é `width="100%"` +
  viewBox na largura medida.
- **Cache de dado da gaveta que depende do mês leva o mês na chave.** O semanal era
  indexado só por `cust_id`: trocar o mês com a gaveta aberta mostrava as semanas do mês
  anterior. Hoje a chave é `${cust_id}|${mes}`.
- Os PPAs da gaveta (`mlb.polos-ppa.empresa`) trazem **todos os planos da empresa**, de
  qualquer responsável e com rascunho. A lista `/mlb/polos-ppa` também deixou de recortar
  por `mentor_id` em 24/11/2026 (TKT-0039: "qualquer analista edita qualquer PPA"); quem
  tem `mlb.projetos` vê, abre e edita os planos de todos. O PPA de **carteira** (`/ppa`)
  continua recortado por quem criou (UAT de 07/07). O cliente não inclui tarefa: Portal e
  workspace só movem/atualizam.

## 14. O card de faturamento e o "% Geral da meta" contam empresas diferentes — de propósito (2026-09-30)

Pedido do time em 30/09: o faturamento total do projeto soma **M1–M4**; a meta continua
sobre **M2–M4**. Desde então o Painel (e o Modo TV) mostram dois números que **não fecham
entre si**, e isso não é bug:

- Card "Faturamento" = Σ `cockpit.faturamentoPorFase` (M1 + M2 + M3 + M4 [+ Fechamento]).
- "% Geral da meta" = Σ `polos[].faturamento` (só o roster da meta) ÷ `metaFaturamento`.

Em setembro/2026 parcial: R$ 3,74 mi no card × R$ 3,33 mi na base da meta. Quem dividir
o número do card pela meta chega a 117% e vai achar que o 104% está errado. Os sublabels
dizem "M1–M4" e "base M2–M4" exatamente por isso — **não unifique os dois números**, e não
passe a dividir o total pela meta: M1 é onboarding e nunca teve meta (D-01).

No **Modo TV** os dois números dividem UM card (telas Faturamento e Tarefas). Até 24/11 a única
etiqueta dele era "M2–M4: X% da meta", e o total foi lido como M2–M4 (TKT-0038: "o painel só
traz M2 a M4"). Hoje o título é "Faturamento total · M1–M4" e o apoio "Meta (M2–M4): X% de
R$ Y" — os dois textos moram em `components/rotuloFaturamento.js`. O gráfico por polo
("Faturamento vs meta") continua M2–M4 contra a meta, de propósito.

O que não é óbvio lendo o código:

- **M0 fica fora do total, mas dentro da coorte M1.** O card "Coorte M1" é M1 + M0 (D-16);
  o total M1–M4 filtra `fase === 'M1'`. Hoje dá no mesmo porque o `polos:warm` só aquece
  M1–M4 — M0 (89 empresas em 30/09) **não tem snapshot** e entra com R$ 0. Se um dia o warm
  passar a cobrir M0, a coorte cresce e o total não.
- **Fechamento está na base da meta e no total, mas a fase está vazia em produção** (0
  empresas em 30/09) e também não é aquecida pelo warm. Só aparece na quebra se tiver
  empresa.
- **A invariante que o teste trava:** as fases com `naMeta = true` somam exatamente
  Σ `polos[].faturamento`, e suas empresas somam "Empresas ativas". As duas varreduras
  (`faturamentoPorFase()` e `agregarPorPolo()`) leem o mesmo `$ativos` e o mesmo `$fatMes`,
  sem deduplicar. Trocar a fonte de uma sem a outra faz card e meta divergirem **calados**
  (`tests/Feature/Polos/FaturamentoPorFaseTest.php`).
- **O `/polos` antigo (`Polos/Index`) NÃO mudou** — segue somando só M2–M4, filtrado pelos
  chips e com meta = soma dos limiares (§5). Se alguém comparar as duas telas, é esperado
  que o faturamento difira.

### 14.1 `/polos/empresas` lista M1 desde 27/10/2026 — na lista, não na meta

Pedido: "tem empresa gastando ADS no M1 e não estamos vendo, porque não está lá". Eram dois
buracos somados: a tabela só varria o roster da meta, e o sync gravava **`ads = 0` fixo para
M1** ("o AdsCard ignora M1") — mesmo listando, o ADS viria zerado. Hoje o warm apura o ADS de
M1–M4 e a tabela traz as M1 com status **`Sem meta`** (chip "M1"), meta 0 e "—" na % da meta.

- **`Sem meta` nunca vira No alvo / Em progresso / Não.** Os chips de status têm de bater com
  a fatia do donut que trouxe o usuário até a tela (`?status=`), e o donut é só M2–M4.
- **KPIs seguem a regra do card acima:** Faturamento soma tudo (M1–M4); Empresas ativas,
  Meta total e % da meta ficam no roster da meta. Os subtítulos dizem qual é qual.
- **O saldo de ADS do Cockpit não mudou** com o ADS de M1 no snapshot: `adsAdmanDoMes()` só lê
  os cust_ids que recebe, e o Cockpit passa o roster da meta. Quem passar a ler a coluna `ads`
  do snapshot sem filtrar pelo roster vai somar M1 junto.
- **`painelSellers` (JSON do MCP) continua sem financeiro para M1** — `linhasDaVisaoCompleta(…,
  comM1: false)`. O contrato dele é "nulo fora da meta".
- **Mês fechado:** o roster congelado só guarda M2–M4 + Fechamento, então M1 sai do CSV
  (`MESES_NO_PROGRAMA = 0`) cruzado com o cadastro de Polos, e quem já está no roster da meta
  do mês não aparece duas vezes. Não há `ads_desligado`/problema histórico para M1.

## 15. O sync diário só cobria metade do roster — e começava 4h atrasado (2026-09-30)

Pedido: "o faturamento polos atualizar todos os dias automaticamente". Já existia um
agendamento diário às 13:00 — o problema era que ele **não terminava**. Medido em produção
em 30/09: dos 262 custs M1–M4, **130** atualizados no dia, **100** no anterior, e o resto com
`synced_at` de até 29 dias atrás.

Duas causas somadas, nenhuma visível no log (`LOG_LEVEL=error` esconde os `Log::info` do job):

- **Teto de 25 min.** O job tem orçamento de 1500s porque o worker mata em 1800s. Com o ADS
  por adgroup, cada empresa leva ~11,5s → ~130 por execução. O `worker.log` mostrava
  **"25min DONE" todo santo dia** — o sinal de que batia no teto, não de que terminou.
- **4h na fila.** `Schedule::job` só enfileira. A `default` passa das 11h às 17h entupida de
  `SyncMlAcervo*` (API do ML), então o job das 13:00 começava **~17h**.

Correção: o agendamento virou `Schedule::command('polos:warm')->runInBackground()` —
processo próprio, fora da fila, **sem orçamento** (~50 min para 262). O botão "Sincronizar"
continua na fila com o teto de 1500s. Um `Cache::lock` impede duas varreduras juntas (a Adman
aceita ~10 rpm; duas instâncias viram 429 — ver o comentário do `RefreshGrossBillingCacheJob`).

O que não é óbvio:

- **Às 13h a cota da Adman está livre porque a fila está ocupada com o ML**, não com a Adman
  (`SyncAdmanCompany`/`SyncFaturamentoMensal` terminam na faixa das 11h). Se alguém mover
  job pesado de Adman para a tarde, os dois passam a disputar cota.
- **`withoutOverlapping(180)`, não o default.** O mutex padrão vale 24h: se o processo morrer,
  a execução do dia seguinte seria pulada calada.
- **Propriedade nova em job enfileirado precisa de default NA DECLARAÇÃO.** `$orcamento`
  promovido no construtor ficaria não inicializado ao desserializar o job que já estava na
  fila antes do deploy — e ele quebraria. Vale para qualquer job: construtor promovido só
  para propriedades que todo payload antigo já traz.
- **Onde conferir:** cada execução grava uma linha em `storage/logs/polos-warm.log`
  ("atualizadas X/Y em N min" + os custs que ficaram de fora). O resumo vem de **reconsulta**
  ao banco (`synced_at >= início`), não do contador do job. Quem sobra quase sempre é cust
  recusado pela Adman (§8), não falha do sync.

## 16. "ADS ligado/desligado" é automático pela Adman — e o status do adgroup mente (2026-09-30)

Pedido no TKT-0003 (Débora): acompanhar se a campanha está ativa. `mlb_empresas.ads_desligado`
existia desde jun/2026, mas **nenhuma rota gravava nele** — ícone, chip "Ads desligado" e os
alertas do `/polos` e do Painel ficaram sempre zerados sem ninguém notar.

Hoje o sync lê `/ads/{cust}/campaigns` (13:00 no `polos:warm` e 17:30 no `polos:ads-status`) e
grava `ads_desligado` + `polos_ads_status`. Ligado = pelo menos uma campanha `active`.

- **Não use o `status` do adgroup** (`/adgroups/metrics`, que o warm já chama). Medido na
  Império Estofados: 54 adgroups `ACTIVE` com 6 de 11 campanhas `paused`. Parecia sair de graça
  e dá a resposta errada.
- **Conta não vinculada responde HTTP 500 "User is not mentored by agency"** — é permanente, não
  transitório; por isso `fetchCampanhasAtivas` só repete em 429. Essas contas não ganham linha em
  `polos_ads_status` e continuam marcáveis à mão na coluna Sinais. Leitura com mais de 72h
  (`PoloAdsStatus::FRESCOR_HORAS`) também devolve a empresa ao manual.
- **A marcação manual é recusada** para conta com leitura fresca: o sync seguinte a sobrescreveria.
- **É estado de AGORA.** Só o mês corrente lê/grava; o botão Sincronizar de mês passado não
  regrava. Mês fechado mostra o `ads_desligado` congelado pelo `polos:congelar-roster` (23:40).
- As duas varreduras usam a MESMA trava (`polos-sync-faturamento:handle`) — cota de ~10 rpm.

## 17. Tarefas do time: "feito" é estado de HOJE, e o estágio não tem histórico (TKT-0017, 14/10/2026)

A tela "Tarefas" do Modo TV e a sub-aba "Metas → Tarefas do time" mostram cartões
(`polos_tarefas_metas`) com indicador, meta digitada, responsável e prazo. O "feito" de cada
cartão é calculado na hora, no front, por `resources/js/lib/polosTarefas.js` — a régua de cada
indicador foi aprovada pela solicitante e mora SÓ ali (a lista de chaves é espelhada em
`PoloTarefaMeta::INDICADORES`, com teste que trava as duas na mesma ordem).

O que não é dedutível do código:

- **Universo = fases M1–M4, todas** (resposta da solicitante). Não é a base da meta de
  faturamento (M2–M4) nem as "Empresas ativas" do cockpit — o "Total de empresas" da TV (e o
  centro do donut) não fecha com nenhum dos dois, e não deve. Na Visão geral da TV, "Empresas
  com meta" = as de M2–M4 (o mesmo "com meta" da aba Metas) e "Sem faturamento" sai do cockpit
  (M2–M4 com faturamento zero no mês + M1 da coorte) — só admin tem cockpit; os outros veem "—".
- **Nada guarda a evolução.** `mlb_empresas.estagio` fica FORA do `logOnly` do activity_log de
  `MlbEmpresa` (é gerido por `atualizaEstagio()`) e o `polos_roster_snapshots` não grava estágio.
  Por isso "evolução de estágio 1 para 2" virou **estágio-alvo** na tarefa de Publicação (conta
  quem está no alvo ou adiante), e não "quantas mudaram desde segunda". Pedido de gráfico de
  evolução diária exige snapshot novo antes — não há de onde reconstruir.
- **Campanha usa `ads_campanha`** (`PoloAdsStatus::situacaoDaEmpresa`, DEV-43), não o
  `campanha_criada` manual da ficha nem o `ads_desligado` cru: conta sem leitura e sem marcação
  é "não verificada", e não conta como feita.
- **A tela Tarefas da TV é um PÔSTER, não um layout responsivo.** O usuário reprovou a 1ª
  versão (grade adaptativa) e pediu "literalmente igual" ao desenho anexado ao ticket.
  `TarefasTV.jsx` desenha tudo em 1600×1000 px de projeto e escala com `transform` para caber;
  em tela mais larga que 16:10 a largura do projeto cresce (colunas `fr`), a altura fica 1000.
  Não troque por breakpoint: a TV da sala renderiza a ~960×600 CSS px e lá `lg:`/`xl:` não
  disparam. Para conferir sem mexer na janela, abra a página num iframe de 960×600 por cima
  dela (o Modo TV reabre sozinho pelo sessionStorage).
- **Paleta de estágio da TV diverge da grade de propósito.** `COR_ESTAGIO_TV` (vermelho,
  amarelo, verde, violeta, azul) é a do desenho; o badge da grade e a sub-aba seguem com
  `COR_ESTAGIO`. Não "unifique": a TV foi pedida igual à imagem.
- **Indicador `manual`** é a tarefa com lista de empresas escolhida à mão ("Integração de
  anúncios ME1 · 1/4" do desenho): não há coluna da ficha que diga quem está feito, então o
  feito é digitado (`feito_manual`). Os "Próximos passos" do rodapé ficam em `configuracoes`
  (`polos_tv_proximos_passos`, JSON), editados na sub-aba.
- Worktree novo: o `node_modules` do checkout principal pode estar atrás do `package.json` do
  `origin/main` (em 14/10 faltava o `jsqr`) e o `vite build` falha em `Autenticadores/Index.jsx`.
  Aponte a junction para um `node_modules` de árvore com o mesmo `package-lock.json` (`cmp -s`).

## 18. Faturamento manual: só onde a Adman não tem dado, e só 4 pessoas lançam (22/10/2026)

Pedido: "colocar o faturamento de uma empresa polos manualmente; só Dev, admin e a Débora".
Existe para as empresas que a Adman recusa ("Customer not found", "not mentored by agency"
— §15 e §16; o `polos-warm.log` lista quem fica de fora) e que entravam com R$ 0 mudo. Três decisões do usuário que **não** se deduzem lendo o código:

- **"admin" era a CONTA Admin, não o perfil.** A Débora Lima (`consultor.04@`, user 12) já
  tem `role=admin` em produção, junto com outras 11 pessoas. O pedido foi restringir:
  cargo Dev (`is_dev`) + `admin@ecfconsultoria.com.br` + Débora, por e-mail, em
  `PolosController::LANCADORES_FATURAMENTO_MANUAL`. O sistema não tem permissão por pessoa
  (só por setor) — não "simplifique" para `isAdmin()`.
- **A Adman prevalece.** O manual só vale quando a empresa está FORA do mapa da Adman no mês
  (sem snapshot, ou coluna da métrica vigente NULL). Snapshot com R$ 0 é dado e não é
  sobrescrito. A Adman voltando a responder, o lançamento fica com `aplicado=false` e a tela
  mostra "manual" riscado. O servidor recusa lançar quando a Adman já tem dado.
- **Qualquer mês até o corrente**, inclusive fechado e empresa arquivada (o roster de mês
  fechado inclui arquivadas de propósito — caso Spinella, §11.1).

O único ponto de decisão é `faturamentoVigenteDoMes()`; `faturamentoAdmanDoMes()` segue
sendo a leitura CRUA da Adman de propósito (a auditoria `polos:audit-faturamento` compara
Adman × CSV e não pode misturar número digitado). Tabela própria `polos_faturamento_manual`
em vez de coluna no snapshot porque a ausência de linha no snapshot é sinal usado pelo warm
(ordem por `synced_at`, §15) e pela trava do `--arquivar-ausentes` (§11.1). Cada linha de empresa leva
`faturamento_fonte` (`adman` | `manual` | `sem_dado`): pela primeira vez a tela distingue
"sem dado" de "vendeu zero".

## 19. Fila de revisão quinzenal: "atrasada" é NESTE ciclo, e o M1 quase não tem dono (TKT-0027, 27/10/2026)

`/mlb/polos-painel/fila` e `/fila/agenda` (`FilaRevisaoPolos`): cada empresa M1–M4 tem um dia
fixo no ciclo de 10 dias úteis (Seg A … Sex B; Seg A = semana de 26/10/2026, chave
`polos_ciclo_inicio` em `configuracoes`). O que custou descobrir:

- **"Atrasada" tem de olhar o ciclo ATUAL.** A primeira versão contava o último dia previsto
  ≤ hoje, que pode ser do ciclo anterior: quem ganhava dia na agenda (Qui A, numa terça da
  Semana A) aparecia "Atrasada · 12d" por uma quinta de antes da agenda existir. A regra da
  spec é "o dia passou NESTE ciclo sem revisão, ou a última revisão tem mais de 15 dias" —
  travada em `FilaRevisaoQuinzenalTest`. Só a conferência na tela pegou; os testes do
  primeiro desenho passavam.
- **Responsável = o do Painel Polos** (`mlb_implementacoes.responsavel_id`; sem ficha, o da
  empresa — mesma regra do `painelSellers`). Em 27/10/2026: M2–M4 = 200 empresas, todas com
  responsável (Jhonatan 105, Elvis 95); **M1 = 77, só 1 com responsável**. Empresa sem dono
  não entra na fila de ninguém — se pedirem "a fila não mostra as M1", é cadastro, não bug.
- **Sinais que ficaram de fora por falta de dado:** ACOS, vendas por Ads, anúncios ativos e
  promoções elegíveis. O snapshot (`polos_faturamento_snapshots`) só guarda faturamento e
  investimento em Ads; trazer o resto é leitura nova da Adman (~10 rpm, §8.3).
- **Bônus da fila = `manual-credits` da conta** (os R$ 3.000) de `polos_ads_bonificacoes`. A
  Adman só devolve bônus com saldo: bônus gasto até o fim some e a empresa aparece "sem bônus".
- Marcar "feito" sem texto grava só a revisão (`polos_revisoes`), sem comentário padrão —
  um "Revisado sem alterações" apagaria o aviso "Desatualizado" ("sem bônus" × saldo na Adman).

### 19.1 Analista de Conta: trabalho em paralelo, e a fila de revisão só LÊ as pendências (TKT-0035, 11/11/2026)

`/mlb/polos-painel/analista-conta` (`PendenciasContaPolos`, tabelas `polos_pendencias_conta*`):
o analista de Ads encaminha, pelo cartão da fila de revisão, uma pendência que o Analista de
Conta resolve na conta do seller. Três telas (Fila, Agenda, Acompanhamento), feitas em 11/11
nas três fatias da DEV-58.

- **Não é divisão de carteira** (regra do ticket). Nada do módulo escreve em `mlb_empresas`,
  `mlb_implementacoes`, `polos_revisoes` ou `polos_agenda_revisao`; o `PolosFilaController`
  monta a fila ANTES e só junta as pendências na prop `pendenciasConta`. O teste
  `test_revisao_e_carteira_dao_o_mesmo_resultado_antes_e_depois_de_criar_e_concluir` compara
  a fila e a carteira inteiras antes e depois — se ele quebrar, alguém fez a pendência mexer
  na revisão.
- **O papel é a chave `mlb.analista_conta`, sem `mlb.faturamento_polos`.** Quem só tem o papel
  não abre a fila de revisão nem o Faturamento (é de propósito: não herda carteira). Para dar o
  papel a alguém: um setor com essa chave e a pessoa nele (setor próprio — pôr a chave no setor
  Polos daria o papel ao Elvis e ao Jhonatan também). **O Analista de Conta é o Bruno #26**
  ("Bruno"), confirmado pelo dev em 11/11; o #44 (Bruno Pieretti) é outra pessoa.
- **Coordenação = admin** (decisão de 11/11, sem permissão própria) para status e conclusão.
  **O dia planejado NÃO segue essa regra** (decisão do dev em 12/11): só quem tem
  `mlb.analista_conta` vindo de um SETOR planeja (`podePlanejar`, sem o atalho de admin do
  `hasPermission`). Motivo: em produção o Jhonatan é admin, e a Débora pediu que ele só veja o
  dia. Testes com usuário `consultor` não pegam isso — o perfil real dos analistas é que manda.
  Setor `is_system` (Administração, Desenvolvimento) NÃO conta: salvar as permissões dele grava
  o catálogo inteiro (`SetorController::syncPermissoes`), e todo admin viraria Analista de Conta.
- **Reprogramar é outra porta (TKT-0041, 24/11/2026).** A Débora pediu que a coordenação e o
  analista de Ads mudem prazo e dia: no fim do mês as empresas que já bateram a meta vão para
  depois do fechamento. A ação `reprogramar` leva o prazo pedido E o dia planejado para a mesma
  data (dia útil, de hoje em diante), de uma ou várias. Pode o Analista de Conta, admin
  (coordenação) e o responsável da empresa, só nas da carteira dele (`podeReprogramar`, por
  pendência; o resto do lote é ignorado e contado). O arrastar da agenda (`planejar`) continua
  só do Analista de Conta. O prazo anterior e o dia anterior ficam no evento `reprogramada`
  (`de` = prazo, `meta.data_planejada_de`), o motivo em `texto` e o motivo pronto em
  `meta.motivo` (`meta_batida`). Reprogramar não torna a coordenação "quem pegou" (`analista_id`).
- **"Meta batida" na fila** = faturamento ≥ meta do mês no Faturamento Polos (pct ≥ 100, o
  mesmo "No alvo" da fila de revisão), lido por `FilaRevisaoPolos::faturamentoDoMes()`. M1 ou
  empresa sem a linha do mês = sem selo (null), não "não bateu".
- **`data_planejada` já existe na tabela** desde a fatia 1, para a agenda semanal não precisar
  de migration em tabela com dado em produção. Não crie outra coluna para isso.
- **Devolvida volta para Aberta sozinha** quando quem pediu comenta (como o ticket faz com a
  resposta do solicitante). Prazo pedido é obrigatório no formulário e não aceita data passada.
- **Duas réguas de atraso, de propósito.** "Atrasada" = o prazo PEDIDO passou. "Ficou para
  trás" = o dia PLANEJADO pelo Analista de Conta passou sem concluir. A Débora usou "atrasada"
  para as duas no ticket; separar foi decisão de 11/11. A lista "Para hoje" = planejadas para
  hoje + ficaram para trás + atrasadas SEM dia planejado (atrasada já planejada para depois não
  volta para hoje: o Analista de Conta já decidiu).
- **Planejar depois do prazo avisa quem pediu UMA vez por pessoa** por gravação — a seleção em
  massa de 30 cartões não pode virar 30 avisos. Planejar só em dia de semana, de hoje em diante.
- **Acompanhamento = admin ou líder de setor** (`lideranca.dashboard_setor`). "Em aberto" é o
  estado de agora; criadas, concluídas e canceladas contam no período. Cancelada usa
  `updated_at` como data do cancelamento (não há coluna própria).

## 20. A virada reescrevia o mês passado DE NOVO — por uma janela que o §12 não fechou (03/11/2026)

Queixa: "mês passado era ~59% da meta e agora dá 40 e pouco". O número era o **% no alvo**
(Distribuição de status), não o "% Geral da meta" — `polo_meta_faturamento` nunca foi gravada
em `configuracoes` e segue no default de R$ 3,2 mi. Medido em produção:

| Outubro/2026 lido com… | No alvo |
|---|---|
| o roster no ar em 31/10 | 110/200 = **55,0%** |
| o cadastro de 03/11, depois da virada das 08h | 96/224 = 42,9% |
| o roster congelado de outubro (como estava) | 111/227 = 48,9% |

### 20.1 O §12.1 fechou o mês só quando o CSV dizia FECHADO

`listarMeses()` marcava parcial todo mês sem linha `FECHADO`. A Comercial leva dias para
publicar o `FECHADO` (em 03/11 o CSV, baixado em 28/10, tinha outubro só com 613 linhas
`PARCIAL`), e nessa janela o mês passado seguia "corrente" — lido com o cadastro AO VIVO.
A virada de 03/11 08h (M1→M2 74, M2→M3 81, M3→M4 71, M4→Encerrado 48) reescreveu outubro com
as fases de novembro. Um teste (`test_mes_so_com_parcial_continua_parcial`) **travava** esse
comportamento. Hoje: só o mês corrente do calendário é parcial.

### 20.2 O roster congelado era a SOMA do mês, não a foto do fim

`polos:congelar-roster` fazia `updateOrCreate` e nunca apagava: quem passava um único dia em
M2–M4 ficava no mês. Outubro acumulou 27 empresas que saíram no meio do mês — churn e ~13
devolvidas a M1 em 15/10 (as "Customer not found" da Adman, que o time tirou da meta de
propósito). Decisão do usuário em 03/11: **o mês fecha com a foto do último dia** — o comando
remove do mês quem saiu do roster desde a gravação anterior. Roster vazio não apaga nada.

Efeito colateral que a soma escondia: virada feita alguns dias DEPOIS do fim do mês contamina
o mês NOVO (novembro tinha a foto de 02/11, com as fases de outubro; a soma juntaria as duas).

### 20.3 Correção dos dados (03/11/2026)

- **Setembro** estava contaminado desde a virada antecipada de 30/09 16:54 (267 linhas).
  Restaurado com a foto de 29/09 23:40 do backup (166 linhas: M2=80 M3=51 M4=35; as 7 linhas
  mais antigas do backup eram saídas do meio do mês e ficaram de fora pela regra do §20.2).
- **Outubro**: removidas as 27 linhas fora da gravação de 31/10 23:40 → 200 (M2=81 M3=71 M4=48).
- Backup do estado anterior: `storage/app/backups/polos_roster_snapshots_antes_restauracao_20261103_144702.json` na VPS.

**Risco que continua:** virada feita no último dia do mês ANTES das 23:40 entra na foto do mês
que acaba (foi o 30/09). O conserto é regravar o mês: `--do-log` não serve, porque o corte dele
é o fim do mês e a virada aconteceu antes; use o backup do dia anterior ou o `activity_log`.

### 20.4 Junto, mas outro problema: a Adman parou em 29/10

O último `polos:warm` com dado foi 29/10 13:43 (268/276). De 30/10 em diante: 0 atualizadas —
"Customer not found" para todas as contas Polos. Outubro está sem os últimos ~2,5 dias e
novembro está zerado. Quando a Adman voltar, rodar `polos:warm --mes=202610` além do mês
corrente — e lembrar que o warm varre o cadastro ao vivo, então as 48 ex-M4 que viraram
`Encerrado` em 03/11 não são reaquecidas.

### 20.5 Causa do §20.4: a Adman separou as contas em DUAS chaves (03/11/2026)

A Adman passou a atender a ECF com duas chaves de integrador **sem nenhuma conta em comum**:
a antiga (`ADMAN_API_KEY`) ficou só com a carteira de Performance (262 contas, as 85
ativas) e as contas dos Polos foram para uma chave nova (683 contas, 242 das 248 Polos
ativas). O suporte deles respondeu "está OK" — e estava: a conta só mudou de chave.

- **"Customer not found" não diagnostica nada.** A Adman dá exatamente essa resposta para
  custId inexistente, para conta da lista com `linked=false` e para conta de OUTRA chave.
  "User is not mentored by agency" é a única que diz "conheço, mas não é sua".
- **Diagnóstico certo:** comparar `GET /v1/meli/accounts` (paginado, campo `custId`) de cada
  chave. `php artisan adman:chaves --conta=<cust>` faz isso para a chave dos Polos.
- **Correção:** `ADMAN_POLOS_API_KEY` no `.env`; o `AdmanService` escolhe a chave pela conta
  (conta na lista da chave dos Polos → chave dos Polos; resto → principal). A lista fica no
  cache sem expiração e é relida a cada 6h; se a releitura falhar, vale a última lista boa.
  Sem a variável, tudo segue pela chave principal (comportamento antigo).
- 6 Polos ativas não estavam em nenhuma das duas chaves (Campos Home, Cavalo, Henneberg,
  HOME & HOBBY, Idea Home, ReyJef) — isso é cadastro na Adman, não código.
- Rate limit (10 req/min) é por chave: separar as chaves também tirou os Polos da disputa de
  cota com o `adman:sync` de Performance.

---

## 21. A meta deixou de ser "só móveis" em nov/2026 — e a coluna manteve o nome (TKT-0036, 16/11/2026)

A pedido da Débora, com decisão do Maycon, a meta passou a somar as categorias de
`App\Services\Polos\CategoriasDaMetaPolos`: Casa, Móveis e Decoração (MLB1574), Construção
(MLB1500), Indústria e Comércio (MLB1499), Bebês (MLB1384) e Brinquedos > Mesas e Cadeiras
(MLB270072). Isso reabre o que §11.2, §12.4 e o caso MSI (23/09) tratavam como fechado.
Quatro coisas não se deduzem do código:

- **`faturamento_moveis` não quer mais dizer "móveis".** De 202611 em diante, a coluna guarda
  as categorias da meta. O nome ficou para evitar uma migration em tabela com dado de
  produção. Comparar móveis de outubro com novembro é comparar duas réguas.
- **Mês fechado não foi recalculado, de propósito.** Mês anterior a 202611 continua só com
  MLB1574, inclusive pelo botão Sincronizar. Para recalcular outubro, mude `MES_INICIO` e rode
  `polos:warm --mes=202610`, sabendo que o roster congelado e a virada (§12, §20) leem esse mês.
- **Metade da lista dela já contava.** Banheiros, Camas/Colchões, Cozinha, Organização para
  Casa e Móveis para Jardim ficam dentro de MLB1574. "Banheiros" e "Cozinha" também existem
  em Construção (Mobiliário para Banheiros/Cozinhas, onde a MSI vende). Quando alguém pedir
  "categoria X", confira na árvore do ML (`GET /categories/{id}`, API pública) antes de mexer.
- **Construção e Indústria e Comércio entraram INTEIRAS** (tintas, pisos, materiais de obra,
  equipamento de escritório...), porque foi o que ela escreveu. Restringir é trocar a lista em
  `Configuracao` `polo_meta_categorias` (ids por vírgula, raiz ou subcategoria) e rodar o warm
  do mês. Não precisa de deploy.

---

## 22. O mês passado sumia do seletor na virada — porque o CSV da Comercial parou (01/12/2026)

Queixa de 01/12: "o mês vira, os M avançam, e o fechamento do mês passado não aparece". O
seletor ia de Dezembro/2026 direto para Outubro/2026. O `SFTP_ECF_COMERCIO_POLOS_MENSAL.csv`
do ECF Drive tinha `downloadedAt` de 28/10/2026 e nenhuma linha de 202611. Durante novembro, o mês
só aparecia por ser o corrente (injeção do `listarMeses`). Quando dezembro virou o corrente,
novembro saiu da lista. Quatro coisas não se deduzem do código:

- **O eixo de meses não depende mais do CSV para o passado recente.** Todo mês entre o último
  do CSV e o corrente entra FECHADO, e o mês passado entra sempre, mesmo sem CSV. O fechamento
  não precisa do CSV: o roster vem da foto congelada (§20) e o faturamento vem do snapshot da Adman.
- **A coorte M1 (M1/M0) passou a ser congelada.** Mês fechado tirava o M1 do CSV
  (`MESES_NO_PROGRAMA = 0`); sem CSV, novembro fechava com zero M1 e o total por fase ficava
  sem ~11%. `polos_roster_snapshots` agora guarda M1/M0 também. **Quem ler a tabela como "ativos"
  filtra por `PoloRosterSnapshot::FASES_ATIVAS`**, senão o M1 entra na meta. Mês com coorte
  congelada usa a foto; mês sem ela (até outubro) continua no CSV. Novembro foi completado com
  `polos:congelar-roster --mes=202611 --do-log --fases=M1,M0 --apply`. O `--fases` grava só
  essas fases e não muda a linha de quem já está no mês em outra fase, porque a foto manda.
- **O último dia do mês não entrava no faturamento.** A Adman é D-1: a última passada do mês
  (dia 30, 13h) ia até o dia 29. Agora o `polos:warm` dos dias 1 e 2 refaz o mês que fechou ANTES
  do corrente, com ~50 min a mais nesses dias. Para mês passado, o job aquece também o roster
  congelado DO MÊS (`SyncPolosFaturamentoJob::custsDoMes`). Na virada, o M4 vira Encerrado e
  sai do cadastro ao vivo, mas o fechamento ainda conta com ele.
- **O CSV parado é problema da origem, não do Admin.** Localidade e o fallback do roster
  antigo ainda vêm dele. Se a Comercial voltar a publicar, os meses do CSV aparecem
  normalmente. Se não voltar, nada no fechamento depende dele daqui em diante.
