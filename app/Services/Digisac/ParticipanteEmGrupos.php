<?php

namespace App\Services\Digisac;

use Throwable;

/**
 * Coloca (ou tira) UM número em vários grupos de WhatsApp pela Digisac — TKT-0045.
 *
 * Regras:
 *  - Um grupo de WhatsApp aparece uma vez em cada conexão da ECF que participa dele (o
 *    "contactId" muda, o `jid` não). Cada grupo entra UMA vez, pela conexão em que a ECF é
 *    admin; sem admin em nenhuma, pela primeira em que a ECF ainda está no grupo.
 *  - Adicionar só onde a ECF é admin (o WhatsApp só deixa admin, salvo quando o grupo
 *    libera "membros podem adicionar" — isso só com `tambemSemAdmin`). Remover: só admin.
 *  - "Já estava" olha o número em QUALQUER conexão (por jid), não só na escolhida.
 *  - Sem `aplicar` nada muda: o relatório diz o que seria feito.
 *  - Nunca manda mensagem nem abre chamado: só add-members / remove-members.
 *  - Com `aplicar`, espera `intervalo` segundos entre uma alteração e a seguinte (o WhatsApp
 *    bloqueia a conexão por spam com muitas seguidas); grupos pulados não esperam.
 *
 * Cada grupo vira uma linha do relatório, entregue na hora a `aoLinha` (a rodada completa
 * leva horas: o arquivo vai sendo escrito enquanto roda).
 */
class ParticipanteEmGrupos
{
    public const ADICIONADO       = 'adicionado';
    public const REMOVIDO         = 'removido';
    public const JA_ESTAVA        = 'já estava';
    public const NAO_ESTAVA       = 'não estava';
    public const SEM_PERMISSAO    = 'sem permissão';
    public const ECF_FORA         = 'ECF fora do grupo';
    public const SERIA_ADICIONADO = 'simulação: seria adicionado';
    public const SERIA_REMOVIDO   = 'simulação: seria removido';
    public const PENDENTE_LIMITE  = 'pendente (limite da rodada)';
    public const NAO_ENCONTRADO   = 'grupo não encontrado';
    public const ERRO             = 'erro';

    public const COLUNAS = ['grupo', 'grupo_id', 'conexao', 'ecf_admin', 'membros_podem_adicionar', 'link_convite', 'ultima_mensagem', 'resultado', 'erro'];

    /** @var callable(int): void */
    private $dormir;

    public function __construct(private readonly DigisacClient $client, ?callable $dormir = null)
    {
        $this->dormir = $dormir ?? static fn (int $s) => sleep($s);
    }

