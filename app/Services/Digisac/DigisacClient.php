<?php

namespace App\Services\Digisac;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cliente HTTP da API Digisac — v15.5.
 *
 * Endpoints usados:
 *  - GET  /api/v1/contacts (isGroup)               — grupos de uma conexão, paginado (NPS e TKT-0045)
 *  - POST /api/v1/messages                         — envia texto para um contactId (grupo ou individual)
 *  - GET  /api/v1/contacts/{id} (include groups)   — em quais grupos um contato está
 *  - POST /api/v1/contacts/{grupo}/add-members     — adiciona participantes ({contactId|null, number})
 *  - POST /api/v1/contacts/{grupo}/remove-members  — remove participantes (contactIds)
 *  - GET  /api/v1/tickets, /users, /departments    — a fila do WhatsApp dos Polos no Relatório diário (TKT-0057), só leitura
 *
 * A rota antiga GET /api/v1/whatsapp/groups/service/{id} responde 404 ("Route not found")
 * na conta da ECF (conferido em 04/12/2026); os grupos vêm de /contacts com isGroup = true.
 * Os caminhos de membros são os mesmos que a tela da Digisac usa (não estão na doc pública).
 *
 * Configuração vem de `config/digisac.php` (base_url, token, timeout, origin).
 * Erros HTTP não-2xx lançam RuntimeException com contexto de status e body para
 * o consumidor (NpsDigisacDispatchService) capturar e persistir no log de envio.
 *
 * Não retenta automaticamente — o comando `nps:disparar-mensal` roda 1x/dia por
 * empresa e o retry manual pelo admin é preferível a estourar rate limit da API.
 *
 * @see config/digisac.php
 * @see app/Services/Digisac/NpsDigisacDispatchService.php
 */
class DigisacClient
{
    public function __construct(
        private readonly ?string $baseUrl = null,
        private readonly ?string $token = null,
        private readonly ?int $timeout = null,
        private readonly ?string $origin = null,
    ) {}

    /**
     * Lista grupos WhatsApp de uma conexão específica, no shape `{id, name, raw}` que a UI
     * de mapeamento do NPS consome (`raw` = o grupo normalizado de gruposDaConexao).
     *
     * @return array<int, array{id: string, name: string, raw: array}>
     * @throws RuntimeException quando token/base_url ausentes ou API responde erro
     */
    public function listGroups(string $serviceId): array
    {
        return array_map(
            fn (array $g) => ['id' => $g['id'], 'name' => $g['name'], 'raw' => $g],
            $this->gruposDaConexao($serviceId),
        );
    }

    /**
     * Todos os grupos (não arquivados) de uma conexão, já normalizados. A Digisac pagina em
     * 100; a conexão "Whatsapp Polos" tinha 629 grupos e a "Mentoria" 1.273 em 04/12/2026.
     *
     * `jid` é o id do grupo no WhatsApp: o MESMO grupo aparece uma vez em cada conexão da ECF
     * que participa dele, com `id` (contactId) diferente. `ecf_admin` é o número DAQUELA
     * conexão ser admin (ou superadmin, o criador) — só admin adiciona quando o grupo restringe.
     *
     * @return array<int, array{id: string, name: string, service_id: string, jid: string, ecf_admin: bool, ecf_no_grupo: bool, so_admin_adiciona: ?bool, convite: ?string, ultima_mensagem: ?string}>
     */
    public function gruposDaConexao(string $serviceId): array
    {
        if (trim($serviceId) === '') {
            throw new RuntimeException('[Digisac] serviceId obrigatorio para listar grupos');
        }

        $grupos = [];
        for ($pagina = 1, $ultima = 1; $pagina <= $ultima && $pagina <= 200; $pagina++) {
            $json = $this->chamar('GET', '/contacts', ['query' => json_encode([
                'where'      => ['serviceId' => $serviceId, 'isGroup' => true, 'archivedAt' => null],
                'attributes' => ['id', 'name', 'serviceId', 'idFromService', 'lastMessageAt', 'data'],
                'order'      => [['name', 'ASC']],
                'page'       => $pagina,
                'perPage'    => 100,
            ])]);
            $ultima = max(1, (int) ($json['lastPage'] ?? 1));

            foreach ($json['data'] ?? [] as $c) {
                if (! is_array($c) || (string) ($c['id'] ?? '') === '') {
                    continue;
                }
                $d       = is_array($c['data'] ?? null) ? $c['data'] : [];
                $ajustes = is_array($d['groupSettings'] ?? null) ? $d['groupSettings'] : [];
                $nome    = trim((string) ($c['name'] ?? ''));

                $grupos[] = [
                    'id'                => (string) $c['id'],
                    'name'              => $nome !== '' ? $nome : '(sem nome)',
                    'service_id'        => (string) ($c['serviceId'] ?? $serviceId),
                    'jid'               => (string) ($d['jidId'] ?? $c['idFromService'] ?? $c['id']),
                    'ecf_admin'         => ! empty($d['isAdmin']) || ! empty($d['isSuperAdmin']),
                    'ecf_no_grupo'      => (bool) ($d['isOnGroup'] ?? true),
                    'so_admin_adiciona' => array_key_exists('onlyAdminCanAddMembers', $ajustes) ? (bool) $ajustes['onlyAdminCanAddMembers'] : null,
                    'convite'           => $ajustes['inviteUrl'] ?? null,
                    'ultima_mensagem'   => $c['lastMessageAt'] ?? null,
                ];
            }
        }

        return $grupos;
    }

