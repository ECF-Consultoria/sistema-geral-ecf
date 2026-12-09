<?php

namespace App\Models;

use App\Contracts\ContaMercadoLivre;
use App\Observers\MlbEmpresaObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

#[ObservedBy(MlbEmpresaObserver::class)]
class MlbEmpresa extends Model implements ContaMercadoLivre
{
    use LogsActivity;

    protected $table = 'mlb_empresas';

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            // Excluindo skus_estagio* e estagio: são gerenciados automaticamente por marcarSku()
            // e logados com contexto rico diretamente no controller.
            ->logOnly(['nome', 'tipo', 'cust_id', 'polo', 'fase', 'projeto', 'prioridade', 'responsavel_id', 'encerramento', 'gmail'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn(string $eventName) => match($eventName) {
                'created' => 'Empresa MLB cadastrada',
                'updated' => 'Empresa MLB atualizada',
                'deleted' => 'Empresa MLB excluída',
                default   => $eventName,
            });
    }


    protected $fillable = [
        'nome', 'tipo', 'cust_id', 'polo', 'gmail', 'estagio', 'fase', 'projeto', 'prioridade',
        'responsavel_id', 'contexto',
        'skus_estagio1', 'skus_estagio2', 'skus_estagio3',
        'prazo_estagio1', 'prazo_estagio2', 'prazo_estagio3',
        'encerramento', 'criado_por',
        'problema', 'problema_nota', 'problema_em', 'problema_desconsidera_meta', 'ads_desligado',
        'company_id',
        'arquivado_em', 'arquivado_por', 'arquivado_motivo',
    ];

    protected $casts = [
        'skus_estagio1'  => 'array',
        'skus_estagio2'  => 'array',
        'skus_estagio3'  => 'array',
        'prazo_estagio1' => 'date',
        'prazo_estagio2' => 'date',
        'prazo_estagio3' => 'date',
        'encerramento'   => 'date',
        'problema'       => 'boolean',
        'problema_em'    => 'datetime',
        // true = o problema tira a empresa da meta (status 'Problema'); false = ela
        // segue contando normalmente (No alvo / Em progresso / Não).
        'problema_desconsidera_meta' => 'boolean',
        'ads_desligado'  => 'boolean',
        'arquivado_em'   => 'datetime',
    ];

    /** Empresa arquivada = fora do projeto Polos (não conta em metas/faturamento/painel). */
    public function arquivada(): bool
    {
        return $this->arquivado_em !== null;
    }

    /** Escopo: só empresas ATIVAS (não arquivadas). Aplicar em toda listagem/agregação de Polos. */
    public function scopeAtivas(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereNull('arquivado_em');
    }

    /** Escopo: só empresas ARQUIVADAS (aba "Arquivados"). */
    public function scopeArquivadas(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereNotNull('arquivado_em');
    }

    /**
     * Fases de SAÍDA do projeto (MlbImplementacao::ONB_FASE_OPCOES): quem cai nelas sai do time
     * de Publicação (TKT-0043). "Protocolo Churn" NÃO entra: é retenção em curso, a empresa
     * ainda está no polo.
     */
    public const FASES_FORA_DO_TIME = ['Encerrado', 'Churn', 'Desistência'];

    /** Estágio de publicação que também tira a empresa do time (TKT-0043). */
    public const ESTAGIO_FORA_DO_TIME = 'Churn';

    /** Empresa em Churn/Encerrado: não entra na fila de trabalho da Publicação (TKT-0043). */
    public function foraDoTime(): bool
    {
        return in_array($this->fase, self::FASES_FORA_DO_TIME, true)
            || $this->estagio === self::ESTAGIO_FORA_DO_TIME;
    }

    /**
     * Escopo: só as empresas que seguem no time de Publicação (fora Churn/Encerrado/Desistência
     * e estágio Churn). Nada é apagado: o cadastro continua e aparece pelo filtro da tela.
     * Serve também para query de DB::table('mlb_empresas') via aplicarNoTime().
     */
    public function scopeNoTimeDePublicacao(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return self::aplicarNoTime($query);
    }

