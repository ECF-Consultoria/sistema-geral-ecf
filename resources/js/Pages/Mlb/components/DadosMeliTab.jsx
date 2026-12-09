// Aba "Dados Meli" da ficha do seller (TKT-0049).
//
// Duas fontes, cada uma com o que ela tem de melhor:
//  - Mercado Livre AO VIVO (rota dados-meli, token da própria empresa): reputação e Central
//    de Promoções. Só campanhas do ML; as criadas pelo vendedor ficam de fora.
//  - ECF Drive (rota dados-ml, a mesma da ficha completa): GMV Polos e logística (canais).
// Anúncios ativos = a leitura diária do ML que o topo da ficha já mostra (TKT-0048).
import { useCallback, useEffect, useState } from 'react';
import { RefreshCw } from 'lucide-react';
import { cn } from '@/lib/utils';
import { AnunciosAtivosMl } from '@/Pages/Mlb/components/AnunciosAtivosMl';

const fmtBRL = (n) => (n == null ? '—' : new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL', notation: 'compact' }).format(n));
const fmtInt = (n) => (n == null ? '—' : new Intl.NumberFormat('pt-BR').format(n));
const fmtPct = (n) => (n == null ? '—' : `${new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 }).format(n)}%`);
const fmtData = (iso) => {
    if (!iso) return '—';
    const d = new Date(iso);
    return Number.isNaN(d.getTime()) ? '—' : d.toLocaleDateString('pt-BR', { day: '2-digit', month: '2-digit', timeZone: 'America/Sao_Paulo' });
};
const MESES = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
const fmtMesRef = (ym) => {
    const s = String(ym ?? '');
    return /^\d{6}$/.test(s) ? `${MESES[Number(s.slice(4)) - 1]}/${s.slice(0, 4)}` : s;
};
const emDias = (n) => (n == null ? '' : n < 0 ? 'vencido' : n === 0 ? 'hoje' : n === 1 ? 'amanhã' : `em ${n} dias`);

// Termômetro do ML: 1 vermelho → 5 verde. Classes fixas (o Tailwind não gera classe montada).
const NIVEIS = [
    { n: 1, cor: 'bg-red-500',     texto: 'text-red-300',     label: 'Vermelho' },
    { n: 2, cor: 'bg-orange-500',  texto: 'text-orange-300',  label: 'Laranja' },
    { n: 3, cor: 'bg-yellow-400',  texto: 'text-yellow-300',  label: 'Amarelo' },
    { n: 4, cor: 'bg-lime-400',    texto: 'text-lime-300',    label: 'Verde-claro' },
    { n: 5, cor: 'bg-emerald-500', texto: 'text-emerald-300', label: 'Verde' },
];
// Nível do ECF Drive (repCurrentLevel), usado só quando o ML não respondeu.
const NIVEL_DRIVE = { red: 1, orange: 2, yellow: 3, light_green: 4, green: 5 };
const MEDALHA = { platinum: 'MercadoLíder Platinum', gold: 'MercadoLíder Gold', silver: 'MercadoLíder' };

function useJson(rota, implId) {
    const [estado, setEstado] = useState({ carregando: true, dados: null, erro: null });

    const carregar = useCallback((atualizar = false) => {
        setEstado((s) => ({ ...s, carregando: true, erro: null }));
        const url = route(rota, implId) + (atualizar ? '?atualizar=1' : '');
        fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' } })
            .then((r) => {
                if (r.status === 403) throw new Error('Sem acesso a estes dados.');
                if (!r.ok) throw new Error('Erro ao carregar.');
                return r.json();
            })
            .then((dados) => setEstado({ carregando: false, dados, erro: null }))
            .catch((e) => setEstado({ carregando: false, dados: null, erro: e.message || 'Erro de conexão.' }));
    }, [rota, implId]);

    useEffect(() => { carregar(false); }, [carregar]);

    return [estado, carregar];
}

function Bloco({ titulo, children, direita }) {
    return (
        <div className="p-4 rounded-xl bg-white/[0.03] border border-white/[0.06]">
            <div className="flex items-center justify-between gap-2 mb-2">
                <p className="text-white/40 text-[11px] font-medium uppercase tracking-wider">{titulo}</p>
                {direita}
            </div>
            {children}
        </div>
    );
}

function Termometro({ nivel }) {
    const atual = NIVEIS.find((x) => x.n === nivel);
    return (
        <div>
            <div className="flex gap-1">
                {NIVEIS.map((x) => (
                    <div key={x.n} className={cn('h-2.5 flex-1 rounded-full', x.cor, nivel === x.n ? 'opacity-100 ring-2 ring-white/70' : 'opacity-20')} />
                ))}
            </div>
            <p className={cn('mt-1.5 text-[12px] font-semibold', atual ? atual.texto : 'text-white/40')}>
                {atual ? atual.label : 'Sem cor ainda (conta nova ou com poucas vendas)'}
            </p>
        </div>
    );
}

function Reputacao({ ml, drive }) {
    if (ml) {
        return (
            <div className="space-y-2.5">
                <Termometro nivel={ml.nivel} />
                {ml.medalha && <p className="text-[12px] text-white/70">{MEDALHA[ml.medalha] ?? ml.medalha}</p>}
                <div className="grid grid-cols-3 gap-2 text-[11px]">
                    <div><p className="text-white/35">Reclamações</p><p className="text-white/80 tabular-nums">{fmtPct(ml.reclamacoes)}</p></div>
                    <div><p className="text-white/35">Atrasos</p><p className="text-white/80 tabular-nums">{fmtPct(ml.atrasos)}</p></div>
                    <div><p className="text-white/35">Cancelamentos</p><p className="text-white/80 tabular-nums">{fmtPct(ml.cancelamentos)}</p></div>
                </div>
            </div>
        );
    }
    const nivelDrive = drive?.nivel ? (NIVEL_DRIVE[drive.nivel] ?? null) : null;
    if (nivelDrive) {
        return (
            <div className="space-y-1.5">
                <Termometro nivel={nivelDrive} />
                <p className="text-white/30 text-[11px]">Do ECF Drive (último mês fechado): o Mercado Livre não respondeu agora.</p>
            </div>
        );
    }
    return <p className="text-white/30 text-[12px]">Sem leitura da reputação.</p>;
}

function Campanha({ c, children }) {
    return (
        <li className="flex items-start justify-between gap-3 py-2 border-t border-white/[0.05] first:border-t-0">
            <div className="min-w-0">
                <p className="text-white/80 text-[12px] font-medium truncate" title={c.nome ?? c.rotulo}>{c.nome ?? c.rotulo}</p>
                <p className="text-white/35 text-[11px]">{c.rotulo}</p>
            </div>
            <div className="text-right shrink-0">{children}</div>
        </li>
    );
}

function CentralPromocoes({ estado, onAtualizar }) {
    const { carregando, dados, erro } = estado;
    const atualizar = (
        <button type="button" onClick={onAtualizar} disabled={carregando}
            className="inline-flex items-center gap-1 text-white/40 hover:text-white text-[11px] transition disabled:opacity-40">
            <RefreshCw size={11} className={cn(carregando && 'animate-spin')} /> Atualizar
        </button>
    );

    let corpo;
    if (carregando && !dados) {
        corpo = <p className="text-white/40 text-[12px]">Lendo no Mercado Livre…</p>;
    } else if (erro) {
        corpo = <p className="text-amber-300 text-[12px]">{erro}</p>;
    } else if (dados?.situacao === 'sem_cust') {
        corpo = <p className="text-white/40 text-[12px]">Empresa sem Cust ID. Cadastre o Cust ID para ler as promoções.</p>;
    } else if (dados?.situacao === 'sem_conta') {
        corpo = <p className="text-white/40 text-[12px]">A empresa ainda não autorizou o Mercado Livre pelo link do onboarding. Sem essa autorização não dá para ler as promoções.</p>;
    } else if (dados?.situacao === 'conta_diferente') {
        corpo = <p className="text-amber-300 text-[12px]">A conta do ML autorizada ({dados.conta}) não é a do Cust ID cadastrado. O cliente precisa autorizar de novo, logado na conta certa.</p>;
    } else if (dados?.situacao !== 'ok') {
        corpo = <p className="text-amber-300 text-[12px]">O Mercado Livre não respondeu agora. Tente Atualizar em alguns minutos.</p>;
    } else {
        const { participando = [], disponiveis = [] } = dados;
        corpo = (
            <div className="space-y-4">
                <div>
                    <p className="text-white/60 text-[12px] font-semibold mb-1">Participando ({participando.length})</p>
                    {participando.length === 0 ? (
                        <p className="text-white/30 text-[12px]">Nenhuma campanha do ML com anúncio ativo.</p>
                    ) : (
                        <ul>
                            {participando.map((c) => (
                                <Campanha key={`${c.tipo}-${c.id}`} c={c}>
                                    <p className="text-emerald-300 text-[12px] tabular-nums">{fmtInt(c.anuncios)} {c.anuncios === 1 ? 'anúncio' : 'anúncios'}</p>
                                    <p className="text-white/35 text-[11px]">até {fmtData(c.fim)}</p>
                                </Campanha>
                            ))}
                        </ul>
                    )}
                </div>
                <div>
                    <p className="text-white/60 text-[12px] font-semibold mb-1">Disponíveis sem opt-in ({disponiveis.length})</p>
                    {disponiveis.length === 0 ? (
                        <p className="text-white/30 text-[12px]">Nenhuma campanha do ML esperando adesão.</p>
                    ) : (
                        <ul>
                            {disponiveis.map((c) => (
                                <Campanha key={`${c.tipo}-${c.id}`} c={c}>
                                    <p className="text-amber-300 text-[12px] tabular-nums">{fmtInt(c.elegiveis)} {c.elegiveis === 1 ? 'elegível' : 'elegíveis'}</p>
                                    <p className="text-white/35 text-[11px]">aderir até {fmtData(c.prazo ?? c.fim)}{c.dias_para_aderir != null && ` (${emDias(c.dias_para_aderir)})`}</p>
                                </Campanha>
                            ))}
                        </ul>
                    )}
                </div>
                {(dados.truncado || dados.sem_leitura > 0) && (
                    <p className="text-white/30 text-[11px]">
                        {dados.truncado && 'Mostrando as 40 campanhas de prazo mais curto. '}
                        {dados.sem_leitura > 0 && `${dados.sem_leitura} campanha(s) não puderam ser lidas agora.`}
                    </p>
                )}
                <p className="text-white/25 text-[11px]">Lido no Mercado Livre em {dados.lido_em}.</p>
            </div>
        );
    }

    return <Bloco titulo="Central de Promoções" direita={atualizar}>{corpo}</Bloco>;
}

export default function DadosMeliTab({ empresa }) {
    const [ml, recarregarMl] = useJson('mlb.implementacao.dados-meli', empresa.impl_id);
    const [drive] = useJson('mlb.implementacao.dados-ml', empresa.impl_id);

    const d = drive.dados;
    const driveOk = d && !d.erro && !d.semCustId && !d.naoEncontrada;
    const canais = driveOk ? (d.canais ?? {}) : {};

    return (
        <div className="space-y-4">
            <div className="grid grid-cols-2 gap-4">
                <Bloco titulo="Anúncios ativos">
                    {empresa.anuncios_ativos ? (
                        <p className="text-white text-[18px] font-semibold"><AnunciosAtivosMl leitura={empresa.anuncios_ativos} className="text-white" /></p>
                    ) : driveOk && d.anunciosAtivos != null ? (
                        <>
                            <p className="text-white text-[18px] font-semibold">{fmtInt(d.anunciosAtivos)}</p>
                            <p className="text-white/30 text-[11px]">do ECF Drive (ref. {fmtMesRef(d.mesRef)})</p>
                        </>
                    ) : <p className="text-white/30 text-[18px]">—</p>}
                </Bloco>
                <Bloco titulo="GMV Polos">
                    {drive.carregando ? <p className="text-white/40 text-[12px]">Carregando…</p> : (
                        <>
                            <p className="text-white text-[18px] font-semibold">{driveOk ? fmtBRL(d.gmvPolos) : '—'}</p>
                            {driveOk && d.mesRef && <p className="text-white/30 text-[11px]">ref. {fmtMesRef(d.mesRef)}</p>}
                        </>
                    )}
                </Bloco>
            </div>

            <Bloco titulo="Logística">
                {drive.carregando ? <p className="text-white/40 text-[12px]">Carregando…</p> : !driveOk ? (
                    <p className="text-white/30 text-[12px]">{d?.erro ?? drive.erro ?? 'Sem dados do ECF Drive para esta empresa.'}</p>
                ) : (
                    <div className="flex flex-wrap gap-2">
                        {[{ key: 'me2', label: 'ME2' }, { key: 'places', label: 'Places' }, { key: 'flex', label: 'Flex' }].map(({ key, label }) => {
                            const canal = canais[key] ?? { ativo: false, gmv: 0 };
                            return (
                                <div key={key} className={cn('flex items-center gap-2 px-3 py-1.5 rounded-lg border text-[12px]',
                                    canal.ativo ? 'bg-emerald-500/10 border-emerald-500/20 text-emerald-300' : 'bg-white/[0.03] border-white/[0.08] text-white/30')}>
                                    <span className={cn('w-1.5 h-1.5 rounded-full shrink-0', canal.ativo ? 'bg-emerald-400' : 'bg-white/20')} />
                                    <span className="font-medium">{label}</span>
                                    {canal.ativo && <span className="text-emerald-400/70">{fmtBRL(canal.gmv)}</span>}
                                </div>
                            );
                        })}
                    </div>
                )}
            </Bloco>

            <Bloco titulo="Reputação">
                {ml.carregando && !ml.dados ? <p className="text-white/40 text-[12px]">Lendo no Mercado Livre…</p> : (
                    <Reputacao ml={ml.dados?.situacao === 'ok' ? ml.dados.reputacao : null} drive={driveOk ? d.reputacao : null} />
                )}
            </Bloco>

            <CentralPromocoes estado={ml} onAtualizar={() => recarregarMl(true)} />
        </div>
    );
}