    /**
     * Conexões da conta (id → nome), inclusive as arquivadas.
     *
     * @return array<string, string>
     */
    public function conexoes(): array
    {
        $json = $this->chamar('GET', '/services', ['perPage' => 100]);
        $saida = [];
        foreach ($json['data'] ?? [] as $s) {
            if (is_array($s) && (string) ($s['id'] ?? '') !== '') {
                $saida[(string) $s['id']] = (string) ($s['name'] ?? $s['id']);
            }
        }

        return $saida;
    }

    /**
     * O contato (não grupo) com este número na conexão, ou null se a conexão nunca falou com ele.
     *
     * @return array{id: string, nome: string, numero: string}|null
     */
    public function contatoPorNumero(string $serviceId, string $numero): ?array
    {
        $json = $this->chamar('GET', '/contacts', ['query' => json_encode([
            'where'      => ['serviceId' => $serviceId, 'isGroup' => false, 'data.number' => ['$iLike' => $numero]],
            'attributes' => ['id', 'name', 'data'],
            'perPage'    => 5,
        ])]);

        foreach ($json['data'] ?? [] as $c) {
            if (is_array($c) && (string) ($c['data']['number'] ?? '') === $numero && (string) ($c['id'] ?? '') !== '') {
                return ['id' => (string) $c['id'], 'nome' => (string) ($c['name'] ?? ''), 'numero' => $numero];
            }
        }

        return null;
    }

    /**
     * Ids (contactId) dos grupos de que o contato participa — na conexão dele.
     *
     * @return array<int, string>
     */
    public function gruposDoContato(string $contactId): array
    {
        $json = $this->chamar('GET', '/contacts/' . rawurlencode($contactId), ['query' => json_encode([
            'include' => [['model' => 'groups', 'attributes' => ['id']]],
        ])]);

        return array_values(array_filter(array_map(
            fn ($g) => is_array($g) ? (string) ($g['id'] ?? '') : '',
            $json['groups'] ?? [],
        )));
    }

    /**
     * Adiciona participantes a um grupo. `contactId` null = número que a conexão ainda não
     * tem como contato (a Digisac aceita só o número, como na tela dela).
     *
     * @param  array<int, array{contactId: ?string, number: string}>  $membros
     * @return array<int, array<string, mixed>>  um item por membro: `success` e, na falha, `failReason`
     */
    public function adicionarMembros(string $grupoId, array $membros): array
    {
        return $this->alterarMembros('add-members', $grupoId, array_values($membros));
    }

    /**
     * Remove participantes de um grupo.
     *
     * @param  array<int, string>  $contactIds
     * @return array<int, array<string, mixed>>  um item por membro: `success` e, na falha, `failReason`
     */
    public function removerMembros(string $grupoId, array $contactIds): array
    {
        return $this->alterarMembros('remove-members', $grupoId, array_values($contactIds));
    }

