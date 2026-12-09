<?php

namespace App\Console\Commands;

use App\Models\MlbImplementacao;
use App\Services\Polos\AutomaticosMlPolos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Central de Promoção, ME1 e Places atualizados pelo Mercado Livre (TKT-0050). Regra em
 * AutomaticosMlPolos. Sem `--apply` não grava nada: mostra o que o ML respondeu e o que
 * mudaria. O agendamento (08:50, routes/console.php) roda com `--apply`.
 *
 *   php artisan polos:automaticos-ml            → só mostra
 *   php artisan polos:automaticos-ml --apply    → grava
 */
class AtualizarAutomaticosMlPolos extends Command
{
    protected $signature = 'polos:automaticos-ml
        {--apply : Grava de fato (padrão é só mostrar o que o Mercado Livre respondeu)}';

    protected $description = 'Marca Central de Promoção, ME1 e Places nas fichas dos polos quando o Mercado Livre confirma.';

    public function handle(AutomaticosMlPolos $automaticos): int
    {
        $apply    = (bool) $this->option('apply');
        $empresas = AutomaticosMlPolos::empresas();

        $lidas = 0;
        $confirmados = ['central_promocao' => 0, 'me1' => 0, 'places' => 0];
        $mudancas = [];
        $semResposta = [];
        $contaDiferente = [];

        foreach ($empresas as $empresa) {
            $rotulo = "#{$empresa->id} {$empresa->nome}";

            if (! $automaticos->contaConfere($empresa)) {
                $contaDiferente[] = $rotulo;
                continue;
            }

            $leitura = $automaticos->ler($empresa);
            if ($leitura['central_promocao'] === null && $leitura['me1'] === null && $leitura['places'] === null) {
                $semResposta[] = $rotulo;
                continue;
            }
            $lidas++;
            foreach ($confirmados as $campo => $_) {
                if ($leitura[$campo] === true) {
                    $confirmados[$campo]++;
                }
            }

            if (! $apply) {
                $ficha = MlbImplementacao::where('empresa_id', $empresa->id)->first(['central_promocao', 'me1', 'places']);
                $txt = fn (?bool $v) => $v === null ? '?' : ($v ? 'sim' : 'não');
                $this->line("  {$rotulo} — Central {$txt($leitura['central_promocao'])} (ficha: " . ($ficha?->central_promocao ?? '—')
                    . "), ME1 {$txt($leitura['me1'])} (ficha: " . ($ficha?->me1 ?? '—')
                    . "), Places {$txt($leitura['places'])} (ficha: " . ($ficha?->places ?? '—') . ')');
                continue;
            }

            try {
                $mudou = $automaticos->gravar($empresa, $leitura);
                if ($mudou) {
                    $mudancas[] = "{$empresa->nome} (" . implode(', ', $mudou) . ')';
                }
            } catch (\Throwable $e) {
                Log::error("[Polos automáticos ML] empresa {$empresa->id} ({$empresa->nome}): falha ao gravar — {$e->getMessage()}");
                $semResposta[] = $rotulo;
            }
        }

        $agora = now()->format('Y-m-d H:i');
        $this->line("[{$agora}] polos:automaticos-ml" . ($apply ? '' : ' (só leitura)') . " — {$empresas->count()} empresas com conta conectada; {$lidas} lidas. "
            . "O ML confirma: Central {$confirmados['central_promocao']}, ME1 {$confirmados['me1']}, Places {$confirmados['places']}.");
        if ($apply) {
            $this->line('  Fichas que mudaram: ' . ($mudancas ? count($mudancas) . ' — ' . implode('; ', $mudancas) : '0') . '.');
        }
        if ($semResposta) {
            $this->line('  Sem resposta do ML (seguem como estavam): ' . implode(', ', $semResposta));
        }
        if ($contaDiferente) {
            $this->line('  Puladas, a conta conectada não é a do Cust ID cadastrado: ' . implode(', ', $contaDiferente));
        }

        return self::SUCCESS;
    }
}
