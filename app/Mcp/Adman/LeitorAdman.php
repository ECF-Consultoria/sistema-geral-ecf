<?php

namespace App\Mcp\Adman;

use App\Mcp\ErroDaFerramenta;
use App\Models\AdmanCampaignMetric;
use App\Models\AdmanMetric;
use App\Models\MlbEmpresa;
use App\Models\User;
use App\Services\AdmanMcpService;
use App\Services\AdmanService;
use App\Services\Empresas\EmpresasVisiveisService;
use App\Support\CustId;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Os dados da ferramenta `adman` do MCP (pedido do usuário, 02/12/2026: quem
 * usa o MCP puxar os dados da Adman que estão no sistema e os que não estão).
 *
 * - `contas` e `guardado` leem o banco do Admin;
 * - os demais consultam a Adman AO VIVO, pela API MCP dela
 *   ({@see AdmanMcpService}). Só as ferramentas de leitura de
 *   {@see self::CONSULTAS} são chamadas: as de escrita da Adman (orçamento,
 *   status, ROAS, mover anúncio, custos, aceitar alerta) ficam fora de propósito.
 *
 * Quem enxerga qual conta: ver {@see self::contas()}.
 */
class LeitorAdman
{
    private const FUSO = 'America/Sao_Paulo';

    /** A Adman publica uma vez por dia e o limite é por minuto: repetir a pergunta não gasta cota. */
    private const CACHE_MINUTOS = 30;

    /** Acima disso a resposta vira erro pedindo filtro. */
    private const MAX_BYTES = 200_000;

    private const ITENS_POR_PAGINA = 20;

    /**
     * Consultas ao vivo: dado => [ferramenta da Adman, usa período?, parâmetros].
     * Parâmetros: nome na Adman => argumento desta ferramenta ("!" = obrigatório).
     */
    public const CONSULTAS = [
        'conta'              => ['get_account_metrics', true, []],
        'perfil'             => ['get_account_business_profile', false, []],
        'campanhas'          => ['get_campaigns', false, ['page' => 'pagina']],
        'campanha'           => ['get_campaign_metrics', true, ['campaignId' => '!campanha']],
        'historico_campanha' => ['get_campaign_history', true, ['campaignId' => '!campanha']],
        'grupos'             => ['get_adgroups', false, ['page' => 'pagina', 'campaignId' => 'campanha', 'adgroupId' => 'grupo', 'listingIds' => 'anuncios', 'skus' => 'skus']],
        'grupos_metricas'    => ['get_adgroups_metrics', true, ['page' => 'pagina', 'campaignId' => 'campanha', 'adgroupId' => 'grupo']],
        'anuncios'           => ['get_product_ads_metrics', true, ['page' => 'pagina', 'listingId' => 'anuncios', 'fulfillment' => 'full']],
        'produtos'           => ['get_items_performance', true, ['page' => 'pagina', 'fulfillment' => 'full']],
        'categorias'         => ['get_billing_by_category', true, ['categoryDepth' => 'nivel']],
        'estoque'            => ['get_stock_breakdown', false, ['listingIds' => '!anuncios']],
        'bonus'              => ['get_bonifications', false, ['campaignId' => 'campanha']],
        'mercado'            => ['get_category_benchmark', false, ['categoryId' => 'categoria']],
        'oportunidades'      => ['get_opportunity_benchmark', false, ['categoryId' => 'categoria']],
        'agentes'            => ['get_agents', false, ['page' => 'pagina']],
        'agente_alertas'     => ['get_agent_alerts', false, ['flowId' => '!agente', 'page' => 'pagina']],
        'agente_mudancas'    => ['get_agent_changes', true, ['flowId' => '!agente', 'page' => 'pagina']],
    ];

    /** Dados da agência inteira: só admin. */
    public const SO_ADMIN = ['agencia', 'gestores'];