    /**
     * Atendimentos (tickets) que o contato abriu numa conexão, num intervalo de abertura (UTC),
     * com o contato e as transferências — quem assumiu, passou ou encerrou, e quando (TKT-0057).
     *
     * O ticket da Digisac não tem serviceId: o filtro da conexão vai no contato (include com
     * where e required). `origin = automatic` = aberto por mensagem do contato (o "manual" é o
     * atendente puxando a conversa). Paginado em 100.
     *
     * @return list<array<string, mixed>>
     */
    public function ticketsDaConexao(string $serviceId, string $abertosDesdeUtc, string $abertosAteUtc): array
    {
        if (trim($serviceId) === '') {
            throw new RuntimeException('[Digisac] serviceId obrigatorio para listar tickets');
        }

        $tickets = [];
        for ($pagina = 1, $ultima = 1; $pagina <= $ultima && $pagina <= 50; $pagina++) {
            $json = $this->chamar('GET', '/tickets', ['query' => json_encode([
                'where'   => ['origin' => 'automatic', 'createdAt' => ['$gte' => $abertosDesdeUtc, '$lt' => $abertosAteUtc]],
                'include' => [
                    ['model' => 'contact', 'attributes' => ['id', 'name', 'serviceId', 'isGroup'], 'where' => ['serviceId' => $serviceId], 'required' => true],
                    ['model' => 'ticketTransfers', 'attributes' => ['id', 'action', 'createdAt', 'byUserId', 'toDepartmentId', 'toUserId']],
                ],
                'order'   => [['createdAt', 'ASC']],
                'page'    => $pagina,
                'perPage' => 100,
            ])], 60);
            $ultima = max(1, (int) ($json['lastPage'] ?? 1));

            foreach ($json['data'] ?? [] as $t) {
                if (is_array($t) && (string) ($t['id'] ?? '') !== '') {
                    $tickets[] = $t;
                }
            }
        }

        return $tickets;
    }

    /**
     * Atendentes da conta (inclusive arquivados, para nomear tickets antigos): id → nome e e-mail.
     *
     * @return array<string, array{nome: string, email: string}>
     */
    public function usuarios(): array
    {
        $saida = [];
        for ($pagina = 1, $ultima = 1; $pagina <= $ultima && $pagina <= 20; $pagina++) {
            $json = $this->chamar('GET', '/users', ['page' => $pagina, 'perPage' => 100]);
            $ultima = max(1, (int) ($json['lastPage'] ?? 1));
            foreach ($json['data'] ?? [] as $u) {
                if (is_array($u) && (string) ($u['id'] ?? '') !== '') {
                    $saida[(string) $u['id']] = [
                        'nome'  => trim((string) ($u['name'] ?? '')),
                        'email' => mb_strtolower(trim((string) ($u['email'] ?? ''))),
                    ];
                }
            }
        }

        return $saida;
    }

    /**
     * Departamentos (filas) da conta: id → nome.
     *
     * @return array<string, string>
     */
    public function departamentos(): array
    {
        $json = $this->chamar('GET', '/departments', ['perPage' => 100]);
        $saida = [];
        foreach ($json['data'] ?? [] as $d) {
            if (is_array($d) && (string) ($d['id'] ?? '') !== '') {
                $saida[(string) $d['id']] = (string) ($d['name'] ?? $d['id']);
            }
        }

        return $saida;
    }

    private function alterarMembros(string $acao, string $grupoId, array $corpo): array
    {
        if (trim($grupoId) === '' || $corpo === []) {
            throw new RuntimeException("[Digisac] {$acao}: grupo e membros obrigatorios");
        }

        $json = $this->chamar('POST', '/contacts/' . rawurlencode($grupoId) . '/' . $acao, $corpo);

        return array_is_list($json) ? $json : [$json];
    }

