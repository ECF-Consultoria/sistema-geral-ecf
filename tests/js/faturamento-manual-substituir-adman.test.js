import { test, describe } from 'node:test';
import assert from 'node:assert/strict';
import { lerSemComentarios } from './_fonte.js';

// ═══════════════════════════════════════════════════════════════════════
// TKT-0055 — o lançamento manual de faturamento dos Polos pode valer POR CIMA
// da Adman (decisão do Maycon, 10/12/2026). A tela precisa oferecer o caminho
// "Substituir Adman" em empresa com dado da Adman, mostrar o valor dela, exigir
// o motivo e mandar `substituir_adman` para o servidor.
// ═══════════════════════════════════════════════════════════════════════

const fonte = lerSemComentarios('resources/js/Pages/Polos/components/FaturamentoManual.jsx');

describe('Substituir Adman no faturamento manual', () => {
    test('empresa com dado da Adman não some mais: ganha o botão Substituir Adman', () => {
        assert.doesNotMatch(fonte, /if \(fonte !== 'sem_dado' && !m\) return null/);
        assert.match(fonte, /if \(!m && fonte === 'adman' && !aberto\)/);
        assert.match(fonte, /Substituir Adman/);
    });

    test('o modo substituir vale para linha da Adman e para lançamento que já substitui', () => {
        assert.match(fonte, /const substituir = fonte === 'adman' \|\| !!m\?\.substitui_adman/);
        assert.match(fonte, /const valorAdman = m\?\.valor_adman \?\? \(fonte === 'adman' \? empresa\?\.faturamento : null\)/);
    });

    test('o motivo é obrigatório e o pedido vai para o servidor', () => {
        assert.match(fonte, /if \(substituir && !obs\.trim\(\)\) \{ setErro\('Diga por que este valor substitui o da Adman\.'\)/);
        assert.match(fonte, /substituir_adman: substituir/);
        assert.match(fonte, /Por que substituir a Adman\? \(obrigatório\)/);
    });

    test('o formulário mostra o valor da Adman ao lado', () => {
        assert.match(fonte, /Adman: <span[^>]*>\{formatCurrency\(valorAdman\)\}<\/span>/);
    });

    test('o selo diz que o manual está no lugar da Adman', () => {
        assert.match(fonte, /Vale no lugar da Adman, que tem \$\{formatCurrency\(m\.valor_adman \?\? 0\)\} neste mês\./);
    });
});
