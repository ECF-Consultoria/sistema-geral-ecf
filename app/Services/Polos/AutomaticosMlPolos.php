<?php

namespace App\Services\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\PoloAutomaticosMl;
use App\Services\MercadoLivreService;
use App\Services\Portal\Estrutura\Produtos\ModalidadeDeEnvio;
use App\Support\CustId;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Colunas do Painel Polos que o Mercado Livre preenche sozinho (TKT-0050), no molde do Decola
 * automático (DecolaMercadoLivre): o ML confirma → a ficha SOBE para o valor "ligado"; nunca
 * rebaixa. Os demais valores (Solicitado, Em contratação, Falta certificado A1...) seguem manuais.
 *
 *  - Central de Promoção = "Sim": algum anúncio do seller ATIVO (item `started`) em campanha do
 *    ML. Campanha criada pelo vendedor não conta. Fonte: /seller-promotions (DadosMeliPolos).
 *  - ME1 = "Ativo": a conta tem o ME1 habilitado. Fonte: GET /users/{id}/shipping_preferences,
 *    `modes` com "me1" ou logística me1 ativa (ModalidadeDeEnvio::temMe1, já usado no frete).
 *  - Places = "Ativo": a conta despacha pelas Agências Mercado Livre (Places) — tipo
 *    `xd_drop_off` ativo na logística ME2 da mesma shipping_preferences.
 *
 * Só leitura no ML. Mesma trava do Decola: o token precisa ser da conta do Cust ID cadastrado.
 */
class AutomaticosMlPolos
{
    public function __construct(
        private MercadoLivreService $ml,
        private DadosMeliPolos $dadosMeli,
    ) {}

    /** Mesmo universo do Decola automático: POLOS ativas com token não revogado. */
    public static function empresas(): \Illuminate\Support\Collection
    {
        return DecolaMercadoLivre::empresas();
    }

    public function contaConfere(MlbEmpresa $empresa): bool
    {
        $cust = CustId::normaliza((string) $empresa->cust_id);

        return $cust !== '' && $empresa->mlToken !== null && (string) $empresa->mlToken->ml_user_id === $cust;
    }

    /**
     * O que o ML diz agora. Cada parte é null quando não deu para ler; tudo null = nada a gravar.
     *
     * @return array{central_promocao: ?bool, me1: ?bool, places: ?bool}
     */
    public function ler(MlbEmpresa $empresa): array
    {
        $cust = CustId::normaliza((string) $empresa->cust_id);

        $me1 = $places = null;
        try {
            $prefs  = $this->ml->get($empresa, "/users/{$cust}/shipping_preferences");
            $me1    = ModalidadeDeEnvio::temMe1($prefs);
            $places = self::temPlaces($prefs);
        } catch (\Throwable $e) {
            Log::warning("[Polos automáticos ML] empresa {$empresa->id}: shipping_preferences sem resposta — {$e->getMessage()}");
        }

        // Relê sem cache: a leitura do dia também deixa a aba Dados Meli pronta.
        $promo   = $this->dadosMeli->ler($empresa, true);
        $central = null;
        if (($promo['situacao'] ?? null) === 'ok') {
            // Achou campanha com anúncio ativo = Sim. Sem achar e com campanha que não leu, não
            // dá para afirmar "não": fica null.
            $central = count($promo['participando'] ?? []) > 0
                ? true
                : ((int) ($promo['sem_leitura'] ?? 0) > 0 ? null : false);
        }

        return ['central_promocao' => $central, 'me1' => $me1, 'places' => $places];
    }

    /** Agências Mercado Livre (Places) ativas na logística ME2 da conta. */
    public static function temPlaces(array $prefs): bool
    {
        foreach ((array) ($prefs['logistics'] ?? []) as $logistica) {
            if (! is_array($logistica) || ($logistica['mode'] ?? null) !== 'me2') {
                continue;
            }
            foreach ((array) ($logistica['types'] ?? []) as $t) {
                if (is_array($t) && ($t['type'] ?? null) === 'xd_drop_off' && ($t['status'] ?? 'active') === 'active') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Grava a leitura e promove a ficha onde o ML confirma. Devolve as colunas que mudaram.
     *
     * @param  array{central_promocao: ?bool, me1: ?bool, places: ?bool}  $leitura
     * @return list<string>
     */
    public function gravar(MlbEmpresa $empresa, array $leitura): array
    {
        if ($leitura['central_promocao'] === null && $leitura['me1'] === null && $leitura['places'] === null) {
            return [];
        }

        return DB::transaction(function () use ($empresa, $leitura) {
            $registro = PoloAutomaticosMl::firstOrNew(['mlb_empresa_id' => $empresa->id]);
            // Parte que não leu desta vez guarda a última leitura boa, em vez de apagar.
            foreach (PoloAutomaticosMl::VALOR_NA_FICHA as $campo => $_) {
                if ($leitura[$campo] !== null) {
                    $registro->{$campo} = $leitura[$campo];
                }
            }
            $registro->verificado_em = now();
            $registro->save();

            // Ficha relida aqui, não a da coleção: o time edita o painel enquanto a rotina roda.
            $ficha = MlbImplementacao::where('empresa_id', $empresa->id)->lockForUpdate()->first();
            if ($ficha === null) {
                return [];
            }

            $mudou = [];
            foreach (PoloAutomaticosMl::VALOR_NA_FICHA as $campo => $valor) {
                if ($leitura[$campo] !== true || $ficha->{$campo} === $valor) {
                    continue;
                }
                $mudou[$campo] = ['anterior' => $ficha->{$campo}, 'novo' => $valor];
                $ficha->{$campo} = $valor;
            }

            if ($mudou === []) {
                return [];
            }
            $ficha->save();

            $nomes = ['central_promocao' => 'Central de Promoção', 'me1' => 'ME1', 'places' => 'Places'];
            activity('implementacao')
                ->withProperties(['empresa' => $empresa->nome, 'mudancas' => $mudou, 'origem' => 'mercado_livre'])
                ->log('[Onboarding] ' . collect($mudou)->map(fn ($m, $c) => "{$nomes[$c]} = \"{$m['novo']}\"")->implode(', ')
                    . ' — o Mercado Livre confirma na conta de "' . $empresa->nome . '" (automático)');

            return array_keys($mudou);
        });
    }
}