    /** Vai na resposta de `contas`, para o Claude se orientar. */
    public const DADOS = [
        'contas'             => 'Contas do Admin no seu recorte (nome, cust_id, Performance ou Polos). "busca" filtra. Conta sem cadastro no Admin também pode ser consultada: passe o nome ou o Cust ID em "conta", ou procure em "contas_adman".',
        'guardado'           => 'O que o Admin já guardou da Adman, por dia: faturamento, líquido, taxas, frete, custo, devolução, margem, unidades, ADS e TACoS. Com "conta": por dia e por campanha; sem "conta": total por conta.',
        'conta'              => 'AO VIVO: números da conta no período contra o anterior (faturamento, margem, ticket, investimento, ACoS, TACoS, impressões, CTR, impressões perdidas).',
        'perfil'             => 'AO VIVO: objetivo, margem declarada e dor que o cliente respondeu na Adman, e a margem antes de ADS que a Adman calcula.',
        'campanhas'          => 'AO VIVO: campanhas de ADS (id, nome, status, orçamento).',
        'campanha'           => 'AO VIVO: números de uma campanha no período ("campanha" = campaignId).',
        'historico_campanha' => 'AO VIVO: o que mudou numa campanha (orçamento, ROAS, status, anúncios) em até 90 dias.',
        'grupos'             => 'AO VIVO: grupos de anúncios e as publicações de cada um; filtra por campanha, grupo, anúncios ou SKUs.',
        'grupos_metricas'    => 'AO VIVO: números por grupo de anúncios no período.',
        'anuncios'           => 'AO VIVO: números de ADS e orgânico por anúncio (MLB) no período. "anuncios" com um MLB traz só ele.',
        'produtos'           => 'AO VIVO: curva A/B/C por produto: vendas, faturamento, margem com e sem ADS, custo, frete, imposto, estoque.',
        'categorias'         => 'AO VIVO: faturamento por categoria ("nivel" 0 a 2).',
        'estoque'            => 'AO VIVO: estoque total e no Full de até 25 anúncios ("anuncios").',
        'bonus'              => 'AO VIVO: bônus de ADS do Mercado Livre ainda com saldo.',
        'mercado'            => 'AO VIVO: ACoS, TACoS e CPC da conta contra o mercado, por categoria (14 dias).',
        'oportunidades'      => 'AO VIVO: estrutura de ADS contra vendedores parecidos, por categoria (14 dias). "categoria" "*" traz só o total.',
        'agentes'            => 'AO VIVO: agentes (automações) da conta na Adman.',
        'agente_alertas'     => 'AO VIVO: sugestões pendentes de um agente ("agente" = id).',
        'agente_mudancas'    => 'AO VIVO: o que um agente já mudou no período.',
        'contas_adman'       => 'AO VIVO: contas que a Adman enxerga, inclusive as sem cadastro no Admin ("busca", "chave" performance ou polos, "pagina"). "pode_consultar" diz se você pode puxar os dados dela.',
        'agencia'            => 'Só admin, AO VIVO: painel CPP da agência por conta no período, até 60 dias ("chave", "pagina"). Leva ~30 s.',
        'gestores'           => 'Só admin, AO VIVO: gestores e supervisores cadastrados na Adman ("chave").',
    ];

    public function __construct(
        private AdmanMcpService $mcp,
        private AdmanService $adman,
        private EmpresasVisiveisService $empresas,
    ) {}

    // ═══ Contas: quem vê o quê ═══

    /**
     * Contas (Cust ID) que o usuário alcança, pela régua das telas:
     *  - Performance: a lista de /companies (permissão core.empresas, com o
     *    recorte de carteira da Fase 157) mais as empresas em que ele está vinculado;
     *  - Polos: todas as ativas, para quem abre o Faturamento Polos.
     *
     * @return Collection<array-key, array<string, mixed>>
     */
    public function contas(User $usuario): Collection
    {
        $contas = collect();

        $consultas = [$usuario->companies()];
        if ($usuario->hasPermission(Permissions::CORE_EMPRESAS)) {
            $consultas[] = $this->empresas->consulta($usuario);
        }

        foreach ($consultas as $consulta) {
            foreach ($consulta->get() as $empresa) {
                $cust = CustId::normaliza((string) $empresa->cust_id);
                if ($cust !== '' && ! $contas->has($cust)) {
                    $contas[$cust] = [
                        'conta' => $empresa->name, 'cust_id' => $cust, 'origem' => 'Performance',
                        'company_id' => $empresa->id, 'ativa' => (bool) $empresa->active,
                    ];
                }
            }
        }

        if ($usuario->hasPermission(Permissions::MLB_FATURAMENTO_POLOS)) {
            $polos = MlbEmpresa::query()->ativas()->programa(MlbEmpresa::PROGRAMA_POLOS)
                ->get(['id', 'nome', 'cust_id', 'company_id', 'polo', 'fase']);

            foreach ($polos as $empresa) {
                $cust = CustId::normaliza((string) $empresa->cust_id);
                if ($cust !== '' && ! $contas->has($cust)) {
                    $contas[$cust] = [
                        'conta' => $empresa->nome, 'cust_id' => $cust, 'origem' => 'Polos',
                        'company_id' => $empresa->company_id, 'ativa' => true,
                        'polo' => $empresa->polo, 'fase' => $empresa->fase,
                    ];
                }
            }
        }

        return $contas->sortBy('conta', SORT_NATURAL | SORT_FLAG_CASE);
    }

