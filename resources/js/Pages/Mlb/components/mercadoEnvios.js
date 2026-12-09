// ═══════════════════════════════════════════════════════════════════════
// Limites do Mercado Envios Coleta para as MEDIDAS DA EMBALAGEM (TKT-0053).
//
// Espelho de MlbImplementacao::volumesDaEmbalagem / motivosDoVolume /
// produtosParaMe1 no servidor: a tela do cliente avisa na hora, o servidor
// decide o ME1 e a "Integração anúncios ME1" do Painel Polos. Mudou aqui,
// muda lá (e vice-versa).
//
// Por volume: peso até 50 kg, maior lado até 200 cm, soma dos dois maiores
// lados até 300 cm. E só 1 volume por produto: 2+ volumes = ME1.
// ═══════════════════════════════════════════════════════════════════════

export const ME_LADO_MAX_CM = 200;
export const ME_SOMA_MAX_CM = 300;
export const ME_PESO_MAX_KG = 50;

const CAMPOS_VOLUME = ['altura', 'largura', 'prof', 'peso'];

/** Medida digitada (vírgula ou ponto) em número; vazio ou inválido = 0. */
export function medida(v) {
    const s = String(v ?? '').trim();
    if (s === '') return 0;
    const n = parseFloat(s.replace(',', '.'));
    return Number.isNaN(n) ? 0 : n;
}

export function volumePreenchido(v) {
    return CAMPOS_VOLUME.some((k) => String(v?.[k] ?? '').trim() !== '');
}

/** Volume 1 = campos de sempre (altura_emb…); do 2º em diante, `volumes_extras`. */
export function volumesDoProduto(p) {
    const extras = Array.isArray(p?.volumes_extras) ? p.volumes_extras : [];
    return [
        { altura: p?.altura_emb, largura: p?.largura_emb, prof: p?.prof_emb, peso: p?.peso_emb_kg },
        ...extras,
    ];
}

/** O que o volume passa dos limites (lista vazia = cabe no Mercado Envios). */
export function motivosDoVolume(v) {
    const lados = [medida(v?.altura), medida(v?.largura), medida(v?.prof)].sort((a, b) => b - a);
    const motivos = [];
    if (medida(v?.peso) > ME_PESO_MAX_KG) motivos.push(`peso acima de ${ME_PESO_MAX_KG} kg`);
    if (lados[0] > ME_LADO_MAX_CM) motivos.push(`lado acima de ${ME_LADO_MAX_CM} cm`);
    if (lados[0] + lados[1] > ME_SOMA_MAX_CM) motivos.push(`soma dos 2 maiores lados acima de ${ME_SOMA_MAX_CM} cm`);
    return motivos;
}

/**
 * Para a tela: o motivo de cada volume (na ordem de volumesDoProduto), quantos volumes
 * contam (extra vazio não conta) e se o produto vai por ME1.
 */
export function analisarEmbalagem(p) {
    const volumes = volumesDoProduto(p);
    const contados = 1 + volumes.slice(1).filter(volumePreenchido).length;
    const motivos = volumes.map((v, i) => {
        const m = motivosDoVolume(v);
        if (i > 0 && contados >= 2 && volumePreenchido(v)) m.unshift('mais de 1 volume por produto');
        return m;
    });
    return { motivos, contados, vaiPorMe1: contados >= 2 || motivos.some((m) => m.length > 0) };
}
