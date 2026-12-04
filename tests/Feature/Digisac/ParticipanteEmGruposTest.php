<?php

namespace Tests\Feature\Digisac;

use App\Services\Digisac\DigisacClient;
use App\Services\Digisac\ParticipanteEmGrupos as P;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * TKT-0045 — colocar um número em todos os grupos de clientes pela Digisac.
 *
 * Cenário falso (duas conexões, S1 = Polos e S2 = Mentoria):
 *  G1/G1b = o MESMO grupo (jid J1) nas duas conexões; a ECF é admin só em S1.
 *  G2 = ECF não é admin, mas o grupo deixa membro adicionar.   G3 = o número já está (via S1).
 *  G4 = só em S2, ECF admin, e S2 não tem o número como contato. G5 = a ECF saiu do grupo.
 */
class ParticipanteEmGruposTest extends TestCase
{
    private const NUM = '5511997110231';

    private array $posts = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['digisac.base_url' => 'https://ecf.digisac.test', 'digisac.token' => 'tok', 'digisac.conexoes_clientes' => ['S1', 'S2']]);

        $grupo = fn ($id, $jid, $admin, $soAdmin = true, $noGrupo = true) => [
            'id' => $id, 'name' => "Grupo {$id}", 'idFromService' => $jid, 'lastMessageAt' => '2026-12-03T10:00:00Z',
            'data' => ['jidId' => $jid, 'isAdmin' => $admin, 'isSuperAdmin' => false, 'isOnGroup' => $noGrupo,
                'groupSettings' => ['onlyAdminCanAddMembers' => $soAdmin, 'inviteUrl' => "https://chat.whatsapp.com/{$id}"]],
        ];
        $grupos = [
            'S1' => [$grupo('G1', 'J1', true), $grupo('G2', 'J2', false, false), $grupo('G3', 'J3', true), $grupo('G5', 'J5', true, true, false)],
            'S2' => [$grupo('G1b', 'J1', false), $grupo('G4', 'J4', true)],
        ];

        Http::fake(function (Request $r) use ($grupos) {
            $url = $r->url();
            if (str_contains($url, '/api/v1/services')) {
                return Http::response(['data' => [['id' => 'S1', 'name' => 'Whatsapp Polos'], ['id' => 'S2', 'name' => 'Whatspp Mentoria Comercial']]]);
            }
            if ($r->method() === 'POST') {
                $this->posts[] = ['url' => $url, 'corpo' => $r->data()];
                $ok = str_contains($url, '/contacts/G1/') || str_contains($url, '/contacts/G2/');

                return Http::response([$ok ? ['success' => true] : ['success' => false, 'failReason' => 'not-admin']]);
            }
            if (str_contains($url, '/api/v1/contacts/K1')) {
                return Http::response(['id' => 'K1', 'groups' => [['id' => 'G3']]]);
            }
            parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
            $query = json_decode($q['query'] ?? '{}', true);
            $w = $query['where'] ?? [];
            if (($w['isGroup'] ?? null) === true) {
                return Http::response(['data' => $grupos[$w['serviceId']] ?? [], 'total' => 9, 'lastPage' => 1]);
            }

            // contato pelo número: só a S1 tem
            return Http::response(['data' => $w['serviceId'] === 'S1' ? [['id' => 'K1', 'name' => 'Karen', 'data' => ['number' => self::NUM]]] : []]);
        });
    }

    private function rodar(array $args = []): array
    {
        $linhas = [];
        $dormiu = 0;
        $contagem = (new P(app(DigisacClient::class), function (int $s) use (&$dormiu) { $dormiu += $s; }))
            ->executar(...array_merge(['numero' => '+55 (11) 99711-0231', 'conexoes' => ['S1', 'S2'], 'intervalo' => 0], $args, [
                'aoLinha' => function ($l) use (&$linhas) { $linhas[$l['grupo_id']] = $l; },
            ]));

        return [$linhas, $contagem, $dormiu];
    }

    public function test_simulacao_nao_altera_nada_e_classifica_cada_grupo(): void
    {
        [$l, $contagem] = $this->rodar();

        $this->assertSame(['G1', 'G2', 'G3', 'G4', 'G5'], array_keys($l), 'G1b é o mesmo grupo de G1: entra uma vez, pela conexão onde a ECF é admin');
        $this->assertSame('Whatsapp Polos', $l['G1']['conexao']);
        $this->assertSame(P::SERIA_ADICIONADO, $l['G1']['resultado']);
        $this->assertSame(P::SEM_PERMISSAO, $l['G2']['resultado']);
        $this->assertSame('sim', $l['G2']['membros_podem_adicionar']);
        $this->assertSame(P::JA_ESTAVA, $l['G3']['resultado']);
        $this->assertSame(P::SERIA_ADICIONADO, $l['G4']['resultado']);
        $this->assertSame(P::ECF_FORA, $l['G5']['resultado']);
        $this->assertSame('https://chat.whatsapp.com/G2', $l['G2']['link_convite']);
        $this->assertSame(2, $contagem[P::SERIA_ADICIONADO]);
        $this->assertSame([], $this->posts, 'simulação não chama add-members');
    }

    public function test_aplicar_adiciona_so_onde_e_admin_e_espera_entre_alteracoes(): void
    {
        [$l, , $dormiu] = $this->rodar(['aplicar' => true, 'intervalo' => 150]);

        $this->assertSame(P::ADICIONADO, $l['G1']['resultado']);
        $this->assertSame(P::ERRO, $l['G4']['resultado']);
        $this->assertSame('not-admin', $l['G4']['erro']);
        $this->assertSame(P::SEM_PERMISSAO, $l['G2']['resultado']);
        $this->assertCount(2, $this->posts);
        $this->assertStringEndsWith('/api/v1/contacts/G1/add-members', $this->posts[0]['url']);
        $this->assertSame([['contactId' => 'K1', 'number' => self::NUM]], $this->posts[0]['corpo']);
        $this->assertSame([['contactId' => null, 'number' => self::NUM]], $this->posts[1]['corpo'], 'S2 não tem o número como contato: vai só o número');
        $this->assertSame(150, $dormiu, 'espera entre a 1ª e a 2ª alteração, não antes nem depois');
    }

    public function test_limite_lista_e_sem_admin(): void
    {
        [$l] = $this->rodar(['aplicar' => true, 'limite' => 1, 'tambemSemAdmin' => true]);
        $this->assertSame(P::ADICIONADO, $l['G1']['resultado']);
        $this->assertSame(P::PENDENTE_LIMITE, $l['G2']['resultado'], 'G2 seria tentado (membros podem adicionar), mas o limite era 1');
        $this->assertCount(1, $this->posts);

        $this->posts = [];
        [$l] = $this->rodar(['somente' => ['G1b', '00000000-0000-0000-0000-000000000000']]);
        $this->assertSame(['00000000-0000-0000-0000-000000000000', 'G1'], array_keys($l), 'pedir G1b traz o grupo J1, pela conexão admin');
        $this->assertSame(P::NAO_ENCONTRADO, $l['00000000-0000-0000-0000-000000000000']['resultado']);
    }

    public function test_remover_so_onde_o_numero_esta(): void
    {
        [$l] = $this->rodar(['remover' => true, 'aplicar' => true]);

        $this->assertSame(P::NAO_ESTAVA, $l['G1']['resultado']);
        $this->assertCount(1, $this->posts);
        $this->assertStringEndsWith('/api/v1/contacts/G3/remove-members', $this->posts[0]['url']);
        $this->assertSame(['K1'], $this->posts[0]['corpo']);
    }

    public function test_comando_grava_o_relatorio_csv(): void
    {
        Storage::fake('local');

        $this->artisan('digisac:participante-grupos', ['numero' => self::NUM, '--grupo' => ['G4']])
            ->expectsOutputToContain('simulação')
            ->assertSuccessful();

        $arquivo = Storage::disk('local')->files('digisac')[0] ?? null;
        $this->assertNotNull($arquivo);
        $csv = Storage::disk('local')->get($arquivo);
        $this->assertStringContainsString('"Grupo G4";G4;"Whatspp Mentoria Comercial";sim;não;', $csv);
        $this->assertStringContainsString(P::SERIA_ADICIONADO, $csv);
        $this->assertSame([], $this->posts);
    }
}
