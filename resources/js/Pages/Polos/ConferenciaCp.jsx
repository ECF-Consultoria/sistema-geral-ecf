import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { Head, router } from '@inertiajs/react';
import { BadgePercent, CalendarClock, Check, Info, Save, Shuffle, Undo2, UsersRound, X } from 'lucide-react';
import { cn } from '@/lib/utils';

// Selo da situação (as mesmas da Fila de revisão).
const SITUACAO = {
    atrasada:    'bg-red-500/15 text-red-300 border-red-500/30',
    agenda_hoje: 'bg-ecf-yellow/15 text-ecf-yellow border-ecf-yellow/30',
    sem_agenda:  'bg-white/[0.06] text-white/60 border-white/[0.12]',
    em_dia:      'bg-white/[0.04] text-white/55 border-white/[0.1]',
};

const VISOES = [
    { key: 'hoje',   label: 'Para conferir hoje' },
    { key: 'feitas', label: 'Conferidas hoje' },
    { key: 'todas',  label: 'Toda a carteira' },
];

const OPCOES_GRAVAR = { preserveScroll: true, preserveState: true };

const TH = 'sticky top-0 z-20 border-b border-white/[0.08] bg-ecf-card py-2.5';
const TD = 'border-b border-white/[0.04]';

const plural = (n, um, varios) => `${n} ${n === 1 ? um : varios}`;

/**
 * Polos/ConferenciaCp — Conferência de CP (TKT-0056): a Central de Promoções de cada empresa
 * é conferida uma vez por semana, num dia fixo, por quem confere a carteira do responsável.
 * "Está em CP" sobe a Central de Promoção da ficha para "Sim" (nunca rebaixa). O Relatório
 * diário conta daqui o previsto x feito de quem confere.
 */
export default function ConferenciaCp({ conferentes = [], conferenteId = null, podeTrocar = false, cp = null,
                                        agenda = [], dias = [], porDia = 16, configuracao = null }) {
    const [aba, setAba] = useState('hoje');
    const conferente = conferentes.find((c) => c.id === conferenteId);
    const semCarteira = !conferente;

    const trocar = (id) => router.get(route('mlb.polos-painel.conferencia-cp'), { conferente: id }, { preserveScroll: true });

    const abas = [
        { key: 'hoje', label: 'Hoje' },
        { key: 'agenda', label: 'Agenda' },
        ...(configuracao ? [{ key: 'quem', label: 'Quem confere' }] : []),
    ];

    return (
        <AppLayout title="Conferência de CP">
            <Head title="Conferência de CP" />

            <div className="space-y-5 max-w-[1240px] mx-auto">
                <div className="flex flex-col gap-1">
                    <h1 className="text-white font-display font-extrabold text-2xl tracking-tight">Conferência de CP</h1>
                    <p className="text-white/50 text-sm">
                        <span className="text-ecf-yellow font-semibold">{cp?.hoje?.dia_semana}, {cp?.hoje?.data}</span>
                        {cp?.hoje?.fim_de_semana ? ' · fim de semana, sem conferência' : ' · cada empresa uma vez por semana, no dia dela da agenda'}
                    </p>
                </div>

                <div className="flex flex-wrap items-center gap-2">
                    <span className="mr-1 text-[10px] font-semibold uppercase tracking-wider text-white/35">Quem confere</span>
                    {conferentes.length === 0 && <span className="text-white/40 text-xs">ninguém ainda</span>}
                    {podeTrocar ? conferentes.map((c) => (
                        <button key={c.id} type="button" onClick={() => trocar(c.id)} aria-pressed={c.id === conferenteId}
                                title={`Carteira de ${c.carteiras.join(' e ')}`}
                                className={cn('rounded-full px-3 py-1 text-xs font-semibold transition',
                                    c.id === conferenteId ? 'bg-ecf-yellow text-black' : 'bg-white/[0.05] text-white/60 hover:bg-white/[0.1]')}>
                            {c.nome} <span className="tabular-nums opacity-70">{c.total}</span>
                        </button>
                    )) : conferente && (
                        <span className="rounded-full bg-ecf-yellow px-3 py-1 text-xs font-semibold text-black">{conferente.nome}</span>
                    )}
                    {conferente && <span className="text-white/40 text-xs">carteira de {conferente.carteiras.join(' e ')}</span>}
                    <div className="ml-auto flex gap-1 rounded-xl border border-white/[0.08] bg-white/[0.02] p-1">
                        {abas.map((a) => (
                            <button key={a.key} type="button" onClick={() => setAba(a.key)} aria-pressed={aba === a.key}
                                    className={cn('rounded-lg px-3 py-1 text-xs font-semibold transition',
                                        aba === a.key ? 'bg-white/[0.1] text-white' : 'text-white/50 hover:text-white/80')}>
                                {a.label}
                            </button>
                        ))}
                    </div>
                </div>

                {aba === 'quem' && configuracao ? (
                    <QuemConfere configuracao={configuracao} porDia={porDia} />
                ) : semCarteira ? (
                    <div className="flex items-start gap-2 rounded-xl border border-white/[0.08] bg-white/[0.02] p-4">
                        <Info size={15} className="text-white/50 mt-0.5 shrink-0" />
                        <p className="text-white/60 text-sm">
                            {conferentes.length === 0
                                ? 'Ninguém confere a CP ainda.'
                                : 'Você não confere nenhuma carteira.'}
                            {configuracao ? ' Defina em "Quem confere" quem confere cada carteira.' : ' A gestão define quem confere cada carteira.'}
                        </p>
                    </div>
                ) : aba === 'agenda' ? (
                    <Agenda key={conferenteId} conferenteId={conferenteId} empresas={agenda} dias={dias} porDia={porDia} />
                ) : (
                    <Hoje cp={cp} />
                )}
            </div>
        </AppLayout>
    );
}