    /** Cust IDs cadastrados em qualquer lugar do Admin — memo por instância. */
    private ?array $cadastrados = null;

    /**
     * Toda conta com cadastro no Admin (empresa ativa ou não, Polos arquivada
     * inclusive). Conta fora desta lista não é de carteira nenhuma: qualquer
     * pessoa com o MCP consulta (pedido do usuário, 03/12/2026).
     *
     * @return array<string, true>
     */
    public function custsCadastrados(): array
    {
        if ($this->cadastrados !== null) {
            return $this->cadastrados;
        }

        $brutos = DB::table('companies')->pluck('adman_account_id')
            ->merge(DB::table('companies')->pluck('ml_store_id'))
            ->merge(DB::table('company_marketplaces')->where('marketplace', 'meli')->pluck('adman_id'))
            ->merge(DB::table('company_marketplaces')->where('marketplace', 'meli')->pluck('store_id'))
            ->merge(DB::table('mlb_empresas')->pluck('cust_id'));

        $custs = [];
        foreach ($brutos as $bruto) {
            $cust = CustId::normaliza((string) $bruto);
            if ($cust !== '') {
                $custs[$cust] = true;
            }
        }

        return $this->cadastrados = $custs;
    }

    /** A pessoa pode consultar esta conta? Admin, conta dela, ou conta sem cadastro no Admin. */
    public function podeConsultar(User $usuario, string $cust, ?Collection $contas = null): bool
    {
        return $usuario->isAdmin()
            || ($contas ?? $this->contas($usuario))->has($cust)
            || ! isset($this->custsCadastrados()[$cust]);
    }

