import test from 'node:test';
import assert from 'node:assert/strict';
import { lerSemComentarios } from './_fonte.js';

// ═══════════════════════════════════════════════════════════════════════
// TKT-0050 — Central de Promoção, ME1 e Places marcados pelo Mercado Livre.
//
// O cabeçalho leva ⟳ (com a explicação no title) e a célula mostra o selo
// "automático" quando a leitura do dia confirmou. O select segue editável:
// os outros valores (Solicitado, Em contratação...) continuam manuais.
// ═══════════════════════════════════════════════════════════════════════

const painel = lerSemComentarios('resources/js/Pages/Polos/Painel.jsx');

for (const campo of ['central_promocao', 'me1', 'places']) {
    test(`a coluna ${campo} tem ⟳ no cabeçalho e a explicação`, () => {
        const col = painel.match(new RegExp(String.raw`\n\s*${campo}:\s*\{ key: '${campo}'[^\n]*`));
        assert.ok(col, `coluna ${campo} não encontrada`);
        assert.match(col[0], /label: '[^']*⟳'/);
        assert.match(col[0], new RegExp(String.raw`dica: DICA_AUTO_ML\.${campo}`));
    });

    test(`a célula ${campo} segue editável e mostra o selo só com a confirmação do ML`, () => {
        const celula = painel.match(new RegExp(String.raw`\n\s*${campo}: <td[\s\S]*?<\/td>,`));
        assert.ok(celula, `célula ${campo} não encontrada em LinhaPainel`);
        assert.match(celula[0], new RegExp(String.raw`<EditSelect e=\{e\} campo="${campo}"`));
        assert.match(celula[0], new RegExp(String.raw`\{e\.auto_ml\?\.${campo} && <SeloAutomaticoMl`));
    });
}

test('o cabeçalho mostra a explicação da coluna', () => {
    const th = painel.match(/function ThFiltro\([\s\S]*?\n\}/);
    assert.match(th[0], /title=\{col\.dica\}/);
});
