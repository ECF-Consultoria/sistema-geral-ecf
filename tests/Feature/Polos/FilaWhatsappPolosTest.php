<?php

namespace Tests\Feature\Polos;

use App\Models\User;
use App\Services\Polos\FilaWhatsappPolos;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * TKT-0057 (DEV-102) — fila do WhatsApp dos Polos (9918) no Relatório diário.
 *
 * O que os testes protegem:
 *   - só o horário de trabalho conta (7h às 16h, segunda a sexta);
 *   - atendimento = a primeira ação depois de aberto (assumir ou passar); encerrar sem atender
 *     não entra em sellers nem na média, mas é contado;
 *   - só a conversa que caiu na fila (departamento da fila, sem atendente) entra;
 *   - o dia é o do atendimento; seller conta uma vez por pessoa;
 *   - a pessoa da Digisac vira usuária do Admin pelo e-mail;
 *   - a tela recebe a fila como prop adiada e não cai quando a Digisac falha.
 *
 * Dia do teste: segunda 14/12/2026; "agora" = 15h30 (18h30 UTC).
 *
 * @group polos
 */
class FilaWhatsappPolosTest extends TestCase
{
    use RefreshDatabase;

    private const CONEXAO = 'svc-polos';

    private const FILA = 'dep-central';

    private const MENTORIA = 'dep-mentoria';

    private const CAROL = 'dg-carol';

    private const BENEDITA = 'dg-benedita';

