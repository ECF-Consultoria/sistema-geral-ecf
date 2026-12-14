<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Uma conferência da Central de Promoções de uma empresa dos Polos (TKT-0056, DEV-101):
 * quem, quando, se a loja está em CP e o que viu. No máximo uma por empresa por dia
 * (`data`, dia em Brasília). Decisões de schema na migration 2026_12_14_140100.
 */
class PolosConferenciaCp extends Model
{
    protected $table = 'polos_conferencias_cp';

    protected $fillable = ['mlb_empresa_id', 'user_id', 'data', 'conferido_em', 'em_cp', 'ficha_atualizada', 'texto'];

    protected $casts = [
        'data'             => 'date',
        'conferido_em'     => 'datetime',
        'em_cp'            => 'boolean',
        'ficha_atualizada' => 'boolean',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(MlbEmpresa::class, 'mlb_empresa_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
