<?php

namespace App\Http\Controllers;

use App\Models\MlbEmpresa;
use App\Models\User;
use App\Services\Polos\ConferenciaCpPolos;
use App\Services\Polos\PendenciasContaPolos;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Conferência de CP dos Polos (TKT-0056, DEV-101): a lista do dia de quem confere a Central de
 * Promoções, a agenda semanal e, para a gestão, quem confere cada carteira. A regra mora em
 * ConferenciaCpPolos; aqui só acesso, recorte e tela.
 *
 * Acesso: o mesmo da Fila de revisão (admin ou mlb.faturamento_polos). Admin troca o
 * conferente; os demais veem só a própria lista. "Quem confere" é da gestão (admin ou líder),
 * o mesmo gate do Relatório diário.
 */
class PolosConferenciaCpController extends Controller
{
    public function __construct(private ConferenciaCpPolos $cp) {}

    public function index(Request $request): Response
    {
        $user = $this->checkAcesso($request);

        $conferentes  = $this->cp->conferentes();
        $conferenteId = $this->conferenteDaTela($request, $conferentes);
        $gestao       = PendenciasContaPolos::podeAcompanhar($user);

        return Inertia::render('Polos/ConferenciaCp', [
            'conferentes'  => $user->isAdmin() ? $conferentes : array_values(array_filter($conferentes, fn ($c) => $c['id'] === $user->id)),
            'conferenteId' => $conferenteId,
            'podeTrocar'   => $user->isAdmin(),
            'cp'           => $this->cp->montar($conferenteId, now()),
            'agenda'       => $this->cp->linhasDaAgenda($conferenteId),
            'dias'         => ConferenciaCpPolos::DIAS,
            'porDia'       => ConferenciaCpPolos::POR_DIA,
            // Quadro "Quem confere cada carteira": só para a gestão.
            'configuracao' => $gestao ? [
                'carteiras'  => $this->cp->carteiras(),
                'candidatos' => ConferenciaCpPolos::candidatos(),
            ] : null,
        ]);
    }

    public function registrar(Request $request): RedirectResponse
    {
        $user = $this->checkAcesso($request);

        $dados = $request->validate([
            'empresa_id' => ['required', 'integer', 'exists:mlb_empresas,id'],
            'em_cp'      => ['required', 'boolean'],
            'texto'      => ['nullable', 'string', 'max:5000'],
        ]);

        $empresa = MlbEmpresa::with('implementacao:id,empresa_id,responsavel_id')->findOrFail($dados['empresa_id']);
        abort_unless(ConferenciaCpPolos::podeAtuar($user, $empresa), 403, 'Esta empresa não está nas carteiras que você confere.');

        $conf = $this->cp->registrar($empresa, $user, (bool) $dados['em_cp'], $dados['texto'] ?? null, now());

        return back()->with('success', $conf->ficha_atualizada && $conf->em_cp
            ? 'Conferência registrada. A Central de Promoção da ficha passou para "Sim".'
            : 'Conferência registrada.');
    }

    public function desfazer(Request $request, MlbEmpresa $empresa): RedirectResponse
    {
        $user = $this->checkAcesso($request);

        $empresa->loadMissing('implementacao:id,empresa_id,responsavel_id');
        abort_unless(ConferenciaCpPolos::podeAtuar($user, $empresa), 403, 'Esta empresa não está nas carteiras que você confere.');

        $this->cp->desfazer($empresa, $user, now());

        return back()->with('success', 'Conferência do dia desfeita. A ficha continua como está.');
    }

    public function salvarAgenda(Request $request): RedirectResponse
    {
        $user = $this->checkAcesso($request);

        $dados = $request->validate([
            'conferente_id' => ['required', 'integer'],
            'dias'          => ['present', 'array'],
            'dias.*'        => ['nullable', 'integer', 'min:0', 'max:' . (count(ConferenciaCpPolos::DIAS) - 1)],
        ]);

        $conferenteId = (int) $dados['conferente_id'];
        abort_unless($user->isAdmin() || $conferenteId === $user->id, 403, 'Só quem confere ou um admin muda esta agenda.');

        $r = $this->cp->salvarAgenda($conferenteId, $dados['dias'], $user);

        return back()->with('success', $r['alteradas'] > 0
            ? "Agenda salva: {$r['alteradas']} empresa(s) alterada(s)."
            : 'Agenda salva. Nada mudou.');
    }

    public function salvarConferentes(Request $request): RedirectResponse
    {
        $user = $this->checkAcesso($request);
        abort_unless(PendenciasContaPolos::podeAcompanhar($user), 403, 'Só a gestão define quem confere cada carteira.');

        $dados = $request->validate([
            'conferentes'   => ['present', 'array'],
            'conferentes.*' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $r = $this->cp->salvarConferentes($dados['conferentes'], $user, now());

        if ($r['alteradas'] === 0) {
            return back()->with('success', 'Nada mudou.');
        }

        return back()->with('success', "Salvo: {$r['alteradas']} carteira(s) alterada(s)"
            . ($r['distribuidas'] > 0 ? " e {$r['distribuidas']} empresa(s) sem dia colocadas na agenda." : '.'));
    }

    // ═══ Apoio ═══

    /** Mesmo gate da Fila de revisão. */
    private function checkAcesso(Request $request): User
    {
        $user = $request->user();
        abort_unless($user && ConferenciaCpPolos::podeAbrir($user), 403);

        return $user;
    }

    /** Admin escolhe pela query (?conferente=); os demais veem sempre a própria lista. */
    private function conferenteDaTela(Request $request, array $conferentes): int
    {
        $user = $request->user();
        if (! $user->isAdmin()) {
            return $user->id;
        }

        $ids    = array_column($conferentes, 'id');
        $pedido = (int) $request->query('conferente', 0);
        if ($pedido > 0 && in_array($pedido, $ids, true)) {
            return $pedido;
        }

        return in_array($user->id, $ids, true) ? $user->id : ($ids[0] ?? $user->id);
    }
}
