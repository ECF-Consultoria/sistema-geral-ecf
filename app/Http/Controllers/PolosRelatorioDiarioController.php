<?php

namespace App\Http\Controllers;

use App\Services\Polos\FilaWhatsappPolos;
use App\Services\Polos\PendenciasContaPolos;
use App\Services\Polos\RelatorioDiarioPolos;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Relatório diário dos Polos (TKT-0056, DEV-101): previsto x feito por pessoa e o que ficou
 * para trás. A regra mora em RelatorioDiarioPolos; aqui só acesso e o dia escolhido.
 *
 * Acesso: a gestão — admin ou líder de setor, o mesmo do Acompanhamento do Analista de Conta
 * (PendenciasContaPolos::podeAcompanhar). A tela mostra o desempenho de cada pessoa da equipe.
 *
 * A fila do WhatsApp dos Polos (TKT-0057) vem da Digisac e chega depois (prop adiada): a página
 * abre sem esperar a API, e uma falha lá não derruba o relatório.
 */
class PolosRelatorioDiarioController extends Controller
{
    private const TZ = 'America/Sao_Paulo';

    public function __construct(private RelatorioDiarioPolos $relatorio, private FilaWhatsappPolos $whatsapp) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user && PendenciasContaPolos::podeAcompanhar($user), 403);

        $hoje = CarbonImmutable::now(self::TZ)->startOfDay();
        $dia  = $hoje;
        $pedido = (string) $request->query('dia', '');
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $pedido)) {
            $escolhido = CarbonImmutable::createFromFormat('!Y-m-d', $pedido, self::TZ);
            // Sem futuro (não há o que conferir) e sem antes da primeira fila (26/10/2026).
            if ($escolhido !== false && $escolhido->format('Y-m-d') === $pedido) {
                $primeiro = CarbonImmutable::createFromFormat('!Y-m-d', RelatorioDiarioPolos::PRIMEIRO_DIA, self::TZ);
                $dia = $escolhido->greaterThan($hoje) ? $hoje : ($escolhido->lessThan($primeiro) ? $primeiro : $escolhido);
            }
        }

        return Inertia::render('Polos/RelatorioDiario', [
            'relatorio' => $this->relatorio->montar($dia, now()),
            'whatsapp'  => Inertia::defer(fn () => $this->whatsapp->montar($dia, now())),
        ]);
    }
}
