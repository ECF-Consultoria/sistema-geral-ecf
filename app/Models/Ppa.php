<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Ppa extends Model
{
    use LogsActivity;

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['escopo', 'company_id', 'mlb_empresa_id', 'title', 'status', 'due_date', 'sent_at', 'completed_at'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->setDescriptionForEvent(fn(string $eventName) => match($eventName) {
                'created' => 'PPA criado',
                'updated' => 'PPA atualizado',
                'deleted' => 'PPA excluído',
                default   => $eventName,
            });
    }

    /** PPA de carteira (módulo PPA original, alvo = Company). */
    public const ESCOPO_GERAL = 'geral';

    /** PPA Polos (quick 260805-dzu; alvo = MlbEmpresa do projeto POLOS). */
    public const ESCOPO_POLOS = 'polos';

    /**
     * As situações pelas quais a lista filtra.
     *
     * As três primeiras são os GRUPOS da régua de atenção — os mesmos valores
     * de `resources/js/lib/ppaAgrupamento.js`, e por isso strings iguais dos
     * dois lados. `vencido` não é grupo: atravessa os três (um plano vencido
     * está, ao mesmo tempo, em andamento ou a fazer) e por isso só existe como
     * filtro.
     */
    public const GRUPO_ANDAMENTO  = 'andamento';
    public const GRUPO_FAZER      = 'fazer';
    public const GRUPO_CONCLUIDO  = 'concluido';
    public const SITUACAO_VENCIDO = 'vencido';

    public const SITUACOES = [
        self::SITUACAO_VENCIDO,
        self::GRUPO_ANDAMENTO,
        self::GRUPO_FAZER,
        self::GRUPO_CONCLUIDO,
    ];

    /**
     * Como a lista se ordena DENTRO de cada seção.
     *
     * O agrupamento (em andamento · a fazer · concluídos) nunca muda: ele é a
     * estrutura da tela, não uma preferência. O que estas ordens trocam é o
     * critério de desempate dentro do grupo.
     *
     * `null` = a régua de atenção de sempre (prazo mais apertado primeiro).
     */
    public const ORDEM_RECENTE = 'recente';
    public const ORDEM_ANTIGO  = 'antigo';

    public const ORDENS = [self::ORDEM_RECENTE, self::ORDEM_ANTIGO];

    protected $fillable = [
        'escopo', 'company_id', 'mlb_empresa_id', 'mentor_id', 'title', 'description', 'actions',
        'status', 'trello_board_url', 'workspace_token', 'due_date', 'sent_at', 'completed_at',
    ];

    protected $casts = [
        'actions' => 'array',
        'due_date' => 'date',
        'sent_at' => 'datetime',
        'completed_at' => 'datetime',
    ];

    public function company() { return $this->belongsTo(Company::class); }
    public function mlbEmpresa() { return $this->belongsTo(MlbEmpresa::class, 'mlb_empresa_id'); }
    public function mentor() { return $this->belongsTo(User::class, 'mentor_id'); }
    public function tasks() { return $this->hasMany(PpaTask::class)->orderBy('order'); }

    /** Colunas EXTRAS do quadro. As três fixas são o ENUM `ppa_tasks.status`. */
    public function colunas() { return $this->hasMany(PpaColuna::class)->orderBy('posicao'); }

    /** Filtra por escopo ('geral' ou 'polos'); PPA antigo sem escopo conta como geral. */
    public function scopeDoEscopo($query, string $escopo)
    {
        return $escopo === self::ESCOPO_GERAL
            ? $query->where(fn ($q) => $q->where('escopo', self::ESCOPO_GERAL)->orWhereNull('escopo'))
            : $query->where('escopo', $escopo);
    }

    /**
     * As três contagens de tarefas que a LISTA de planos precisa, numa
     * subquery cada — e não uma consulta por linha.
     *
     * Antes, a lista fazia `$p->tasks()->count()` dentro do `through()`: duas
     * idas ao banco por plano, 40 numa página de 20. Como a ordenação passou a
     * depender dessas contagens, elas precisavam estar no SELECT de qualquer
     * forma.
     */
    public function scopeComContagemDeTarefas($query)
    {
        return $query->withCount([
            'tasks',
            'tasks as tasks_done_count'  => fn ($q) => $q->where('status', 'done'),
            'tasks as tasks_doing_count' => fn ($q) => $q->where('status', 'doing'),
        ]);
    }

    /**
     * A ordem em que os planos pedem atenção — o espelho, em SQL, da régua que
     * `resources/js/lib/ppaAgrupamento.js` aplica na tela.
     *
     * Os dois PRECISAM concordar: a tela agrupa o que recebe, e a lista é
     * paginada. Se o banco mandasse os planos em outra ordem, a página 1 traria
     * concluídos enquanto um plano em andamento esperaria na página 2 — e a
     * seção "Em andamento" apareceria vazia numa lista que tem planos andando.
     *
     * 1. grupo: em andamento (0) · a fazer (1) · concluído (2);
     * 2. dentro do grupo, prazo mais apertado primeiro, sem prazo por último;
     * 3. empate: o mais recente primeiro, como sempre foi.
     *
     * Os nomes usados no CASE são os aliases de {@see scopeComContagemDeTarefas},
     * e por isso ele tem de ser aplicado antes. Alias do SELECT em ORDER BY
     * funciona em MySQL/MariaDB e em SQLite — o ORDER BY é avaliado depois da
     * projeção, ao contrário do WHERE.
     */
    public function scopeOrdenadoPorAtencao($query, ?string $ordem = null)
    {
        $query->orderByRaw("CASE
                WHEN status = 'completed' THEN 2
                WHEN tasks_count > 0 AND tasks_done_count = tasks_count THEN 2
                WHEN tasks_doing_count > 0 THEN 0
                ELSE 1
            END");

        // O grupo acima é sempre o critério PRINCIPAL: trocar a ordem não pode
        // desmanchar as seções, que são o que a tela desenha.
        if (in_array($ordem, self::ORDENS, true)) {
            return $query->orderByRaw(
                self::sqlUltimaAtividade().' '.($ordem === self::ORDEM_RECENTE ? 'DESC' : 'ASC')
            );
        }

        return $query
            ->orderByRaw('due_date IS NULL, due_date ASC')
            ->orderByDesc('created_at');
    }

    /**
     * A expressão SQL de "quando mexeram neste plano pela última vez".
     *
     * `GREATEST` resolveria isto em uma linha e NÃO existe no SQLite, onde os
     * testes rodam — o `CASE` abaixo é a forma que os dois bancos entendem.
     * A subconsulta aparece duas vezes de propósito: alias de SELECT não pode
     * ser referenciado por outra expressão do mesmo SELECT no MySQL.
     *
     * O critério é o mesmo de `PpaQuadroService::ultimaAtualizacao()`, que o
     * quadro interno já mostrava no topo — aqui ele existe em SQL porque a
     * lista PAGINA, e ordenar em PHP ordenaria só a página.
     */
    private static function sqlUltimaAtividade(): string
    {
        $daTarefa = '(select max(updated_at) from ppa_tasks where ppa_tasks.ppa_id = ppas.id)';

        return "CASE
            WHEN {$daTarefa} IS NULL OR {$daTarefa} < ppas.updated_at THEN ppas.updated_at
            ELSE {$daTarefa}
        END";
    }

    /**
     * A data da última mexida no plano, contando as TAREFAS dele.
     *
     * `ppas.updated_at` sozinho responde "quando alguém editou o plano", e não
     * "quando mexeram nisso pela última vez": mover um card é trabalho no plano,
     * mas grava em `ppa_tasks`, que é outra tabela. Um plano com o quadro andando
     * todo dia apareceria parado desde a última vez que alguém trocou o título.
     *
     * Subconsulta, e não `with('tasks')`: a lista precisa de UM número por plano,
     * e carregar todas as tarefas de 20 planos para achar um máximo custa caro —
     * a mesma razão de {@see scopeComContagemDeTarefas}.
     */
    public function scopeComUltimaAtividade($query)
    {
        if (is_null($query->getQuery()->columns)) {
            $query->select('ppas.*');
        }

        return $query->addSelect(\Illuminate\Support\Facades\DB::raw(
            self::sqlUltimaAtividade().' as ultima_atividade'
        ));
    }

    /**
     * A mais recente entre a do plano e a das tarefas. Exige
     * {@see scopeComUltimaAtividade} na consulta; sem ele, cai no
     * `updated_at` do plano em vez de mentir com uma data qualquer.
     */
    public function atualizadoEm(): ?\Illuminate\Support\Carbon
    {
        if ($this->ultima_atividade) {
            return \Illuminate\Support\Carbon::parse($this->ultima_atividade);
        }

        // Sem o scope na consulta (um `Ppa::find()` qualquer), cai no que dá
        // para saber sem ir ao banco de novo: as tarefas se estiverem
        // carregadas, e o plano se não estiverem. Nunca `null` por descuido.
        $daTarefa = $this->relationLoaded('tasks') ? $this->tasks->max('updated_at') : null;

        return $daTarefa && $this->updated_at && $daTarefa->gt($this->updated_at)
            ? $daTarefa
            : $this->updated_at;
    }

    /**
     * Filtra a lista por situação — a MESMA régua de {@see scopeOrdenadoPorAtencao},
     * agora no WHERE.
     *
     * Este é o QUARTO lugar em que a régua de agrupamento do PPA existe (os
     * outros três estão em `.planning/learnings/portal-do-cliente.md` §25), e
     * ele tem de concordar com os demais: a tela agrupa o que recebe, então um
     * filtro que discordasse da régua devolveria planos que a seção escolhida
     * não mostra — a lista viria "vazia" com o contador dizendo que há 7.
     *
     * Por que `whereHas` e não os aliases do `withCount`: alias de SELECT vale
     * em `ORDER BY` (que é avaliado depois da projeção) mas NÃO em `WHERE`.
     * Reaproveitar `tasks_doing_count` aqui estouraria no MariaDB — e passaria
     * no SQLite dos testes, que é permissivo com isso.
     *
     * Situação desconhecida (ou vazia) não filtra nada: o parâmetro vem da URL,
     * e lixo na query string deve devolver a lista inteira, não um erro.
     */
    public function scopeDaSituacao($query, ?string $situacao)
    {
        if (! in_array($situacao, self::SITUACOES, true)) {
            return $query;
        }

        // Vencido olha só o prazo, e ignora o plano que a equipe encerrou —
        // é a mesma regra de `diasAteOPrazo()`, que é quem pinta o selo
        // vermelho na tela. Sem esse recorte, "Vencidos" traria de volta todo
        // plano fechado com prazo antigo, que é ruído e não trabalho.
        if ($situacao === self::SITUACAO_VENCIDO) {
            return $query
                ->where('status', '!=', 'completed')
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', now()->toDateString());
        }

        // "Concluído" = encerrado pela equipe OU com todas as tarefas em `done`.
        // O `has('tasks')` não é enfeite: sem ele, plano SEM tarefa nenhuma
        // entraria aqui por vacuidade (não existe tarefa pendente) — e a régua
        // do JS manda ele para "A fazer", de propósito.
        $concluido = fn ($q) => $q
            ->where('status', 'completed')
            ->orWhere(fn ($interno) => $interno
                ->has('tasks')
                ->whereDoesntHave('tasks', fn ($t) => $t->where('status', '!=', 'done')));

        return match ($situacao) {
            self::GRUPO_CONCLUIDO => $query->where($concluido),
            self::GRUPO_ANDAMENTO => $query->whereNot($concluido)
                ->whereHas('tasks', fn ($t) => $t->where('status', 'doing')),
            self::GRUPO_FAZER     => $query->whereNot($concluido)
                ->whereDoesntHave('tasks', fn ($t) => $t->where('status', 'doing')),
        };
    }

    /**
     * Normaliza os filtros que chegam pela URL, para os dois controllers da
     * lista (carteira e Polos) aplicarem o mesmo critério.
     *
     * Devolve sempre as três chaves, com `null` no lugar do que não veio ou
     * não serve — é esse mesmo array que volta para a tela repovoar os campos.
     * Nada aqui aborta: filtro inválido vira "sem filtro", porque uma URL
     * colada pela metade tem de abrir a lista, não uma tela de erro.
     */
    public static function filtrosDaLista(array $entrada): array
    {
        $situacao = $entrada['situacao'] ?? null;
        $ordem    = $entrada['ordem'] ?? null;

        // Busca por texto (TKT-0054): vai ao banco junto dos filtros, porque a lista
        // pagina de 20 em 20 e o plano procurado quase nunca está na página aberta.
        $busca = mb_substr(trim((string) ($entrada['busca'] ?? '')), 0, 100);

        return [
            'situacao' => in_array($situacao, self::SITUACOES, true) ? $situacao : null,
            'ordem'    => in_array($ordem, self::ORDENS, true) ? $ordem : null,
            'busca'    => $busca !== '' ? $busca : null,
        ];
    }

    /**
     * Busca da lista de PPA (TKT-0054): nome da empresa, Cust ID, título do plano,
     * quem fez o plano e título das tarefas — em TODAS as páginas.
     *
     * O Cust ID mora em lugares diferentes por escopo: `mlb_empresas.cust_id` no
     * Polos e `companies.ml_store_id` (o Seller ID do ML) na carteira. Para ele só
     * os dígitos contam, então "Cust 3712129094" e "3712129094" acham o mesmo.
     */
    public function scopeDaBusca($query, ?string $termo)
    {
        $termo = trim((string) $termo);
        if ($termo === '') {
            return $query;
        }

        $like    = '%'.$termo.'%';
        $digitos = preg_replace('/\D+/', '', $termo);
        $cust    = strlen($digitos) >= 4 ? '%'.$digitos.'%' : null;

        return $query->where(function ($q) use ($like, $cust) {
            $q->where('title', 'like', $like)
                ->orWhereHas('company', function ($c) use ($like, $cust) {
                    $c->where('name', 'like', $like);
                    if ($cust) {
                        $c->orWhere('ml_store_id', 'like', $cust);
                    }
                })
                ->orWhereHas('mlbEmpresa', function ($e) use ($like, $cust) {
                    $e->where('nome', 'like', $like);
                    if ($cust) {
                        $e->orWhere('cust_id', 'like', $cust);
                    }
                })
                ->orWhereHas('mentor', fn ($m) => $m->where('name', 'like', $like))
                ->orWhereHas('tasks', fn ($t) => $t->where('title', 'like', $like));
        });
    }

    /**
     * Dias entre hoje e `due_date` (negativo = passou). `null` quando não há
     * prazo ou quando o plano já foi encerrado.
     *
     * Calculado no servidor pela mesma razão de `PpaQuadroService::prazo()`: o
     * mesmo cálculo no navegador usaria o fuso de quem olha, e o plano ficaria
     * "atrasado" um dia antes para uns e não para outros. Plano encerrado
     * devolve `null` porque atraso de trabalho fechado não é atraso — é o que
     * apaga o selo vermelho nas duas telas.
     */
    public function diasAteOPrazo(): ?int
    {
        if (! $this->due_date || $this->status === 'completed') {
            return null;
        }

        return (int) now()->startOfDay()->diffInDays($this->due_date->startOfDay(), false);
    }

    /**
     * Nome da empresa dona do plano, seja ela Company (escopo geral) ou
     * MlbEmpresa (escopo polos). Evita espalhar o ?? pelas telas.
     */
    public function nomeEmpresa(): string
    {
        return $this->company?->name ?? $this->mlbEmpresa?->nome ?? '—';
    }
}