    /** O mesmo filtro do escopo, para Eloquent ou Query Builder. */
    public static function aplicarNoTime($query)
    {
        return $query
            ->where(fn ($q) => $q->whereNull('fase')->orWhereNotIn('fase', self::FASES_FORA_DO_TIME))
            ->where(fn ($q) => $q->whereNull('estagio')->orWhere('estagio', '!=', self::ESTAGIO_FORA_DO_TIME));
    }

    public function arquivadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'arquivado_por');
    }

    /**
     * Mapeamento fase → projeto. Mantido para compatibilidade com código antigo
     * (em métodos que ainda derivam projeto da fase) e como referência da
     * regra histórica. Após a migration 000010, o campo `projeto` é a fonte
     * canônica — esta constante é fallback apenas.
     */
    public const FASE_PARA_PROJETO = [
        // Pré-aceite: lead que o time ainda vai repassar ao Comercial (planilha V2, 2026-08-26).
        // Precisa constar aqui, senão uma empresa nessa fase e SEM `projeto` gravado deixa de
        // ser reconhecida como POLOS e some do painel sem aviso.
        'Encaminhar Comercial' => 'POLOS',
        'Aceite no Projeto' => 'POLOS',
        'M0' => 'POLOS', 'M1' => 'POLOS', 'M2' => 'POLOS', 'M3' => 'POLOS', 'M4' => 'POLOS',
        'ASSESSORIA' => 'Assessoria',
        'Incubadora' => 'Incubadora',
        'Implantação' => 'Implantação',
    ];

    /** Projeto: campo canônico no banco, com fallback pra mapeamento por fase. */
    public function projeto(): ?string
    {
        return $this->projeto ?: (self::FASE_PARA_PROJETO[$this->fase ?? ''] ?? null);
    }

    public const PROGRAMA_POLOS = 'polos';
    public const PROGRAMA_INCUBADORA = 'incubadora';

    /** Fases que, sem `projeto` gravado, caem em POLOS (derivadas de FASE_PARA_PROJETO). */
    private static function fasesDePolos(): array
    {
        return array_keys(array_filter(self::FASE_PARA_PROJETO, fn ($p) => $p === 'POLOS'));
    }

    /**
     * `projeto`/`fase`/`tipo` como o programa os compara (WR-B05): sem diferença de caixa (o MariaDB
     * compara com collation `*_ci`) e sem os espaços das pontas. `projeto` é texto livre no
     * cadastro: "Polos" aparecia na aba Polos pela comparação do banco e dava 404 ao abrir pela do
     * PHP, que era estrita. O SQL do `scopePrograma` usa a MESMA normalização (`LOWER(TRIM(col))`
     * — o `TRIM` do SQL tira só espaço, daí o `' '` aqui), então empresa listada sempre abre, no
     * MariaDB e no SQLite dos testes.
     */
    private static function normalizado(?string $valor): string
    {
        return mb_strtolower(trim((string) $valor, ' '));
    }

    /** @return list<string> as fases de Polos já normalizadas */
    private static function fasesDePolosNormalizadas(): array
    {
        return array_map(fn (string $fase) => self::normalizado($fase), self::fasesDePolos());
    }

    /**
     * Escopo: empresas do programa do Publicador (D13). O programa NÃO é gravado — é derivado.
     * Os três marcadores de Incubadora coexistem (o Router grava `tipo`, o painel conta por
     * `projeto`/`fase`). Aplicar depois de `ativas()`. Mesma regra — e mesma normalização — de
     * programaPublicador().
     */
    public function scopePrograma(\Illuminate\Database\Eloquent\Builder $query, string $programa): \Illuminate\Database\Eloquent\Builder
    {
        // WR-B05: LOWER(TRIM(col)) = normalizado(), nos dois bancos.
        $igual = fn ($q, string $coluna, string $valor) => $q->whereRaw("LOWER(TRIM({$coluna})) = ?", [$valor]);
        $semProjeto = fn ($q) => $q->whereNull('projeto')->orWhereRaw("TRIM(projeto) = ''");

        if ($programa === self::PROGRAMA_INCUBADORA) {
            return $query->where(function ($q) use ($igual, $semProjeto) {
                $igual($q, 'projeto', 'incubadora')
                    ->orWhere(function ($q) use ($igual, $semProjeto) {
                        $q->where($semProjeto)
                            ->where(fn ($q) => $igual($q, 'fase', 'incubadora')->orWhereRaw('LOWER(TRIM(tipo)) = ?', ['incubadora']));
                    });
            });
        }

        if ($programa === self::PROGRAMA_POLOS) {
            $fases = self::fasesDePolosNormalizadas();

            return $query->where(function ($q) use ($igual, $semProjeto, $fases) {
                $igual($q, 'projeto', 'polos')
                    ->orWhere(function ($q) use ($semProjeto, $fases) {
                        $q->where($semProjeto)
                            ->whereRaw('LOWER(TRIM(fase)) IN ('.implode(', ', array_fill(0, count($fases), '?')).')', $fases)
                            ->where(fn ($q) => $q->whereNull('tipo')->orWhereRaw('LOWER(TRIM(tipo)) <> ?', ['incubadora']));
                    });
            });
        }

        return $query->whereRaw('1 = 0');
    }

    /** Programa do Publicador desta empresa (mesma regra e normalização do scopePrograma), ou null. */
    public function programaPublicador(): ?string
    {
        $projeto = self::normalizado($this->projeto);

        if ($projeto === 'incubadora') {
            return self::PROGRAMA_INCUBADORA;
        }
        if ($projeto === 'polos') {
            return self::PROGRAMA_POLOS;
        }
        if ($projeto !== '') {
            return null;
        }
        $fase = self::normalizado($this->fase);
        if ($fase === 'incubadora' || self::normalizado($this->tipo) === 'incubadora') {
            return self::PROGRAMA_INCUBADORA;
        }
        if (in_array($fase, self::fasesDePolosNormalizadas(), true)) {
            return self::PROGRAMA_POLOS;
        }

        return null;
    }

    /** Empresa cliente associada (pode ser NULL para POLOS sem Company cadastrada). */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    // ─── ContaMercadoLivre ────────────────────────────────────────────────
    // A empresa de Polos conecta a conta ML direto nela, sem passar por
    // `Company` — 535 de 539 não têm uma, e criar Company aqui mexeria no
    // pivô de Desempenho/carteira/NPS (learnings de Polos §3).

    public function mlToken(): HasOne
    {
        return $this->hasOne(MlToken::class, 'mlb_empresa_id');
    }

    public function chaveContaMl(): string
    {
        // URL-safe de propósito: esta chave é usada tanto em lock/cache quanto
        // como parâmetro de rota do módulo de anúncios (`{company}`).
        return "empresa-{$this->id}";
    }

    public function nomeContaMl(): string
    {
        return (string) $this->nome;
    }

    public function colunaAncoraMl(): string
    {
        return 'mlb_empresa_id';
    }

    public function responsavel(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsavel_id');
    }

    /**
     * Escopo de visibilidade por publicador (SEL-02).
     *
     * Admin vê todas; publicador vê apenas as empresas onde `responsavel_id`
     * é o seu id. O filtro é aplicado NA QUERY DO BANCO (não em PHP pós-busca).
     *
     * Reutilizável e testável isoladamente — sob o gate atual `role:admin` o
     * filtro fica dormant (todo acessante é admin), mas já valida quando o gate
     * abrir para `permission:mlb.anunciar`.
     */
    public function scopeVisiveisPara(\Illuminate\Database\Eloquent\Builder $query, User $user): \Illuminate\Database\Eloquent\Builder
    {
        return $query->when(
            !$user->isAdmin(),
            fn ($q) => $q->where('responsavel_id', $user->id),
        );
    }

    public function criadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'criado_por');
    }

    public function publicacoes(): HasMany
    {
        return $this->hasMany(Publicacao::class, 'mlb_empresa_id');
    }

    public function implementacao(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(MlbImplementacao::class, 'empresa_id');
    }

    /** Última resposta do Mercado Livre sobre o Programa Decola desta empresa (TKT-0013). */
    public function decolaMl(): HasOne
    {
        return $this->hasOne(PoloDecolaStatus::class, 'mlb_empresa_id');
    }

    /** Última leitura do ML para Central de Promoção, ME1 e Places (TKT-0050). */
    public function automaticosMl(): HasOne
    {
        return $this->hasOne(PoloAutomaticosMl::class, 'mlb_empresa_id');
    }

    /** Normaliza um array de SKUs — mantém apenas itens com sku preenchido. */
    public static function normalizaSkus(?array $raw): array
    {
        $items = is_array($raw) ? $raw : [];
        return array_values(array_map(
            fn($item) => [
                'sku'          => trim($item['sku'] ?? ''),
                'ok'           => (bool) ($item['ok'] ?? false),
                'concluido_em' => $item['concluido_em'] ?? null,
                'atrasado'     => (bool) ($item['atrasado'] ?? false),
            ],
            array_filter($items, fn($item) => trim($item['sku'] ?? '') !== '')
        ));
    }

    /** Calcula o progresso total de SKUs (concluídos / total preenchidos). */
    public function progresso(): array
    {
        $ok = $total = 0;
        foreach ([1, 2, 3] as $e) {
            foreach (($this->{"skus_estagio{$e}"} ?? []) as $sku) {
                if (trim($sku['sku'] ?? '') === '') continue;
                $total++;
                if ($sku['ok'] ?? false) $ok++;
            }
        }
        return ['ok' => $ok, 'total' => $total, 'pct' => $total > 0 ? round($ok / $total * 100) : 0];
    }

    // Estágios controlados automaticamente pelo sistema (baseado em SKUs).
    // Qualquer outro valor indica controle manual — não deve ser sobrescrito.
    private const ESTAGIOS_AUTO = ['Não Listado', 'Estágio 1', 'Estágio 2', 'Estágio 3', 'Concluido'];

    /** Avança o estágio automaticamente quando todos os SKUs de um estágio estão concluídos.
     *  Só age se o estágio atual for um dos gerenciados pelo sistema. */
    public function atualizaEstagio(): void
    {
        if (!in_array($this->estagio, self::ESTAGIOS_AUTO)) {
            return;
        }

        $todosFeitos = function (array $lista): bool {
            $preenchidos = array_filter($lista, fn($s) => trim($s['sku'] ?? '') !== '');
            return count($preenchidos) > 0 && array_reduce(
                $preenchidos, fn($carry, $s) => $carry && ($s['ok'] ?? false), true
            );
        };

        $s1 = $this->skus_estagio1 ?? [];
        $s2 = $this->skus_estagio2 ?? [];
        $s3 = $this->skus_estagio3 ?? [];

        if ($todosFeitos($s1) && $todosFeitos($s2) && $todosFeitos($s3)) {
            $novo = 'Concluido';
        } elseif ($todosFeitos($s1) && $todosFeitos($s2)) {
            $novo = 'Estágio 3';
        } elseif ($todosFeitos($s1)) {
            $novo = 'Estágio 2';
        } elseif (array_filter($s1, fn($s) => trim($s['sku'] ?? '') !== '')) {
            $novo = 'Estágio 1';
        } else {
            $novo = 'Não Listado';
        }

        if ($novo !== $this->estagio) {
            $this->update(['estagio' => $novo]);
        }
    }
}