    /**
     * GET (query string) ou POST (JSON) na API v1. Erro HTTP ou de conexão vira
     * RuntimeException com o status e o começo do corpo.
     */
    private function chamar(string $metodo, string $caminho, array $dados = [], ?int $timeout = null): array
    {
        $this->guardCredentials();
        $url = $this->resolveBaseUrl() . '/api/v1' . $caminho;

        try {
            $req = Http::withToken($this->resolveToken())->timeout($timeout ?? $this->resolveTimeout())->acceptJson();
            $response = $metodo === 'GET' ? $req->get($url, $dados) : $req->asJson()->post($url, $dados);
        } catch (ConnectionException $e) {
            throw new RuntimeException("[Digisac] falha de conexao em {$metodo} {$caminho}: " . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            throw new RuntimeException("[Digisac] {$metodo} {$caminho} HTTP {$response->status()}: " . $this->truncateForError($response->body()));
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    /**
     * Envia mensagem de texto para um contactId (grupo ou individual).
     *
     * Payload conforme especificação: `text`, `type=chat`, `contactId`, `userId`, `origin`.
     * Retorna array com `provider_message_id` (id retornado quando disponível) e
     * `raw` (payload de resposta completo — útil para debug e persistência no metadata).
     *
     * @return array{provider_message_id: ?string, raw: array}
     * @throws RuntimeException quando token/base_url ausentes ou API responde erro
     */
    public function sendMessage(string $contactId, string $text, string $userId, string $serviceId): array
    {
        $this->guardCredentials();

        if (trim($contactId) === '' || trim($text) === '') {
            throw new RuntimeException('[Digisac] contactId e text obrigatorios para envio');
        }

        $url = $this->resolveBaseUrl() . '/api/v1/messages';

        // O `serviceId` não é obrigatório no payload de /messages segundo a doc,
        // mas manter garante que a Digisac roteie pela conexão correta quando a
        // conta tem várias. Enviamos apenas se não vazio.
        $payload = [
            'text'      => $text,
            'type'      => 'chat',
            'contactId' => $contactId,
            'userId'    => $userId,
            'origin'    => $this->resolveOrigin(),
        ];
        if (trim($serviceId) !== '') {
            $payload['serviceId'] = $serviceId;
        }

        try {
            $response = Http::withToken($this->resolveToken())
                ->timeout($this->resolveTimeout())
                ->acceptJson()
                ->asJson()
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException('[Digisac] falha de conexao ao enviar mensagem: ' . $e->getMessage(), 0, $e);
        }

        if ($response->failed()) {
            $status = $response->status();
            $body   = $this->truncateForError($response->body());
            throw new RuntimeException("[Digisac] sendMessage HTTP {$status}: {$body}");
        }

        $json = $response->json();
        $raw  = is_array($json) ? $json : ['_body' => $response->body()];

        // Digisac normalmente retorna id em `id` ou em `data.id`; tentamos ambos.
        $providerId = null;
        if (is_array($json)) {
            $providerId = $json['id']
                ?? ($json['data']['id'] ?? null);
            if ($providerId !== null) {
                $providerId = (string) $providerId;
            }
        }

        return [
            'provider_message_id' => $providerId,
            'raw'                 => $raw,
        ];
    }

    /**
     * Garante que existe token + base_url — sem isso o cliente não pode operar.
     * Levanta RuntimeException com mensagem clara para aparecer no log de envio.
     */
    private function guardCredentials(): void
    {
        if ($this->resolveBaseUrl() === '' || $this->resolveToken() === '') {
            throw new RuntimeException('[Digisac] DIGISAC_BASE_URL e DIGISAC_TOKEN obrigatorios em config/digisac.php');
        }
    }

    private function resolveBaseUrl(): string
    {
        $url = $this->baseUrl ?? (string) config('digisac.base_url', '');
        return rtrim($url, '/');
    }

    private function resolveToken(): string
    {
        return (string) ($this->token ?? config('digisac.token', ''));
    }

    private function resolveTimeout(): int
    {
        return (int) ($this->timeout ?? config('digisac.timeout', 15));
    }

    private function resolveOrigin(): string
    {
        return (string) ($this->origin ?? config('digisac.origin', 'bot'));
    }

    /**
     * Trunca payload de erro para caber no `erro_msg` (TEXT 65k), preservando
     * início do body onde geralmente está a mensagem principal do erro Digisac.
     */
    private function truncateForError(string $body): string
    {
        if (strlen($body) > 1000) {
            return substr($body, 0, 1000) . '…[truncated]';
        }
        return $body;
    }
}
