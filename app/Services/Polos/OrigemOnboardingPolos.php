<?php

namespace App\Services\Polos;

use App\Models\MlbImplementacao;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * De onde veio a ficha de onboarding dos Polos (`mlb_implementacoes.origem`).
 *
 * Existe para a lente "Onboarding" do Painel Polos (pedido do Maycon, 10/12/2026): o botão
 * "+ Novo Onboarding" cria a empresa em M0, e o filtro padrão "Só M1–M4" a escondia logo
 * depois de criada. A lente mostra só as empresas que nasceram desse botão.
 *
 * A partir de agora o próprio botão grava a origem (MlbImplementacaoController::criar).
 * Para as fichas que já existiam, marcarHistorico() reconhece as criadas pelo botão pelo
 * registro que ele sempre deixou na Atividade: 'Implementação MLB criada para "<nome>"'
 * (log `implementacao`). Esse registro não aponta para a ficha, então a ligação é pelo
 * horário — ficha e registro nascem na mesma transação — conferido pelo nome da empresa.
 */
class OrigemOnboardingPolos
{
    /** Folga entre o horário do registro e o da ficha (mesma transação: na prática, 0–1 s). */
    private const FOLGA_SEGUNDOS = 5;

    /**
     * Marca como criadas pelo "+ Novo Onboarding" as fichas antigas que o registro da
     * Atividade aponta. Só preenche `origem` vazia; rodar de novo não muda nada.
     *
     * @return int quantas fichas foram marcadas nesta rodada
     */
    public static function marcarHistorico(): int
    {
        $registros = DB::table('activity_log')
            ->where('log_name', 'implementacao')
            ->where('description', 'like', 'Implementação MLB criada para %')
            ->orderBy('id')
            ->get(['properties', 'created_at']);

        $marcadas = 0;

        foreach ($registros as $registro) {
            $props = json_decode((string) $registro->properties, true) ?: [];
            $nome  = mb_strtolower(trim((string) ($props['empresa'] ?? '')));
            $em    = Carbon::parse($registro->created_at);

            $candidatas = DB::table('mlb_implementacoes as i')
                ->join('mlb_empresas as e', 'e.id', '=', 'i.empresa_id')
                ->whereBetween('i.created_at', [
                    $em->copy()->subSeconds(self::FOLGA_SEGUNDOS),
                    $em->copy()->addSeconds(self::FOLGA_SEGUNDOS),
                ])
                ->get(['i.id', 'i.origem', 'e.nome']);

            // Pelo nome primeiro. Se a empresa foi renomeada depois, vale o horário — mas só
            // quando ele aponta para UMA ficha; com duas na mesma janela, não chuta.
            $mesmoNome = $candidatas->filter(fn ($c) => mb_strtolower(trim((string) $c->nome)) === $nome);
            $ficha = $mesmoNome->count() === 1
                ? $mesmoNome->first()
                : ($candidatas->count() === 1 ? $candidatas->first() : null);

            if ($ficha === null || $ficha->origem !== null) {
                continue;
            }

            $marcadas += DB::table('mlb_implementacoes')
                ->where('id', $ficha->id)
                ->whereNull('origem')
                ->update(['origem' => MlbImplementacao::ORIGEM_NOVO_ONBOARDING]);
        }

        return $marcadas;
    }
}
