import { useCallback, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { cn } from '@/lib/utils';
import { STATUS_META } from './statusMeta';

/**
 * "Empresas fora da meta" — o quadro de baixo à esquerda do Modo TV, tela Faturamento
 * (TKT-0044, no lugar do faturamento × meta por polo). Referência visual: o artefato da
 * Débora de 30/11; tudo vem do banco por /mlb/polos-painel/fora-da-meta (ForaDaMetaPolos).
 *
 * 5 empresas por página, troca sozinha a cada 1 hora com fade. A lista é recarregada junto
 * com o resto da parede (`recarga` muda a cada atualização do Modo TV) sem voltar à página 1.
 * Fontes em clamp(min, min(vw, vh), max): a TV também roda em 960×600 CSS px (zoom do
 * aparelho), e o quadro tem altura fixa — 5 linhas nunca rolam. Quando uma página não cabe
 * (TV, notebook), ela passa ao modo compacto: fase · polo · responsável sobe para a linha do nome.
 */

const POR_PAGINA = 5;
const CICLO_MS   = 60 * 60 * 1000;
const FADE_MS    = 500;

// Pisos em ~metade do valor de 1920×1080: a 960×600 a lista sai na mesma proporção que
// em 1080p (mesmo tamanho físico na TV). Pisos maiores estouravam a linha lá.
const F = {
    rotulo:  'clamp(0.8rem, min(1.25vw, 2.2vh), 1.5rem)',
    selo:    'clamp(0.5rem, min(0.95vw, 1.7vh), 1.15rem)',
    nome:    'clamp(0.7rem, min(1.25vw, 2.2vh), 1.6rem)',
    sub:     'clamp(0.5rem, min(0.85vw, 1.5vh), 1.05rem)',
    num:     'clamp(0.5rem, min(0.9vw, 1.6vh), 1.1rem)',
    tag:     'clamp(0.45rem, min(0.75vw, 1.35vh), 0.95rem)',
    barra:   'clamp(4px, min(0.6vw, 1.1vh), 12px)',
    vao:     'clamp(2px, min(0.3vw, 0.55vh), 6px)',   // entre as linhas de texto de uma empresa
    margem:  'clamp(2px, min(0.33vw, 0.6vh), 7px)',   // acima/abaixo de cada empresa
    respiro: 'clamp(4px, min(0.42vw, 0.75vh), 8px)',  // entre os blocos do quadro
};

// Paleta das etiquetas, a mesma da referência.
const TAG = {
    zero:   { bg: '#3a1212', fg: '#fca5a5' },
    rep:    { bg: '#3a1212', fg: '#fca5a5' },
    churn:  { bg: '#3a1212', fg: '#fca5a5' },
    bonus:  { bg: '#2b2700', fg: '#fff27a' },
    sobra:  { bg: '#2b2700', fg: '#fff27a' },
    ads:    { bg: '#0f2a3d', fg: '#93d4ff' },
    auth:   { bg: '#2a1540', fg: '#d8b4fe' },
    cp:     { bg: '#0e2e1c', fg: '#86efac' },
    cad:    { bg: '#3a2610', fg: '#fdc98a' },
    poucos: { bg: '#3a2610', fg: '#fdc98a' },
};
const TAG_PADRAO = { bg: '#1f1f23', fg: '#f4f4f5' };

const brl = (v) => `R$ ${Math.round(Number(v) || 0).toLocaleString('pt-BR')}`;
const plural = (n, um, varios) => `${n} ${n === 1 ? um : varios}`;

function Etiqueta({ chave, children }) {
    const c = TAG[chave] ?? TAG_PADRAO;
    return (
        <span className="min-w-0 shrink truncate rounded-[5px] px-[0.6em] py-[0.2em] font-semibold leading-[1.2]"
              style={{ background: c.bg, color: c.fg, fontSize: F.tag }}>{children}</span>
    );
}

function LinhaAnalista({ a }) {
    if (!a) return null;
    const ok = a.tipo === 'ok';
    return (
        <div className="flex min-w-0" style={{ marginLeft: '1.1em', fontSize: F.tag }}>
            <span className="min-w-0 truncate rounded-[5px] border px-[0.6em] py-[0.2em] font-semibold leading-[1.2]"
                  style={ok
                      ? { borderColor: '#2f6f4a', color: '#bbf7d0', background: '#0b1f14' }
                      : { borderColor: '#5a4a00', color: '#fde68a', background: '#1a1600' }}>
                <b className="text-white">{a.autor}{ok && a.em ? ` ${a.em}` : ''}</b>
                {' — '}
                {ok ? a.texto : `tarefa atrasada há ${plural(a.dias, 'dia', 'dias')}, sem registro`}
            </span>
        </div>
    );
}

/**
 * Uma empresa. `compacto` (a página não coube): fase · polo · responsável sobe para a linha do
 * nome. O `my-auto` centraliza sem perder o topo: se ainda faltar altura, o corte é embaixo
 * (linha do analista), nunca no nome — `justify-center` cortava os dois lados.
 */
function Linha({ e, compacto = false }) {
    const cor = STATUS_META[e.status]?.cor ?? '#ffe600';
    const pct = Math.max(0, Math.min(100, Number(e.pct) || 0));
    const visiveis = e.motivos.slice(0, 4);
    const resto = e.motivos.length - visiveis.length;
    const sub = [e.fase, e.polo, e.responsavel].filter(Boolean).join(' · ');

    return (
        <div className="flex min-h-0 flex-col overflow-hidden border-t border-white/[0.07]" style={{ paddingTop: F.margem, paddingBottom: F.margem }}>
            <div className="my-auto flex min-w-0 flex-col" style={{ gap: F.vao }}>
                <div className="grid min-w-0 items-center gap-x-[18px]" style={{ gridTemplateColumns: 'minmax(0, 1.15fr) minmax(0, 1fr)' }}>
                    <div className="min-w-0">
                        <div className="flex min-w-0 items-baseline gap-[0.45em] font-bold leading-[1.15] text-white" style={{ fontSize: F.nome }}>
                            <i className="shrink-0 self-center rounded-full" style={{ width: '0.5em', height: '0.5em', background: cor }} />
                            <span className={cn('truncate', compacto && sub && 'max-w-[65%] shrink-0')} title={e.nome}>{e.nome}</span>
                            {compacto && sub && <span className="min-w-0 flex-1 truncate font-normal text-white/45" style={{ fontSize: F.sub }}>{sub}</span>}
                        </div>
                        {!compacto && sub && <div className="truncate leading-[1.25] text-white/45" style={{ fontSize: F.sub, marginLeft: '1.7em' }}>{sub}</div>}
                    </div>
                    <div className="min-w-0">
                        <div className="w-full overflow-hidden rounded-full bg-white/[0.08]" style={{ height: F.barra }}>
                            <div className="h-full rounded-full" style={{ width: `${pct}%`, background: cor }} />
                        </div>
                        <div className="mt-[0.3em] flex justify-between gap-[10px] whitespace-nowrap font-display font-semibold leading-none tabular-nums text-white/45"
                             style={{ fontSize: F.num }}>
                            <span className="truncate"><b className="text-white">{brl(e.faturamento)}</b> de {brl(e.meta)} · {Math.round(Number(e.pct) || 0)}%</span>
                            <span className="shrink-0">faltam <b className="text-white">{brl(e.falta)}</b></span>
                        </div>
                    </div>
                </div>
                {(visiveis.length > 0 || resto > 0) && (
                    <div className="flex min-w-0 items-center gap-[6px] overflow-hidden" style={{ marginLeft: '1.1em' }}>
                        {visiveis.map((m, i) => <Etiqueta key={`${m.chave}-${i}`} chave={m.chave}>{m.texto}</Etiqueta>)}
                        {resto > 0 && <Etiqueta chave="mais">+{resto}</Etiqueta>}
                    </div>
                )}
                <LinhaAnalista a={e.analista} />
            </div>
        </div>
    );
}

export default function EmpresasForaDaMetaTV({ mes = null, recarga = 0 }) {
    const [dados, setDados] = useState(null);
    const [erro, setErro]   = useState(false);

    // Busca com a parede: a cada atualização do Modo TV. Falha mantém a última lista boa.
    useEffect(() => {
        let vivo = true;
        fetch(route('mlb.polos-painel.fora-da-meta', mes ? { mes } : {}), { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(new Error(String(r.status)))))
            .then((d) => { if (vivo) { setDados(d); setErro(!!d?.erro && !(d?.empresas?.length)); } })
            .catch(() => { if (vivo) setErro(true); });
        return () => { vivo = false; };
    }, [mes, recarga]);

    const lista   = dados?.empresas ?? [];
    const resumo  = dados?.resumo ?? { total: 0, em_progresso: 0, nao: 0, com_acao: 0 };
    const paginas = Math.max(1, Math.ceil(lista.length / POR_PAGINA));

    const [pagina, setPagina]   = useState(0);
    const [inicio, setInicio]   = useState(() => Date.now());
    const [agora, setAgora]     = useState(() => Date.now());
    const [sumindo, setSumindo] = useState(false);
    const trocando = useRef(false);

    // A lista pode encolher numa recarga: a página atual nunca passa da última.
    useEffect(() => { if (pagina >= paginas) setPagina(0); }, [pagina, paginas]);

    useEffect(() => {
        const id = setInterval(() => setAgora(Date.now()), 15_000);
        return () => clearInterval(id);
    }, []);

    const trocar = useCallback(() => {
        if (trocando.current) return;
        trocando.current = true;
        setSumindo(true);
        setTimeout(() => {
            setPagina((p) => (p + 1) % paginas);
            setInicio(Date.now());
            setAgora(Date.now());
            setSumindo(false);
            trocando.current = false;
        }, FADE_MS);
    }, [paginas]);

    // Densidade por página: tenta o desenho de 1080p; se alguma linha transborda (TV a
    // 960×600, notebook), a página inteira vai para o compacto. Reavalia ao trocar de página,
    // ao recarregar e quando a altura do quadro muda. Tudo antes da pintura: não pisca.
    const temLista = lista.length > 0;
    const refLista = useRef(null);
    const [altura, setAltura]       = useState(0);
    const [compacto, setCompacto]   = useState(false);
    useEffect(() => {
        const el = refLista.current;
        if (!el || typeof ResizeObserver === 'undefined') return undefined;
        const ro = new ResizeObserver(([en]) => setAltura(Math.round(en.contentRect.height)));
        ro.observe(el);
        return () => ro.disconnect();
    }, [temLista]);
    useLayoutEffect(() => { setCompacto(false); }, [pagina, dados, altura]);
    useLayoutEffect(() => {
        const el = refLista.current;
        if (compacto || !el) return;
        if ([...el.children].some((linha) => linha.scrollHeight > linha.clientHeight + 1)) setCompacto(true);
    });

    const decorrido = Math.max(0, agora - inicio);
    useEffect(() => {
        if (paginas > 1 && decorrido >= CICLO_MS) trocar();
    }, [paginas, decorrido, trocar]);

    const faltaMin  = Math.max(0, Math.ceil((CICLO_MS - decorrido) / 60_000));
    const progresso = paginas > 1 ? Math.min(100, (decorrido / CICLO_MS) * 100) : 100;
    const visiveis  = lista.slice(pagina * POR_PAGINA, pagina * POR_PAGINA + POR_PAGINA);

    return (
        <div className="flex h-full min-h-0 flex-col">
            <div className="flex shrink-0 items-baseline justify-between gap-[12px]">
                <h2 className="uppercase leading-none tracking-[0.14em] text-white/45" style={{ fontSize: F.rotulo }}>Empresas fora da meta</h2>
                {lista.length > 0 && (
                    <span className="tabular-nums leading-none text-white/35" style={{ fontSize: F.rotulo }}>Página {pagina + 1} de {paginas}</span>
                )}
            </div>

            {/* Uma linha só: quebrar em duas roubava altura das 5 empresas na TV. Sem espaço,
                o último selo encurta com reticências. */}
            <div className="flex shrink-0 gap-[8px] overflow-hidden whitespace-nowrap" style={{ fontSize: F.selo, marginTop: F.respiro }}>
                <span className="shrink-0 rounded-[6px] border border-ecf-yellow bg-ecf-yellow px-[0.7em] py-[0.1em] font-semibold uppercase tracking-[0.12em] text-black">
                    {plural(resumo.total, 'empresa', 'empresas')}
                </span>
                <span className="shrink-0 rounded-[6px] border border-white/[0.12] px-[0.7em] py-[0.1em] font-semibold uppercase tracking-[0.12em]" style={{ color: STATUS_META['Em progresso'].cor }}>
                    {resumo.em_progresso} em progresso
                </span>
                <span className="shrink-0 rounded-[6px] border border-white/[0.12] px-[0.7em] py-[0.1em] font-semibold uppercase tracking-[0.12em]" style={{ color: STATUS_META['Não'].cor }}>
                    {resumo.nao} não
                </span>
                <span className="min-w-0 truncate rounded-[6px] border border-white/[0.12] px-[0.7em] py-[0.1em] font-semibold uppercase tracking-[0.12em]" style={{ color: '#86efac' }}>
                    {resumo.com_acao} com ação do Analista de Conta
                </span>
            </div>

            {dados === null || lista.length === 0 ? (
                <p className="m-auto text-center text-white/35" style={{ fontSize: F.nome }}>
                    {dados === null
                        ? (erro ? 'Não foi possível carregar a lista.' : 'Carregando…')
                        : (dados.erro ?? 'Nenhuma empresa fora da meta.')}
                </p>
            ) : (
                <div ref={refLista} className={cn('grid min-h-0 flex-1 transition-opacity motion-reduce:transition-none', sumindo ? 'opacity-0' : 'opacity-100')}
                     style={{ marginTop: F.respiro, gridTemplateRows: `repeat(${POR_PAGINA}, minmax(0, 1fr))`, transitionDuration: `${FADE_MS}ms` }}>
                    {visiveis.map((e) => <Linha key={e.id ?? e.nome} e={e} compacto={compacto} />)}
                </div>
            )}

            {lista.length > 0 && (
                <div className="flex shrink-0 items-center gap-[12px]" style={{ marginTop: F.respiro }}>
                    <div className="h-[4px] flex-1 overflow-hidden rounded-full bg-white/[0.08]">
                        <div className="h-full rounded-full bg-ecf-yellow transition-[width] duration-1000" style={{ width: `${progresso}%` }} />
                    </div>
                    <span className="whitespace-nowrap font-display font-semibold uppercase tracking-[0.08em] text-white/45" style={{ fontSize: F.selo }}>
                        {paginas > 1 ? `Troca em ${faltaMin} min` : 'Página única'}
                    </span>
                </div>
            )}
        </div>
    );
}