// ═══ Hoje ═══

function Hoje({ cp }) {
    const [visao, setVisao] = useState('hoje');
    const resumo    = cp?.resumo ?? {};
    const pendentes = cp?.pendentes ?? [];
    const feitas    = cp?.feitas ?? [];
    const emDia     = cp?.em_dia ?? [];
    const lista     = visao === 'hoje' ? pendentes : visao === 'feitas' ? feitas : [...pendentes, ...emDia, ...feitas];
    const pct       = resumo.total_dia > 0 ? Math.round((resumo.feitas / resumo.total_dia) * 100) : 0;

    return (
        <>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                <Numero titulo="Para conferir hoje" valor={resumo.para_conferir ?? 0} onClick={() => setVisao('hoje')}
                        detalhe={[resumo.atrasadas ? `${resumo.atrasadas} atrasada(s)` : null, resumo.sem_agenda ? `${resumo.sem_agenda} sem dia` : null].filter(Boolean).join(' · ') || null}
                        cor={resumo.atrasadas > 0 ? 'text-red-300' : 'text-white'} />
                <Numero titulo="Conferidas hoje" valor={`${resumo.feitas ?? 0} de ${resumo.total_dia ?? 0}`} detalhe={`${pct}%`}
                        onClick={() => setVisao('feitas')} cor="text-emerald-300" />
                <Numero titulo="Em CP na ficha" valor={`${resumo.em_cp ?? 0} de ${resumo.carteira ?? 0}`} detalhe="Central de Promoção = Sim"
                        onClick={() => setVisao('todas')} />
            </div>

            <div className="flex flex-wrap gap-2">
                {VISOES.map((v) => (
                    <button key={v.key} type="button" onClick={() => setVisao(v.key)} aria-pressed={visao === v.key}
                            className={cn('rounded-lg border px-3 py-1.5 text-xs font-semibold transition',
                                visao === v.key ? 'border-ecf-yellow bg-ecf-yellow text-black' : 'border-white/[0.1] bg-white/[0.03] text-white/60 hover:text-white/85')}>
                        {v.label}
                    </button>
                ))}
            </div>

            {lista.length === 0 ? (
                <p className="rounded-2xl border border-white/[0.08] bg-white/[0.02] px-4 py-8 text-center text-white/45 text-sm">
                    {visao === 'hoje' ? (cp?.hoje?.fim_de_semana ? 'Fim de semana: nada para conferir.' : 'Nada para conferir hoje. Tudo em dia.')
                        : visao === 'feitas' ? 'Nenhuma conferida hoje ainda.' : 'Nenhuma empresa nesta carteira.'}
                </p>
            ) : (
                <div className="space-y-3">
                    {lista.map((e) => <Cartao key={e.id} e={e} />)}
                </div>
            )}
        </>
    );
}

