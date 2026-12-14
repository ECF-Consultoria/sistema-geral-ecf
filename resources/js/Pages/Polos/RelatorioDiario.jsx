import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router } from '@inertiajs/react';
import { ChevronDown, ChevronRight, Info, MessageCircle } from 'lucide-react';
import { cn } from '@/lib/utils';

// Cor de cada tipo do "o que foi feito" — o mesmo chip da legenda e da lista.
const COR_TIPO = {
    revisao:    'bg-sky-500/10 text-sky-300 border-sky-500/25',
    comentario: 'bg-white/[0.05] text-white/65 border-white/[0.12]',
    reuniao:    'bg-emerald-500/10 text-emerald-300 border-emerald-500/25',
    ads:        'bg-blue-500/10 text-blue-300 border-blue-500/25',
    ppa:        'bg-violet-500/10 text-violet-300 border-violet-500/25',
    pendencia:  'bg-amber-400/10 text-amber-300 border-amber-400/25',
    cp:         'bg-teal-500/10 text-teal-300 border-teal-500/25',
    chamado:    'bg-rose-500/10 text-rose-300 border-rose-500/25',
};

// Atraso (pedido do ticket): vermelho 3 dias ou mais, laranja 1 a 2, amarelo o que venceu no dia.
const corAtraso = (dias) => (dias >= 3
    ? 'bg-red-500/15 text-red-300 border-red-500/30'
    : dias >= 1 ? 'bg-orange-500/15 text-orange-300 border-orange-500/30'
        : 'bg-ecf-yellow/15 text-ecf-yellow border-ecf-yellow/30');

const textoAtraso = (dias) => (dias === 0 ? 'venceu no dia' : dias === 1 ? '1 dia' : `${dias} dias`);

// Barra da pessoa: verde a partir de 85% feito, amarela de 50%, vermelha abaixo.
const corBarra = (pct) => (pct >= 85 ? 'bg-emerald-500' : pct >= 50 ? 'bg-ecf-yellow' : 'bg-red-500');

// Espera em texto curto: "< 1 min", "9 min", "2h05".
const fmtEspera = (seg) => {
    if (seg === null || seg === undefined) return '—';
    if (seg < 60) return '< 1 min';
    if (seg < 3600) return `${Math.round(seg / 60)} min`;
    const h = Math.floor(seg / 3600);
    const m = Math.round((seg % 3600) / 60);
    return m === 60 ? `${h + 1}h00` : `${h}h${String(m).padStart(2, '0')}`;
};

const ACAO_WHATSAPP = { assumiu: 'Assumiu', passou: 'Passou para', encerrou: 'Encerrou sem atender' };

const iniciais = (nome) => nome.split(/\s+/).filter(Boolean).slice(0, 2).map((p) => p[0]).join('').toUpperCase() || '?';

/**
 * Polos/RelatorioDiario — o relatório diário da equipe dos Polos (TKT-0056): o que cada pessoa
 * devia fazer no dia, o que fez e o que ficou para trás. Tudo vem dos registros do sistema
 * (RelatorioDiarioPolos): a agenda e a fila de revisão, a fila do Analista de Conta, os
 * comentários, a reunião do mês, o ADS marcado à mão e as tarefas de PPA. A fila do WhatsApp dos
 * Polos (TKT-0057) vem da Digisac em `whatsapp`, que chega depois da página (prop adiada).
 */