    /**
     * Acha a conta pelo Cust ID ou por parte do nome: primeiro entre as do
     * recorte da pessoa; depois na própria Adman (as duas chaves), onde entra
     * a conta que não tem cadastro no Admin. Conta cadastrada fora do recorte
     * continua barrada (régua das telas), menos para admin.
     *
     * @return array<string, mixed>
     */
    public function resolverConta(User $usuario, ?string $filtro): array
    {
        if ($filtro === null) {
            throw new ErroDaFerramenta('Informe a "conta": Cust ID ou nome (ou parte dele). O dado "contas" lista as suas; "contas_adman" procura na Adman.');
        }

        $contas = $this->contas($usuario);
        $fora   = fn (string $cust, ?string $nome) => ['conta' => $nome ?? 'conta sem cadastro no Admin', 'cust_id' => $cust, 'origem' => 'Adman (sem cadastro no Admin)', 'company_id' => null];

        if (ctype_digit($filtro)) {
            if ($conta = $contas->get($filtro)) {
                return $conta;
            }
            if ($this->podeConsultar($usuario, $filtro, $contas)) {
                return $fora($filtro, null);
            }

            throw new ErroDaFerramenta('A conta '.$filtro.' está cadastrada no Admin, mas fora do seu recorte (carteira ou Polos).');
        }

        $normal  = fn (?string $t) => Str::lower(Str::ascii((string) $t));
        $casam   = $contas->filter(fn (array $c) => Str::contains($normal($c['conta']), $normal($filtro)));
        $exatas  = $casam->filter(fn (array $c) => $normal($c['conta']) === $normal($filtro));
        $achadas = $exatas->count() === 1 ? $exatas : $casam;

        if ($achadas->count() > 1) {
            throw new ErroDaFerramenta('Mais de uma conta casa com "'.$filtro.'": '
                .$achadas->take(5)->map(fn (array $c) => $c['conta'].' ('.$c['cust_id'].')')->implode('; ').'. Repita com o Cust ID.');
        }
        if ($achadas->count() === 1) {
            return $achadas->first();
        }

        // Não está no recorte: procura na Adman, pelo nome (nickname/apelido).
        $naAdman = collect();
        foreach ([false, true] as $chavePolos) {
            if ($chavePolos && ! $this->adman->temChavePolos()) {
                continue;
            }
            foreach ($this->chamar('get_accounts', ['marketplace' => 'meli', 'page' => 1, 'filter' => $filtro], $chavePolos)['accounts'] ?? [] as $c) {
                $cust = CustId::normaliza((string) ($c['custId'] ?? ''));
                if ($cust !== '') {
                    $naAdman[$cust] = ['cust' => $cust, 'nome' => ($c['alias'] ?? null) ?: ($c['nickName'] ?? null), 'nick' => $c['nickName'] ?? null];
                }
            }
        }

        $liberadas = $naAdman->filter(fn (array $c) => $this->podeConsultar($usuario, $c['cust'], $contas));
        $exatas    = $liberadas->filter(fn (array $c) => $normal($c['nick']) === $normal($filtro) || $normal($c['nome']) === $normal($filtro));
        $liberadas = $exatas->count() === 1 ? $exatas : $liberadas;

        if ($liberadas->count() === 1) {
            $c = $liberadas->first();

            return $contas->get($c['cust']) ?? $fora($c['cust'], $c['nome']);
        }
        if ($liberadas->count() > 1) {
            throw new ErroDaFerramenta('Mais de uma conta da Adman casa com "'.$filtro.'": '
                .$liberadas->take(5)->map(fn (array $c) => $c['nome'].' ('.$c['cust'].')')->implode('; ').'. Repita com o Cust ID.');
        }
        if ($naAdman->isNotEmpty()) {
            throw new ErroDaFerramenta('"'.$filtro.'" está cadastrada no Admin, mas fora do seu recorte (carteira ou Polos).');
        }

        throw new ErroDaFerramenta('Nenhuma conta casa com "'.$filtro.'", nem no Admin nem na Adman. Tente outra parte do nome ou o Cust ID.');
    }

    // ═══ Banco do Admin ═══