function Numero({ titulo, valor, detalhe = null, onClick, cor = 'text-white' }) {
    return (
        <button type="button" onClick={onClick}
                className="rounded-2xl border border-white/[0.08] bg-white/[0.02] p-4 text-left transition hover:border-white/20">
            <p className="text-[10px] font-semibold uppercase tracking-wider text-white/40">{titulo}</p>
            <p className={cn('mt-1 font-display text-2xl font-extrabold tabular-nums', cor)}>{valor}</p>
            {detalhe && <p className="text-white/45 text-xs">{detalhe}</p>}
        </button>
    );
}

function Selo({ e }) {
    if (e.conferencia) {
        return <span className="rounded-md border border-emerald-500/30 bg-emerald-500/15 px-2 py-0.5 text-[11px] font-semibold text-emerald-300">Conferida</span>;
    }
    const texto = e.situacao === 'atrasada'
        ? (e.dias_atraso === 0 ? 'Venceu hoje' : `Atrasada · ${plural(e.dias_atraso, 'dia', 'dias')}`)
        : e.situacao === 'agenda_hoje' ? 'Dia de hoje'
        : e.situacao === 'sem_agenda' ? 'Sem dia na agenda'
        : e.proxima ? `Próxima ${e.proxima}` : 'Em dia';

    return <span className={cn('rounded-md border px-2 py-0.5 text-[11px] font-semibold whitespace-nowrap', SITUACAO[e.situacao] ?? SITUACAO.em_dia)}>{texto}</span>;
}

