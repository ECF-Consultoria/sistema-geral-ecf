import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { lerSemComentarios } from './_fonte.js';

// ═══════════════════════════════════════════════════════════════════════
// Lente "Onboarding" do Painel Polos (pedido do Maycon, 10/12/2026).
// O "+ Novo Onboarding" cria a empresa em M0 e o escopo padrão "Só M1–M4"
// a escondia logo depois de criada. A lente mostra só as criadas pelo botão,
// de qualquer fase, com filtros próprios, e abre sozinha depois de criar.
// ═══════════════════════════════════════════════════════════════════════

const painel = lerSemComentarios('resources/js/Pages/Polos/Painel.jsx');
const modal = lerSemComentarios('resources/js/Pages/Mlb/components/NovaImplModal.jsx');
const operacoes = lerSemComentarios('resources/js/Pages/Polos/components/OperacoesPanel.jsx');

describe('lente Onboarding no Painel Polos', () => {
    test('a lente fica ao lado de Performance', () => {
        assert.match(painel, /const LENTE_ONBOARDING = 'onboarding';/);
        assert.match(painel, /const comPerformance = isAdmin \? \[\.\.\.base, \{ key: 'financeiro', label: 'Performance' \}\] : base;/);
        assert.match(painel, /return \[\.\.\.comPerformance, \{ key: LENTE_ONBOARDING, label: 'Onboarding' \}\];/);
    });

    test('lista só as criadas pelo botão, sem o escopo M1–M4, a mais nova primeiro', () => {
        const bloco = painel.match(/const empresasOnboarding = useMemo\([\s\S]*?\[empresas\],\s*\);/)?.[0] ?? '';
        assert.match(bloco, /e\.onb_origem === ORIGEM_NOVO_ONBOARDING/);
        assert.match(bloco, /\(b\.impl_id \?\? 0\) - \(a\.impl_id \?\? 0\)/);
        assert.doesNotMatch(bloco, /FASES_ESCOPO|soEscopo/);
        assert.match(painel, /const ORIGEM_NOVO_ONBOARDING = 'novo_onboarding';/);
    });

    test('tem filtros próprios: os funis da Geral não escondem a empresa nova', () => {
        assert.match(painel, /useAutoFilter\(empresasEscopo, COLUNAS, \{[^}]*storageKey: 'polos-painel-af'/);
        assert.match(painel, /useAutoFilter\(empresasOnboarding, COLUNAS, \{[^}]*storageKey: 'polos-painel-af-onboarding'/);
        assert.match(painel, /const af = naLenteOnboarding \? afOnboarding : afEscopo;/);
        assert.match(painel, /if \(alvoLente && !naLenteOnboarding\) setLente\(alvoLente\);/);
    });

    test('o botão Só M1–M4 sai da lente Onboarding e a contagem usa a base dela', () => {
        assert.match(painel, /\{naLenteOnboarding \? \(/);
        assert.match(painel, /\{filtradas\.length\}\/\{baseDaLente\.length\}/);
    });

    test('as colunas da lente mostram o caminho da empresa nova, com o vínculo do ML', () => {
        const cols = painel.match(/onboarding: \[([^\]]*)\]/)?.[1] ?? '';
        for (const k of ['onb_criado_em', 'fase', 'responsavel', 'onboarding', 'envio', 'ml_vinculo', '__acoes__']) {
            assert.ok(cols.includes(`'${k}'`), `falta a coluna ${k}`);
        }
        assert.match(painel, /onb_criado_em:\s+\{ key: 'onb_criado_em', label: 'Criado em'/);
        assert.match(painel, /onb_criado_em: \(\s*<td/);
    });

    test('depois de criar, o Painel abre a lente Onboarding', () => {
        assert.match(painel, /<NovaImplModal onClose=\{\(\) => setNovaImpl\(false\)\} onCriada=\{\(\) => setLente\(LENTE_ONBOARDING\)\} \/>/);
    });

    test('o Centro de Operações tem os indicadores da lente', () => {
        assert.match(operacoes, /onboarding: 'Onboarding'/);
        assert.match(operacoes, /ml_vinculo:\s+\{ label: 'Vínculo ML'/);
        assert.match(operacoes, /onboarding: \[\{ col: 'fase',\s+tone: 'fase' \}/);
    });
});

describe('modal Novo Onboarding mantém a tela', () => {
    test('os dois envios mantêm o estado da tela (o aviso de vincular não some)', () => {
        assert.equal((modal.match(/preserveState: true/g) ?? []).length, 2);
    });

    test('avisa quem abriu depois de criar e mostra o erro em vez de sumir', () => {
        assert.match(modal, /export default function NovaImplModal\(\{ onClose, onCriada \}\)/);
        assert.match(modal, /onSuccess: \(\) => \{ setSaving\(false\); onClose\(\); onCriada\?\.\(\); \}/);
        assert.match(modal, /onSuccess: \(\) => onCriada\?\.\(\)/);
        assert.match(modal, /\{erro && <p/);
    });
});