    /**
     * @param  array<string, mixed>|null  $conta
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    public function guardado(User $usuario, ?array $conta, array $a): array
    {
        [$de, $ate] = $this->periodo($a);

        if ($conta !== null && $conta['company_id'] === null) {
            throw new ErroDaFerramenta('O Admin não guarda dados diários da conta '.$conta['conta'].' ('.$conta['cust_id'].'), só das empresas do cadastro. Use o dado "conta" para consultar a Adman ao vivo.');
        }

        $contas = $conta !== null ? collect([$conta]) : $this->contas($usuario)->whereNotNull('company_id');
        $nomes  = $contas->keyBy('company_id');

        $linhas = AdmanMetric::query()
            ->whereIn('company_id', $nomes->keys())
            ->where('reference_date', '>=', $de->toDateString())
            ->where('reference_date', '<', $ate->addDay()->toDateString())
            ->orderBy('reference_date')
            ->get(['company_id', 'reference_date', 'revenue', 'net_billing', 'sales_fee', 'taxes', 'shipping_cost', 'product_cost', 'return_cost', 'sold_quantity', 'ad_spend', 'contribution_margin', 'synced_at']);

        $resposta = [
            'conta'         => $conta ?? 'todas as suas contas com dado guardado',
            'periodo'       => $this->periodoLegivel($de, $ate),
            'total'         => $this->somar($linhas),
            'atualizado_em' => $linhas->max('synced_at')?->toIso8601String(),
            'fonte'         => 'Banco do Admin (adman_metrics), gravado pelo sync diário das 11h (até ontem). Empresa com token do Mercado Livre tem faturamento e ADS vindos do ML e só custo e margem da Adman. "unidades" vazio = o Admin não tem todos os dias; use o dado "conta" ao vivo.',
        ];

        if ($conta === null) {
            return $resposta + ['por_conta' => $linhas->groupBy('company_id')
                ->map(fn (Collection $g, $id) => ['conta' => $nomes[$id]['conta'], 'cust_id' => $nomes[$id]['cust_id']] + $this->somar($g))
                ->sortByDesc('faturamento')->values()->all()];
        }

        return $resposta + [
            'por_dia'   => $linhas->map(fn (AdmanMetric $m) => ['dia' => $m->reference_date->toDateString()] + $this->somar(collect([$m])))->all(),
            'campanhas' => $this->campanhasGuardadas((int) $conta['company_id'], $de, $ate),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function campanhasGuardadas(int $companyId, CarbonImmutable $de, CarbonImmutable $ate): array
    {
        return AdmanCampaignMetric::query()
            ->where('company_id', $companyId)
            ->where('reference_date', '>=', $de->toDateString())
            ->where('reference_date', '<', $ate->addDay()->toDateString())
            ->orderBy('reference_date')
            ->get()
            ->groupBy('campaign_id')
            ->map(function (Collection $g, $id) {
                $gasto   = round((float) $g->sum('investment'), 2);
                $receita = round((float) $g->sum('revenue'), 2);

                return [
                    'campanha'     => (string) $id,
                    'nome'         => $g->last()->campaign_name,
                    'status'       => $g->last()->campaign_status,
                    'investimento' => $gasto,
                    'receita'      => $receita,
                    'roas'         => $gasto > 0 ? round($receita / $gasto, 2) : null,
                    'acos_pct'     => $receita > 0 ? round($gasto / $receita * 100, 2) : null,
                    'cliques'      => (int) $g->sum('clicks'),
                    'impressoes'   => (int) $g->sum('impressions'),
                    'unidades'     => (int) $g->sum('sold_quantity'),
                ];
            })
            ->sortByDesc('investimento')->values()->all();
    }

    /**
     * @param  Collection<int, AdmanMetric>  $linhas
     * @return array<string, mixed>
     */
    private function somar(Collection $linhas): array
    {
        // Coluna sem nenhum dia preenchido é "não sei", não zero.
        $soma = fn (string $c) => $linhas->contains(fn ($m) => $m->{$c} !== null) ? round((float) $linhas->sum($c), 2) : null;

        $faturamento = $soma('revenue');
        $ads         = $soma('ad_spend');
        $margem      = $soma('contribution_margin');
        // O sync deixa unidades vazias na maioria dos dias (3.235 de 4.006 em nov/2026):
        // com um dia faltando, a soma seria um número errado.
        $unidades = $linhas->isNotEmpty() && $linhas->every(fn ($m) => $m->sold_quantity !== null) ? (int) $linhas->sum('sold_quantity') : null;

        return [
            'faturamento'         => $faturamento,
            'faturamento_liquido' => $soma('net_billing'),
            'unidades'            => $unidades,
            'ads'                 => $ads,
            'tacos_pct'           => $faturamento > 0 && $ads !== null ? round($ads / $faturamento * 100, 2) : null,
            'margem'              => $margem,
            'margem_pct'          => $faturamento > 0 && $margem !== null ? round($margem / $faturamento * 100, 2) : null,
            'taxa_venda'          => $soma('sales_fee'),
            'impostos'            => $soma('taxes'),
            'frete'               => $soma('shipping_cost'),
            'custo_produto'       => $soma('product_cost'),
            'devolucoes'          => $soma('return_cost'),
        ];
    }

    // ═══ Adman ao vivo ═══

