<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\PolosAgendaCp;
use App\Models\PolosConferenciaCp;
use App\Models\User;
use App\Services\Polos\ConferenciaCpPolos;
use App\Services\Polos\FilaRevisaoPolos;
use App\Services\Polos\RelatorioDiarioPolos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Activitylog\Models\Activity;
use Tests\TestCase;

/**
 * TKT-0056 (DEV-101), fatia 2 — Conferência de CP dos Polos: agenda semanal por carteira.
 *
 * O que os testes protegem:
 *   - a gestão define quem confere cada carteira e as empresas sem dia já entram na agenda;
 *   - a lista do dia: dia de hoje, atrasadas (contando do primeiro dia perdido) e conferidas;
 *   - empresa que ganha dia depois não fica atrasada pelo dia que já passou;
 *   - "está em CP" sobe a ficha para "Sim" e registra; nunca rebaixa; desfazer não mexe na ficha;
 *   - só quem confere a carteira (ou admin) registra; só a gestão muda quem confere;
 *   - o Relatório diário conta a conferência a partir do dia em que a carteira ganhou quem confere.
 *
 * Calendário: segunda 07/12/2026 a gestão define quem confere; as empresas, em ordem de nome,
 * caem uma por dia (A seg, B ter, C qua, D qui, E sex; F seg, G ter).
 *
 * @group polos
 */
class ConferenciaCpTest extends TestCase
{
    use RefreshDatabase;

    private User $elvis;
    private User $jhonatan;
    private User $benedita;
    private User $carol;
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->em('2026-12-07 09:00:00');

        config(['services.ecf.base' => 'https://files.ecfconsultoria.com.br/api/v1', 'services.ecf.key' => 'test-key']);
        Cache::flush();
        Http::fake(['*' => Http::response(['data' => [], 'total' => 0], 200)]);
        Notification::fake();
        $this->withoutVite();

