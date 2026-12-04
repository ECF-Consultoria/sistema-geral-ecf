<?php

namespace App\Console\Commands;

use App\Models\PoloAnunciosAtivos;
use App\Services\MercadoLivreService;
use App\Services\Polos\DecolaMercadoLivre;
use App\Support\CustId;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Lê no Mercado Livre quantos anúncios ATIVOS cada empresa dos polos tem (TKT-0044), com o
 * token OAuth da própria empresa: `GET /users/{cust}/items/search?status=active&limit=1`, o
 * total vem em `paging.total`. Alimenta o motivo "Seller com poucos produtos" do Modo TV.
 *
 * Mesmo universo e mesma trava do Decola automático (DecolaMercadoLivre): só empresas POLOS
 * com conta conectada e token da MESMA conta do Cust ID cadastrado. Sem `--apply` só mostra.
 *
 *   php artisan polos:anuncios-ativos            → só mostra
 *   php artisan polos:anuncios-ativos --apply    → grava
 */
class AtualizarAnunciosAtivosPolos extends Command
{
    protected $signature = 'polos:anuncios-ativos
        {--apply : Grava de fato (padrão é só mostrar o que o Mercado Livre respondeu)}';

    protected $description = 'Lê no Mercado Livre o total de anúncios ativos de cada empresa dos polos com conta conectada.';

    public function handle(MercadoLivreService $ml, DecolaMercadoLivre $decola): int
    {
        $apply    = (bool) $this->option('apply');
        $inicio   = now();
        $empresas = DecolaMercadoLivre::empresas();

        $lidas = 0;
        $semResposta = [];
        $contaDiferente = [];

        foreach ($empresas as $empresa) {
            $rotulo = "#{$empresa->id} {$empresa->nome}";

            if (! $decola->contaConfere($empresa)) {
                $contaDiferente[] = $rotulo;
                continue;
            }

            $cust = CustId::normaliza((string) $empresa->cust_id);
            try {
                $r = $ml->get($empresa, "/users/{$cust}/items/search", ['status' => 'active', 'limit' => 1]);
            } catch (\Throwable $e) {
                Log::warning("[Polos anúncios ativos] {$rotulo}: o ML não respondeu — {$e->getMessage()}");
                $semResposta[] = $rotulo;
                continue;
            }

            $total = $r['paging']['total'] ?? null;
            if (! is_numeric($total)) {
                $semResposta[] = $rotulo;
                continue;
            }

            $lidas++;
            if (! $apply) {
                $this->line("  {$rotulo} — {$total} ativos");
                continue;
            }

            PoloAnunciosAtivos::updateOrCreate(['mlb_empresa_id' => $empresa->id], [
                'ativos'        => (int) $total,
                'verificado_em' => now(),
            ]);
        }

        $agora = now()->format('Y-m-d H:i');
        $this->line("[{$agora}] polos:anuncios-ativos" . ($apply ? '' : ' (só leitura)') . " — {$empresas->count()} empresas com conta conectada; {$lidas} lidas.");
        if ($apply) {
            $this->line('  Leituras gravadas: ' . PoloAnunciosAtivos::where('verificado_em', '>=', $inicio)->count() . '.');
        }
        if ($semResposta) {
            $this->line('  Sem resposta do ML: ' . implode(', ', $semResposta));
        }
        if ($contaDiferente) {
            $this->line('  Puladas, a conta conectada não é a do Cust ID cadastrado: ' . implode(', ', $contaDiferente));
        }

        return self::SUCCESS;
    }
}
