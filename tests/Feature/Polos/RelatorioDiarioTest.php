<?php

namespace Tests\Feature\Polos;

use App\Models\MlbEmpresa;
use App\Models\MlbImplementacao;
use App\Models\PolosAgendaRevisao;
use App\Models\PolosPendenciaConta;
use App\Models\PolosRevisao;
use App\Models\Ppa;
use App\Models\PpaTask;
use App\Models\User;
use App\Services\Polos\FilaRevisaoPolos;
use App\Services\Polos\PendenciasContaPolos;
use App\Services\Polos\RelatorioDiarioPolos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * TKT-0056 (DEV-101) — Relatório diário dos Polos: previsto x feito por pessoa e atrasos.
 *
 * O que os testes protegem:
 *   - para hoje, a linha de cada analista bate com a "Minha fila de hoje" dele (feitas e total);
 *   - a linha do Analista de Conta = lista do dia + concluídas no dia;
 *   - um dia anterior é refeito: a revisão do dia conta naquele dia, e a pendência replanejada
 *     ou concluída depois aparece como estava no fim daquele dia;
 *   - "Ficaram para trás" leva o atraso em dias (0 = venceu no dia) e a soma bate com a aba;
 *   - o que foi feito vai para a linha certa (pendência na linha do Analista de Conta);
 *   - só a gestão abre a tela.
 *
 * Calendário: ciclo começa na segunda 26/10/2026 (Seg A). Hoje = quarta 28/10 (Qua A, dia 2).
 *
 * @group polos
 */
class RelatorioDiarioTest extends TestCase
{
    use RefreshDatabase;

    private User $elvis;
    private User $jhonatan;
    private User $bruno;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-10-26 09:00:00', 'America/Sao_Paulo'));

        config(['services.ecf.base' => 'https://files.ecfconsultoria.com.br/api/v1', 'services.ecf.key' => 'test-key']);
        Cache::flush();
        Http::fake(['*' => Http::response(['data' => [], 'total' => 0], 200)]);
        Notification::fake();
        $this->withoutVite();