        $this->elvis    = $this->userCom('Elvis', ['mlb.faturamento_polos']);
        $this->jhonatan = $this->userCom('Jhonatan', ['mlb.faturamento_polos']);
        $this->benedita = $this->userCom('Benedita', ['mlb.faturamento_polos']);
        $this->carol    = $this->userCom('Carol', ['mlb.faturamento_polos']);
        $this->admin    = User::factory()->create(['role' => 'admin', 'name' => 'Gestão']);
    }

    // ─── Apoio ──────────────────────────────────────────────────────────────

    private function userCom(string $nome, array $chaves): User
    {
        $slug    = 'setor-' . Str::random(6);
        $setorId = DB::table('setores')->insertGetId([
            'nome' => 'Setor ' . $slug, 'slug' => $slug, 'active' => true, 'is_system' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($chaves as $k) {
            DB::table('setor_permissoes')->insert(['setor_id' => $setorId, 'permission_key' => $k, 'created_at' => now(), 'updated_at' => now()]);
        }
        $user = User::factory()->create(['role' => 'consultor', 'name' => $nome, 'active' => true]);
        DB::table('user_setores')->insert([
            'user_id' => $user->id, 'setor_id' => $setorId, 'cargo_id' => null, 'is_principal' => true,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user->fresh();
    }

    private function empresa(string $nome, User $resp, string $central = 'Não'): MlbEmpresa
    {
        $e = MlbEmpresa::create([
            'nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M2',
            'cust_id' => (string) random_int(100000000, 999999999), 'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);
        MlbImplementacao::create(['empresa_id' => $e->id, 'token' => 'tok-' . Str::random(12), 'responsavel_id' => $resp->id, 'central_promocao' => $central]);

        return $e->fresh();
    }

    private function em(string $quando): void
    {
        $this->travelTo(Carbon::parse($quando, 'America/Sao_Paulo'));
    }

    private function cp(): ConferenciaCpPolos
    {
        return app(ConferenciaCpPolos::class);
    }

    /** As 7 empresas e quem confere, definido na segunda 07/12 pela gestão. */
    private function cenario(): array
    {
        $e = [
            'A' => $this->empresa('A Moveis', $this->elvis),
            'B' => $this->empresa('B Moveis', $this->elvis),
            'C' => $this->empresa('C Moveis', $this->elvis),
            'D' => $this->empresa('D Moveis', $this->elvis),
            'E' => $this->empresa('E Moveis', $this->elvis),
            'F' => $this->empresa('F Decor', $this->jhonatan),
            'G' => $this->empresa('G Decor', $this->jhonatan),
        ];

        $this->em('2026-12-07 08:30:00');
        $this->cp()->salvarConferentes([$this->elvis->id => $this->benedita->id, $this->jhonatan->id => $this->carol->id], $this->admin, now());

        return $e;
    }

    private function porNome(array $cards): array
    {
        return collect($cards)->keyBy('nome')->all();
    }

    // ─── Quem confere e agenda ──────────────────────────────────────────────

    public function test_a_gestao_define_quem_confere_e_as_empresas_ja_ganham_dia(): void
    {
        $e = $this->cenario();

        $atrib = ConferenciaCpPolos::atribuicoes();
        $this->assertSame(['conferente' => $this->benedita->id, 'desde' => '2026-12-07'], $atrib[$this->elvis->id]);
        $this->assertSame($this->carol->id, $atrib[$this->jhonatan->id]['conferente']);

        // Em ordem de nome, uma por dia: A seg … E sex; F seg, G ter.
        $dias = PolosAgendaCp::pluck('dia_semana', 'mlb_empresa_id');
        $this->assertSame([0, 1, 2, 3, 4], array_map(fn ($k) => $dias[$e[$k]->id], ['A', 'B', 'C', 'D', 'E']));
        $this->assertSame([0, 1], [$dias[$e['F']->id], $dias[$e['G']->id]]);

        // Salvar de novo a mesma coisa não muda nada nem reinicia a data.
        $this->em('2026-12-10 10:00:00');
        $r = $this->cp()->salvarConferentes([$this->elvis->id => $this->benedita->id], $this->admin, now());
        $this->assertSame(['alteradas' => 0, 'distribuidas' => 0], $r);
        $this->assertSame('2026-12-07', ConferenciaCpPolos::atribuicoes()[$this->elvis->id]['desde']);

        $this->assertSame(['Benedita', 'Carol'], array_column($this->cp()->conferentes(), 'nome'));
    }

    // ─── A lista do dia ─────────────────────────────────────────────────────

    public function test_a_lista_do_dia_tem_o_dia_de_hoje_e_as_atrasadas(): void
    {
        $e = $this->cenario();
        $this->em('2026-12-09 09:00:00'); // quarta

        $cp = $this->cp()->montar($this->benedita->id, now());
        $p  = $this->porNome($cp['pendentes']);

        $this->assertSame(['A Moveis', 'B Moveis', 'C Moveis'], array_column($cp['pendentes'], 'nome'));
        $this->assertSame([FilaRevisaoPolos::SITUACAO_ATRASADA, 2], [$p['A Moveis']['situacao'], $p['A Moveis']['dias_atraso']]);
        $this->assertSame([FilaRevisaoPolos::SITUACAO_ATRASADA, 1], [$p['B Moveis']['situacao'], $p['B Moveis']['dias_atraso']]);
        $this->assertSame(FilaRevisaoPolos::SITUACAO_AGENDA, $p['C Moveis']['situacao']);
        $this->assertSame(['10/12', '11/12'], array_column($cp['em_dia'], 'proxima'));
        $this->assertSame(3, $cp['resumo']['total_dia']);
        $this->assertSame(5, $cp['resumo']['carteira']);

        // Conferida hoje sai da lista; a próxima é a quarta seguinte.
        $this->em('2026-12-09 10:20:00');
        $this->cp()->registrar($e['C'], $this->benedita, true, 'Entrou em 3 campanhas', now());
        $cp = $this->cp()->montar($this->benedita->id, now());
        $this->assertSame(['A Moveis', 'B Moveis'], array_column($cp['pendentes'], 'nome'));
        $this->assertSame('10:20', $cp['feitas'][0]['conferencia']['hora']);
        $this->assertSame('16/12', $cp['feitas'][0]['conferencia']['proxima']);
        $this->assertSame([1, 3], [$cp['resumo']['feitas'], $cp['resumo']['total_dia']]);

        // Na semana seguinte, a C só volta na quarta: na terça ela está em dia.
        $this->em('2026-12-15 09:00:00');
        $cp = $this->cp()->montar($this->benedita->id, now());
        $this->assertNotContains('C Moveis', array_column($cp['pendentes'], 'nome'));
        // A, que nunca foi conferida, conta desde a primeira segunda perdida (07/12).
        $this->assertSame(8, $this->porNome($cp['pendentes'])['A Moveis']['dias_atraso']);
    }

    public function test_empresa_que_ganha_dia_depois_nao_atrasa_pelo_dia_que_ja_passou(): void
    {
        $e = $this->cenario();

        // Quarta: a E (sexta) passa para segunda. A segunda desta semana já passou.
        $this->em('2026-12-09 11:00:00');
        $this->cp()->salvarAgenda($this->benedita->id, [$e['E']->id => 0], $this->benedita);
        $cp = $this->cp()->montar($this->benedita->id, now());
        $this->assertNotContains('E Moveis', array_column($cp['pendentes'], 'nome'));
        $this->assertSame('14/12', $this->porNome($cp['em_dia'])['E Moveis']['proxima']);

        // Segunda 14: dia dela. Terça 15 sem conferência: 1 dia de atraso.
        $this->em('2026-12-14 09:00:00');
        $this->assertSame(FilaRevisaoPolos::SITUACAO_AGENDA, $this->porNome($this->cp()->montar($this->benedita->id, now())['pendentes'])['E Moveis']['situacao']);
        $this->em('2026-12-15 09:00:00');
        $this->assertSame(1, $this->porNome($this->cp()->montar($this->benedita->id, now())['pendentes'])['E Moveis']['dias_atraso']);
    }

    public function test_situacao_conta_do_primeiro_dia_perdido(): void
    {
        $cp   = $this->cp();
        $hoje = Carbon::parse('2026-12-15'); // terça

        // Quinta, agenda desde 01/12, nunca conferida: a primeira quinta perdida é 03/12.
        $this->assertSame(['situacao' => 'atrasada', 'dias_atraso' => 12], $cp->situacao(3, $hoje, null, '2026-12-01'));
        // Conferida na quinta 10/12: em dia até a quinta 17.
        $this->assertNull($cp->situacao(3, $hoje, '2026-12-10', '2026-12-01'));
        // Conferida 03/12: perdeu a quinta 10/12.
        $this->assertSame(5, $cp->situacao(3, $hoje, '2026-12-03', '2026-12-01')['dias_atraso']);
        // Sem dia: aparece todo dia; fim de semana não tem conferência.
        $this->assertSame('sem_agenda', $cp->situacao(null, $hoje)['situacao']);
        $this->assertNull($cp->situacao(0, Carbon::parse('2026-12-13')));
    }

    // ─── Ficha ──────────────────────────────────────────────────────────────

    public function test_esta_em_cp_sobe_a_ficha_para_sim_e_nunca_rebaixa(): void
    {
        $e = $this->cenario();
        $this->em('2026-12-09 10:00:00');

        $conf = $this->cp()->registrar($e['C'], $this->benedita, true, null, now());
        $this->assertTrue($conf->ficha_atualizada);
        $this->assertSame('Sim', MlbImplementacao::where('empresa_id', $e['C']->id)->value('central_promocao'));
        $log = Activity::where('log_name', 'implementacao')->latest('id')->first();
        $this->assertSame('conferencia_cp', $log->properties['origem']);
        $this->assertSame(['anterior' => 'Não', 'novo' => 'Sim'], $log->properties['mudancas']['central_promocao']);
        $this->assertSame($this->benedita->id, (int) $log->causer_id);

        // Corrigir no mesmo dia para "não está": a ficha continua "Sim" e a marca de que mudou fica.
        $conf = $this->cp()->registrar($e['C'], $this->benedita, false, 'Saiu da campanha', now());
        $this->assertSame(1, PolosConferenciaCp::where('mlb_empresa_id', $e['C']->id)->count());
        $this->assertFalse($conf->em_cp);
        $this->assertTrue($conf->ficha_atualizada);
        $this->assertSame('Sim', MlbImplementacao::where('empresa_id', $e['C']->id)->value('central_promocao'));

        // "Não está" numa ficha "Não" não mexe na ficha.
        $conf = $this->cp()->registrar($e['B'], $this->benedita, false, null, now());
        $this->assertFalse($conf->ficha_atualizada);
        $this->assertSame('Não', MlbImplementacao::where('empresa_id', $e['B']->id)->value('central_promocao'));

        // Desfazer apaga a conferência do dia e deixa a ficha como está.
        $this->assertTrue($this->cp()->desfazer($e['C'], $this->benedita, now()));
        $this->assertSame(0, PolosConferenciaCp::where('mlb_empresa_id', $e['C']->id)->count());
        $this->assertSame('Sim', MlbImplementacao::where('empresa_id', $e['C']->id)->value('central_promocao'));
    }

    // ─── Acesso ─────────────────────────────────────────────────────────────

    public function test_so_quem_confere_a_carteira_registra_e_so_a_gestao_define_quem_confere(): void
    {
        $e = $this->cenario();
        $this->em('2026-12-09 10:00:00');
        $registrar = fn (User $u, MlbEmpresa $emp) => $this->actingAs($u)
            ->post(route('mlb.polos-painel.conferencia-cp.registrar'), ['empresa_id' => $emp->id, 'em_cp' => true]);

        $registrar($this->benedita, $e['C'])->assertRedirect();
        $this->assertSame(1, PolosConferenciaCp::count());
        $registrar($this->carol, $e['C'])->assertForbidden();
        $registrar($this->elvis, $e['C'])->assertForbidden();
        $registrar($this->carol, $e['F'])->assertRedirect();

        // Agenda: só a própria (ou admin).
        $this->actingAs($this->carol)->post(route('mlb.polos-painel.conferencia-cp.agenda'), ['conferente_id' => $this->benedita->id, 'dias' => []])->assertForbidden();

        // Quem confere: só a gestão.
        $this->actingAs($this->benedita)->post(route('mlb.polos-painel.conferencia-cp.conferentes'), ['conferentes' => [$this->elvis->id => $this->benedita->id]])->assertForbidden();
        $this->actingAs($this->admin)->post(route('mlb.polos-painel.conferencia-cp.conferentes'), ['conferentes' => [$this->jhonatan->id => null]])->assertRedirect();
        $this->assertArrayNotHasKey($this->jhonatan->id, ConferenciaCpPolos::atribuicoes());

        // Sem a permissão da Fila, não abre.
        $outro = $this->userCom('Outro', ['mlb.analista_conta']);
        $this->actingAs($outro)->get(route('mlb.polos-painel.conferencia-cp'))->assertForbidden();
    }

    public function test_a_tela_mostra_a_lista_de_quem_confere(): void
    {
        $this->cenario();
        $this->em('2026-12-09 09:00:00');

        $this->actingAs($this->benedita)->get(route('mlb.polos-painel.conferencia-cp'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Polos/ConferenciaCp')
                ->where('conferenteId', $this->benedita->id)
                ->where('podeTrocar', false)
                ->where('configuracao', null)
                ->where('cp.resumo.total_dia', 3)
                ->has('agenda', 5)
                ->has('conferentes', 1));

        // Admin troca de conferente e vê o quadro de quem confere.
        $this->actingAs($this->admin)->get(route('mlb.polos-painel.conferencia-cp', ['conferente' => $this->carol->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->where('conferenteId', $this->carol->id)
                ->where('cp.resumo.carteira', 2)
                ->has('configuracao.carteiras', 2)
                ->has('conferentes', 2));
    }

    // ─── Relatório diário ───────────────────────────────────────────────────

    public function test_o_relatorio_diario_conta_a_conferencia(): void
    {
        $e = $this->cenario();
        $this->em('2026-12-09 10:20:00');
        $this->cp()->registrar($e['C'], $this->benedita, true, 'Entrou em 3 campanhas', now());
        $this->em('2026-12-09 17:00:00');

        $relatorio = fn (string $dia) => app(RelatorioDiarioPolos::class)->montar(Carbon::parse($dia, 'America/Sao_Paulo'), now());
        $linha     = fn (array $r, User $u) => collect($r['pessoas'])->first(fn ($p) => $p['fonte'] === RelatorioDiarioPolos::FONTE_CP && $p['id'] === $u->id);

        $r = $relatorio('2026-12-09');
        $benedita = $linha($r, $this->benedita);
        $this->assertSame([3, 1, 2], [$benedita['previstas'], $benedita['feitas'], $benedita['para_tras']]);
        $this->assertSame('Conferência de CP · carteira de Elvis', $benedita['descricao']);
        $this->assertSame(5, $benedita['carteira']);
        $carol = $linha($r, $this->carol);
        $this->assertSame([2, 0, 2], [$carol['previstas'], $carol['feitas'], $carol['para_tras']]);

        $atrasos = collect($r['atrasos'])->where('fonte', RelatorioDiarioPolos::FONTE_CP)->keyBy(fn ($a) => $a['empresa']['nome']);
        $this->assertSame([2, '07/12', 'Conferência de CP'], [$atrasos['A Moveis']['dias'], $atrasos['A Moveis']['previsto_para'], $atrasos['A Moveis']['previsto']]);
        $this->assertSame(1, $atrasos['B Moveis']['dias']);

        $feito = $benedita['feito'][0];
        $this->assertSame(['cp', '10:20', 'C Moveis'], [$feito['tipo'], $feito['hora'], $feito['empresa']['nome']]);
        $this->assertSame('Conferiu: está na Central de Promoções (a ficha passou para "Sim"). Entrou em 3 campanhas', $feito['texto']);

        // No dia em que ganhou quem confere, a da segunda era do dia (venceu no dia).
        $seg = $linha($relatorio('2026-12-07'), $this->benedita);
        $this->assertSame([1, 0, 1], [$seg['previstas'], $seg['feitas'], $seg['para_tras']]);

        // Antes disso não há o que cobrar.
        $this->assertNull($linha($relatorio('2026-12-04'), $this->benedita));
    }
}