    private const BRUNO = 'dg-bruno';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-12-14 15:30:00', 'America/Sao_Paulo'));
        config([
            'digisac.base_url'                => 'https://digisac.teste',
            'digisac.token'                   => 'token-teste',
            'digisac.fila_polos_conexao'      => self::CONEXAO,
            'digisac.fila_polos_departamento' => self::FILA,
        ]);
        Cache::flush();
        Notification::fake();
        $this->withoutVite();
    }

    // ─── Apoio ──────────────────────────────────────────────────────────────

    /** Um ticket da Digisac: aberto em `$aberto` (UTC) no departamento, e as ações depois. */
    private function ticket(string $id, string $contato, string $aberto, array $acoes = [], string $departamento = self::FILA, bool $aberta = false): array
    {
        $transf = [['id' => "{$id}-0", 'action' => 'opened', 'createdAt' => $aberto, 'byUserId' => null, 'toDepartmentId' => $departamento, 'toUserId' => null]];
        foreach ($acoes as $i => [$acao, $em, $por, $para]) {
            $transf[] = ['id' => "{$id}-" . ($i + 1), 'action' => $acao, 'createdAt' => $em, 'byUserId' => $por, 'toDepartmentId' => $departamento, 'toUserId' => $para];
        }

        return [
            'id' => $id, 'isOpen' => $aberta, 'origin' => 'automatic', 'contactId' => $contato,
            'contact' => ['id' => $contato, 'name' => "Grupo {$contato}", 'serviceId' => self::CONEXAO, 'isGroup' => true],
            'ticketTransfers' => array_reverse($transf), // a Digisac não garante a ordem
        ];
    }

    private function tickets(): array
    {
        return [
            // Carol assume: 07:28:04 → 10:23:30 (2h55min26s, tudo no horário).
            $this->ticket('t1', 'c1', '2026-12-14T10:28:04.000Z', [['transferred', '2026-12-14T13:23:30.000Z', self::CAROL, self::CAROL], ['closed', '2026-12-14T13:23:53.000Z', self::CAROL, null]]),
            // Carol passa para o Bruno em 2min14s; a demora do Bruno depois não conta.
            $this->ticket('t2', 'c2', '2026-12-14T13:24:55.000Z', [['transferred', '2026-12-14T13:27:09.000Z', self::CAROL, self::BRUNO], ['closed', '2026-12-14T16:44:16.000Z', self::BRUNO, null]]),
            // Mesmo seller de novo: 2 min. Conta conversa, não seller.
            $this->ticket('t3', 'c2', '2026-12-14T14:00:00.000Z', [['transferred', '2026-12-14T14:02:00.000Z', self::CAROL, self::CAROL]]),
            // Encerrada sem atender pela Benedita: não é atendimento.
            $this->ticket('t4', 'c5', '2026-12-14T11:54:48.000Z', [['closed', '2026-12-14T12:19:23.000Z', self::BENEDITA, null]]),
            // Sexta 18h → segunda 7h05: esperou 5 min no horário.
            $this->ticket('t5', 'c3', '2026-12-11T21:00:00.000Z', [['transferred', '2026-12-14T10:05:00.000Z', self::CAROL, self::CAROL]]),
            // Outra fila (Mentoria Polos): fora.
            $this->ticket('t6', 'c6', '2026-12-14T15:00:00.000Z', [['transferred', '2026-12-14T15:01:00.000Z', self::CAROL, self::CAROL]], self::MENTORIA),
            // Esperando agora desde 14h (17h UTC); agora são 15h30: 1h30.
            $this->ticket('t7', 'c7', '2026-12-14T17:00:00.000Z', [], self::FILA, true),
            // Chegou 6h e atendida 6h30: fora do horário, não entra na média.
            $this->ticket('t8', 'c4', '2026-12-14T09:00:00.000Z', [['transferred', '2026-12-14T09:30:00.000Z', self::CAROL, self::CAROL]]),
            // Atendida na sexta: é de outro dia.
            $this->ticket('t9', 'c8', '2026-12-11T13:00:00.000Z', [['transferred', '2026-12-11T13:05:00.000Z', self::CAROL, self::CAROL]]),
        ];
    }

    /** @param  bool  $foraDoAr  por referência: true faz toda chamada responder 500 */
    private function fakeDigisac(?array $tickets = null, bool &$foraDoAr = false): void
    {
        $tickets ??= $this->tickets();
        Http::fake(function (Request $req) use ($tickets, &$foraDoAr) {
            if ($foraDoAr) {
                return Http::response(['error' => 'fora do ar'], 500);
            }
            $caminho = parse_url($req->url(), PHP_URL_PATH);

            return match ($caminho) {
                '/api/v1/tickets'     => Http::response(['data' => $tickets, 'total' => count($tickets), 'lastPage' => 1]),
                '/api/v1/users'       => Http::response(['data' => [
                    ['id' => self::CAROL, 'name' => 'Caroline dos Santos', 'email' => 'Carol@Exemplo.test'],
                    ['id' => self::BENEDITA, 'name' => 'Benedita V', 'email' => 'benedita@exemplo.test'],
                    ['id' => self::BRUNO, 'name' => 'Bruno P', 'email' => 'bruno@exemplo.test'],
                ], 'lastPage' => 1]),
                '/api/v1/departments' => Http::response(['data' => [['id' => self::FILA, 'name' => 'Central - Polos'], ['id' => self::MENTORIA, 'name' => 'Mentoria Polos']]]),
                default               => Http::response(['error' => 'rota'], 404),
            };
        });
    }

    private function servico(): FilaWhatsappPolos
    {
        return app(FilaWhatsappPolos::class);
    }

    // ─── Horário de trabalho ────────────────────────────────────────────────

    public function test_so_o_horario_de_trabalho_conta(): void
    {
        $s = $this->servico();
        $t = fn (string $hora) => CarbonImmutable::parse($hora, 'America/Sao_Paulo');

        $this->assertSame(20 * 60, $s->segundosUteis($t('2026-12-14 10:00'), $t('2026-12-14 10:20')));
        $this->assertSame(2 * 60, $s->segundosUteis($t('2026-12-14 06:50'), $t('2026-12-14 07:02')), 'antes das 7h não conta');
        $this->assertSame(20 * 60, $s->segundosUteis($t('2026-12-14 15:50'), $t('2026-12-15 07:10')), '10 min antes das 16h + 10 min depois das 7h');
        $this->assertSame(5 * 60, $s->segundosUteis($t('2026-12-11 18:00'), $t('2026-12-14 07:05')), 'sexta à noite até segunda: fim de semana não conta');
        $this->assertSame(0, $s->segundosUteis($t('2026-12-12 09:00'), $t('2026-12-12 11:00')), 'sábado não conta');
    }

    // ─── A conta do dia ─────────────────────────────────────────────────────

    public function test_conta_sellers_e_espera_da_fila_contra_a_meta(): void
    {
        $this->fakeDigisac();
        $carolAdmin = User::factory()->create(['name' => 'Caroline', 'email' => 'carol@exemplo.test']);

        $w = $this->servico()->montar(CarbonImmutable::parse('2026-12-14', 'America/Sao_Paulo'));

        $this->assertTrue($w['disponivel']);
        $carol = collect($w['pessoas'])->firstWhere('digisac_id', self::CAROL);
        $this->assertSame($carolAdmin->id, $carol['user_id'], 'casada pelo e-mail, sem diferença de maiúscula');
        $this->assertSame(5, $carol['conversas'], 't1, t2, t3, t5 e t8 (t6 é de outra fila; t9 é de outro dia)');
        $this->assertSame(4, $carol['sellers'], 'c2 abriu duas conversas e conta uma vez');
        $this->assertSame(4, $carol['assumiu']);
        $this->assertSame(1, $carol['passou']);
        $this->assertSame(1, $carol['fora_horario'], 't8 chegou e foi atendida antes das 7h');
        $this->assertSame(4, $carol['na_media']);
        // (10526 + 134 + 120 + 300) / 4 = 2770 s.
        $this->assertSame(2770, $carol['media_seg']);
        $this->assertSame(10526, $carol['maior_seg']);
        $this->assertSame(3, $carol['dentro_meta']);
        $this->assertFalse($carol['meta_batida'], 'média de 46 min, meta de 15');

        $benedita = collect($w['pessoas'])->firstWhere('digisac_id', self::BENEDITA);
        $this->assertSame(0, $benedita['conversas']);
        $this->assertSame(1, $benedita['encerradas']);
        $this->assertNull($benedita['media_seg']);

        $this->assertSame(['conversas' => 5, 'sellers' => 4, 'encerradas' => 1, 'esperando' => 1, 'esperando_acima' => 1],
            array_intersect_key($w['resumo'], array_flip(['conversas', 'sellers', 'encerradas', 'esperando', 'esperando_acima'])));
        $this->assertSame(90 * 60, $w['esperando'][0]['espera_seg'], 'chegou às 14h, agora são 15h30');

        $t2 = collect($w['conversas'])->firstWhere('ticket', 't2');
        $this->assertSame(['passou', 'Bruno P', 134], [$t2['acao'], $t2['para'], $t2['espera_seg']]);
        $t5 = collect($w['conversas'])->firstWhere('ticket', 't5');
        $this->assertSame('sex 18:00', $t5['entrada'], 'chegou em outro dia: o rótulo mostra o dia');
        $this->assertTrue(collect($w['conversas'])->firstWhere('ticket', 't8')['fora']);
        $this->assertNull(collect($w['conversas'])->firstWhere('ticket', 't6'));

        // A consulta vai para a conexão da fila e pega o que abriu até 4 dias antes.
        Http::assertSent(function (Request $req) {
            if (parse_url($req->url(), PHP_URL_PATH) !== '/api/v1/tickets') {
                return false;
            }
            $q = json_decode($req->data()['query'] ?? '{}', true);

            return ($q['include'][0]['where']['serviceId'] ?? null) === self::CONEXAO
                && $q['where']['createdAt']['$gte'] === '2026-12-10T03:00:00.000Z'
                && $q['where']['createdAt']['$lt'] === '2026-12-15T03:00:00.000Z';
        });
    }

    public function test_meta_batida_quando_a_media_fica_ate_15_minutos(): void
    {
        $this->fakeDigisac([
            $this->ticket('a', 'c1', '2026-12-14T12:00:00.000Z', [['transferred', '2026-12-14T12:10:00.000Z', self::CAROL, self::CAROL]]),
            $this->ticket('b', 'c2', '2026-12-14T13:00:00.000Z', [['transferred', '2026-12-14T13:20:00.000Z', self::CAROL, self::BRUNO]]),
        ]);

        $carol = collect($this->servico()->montar(CarbonImmutable::parse('2026-12-14', 'America/Sao_Paulo'))['pessoas'])->firstWhere('digisac_id', self::CAROL);

        $this->assertSame(15 * 60, $carol['media_seg']);
        $this->assertTrue($carol['meta_batida'], '10 e 20 min: média de 15, dentro da meta');
        $this->assertSame(1, $carol['dentro_meta']);
    }

    public function test_dia_anterior_nao_mostra_quem_espera_e_fica_em_cache(): void
    {
        $this->fakeDigisac();
        $sexta = CarbonImmutable::parse('2026-12-11', 'America/Sao_Paulo');

        $w = $this->servico()->montar($sexta);
        $this->servico()->montar($sexta);

        $this->assertFalse($w['hoje']);
        $this->assertSame([], $w['esperando']);
        $this->assertSame(['t9'], array_column($w['conversas'], 'ticket'), 'só o atendido na sexta');
        Http::assertSentCount(3); // tickets, usuários e departamentos uma vez só: a segunda leitura vem do cache
    }

    // ─── Tela ───────────────────────────────────────────────────────────────

    public function test_tela_recebe_a_fila_depois_da_pagina(): void
    {
        $this->fakeDigisac();

        $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->get(route('mlb.polos-painel.relatorio-diario'))
            ->assertOk()
            ->assertInertia(fn (Assert $p) => $p
                ->component('Polos/RelatorioDiario')
                ->missing('whatsapp')
                ->loadDeferredProps(fn (Assert $r) => $r
                    ->where('whatsapp.disponivel', true)
                    ->where('whatsapp.resumo.sellers', 4)
                    ->where('whatsapp.meta_min', 15)));
    }

    public function test_falha_da_digisac_nao_derruba_o_relatorio(): void
    {
        $foraDoAr = true;
        $this->fakeDigisac(null, $foraDoAr);

        $w = $this->servico()->montar(CarbonImmutable::parse('2026-12-14', 'America/Sao_Paulo'));
        $this->assertFalse($w['disponivel']);
        $this->assertNotEmpty($w['erro']);

        // A falha não fica em cache: na próxima leitura, se a Digisac voltou, aparece.
        $foraDoAr = false;
        $this->assertTrue($this->servico()->montar(CarbonImmutable::parse('2026-12-14', 'America/Sao_Paulo'))['disponivel']);
    }
}