function Cartao({ e }) {
    const [texto, setTexto]   = useState('');
    const [ocupado, setOcupado] = useState(false);
    const [erro, setErro]     = useState(null);
    const c = e.conferencia;

    const registrar = (emCp) => {
        if (ocupado) return;
        setOcupado(true);
        setErro(null);
        router.post(route('mlb.polos-painel.conferencia-cp.registrar'), { empresa_id: e.id, em_cp: emCp, texto }, {
            ...OPCOES_GRAVAR,
            onSuccess: () => setTexto(''),
            onError: (errs) => setErro(errs.texto ?? errs.empresa_id ?? 'Não foi possível registrar agora.'),
            onFinish: () => setOcupado(false),
        });
    };

    const desfazer = () => {
        if (ocupado) return;
        setOcupado(true);
        router.delete(route('mlb.polos-painel.conferencia-cp.desfazer', e.id), { ...OPCOES_GRAVAR, onFinish: () => setOcupado(false) });
    };

    return (
        <div className={cn('rounded-2xl border bg-white/[0.02]',
            c ? 'border-emerald-500/20' : e.situacao === 'atrasada' ? 'border-red-500/20' : 'border-white/[0.08]')}>
            <div className="flex flex-col gap-2 p-4 md:flex-row md:items-start">
                <div className="min-w-0 flex-1">
                    <div className="flex flex-wrap items-center gap-2">
                        <p className="text-white font-semibold truncate">{e.nome}</p>
                        <Selo e={e} />
                    </div>
                    <p className="text-white/45 text-xs">
                        {[e.fase, e.carteira ? `carteira de ${e.carteira}` : null, e.dia_label ? `dia: ${e.dia_label}` : 'sem dia na agenda'].filter(Boolean).join(' · ')}
                    </p>
                    <div className="mt-2 flex flex-wrap items-center gap-1.5 text-[11px]">
                        <span className={cn('rounded-md border px-2 py-0.5 font-medium',
                            e.central_promocao === 'Sim' ? 'border-emerald-500/25 bg-emerald-500/10 text-emerald-300' : 'border-white/[0.1] bg-white/[0.04] text-white/60')}>
                            Ficha: {e.tem_ficha ? (e.central_promocao ?? 'não preenchida') : 'sem ficha de onboarding'}
                        </span>
                        {e.ml && (
                            <span className="rounded-md border border-sky-400/25 bg-sky-400/10 px-2 py-0.5 font-medium text-sky-300"
                                  title={`Leitura automática do Mercado Livre em ${e.ml.lido_em}`}>
                                ML: {e.ml.em_cp ? 'anúncio em campanha do ML' : 'nenhum anúncio em campanha do ML'}
                            </span>
                        )}
                    </div>
                </div>
                <div className="text-xs text-white/50 md:max-w-[45%] md:text-right">
                    <p className="text-[10px] font-semibold uppercase tracking-wider text-white/35">Última conferência</p>
                    {e.ultima ? (
                        <p className="mt-0.5">
                            {e.ultima.data} · {e.ultima.por ?? 'usuário removido'} · {e.ultima.em_cp ? 'estava em CP' : 'não estava em CP'}
                            {e.ultima.texto && <span className="block text-white/65 line-clamp-2" title={e.ultima.texto}>“{e.ultima.texto}”</span>}
                        </p>
                    ) : <p className="mt-0.5">Nunca conferida</p>}
                </div>
            </div>

            <div className="border-t border-white/[0.06] px-4 py-3">
                {c ? (
                    <div className="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <p className="flex-1 text-xs text-emerald-300/85">
                            Conferida por {c.por} às {c.hora} · {c.em_cp ? 'está na Central de Promoções' : 'não está na Central de Promoções'}
                            {c.ficha_atualizada && ' · a ficha passou para "Sim"'}
                            {c.texto && <span className="text-white/60"> · “{c.texto}”</span>}
                            {c.proxima && <span className="text-white/40"> · próxima {c.proxima}</span>}
                        </p>
                        <button type="button" onClick={desfazer} disabled={ocupado}
                                title="Desfaz a conferência de hoje (a ficha continua como está)"
                                className="inline-flex items-center gap-1 self-start rounded-md border border-white/[0.1] px-2 py-1 text-[11px] font-semibold text-white/55 transition hover:border-white/25 hover:text-white/80 disabled:opacity-40">
                            <Undo2 size={12} /> Desfazer
                        </button>
                    </div>
                ) : (
                    <form className="flex flex-col gap-2 md:flex-row md:items-center" onSubmit={(ev) => ev.preventDefault()}>
                        <input value={texto} onChange={(ev) => setTexto(ev.target.value)} maxLength={5000}
                               placeholder="O que você viu ou fez (opcional)"
                               className="min-w-0 flex-1 rounded-lg border border-white/[0.1] bg-ecf-card px-3 py-2 text-sm text-white/90 outline-none placeholder:text-white/25 focus:border-ecf-yellow/40" />
                        <div className="flex gap-2">
                            <button type="button" onClick={() => registrar(true)} disabled={ocupado}
                                    title='Registra a conferência e passa a Central de Promoção da ficha para "Sim"'
                                    className="inline-flex flex-1 items-center whitespace-nowrap md:flex-none justify-center gap-1.5 rounded-lg bg-emerald-500 px-3 py-2 text-sm font-semibold text-black transition hover:brightness-95 disabled:opacity-40">
                                <Check size={14} /> Está em CP
                            </button>
                            <button type="button" onClick={() => registrar(false)} disabled={ocupado}
                                    title="Registra a conferência sem mexer na ficha"
                                    className="inline-flex flex-1 items-center whitespace-nowrap md:flex-none justify-center gap-1.5 rounded-lg border border-white/[0.15] bg-white/[0.04] px-3 py-2 text-sm font-semibold text-white/80 transition hover:bg-white/[0.08] disabled:opacity-40">
                                <X size={14} /> Não está
                            </button>
                        </div>
                    </form>
                )}
                {erro && <p className="mt-2 text-xs text-red-300">{erro}</p>}
            </div>
        </div>
    );
}

// ═══ Agenda ═══