        $this->elvis    = $this->userCom('Elvis', ['mlb.faturamento_polos']);
        $this->jhonatan = $this->userCom('Jhonatan', ['mlb.faturamento_polos']);
        $this->bruno    = $this->userCom('Bruno', ['mlb.analista_conta']);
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
        $user = User::factory()->create(['role' => 'consultor', 'name' => $nome]);
        DB::table('user_setores')->insert([
            'user_id' => $user->id, 'setor_id' => $setorId, 'cargo_id' => null, 'is_principal' => true,
            'assigned_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        return $user->fresh();
    }

    private function empresa(string $nome, User $resp, ?int $dia): MlbEmpresa
    {
        $e = MlbEmpresa::create([
            'nome' => $nome, 'tipo' => 'POLO', 'projeto' => 'POLOS', 'fase' => 'M2',
            'cust_id' => (string) random_int(100000000, 999999999), 'polo' => 'Arapongas', 'estagio' => 'Não Listado',
        ]);
        MlbImplementacao::create(['empresa_id' => $e->id, 'token' => 'tok-' . Str::random(12), 'responsavel_id' => $resp->id, 'places' => 'Ativo']);
        if ($dia !== null) {
            PolosAgendaRevisao::create(['mlb_empresa_id' => $e->id, 'dia_ciclo' => $dia]);
        }

        return $e->fresh();
    }

    private function em(string $quando): void
    {
        $this->travelTo(Carbon::parse($quando, 'America/Sao_Paulo'));
    }

    private function relatorio(string $dia): array
    {
        return app(RelatorioDiarioPolos::class)->montar(Carbon::parse($dia, 'America/Sao_Paulo'), now());
    }

    private function linha(array $r, string $fonte, ?User $u): array
    {
        $linha = collect($r['pessoas'])->first(fn ($p) => $p['fonte'] === $fonte && $p['id'] === $u?->id);
        $this->assertNotNull($linha, "Sem a linha {$fonte} de " . ($u?->name ?? 'sem responsável'));

        return $linha;
    }

    /**
     * O cenário inteiro, montado em ordem cronológica de 26 a 28/10.
     *
     * Fila (Elvis): Seg A sem revisão (atrasa); três da Qua A — uma sem revisão, uma revisada
     * com comentário, uma sem comentário. Fila (Jhonatan): uma da Ter A, revisada na terça.
     * Analista de Conta: P1 planejada para 27 e replanejada (em 28) para 30; P2 planejada para
     * 26 e concluída em 28; P3 sem responsável e sem dia, prazo 27.
     *
     * @return array<string, mixed>
     */
    private function cenario(): array
    {
        $fila       = app(FilaRevisaoPolos::class);
        $pendencias = app(PendenciasContaPolos::class);

        $segA  = $this->empresa('Seg A Ltda', $this->elvis, 0);
        $quaA1 = $this->empresa('Qua Um', $this->elvis, 2);
        $quaA2 = $this->empresa('Qua Dois', $this->elvis, 2);
        $quaA3 = $this->empresa('Qua Tres', $this->elvis, 2);
        $terA  = $this->empresa('Ter A Moveis', $this->jhonatan, 1);

        // Segunda 26: pendências encaminhadas e planejadas.
        $p1 = $pendencias->abrir($segA, $this->elvis, ['tipo' => 'publicacao', 'descricao' => 'Publicar 3 MLBs', 'prioridade' => 'alta', 'prazo' => '2026-11-10']);
        $p2 = $pendencias->abrir($quaA1, $this->elvis, ['tipo' => 'ajuste', 'descricao' => 'Ajustar ficha', 'prioridade' => 'media', 'prazo' => '2026-11-10']);
        $p3 = $pendencias->abrir($terA, $this->jhonatan, ['tipo' => 'central_promocao', 'descricao' => 'Entrar na CP', 'prioridade' => 'media', 'prazo' => '2026-10-27']);
        $pendencias->planejar([$p1->id], '2026-10-27', $this->bruno);
        $pendencias->planejar([$p2->id], '2026-10-26', $this->bruno);

        // Terça 27: Jhonatan revisa a dele.
        $this->em('2026-10-27 11:15:00');
        $fila->marcar($terA, $this->jhonatan, 'Campanha ajustada', now());

        // Quarta 28 (hoje): revisões, conclusão, replanejamento, chamado novo e PPA.
        $this->em('2026-10-28 09:40:00');
        $fila->marcar($quaA2, $this->elvis, 'Alinhamento quinzenal feito', now());
        $this->em('2026-10-28 10:05:00');
        $fila->marcar($quaA3, $this->elvis, null, now());
        $pendencias->concluir($p2->fresh(), $this->bruno, 'Ficha ajustada', 'MLB123');
        $pendencias->planejar([$p1->id], '2026-10-30', $this->bruno);
        $this->em('2026-10-28 10:30:00');
        $pendencias->abrir($quaA1, $this->elvis, ['tipo' => 'outro', 'descricao' => 'Ver fotos', 'prioridade' => 'baixa', 'prazo' => '2026-11-15']);

        $this->actingAs($this->elvis);
        $plano = Ppa::create(['escopo' => Ppa::ESCOPO_POLOS, 'mlb_empresa_id' => $quaA1->id, 'mentor_id' => $this->elvis->id,
            'title' => 'Plano de ADS', 'status' => 'draft']);
        PpaTask::create(['ppa_id' => $plano->id, 'title' => 'Fotos de ambiente', 'status' => 'todo', 'order' => 0]);
        PpaTask::create(['ppa_id' => $plano->id, 'title' => 'Ficha técnica', 'status' => 'todo', 'order' => 1]);

        $this->em('2026-10-28 16:00:00');

        return compact('segA', 'quaA1', 'quaA2', 'quaA3', 'terA', 'p1', 'p2', 'p3');
    }

    // ─── Hoje ───────────────────────────────────────────────────────────────

    public function test_hoje_a_linha_do_analista_bate_com_a_fila_dele(): void
    {
        $this->cenario();
        $r = $this->relatorio('2026-10-28');

        $resumoFila = app(FilaRevisaoPolos::class)->montar($this->elvis->id, now())['resumo'];
        $elvis      = $this->linha($r, RelatorioDiarioPolos::FONTE_FILA, $this->elvis);

        $this->assertSame($resumoFila['total_dia'], $elvis['previstas']);
        $this->assertSame($resumoFila['feitas'], $elvis['feitas']);
        $this->assertSame(4, $elvis['previstas']); // Seg A atrasada + as três da Qua A
        $this->assertSame(2, $elvis['feitas']);
        $this->assertSame(2, $elvis['para_tras']);
        $this->assertSame(1, $elvis['sem_comentario']);

        // Jhonatan revisou a dele ontem: hoje não tem nada previsto.
        $jhonatan = $this->linha($r, RelatorioDiarioPolos::FONTE_FILA, $this->jhonatan);
        $this->assertSame([0, 0, 0], [$jhonatan['previstas'], $jhonatan['feitas'], $jhonatan['para_tras']]);
    }

    public function test_hoje_o_analista_de_conta_tem_a_lista_do_dia_e_as_concluidas(): void
    {
        $c = $this->cenario();
        $r = $this->relatorio('2026-10-28');

        // P2 concluída hoje = feita; P1 foi replanejada para 30 = fora do dia.
        $bruno = $this->linha($r, RelatorioDiarioPolos::FONTE_ANALISTA_CONTA, $this->bruno);
        $this->assertSame([1, 1, 0], [$bruno['previstas'], $bruno['feitas'], $bruno['para_tras']]);

        // P3: sem dia planejado, prazo de ontem, ninguém pegou → "Sem responsável", 1 dia.
        $sem = $this->linha($r, RelatorioDiarioPolos::FONTE_ANALISTA_CONTA, null);
        $this->assertSame([1, 0, 1], [$sem['previstas'], $sem['feitas'], $sem['para_tras']]);
        $atrasoP3 = collect($r['atrasos'])->firstWhere('pendencia_id', $c['p3']->id);
        $this->assertSame('Central de Promoção', $atrasoP3['previsto']);
        $this->assertSame('27/10', $atrasoP3['previsto_para']);
        $this->assertSame(1, $atrasoP3['dias']);

        // A fila do Analista de Conta conta o mesmo: para hoje + concluídas hoje.
        $resumoConta = app(PendenciasContaPolos::class)->fila(now())['resumo'];
        $this->assertSame($resumoConta['para_hoje'] + $resumoConta['concluidas_hoje'], $bruno['previstas'] + $sem['previstas']);
    }

    public function test_atrasos_levam_os_dias_e_somam_o_numero_do_topo(): void
    {
        $c = $this->cenario();
        $r = $this->relatorio('2026-10-28');

        $porEmpresa = collect($r['atrasos'])->keyBy(fn ($a) => $a['empresa']['nome']);
        // Seg A: o dia dela era segunda (26) = 2 dias; Qua Um vence hoje = 0 (amarelo).
        $this->assertSame(2, $porEmpresa['Seg A Ltda']['dias']);
        $this->assertSame('26/10', $porEmpresa['Seg A Ltda']['previsto_para']);
        $this->assertSame('Revisão quinzenal', $porEmpresa['Seg A Ltda']['previsto']);
        $this->assertSame(0, $porEmpresa['Qua Um']['dias']);
        $this->assertArrayNotHasKey('Qua Dois', $porEmpresa->all());

        // Mais atrasada primeiro; o número do topo é o tamanho da aba e a soma das linhas.
        $this->assertSame('Seg A Ltda', $r['atrasos'][0]['empresa']['nome']);
        $this->assertSame(count($r['atrasos']), $r['resumo']['para_tras']);
        $this->assertSame(array_sum(array_column($r['pessoas'], 'para_tras')), $r['resumo']['para_tras']);
        $this->assertSame(6, $r['resumo']['previstas']);
        $this->assertSame(3, $r['resumo']['feitas']);
        $this->assertSame(50, $r['resumo']['pct']);
    }

    // ─── Dia anterior ───────────────────────────────────────────────────────

    public function test_ontem_e_refeito_como_estava_no_fim_do_dia(): void
    {
        $c = $this->cenario();
        $r = $this->relatorio('2026-10-27');

        // Jhonatan: a da Ter A estava prevista e foi feita na terça.
        $jhonatan = $this->linha($r, RelatorioDiarioPolos::FONTE_FILA, $this->jhonatan);
        $this->assertSame([1, 1, 0], [$jhonatan['previstas'], $jhonatan['feitas'], $jhonatan['para_tras']]);
        $this->assertSame('Campanha ajustada', $jhonatan['feito'][0]['texto']);

        // Elvis: só a Seg A (1 dia de atraso na terça); as da Qua A ainda não tinham chegado.
        $elvis = $this->linha($r, RelatorioDiarioPolos::FONTE_FILA, $this->elvis);
        $this->assertSame([1, 0, 1], [$elvis['previstas'], $elvis['feitas'], $elvis['para_tras']]);

        // Bruno: P1 estava planejada para 27 (o replanejamento é de 28) e P2 para 26, ainda aberta.
        $bruno = $this->linha($r, RelatorioDiarioPolos::FONTE_ANALISTA_CONTA, $this->bruno);
        $this->assertSame([2, 0, 2], [$bruno['previstas'], $bruno['feitas'], $bruno['para_tras']]);
        $atrasos = collect($r['atrasos'])->keyBy('pendencia_id');
        $this->assertSame(0, $atrasos[$c['p1']->id]['dias']);
        $this->assertSame(1, $atrasos[$c['p2']->id]['dias']);
    }

    public function test_fim_de_semana_nao_tem_fila(): void
    {
        $this->cenario();
        $r = $this->relatorio('2026-10-25'); // domingo, antes de tudo

        $this->assertTrue($r['dia']['fim_de_semana']);
        $this->assertSame(0, $r['resumo']['previstas']);
    }

    // ─── O que foi feito ────────────────────────────────────────────────────

    public function test_o_que_foi_feito_vai_para_a_linha_certa(): void
    {
        $this->cenario();
        $r = $this->relatorio('2026-10-28');

        $elvis = collect($this->linha($r, RelatorioDiarioPolos::FONTE_FILA, $this->elvis)['feito']);
        $tipos = $elvis->pluck('tipo')->all();
        $this->assertContains('revisao', $tipos);
        $this->assertContains('chamado', $tipos);
        $this->assertContains('ppa', $tipos);
        $this->assertNotContains('pendencia', $tipos);

        $comComentario = $elvis->first(fn ($f) => $f['tipo'] === 'revisao' && $f['empresa']['nome'] === 'Qua Dois');
        $this->assertSame('Alinhamento quinzenal feito', $comComentario['texto']);
        $this->assertSame('09:40', $comComentario['hora']);
        $this->assertFalse($comComentario['alerta']);
        $semComentario = $elvis->first(fn ($f) => $f['tipo'] === 'revisao' && $f['empresa']['nome'] === 'Qua Tres');
        $this->assertTrue($semComentario['alerta']);

        // As duas tarefas do PPA viram uma linha só, com os títulos.
        $ppa = $elvis->where('tipo', 'ppa')->values();
        $this->assertCount(1, $ppa);
        $this->assertStringContainsString('2 tarefas criadas', $ppa[0]['texto']);
        $this->assertStringContainsString('Fotos de ambiente', $ppa[0]['texto']);
        $this->assertSame('Qua Um', $ppa[0]['empresa']['nome']);

        // A conclusão da pendência está na linha do Analista de Conta do Bruno.
        $bruno = collect($this->linha($r, RelatorioDiarioPolos::FONTE_ANALISTA_CONTA, $this->bruno)['feito']);
        $concluiu = $bruno->firstWhere('tipo', 'pendencia');
        $this->assertStringContainsString('Concluiu: Ajuste de produto/anúncio. Ficha ajustada', $concluiu['texto']);
        $this->assertSame('Qua Um', $concluiu['empresa']['nome']);

        // Mais recente primeiro.
        $this->assertSame($elvis->pluck('em')->sortDesc()->values()->all(), $elvis->pluck('em')->all());
    }

    // ─── Acesso e tela ──────────────────────────────────────────────────────

    public function test_so_a_gestao_abre_a_tela(): void
    {
        $this->cenario();

        $this->actingAs($this->elvis)->get(route('mlb.polos-painel.relatorio-diario'))->assertForbidden();
        $this->actingAs($this->bruno)->get(route('mlb.polos-painel.relatorio-diario'))->assertForbidden();

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->get(route('mlb.polos-painel.relatorio-diario'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('Polos/RelatorioDiario')
                ->where('relatorio.dia.iso', '2026-10-28')
                ->where('relatorio.dia.hoje', true)
                ->where('relatorio.dia.ontem_iso', '2026-10-27')
                ->where('relatorio.dia.ontem_rotulo', 'Ontem')
                ->where('relatorio.resumo.previstas', 6));
    }

    public function test_dia_escolhido_e_limitado_entre_o_primeiro_dia_e_hoje(): void
    {
        $this->cenario();
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->get(route('mlb.polos-painel.relatorio-diario', ['dia' => '2026-10-27']))
            ->assertInertia(fn (Assert $page) => $page->where('relatorio.dia.iso', '2026-10-27')->where('relatorio.dia.hoje', false));
        $this->actingAs($admin)->get(route('mlb.polos-painel.relatorio-diario', ['dia' => '2027-01-10']))
            ->assertInertia(fn (Assert $page) => $page->where('relatorio.dia.iso', '2026-10-28'));
        $this->actingAs($admin)->get(route('mlb.polos-painel.relatorio-diario', ['dia' => '2026-09-01']))
            ->assertInertia(fn (Assert $page) => $page->where('relatorio.dia.iso', RelatorioDiarioPolos::PRIMEIRO_DIA));
        $this->actingAs($admin)->get(route('mlb.polos-painel.relatorio-diario', ['dia' => 'lixo']))
            ->assertInertia(fn (Assert $page) => $page->where('relatorio.dia.iso', '2026-10-28'));
    }

    public function test_na_segunda_o_ontem_e_a_sexta(): void
    {
        $this->em('2026-11-02 09:00:00'); // segunda
        $r = $this->relatorio('2026-11-02');

        $this->assertSame('2026-10-30', $r['dia']['ontem_iso']);
        $this->assertSame('Sexta', $r['dia']['ontem_rotulo']);
    }
}
