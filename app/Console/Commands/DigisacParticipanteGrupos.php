<?php

namespace App\Console\Commands;

use App\Services\Digisac\DigisacClient;
use App\Services\Digisac\ParticipanteEmGrupos;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Coloca (ou tira) um número nos grupos de WhatsApp de clientes pela Digisac (TKT-0045).
 * Regras em ParticipanteEmGrupos. Sem --apply é simulação: nada muda, só sai o relatório.
 *
 * Relatório (CSV ; com BOM, abre no Excel): storage/app/digisac/participante-<número>-<data>.csv
 *   grupo | grupo_id | conexão | ECF é admin? | membros podem adicionar? | link de convite |
 *   última mensagem | resultado | erro
 * A rodada inteira leva horas (1 alteração a cada --intervalo s): rodar em segundo plano.
 *
 *   php artisan digisac:participante-grupos 5511997110231                         → simulação, todos os grupos
 *   php artisan digisac:participante-grupos 5511997110231 --grupo=<id> --apply    → teste em 1 grupo
 *   php artisan digisac:participante-grupos 5511997110231 --lista=grupos.csv --apply
 */
class DigisacParticipanteGrupos extends Command
{
    protected $signature = 'digisac:participante-grupos
        {numero : Número com DDI e DDD (ex.: 5511997110231)}
        {--remover : Tira o número em vez de colocar}
        {--conexao=* : Conexão (id). Padrão: digisac.conexoes_clientes (Polos e Mentoria Comercial)}
        {--grupo=* : contactId de um grupo (repetível): só esses}
        {--lista= : CSV com os grupos (coluna contactId, ou o 1º campo da linha): só esses}
        {--tambem-sem-admin : Tenta também onde a ECF não é admin mas o grupo deixa membro adicionar}
        {--intervalo=150 : Segundos entre uma alteração e a seguinte (só com --apply)}
        {--limite=0 : No máximo N alterações nesta rodada (0 = sem limite)}
        {--apply : Altera de fato. Sem ele é simulação}';

    protected $description = 'Coloca ou tira um número nos grupos de WhatsApp de clientes pela Digisac, com relatório CSV.';

    public function handle(DigisacClient $client): int
    {
        $numero = preg_replace('/\D/', '', (string) $this->argument('numero'));
        if (strlen($numero) < 12) {
            $this->error('Informe o número com DDI e DDD, ex.: 5511997110231.');

            return self::FAILURE;
        }

        $conexoes = $this->option('conexao') ?: (array) config('digisac.conexoes_clientes', []);
        $somente  = $this->gruposPedidos();
        if ($somente === false) {
            return self::FAILURE;
        }

        $aplicar  = (bool) $this->option('apply');
        $remover  = (bool) $this->option('remover');
        $arquivo  = 'digisac/participante-' . $numero . '-' . now()->format('Ymd-His') . ($aplicar ? '' : '-simulacao') . '.csv';
        Storage::makeDirectory('digisac');
        $fp = fopen(Storage::path($arquivo), 'w');
        fwrite($fp, "\xEF\xBB\xBF");
        fputcsv($fp, ['Grupo', 'Grupo (contactId)', 'Conexão', 'ECF é admin?', 'Membros podem adicionar?', 'Link de convite', 'Última mensagem', 'Resultado', 'Erro'], ';');

        $this->line(sprintf('[%s] digisac:participante-grupos %s %s — %s',
            now()->format('Y-m-d H:i'), $remover ? 'tirar' : 'colocar', $numero, $aplicar ? 'APLICANDO' : 'simulação'));

        $servico = new ParticipanteEmGrupos($client);
        try {
            $contagem = $servico->executar(
                numero: $numero,
                conexoes: $conexoes,
                remover: $remover,
                aplicar: $aplicar,
                somente: $somente,
                intervalo: max(0, (int) $this->option('intervalo')),
                limite: max(0, (int) $this->option('limite')),
                tambemSemAdmin: (bool) $this->option('tambem-sem-admin'),
                aoLinha: function (array $l) use ($fp) {
                    fputcsv($fp, array_map(fn ($c) => $l[$c] ?? '', ParticipanteEmGrupos::COLUNAS), ';');
                    fflush($fp);
                    if (! in_array($l['resultado'], [ParticipanteEmGrupos::JA_ESTAVA, ParticipanteEmGrupos::NAO_ESTAVA], true)) {
                        $this->line("  {$l['resultado']} — {$l['grupo']}" . ($l['erro'] !== '' ? " ({$l['erro']})" : ''));
                    }
                },
            );
        } catch (Throwable $e) {
            fclose($fp);
            $this->error('Digisac: ' . $e->getMessage());

            return self::FAILURE;
        }
        fclose($fp);

        arsort($contagem);
        $this->line('Resumo (' . array_sum($contagem) . ' grupos):');
        foreach ($contagem as $resultado => $n) {
            $this->line("  {$resultado}: {$n}");
        }
        $this->line('Relatório: ' . Storage::path($arquivo));

        return self::SUCCESS;
    }

    /** @return array<int, string>|null|false  null = todos os grupos; false = lista inválida */
    private function gruposPedidos(): array|null|false
    {
        $ids = array_values(array_filter(array_map('trim', (array) $this->option('grupo'))));

        if ($lista = $this->option('lista')) {
            if (! is_readable($lista)) {
                $this->error("Não consegui ler a lista: {$lista}");

                return false;
            }
            $linhas = array_map(fn ($l) => str_getcsv($l, str_contains($l, ';') ? ';' : ','), file($lista, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
            $cab    = array_map(fn ($c) => strtolower(trim((string) $c, " \t\"\xEF\xBB\xBF")), $linhas[0] ?? []);
            $col    = array_search('contactid', $cab, true);
            foreach ($col === false ? $linhas : array_slice($linhas, 1) as $l) {
                $v = trim((string) ($l[$col === false ? 0 : $col] ?? ''));
                if (preg_match('/^[0-9a-f-]{36}$/i', $v)) {
                    $ids[] = $v;
                }
            }
            if ($ids === []) {
                $this->error('A lista não tem nenhum contactId (uuid da Digisac).');

                return false;
            }
        }

        return $ids === [] ? null : array_values(array_unique($ids));
    }
}
