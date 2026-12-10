<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Faturamento lançado à mão para uma empresa dos Polos num mês (pedido de 22/10/2026).
 *
 * Vale quando a Adman não tem dado da empresa naquele mês ou, desde 10/12/2026, quando foi
 * lançado de propósito no lugar dela (`substitui_adman`, com observação obrigatória). A regra
 * mora em PolosController::faturamentoVigenteDoMes(). Chaveado por cust_id normalizado + mes
 * ('YYYYMM'); ver os docblocks das migrations 2026_10_22_150000_create_polos_faturamento_manual_table
 * e 2026_12_10_120000_add_substitui_adman_to_polos_faturamento_manual.
 */
class PoloFaturamentoManual extends Model
{
    protected $table = 'polos_faturamento_manual';

    protected $fillable = [
        'cust_id', 'mes', 'valor', 'observacao', 'substitui_adman', 'user_id', 'lancado_por_nome',
    ];

    protected $casts = [
        'valor'           => 'float',
        'substitui_adman' => 'boolean',
    ];

    /** Quem fez o último lançamento. Pode ser null se o usuário foi removido. */
    public function lancadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /** Nome de exibição: usuário vivo primeiro, snapshot como rede de segurança. */
    public function lancadoPorNome(): string
    {
        return $this->lancadoPor?->name ?? ($this->lancado_por_nome ?: 'Usuário removido');
    }
}
