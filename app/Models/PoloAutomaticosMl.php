<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Última leitura do Mercado Livre para as colunas automáticas do Painel Polos (TKT-0050):
 * Central de Promoção, ME1 e Places. Gravada pelo `polos:automaticos-ml` (08:50); regra em
 * App\Services\Polos\AutomaticosMlPolos. null em uma coluna = aquela parte não foi lida.
 */
class PoloAutomaticosMl extends Model
{
    protected $table = 'polos_automaticos_ml';

    protected $fillable = ['mlb_empresa_id', 'central_promocao', 'me1', 'places', 'verificado_em'];

    protected $casts = [
        'central_promocao' => 'boolean',
        'me1'              => 'boolean',
        'places'           => 'boolean',
        'verificado_em'    => 'datetime',
    ];

    /** Mesmo prazo do Decola e dos anúncios ativos. */
    public const FRESCOR_HORAS = PoloDecolaStatus::FRESCOR_HORAS;

    /** O que cada coluna vira na ficha quando o ML confirma (os demais valores seguem manuais). */
    public const VALOR_NA_FICHA = [
        'central_promocao' => 'Sim',
        'me1'              => 'Ativo',
        'places'           => 'Ativo',
    ];

    public function fresca(): bool
    {
        return $this->verificado_em !== null && $this->verificado_em->gte(now()->subHours(self::FRESCOR_HORAS));
    }

    /**
     * Para a tela: por coluna, true quando a leitura é fresca e o ML confirma. Acende o selo ⟳
     * da célula ("confirmado pelo ML") — o valor da ficha é o que o painel mostra.
     *
     * @return array{central_promocao: bool, me1: bool, places: bool, lido_em: ?string}
     */
    public function paraTela(): array
    {
        $fresca = $this->fresca();

        return [
            'central_promocao' => $fresca && $this->central_promocao === true,
            'me1'              => $fresca && $this->me1 === true,
            'places'           => $fresca && $this->places === true,
            'lido_em'          => $this->verificado_em?->format('d/m/Y H:i'),
        ];
    }
}
