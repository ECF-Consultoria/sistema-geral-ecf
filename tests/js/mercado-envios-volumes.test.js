import test from 'node:test';
import assert from 'node:assert/strict';
import { analisarEmbalagem, motivosDoVolume } from '../../resources/js/Pages/Mlb/components/mercadoEnvios.js';
import { lerSemComentarios } from './_fonte.js';

// ═══════════════════════════════════════════════════════════════════════
// TKT-0053 — volumes da embalagem e limites do Mercado Envios na Planilha
// de Produtos (tela do cliente). Mesma regra do servidor
// (MlbImplementacao::produtosParaMe1): mudou lá, muda aqui.
// ═══════════════════════════════════════════════════════════════════════

const prod = (emb = {}, extras) => ({
    altura_emb: '40', largura_emb: '40', prof_emb: '40', peso_emb_kg: '5', ...emb,
    ...(extras ? { volumes_extras: extras } : {}),
});

test('cabe no Mercado Envios: sem motivo, não vai por ME1', () => {
    const r = analisarEmbalagem(prod());
    assert.equal(r.vaiPorMe1, false);
    assert.deepEqual(r.motivos, [[]]);
});

test('limites exatos não passam (200 cm, 300 cm nos 2 maiores, 50 kg)', () => {
    assert.deepEqual(motivosDoVolume({ altura: '200', largura: '100', prof: '100', peso: '50' }), []);
    assert.deepEqual(motivosDoVolume({ altura: '150', largura: '150', prof: '150', peso: '1' }), []);
});

test('cada limite tem o seu motivo, com vírgula decimal', () => {
    assert.deepEqual(motivosDoVolume({ altura: '10', largura: '10', prof: '10', peso: '50,5' }), ['peso acima de 50 kg']);
    assert.deepEqual(motivosDoVolume({ altura: '201', largura: '10', prof: '10', peso: '1' }), ['lado acima de 200 cm']);
    assert.deepEqual(motivosDoVolume({ altura: '160', largura: '150', prof: '10', peso: '1' }), ['soma dos 2 maiores lados acima de 300 cm']);
});

test('2 volumes = ME1, e o volume extra mostra o motivo', () => {
    const r = analisarEmbalagem(prod({}, [{ altura: '30', largura: '30', prof: '30', peso: '3' }]));
    assert.equal(r.vaiPorMe1, true);
    assert.equal(r.contados, 2);
    assert.deepEqual(r.motivos[0], []);
    assert.deepEqual(r.motivos[1], ['mais de 1 volume por produto']);
});

test('volume extra ainda vazio não conta', () => {
    const r = analisarEmbalagem(prod({}, [{ altura: '', largura: '', prof: '', peso: '' }]));
    assert.equal(r.vaiPorMe1, false);
    assert.equal(r.contados, 1);
});

test('a tela tem o "+ Adicionar volume", o remover e o aviso ao cliente', () => {
    const tela = lerSemComentarios('resources/js/Pages/Mlb/ImplementacaoPublica.jsx');
    assert.match(tela, /\+ Adicionar volume/);
    assert.match(tela, /Remover volume/);
    assert.match(tela, /Este produto vai ser enviado por ME1\. Pode seguir preenchendo: a equipe ECF cuida da configuração do envio\./);
    assert.match(tela, /g\.titulo === 'Medidas da embalagem' \? \(\s*<MedidasEmbalagem/);
});

test('o painel tem a coluna, fechada (sem criar valor) e com a origem embaixo', () => {
    const painel = lerSemComentarios('resources/js/Pages/Polos/Painel.jsx');
    const celula = painel.match(/\n\s*integracao_me1: <td[\s\S]*?<\/td>,/);
    assert.ok(celula, 'célula integracao_me1 não encontrada');
    assert.match(celula[0], /criavel=\{false\}/);
    assert.match(celula[0], /<OrigemIntegracaoMe1 e=\{e\} \/>/);
    assert.match(painel, /label: 'Integração anúncios ME1'/);
    assert.match(painel, /alterado manualmente/);
});