    /**
     * @param  array<string, mixed>  $conta
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    public function aoVivo(string $dado, array $conta, array $a): array
    {
        [$ferramenta, $usaPeriodo, $parametros] = self::CONSULTAS[$dado];

        $cust     = $conta['cust_id'];
        $envio    = ['marketplace' => 'meli', 'custId' => str_ends_with($ferramenta, '_benchmark') ? (int) $cust : $cust];
        $resposta = ['conta' => $conta];

        if ($usaPeriodo) {
            [$de, $ate] = $this->periodo($a, $dado === 'historico_campanha' ? 90 : 366);
            $envio += ['dateFrom' => $de->toDateString(), 'dateTo' => $ate->toDateString()];
            $resposta['periodo'] = $this->periodoLegivel($de, $ate);
        }

        foreach ($parametros as $naAdman => $argumento) {
            $nome  = ltrim($argumento, '!');
            $valor = $a[$nome] ?? ($nome === 'pagina' ? 1 : null);
            if ($valor === null) {
                if ($argumento[0] === '!') {
                    throw new ErroDaFerramenta('O dado "'.$dado.'" precisa de "'.$nome.'".');
                }

                continue;
            }
            $envio[$naAdman] = $valor;
        }

        if (in_array($ferramenta, ['get_adgroups_metrics', 'get_product_ads_metrics'], true)) {
            $envio['itemsPerPage'] = self::ITENS_POR_PAGINA;
        }
        if ($ferramenta === 'get_opportunity_benchmark') {
            $envio['limit'] = 5;
        }

        return $resposta + [
            'dados' => $this->chamar($ferramenta, $envio, $this->adman->contaEstaNaChavePolos($cust)),
            'fonte' => 'Adman ao vivo ('.$ferramenta.'). A Adman fecha o dia por volta das 10h do dia seguinte: hoje vem parcial ou vazio. Nas métricas, value é o período, prev o anterior e diff a variação em %; 0 sozinho = os três zerados.',
        ];
    }

    /**
     * @param  array<string, mixed>  $a
     * @return array<string, mixed>
     */
    public function daAgencia(string $dado, User $usuario, array $a): array
    {
        $polos = ($a['chave'] ?? null) === 'polos';
        if ($polos && ! $this->adman->temChavePolos()) {
            throw new ErroDaFerramenta('A chave dos Polos na Adman não está configurada neste ambiente.');
        }

        $base = ['chave' => $polos ? 'polos' : 'performance'];

        if ($dado === 'gestores') {
            return $base + ['dados' => $this->chamar('get_agency_managers', [], $polos), 'fonte' => 'Adman ao vivo.'];
        }

        if ($dado === 'agencia') {
            [$de, $ate] = $this->periodo($a, 60);

            return $base + [
                'periodo' => $this->periodoLegivel($de, $ate),
                'dados'   => $this->chamar('get_agency_cpp_metrics', [
                    'dateFrom' => $de->toDateString(), 'dateTo' => $ate->toDateString(),
                    'page' => $a['pagina'] ?? 1, 'itemsPerPage' => self::ITENS_POR_PAGINA,
                ], $polos),
                'fonte'   => 'Adman ao vivo (painel CPP da agência, chave '.$base['chave'].').',
            ];
        }

        $envio = ['marketplace' => 'meli', 'page' => $a['pagina'] ?? 1];
        if ($a['busca'] ?? null) {
            $envio['filter'] = $a['busca'];
        }
        $dados   = $this->chamar('get_accounts', $envio, $polos);
        $noAdmin = $this->contas($usuario);

        $dados['accounts'] = collect($dados['accounts'] ?? [])->map(function (array $c) use ($noAdmin, $usuario) {
            $cust = CustId::normaliza((string) ($c['custId'] ?? ''));

            return [
                'cust_id'        => $cust,
                'nickname'       => $c['nickName'] ?? null,
                'apelido'        => $c['alias'] ?? null,
                'vinculada'      => $c['linked'] ?? null,
                'cadastro'       => $noAdmin->get($cust)['conta'] ?? (isset($this->custsCadastrados()[$cust]) ? 'no Admin, fora do seu recorte' : null),
                'pode_consultar' => $this->podeConsultar($usuario, $cust, $noAdmin),
            ];
        })->all();

        return $base + ['dados' => $dados, 'fonte' => 'Adman ao vivo. "cadastro" vazio = conta sem cadastro no Admin.'];
    }

