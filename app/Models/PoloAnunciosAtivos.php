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

    /**
     * Última leitura de cada empresa, por mlb_empresa_id (Painel Polos e Onboarding, TKT-0048).
     * Uma consulta para a lista inteira. Falha de leitura devolve vazio e a tela segue sem o
     * número (a coluna mostra "—").
     *
     * @return \Illuminate\Support\Collection<int, self>
     */
    public static function porEmpresa(): \Illuminate\Support\Collection
    {
        try {
            return self::query()->get()->keyBy('mlb_empresa_id');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('[Polos] Falha ao ler os anúncios ativos: ' . $e->getMessage());

            return collect();
        }
    }

    /**
     * Forma que a tela recebe: o total, quando o ML respondeu e se a leitura ainda é recente.
     * Leitura velha continua aparecendo (com a data), porque é o último número que o ML deu;
     * a tela mostra que ela é antiga. Sem leitura: null.
     *
     * @return array{ativos:int, lido_em:?string, fresco:bool}|null
     */
    public static function paraTela(?self $leitura): ?array
    {
        if ($leitura === null) {
            return null;
        }

        return [
            'ativos'  => (int) $leitura->ativos,
            'lido_em' => $leitura->verificado_em?->format('d/m/Y H:i'),
            'fresco'  => $leitura->verificado_em !== null
                && $leitura->verificado_em->gte(now()->subHours(self::FRESCOR_HORAS)),
        ];
    }
}