function Agenda({ conferenteId, empresas, dias, porDia }) {
    const inicial = useMemo(() => Object.fromEntries(empresas.map((e) => [e.id, e.dia_semana])), [empresas]);
    const [agenda, setAgenda]     = useState(inicial);
    const [salvando, setSalvando] = useState(false);

    const mudou     = empresas.some((e) => (agenda[e.id] ?? null) !== (inicial[e.id] ?? null));
    const carga     = dias.map((_, i) => empresas.filter((e) => agenda[e.id] === i).length);
    const definidas = empresas.filter((e) => agenda[e.id] !== null && agenda[e.id] !== undefined).length;
    const ideal     = Math.max(Math.ceil(empresas.length / dias.length), 1);
    const maior     = Math.max(...carga, ideal, porDia, 1);
    const corCarga  = (n) => (n > porDia + 4 ? 'bg-red-500' : n > porDia ? 'bg-amber-400' : 'bg-emerald-500');

    const escolher = (id, dia) => setAgenda((a) => ({ ...a, [id]: a[id] === dia ? null : dia }));
    // Rodízio por nome pelos 5 dias. Só muda a tela; grava no "Salvar agenda".
    const distribuir = () => setAgenda(Object.fromEntries(empresas.map((e, i) => [e.id, i % dias.length])));

    const salvar = () => {
        if (salvando) return;
        setSalvando(true);
        router.post(route('mlb.polos-painel.conferencia-cp.agenda'), {
            conferente_id: conferenteId,
            dias: Object.fromEntries(empresas.map((e) => [e.id, agenda[e.id] ?? null])),
        }, { preserveScroll: true, onFinish: () => setSalvando(false) });
    };

    return (
        <>
            <div className="flex flex-wrap items-center gap-2">
                <p className="text-white/50 text-sm max-w-3xl">
                    O dia da semana em que cada empresa tem a CP conferida. Se não for feita no dia, ela aparece como atrasada nos
                    dias seguintes. Sem dia, aparece todo dia.
                </p>
                <div className="ml-auto flex flex-wrap gap-2">
                    <button type="button" onClick={distribuir} disabled={empresas.length === 0}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-white/[0.1] bg-white/[0.04] px-3 py-1.5 text-[12px] font-semibold text-white/80 transition hover:border-white/25 hover:bg-white/[0.08] disabled:opacity-40">
                        <Shuffle size={13} /> Distribuir automaticamente
                    </button>
                    <button type="button" onClick={salvar} disabled={!mudou || salvando}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-ecf-yellow px-3 py-1.5 text-[12px] font-semibold text-black transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-40">
                        <Save size={13} /> {salvando ? 'Salvando…' : 'Salvar agenda'}
                    </button>
                </div>
            </div>
            {mudou && <p className="text-amber-300/90 text-xs">Mudanças ainda não salvas.</p>}

            <div className="rounded-2xl border border-white/[0.08] bg-white/[0.02] p-4">
                <div className="flex flex-wrap items-baseline justify-between gap-2">
                    <p className="text-white font-semibold">Carga por dia</p>
                    <p className="text-white/45 text-xs">{definidas} de {empresas.length} empresas com dia · cerca de {porDia} por dia</p>
                </div>
                <div className="mt-4 grid grid-cols-5 gap-2">
                    {dias.map((rotulo, i) => (
                        <div key={rotulo} className="flex flex-col items-center gap-1">
                            <div className="flex h-20 w-full items-end overflow-hidden rounded-lg bg-white/[0.04]">
                                <div className={cn('w-full rounded-t-md transition-all', carga[i] > 0 ? corCarga(carga[i]) : '')}
                                     style={{ height: `${(carga[i] / maior) * 100}%` }} />
                            </div>
                            <p className="text-white font-semibold tabular-nums">{carga[i]}</p>
                            <p className="text-white/45 text-[11px]">{rotulo}</p>
                        </div>
                    ))}
                </div>
            </div>

            <div className="max-h-[calc(100vh-150px)] overflow-auto rounded-2xl border border-white/[0.08] bg-ecf-card">
                <table className="w-full min-w-[760px] border-separate border-spacing-0 text-sm">
                    <thead>
                        <tr className="text-left text-[11px] font-semibold uppercase tracking-wider text-white/40">
                            <th className={cn(TH, 'left-0 z-30 px-4')}>Empresa</th>
                            <th className={cn(TH, 'px-3')}>Ficha</th>
                            {dias.map((d) => <th key={d} className={cn(TH, 'px-1 text-center')}>{d}</th>)}
                        </tr>
                    </thead>
                    <tbody>
                        {empresas.map((e) => (
                            <tr key={e.id} className="group">
                                <td className={cn(TD, 'sticky left-0 z-10 bg-ecf-card px-4 py-2.5 group-hover:bg-[#14161c]')}>
                                    <p className="text-white/90 font-medium">{e.nome}</p>
                                    <p className="text-white/40 text-xs">{[e.fase, e.carteira ? `carteira de ${e.carteira}` : null].filter(Boolean).join(' · ')}</p>
                                </td>
                                <td className={cn(TD, 'px-3 py-2.5 text-xs group-hover:bg-white/[0.02]', e.central_promocao === 'Sim' ? 'text-emerald-300' : 'text-white/45')}>
                                    {e.central_promocao ?? '—'}
                                </td>
                                {dias.map((d, i) => {
                                    const ativo = agenda[e.id] === i;
                                    return (
                                        <td key={d} className={cn(TD, 'px-1 py-2 text-center group-hover:bg-white/[0.02]')}>
                                            <button type="button" onClick={() => escolher(e.id, i)} aria-pressed={ativo}
                                                    title={ativo ? `Tirar ${e.nome} de ${d}` : `Conferir ${e.nome} na ${d.toLowerCase()}`}
                                                    className={cn('h-8 w-full min-w-[64px] rounded-md border text-xs font-semibold transition',
                                                        ativo ? 'border-ecf-yellow bg-ecf-yellow text-black'
                                                              : 'border-white/[0.08] bg-white/[0.02] text-white/25 hover:border-white/25 hover:text-white/60')}>
                                                {ativo ? '✓' : '·'}
                                            </button>
                                        </td>
                                    );
                                })}
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>
        </>
    );
}

// ═══ Quem confere (gestão) ═══

function QuemConfere({ configuracao, porDia }) {
    const carteiras  = configuracao.carteiras ?? [];
    const candidatos = configuracao.candidatos ?? [];
    const inicial = useMemo(() => Object.fromEntries(carteiras.map((c) => [c.id, c.conferente_id])), [carteiras]);
    const [mapa, setMapa]         = useState(inicial);
    const [salvando, setSalvando] = useState(false);
    const mudou = carteiras.some((c) => (mapa[c.id] ?? null) !== (inicial[c.id] ?? null));

    const salvar = () => {
        if (salvando) return;
        setSalvando(true);
        router.post(route('mlb.polos-painel.conferencia-cp.conferentes'), {
            conferentes: Object.fromEntries(carteiras.map((c) => [c.id, mapa[c.id] ?? null])),
        }, { preserveScroll: true, onFinish: () => setSalvando(false) });
    };

    return (
        <div className="rounded-2xl border border-white/[0.08] bg-white/[0.02]">
            <div className="flex flex-wrap items-center gap-2 border-b border-white/[0.06] p-4">
                <UsersRound size={16} className="text-white/50" />
                <div className="min-w-0 flex-1">
                    <p className="text-white font-semibold">Quem confere cada carteira</p>
                    <p className="text-white/45 text-xs">
                        A carteira é a do responsável na Fila de revisão. Quem ganha uma carteira já recebe a agenda das empresas sem dia
                        (cerca de {porDia} por dia), que dá para mudar na aba Agenda.
                    </p>
                </div>
                <button type="button" onClick={salvar} disabled={!mudou || salvando}
                        className="inline-flex items-center gap-1.5 rounded-lg bg-ecf-yellow px-3 py-1.5 text-[12px] font-semibold text-black transition hover:brightness-95 disabled:cursor-not-allowed disabled:opacity-40">
                    <Save size={13} /> {salvando ? 'Salvando…' : 'Salvar'}
                </button>
            </div>
            <div className="divide-y divide-white/[0.05]">
                {carteiras.length === 0 && <p className="px-4 py-6 text-center text-white/40 text-sm">Nenhuma carteira na Fila de revisão.</p>}
                {carteiras.map((c) => (
                    <div key={c.id} className="flex flex-col gap-2 px-4 py-3 sm:flex-row sm:items-center">
                        <div className="min-w-0 flex-1">
                            <p className="text-white/90 font-medium">Carteira de {c.nome}</p>
                            <p className="text-white/40 text-xs">
                                {plural(c.total, 'empresa', 'empresas')}{c.desde ? ` · conferida desde ${c.desde}` : ''}
                            </p>
                        </div>
                        <select value={mapa[c.id] ?? ''} onChange={(ev) => setMapa((m) => ({ ...m, [c.id]: ev.target.value === '' ? null : Number(ev.target.value) }))}
                                className="rounded-lg border border-white/[0.1] bg-ecf-card px-3 py-2 text-sm text-white/90 outline-none focus:border-ecf-yellow/40 sm:w-64">
                            <option value="">Ninguém confere</option>
                            {candidatos.map((u) => <option key={u.id} value={u.id}>{u.nome}</option>)}
                        </select>
                    </div>
                ))}
            </div>
            {mudou && <p className="px-4 pb-3 text-amber-300/90 text-xs">Mudanças ainda não salvas.</p>}
            <p className="flex items-center gap-1.5 border-t border-white/[0.06] px-4 py-3 text-white/40 text-xs">
                <BadgePercent size={12} /> O Relatório diário cobra a conferência a partir do dia em que a carteira ganhou quem confere.
                <CalendarClock size={12} className="ml-1" /> Trocar a pessoa recomeça essa data.
            </p>
        </div>
    );
}