export default function RelatorioDiario({ relatorio, whatsapp }) {
    const { dia, resumo, pessoas, atrasos, tipos } = relatorio;
    const [aba, setAba]           = useState('equipe');
    const [quem, setQuem]         = useState('todos');
    const [quemWpp, setQuemWpp]   = useState('todos');
    const [abertas, setAbertas]   = useState(() => new Set());
    const [carregando, setCarregando] = useState(false);

    const irPara = (iso) => router.get(route('mlb.polos-painel.relatorio-diario'), iso === dia.hoje_iso ? {} : { dia: iso }, {
        preserveScroll: true, onStart: () => setCarregando(true), onFinish: () => setCarregando(false),
    });

    const alternar = (chave) => setAbertas((s) => {
        const n = new Set(s);
        n.has(chave) ? n.delete(chave) : n.add(chave);
        return n;
    });

    // Filtro "Quem" da aba de atrasos: uma opção por pessoa que tem atraso, com o número dela.
    const porPessoa = useMemo(() => {
        const m = new Map();
        atrasos.forEach((a) => {
            const atual = m.get(a.responsavel.chave) ?? { chave: a.responsavel.chave, nome: a.responsavel.nome, total: 0 };
            atual.total += 1;
            m.set(a.responsavel.chave, atual);
        });
        return [...m.values()].sort((a, b) => b.total - a.total || a.nome.localeCompare(b.nome));
    }, [atrasos]);
    const listaAtrasos = quem === 'todos' ? atrasos : atrasos.filter((a) => a.responsavel.chave === quem);

    const noDia = dia.hoje ? 'hoje' : 'no dia';

    // A meta do WhatsApp vai na primeira linha da pessoa na aba Equipe (casada pelo e-mail).
    const wppPorUsuario = useMemo(() => {
        const m = new Map();
        (whatsapp?.disponivel ? whatsapp.pessoas : []).forEach((w) => { if (w.user_id) m.set(w.user_id, w); });
        return m;
    }, [whatsapp]);
    const primeiraLinha = useMemo(() => {
        const vistos = new Set();
        return new Set(pessoas.filter((p) => (vistos.has(p.id) ? false : (vistos.add(p.id), true))).map((p) => p.chave));
    }, [pessoas]);

    return (
        <AppLayout title="Relatório diário">
            <Head title="Relatório diário" />

            <div className="mx-auto max-w-[1100px] space-y-5">
                {/* Cabeçalho e dia */}
                <div className="flex flex-wrap items-end justify-between gap-3">
                    <div className="flex flex-col gap-1">
                        <h1 className="font-display text-2xl font-extrabold tracking-tight text-white">Relatório diário</h1>
                        <p className="text-sm text-white/50">
                            <span className="font-semibold text-ecf-yellow">{dia.dia_semana}, {dia.data}</span>
                            {dia.ciclo && <> · {dia.ciclo}</>}
                            {' '}· previsto x feito, puxado da agenda, das filas e dos registros do sistema
                        </p>
                    </div>
                    <div className="flex items-center gap-1.5">
                        <span className="mr-1 text-[10px] font-semibold uppercase tracking-wider text-white/35">Dia</span>
                        <input type="date" value={dia.iso} min={dia.primeiro_iso} max={dia.hoje_iso} aria-label="Escolher o dia"
                               onChange={(ev) => ev.target.value && irPara(ev.target.value)}
                               className="rounded-lg border border-white/[0.1] bg-ecf-card px-2 py-1 text-xs text-white/85 outline-none [color-scheme:dark] focus:border-ecf-yellow/40" />
                        <BotaoDia ativo={dia.iso === dia.ontem_iso} onClick={() => irPara(dia.ontem_iso)}>{dia.ontem_rotulo}</BotaoDia>
                        <BotaoDia ativo={dia.hoje} onClick={() => irPara(dia.hoje_iso)}>Hoje</BotaoDia>
                    </div>
                </div>

                <div className={cn('space-y-5 transition-opacity', carregando && 'opacity-50')}>
                    {/* Números */}
                    <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                        <Numero rotulo={`Previstas ${noDia}`} valor={resumo.previstas} />
                        <Numero rotulo="Feitas" valor={resumo.feitas} cor="text-emerald-400"
                                extra={resumo.pct !== null ? `· ${resumo.pct}%` : null} />
                        <button type="button" onClick={() => setAba('atrasos')}
                                className={cn('rounded-xl border px-4 py-3 text-left transition',
                                    resumo.para_tras > 0 ? 'border-red-500/40 bg-red-500/[0.06] hover:bg-red-500/[0.1]' : 'border-white/[0.08] bg-white/[0.02] hover:bg-white/[0.04]')}>
                            <p className={cn('text-[10px] font-semibold uppercase tracking-wider', resumo.para_tras > 0 ? 'text-red-300' : 'text-white/40')}>Ficaram para trás</p>
                            <p className="mt-1 flex items-baseline gap-2">
                                <span className={cn('font-display text-2xl font-extrabold tabular-nums', resumo.para_tras > 0 ? 'text-red-400' : 'text-white/90')}>{resumo.para_tras}</span>
                                <span className={cn('text-[12px] font-semibold', resumo.para_tras > 0 ? 'text-red-300' : 'text-white/45')}>ver atrasos ›</span>
                            </p>
                        </button>
                    </div>

                    {dia.fim_de_semana && (
                        <Aviso>Fim de semana: não há fila de revisão. Aparece só o que foi feito e o que o Analista de Conta tinha planejado.</Aviso>
                    )}

                    {/* Abas */}
                    <div className="flex flex-wrap items-center gap-1.5 border-b border-white/[0.08] pb-3">
                        <BotaoAba ativo={aba === 'equipe'} onClick={() => setAba('equipe')}>Equipe {noDia}</BotaoAba>
                        <BotaoAba ativo={aba === 'atrasos'} onClick={() => setAba('atrasos')}>
                            Atrasos e pendências
                            {atrasos.length > 0 && <span className="ml-1.5 rounded-full bg-red-500 px-1.5 text-[10.5px] font-bold tabular-nums text-white">{atrasos.length}</span>}
                        </BotaoAba>
                        <BotaoAba ativo={aba === 'whatsapp'} onClick={() => setAba('whatsapp')}>
                            <MessageCircle size={13} className="mr-1.5" /> WhatsApp 9918
                            {whatsapp?.disponivel && whatsapp.resumo.esperando_acima > 0 && (
                                <span className="ml-1.5 rounded-full bg-red-500 px-1.5 text-[10.5px] font-bold tabular-nums text-white"
                                      title="Sellers esperando há mais de 15 minutos">{whatsapp.resumo.esperando_acima}</span>
                            )}
                        </BotaoAba>
                    </div>

                    {aba === 'equipe' ? (
                        <div className="space-y-2.5">
                            {pessoas.length === 0 && <Vazio>Ninguém com fila de revisão ou pendência do Analista de Conta neste dia.</Vazio>}
                            {pessoas.map((p) => (
                                <Pessoa key={p.chave} p={p} tipos={tipos} aberta={abertas.has(p.chave)} onAlternar={() => alternar(p.chave)}
                                        onVerAtrasos={() => { setQuem(p.chave); setAba('atrasos'); }}
                                        wpp={primeiraLinha.has(p.chave) ? wppPorUsuario.get(p.id) : null}
                                        onVerWhatsapp={() => { setQuemWpp(wppPorUsuario.get(p.id)?.digisac_id ?? 'todos'); setAba('whatsapp'); }} />
                            ))}
                        </div>
                    ) : aba === 'whatsapp' ? (
                        <FilaWhatsapp w={whatsapp} quem={quemWpp} setQuem={setQuemWpp} />
                    ) : (
                        <div className="space-y-3">
                            {porPessoa.length > 0 && (
                                <div className="flex flex-wrap items-center gap-1.5">
                                    <span className="mr-1 text-[10px] font-semibold uppercase tracking-wider text-white/35">Quem</span>
                                    <Filtro ativo={quem === 'todos'} onClick={() => setQuem('todos')}>Todos <span className="tabular-nums opacity-70">{atrasos.length}</span></Filtro>
                                    {porPessoa.map((p) => (
                                        <Filtro key={p.chave} ativo={quem === p.chave} onClick={() => setQuem(p.chave)}>
                                            {p.nome} <span className="tabular-nums opacity-70">{p.total}</span>
                                        </Filtro>
                                    ))}
                                </div>
                            )}
                            {listaAtrasos.length === 0 ? (
                                <Vazio>Nada ficou para trás {dia.hoje ? 'até agora' : 'neste dia'}.</Vazio>
                            ) : (
                                <div className="overflow-x-auto rounded-2xl border border-white/[0.08] bg-ecf-card">
                                    <table className="w-full text-[12.5px]">
                                        <thead>
                                            <tr className="border-b border-white/[0.06] text-left text-[10px] uppercase tracking-wider text-white/35">
                                                <th className="px-4 py-2.5 font-semibold">Empresa</th>
                                                <th className="px-3 py-2.5 font-semibold">Responsável</th>
                                                <th className="px-3 py-2.5 font-semibold">O que estava previsto</th>
                                                <th className="px-3 py-2.5 font-semibold">Previsto para</th>
                                                <th className="px-4 py-2.5 font-semibold">Atraso</th>
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-white/[0.05]">
                                            {listaAtrasos.map((a) => (
                                                <tr key={a.chave} className="hover:bg-white/[0.02]">
                                                    <td className="px-4 py-2.5 font-semibold text-white">
                                                        <LinkDoAtraso a={a} />
                                                    </td>
                                                    <td className="px-3 py-2.5 text-white/70">{a.responsavel.nome}</td>
                                                    <td className="px-3 py-2.5 text-white/70" title={a.detalhe ?? undefined}>{a.previsto}</td>
                                                    <td className="px-3 py-2.5 tabular-nums text-white/60">{a.previsto_para ?? 'sem dia'}</td>
                                                    <td className="px-4 py-2.5">
                                                        <span className={cn('inline-flex rounded-full border px-2 py-0.5 text-[10.5px] font-semibold tabular-nums', corAtraso(a.dias))}>
                                                            {textoAtraso(a.dias)}
                                                        </span>
                                                    </td>
                                                </tr>
                                            ))}
                                        </tbody>
                                    </table>
                                </div>
                            )}
                        </div>
                    )}

                    <p className="text-[11px] leading-relaxed text-white/35">
                        O previsto vem da agenda da Fila de revisão (a fila de cada analista no dia), da lista do dia do Analista de Conta
                        e da agenda da Conferência de CP; o feito, das revisões marcadas, das pendências concluídas e das conferências
                        registradas. Dias anteriores usam a agenda e a carteira de hoje. O WhatsApp 9918 vem do Digisac. Mudanças feitas
                        direto na Adman (orçamento, ROAS, campanha) ainda não ficam registradas no sistema e não aparecem aqui.
                    </p>
                </div>
            </div>
        </AppLayout>
    );
}

