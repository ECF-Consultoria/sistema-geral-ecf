<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Dia da semana em que a Central de Promoções de uma empresa dos Polos é conferida
 * (TKT-0056, DEV-101). Uma linha por empresa; sem linha = "sem dia". `dia_semana` 0–4
 * (0 = segunda … 4 = sexta). Decisões de schema na migration 2026_12_14_140000.
 */
class PolosAgendaCp extends Model
{
    protected $table = 'polos_agenda_cp';

    protected $fillable = ['mlb_empresa_id', 'dia_semana', 'definido_por'];

    protected $casts = [
        'dia_semana' => 'integer',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(MlbEmpresa::class, 'mlb_empresa_id');
    }

    public function definidoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'definido_por');
    }
}
