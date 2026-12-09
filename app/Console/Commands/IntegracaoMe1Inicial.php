<?php

namespace App\Console\Commands;

use App\Models\MlbImplementacao;
use Illuminate\Console\Command;

/**
 * Estado inicial da "Integração anúncios ME1" (TKT-0053) para as fichas que já existiam:
 * aplica nas Planilhas de Produtos já preenchidas a mesma regra que roda quando o cliente
 * salva (MlbImplementacao::aplicarIntegracaoMe1). Só mexe em ficha que a regra nunca viu
 * (sem origem); rodar de novo não muda nada.
 *
 *   php artisan onboarding:integracao-me1            → só mostra
 *   php artisan onboarding:integracao-me1 --apply    → grava
 */
class IntegracaoMe1Inicial extends Command
{
    protected $signature = 'onboarding:integracao-me1
        {--apply : Grava de fato (padrão é só mostrar)}';

    protected $description = 'Marca "Configurar" na Integração anúncios ME1 das fichas cuja Planilha de Produtos já tem produto que vai por ME1.';

    public function handle(): int
    {
        $apply  = (bool) $this->option('apply');
        $marcar = 0;

        MlbImplementacao::with('empresa:id,nome')
            ->whereNull('integracao_me1_origem')
            // Por id, não por página: a gravação tira a ficha do whereNull no meio da leitura.
            ->lazyById()
            ->each(function (MlbImplementacao $impl) use ($apply, &$marcar) {
                $produtos = $impl->dados['itens']['planilha_produtos']['produtos'] ?? null;
                if (! is_array($produtos) || $produtos === []) {
                    return;
                }
                $lista = MlbImplementacao::produtosParaMe1($produtos);
                if ($lista === []) {
                    return;
                }
                $marcar++;
                $this->line("  #{$impl->id} {$impl->empresa?->nome} — {$lista[0]['motivo']} em {$lista[0]['nome']}"
                    . (count($lista) > 1 ? ' (+' . (count($lista) - 1) . ')' : '')
                    . " (hoje: " . ($impl->integracao_me1 ?? '—') . ')');
                if ($apply) {
                    $impl->aplicarIntegracaoMe1($produtos);
                }
            });

        $this->line('[' . now()->format('Y-m-d H:i') . '] onboarding:integracao-me1' . ($apply ? '' : ' (só leitura)')
            . " — {$marcar} ficha(s) com produto que vai por ME1" . ($apply ? ' marcadas como "Configurar".' : '.'));

        return self::SUCCESS;
    }
}
