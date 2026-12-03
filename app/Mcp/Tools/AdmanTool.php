<?php

namespace App\Mcp\Tools;

use App\Mcp\Adman\LeitorAdman;
use App\Mcp\ErroDaFerramenta;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Str;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

/**
 * `adman` — o que o Admin guardou da Adman e o resto, ao vivo na Adman.
 *
 * Pedido do usuário (02/12/2026). Só leitura. Mesmo molde da `shopee`: uma
 * ferramenta, `dado` escolhe o recorte; a lógica fica em {@see LeitorAdman}.
 */
#[Name('adman')]
#[Title('Dados da Adman (guardados e ao vivo)')]
#[Description(<<<'TXT'
Dados da Adman (faturamento, margem e ADS do Mercado Livre) de qualquer conta que a Adman da ECF enxerga, inclusive as que não têm cadastro no Admin. Conta cadastrada segue o recorte do Admin (carteira; Polos para quem vê o Faturamento Polos). Comece com dado "contas" (sem argumentos) para ver as suas e o que cada dado traz; para uma loja fora do Admin, passe o nome ou o Cust ID direto em "conta".
Do banco do Admin, rápido e sem gastar cota: guardado (por dia; sem "conta", total por conta).
AO VIVO na Adman, inclusive o que o Admin não guarda: conta · perfil · campanhas · campanha · historico_campanha · grupos · grupos_metricas · anuncios · produtos (curva ABC e margem) · categorias · estoque · bonus · mercado · oportunidades · agentes · agente_alertas · agente_mudancas. contas_adman: procura contas na Adman. Só admin: agencia · gestores.
Só leitura: não muda orçamento, status, ROAS nem custo. A Adman limita a cerca de 8 consultas por minuto para a ECF inteira: para muitas contas use "guardado", não repita ao vivo conta por conta.
"conta" aceita Cust ID ou nome (ou parte). Datas AAAA-MM-DD; padrão: 30 dias até ontem (a Adman fecha o dia por volta das 10h do dia seguinte). Listas ao vivo são paginadas por "pagina", até totalPages.
TXT)]
class AdmanTool extends FerramentaEcf
{
    /** Argumentos de texto repassados ao leitor como vieram. */
    private const TEXTOS = ['de', 'ate', 'campanha', 'grupo', 'anuncios', 'skus', 'full', 'categoria', 'busca', 'chave'];

    private const INTEIROS = ['pagina', 'nivel', 'agente'];

    protected function podeUsar(User $usuario): bool
    {
        // Qualquer pessoa com o MCP (pedido do usuário, 03/12/2026): a conta sem
        // cadastro no Admin não é de carteira nenhuma. O recorte de quem tem
        // cadastro fica no LeitorAdman.
        return true;
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'dado' => $schema->string()
                ->enum(array_keys(LeitorAdman::DADOS))
                ->description('O que consultar. Padrão: "contas".'),
            'conta' => $schema->string()
                ->description('Cust ID ou nome (ou parte) da conta. Obrigatória nos dados ao vivo de conta; opcional em "guardado".'),
            'de' => $schema->string()
                ->description('Início do período, AAAA-MM-DD. Padrão: 30 dias até "ate".'),
            'ate' => $schema->string()
                ->description('Fim do período, AAAA-MM-DD. Padrão: ontem.'),
            'campanha' => $schema->string()
                ->description('campaignId da Adman (vem em "campanhas" e "guardado"). Obrigatório em campanha e historico_campanha; filtro em grupos, grupos_metricas e bonus.'),
            'grupo' => $schema->string()
                ->description('grupos / grupos_metricas: adgroupId.'),
            'anuncios' => $schema->string()
                ->description('MLBs separados por vírgula: estoque (até 25, obrigatório) e grupos; em "anuncios", um MLB só.'),
            'skus' => $schema->string()
                ->description('grupos: SKUs separados por vírgula.'),
            'full' => $schema->string()
                ->enum(['all', 'withFulfillment', 'withoutFulfillment'])
                ->description('anuncios / produtos: todos (padrão), só no Full ou só fora do Full.'),
            'categoria' => $schema->string()
                ->description('mercado / oportunidades: id da categoria (ex.: MLB1000); em oportunidades, "*" traz só o total da conta.'),
            'nivel' => $schema->integer()->min(0)->max(2)
                ->description('categorias: nível da árvore, 0 (departamento, padrão) a 2.'),
            'agente' => $schema->integer()
                ->description('agente_alertas / agente_mudancas: id do agente (vem em "agentes").'),
            'chave' => $schema->string()->enum(['performance', 'polos'])
                ->description('contas_adman / agencia / gestores: qual chave da Adman (performance ou polos). Padrão: performance. agencia e gestores são só de admin.'),
            'busca' => $schema->string()
                ->description('contas / contas_adman: parte do nome, apelido ou Cust ID.'),
            'pagina' => $schema->integer()->min(1)
                ->description('Página das listas ao vivo. Padrão: 1.'),
            ...$this->schemaPaginacao($schema),
        ];
    }

    protected function consultar(Request $request, User $usuario): array
    {
        $dado = $this->texto($request, 'dado') ?? 'contas';
        if (! isset(LeitorAdman::DADOS[$dado])) {
            throw new ErroDaFerramenta('Dado inválido: use '.implode(', ', array_keys(LeitorAdman::DADOS)).'.');
        }

        $leitor = app(LeitorAdman::class);
        $filtro = $this->texto($request, 'conta');
        $a      = [];
        foreach (self::TEXTOS as $chave) {
            $a[$chave] = $this->texto($request, $chave);
        }
        foreach (self::INTEIROS as $chave) {
            $a[$chave] = $this->inteiro($request, $chave);
        }

        if ($dado === 'contas_adman' || in_array($dado, LeitorAdman::SO_ADMIN, true)) {
            if ($dado !== 'contas_adman' && ! $usuario->isAdmin()) {
                throw new ErroDaFerramenta('O dado "'.$dado.'" mostra a agência inteira e é só de admin.');
            }

            return $leitor->daAgencia($dado, $usuario, $a);
        }

        if ($dado === 'contas') {
            $busca  = $a['busca'] !== null ? Str::lower(Str::ascii($a['busca'])) : null;
            $contas = $leitor->contas($usuario)->when($busca !== null, fn ($c) => $c->filter(
                fn (array $i) => Str::contains(Str::lower(Str::ascii($i['conta'])), $busca) || Str::contains($i['cust_id'], $busca)
            ));

            return [...$this->paginar($contas, $request), 'dados' => LeitorAdman::DADOS];
        }

        if ($dado === 'guardado') {
            return $leitor->guardado($usuario, $filtro === null ? null : $leitor->resolverConta($usuario, $filtro), $a);
        }

        return $leitor->aoVivo($dado, $leitor->resolverConta($usuario, $filtro), $a);
    }

    /** Só texto: a resposta é grande e o `structuredContent` dobraria o tamanho (como a `shopee`). */
    protected function responder(array $dados): Response|ResponseFactory
    {
        return Response::json($dados);
    }
}