    /**
     * @param  array<int, string>  $conexoes  serviceIds onde procurar os grupos
     * @param  array<int, string>|null  $somente  contactIds dos grupos (de qualquer conexão); null = todos
     * @param  callable(array<string, string>): void|null  $aoLinha
     * @return array<string, int>  quantos grupos em cada resultado
     */
    public function executar(
        string $numero,
        array $conexoes,
        bool $remover = false,
        bool $aplicar = false,
        ?array $somente = null,
        int $intervalo = 150,
        int $limite = 0,
        bool $tambemSemAdmin = false,
        ?callable $aoLinha = null,
    ): array {
        $numero = preg_replace('/\D/', '', $numero);
        $nomes  = $this->client->conexoes();

        $todos = [];
        foreach ($conexoes as $svc) {
            foreach ($this->client->gruposDaConexao($svc) as $g) {
                $todos[] = $g;
            }
        }
        $jidDoId = array_column($todos, 'jid', 'id');

        // O número em cada conexão: o contato e os grupos (por jid) em que já está.
        $contato = [];
        $estaEm  = [];
        foreach ($conexoes as $svc) {
            $c = $this->client->contatoPorNumero($svc, $numero);
            $contato[$svc] = $c['id'] ?? null;
            foreach ($c ? $this->client->gruposDoContato($c['id']) : [] as $gid) {
                if (isset($jidDoId[$gid])) {
                    $estaEm[$jidDoId[$gid]] = true;
                }
            }
        }

        [$grupos, $naoAchados] = $this->escolher($todos, $somente);

        $contagem   = [];
        $alteracoes = 0;
        $emitir = function (array $linha) use (&$contagem, $aoLinha) {
            $contagem[$linha['resultado']] = ($contagem[$linha['resultado']] ?? 0) + 1;
            if ($aoLinha) {
                $aoLinha($linha);
            }
        };

        foreach ($naoAchados as $id) {
            $emitir(array_merge(array_fill_keys(self::COLUNAS, ''), ['grupo_id' => $id, 'resultado' => self::NAO_ENCONTRADO]));
        }

        foreach ($grupos as $g) {
            $linha = [
                'grupo'                   => $g['name'],
                'grupo_id'                => $g['id'],
                'conexao'                 => $nomes[$g['service_id']] ?? $g['service_id'],
                'ecf_admin'               => $g['ecf_admin'] ? 'sim' : 'não',
                'membros_podem_adicionar' => $g['so_admin_adiciona'] === null ? '?' : ($g['so_admin_adiciona'] ? 'não' : 'sim'),
                'link_convite'            => (string) ($g['convite'] ?? ''),
                'ultima_mensagem'         => substr((string) ($g['ultima_mensagem'] ?? ''), 0, 10),
                'resultado'               => '',
                'erro'                    => '',
            ];
            $ja   = isset($estaEm[$g['jid']]);
            $pode = $g['ecf_admin'] || (! $remover && $tambemSemAdmin && $g['so_admin_adiciona'] === false);

            if (! $g['ecf_no_grupo']) {
                $linha['resultado'] = self::ECF_FORA;
            } elseif ($remover ? ! $ja : $ja) {
                $linha['resultado'] = $remover ? self::NAO_ESTAVA : self::JA_ESTAVA;
            } elseif (! $pode) {
                $linha['resultado'] = self::SEM_PERMISSAO;
            } elseif (! $aplicar) {
                $linha['resultado'] = $remover ? self::SERIA_REMOVIDO : self::SERIA_ADICIONADO;
            } elseif ($limite > 0 && $alteracoes >= $limite) {
                $linha['resultado'] = self::PENDENTE_LIMITE;
            } else {
                if ($alteracoes > 0 && $intervalo > 0) {
                    ($this->dormir)($intervalo);
                }
                $alteracoes++;
                [$linha['resultado'], $linha['erro']] = $this->alterar($g, $numero, $contato[$g['service_id']] ?? null, $remover);
            }

            $emitir($linha);
        }

        return $contagem;
    }

    /**
     * Um grupo por jid, pela conexão em que a ECF é admin; com `somente`, só os grupos pedidos.
     *
     * @return array{0: array<int, array<string, mixed>>, 1: array<int, string>}  [grupos, ids não achados]
     */
    private function escolher(array $todos, ?array $somente): array
    {
        $naoAchados = [];
        if ($somente !== null) {
            $pedidos = array_fill_keys(array_map('strval', $somente), true);
            $jids = [];
            foreach ($todos as $g) {
                if (isset($pedidos[$g['id']])) {
                    $jids[$g['jid']] = true;
                    unset($pedidos[$g['id']]);
                }
            }
            $naoAchados = array_keys($pedidos);
            $todos = array_filter($todos, fn ($g) => isset($jids[$g['jid']]));
        }

        $peso  = fn (array $g) => ($g['ecf_no_grupo'] ? 2 : 0) + ($g['ecf_admin'] ? 1 : 0);
        $porJid = [];
        foreach ($todos as $g) {
            if (! isset($porJid[$g['jid']]) || $peso($g) > $peso($porJid[$g['jid']])) {
                $porJid[$g['jid']] = $g;
            }
        }

        $grupos = array_values($porJid);
        usort($grupos, fn ($a, $b) => strcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return [$grupos, $naoAchados];
    }

    /** @return array{0: string, 1: string}  [resultado, mensagem de erro] */
    private function alterar(array $g, string $numero, ?string $contactId, bool $remover): array
    {
        try {
            if ($remover) {
                if ($contactId === null) {
                    return [self::ERRO, 'o número não é contato desta conexão'];
                }
                $r = $this->client->removerMembros($g['id'], [$contactId]);
            } else {
                $r = $this->client->adicionarMembros($g['id'], [['contactId' => $contactId, 'number' => $numero]]);
            }
        } catch (Throwable $e) {
            return [self::ERRO, $e->getMessage()];
        }

        $item = is_array($r[0] ?? null) ? $r[0] : [];
        if (! empty($item['success'])) {
            return [$remover ? self::REMOVIDO : self::ADICIONADO, ''];
        }

        return [self::ERRO, (string) ($item['failReason'] ?? json_encode($r, JSON_UNESCAPED_UNICODE))];
    }
}
