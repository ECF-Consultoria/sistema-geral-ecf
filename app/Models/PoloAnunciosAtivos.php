<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Último total de anúncios ativos de uma empresa dos polos no Mercado Livre (TKT-0044).
 * Gravado pelo `polos:anuncios-ativos` (08:40); ver a migration 2026_12_04_100000.
 */
class PoloAnunciosAtivos extends Model
{
    protected $table = 'polos_anuncios_ativos';

    protected $fillable = ['mlb_empresa_id', 'ativos', 'verificado_em'];

    protected $casts = [
        'ativos'        => 'integer',
        'verificado_em' => 'datetime',
    ];

    /** Mesmo prazo do Decola e do ADS: cobre um fim de semana sem leitura boa. */
    public const FRESCOR_HORAS = PoloDecolaStatus::FRESCOR_HORAS;

    public function scopeFrescos(Builder $q): Builder
    {
        return $q->where('verificado_em', '>=', now()->subHours(self::FRESCOR_HORAS));
    }
}