function Pessoa({ p, tipos, aberta, onAlternar, onVerAtrasos, wpp, onVerWhatsapp }) {
    const pct = p.previstas > 0 ? Math.round((p.feitas / p.previstas) * 100) : 0;
    const temFeito = p.feito.length > 0;

    return (
        <div className="overflow-hidden rounded-2xl border border-white/[0.08] bg-ecf-card">
            <button type="button" onClick={onAlternar} aria-expanded={aberta}
                    className="flex w-full flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3 text-left transition hover:bg-white/[0.02]">
                <span className="flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-ecf-yellow text-[11px] font-bold text-black">{iniciais(p.nome)}</span>
                <span className="min-w-[10rem] flex-1">
                    <span className="block text-sm font-semibold text-white">{p.nome}</span>
                    <span className="block text-[11.5px] text-white/45">
                        {p.descricao}{p.carteira ? ` · carteira de ${p.carteira}` : ''}
                    </span>
                    {wpp && wpp.conversas > 0 && (
                        <span role="link" tabIndex={0} onClick={(ev) => { ev.stopPropagation(); onVerWhatsapp(); }}
                              onKeyDown={(ev) => { if (ev.key === 'Enter') { ev.stopPropagation(); onVerWhatsapp(); } }}
                              title="Fila do WhatsApp dos Polos (9918): tempo até atender, das 7h às 16h"
                              className={cn('mt-1 inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10.5px] font-semibold',
                                  wpp.meta_batida === false ? 'border-red-500/35 bg-red-500/10 text-red-300 hover:bg-red-500/20'
                                      : 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300 hover:bg-emerald-500/20')}>
                            <MessageCircle size={11} /> WhatsApp: {wpp.sellers} {wpp.sellers === 1 ? 'seller' : 'sellers'}
                            {wpp.media_seg !== null && <> · média {fmtEspera(wpp.media_seg)} (meta 15 min)</>}
                        </span>
                    )}
                </span>
                <span className="w-48">
                    <span className="block text-[12px] text-white/50">
                        <span className="font-display text-base font-extrabold tabular-nums text-white">{p.feitas}</span> de {p.previstas} feitas
                    </span>
                    <span className="mt-1 block h-1.5 overflow-hidden rounded-full bg-white/[0.08]">
                        <span className={cn('block h-full rounded-full', corBarra(pct))} style={{ width: `${p.previstas > 0 ? pct : 0}%` }} />
                    </span>
                </span>
                <span className="flex w-40 flex-wrap items-center justify-end gap-1.5">
                    {p.sem_comentario > 0 && (
                        <span className="rounded-full border border-amber-400/30 bg-amber-400/10 px-2 py-0.5 text-[10.5px] font-semibold text-amber-300"
                              title="Revisões marcadas como feitas sem comentário salvo no dia">
                            {p.sem_comentario} sem comentário
                        </span>
                    )}
                    {p.para_tras > 0 ? (
                        <span role="link" tabIndex={0} onClick={(ev) => { ev.stopPropagation(); onVerAtrasos(); }}
                              onKeyDown={(ev) => { if (ev.key === 'Enter') { ev.stopPropagation(); onVerAtrasos(); } }}
                              className="rounded-full border border-red-500/40 bg-red-500/10 px-2.5 py-0.5 text-[11px] font-semibold text-red-300 hover:bg-red-500/20">
                            {p.para_tras} para trás
                        </span>
                    ) : p.previstas > 0 ? (
                        <span className="rounded-full border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-0.5 text-[11px] font-semibold text-emerald-300">em dia</span>
                    ) : (
                        <span className="text-[11px] text-white/35">nada previsto</span>
                    )}
                </span>
                {aberta ? <ChevronDown size={15} className="text-white/40" /> : <ChevronRight size={15} className="text-white/40" />}
            </button>

            {aberta && (
                <div className="border-t border-white/[0.06] px-4 py-2">
                    {!temFeito ? (
                        <p className="py-3 text-[12px] text-white/35">Nada registrado no sistema neste dia.</p>
                    ) : (
                        <ul className="divide-y divide-white/[0.04]">
                            {p.feito.map((f, i) => (
                                <li key={i} className="flex items-start gap-3 py-2 text-[12.5px]">
                                    <span className="w-10 shrink-0 tabular-nums text-white/40">{f.hora}</span>
                                    <span className="w-44 shrink-0 truncate font-semibold text-white" title={f.empresa?.nome}>{f.empresa?.nome ?? '—'}</span>
                                    <span className={cn('shrink-0 rounded-full border px-2 py-0.5 text-[10.5px] font-semibold', COR_TIPO[f.tipo])}>{tipos[f.tipo] ?? f.tipo_label}</span>
                                    <span className={cn('min-w-0 flex-1 whitespace-pre-line break-words', f.alerta ? 'text-amber-300/90' : 'text-white/70')}>{f.texto}</span>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>
            )}
        </div>
    );
}

/**
 * Aba WhatsApp 9918 (TKT-0057): quem atendeu a fila "Central - Polos" do número 9918, quantos
 * sellers, e quanto tempo o seller esperou até alguém assumir ou passar para o analista (só das
 * 7h às 16h, de segunda a sexta), contra a meta de 15 minutos.
 */
function FilaWhatsapp({ w, quem, setQuem }) {
    if (!w) {
        return <Vazio>Lendo o Digisac…</Vazio>;
    }
    if (!w.disponivel) {
        return <Aviso>{w.erro}</Aviso>;
    }

    const { resumo } = w;
    const meta = `${w.meta_min} min`;
    const lista = quem === 'todos' ? w.conversas : w.conversas.filter((c) => c.por_id === quem);

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                <Numero rotulo="Sellers atendidos" valor={resumo.sellers} extra={`· ${resumo.conversas} ${resumo.conversas === 1 ? 'conversa' : 'conversas'}`} />
                <div className={cn('rounded-xl border px-4 py-3',
                    resumo.meta_batida === false ? 'border-red-500/40 bg-red-500/[0.06]'
                        : resumo.meta_batida ? 'border-emerald-500/35 bg-emerald-500/[0.06]' : 'border-white/[0.08] bg-white/[0.02]')}>
                    <p className="text-[10px] font-semibold uppercase tracking-wider text-white/40">Tempo médio até atender</p>
                    <p className="mt-1 flex items-baseline gap-2">
                        <span className={cn('font-display text-2xl font-extrabold tabular-nums',
                            resumo.meta_batida === false ? 'text-red-400' : resumo.meta_batida ? 'text-emerald-400' : 'text-white/90')}>
                            {fmtEspera(resumo.media_seg)}
                        </span>
                        <span className="text-[12px] font-semibold text-white/45">meta {meta}</span>
                    </p>
                </div>
                <Numero rotulo={`Atendidas em até ${meta}`} valor={resumo.dentro_meta}
                        extra={resumo.na_media > 0 ? `de ${resumo.na_media} · ${resumo.pct_meta}%` : null} />
                {w.hoje ? (
                    <Numero rotulo="Esperando agora" valor={resumo.esperando} cor={resumo.esperando_acima > 0 ? 'text-red-400' : 'text-white/90'}
                            extra={resumo.esperando_acima > 0 ? `· ${resumo.esperando_acima} há mais de ${meta}` : null} />
                ) : (
                    <Numero rotulo="Encerradas sem atender" valor={resumo.encerradas} cor={resumo.encerradas > 0 ? 'text-amber-300' : 'text-white/90'} />
                )}
            </div>

            {w.hoje && w.esperando.length > 0 && (
                <div className="rounded-2xl border border-red-500/25 bg-red-500/[0.04] px-4 py-3">
                    <p className="mb-2 text-[10px] font-semibold uppercase tracking-wider text-red-300">Esperando na fila agora</p>
                    <ul className="divide-y divide-white/[0.04]">
                        {w.esperando.map((e) => (
                            <li key={e.ticket} className="flex items-center gap-3 py-1.5 text-[12.5px]">
                                <span className="w-16 shrink-0 tabular-nums text-white/45">{e.entrada}</span>
                                <span className="min-w-0 flex-1 truncate font-semibold text-white">{e.seller}</span>
                                <Espera seg={e.espera_seg} acima={e.acima_meta} />
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {w.pessoas.length === 0 ? (
                <Vazio>Ninguém atendeu a fila {w.hoje ? 'até agora' : 'neste dia'}.</Vazio>
            ) : (
                <div className="overflow-x-auto rounded-2xl border border-white/[0.08] bg-ecf-card">
                    <table className="w-full text-[12.5px]">
                        <thead>
                            <tr className="border-b border-white/[0.06] text-left text-[10px] uppercase tracking-wider text-white/35">
                                <th className="px-4 py-2.5 font-semibold">Quem atendeu a fila</th>
                                <th className="px-3 py-2.5 text-right font-semibold">Sellers</th>
                                <th className="px-3 py-2.5 font-semibold">Conversas</th>
                                <th className="px-3 py-2.5 text-right font-semibold">Tempo médio</th>
                                <th className="px-3 py-2.5 text-right font-semibold">Maior espera</th>
                                <th className="px-4 py-2.5 text-right font-semibold">Em até {meta}</th>
                            </tr>
                        </thead>
                        <tbody className="divide-y divide-white/[0.05]">
                            {w.pessoas.map((p) => (
                                <tr key={p.digisac_id || 'digisac'} className="hover:bg-white/[0.02]">
                                    <td className="px-4 py-2.5 font-semibold text-white">{p.nome}</td>
                                    <td className="px-3 py-2.5 text-right font-display font-extrabold tabular-nums text-white">{p.sellers}</td>
                                    <td className="px-3 py-2.5 text-white/60">
                                        {p.conversas > 0 && `${p.assumiu} assumiu · ${p.passou} passou`}
                                        {p.encerradas > 0 && <span className="text-amber-300/90">{p.conversas > 0 ? ' · ' : ''}{p.encerradas} encerrou sem atender</span>}
                                    </td>
                                    <td className="px-3 py-2.5 text-right">
                                        {p.media_seg !== null ? <Espera seg={p.media_seg} acima={p.meta_batida === false} /> : <span className="text-white/35">—</span>}
                                    </td>
                                    <td className="px-3 py-2.5 text-right tabular-nums text-white/60">{fmtEspera(p.maior_seg)}</td>
                                    <td className="px-4 py-2.5 text-right tabular-nums text-white/60">
                                        {p.na_media > 0 ? `${p.dentro_meta} de ${p.na_media}` : '—'}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            {w.conversas.length > 0 && (
                <div className="space-y-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="mr-1 text-[10px] font-semibold uppercase tracking-wider text-white/35">Conversas</span>
                        <Filtro ativo={quem === 'todos'} onClick={() => setQuem('todos')}>Todas <span className="tabular-nums opacity-70">{w.conversas.length}</span></Filtro>
                        {w.pessoas.map((p) => (
                            <Filtro key={p.digisac_id || 'digisac'} ativo={quem === p.digisac_id} onClick={() => setQuem(p.digisac_id)}>
                                {p.nome} <span className="tabular-nums opacity-70">{p.conversas + p.encerradas}</span>
                            </Filtro>
                        ))}
                    </div>
                    <div className="overflow-x-auto rounded-2xl border border-white/[0.08] bg-ecf-card">
                        <table className="w-full text-[12.5px]">
                            <thead>
                                <tr className="border-b border-white/[0.06] text-left text-[10px] uppercase tracking-wider text-white/35">
                                    <th className="px-4 py-2.5 font-semibold">Chegou</th>
                                    <th className="px-3 py-2.5 font-semibold">Seller</th>
                                    <th className="px-3 py-2.5 font-semibold">Quem</th>
                                    <th className="px-3 py-2.5 font-semibold">O que fez</th>
                                    <th className="px-4 py-2.5 text-right font-semibold">Esperou</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-white/[0.05]">
                                {lista.map((c) => (
                                    <tr key={c.ticket} className="hover:bg-white/[0.02]">
                                        <td className="px-4 py-2 tabular-nums text-white/50">{c.entrada}</td>
                                        <td className="max-w-[18rem] truncate px-3 py-2 font-semibold text-white" title={c.seller}>{c.seller}</td>
                                        <td className="px-3 py-2 text-white/70">{c.quem}</td>
                                        <td className={cn('px-3 py-2', c.acao === 'encerrou' ? 'text-amber-300/90' : 'text-white/60')}>
                                            {ACAO_WHATSAPP[c.acao]}{c.para ? ` ${c.para}` : ''} <span className="tabular-nums text-white/35">às {c.hora_acao}</span>
                                        </td>
                                        <td className="px-4 py-2 text-right">
                                            {c.fora
                                                ? <span className="text-[11px] text-white/35">fora do horário</span>
                                                : <Espera seg={c.espera_seg} acima={c.acima_meta} />}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </div>
            )}

            <p className="text-[11px] leading-relaxed text-white/35">
                Do Digisac, conexão {w.conexao}, fila Central - Polos{w.hoje ? ` · atualizado às ${w.atualizado_em}` : ''}. A espera vai da
                mensagem do seller até alguém assumir a conversa ou passar para o analista, e conta só o horário de trabalho
                ({w.expediente}; feriado não é descontado). Conversa aberta e atendida fora desse horário não entra na média; a
                encerrada sem atender também não, mas aparece contada. A resposta do analista depois de receber a conversa não entra.
            </p>
        </div>
    );
}

function Espera({ seg, acima }) {
    return (
        <span className={cn('inline-flex rounded-full border px-2 py-0.5 text-[10.5px] font-semibold tabular-nums',
            acima ? 'border-red-500/30 bg-red-500/15 text-red-300' : 'border-emerald-500/25 bg-emerald-500/10 text-emerald-300')}>
            {fmtEspera(seg)}
        </span>
    );
}

/** Empresa da linha de atraso: leva à fila onde a tarefa se resolve. */
function LinkDoAtraso({ a }) {
    const href = a.pendencia_id
        ? route('mlb.polos-painel.analista-conta', { pendencia: a.pendencia_id })
        : a.fonte === 'cp'
            ? route('mlb.polos-painel.conferencia-cp', a.responsavel.id ? { conferente: a.responsavel.id } : {})
            : route('mlb.polos-painel.fila', a.responsavel.id ? { analista: a.responsavel.id } : {});
    return <Link href={href} className="hover:text-ecf-yellow">{a.empresa.nome}</Link>;
}

function Numero({ rotulo, valor, cor = 'text-white/90', extra = null }) {
    return (
        <div className="rounded-xl border border-white/[0.08] bg-white/[0.02] px-4 py-3">
            <p className="text-[10px] font-semibold uppercase tracking-wider text-white/40">{rotulo}</p>
            <p className="mt-1 flex items-baseline gap-2">
                <span className={cn('font-display text-2xl font-extrabold tabular-nums', cor)}>{valor ?? 0}</span>
                {extra && <span className="text-[12px] font-semibold text-white/45">{extra}</span>}
            </p>
        </div>
    );
}

function BotaoDia({ ativo, onClick, children }) {
    return (
        <button type="button" onClick={onClick} aria-pressed={ativo}
                className={cn('rounded-lg px-3 py-1 text-xs font-semibold transition',
                    ativo ? 'bg-ecf-yellow text-black' : 'border border-white/[0.1] bg-white/[0.04] text-white/75 hover:bg-white/[0.08]')}>
            {children}
        </button>
    );
}

function BotaoAba({ ativo, onClick, children }) {
    return (
        <button type="button" onClick={onClick} aria-pressed={ativo}
                className={cn('inline-flex items-center rounded-lg px-3 py-1.5 text-[12.5px] font-semibold transition',
                    ativo ? 'bg-ecf-yellow text-black' : 'border border-white/[0.1] bg-white/[0.03] text-white/75 hover:bg-white/[0.07]')}>
            {children}
        </button>
    );
}

function Filtro({ ativo, onClick, children }) {
    return (
        <button type="button" onClick={onClick} aria-pressed={ativo}
                className={cn('rounded-full px-3 py-1 text-xs font-semibold transition',
                    ativo ? 'bg-ecf-yellow text-black' : 'bg-white/[0.05] text-white/60 hover:bg-white/[0.1]')}>
            {children}
        </button>
    );
}

function Aviso({ children }) {
    return (
        <div className="flex items-start gap-2 rounded-xl border border-amber-400/20 bg-amber-400/[0.06] p-3">
            <Info size={15} className="mt-0.5 shrink-0 text-amber-300" />
            <p className="text-xs text-amber-200/90">{children}</p>
        </div>
    );
}

function Vazio({ children }) {
    return <p className="rounded-2xl border border-white/[0.06] bg-white/[0.02] py-8 text-center text-[12.5px] text-white/40">{children}</p>;
}