    /**
     * @param  array<string, mixed>  $argumentos
     * @return array<string, mixed>
     */
    private function chamar(string $ferramenta, array $argumentos, bool $chavePolos): array
    {
        // Segunda trava: as ferramentas de escrita da Adman não começam com get_.
        if (! str_starts_with($ferramenta, 'get_')) {
            throw new ErroDaFerramenta('Consulta não permitida.');
        }

        $chave = 'mcp:adman:'.($chavePolos ? 'polos' : 'principal').':'.$ferramenta.':'.md5((string) json_encode($argumentos));
        if (is_array($guardado = Cache::get($chave))) {
            return $guardado;
        }

        try {
            $resultado = $this->mcp->call($ferramenta, $argumentos, $chavePolos ? (string) config('services.adman.polos_api_key') : null);
        } catch (\RuntimeException $e) {
            throw $this->erroLegivel($e, (string) ($argumentos['custId'] ?? ''));
        }

        $dados = $resultado['structuredContent'] ?? json_decode((string) ($resultado['content'][0]['text'] ?? ''), true);
        if (! is_array($dados)) {
            throw new ErroDaFerramenta('A Adman respondeu vazio para esta consulta.');
        }

        $dados = $this->enxugar($dados);
        $bytes = strlen((string) json_encode($dados));
        if ($bytes > self::MAX_BYTES) {
            throw new ErroDaFerramenta('A resposta da Adman ficou grande demais ('.(int) ($bytes / 1024).' KB). Filtre por campanha, categoria, anúncio ou um período menor.');
        }

        Cache::put($chave, $dados, now()->addMinutes(self::CACHE_MINUTOS));

        return $dados;
    }

    /** Tira foto e e-mail do vendedor e troca {value:0, diff:0, prev:0} por 0. */
    private function enxugar(array $dados): array
    {
        unset($dados['thumbnail'], $dados['email']);

        return array_map(function ($v) {
            if (! is_array($v)) {
                return $v;
            }
            $ehMetrica = count($v) === 3 && array_key_exists('value', $v) && array_key_exists('diff', $v) && array_key_exists('prev', $v);
            if ($ehMetrica && (float) $v['value'] === 0.0 && (float) $v['diff'] === 0.0 && (float) $v['prev'] === 0.0) {
                return 0;
            }

            return $this->enxugar($v);
        }, $dados);
    }

    private function erroLegivel(\RuntimeException $e, string $cust): ErroDaFerramenta
    {
        $msg = $e->getMessage();

        // A Adman já escreveu o 429 de vários jeitos; desde 12/2026: "AdMan API rate limit reached ... answered 429".
        if (str_contains($msg, 'Limite Adman MCP atingido') || preg_match('/\b429\b|rate limit/i', $msg)) {
            return new ErroDaFerramenta('A Adman está no limite de consultas por minuto (a cota é de toda a ECF). Espere 1 minuto e repita.');
        }
        if (Str::contains($msg, ['Customer not found', 'not mentored'])) {
            return new ErroDaFerramenta('A Adman não enxerga a conta '.$cust.': o cliente não deu acesso à ECF ou o Cust ID está errado.');
        }

        report($e);

        return new ErroDaFerramenta('A Adman recusou esta consulta'.(preg_match('/status (?:code )?(\d{3})/', $msg, $m) ? ' (erro '.$m[1].')' : '')
            .'. Ela pode não ter esse dado'.($cust !== '' ? ' para a conta '.$cust : '').' ou estar fora do ar.');
    }

    // ═══ Período ═══

    /**
     * Padrão: 30 dias até ontem (a Adman é D-1).
     *
     * @param  array<string, mixed>  $a
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private function periodo(array $a, int $maxDias = 366): array
    {
        $hoje = CarbonImmutable::now(self::FUSO)->startOfDay();
        $ate  = $this->data($a['ate'] ?? null, 'ate') ?? $hoje->subDay();
        $de   = $this->data($a['de'] ?? null, 'de') ?? $ate->subDays(29);

        if ($de->gt($ate)) {
            throw new ErroDaFerramenta('Período inválido: "de" é depois de "ate".');
        }
        if ($ate->gt($hoje)) {
            throw new ErroDaFerramenta('Período inválido: "ate" está no futuro.');
        }
        if ((int) $de->diffInDays($ate) + 1 > $maxDias) {
            throw new ErroDaFerramenta('Período grande demais: este dado aceita até '.$maxDias.' dias.');
        }

        return [$de, $ate];
    }

    private function data(?string $valor, string $campo): ?CarbonImmutable
    {
        if ($valor === null) {
            return null;
        }
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $valor, $m) || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new ErroDaFerramenta('Data inválida em "'.$campo.'": use AAAA-MM-DD.');
        }

        return CarbonImmutable::parse($valor, self::FUSO)->startOfDay();
    }

    /** @return array{de:string, ate:string} */
    private function periodoLegivel(CarbonImmutable $de, CarbonImmutable $ate): array
    {
        return ['de' => $de->toDateString(), 'ate' => $ate->toDateString()];
    }
}
