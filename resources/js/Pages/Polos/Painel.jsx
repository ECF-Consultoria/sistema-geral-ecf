import { useMemo, useState, useEffect, useCallback, useDeferredValue, useRef, memo, Fragment } from 'react';
import { flushSync } from 'react-dom';
import AppLayout from '@/Layouts/AppLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    AlertTriangle, RefreshCw, Search, FileText, FilePlus2, ExternalLink,
    Wallet, Target, Building2, ChevronDown, ChevronRight, Link2, BookUser,
    Sparkles, MegaphoneOff, ShieldAlert, Pencil, Trash2, Check, X,
    Minus, Send, Users, MapPin, GitBranch, SlidersHorizontal, Undo2, Maximize2, Minimize2,
    Archive, Filter, Tv, Download,
    Columns3, GripVertical, Eye, EyeOff, ArrowLeft, ArrowRight, RotateCcw, Plus,
} from 'lucide-react';
import * as Popover from '@radix-ui/react-popover';
import { formatCurrency, cn } from '@/lib/utils';
import { useAutoFilter, VAZIO } from '@/hooks/useAutoFilter';
import ColumnFilter from '@/Components/ColumnFilter';
import BulkActionBar from '@/Components/BulkActionBar';
import { STATUS_META, STATUS_ORDEM } from './components/statusMeta';
// Célula de Cust ID compartilhada com o Onboarding (/mlb/implementacao).
import { CustIdCell } from './components/CustIdCell';
import { NomeEmpresaCell } from './components/NomeEmpresaCell';
import StatusBadge from './components/StatusBadge';
import HeroKpi from './components/HeroKpi';
import FaturamentoPorFase from './components/FaturamentoPorFase';
import FatVsMetaChart from './components/FatVsMetaChart';
import RankingProgresso from './components/RankingProgresso';
import StatusDonut from './components/StatusDonut';
import AdsCard from './components/AdsCard';
import M1Card from './components/M1Card';
import SparkSemanal from './components/SparkSemanal';
import PpasDaEmpresa from './components/PpasDaEmpresa';
import PendenciasContaDaEmpresa from './components/PendenciasConta';
import { montarCorDoPolo } from './components/poloCores';
import { corEstagio } from './components/estagioBadge';
import { corAds } from './components/adsCor';
import { SeloFonteFaturamento } from './components/FaturamentoManual';
import OperacoesPanel from './components/OperacoesPanel';
import MetasPanel from './components/MetasPanel';
import EntrantesM0Panel from './components/EntrantesM0Panel';
import TarefasPanel from './components/TarefasPanel';
import ModoTV from './components/ModoTV';
import ImplModal from '@/Pages/Mlb/components/ImplModal';
import { AnunciosAtivosMl } from '@/Pages/Mlb/components/AnunciosAtivosMl';
import NovaImplModal from '@/Pages/Mlb/components/NovaImplModal';

// ─── Domínio (strings EXATAS — chaves de comparação no banco) ─────────────────────
const ORDEM_FASE = ['Encaminhar Comercial', 'Aceite no Projeto', 'M0', 'M1', 'M2', 'M3', 'M4', 'Acompanhamento', 'Encerrado', 'Protocolo Churn', 'Desistência', 'Churn'];
// 'Desistência' = saída por decisão do cliente. Terminal como Churn: mover pra cá tira a
// empresa dos polos ativos, então passa pelo mesmo confirm da edição em massa.
// 'Acompanhamento' (TKT-0005) = 30 dias de acompanhamento gratuito de empresa com problema.
// Não é saída, mas também tira a empresa da meta e do escopo M1–M4 — por isso o mesmo confirm.
const FASES_TERMINAIS = ['Acompanhamento', 'Encerrado', 'Protocolo Churn', 'Desistência', 'Churn'];

// Escopo operacional do painel: só quem está EM OPERAÇÃO conta nos filtros/donuts/grade.
// Fora ficam as fases que não são trabalho ativo — Churn, Encerrado, Aceite no Projeto,
// Fechamento, M0 e as empresas sem fase preenchida. Sem isso, um filtro de Logística por
// "Sem informações" devolvia empresa que saiu do projeto há meses. É um recorte de TELA
// (o toggle abaixo devolve a lista inteira); não altera nada em banco, meta ou faturamento.
const FASES_ESCOPO = ['M1', 'M2', 'M3', 'M4'];

// Lente "Onboarding" (pedido do Maycon, 10/12/2026). O "+ Novo Onboarding" cria a empresa em
// M0, e o escopo padrão "Só M1–M4" a escondia logo depois de criada. Esta lente lista SÓ as
// fichas que nasceram desse botão (`onb_origem`), a mais nova primeiro, com filtros próprios:
// o escopo M1–M4 e os funis da Geral não valem aqui.
// O mesmo botão (na antiga tela Onboarding) criou quase todas as empresas Polos desde maio,
// então a lente abre só com as que estão EM ONBOARDING (FASES_EM_ONBOARDING ou sem fase); o
// botão "Todas as fases" da lente mostra as demais. 'Encaminhar Comercial' fica de fora de
// propósito: é lead pré-aceite, ainda não entrou no onboarding (na produção, em 10/12, eram
// 21 leads de jul–set contra 5 empresas em M0). Com o "Só M1–M4" das outras lentes, a
// empresa criada pelo botão (nasce em M0) aparece sem mexer em filtro do começo ao fim.
const LENTE_ONBOARDING = 'onboarding';
const ORIGEM_NOVO_ONBOARDING = 'novo_onboarding';
const FASES_EM_ONBOARDING = ['Aceite no Projeto', 'M0'];
const emOnboarding = (e) => !e.fase || FASES_EM_ONBOARDING.includes(e.fase);
const SEM_RESP = '__sem__';
const SEM_ESTAGIO = '__sem__';

// Bloco da ficha responsável por salvar cada campo (rota PATCH parcial).
const BLOCO_DE = {
    polo: 'identificacao', fase: 'identificacao', data_solicitacao: 'identificacao',
    status_entrada: 'identificacao', chance_entrada: 'identificacao',
    acesso_colaborador: 'acessos', gmail_colaborador: 'acessos', grupo_whatsapp: 'acessos', link_whatsapp: 'acessos', reuniao_onboarding: 'acessos',
    planilha_produtos: 'produtos', listagem: 'produtos', publicacao: 'produtos', decola: 'produtos', campanha_criada: 'produtos', central_promocao: 'produtos',
    contextos_logistica: 'logistica', me1: 'logistica', integracao_me1: 'logistica', integradora: 'logistica', places: 'logistica', erp: 'logistica',
};
// Campos que dão pra salvar SEM ficha (via empresas.update). O resto exige ficha.
const SEM_FICHA_OK = ['fase', 'polo'];

// Rótulos curtos das respostas que o CLIENTE dá no link do Onboarding. A resposta crua vai
// inteira no payload (é a identidade do filtro e o que sai no .xlsx); estes rótulos só
// encurtam a exibição — a frase mais longa tem 92 caracteres e estoura a célula e o funil.
// Chave = valor exato de MlbImplementacao::CHECKLIST; se divergir, cai no valor cru.
const PERFIL_PRODUTOS_CURTO = {
    'Produtos pequenos, leves e monovolumes que podem ser enviados normalmente pelo Mercado Envios': 'Pequeno / monovolume',
    'Produtos grandes, volumosos, multivolumes e/ou com mais de 50 kg': 'Grande / multivolume',
    'Ainda não sei qual será a melhor opção de envio': 'Ainda não sabe',
};
const CANAIS_CURTO = {
    'Não vendo em outros canais': 'Não vende',
};

const STATUS_ENVIO_LABELS = { falta_enviar: 'Pendente', enviado: 'Enviado', concluido: 'Concluído' };
const STATUS_ENVIO_BADGE = {
    falta_enviar: 'text-red-300 bg-red-500/10 border-red-500/20',
    enviado:      'text-amber-300 bg-amber-500/10 border-amber-500/20',
    concluido:    'text-emerald-300 bg-emerald-500/10 border-emerald-500/20',
};

const CARD = cn(
    'relative overflow-hidden rounded-2xl border border-white/[0.08] bg-white/[0.02] p-5 lg:p-6',
    'before:absolute before:inset-x-0 before:top-0 before:h-px before:bg-gradient-to-r before:from-transparent before:via-white/[0.10] before:to-transparent',
);

// ── Células "fantasma" (look de planilha) ─────────────────────────────────────────
// O valor aparece como TEXTO limpo; a moldura de campo (borda + leve fundo) só surge no
// hover/foco. Altura por PADDING (não h-8 fixo — com `select{appearance:none}` do app.css
// a altura fixa cortava o texto). `!bg-transparent` vence a regra global
// `select{background:#1a1c24}` (fora de @layer) p/ o select ficar translúcido parado.
const CELL = 'w-full rounded-md text-[12px] px-2 py-1.5 leading-tight border border-transparent !bg-transparent outline-none cursor-pointer transition-colors hover:border-white/15 hover:!bg-white/[0.06] focus:border-ecf-yellow/60 focus:!bg-white/[0.07] disabled:opacity-40';
const CELL_TXT = cn(CELL, 'cursor-text');

const fmtPct = (n) => `${Number(n ?? 0).toFixed(0)}%`;
const estagioKey = (e) => (e?.estagio && e.estagio !== '') ? e.estagio : SEM_ESTAGIO;

// Cor do texto por Fase M — hierarquia rápida na grade.
const COR_FASE = { 'Encaminhar Comercial': 'text-white/45', 'Aceite no Projeto': 'text-fuchsia-300', M0: 'text-violet-300', M1: 'text-sky-300', M2: 'text-amber-200', M3: 'text-amber-300', M4: 'text-emerald-300', Acompanhamento: 'text-cyan-300', Encerrado: 'text-white/40', 'Protocolo Churn': 'text-orange-300', 'Desistência': 'text-rose-300', Churn: 'text-red-300' };
const corFase = (f) => COR_FASE[f] ?? 'text-white/70';

// Tag de fase (pílula) exibida na coluna Empresa em TODAS as lentes. A coluna "Fase" só
// existe na Geral e no funil; nas outras (Acessos, Produtos, Logística, Financeiro) o
// usuário perdia a referência de onde a empresa está — e mesmo na Geral, que rola muito
// na horizontal, a coluna Empresa é a congelada: a fase precisa viajar junto com ela.
const BADGE_FASE = {
    'Encaminhar Comercial': 'text-white/55 bg-white/[0.06] border-white/15',
    'Aceite no Projeto':    'text-fuchsia-200 bg-fuchsia-500/10 border-fuchsia-500/25',
    M0:                     'text-violet-200 bg-violet-500/10 border-violet-500/25',
    M1:                     'text-sky-200 bg-sky-500/10 border-sky-500/25',
    M2:                     'text-amber-200 bg-amber-500/10 border-amber-500/25',
    M3:                     'text-amber-100 bg-amber-400/10 border-amber-400/30',
    M4:                     'text-emerald-200 bg-emerald-500/10 border-emerald-500/25',
    Fechamento:             'text-teal-200 bg-teal-500/10 border-teal-500/25',
    Acompanhamento:         'text-cyan-200 bg-cyan-500/10 border-cyan-500/25',
    Encerrado:              'text-white/45 bg-white/[0.05] border-white/10',
    'Protocolo Churn':      'text-orange-200 bg-orange-500/10 border-orange-500/25',
    'Desistência':          'text-rose-200 bg-rose-500/10 border-rose-500/25',
    Churn:                  'text-red-200 bg-red-500/10 border-red-500/25',
};
const badgeFase = (f) => BADGE_FASE[f] ?? 'text-white/50 bg-white/[0.05] border-white/10';

function TagFase({ fase, polo }) {
    return (
        <span
            className={cn('inline-flex shrink-0 items-center rounded-full border px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide', badgeFase(fase))}
            title={`Fase: ${fase || 'sem fase'}${polo ? ` · Polo: ${polo}` : ''}`}>
            {fase || 'sem fase'}
        </span>
    );
}

// Cor do texto por valor de onboarding (verde=ok · âmbar=em progresso · vermelho=bloqueio).
// Espelha a classificação da ficha (corStatus) — só a cor do texto, p/ a grade escaneável.
const VAL_POS  = ['Configurado', 'Com acesso', 'Já enviado', 'Já listado', 'Concluído', 'Concluido', 'Sim', 'Ativo', 'Checklist realizado', 'Feito', 'Alta'];
const VAL_PROG = ['Configurar', 'Aguardando Ativação', 'Pronto para listar', 'Estágio 2', 'Em contratação', 'Realizando checklist', 'Solicitado', 'Precisa de ME1', 'Aguardando contato', 'Conversando com cliente', 'Pendente com integradora', 'Preenchendo tabela', 'Verificando', 'Agendada', 'em contato', 'Média', 'Reserva - entrada prox mês', 'Mensagem Enviada', 'Falta Aceitar', 'Verificar'];
const VAL_NEG  = ['Sem acesso', 'Banida', 'Protocolo Churn', 'Desistência', 'Churn', 'Encerrado', 'Não', 'Não enviado', 'Suspensa', 'Falta informação', 'Falta emissor fiscal', 'Falta certificado A1', 'Falta endereço fiscal', 'Baixo', 'Abandonou o projeto', 'Não compareceu', 'Não responde', 'Não tem CNPJ', 'Não tem conta ML'];
function corValor(v) {
    if (!v) return 'text-white/25';
    if (VAL_POS.includes(v)) return 'text-emerald-300';
    if (VAL_PROG.includes(v)) return 'text-amber-300';
    if (VAL_NEG.includes(v)) return 'text-red-300';
    return 'text-white/80';
}

// Classificadores de "tom" p/ os indicadores acionáveis do OperacoesPanel (reusam as listas acima).
const toneValor = (v) => (VAL_POS.includes(v) ? 'green' : VAL_PROG.includes(v) ? 'amber' : VAL_NEG.includes(v) ? 'red' : 'neutral');
const TONE_FASE = { 'Encaminhar Comercial': 'neutral', 'Aceite no Projeto': 'violet', M0: 'violet', M1: 'sky', M2: 'amber', M3: 'amber', M4: 'green', Acompanhamento: 'sky', Encerrado: 'neutral', 'Protocolo Churn': 'red', 'Desistência': 'red', Churn: 'red' };
const toneFase = (f) => TONE_FASE[f] ?? 'neutral';

// Coluna do indicador → lente onde ela é editável (p/ navegar ao clicar). null = visível em todas.
const COL_LENTE = {
    situacao: null, responsavel: 'geral', fase: 'geral', estagio: 'geral', envio: 'geral',
    acesso_colaborador: 'acessos', listagem: 'produtos', publicacao: 'produtos',
    me1: 'logistica', integradora: 'logistica', places: 'logistica', erp: 'logistica', fin_status: 'financeiro',
};

// ─── AutoFiltro (estilo Excel) — helpers de domínio ─────────────────────────────────
// Coluna "Situação" (na Empresa): substitui os antigos botões/badges de filtro. Cada
// linha vira um conjunto de flags ativos; o funil filtra por qualquer um deles.
const SITUACAO_LABEL = {
    problema:       'Com problema',
    fora_meta:      'Desconsiderada da meta',
    fora_prazo:     'Fora do prazo',
    pendente_envio: 'Pendente de envio',
    sem_ficha:      'Sem ficha',
    ads_off:        'ADS desligado',
    ok:             'Sem pendências',
};
function situacaoDe(e) {
    const f = [];
    if (e.problema)                      f.push('problema');
    // Problema que tira da meta é um recorte próprio (curadoria da Distribuição de status).
    if (e.problema_desconsidera_meta)    f.push('fora_meta');
    if (e.fora_do_prazo)                 f.push('fora_prazo');
    if (e.status_envio === 'falta_enviar') f.push('pendente_envio');
    if (!e.impl_id)                      f.push('sem_ficha');
    if (e.ads_desligado)                 f.push('ads_off');
    return f.length ? f : ['ok'];
}

// Texto livre (observação do cliente) → uma linha curta para caber no funil do filtro.
// As quebras de linha viram espaço: o dropdown é de uma linha só.
function encurtaTexto(v, max = 60) {
    const s = String(v ?? '').replace(/\s+/g, ' ').trim();
    return s.length > max ? `${s.slice(0, max)}…` : s;
}

// Data ISO (Y-m-d) → rótulo BR nas opções do filtro (sem fuso: string pura).
function fmtDataBR(v) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(v));
    return m ? `${m[3]}/${m[2]}/${m[1]}` : String(v);
}

// Campos de select editável cujo valor criado inline vira opção para as demais empresas
// (alimenta `valoresPresentes`). `fase` entra aqui só para reaproveitar valores legados no
// dropdown — criar fase nova é bloqueado no EditSelect (ver `criavel`).
const CAMPOS_CRIAVEIS = ['fase', 'polo', 'reuniao_onboarding', 'acesso_colaborador', 'listagem', 'publicacao', 'decola', 'central_promocao', 'me1', 'integradora', 'places', 'erp'];

// ─── Edição em MASSA ────────────────────────────────────────────────────────────────
// Campos que exigem ficha (o backend IGNORA empresas sem ficha p/ estes; fase/polo não).
const CAMPOS_SO_FICHA = ['responsavel_id', 'status_envio', 'status_entrada', 'chance_entrada', 'reuniao_onboarding', 'acesso_colaborador', 'gmail_colaborador', 'grupo_whatsapp', 'planilha_produtos', 'listagem', 'publicacao', 'decola', 'campanha_criada', 'central_promocao', 'contextos_logistica', 'me1', 'integracao_me1', 'integradora', 'places', 'erp', 'data_solicitacao'];

// Caixa de seleção temática (mesmo visual do AutoFiltro). state: 'on' | 'off' | 'ind'.
function CaixaSel({ state }) {
    return (
        <span className={cn('flex h-4 w-4 shrink-0 items-center justify-center rounded border transition-colors',
            state === 'off' ? 'border-white/25 bg-transparent' : 'border-ecf-yellow bg-ecf-yellow')}>
            {state === 'on'  && <Check size={12} className="text-black" strokeWidth={3} />}
            {state === 'ind' && <Minus size={12} className="text-black" strokeWidth={3} />}
        </span>
    );
}

// Botão de ação rápida na barra de lote: abre popover (p/ cima) com opções; escolher chama onPick.
function AcaoLote({ icon: Icon, label, opcoes, onPick, busca = false }) {
    const [open, setOpen] = useState(false);
    const [q, setQ] = useState('');
    const ql = q.trim().toLowerCase();
    const lista = busca && ql ? opcoes.filter((o) => (o.label ?? '').toLowerCase().includes(ql)) : opcoes;
    return (
        <Popover.Root open={open} onOpenChange={(v) => { setOpen(v); if (v) setQ(''); }}>
            <Popover.Trigger asChild>
                <button type="button"
                    className="inline-flex items-center gap-1.5 rounded-lg border border-white/[0.1] bg-white/[0.04] px-2.5 py-1.5 text-[12px] font-semibold text-white/85 transition hover:border-white/25 hover:bg-white/[0.08]">
                    <Icon size={13} /> {label} <ChevronDown size={12} className="text-white/40" />
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="top" align="start" sideOffset={8}
                    className="z-[60] w-56 rounded-xl border border-white/10 bg-ecf-card p-1.5 text-white shadow-2xl shadow-black/50 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95">
                    {busca && (
                        <div className="relative mb-1.5">
                            <Search size={12} className="absolute left-2 top-1/2 -translate-y-1/2 text-white/30" />
                            <input autoFocus value={q} onChange={(e) => setQ(e.target.value)} placeholder="Pesquisar…"
                                className="w-full rounded-lg border border-white/[0.08] bg-white/[0.03] pl-7 pr-2 py-1.5 text-[12px] text-white outline-none focus:border-ecf-yellow/40" />
                        </div>
                    )}
                    <div className="max-h-64 overflow-y-auto">
                        {lista.length === 0 && <p className="px-2 py-3 text-center text-[11px] text-white/25">Nenhuma opção.</p>}
                        {lista.map((o) => (
                            <button key={String(o.value)} type="button" onClick={() => { setOpen(false); onPick(o.value); }}
                                className="flex w-full items-center rounded-lg px-2 py-1.5 text-left text-[12px] text-white/85 transition hover:bg-white/[0.06]">
                                {o.label}
                            </button>
                        ))}
                    </div>
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

// Controle de valor de UM campo dentro do drawer multi-campo.
function CampoLote({ campo, valor, onChange }) {
    const cls = 'w-full rounded-lg border border-white/[0.1] bg-ecf-bg px-2.5 py-1.5 text-[12px] text-white outline-none focus:border-ecf-yellow/40';
    if (campo.tipo === 'bool') {
        return (
            <div className="flex gap-1.5">
                {[['1', 'Sim'], ['0', 'Não']].map(([v, l]) => (
                    <button key={v} type="button" onClick={() => onChange(v)}
                        className={cn('rounded-lg border px-3 py-1 text-[12px] transition', String(valor) === v ? 'border-ecf-yellow/50 bg-ecf-yellow/10 text-ecf-yellow' : 'border-white/10 text-white/60 hover:text-white')}>{l}</button>
                ))}
            </div>
        );
    }
    if (campo.tipo === 'date') return <input type="date" value={valor ?? ''} onChange={(e) => onChange(e.target.value)} className={cls} />;
    if (campo.tipo === 'text') return <input type="text" value={valor ?? ''} onChange={(e) => onChange(e.target.value)} placeholder="valor…" className={cls} />;
    return (
        <select value={valor ?? ''} onChange={(e) => onChange(e.target.value)} className={cls}>
            <option value="" className="bg-ecf-card">— selecione —</option>
            {campo.opcoes.map((o) => <option key={String(o.value)} value={o.value} className="bg-ecf-card text-white">{o.label}</option>)}
        </select>
    );
}

// Drawer lateral "Editar vários…" — marca só os campos a alterar; os demais permanecem.
function DrawerLote({ aberto, onFechar, count, semFichaCount, campos, onAplicar, busy }) {
    const [ativos, setAtivos]     = useState(() => new Set());
    const [rascunho, setRascunho] = useState({});
    useEffect(() => { if (aberto) { setAtivos(new Set()); setRascunho({}); } }, [aberto]);
    if (!aberto) return null;

    const toggle = (campo) => setAtivos((s) => { const n = new Set(s); if (n.has(campo)) n.delete(campo); else n.add(campo); return n; });
    // Só entra em `changes` campo marcado COM valor definido — "marcado porém vazio" é no-op
    // (evita limpar dados em massa por engano); o backend converte '' → null só se enviado.
    const changes = {};
    ativos.forEach((c) => { const v = rascunho[c]; if (v !== undefined && v !== '') changes[c] = v; });
    const nMud = Object.keys(changes).length;
    const temSoFicha = Object.keys(changes).some((c) => CAMPOS_SO_FICHA.includes(c));

    return (
        <div className="fixed inset-0 z-[70] flex justify-end">
            <div className="absolute inset-0 bg-black/60 backdrop-blur-sm" onClick={onFechar} />
            <div className="relative flex h-full w-full max-w-md flex-col border-l border-white/10 bg-ecf-card shadow-2xl animate-in slide-in-from-right duration-200">
                <div className="flex items-center justify-between border-b border-white/10 px-5 py-4">
                    <div>
                        <h3 className="font-semibold text-white">Editar em massa</h3>
                        <p className="mt-0.5 text-[12px] text-white/40">{count} empresa{count === 1 ? '' : 's'} selecionada{count === 1 ? '' : 's'}</p>
                    </div>
                    <button onClick={onFechar} className="text-white/40 transition hover:text-white"><X size={18} /></button>
                </div>
                <div className="flex-1 space-y-2 overflow-y-auto px-5 py-4">
                    <p className="mb-1 text-[11px] text-white/35">Marque só os campos que quer alterar. Os demais permanecem como estão.</p>
                    {campos.map((c) => {
                        const on = ativos.has(c.campo);
                        return (
                            <div key={c.campo} className={cn('rounded-xl border p-2.5 transition', on ? 'border-ecf-yellow/30 bg-ecf-yellow/[0.04]' : 'border-white/[0.06] bg-white/[0.02]')}>
                                <button type="button" onClick={() => toggle(c.campo)} className="flex w-full items-center gap-2 text-left">
                                    <CaixaSel state={on ? 'on' : 'off'} />
                                    <span className={cn('text-[13px] font-medium', on ? 'text-white' : 'text-white/60')}>{c.label}</span>
                                    {CAMPOS_SO_FICHA.includes(c.campo) && <span className="ml-auto text-[9px] text-amber-200/60">requer ficha</span>}
                                </button>
                                {on && <div className="mt-2 pl-6"><CampoLote campo={c} valor={rascunho[c.campo]} onChange={(v) => setRascunho((s) => ({ ...s, [c.campo]: v }))} /></div>}
                            </div>
                        );
                    })}
                </div>
                <div className="space-y-2 border-t border-white/10 px-5 py-4">
                    {temSoFicha && semFichaCount > 0 && (
                        <p className="flex items-center gap-1.5 text-[11px] text-amber-300/80"><AlertTriangle size={12} /> {semFichaCount} sem ficha ser{semFichaCount === 1 ? 'á' : 'ão'} ignorada{semFichaCount === 1 ? '' : 's'} nos campos que exigem ficha.</p>
                    )}
                    <div className="flex items-center gap-2">
                        <button type="button" disabled={nMud === 0 || busy} onClick={() => onAplicar(changes)}
                            className={cn('inline-flex flex-1 items-center justify-center gap-1.5 rounded-lg px-3 py-2 text-[13px] font-semibold transition',
                                nMud === 0 || busy ? 'cursor-default bg-white/[0.05] text-white/30' : 'bg-ecf-yellow text-black hover:bg-ecf-yellow/90')}>
                            {busy ? <RefreshCw size={14} className="animate-spin" /> : <Check size={14} />}
                            Aplicar{nMud > 0 ? ` ${nMud} ` : ' '}a {count}
                        </button>
                        <button type="button" onClick={onFechar} className="rounded-lg border border-white/10 px-3 py-2 text-[13px] text-white/60 transition hover:text-white">Cancelar</button>
                    </div>
                </div>
            </div>
        </div>
    );
}

// Toast de resultado + Desfazer (undo), auto-oculta.
function ToastLote({ info, temUndo, onUndo, onFechar, busy }) {
    if (!info) return null;
    return (
        <div className="fixed inset-x-0 bottom-24 z-[65] flex justify-center px-4 animate-in fade-in slide-in-from-bottom-2 duration-200">
            <div className="flex items-center gap-3 rounded-xl border border-white/10 bg-ecf-card px-4 py-2.5 shadow-2xl shadow-black/60">
                {info.erro ? (
                    <>
                        <span className="inline-flex items-center gap-1.5 text-[12px] text-red-300"><AlertTriangle size={13} /> Falha ao aplicar.</span>
                        {temUndo && (
                            <button type="button" onClick={onUndo} disabled={busy}
                                className="inline-flex items-center gap-1 rounded-lg bg-white/[0.06] px-2 py-1 text-[12px] font-semibold text-ecf-yellow transition hover:bg-white/[0.1] disabled:opacity-50">
                                <Undo2 size={12} /> Tentar desfazer de novo
                            </button>
                        )}
                    </>
                ) : (
                    <>
                        <Check size={14} className="text-emerald-400" />
                        <span className="text-[12px] text-white">
                            <b>{info.aplicadas}</b> empresa{info.aplicadas === 1 ? '' : 's'} alterada{info.aplicadas === 1 ? '' : 's'}
                            {info.ignoradas?.length ? <span className="text-amber-300/80"> · {info.ignoradas.length} ignorada{info.ignoradas.length === 1 ? '' : 's'}</span> : null}
                        </span>
                        {temUndo && (
                            <button type="button" onClick={onUndo} disabled={busy}
                                className="inline-flex items-center gap-1 rounded-lg bg-white/[0.06] px-2 py-1 text-[12px] font-semibold text-ecf-yellow transition hover:bg-white/[0.1] disabled:opacity-50">
                                <Undo2 size={12} /> Desfazer
                            </button>
                        )}
                    </>
                )}
                <button type="button" onClick={onFechar} className="text-white/30 transition hover:text-white"><X size={13} /></button>
            </div>
        </div>
    );
}

// ─── Modal "Arquivados" ───────────────────────────────────────────────────────────
// Lista as empresas arquivadas (ausentes na planilha V2). Só leitura + "Desarquivar".
// Nada aqui conta em metas/faturamento/painel — é o "limbo" reversível.
function ArquivadasModal({ arquivadas = [], onDesarquivar, onClose }) {
    const [q, setQ] = useState('');
    const ql = q.trim().toLowerCase();
    const lista = ql
        ? arquivadas.filter((a) => `${a.nome} ${a.cust_id ?? ''} ${a.polo ?? ''}`.toLowerCase().includes(ql))
        : arquivadas;
    return (
        <div className="fixed inset-0 z-[70] flex items-center justify-center p-4">
            <div className="absolute inset-0 bg-black/60 backdrop-blur-sm" onClick={onClose} />
            <div className="relative flex max-h-[85vh] w-full max-w-3xl flex-col overflow-hidden rounded-2xl border border-white/10 bg-ecf-card shadow-2xl">
                <div className="flex items-center justify-between border-b border-white/10 px-5 py-4">
                    <div>
                        <h3 className="flex items-center gap-2 font-semibold text-white"><Archive size={16} /> Empresas arquivadas</h3>
                        <p className="mt-0.5 text-[12px] text-white/40">{arquivadas.length} empresa{arquivadas.length === 1 ? '' : 's'} · fora do projeto Polos (não contam em metas, faturamento nem no painel).</p>
                    </div>
                    <button onClick={onClose} className="text-white/40 transition hover:text-white"><X size={18} /></button>
                </div>
                <div className="border-b border-white/[0.06] px-5 py-3">
                    <div className="relative">
                        <Search size={13} className="absolute left-2.5 top-1/2 -translate-y-1/2 text-white/30" />
                        <input value={q} onChange={(e) => setQ(e.target.value)} placeholder="Buscar arquivada…"
                            className="w-full rounded-lg border border-white/[0.08] bg-white/[0.03] pl-8 pr-3 py-1.5 text-[12px] text-white/90 outline-none focus:border-ecf-yellow/40" />
                    </div>
                </div>
                <div className="flex-1 overflow-auto">
                    {lista.length === 0 ? (
                        <p className="px-5 py-12 text-center text-sm text-white/25">{arquivadas.length === 0 ? 'Nenhuma empresa arquivada.' : 'Nenhuma arquivada neste filtro.'}</p>
                    ) : (
                        <table className="w-full text-left text-[12px]">
                            <thead className="sticky top-0 bg-ecf-card">
                                <tr className="border-b border-white/[0.1] text-white/45 text-[11px] uppercase tracking-wider">
                                    <th className="px-4 py-2.5 font-semibold">Empresa</th>
                                    <th className="px-3 py-2.5 font-semibold">Fase</th>
                                    <th className="px-3 py-2.5 font-semibold">Polo</th>
                                    <th className="px-3 py-2.5 font-semibold">Arquivada em</th>
                                    <th className="px-3 py-2.5 font-semibold">Motivo</th>
                                    <th className="px-4 py-2.5" />
                                </tr>
                            </thead>
                            <tbody>
                                {lista.map((a) => (
                                    <tr key={a.id} className="border-b border-white/[0.05] hover:bg-white/[0.02]">
                                        <td className="px-4 py-2.5">
                                            <div className="flex items-center gap-2">
                                                <span className="font-semibold text-white/90">{a.nome}</span>
                                                {a.cust_id && <span className="rounded border border-white/10 bg-white/[0.04] px-1 py-0.5 font-mono text-[10px] text-white/45">{a.cust_id}</span>}
                                            </div>
                                        </td>
                                        <td className="px-3 py-2.5 text-white/60">{a.fase || '—'}</td>
                                        <td className="px-3 py-2.5 text-white/60">{a.polo || '—'}</td>
                                        <td className="px-3 py-2.5 tabular-nums text-white/50">{a.arquivado_em || '—'}</td>
                                        <td className="max-w-[220px] truncate px-3 py-2.5 text-white/45" title={a.arquivado_motivo ?? ''}>{a.arquivado_motivo || '—'}</td>
                                        <td className="px-4 py-2.5 text-right">
                                            <button type="button" onClick={() => onDesarquivar(a)}
                                                className="inline-flex items-center gap-1 rounded-lg border border-emerald-500/30 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 transition hover:bg-emerald-500/20">
                                                <Undo2 size={12} /> Desarquivar
                                            </button>
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    )}
                </div>
            </div>
        </div>
    );
}

function Barra({ pct, cor }) {
    const p = Math.max(0, Math.min(100, Number(pct ?? 0)));
    return (
        <div className="h-1.5 w-full rounded-full bg-white/[0.06] overflow-hidden">
            <div className="h-full rounded-full transition-all" style={{ width: `${p}%`, background: cor || '#ffe600' }} />
        </div>
    );
}

// ─── Desempenho da grade ───────────────────────────────────
// Guarda o valor mais recente numa ref para que um callback possa lê-lo sem entrar nas
// dependências do useCallback. Serve para dar IDENTIDADE ESTÁVEL a `on`/`onToggleSel`: se
// eles mudassem a cada render, o memo() de LinhaPainel nunca pegaria e um clique numa única
// caixa de seleção redesenharia as ~180 linhas da grade.
function useLatest(valor) {
    const ref = useRef(valor);
    useEffect(() => { ref.current = valor; });
    return ref;
}

// Opções de <select> sob demanda.
// A lente Geral tem ~16 selects por linha; com o catálogo inteiro renderizado de largada
// isso colocava ~23 mil <option> na página (~180 empresas x ~130 opções). Era o que travava
// a rolagem, o filtro e até o "Inspecionar" do navegador — o custo é do DOM, não do dado.
// Aqui o select nasce só com a opção do valor atual e recebe a lista completa no primeiro
// contato (mouse, foco ou teclado).
// `flushSync` é obrigatório: sem ele o React aplicaria a lista só DEPOIS que o navegador já
// tivesse aberto o dropdown nativo, e o primeiro clique mostraria uma lista curta.
function useOpcoesSobDemanda() {
    const [pronto, setPronto] = useState(false);
    const aoAbrir = useMemo(() => {
        const ativar = () => { if (!pronto) flushSync(() => setPronto(true)); };
        return { onMouseDown: ativar, onFocus: ativar, onKeyDown: ativar, onTouchStart: ativar };
    }, [pronto]);
    return [pronto, aoAbrir];
}

// ─── Editores inline (planilha) ─────────────────────────────────────────────────────
// Cada editor salva sozinho. Campos do onboarding exigem ficha; sem ela mostram um
// hint "criar ficha" no lugar do controle (exceto fase/polo, que salvam via empresa).
function exigeFicha(campo, e) {
    return !e.impl_id && !SEM_FICHA_OK.includes(campo);
}

function SemFicha({ onCriar }) {
    return (
        <button onClick={onCriar} title="Criar ficha de onboarding para liberar a edição"
            className="inline-flex items-center gap-1 text-white/25 hover:text-ecf-yellow text-[11px] transition">
            <FilePlus2 size={11} /> criar ficha
        </button>
    );
}

const NOVO_VALOR = '__novo__';
// `criavel={false}` esconde o "＋ Criar novo valor…" — usado só na Fase, domínio fechado que
// alimenta FASE_PARA_PROJETO no backend (fase inventada tiraria a empresa do projeto POLOS).
function EditSelect({ e, campo, opcoes = [], presentes = [], onSave, onCriar, placeholder = '—', cor, criavel = true }) {
    // Hook SEMPRE no topo (Rules of Hooks) — o early-return de "sem ficha" vem depois.
    const [pronto, aoAbrir] = useOpcoesSobDemanda();
    if (exigeFicha(campo, e)) return <SemFicha onCriar={onCriar} />;
    const val = e[campo] ?? '';
    const corTxt = val ? (cor ? cor(val) : 'text-white/85') : 'text-white/25';
    // Opções = catálogo ∪ valores presentes nos dados ∪ valor atual (dedup, ordem preservada).
    // Só é montada quando o select vai abrir — ver useOpcoesSobDemanda.
    const lista = [];
    if (pronto) {
        const vistos = new Set();
        for (const o of [...opcoes, ...presentes, val]) {
            if (o && !vistos.has(o)) { vistos.add(o); lista.push(o); }
        }
    }
    const aoMudar = (ev) => {
        const v = ev.target.value;
        if (v === NOVO_VALOR) {
            const novo = (window.prompt('Novo valor para este campo:') ?? '').trim();
            if (novo && novo !== val) onSave(e, campo, novo);
            return; // o <select> volta ao valor atual no re-render (preserveState)
        }
        onSave(e, campo, v === '' ? null : v);
    };
    return (
        <select
            value={val}
            onChange={aoMudar}
            {...aoAbrir}
            style={{ backgroundColor: 'transparent' }}
            className={cn(CELL, corTxt, val && 'font-medium')}
        >
            <option value="" className="bg-ecf-card text-white/50">{placeholder}</option>
            {pronto ? (
                <>
                    {lista.map((o) => <option key={o} value={o} className="bg-ecf-card text-white">{o}</option>)}
                    {criavel && <option value={NOVO_VALOR} className="bg-ecf-card text-ecf-yellow">＋ Criar novo valor…</option>}
                </>
            ) : (
                // Fechado: só o valor atual, para o <select> exibir o texto certo.
                val ? <option value={val} className="bg-ecf-card text-white">{val}</option> : null
            )}
        </select>
    );
}

function EditToggle({ e, campo, onSave, onCriar }) {
    if (exigeFicha(campo, e)) return <SemFicha onCriar={onCriar} />;
    const v = e[campo] === true;
    return (
        <button
            type="button"
            onClick={() => onSave(e, campo, !v)}
            className={cn('inline-flex items-center gap-1 rounded-full border px-2.5 py-1 text-[11px] font-semibold transition-all',
                v ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-300'
                  : 'border-transparent bg-transparent text-white/35 hover:border-white/15 hover:text-white/70')}
        >
            {v ? <Check size={11} /> : null}{v ? 'Sim' : 'Não'}
        </button>
    );
}

function EditText({ e, campo, onSave, onCriar, placeholder = '—', wide }) {
    // Hooks SEMPRE no topo (Rules of Hooks): impl_id muda em runtime ao "criar ficha"
    // (reload com preserveState mantém a mesma instância) — o early-return abaixo dos
    // hooks trocaria a contagem de hooks entre renders e quebraria a árvore React.
    const [v, setV] = useState(e[campo] ?? '');
    // Sincroniza se o valor externo mudar (reload).
    useEffect(() => { setV(e[campo] ?? ''); }, [e[campo]]);
    if (exigeFicha(campo, e)) return <SemFicha onCriar={onCriar} />;
    const salvar = () => { if ((v ?? '') !== (e[campo] ?? '')) onSave(e, campo, v === '' ? null : v); };
    return (
        <input
            type="text"
            value={v}
            placeholder={placeholder}
            onChange={(ev) => setV(ev.target.value)}
            onBlur={salvar}
            onKeyDown={(ev) => { if (ev.key === 'Enter') ev.currentTarget.blur(); }}
            className={cn(CELL_TXT, v ? 'text-white/85' : 'text-white/40', wide && 'min-w-[200px]')}
        />
    );
}

function EditDate({ e, campo, onSave, onCriar }) {
    if (exigeFicha(campo, e)) return <SemFicha onCriar={onCriar} />;
    return (
        <input
            type="date"
            value={e[campo] ?? ''}
            onChange={(ev) => onSave(e, campo, ev.target.value === '' ? null : ev.target.value)}
            className={cn(CELL, e[campo] ? 'text-white/85' : 'text-white/40')}
        />
    );
}

/**
 * PolosPainel — Aba unificada (rota mlb.polos-painel). Modelo "planilha":
 * tabela plana com lentes (Geral/Acessos/Produtos/Logística/Financeiro), TODOS os
 * campos do onboarding editáveis INLINE — sem abrir a ficha. Financeiro (admin) vem
 * de endpoint async separado (não vaza p/ não-admin; edição inline fica instantânea).
 */
export default function PolosPainel({
    isAdmin  = false,
    empresas = [],
    arquivadas = [],
    usuarios = [],
    opcoes   = {},
    metasEntrada = [],
    tarefasMeta = [],
    proximosPassos = [],
    checklist = [],
    erp_opcoes = [],
    integrador_opcoes = [],
    global_padroes = {},
    podeCriarOnboarding = false,
}) {
    const { asset_url, csrf_token } = usePage().props;
    const appUrl = asset_url ?? '';

    // ── Lentes ──
    const LENTES = useMemo(() => {
        const base = [
            { key: 'geral',     label: 'Geral' },
            { key: 'metas',     label: 'Metas' },
            { key: 'acessos',   label: 'Acessos & Setup' },
            { key: 'produtos',  label: 'Produtos & Publicação' },
            { key: 'logistica', label: 'Logística' },
        ];
        const comPerformance = isAdmin ? [...base, { key: 'financeiro', label: 'Performance' }] : base;
        // Onboarding (10/12/2026): as empresas criadas pelo "+ Novo Onboarding", de qualquer
        // fase — ver empresasOnboarding. Fica ao lado de Performance, a pedido.
        return [...comPerformance, { key: LENTE_ONBOARDING, label: 'Onboarding' }];
    }, [isAdmin]);
    const [lente, setLente] = useState('geral');
    // Escopo M1–M4 ligado por padrão (persistido enquanto a aba viver). Ver FASES_ESCOPO.
    const [soEscopo, setSoEscopo] = useState(() => {
        try { return window.sessionStorage.getItem('polos-painel-escopo') !== 'todas'; } catch (_) { return true; }
    });
    useEffect(() => {
        try { window.sessionStorage.setItem('polos-painel-escopo', soEscopo ? 'escopo' : 'todas'); } catch (_) { /* quota/priv */ }
    }, [soEscopo]);
    // Escopo da lente Onboarding: "Em onboarding" ligado por padrão, guardado do mesmo jeito.
    // Independente do "Só M1–M4": um não mexe no outro. Ver FASES_EM_ONBOARDING.
    const [onbSoEmOnboarding, setOnbSoEmOnboarding] = useState(() => {
        try { return window.sessionStorage.getItem('polos-painel-onb-escopo') !== 'todas'; } catch (_) { return true; }
    });
    useEffect(() => {
        try { window.sessionStorage.setItem('polos-painel-onb-escopo', onbSoEmOnboarding ? 'em-onboarding' : 'todas'); } catch (_) { /* quota/priv */ }
    }, [onbSoEmOnboarding]);
    // Sub-visão da lente Metas: "Entrantes (M0)" (espelha o PDF) | "Visão geral" (MetasPanel)
    // | "Tarefas do time" (cartões com meta editável da tela Tarefas do Modo TV — TKT-0017).
    const [metaView, setMetaView] = useState('entrantes');

    // Metas de entrantes por região × mês (aba Metas) — seed das props; edição otimista.
    const [metas, setMetas] = useState(metasEntrada);
    // Re-seed quando a prop volta do servidor (o Modo TV recarrega sozinho a cada N min).
    useEffect(() => { setMetas(metasEntrada); }, [metasEntrada]);

    // ── Filtros: só a busca global fica no topo; o resto vive nos cabeçalhos (AutoFiltro). ──
    // Busca persistida em sessionStorage (Req 13: sobrevive a reload enquanto no módulo).
    const [busca, setBusca] = useState(() => {
        try { return window.sessionStorage.getItem('polos-painel-busca') ?? ''; } catch (_) { return ''; }
    });
    useEffect(() => {
        try { window.sessionStorage.setItem('polos-painel-busca', busca); } catch (_) { /* quota/priv */ }
    }, [busca]);

    // ── Seleção + edição em massa ──
    const [selecionadas, setSelecionadas] = useState(() => new Set());
    const [ancora, setAncora]             = useState(null);
    const [loteBusy, setLoteBusy]         = useState(false);
    const [undoData, setUndoData]         = useState(null);   // { items: [...] } p/ desfazer
    const [undoInfo, setUndoInfo]         = useState(null);   // { aplicadas, ignoradas } | { erro }
    const [drawerLote, setDrawerLote]     = useState(false);

    const [expandida, setExpandida]   = useState(null);
    const [verModal, setVerModal]     = useState(null);   // empresa aberta no modal "Ver"
    const [telaCheia, setTelaCheia]   = useState(false);  // modo planilha em tela cheia
    // Persistido em sessionStorage: a recarga automática de dados (5 min) e o reload
    // completo que o Inertia dispara quando sai versão nova remontam a página — sem isto,
    // a TV caía sozinha do Modo TV e alguém tinha que reabrir na mão.
    const [modoTv, setModoTv] = useState(() => {
        try { return window.sessionStorage.getItem('polos-painel-tv') === '1'; } catch (_) { return false; }
    });
    useEffect(() => {
        try { window.sessionStorage.setItem('polos-painel-tv', modoTv ? '1' : '0'); } catch (_) { /* quota/priv */ }
    }, [modoTv]);
    const [mostrarArquivadas, setMostrarArquivadas] = useState(false); // modal "Arquivados"
    const [editNota, setEditNota]     = useState({});
    const [semanal, setSemanal]       = useState({});   // `${cust_id}|${mes}` -> { semanas, total, totalAds, loading, erro }
    const [ppas, setPpas]             = useState({});   // mlb_empresa_id -> { lista, loading, erro }
    const [pendencias, setPendencias] = useState({});   // mlb_empresa_id -> { lista, loading, erro } (Analista de Conta, TKT-0035)

    // ── Financeiro (admin) — carregado async, separado do payload operacional ──
    const [mes, setMes]           = useState(null);   // null = mês default do backend
    const [fin, setFin]           = useState(null);   // { custNorm: {...} }
    const [finErro, setFinErro]   = useState(false);  // falha no fetch financeiro (≠ "sem meta")
    const [cockpit, setCockpit]   = useState(null);
    const [finLoading, setFinLoading] = useState(false);
    const [cockpitAberto, setCockpitAberto] = useState(false); // recolhido por padrão
    const [novaImpl, setNovaImpl] = useState(false); // modal "+ Novo Onboarding" (TKT-0047)
    const [sincronizando, setSincronizando] = useState(false);
    const [syncMsg, setSyncMsg] = useState(null);
    // Meta ÚNICA de faturamento (R$) — override local após editar (null = usa a do backend).
    const [metaFatOverride, setMetaFatOverride] = useState(null);
    const [editandoMeta, setEditandoMeta] = useState(false);
    const [metaInput, setMetaInput] = useState('');
    // Contador de recarga do financeiro — o Modo TV o incrementa p/ refazer o fetch sem F5.
    const [finTick, setFinTick] = useState(0);

    useEffect(() => {
        if (!isAdmin) return;
        let vivo = true;
        setFinLoading(true);
        setFinErro(false);
        const url = route('mlb.polos-painel.financeiro', mes ? { mes } : {});
        fetch(url, { headers: { Accept: 'application/json' } })
            .then((r) => r.json())
            .then((d) => { if (!vivo) return; setCockpit(d.cockpit ?? null); setFin(d.financeiro ?? {}); })
            .catch(() => { if (vivo) { setFin({}); setFinErro(true); } })
            .finally(() => { if (vivo) setFinLoading(false); });
        return () => { vivo = false; };
    }, [isAdmin, mes, finTick]);

    const mesEfetivo = mes ?? cockpit?.mesSelecionado ?? null;
    const parcial    = cockpit?.parcial ?? false;
    const fechado    = !parcial;
    const polosCk    = cockpit?.polos ?? [];
    // useMemo p/ o objeto não nascer novo a cada render — é prop de todas as linhas e
    // furaria o memo() de LinhaPainel enquanto o cockpit não tivesse carregado.
    const adsLimites = useMemo(() => cockpit?.adsLimites ?? { teto: 3000, alerta1: 1000, alerta2: 2000 }, [cockpit]); // barra de ADS (lente Performance)
    const corDoPolo  = useMemo(() => montarCorDoPolo(polosCk), [polosCk]);
    const finDe      = (e) => (fin && e.cust_norm) ? (fin[e.cust_norm] ?? null) : null;

    // ── AutoFiltro (motor genérico) — colunas de todas as lentes; filtros cruzados + sort. ──
    const usuariosById = useMemo(() => {
        const m = {}; usuarios.forEach((u) => { m[u.id] = u.name; }); return m;
    }, [usuarios]);
    const respNome = useCallback((e) => {
        if (e.impl_id) return e.responsavel_id ? (usuariosById[e.responsavel_id] ?? e.responsavel_nome ?? null) : null;
        return e.empresa_responsavel_nome ?? null;
    }, [usuariosById]);

    // Valores já presentes nos dados p/ os selects editáveis (inclui os criados inline).
    const valoresPresentes = useMemo(() => {
        const sets = {}; CAMPOS_CRIAVEIS.forEach((c) => { sets[c] = new Set(); });
        empresas.forEach((e) => CAMPOS_CRIAVEIS.forEach((c) => { if (e[c]) sets[c].add(e[c]); }));
        const out = {}; CAMPOS_CRIAVEIS.forEach((c) => { out[c] = [...sets[c]]; }); return out;
    }, [empresas]);

    // Defs de coluna filtrável/ordenável (accessors fecham sobre `fin`/`usuariosById`).
    const COLUNAS = useMemo(() => {
        const cols = {
            situacao:            { key: 'situacao', label: 'Situação', sortable: false, accessor: situacaoDe, format: (v) => SITUACAO_LABEL[v] ?? v },
            fase:                { key: 'fase', label: 'Fase', accessor: (e) => e.fase },
            estagio:             { key: 'estagio', label: 'Estágio', accessor: (e) => e.estagio, format: (v) => (v === VAZIO ? '(Sem estágio)' : v) },
            polo:                { key: 'polo', label: 'Polo', accessor: (e) => e.polo },
            responsavel:         { key: 'responsavel', label: 'Responsável', accessor: respNome, format: (v) => (v === VAZIO ? '(Sem responsável)' : v) },
            onboarding:          { key: 'onboarding', label: 'Onboarding', type: 'number', filter: false, accessor: (e) => e.onboarding_progresso?.pct ?? null },
            envio:               { key: 'envio', label: 'Envio', accessor: (e) => e.status_envio, format: (v) => (v === VAZIO ? '(Sem envio)' : (STATUS_ENVIO_LABELS[v] ?? v)) },
            acesso_colaborador:  { key: 'acesso_colaborador', label: 'Acesso colaborador', accessor: (e) => e.acesso_colaborador },
            gmail_colaborador:   { key: 'gmail_colaborador', label: 'Gmail colaborador', accessor: (e) => e.gmail_colaborador },
            // Automático (TKT-0014): vem da última resposta da Adman pela conta. Vazio = fase
            // que o sistema não confere na Adman (ex.: M0) ou empresa sem Cust ID.
            adman_vinculo:       { key: 'adman_vinculo', label: 'Vínculo Adman', accessor: (e) => e.adman_vinculo, format: (v) => (v === VAZIO ? '(Não verificado)' : v) },
            // TKT-0051: autorização do app da ECF no ML pelo link do Onboarding (ml_oauth.conectado).
            // Sempre um dos dois valores: o funil fica Todos / Vinculado / Não vinculado.
            ml_vinculo:          { key: 'ml_vinculo', label: 'Vínculo ML', accessor: vinculoMl },
            reuniao_onboarding:  { key: 'reuniao_onboarding', label: 'Reunião onboarding', accessor: (e) => e.reuniao_onboarding },
            data_solicitacao:    { key: 'data_solicitacao', label: 'Data solicitação', type: 'date', accessor: (e) => e.data_solicitacao, format: (v) => (v === VAZIO ? '(Vazios)' : fmtDataBR(v)) },
            data_cadastro:       { key: 'data_cadastro', label: 'Cadastro', type: 'date', sortable: true, accessor: (e) => e.data_cadastro, format: (v) => (v === VAZIO ? '(Sem data)' : fmtDataBR(v)) },
            // Lente Onboarding: dia em que a ficha nasceu pelo "+ Novo Onboarding" (pode ser
            // depois do Cadastro, quando o botão vinculou uma empresa que já existia).
            onb_criado_em:       { key: 'onb_criado_em', label: 'Criado em', type: 'date', sortable: true, dica: 'Dia em que o onboarding foi criado pelo botão Novo Onboarding', accessor: (e) => e.onb_criado_em, format: (v) => (v === VAZIO ? '(Sem data)' : fmtDataBR(v)) },
            listagem:            { key: 'listagem', label: 'Listagem', accessor: (e) => e.listagem },
            publicacao:          { key: 'publicacao', label: 'Publicação', accessor: (e) => e.publicacao },
            // TKT-0048: total de anúncios ativos lido no Mercado Livre (não na Adman), 08:40.
            anuncios_ativos:     { key: 'anuncios_ativos', label: 'Anúncios ativos (ML)', type: 'number', filter: false, accessor: (e) => e.anuncios_ativos?.ativos ?? null },
            decola:              { key: 'decola', label: 'Decola', accessor: (e) => e.decola },
            campanha_criada:     { key: 'campanha_criada', label: 'Campanha', accessor: (e) => (e.campanha_criada === true ? 'Sim' : e.campanha_criada === false ? 'Não' : null) },
            // TKT-0050: ⟳ = o Mercado Livre confirma e o sistema marca sozinho às 08:50 (nunca rebaixa).
            central_promocao:    { key: 'central_promocao', label: 'Central de Promoção ⟳', dica: DICA_AUTO_ML.central_promocao, accessor: (e) => e.central_promocao },
            contextos_logistica: { key: 'contextos_logistica', label: 'Contextos logística', accessor: (e) => e.contextos_logistica },
            me1:                 { key: 'me1', label: 'ME1 ⟳', dica: DICA_AUTO_ML.me1, accessor: (e) => e.me1 },
            // TKT-0053: vira "Configurar" quando um produto da Planilha entra na regra do ME1.
            integracao_me1:      { key: 'integracao_me1', label: 'Integração anúncios ME1', accessor: (e) => e.integracao_me1 },
            integradora:         { key: 'integradora', label: 'Integradora', accessor: (e) => e.integradora },
            // ── Respostas do CLIENTE no link do Onboarding (somente leitura) ──
            // O accessor devolve a resposta CRUA (é a identidade do filtro); `format` encurta
            // para a grade e para o funil, que também aplica format. As frases do checklist
            // têm até 92 caracteres e estourariam a célula e o dropdown.
            produtos_perfil:     { key: 'produtos_perfil', label: 'Perfil produtos', accessor: (e) => e.produtos_perfil, format: (v) => (v === VAZIO ? '(Sem resposta)' : (PERFIL_PRODUTOS_CURTO[v] ?? v)) },
            canais_faturamento:  { key: 'canais_faturamento', label: 'Outros canais', accessor: (e) => e.canais_faturamento, format: (v) => (v === VAZIO ? '(Sem resposta)' : (CANAIS_CURTO[v] ?? v)) },
            // Texto livre — não há dicionário de rótulo curto. Filtrável de propósito: o uso
            // real é isolar "(Sem observação)" e ler quem escreveu.
            obs_publicacao:      { key: 'obs_publicacao', label: 'Obs. publicação', accessor: (e) => e.obs_publicacao, format: (v) => (v === VAZIO ? '(Sem observação)' : encurtaTexto(v)) },
            // Opção "jardinagem/otimização de anúncios" marcada pelo cliente abaixo da Planilha
            // de Produtos (TKT-0010). 'Sim' ou vazio — desmarcado não quer dizer "não quer".
            jardinagem:          { key: 'jardinagem', label: 'Jardinagem', accessor: (e) => e.jardinagem, format: (v) => (v === VAZIO ? '(Não marcou)' : v) },
            places:              { key: 'places', label: 'Places ⟳', dica: DICA_AUTO_ML.places, accessor: (e) => e.places },
            erp:                 { key: 'erp', label: 'ERP', accessor: (e) => e.erp },
        };
        if (isAdmin) {
            const fget = (e, k) => (fin && e.cust_norm) ? (fin[e.cust_norm]?.[k] ?? null) : null;
            cols.fin_faturamento = { key: 'fin_faturamento', label: 'Faturamento', type: 'number', filter: false, accessor: (e) => fget(e, 'faturamento') };
            cols.fin_meta        = { key: 'fin_meta', label: 'Meta', type: 'number', filter: false, accessor: (e) => fget(e, 'meta') };
            cols.fin_pct         = { key: 'fin_pct', label: '%', type: 'number', filter: false, accessor: (e) => fget(e, 'pct') };
            cols.fin_ads         = { key: 'fin_ads', label: 'ADS', type: 'number', filter: false, accessor: (e) => fget(e, 'ads') };
            cols.fin_status      = { key: 'fin_status', label: 'Status', accessor: (e) => fget(e, 'status'), format: (v) => (v === VAZIO ? '(Sem dado)' : (STATUS_META[v]?.label ?? v)) };
        }
        return cols;
    }, [isAdmin, fin, respNome]);

    // Ordem/visibilidade das colunas da Geral escolhida pelo usuário (persistida no
    // navegador). O cabeçalho, o corpo da tabela e o `visibleKeys` do AutoFiltro leem
    // todos daqui — é uma lista só, então não há como dessincronizar.
    const [colsGeral, setColsGeral] = useState(carregarColsGeral);
    // Edição das colunas: o que se mexe é um RASCUNHO. Mover/ocultar não aplica nem grava
    // nada até o "Salvar" — é o que evita a grade inteira re-renderizar a cada passo.
    const [editandoCols, setEditandoCols] = useState(false);
    const [rascunhoCols, setRascunhoCols] = useState(null);
    const [colArrastada, setColArrastada] = useState(null);
    useEffect(() => {
        try { window.localStorage.setItem(COLS_GERAL_STORAGE, JSON.stringify(colsGeral)); } catch (_) { /* quota/priv */ }
    }, [colsGeral]);

    // Colunas visíveis da lente ativa (na Geral = a lista personalizada; fin_* só p/ admin).
    // Em edição entram TODAS as colunas da Geral, inclusive as ocultas: sem isso não haveria
    // como trazer de volta uma coluna escondida — ela sumiria da tela junto com o botão.
    const colsVisiveis = useMemo(() => {
        if (editandoCols && rascunhoCols) return colsDaLente('geral', isAdmin, { ordem: rascunhoCols.ordem, ocultas: [] });
        return colsDaLente(lente, isAdmin, colsGeral);
    }, [lente, isAdmin, colsGeral, editandoCols, rascunhoCols]);

    // Ocultas do rascunho — pinta o cabeçalho e apaga a célula na amostra.
    const ocultasEdicao = useMemo(
        () => (editandoCols && rascunhoCols ? new Set(rascunhoCols.ocultas ?? []) : SEM_OCULTAS),
        [editandoCols, rascunhoCols],
    );
    // Busca global casa por NOME + cust_id (bruto e normalizado) + polo + E-MAIL — assim
    // digitar o cust_id da loja OU o e-mail do cliente já traz a empresa (espelha o filtro
    // de "Arquivados"). São dois e-mails distintos de propósito: `gmail` é a conta do ML
    // cadastrada na empresa e `gmail_colaborador` é o acesso que a ECF usa — quem procura
    // não sabe (nem precisa saber) em qual dos dois o endereço foi digitado.
    const matchBusca = useCallback(
        (e, q) => `${e.nome ?? ''} ${e.cust_id ?? ''} ${e.cust_norm ?? ''} ${e.polo ?? ''} ${e.gmail ?? ''} ${e.gmail_colaborador ?? ''}`.toLowerCase().includes(q),
        [],
    );
    // Base do AutoFiltro: SÓ as fases em operação (FASES_ESCOPO), a menos que o toggle esteja
    // desligado. Tudo que lê `af` — donuts do Centro de Operações, funis dos cabeçalhos, contagens
    // e a grade — passa a enxergar o mesmo recorte. A aba Metas continua lendo `empresas` inteiro
    // de propósito: Entrantes (M0) e as metas por região dependem das fases de fora.
    const empresasEscopo = useMemo(
        () => (soEscopo ? empresas.filter((e) => FASES_ESCOPO.includes(e.fase)) : empresas),
        [empresas, soEscopo],
    );
    const nForaDoEscopo = empresas.length - empresasEscopo.length;

    // Lente Onboarding: só as criadas pelo "+ Novo Onboarding" (o escopo M1–M4 não vale aqui),
    // da ficha mais nova para a mais antiga — impl_id cresce com a criação. Por padrão, só as
    // que estão em onboarding; o botão "Todas as fases" da lente devolve as demais.
    const empresasOnboardingTodas = useMemo(
        () => empresas
            .filter((e) => e.onb_origem === ORIGEM_NOVO_ONBOARDING)
            .sort((a, b) => (b.impl_id ?? 0) - (a.impl_id ?? 0)),
        [empresas],
    );
    const empresasOnboarding = useMemo(
        () => (onbSoEmOnboarding ? empresasOnboardingTodas.filter(emOnboarding) : empresasOnboardingTodas),
        [empresasOnboardingTodas, onbSoEmOnboarding],
    );
    const nForaDoOnboarding = empresasOnboardingTodas.length - empresasOnboarding.length;
    const naLenteOnboarding = lente === LENTE_ONBOARDING;
    const baseDaLente = naLenteOnboarding ? empresasOnboarding : empresasEscopo;

    // A grade filtra pela busca DIFERIDA: digitar atualiza o campo na hora (prioridade alta)
    // e a varredura das ~180 linhas roda em prioridade baixa, interrompível a cada tecla.
    // Sem isso cada caractere segurava a thread principal até a grade inteira redesenhar.
    const buscaDiferida = useDeferredValue(busca);
    // Dois motores de filtro: o das lentes de operação (escopo M1–M4) e o da lente Onboarding,
    // com funis próprios. Um "Fase = M2" ligado na Geral não pode esconder a empresa recém-criada.
    const afEscopo = useAutoFilter(empresasEscopo, COLUNAS, { search: buscaDiferida, matchSearch: matchBusca, storageKey: 'polos-painel-af', visibleKeys: colsVisiveis });
    const afOnboarding = useAutoFilter(empresasOnboarding, COLUNAS, { search: buscaDiferida, matchSearch: matchBusca, storageKey: 'polos-painel-af-onboarding', visibleKeys: colsVisiveis });
    const af = naLenteOnboarding ? afOnboarding : afEscopo;
    const filtradas = af.filtered;

    // Indicador acionável → filtra + navega p/ a lente da coluna (ou limpa, se já isolado).
    // Na lente Onboarding fica nela: os indicadores dela são colunas dela, e o filtro vale
    // para o motor dela.
    const irPara = useCallback((col, value) => {
        if (af.isOnly(col, value)) { af.clearColumn(col); return; }
        const alvoLente = COL_LENTE[col];
        if (alvoLente && !naLenteOnboarding) setLente(alvoLente);
        af.setOnly(col, value);
    }, [af, naLenteOnboarding]);

    // ── Seleção em massa ──
    // A seleção guarda ids (persiste entre lentes/filtros), mas o ALVO efetivo de qualquer
    // ação é sempre a interseção com o que está VISÍVEL — nunca edita linha oculta pelo filtro.
    const idsVisiveis = useMemo(() => filtradas.map((e) => e.id), [filtradas]);
    const idsAlvo     = useMemo(() => idsVisiveis.filter((id) => selecionadas.has(id)), [idsVisiveis, selecionadas]);
    const nAlvo       = idsAlvo.length;
    const headerSel   = idsVisiveis.length > 0 && nAlvo === idsVisiveis.length ? 'on' : nAlvo > 0 ? 'ind' : 'off';
    const semFichaSel = useMemo(() => filtradas.filter((e) => selecionadas.has(e.id) && !e.impl_id).length, [filtradas, selecionadas]);

    // Poda ids "fantasma" que saíram do payload `empresas` (ex.: mudaram de projeto no lote).
    useEffect(() => {
        setSelecionadas((prev) => {
            if (prev.size === 0) return prev;
            const vivos = new Set(empresas.map((e) => e.id));
            const next = new Set([...prev].filter((id) => vivos.has(id)));
            return next.size === prev.size ? prev : next;
        });
    }, [empresas]);
    // Âncora que saiu da vista deixa de valer p/ o shift-range.
    useEffect(() => { if (ancora != null && !idsVisiveis.includes(ancora)) setAncora(null); }, [idsVisiveis, ancora]);

    // Identidade ESTÁVEL (deps só de refs): é prop de todas as linhas e a cada clique `ancora`
    // muda — com deps normais isso redesenharia a grade inteira. O índice sai da lista visível
    // pelo id, então a linha não precisa mais receber `idx` (que mudava a cada filtro e
    // também furava o memo).
    const idsVisiveisRef = useLatest(idsVisiveis);
    const ancoraRef      = useLatest(ancora);
    const toggleLinha = useCallback((id, shift) => {
        const visiveis = idsVisiveisRef.current;
        const anc      = ancoraRef.current;
        const idx      = visiveis.indexOf(id);
        setSelecionadas((prev) => {
            const n = new Set(prev);
            const a = anc != null ? visiveis.indexOf(anc) : -1;
            if (shift && a !== -1 && idx !== -1) {
                const marcar = !n.has(id); // segue a ação no item clicado
                const [lo, hi] = a < idx ? [a, idx] : [idx, a];
                for (let i = lo; i <= hi; i++) { if (marcar) n.add(visiveis[i]); else n.delete(visiveis[i]); }
            } else if (shift) { n.add(id); } // âncora perdida: seleção pura (nunca desmarca por engano)
            else if (n.has(id)) { n.delete(id); } else { n.add(id); }
            return n;
        });
        setAncora(id);
    }, [idsVisiveisRef, ancoraRef]);

    const toggleTodasVisiveis = () => setSelecionadas((prev) => {
        const n = new Set(prev);
        if (headerSel === 'on') idsVisiveis.forEach((id) => n.delete(id));
        else idsVisiveis.forEach((id) => n.add(id));
        return n;
    });
    const limparSelecao = () => { setSelecionadas(new Set()); setAncora(null); };

    // ── Edição de colunas: abrir / mover / ocultar / salvar — tudo sobre o rascunho ──
    const abrirEdicaoCols = () => { setRascunhoCols(colsGeral); setColArrastada(null); limparSelecao(); setEditandoCols(true); };
    const sairEdicaoCols  = () => { setEditandoCols(false); setRascunhoCols(null); setColArrastada(null); };

    // Troca a coluna de lugar com a VIZINHA NA TELA. A conta é pela chave e sobre a lista
    // exibida de propósito: p/ não-admin as fin_* estão na ordem mas não na tela, e pular
    // uma delas pareceria "o botão não fez nada". Trocar (em vez de remover+inserir) também
    // dispensa corrigir índice depois do splice.
    const trocarCol = (chave, alvo) => setRascunhoCols((c) => {
        const ordem = [...c.ordem];
        const i = ordem.indexOf(chave);
        const j = ordem.indexOf(alvo);
        if (i < 0 || j < 0 || i === j) return c;
        ordem[i] = alvo; ordem[j] = chave;
        return { ...c, ordem };
    });

    const moverCol = (chave, passo) => {
        const vis = (rascunhoCols?.ordem ?? []).filter((k) => isAdmin || !k.startsWith('fin_'));
        const alvo = vis[vis.indexOf(chave) + passo];
        if (alvo) trocarCol(chave, alvo);
    };

    const soltarCol = (alvo) => { if (colArrastada && colArrastada !== alvo) trocarCol(colArrastada, alvo); };

    const alternarCol = (chave) => setRascunhoCols((c) => {
        const set = new Set(c.ocultas ?? []);
        if (set.has(chave)) set.delete(chave); else set.add(chave);
        return { ...c, ocultas: [...set] };
    });

    // Salvar aplica o rascunho (o efeito de colsGeral grava no localStorage) e limpa o funil
    // das colunas que ficaram ocultas: filtro ligado numa coluna fora da tela deixaria a
    // grade filtrando por um critério invisível.
    const salvarEdicaoCols = () => {
        (rascunhoCols?.ocultas ?? []).forEach((k) => { if (af.isColumnActive?.(k)) af.clearColumn(k); });
        if (rascunhoCols) setColsGeral(rascunhoCols);
        sairEdicaoCols();
    };

    // ── Aplicar / desfazer (endpoint de lote transacional; recarrega só `empresas`) ──
    const postLote = useCallback((payload, aoConcluir) => {
        setLoteBusy(true);
        window.axios.post(route('mlb.polos-painel.bulk'), payload, { headers: { 'X-CSRF-TOKEN': csrf_token } })
            .then(({ data }) => { aoConcluir?.(data); router.reload({ only: ['empresas'], preserveScroll: true, preserveState: true }); })
            .catch(() => setUndoInfo({ erro: true }))
            .finally(() => setLoteBusy(false));
    }, [csrf_token]);

    const aplicarLote = useCallback((changes, opts = {}) => {
        if (!nAlvo || loteBusy) return;
        setUndoData(null); // limpa snapshot velho: se ESTE aplicar falhar, não oferece "desfazer" enganoso
        postLote({ ids: idsAlvo, changes }, (data) => {
            setUndoData(data?.undo?.items?.length ? data.undo : null);
            setUndoInfo({ aplicadas: data?.aplicadas ?? 0, ignoradas: data?.ignoradas ?? [] });
            if (opts.fecharDrawer) setDrawerLote(false);
        });
    }, [idsAlvo, nAlvo, loteBusy, postLote]);

    const desfazerLote = useCallback(() => {
        if (!undoData?.items?.length || loteBusy) return;
        postLote({ items: undoData.items }, () => { setUndoData(null); setUndoInfo(null); });
    }, [undoData, loteBusy, postLote]);

    // Auto-oculta o toast só no SUCESSO; no erro fica até o usuário fechar (permite re-tentar o desfazer).
    useEffect(() => {
        if (!undoInfo || undoInfo.erro) return;
        const t = setTimeout(() => { setUndoInfo(null); setUndoData(null); }, 8000);
        return () => clearTimeout(t);
    }, [undoInfo]);

    // ── Opções das ações rápidas + config do drawer multi-campo ──
    const opcFase  = useMemo(() => [...ORDEM_FASE, ...valoresPresentes.fase.filter((f) => !ORDEM_FASE.includes(f))].map((f) => ({ value: f, label: f })), [valoresPresentes.fase]);
    const opcPolo  = useMemo(() => [...new Set([...(opcoes.polo ?? []), ...valoresPresentes.polo])].map((p) => ({ value: p, label: p })), [opcoes.polo, valoresPresentes.polo]);
    const opcResp  = useMemo(() => [{ value: '', label: 'Sem responsável' }, ...usuarios.map((u) => ({ value: String(u.id), label: u.name }))], [usuarios]);
    const opcEnvio = [{ value: 'enviado', label: 'Marcar enviado' }, { value: 'falta_enviar', label: 'Marcar pendente' }];
    const enumOpc  = (campo) => (opcoes[campo] ?? []).map((o) => ({ value: o, label: o }));

    const camposLote = useMemo(() => [
        { campo: 'fase',               label: 'Fase',               tipo: 'select', opcoes: opcFase },
        { campo: 'polo',               label: 'Polo',               tipo: 'select', opcoes: opcPolo },
        { campo: 'responsavel_id',     label: 'Responsável',        tipo: 'select', opcoes: opcResp },
        { campo: 'status_envio',       label: 'Envio do link',      tipo: 'select', opcoes: opcEnvio },
        { campo: 'reuniao_onboarding', label: 'Reunião onboarding', tipo: 'select', opcoes: enumOpc('reuniao_onboarding') },
        { campo: 'acesso_colaborador', label: 'Acesso colaborador', tipo: 'select', opcoes: enumOpc('acesso_colaborador') },
        { campo: 'listagem',           label: 'Listagem',           tipo: 'select', opcoes: enumOpc('listagem') },
        { campo: 'publicacao',         label: 'Publicação',         tipo: 'select', opcoes: enumOpc('publicacao') },
        { campo: 'decola',             label: 'Decola',             tipo: 'select', opcoes: enumOpc('decola') },
        { campo: 'central_promocao',   label: 'Central de Promoção', tipo: 'select', opcoes: enumOpc('central_promocao') },
        { campo: 'me1',                label: 'ME1',                tipo: 'select', opcoes: enumOpc('me1') },
        { campo: 'integracao_me1',     label: 'Integração anúncios ME1', tipo: 'select', opcoes: enumOpc('integracao_me1') },
        { campo: 'integradora',        label: 'Integradora',        tipo: 'select', opcoes: enumOpc('integradora') },
        { campo: 'places',             label: 'Places',             tipo: 'select', opcoes: enumOpc('places') },
        { campo: 'erp',                label: 'ERP',                tipo: 'select', opcoes: enumOpc('erp') },
        { campo: 'campanha_criada',    label: 'Campanha',           tipo: 'bool' },
        { campo: 'data_solicitacao',   label: 'Data solicitação',   tipo: 'date' },
    ], [opcFase, opcPolo, opcResp, opcoes]);

    const aplicarFase = (v) => {
        if (FASES_TERMINAIS.includes(v) && !window.confirm(`Mover ${nAlvo} empresa(s) para "${v}"? Elas saem dos polos ativos.`)) return;
        aplicarLote({ fase: v });
    };

    // ── KPIs macro (do cockpit async) ──
    // `totalFat` é a BASE DA META (M2–M4). O card de faturamento mostra o TOTAL do projeto
    // (M1–M4, pedido de 30/09) — são números diferentes de propósito. Sem a quebra no
    // payload (erro do ECF Drive), o total cai no da meta.
    const totalFat    = polosCk.reduce((a, p) => a + (p.faturamento ?? 0), 0);
    const fatPorFase  = cockpit?.faturamentoPorFase ?? [];
    const totalFatProjeto = fatPorFase.length > 0 ? fatPorFase.reduce((a, f) => a + (f.faturamento ?? 0), 0) : totalFat;
    const totalAtivos = polosCk.reduce((a, p) => a + (p.ativos ?? 0), 0);
    // Meta ÚNICA de faturamento (alvo global editável), NÃO a soma das metas por empresa.
    const metaFat     = metaFatOverride ?? cockpit?.metaFaturamento ?? 3200000;
    const pctGeral    = metaFat > 0 ? totalFat / metaFat * 100 : 0;
    const alertas = useMemo(() => {
        let ads = 0, prob = 0, n = 0;
        polosCk.forEach((p) => (p.empresas ?? []).forEach((e) => {
            const a = e.ads_desligado === true, pr = e.problema === true;
            if (a) ads++; if (pr) prob++; if (a || pr) n++;
        }));
        return { ads, prob, n };
    }, [polosCk]);

    // ── Ações (reusam rotas existentes; preserveState mantém lente/filtros/financeiro) ──
    const reloadOpts = { preserveScroll: true, preserveState: true };
    const salvarCampo = (e, campo, valor) => {
        if (!e.impl_id) {
            if (SEM_FICHA_OK.includes(campo)) {
                if (campo === 'fase' && FASES_TERMINAIS.includes(valor) &&
                    !window.confirm(`Mover "${e.nome}" para ${valor}? Sai dos polos ativos.`)) return;
                router.put(route('mlb.empresas.update', e.id), { ...(e.payload_empresa ?? {}), [campo]: valor }, reloadOpts);
            }
            return; // demais campos exigem ficha
        }
        if (campo === 'fase' && FASES_TERMINAIS.includes(valor) &&
            !window.confirm(`Mover "${e.nome}" para ${valor}? Sai dos polos ativos.`)) return;
        router.patch(route('mlb.implementacao.bloco.' + BLOCO_DE[campo], e.impl_id), { [campo]: valor }, reloadOpts);
    };
    const trocarResponsavel = (e, v) =>
        router.patch(route('mlb.implementacao.responsavel', e.impl_id), { responsavel_id: v === SEM_RESP ? null : Number(v) }, reloadOpts);
    // `desconsidera` decide se o problema tira a empresa da meta (status Problema na
    // Distribuição) ou se ela segue contando em No alvo / Em progresso / Não.
    const toggleProblema = (e, desconsidera = false) =>
        router.patch(route('mlb.empresas.problema', e.id), { acao: 'toggle', desconsidera_meta: desconsidera }, reloadOpts);
    const salvarNota = (e) =>
        router.patch(route('mlb.empresas.problema', e.id),
            { acao: 'editar', problema_nota: editNota[e.id] ?? '', desconsidera_meta: e.problema_desconsidera_meta === true },
            { ...reloadOpts, onSuccess: () => setEditNota((s) => { const n = { ...s }; delete n[e.id]; return n; }) });
    // Só troca o flag de meta, preservando o problema e a nota.
    const alternarMeta = (e, desconsidera) =>
        router.patch(route('mlb.empresas.problema', e.id), { acao: 'meta', desconsidera_meta: desconsidera }, reloadOpts);
    const removerProblema = (e) => { if (window.confirm('Remover o problema desta conta?')) router.patch(route('mlb.empresas.problema', e.id), { acao: 'remover' }, reloadOpts); };
    const marcarEnviado = (e) => router.post(route('mlb.implementacao.marcar-enviado', e.impl_id), {}, reloadOpts);
    const desfazerEnvio = (e) => router.post(route('mlb.implementacao.desfazer-envio', e.impl_id), {}, reloadOpts);
    const criarOnboarding = (e) => { if (window.confirm(`Criar ficha de onboarding para "${e.nome}"?`)) router.post(route('mlb.implementacao.gerar', e.id), {}, reloadOpts); };
    // Arquivar/desarquivar (aba Arquivados): reversível; recarrega empresas + arquivadas.
    const arquivar = (e) => {
        if (!window.confirm(`Arquivar "${e.nome}"?\n\nEla sai do Painel e não conta mais em metas, faturamento nem cockpit. É reversível pela aba "Arquivados".`)) return;
        router.post(route('mlb.polos-painel.arquivar', e.id), {}, reloadOpts);
    };
    const desarquivar = (e) => router.post(route('mlb.polos-painel.desarquivar', e.id), {}, reloadOpts);
    // Salva SÓ o cust_id (endpoint dedicado que não zera os demais campos da empresa).
    const salvarCustId = (e, valor) =>
        router.patch(route('mlb.empresas.cust-id', e.id), { cust_id: String(valor ?? '').trim() }, reloadOpts);
    // Renomear a empresa (mesmo motivo do cust_id: endpoint de UM campo).
    const salvarNome = (e, valor) =>
        router.patch(route('mlb.empresas.nome', e.id), { nome: String(valor ?? '').trim() }, reloadOpts);
    const sincronizar = () =>
        router.post(route('polos.sync'), mesEfetivo ? { mes: mesEfetivo } : {}, {
            preserveScroll: true, preserveState: true,
            onStart: () => setSincronizando(true),
            onSuccess: () => setSyncMsg('Sincronização iniciada — atualiza em alguns minutos.'),
            onFinish: () => setSincronizando(false),
        });

    // Semanal por empresa E mês. Indexado só pelo cust_id, trocar o mês com a gaveta já
    // aberta seguia mostrando as semanas do mês anterior.
    const chaveSemanal = (cust) => `${cust}|${mesEfetivo ?? ''}`;
    const carregarSemanal = (e) => {
        if (!isAdmin || !e?.cust_id) return;
        const k = chaveSemanal(e.cust_id);
        if (semanal[k]) return;
        setSemanal((s) => ({ ...s, [k]: { loading: true } }));
        fetch(route('polos.empresa.semanal', { cust: e.cust_id, mes: mesEfetivo }))
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((d) => setSemanal((s) => ({ ...s, [k]: { ...d, loading: false } })))
            .catch(() => setSemanal((s) => ({ ...s, [k]: { erro: true, loading: false } })));
    };
    // PPAs da empresa: busca a cada abertura (plano criado em outra aba aparece), mas a
    // lista anterior fica na tela enquanto isso.
    const carregarPpas = (e) => {
        setPpas((s) => ({ ...s, [e.id]: { ...s[e.id], loading: true, erro: false } }));
        fetch(route('mlb.polos-ppa.empresa', e.id), { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((d) => setPpas((s) => ({ ...s, [e.id]: { lista: d.ppas ?? [], loading: false } })))
            .catch(() => setPpas((s) => ({ ...s, [e.id]: { ...s[e.id], loading: false, erro: true } })));
    };

    // Pendências do Analista de Conta (TKT-0035): o histórico na ficha, buscado como os PPAs.
    const carregarPendencias = (e) => {
        setPendencias((s) => ({ ...s, [e.id]: { ...s[e.id], loading: true, erro: false } }));
        fetch(route('mlb.polos-painel.pendencias-conta.empresa', e.id), { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : Promise.reject(r.status)))
            .then((d) => setPendencias((s) => ({ ...s, [e.id]: { lista: d.pendencias ?? [], loading: false } })))
            .catch(() => setPendencias((s) => ({ ...s, [e.id]: { ...s[e.id], loading: false, erro: true } })));
    };

    const toggleExpandir = (e) => {
        const abrindo = expandida !== e.id;
        setExpandida(abrindo ? e.id : null);
        if (abrindo) {
            carregarSemanal(e);
            carregarPpas(e);
            carregarPendencias(e);
        }
    };
    // Mês trocado com uma gaveta aberta: busca o semanal do mês novo para ela.
    useEffect(() => {
        if (expandida == null) return;
        const aberta = empresas.find((x) => x.id === expandida);
        if (aberta) carregarSemanal(aberta);
    }, [mesEfetivo]);

    // Largura VISÍVEL da caixa rolável da tabela, exposta em --painel-largura-visivel.
    // A gaveta da linha é uma célula colSpan: sem isto ela fica tão larga quanto a tabela
    // inteira (milhares de px na Geral) e rola junto com ela — cards de ~1.500 px, o
    // gráfico semanal gigante e metade da gaveta fora da tela. Com a largura em CSS var
    // (e não em estado), redimensionar não re-renderiza as 300 linhas.
    const roCaixaTabela = useRef(null);
    const refCaixaTabela = useCallback((el) => {
        roCaixaTabela.current?.disconnect();
        roCaixaTabela.current = null;
        if (!el) return;
        const aplicar = () => el.style.setProperty('--painel-largura-visivel', `${el.clientWidth}px`);
        aplicar();
        if (typeof ResizeObserver !== 'undefined') {
            roCaixaTabela.current = new ResizeObserver(aplicar);
            roCaixaTabela.current.observe(el);
        }
    }, []);

    // Grava a meta de entrantes de uma região/mês (aba Metas): otimista + POST assíncrono.
    const salvarMetaEntrada = useCallback((polo, mes, meta) => {
        const n = Math.max(0, parseInt(meta, 10) || 0);
        setMetas((prev) => [...prev.filter((m) => !(m.polo === polo && m.mes === mes)), { polo, mes, meta: n }]);
        window.axios.post(route('mlb.polos-painel.meta-entrada'), { polo, mes, meta: n }, { headers: { 'X-CSRF-TOKEN': csrf_token } }).catch(() => {});
    }, [csrf_token]);

    // Tarefas do time (TKT-0017): grava e recarrega só a lista. Devolve a Promise para o
    // formulário mostrar o erro de validação em vez de fechar calado.
    const salvarTarefa = useCallback((dados, id) => {
        const cfg = { headers: { 'X-CSRF-TOKEN': csrf_token } };
        const req = id
            ? window.axios.put(route('mlb.polos-painel.tarefas.update', id), dados, cfg)
            : window.axios.post(route('mlb.polos-painel.tarefas.store'), dados, cfg);
        return req.then((r) => { router.reload({ only: ['tarefasMeta'], preserveScroll: true, preserveState: true }); return r; });
    }, [csrf_token]);
    const removerTarefa = useCallback((id) => (
        window.axios.delete(route('mlb.polos-painel.tarefas.destroy', id), { headers: { 'X-CSRF-TOKEN': csrf_token } })
            .then((r) => { router.reload({ only: ['tarefasMeta'], preserveScroll: true, preserveState: true }); return r; })
    ), [csrf_token]);
    // "Próximos passos" do rodapé da tela Tarefas da TV: a lista inteira vai de uma vez.
    const salvarProximosPassos = useCallback((itens) => (
        window.axios.post(route('mlb.polos-painel.tarefas.proximos-passos'), { itens }, { headers: { 'X-CSRF-TOKEN': csrf_token } })
            .then((r) => { router.reload({ only: ['proximosPassos'], preserveScroll: true, preserveState: true }); return r; })
    ), [csrf_token]);

    // Abre a edição da meta de faturamento com o valor atual (em R$ inteiros) no input.
    const abrirEdicaoMeta = useCallback(() => {
        setMetaInput(String(Math.round(metaFat)));
        setEditandoMeta(true);
    }, [metaFat]);

    // Grava a meta ÚNICA de faturamento (aceita "3.200.000" / "3200000"): otimista + POST.
    const salvarMetaFat = useCallback(() => {
        const n = Math.max(0, Math.round(Number(String(metaInput).replace(/[^\d]/g, '')) || 0));
        setMetaFatOverride(n);
        setEditandoMeta(false);
        window.axios.post(route('mlb.polos-painel.meta-faturamento'), { meta: n }, { headers: { 'X-CSRF-TOKEN': csrf_token } }).catch(() => {});
    }, [metaInput, csrf_token]);

    // `on` é prop de TODA linha. O objeto literal nascia novo a cada render e furava o memo()
    // de LinhaPainel — daí um clique em qualquer célula redesenhar as ~180 linhas. Aqui ele é
    // criado UMA vez e cada método despacha para a versão mais recente via ref.
    const handlersAtuais = useLatest({ salvarCampo, trocarResponsavel, toggleProblema, alternarMeta, salvarNota, removerProblema, marcarEnviado, desfazerEnvio, criarOnboarding, arquivar, toggleExpandir, verEmpresa: setVerModal, salvarCustId, salvarNome });
    const handlers = useMemo(() => {
        const nomes = ['salvarCampo', 'trocarResponsavel', 'toggleProblema', 'alternarMeta', 'salvarNota', 'removerProblema', 'marcarEnviado', 'desfazerEnvio', 'criarOnboarding', 'arquivar', 'toggleExpandir', 'verEmpresa', 'salvarCustId', 'salvarNome'];
        const obj = {};
        nomes.forEach((nome) => { obj[nome] = (...args) => handlersAtuais.current[nome](...args); });
        return obj;
    }, [handlersAtuais]);

    // ── Modo TELA CHEIA (planilha): overlay que estoura sidebar/max-width + Fullscreen API. ──
    // ── Baixar planilha (.xlsx) ────────────────────────────────────────────────
    // Form POST oculto em vez de axios+blob: o navegador faz o download nativo (barra de
    // progresso, "Salvar como", sem segurar o arquivo em memória) e a lista de ids das
    // linhas visíveis vai no corpo — numa query string, 500+ ids estourariam o limite.
    const baixarPlanilha = useCallback(() => {
        const form = document.createElement('form');
        form.method = 'POST';
        form.action = route('mlb.polos-painel.exportar');
        form.style.display = 'none';

        const campo = (nome, valor) => {
            const i = document.createElement('input');
            i.type = 'hidden'; i.name = nome; i.value = valor ?? '';
            form.appendChild(i);
        };

        campo('_token', csrf_token);
        if (mesEfetivo) campo('mes', mesEfetivo);
        // Exporta o que está NA TELA: os funis de coluna e a busca já filtraram esta lista.
        filtradas.forEach((e) => campo('ids[]', e.id));

        document.body.appendChild(form);
        form.submit();
        document.body.removeChild(form);
    }, [csrf_token, mesEfetivo, filtradas]);

    const toggleTelaCheia = useCallback(() => {
        setTelaCheia((v) => {
            const next = !v;
            try {
                if (next && !document.fullscreenElement) document.documentElement.requestFullscreen?.();
                else if (!next && document.fullscreenElement) document.exitFullscreen?.();
            } catch (_) { /* browser pode bloquear a Fullscreen API — o overlay CSS já resolve */ }
            return next;
        });
    }, []);
    // Sai do modo se o usuário sair do fullscreen do browser (Esc/F11).
    useEffect(() => {
        const onFs = () => { if (!document.fullscreenElement) setTelaCheia(false); };
        document.addEventListener('fullscreenchange', onFs);
        return () => document.removeEventListener('fullscreenchange', onFs);
    }, []);

    // ── MODO TV: painel de parede. Mesma Fullscreen API da tela cheia, mas o conteúdo é
    // outro (cenas que se revezam), então os dois modos são exclusivos. ──
    const toggleModoTv = useCallback(() => {
        setModoTv((v) => {
            const next = !v;
            if (next) setTelaCheia(false);
            try {
                if (next && !document.fullscreenElement) document.documentElement.requestFullscreen?.();
                else if (!next && document.fullscreenElement) document.exitFullscreen?.();
            } catch (_) { /* browser pode bloquear a Fullscreen API — o overlay CSS já resolve */ }
            return next;
        });
    }, []);

    // Recarga automática dos dados enquanto a TV está ligada: `only` mantém o payload
    // enxuto (empresas + metas), e o finTick refaz o fetch do cockpit financeiro.
    const atualizarDadosTv = useCallback(() => {
        router.reload({ only: ['empresas', 'metasEntrada', 'arquivadas', 'tarefasMeta', 'proximosPassos'], preserveScroll: true, preserveState: true });
        if (isAdmin) setFinTick((t) => t + 1);
    }, [isAdmin]);
    // Esc sai da tela cheia (exceto se um modal estiver aberto — aí o Esc é dele).
    useEffect(() => {
        if (!telaCheia) return;
        const onKey = (e) => { if (e.key === 'Escape' && !verModal && !drawerLote) setTelaCheia(false); };
        window.addEventListener('keydown', onKey);
        return () => window.removeEventListener('keydown', onKey);
    }, [telaCheia, verModal, drawerLote]);

    return (
        <AppLayout title="Painel Polos">
            <Head title="Painel Polos" />

            <div className={cn('space-y-5', telaCheia ? 'fixed inset-0 z-30 flex flex-col bg-ecf-bg p-4 lg:p-6' : 'max-w-[1600px] mx-auto')}>

                {/* ── Cabeçalho ── */}
                <div className="flex flex-wrap items-end justify-between gap-4">
                    <div>
                        <h1 className="text-white font-display font-extrabold text-2xl tracking-tight">Painel Polos</h1>
                        <p className="text-white/40 text-sm mt-0.5">
                            Filtre, edite inline e siga — sem abrir ficha.{' '}
                            {naLenteOnboarding
                                ? `${empresasOnboarding.length} empresas criadas pelo Novo Onboarding${onbSoEmOnboarding ? ' em onboarding (Aceite no Projeto ou M0)' : ' (todas as fases)'}.`
                                : `${empresasEscopo.length} empresas Polos${soEscopo ? ' em operação (M1–M4)' : ' (todas as fases)'}.`}
                        </p>
                    </div>
                    <div className="flex flex-col items-end gap-1.5">
                    {/* TKT-0047: o "+ Novo Onboarding" mora aqui desde que a aba Onboarding saiu do menu. */}
                    {podeCriarOnboarding && (
                        <button type="button" onClick={() => setNovaImpl(true)}
                            className="inline-flex items-center gap-1.5 rounded-lg bg-ecf-yellow px-4 py-1.5 text-sm font-semibold text-[#252525] transition hover:brightness-110 whitespace-nowrap">
                            <Plus size={15} /> Novo Onboarding
                        </button>
                    )}
                    {isAdmin && (
                        <div className="flex flex-col items-end gap-1.5">
                            <div className="flex items-center gap-2">
                                <button type="button" onClick={sincronizar} disabled={sincronizando}
                                    title="Aquece faturamento/ADS do mês na Adman (background)"
                                    className="inline-flex items-center gap-1.5 rounded-lg border border-ecf-yellow/30 bg-ecf-yellow/10 px-3 py-1.5 text-sm font-semibold text-ecf-yellow transition hover:bg-ecf-yellow/20 disabled:opacity-50">
                                    <RefreshCw size={14} className={cn(sincronizando && 'animate-spin')} />
                                    {sincronizando ? 'Iniciando…' : 'Sincronizar'}
                                </button>
                                {(cockpit?.meses ?? []).length > 0 && (
                                    <>
                                        <label className="text-white/40 text-xs uppercase tracking-wider ml-1">Mês</label>
                                        <select value={mesEfetivo ?? ''} onChange={(ev) => setMes(ev.target.value)}
                                            className="rounded-lg border border-white/[0.1] bg-ecf-card px-3 py-1.5 text-sm text-white/90 outline-none focus:border-ecf-yellow/40">
                                            {(cockpit?.meses ?? []).map((m) => (
                                                <option key={m.value} value={m.value} className="bg-ecf-card text-white">{m.label}{m.parcial ? ' (parcial)' : ''}</option>
                                            ))}
                                        </select>
                                    </>
                                )}
                            </div>
                            {syncMsg && <span className="text-[11px] text-ecf-yellow/80">{syncMsg}</span>}
                        </div>
                    )}
                    </div>
                </div>

                {/* Depois de criar, abre a lente Onboarding: é onde a empresa nova (M0) aparece. */}
                {novaImpl && <NovaImplModal onClose={() => setNovaImpl(false)} onCriada={() => setLente(LENTE_ONBOARDING)} />}

                {/* ── Cockpit financeiro (admin) — recolhido por padrão; oculto na tela cheia ── */}
                {isAdmin && !telaCheia && (
                    <div className="rounded-2xl border border-white/[0.06] bg-white/[0.015]">
                        <button type="button" onClick={() => setCockpitAberto((v) => !v)}
                            className="flex w-full items-center gap-2 px-4 py-3 text-white/60 hover:text-white text-sm font-semibold transition">
                            {cockpitAberto ? <ChevronDown size={16} /> : <ChevronRight size={16} />}
                            Faturamento Polos
                            {finLoading && <RefreshCw size={13} className="animate-spin text-white/30" />}
                            {!cockpitAberto && cockpit && (
                                <span className="ml-2 text-[12px] font-normal text-white/40">
                                    {formatCurrency(totalFatProjeto)} (M1–M4) · {pctGeral.toFixed(0)}% da meta · {totalAtivos} ativos
                                    {!fechado && alertas.n > 0 ? ` · ${alertas.n} alertas` : ''}
                                </span>
                            )}
                        </button>
                        {cockpitAberto && (
                            <div className="px-4 pb-4 space-y-4">
                                {cockpit?.erro ? (
                                    <div className="flex items-start gap-3 rounded-xl p-3 border border-red-500/20 bg-red-500/[0.06]">
                                        <AlertTriangle size={16} className="text-red-400 mt-0.5" />
                                        <p className="text-red-300 text-sm">{cockpit.erro}</p>
                                    </div>
                                ) : !cockpit ? (
                                    <p className="text-white/30 text-sm py-4 inline-flex items-center gap-2"><RefreshCw size={13} className="animate-spin" /> Carregando financeiro…</p>
                                ) : (
                                    <>
                                        <div className="grid grid-cols-2 lg:grid-cols-4 gap-3">
                                            <HeroKpi titulo={cockpit.metricaFaturamento === 'gross' ? 'Faturamento total' : 'Faturamento (categorias da meta)'}
                                                valor={formatCurrency(totalFatProjeto)} icone={Wallet} glow="yellow"
                                                sublabel={cockpit.mesRefLabel ? `${cockpit.mesRefLabel} · ${parcial ? 'parcial' : 'fechado'} · M1–M4` : 'M1–M4'}
                                                extra={fatPorFase.length > 0 ? <FaturamentoPorFase fases={fatPorFase} total={totalFatProjeto} /> : null} />
                                            <HeroKpi titulo="% Geral da meta" valor={`${pctGeral.toFixed(0)}%`} icone={Target} glow="yellow"
                                                sublabel={`${formatCurrency(totalFat)} / ${formatCurrency(metaFat)} · base M2–M4`}
                                                extra={editandoMeta ? (
                                                    <div className="flex items-center gap-1.5">
                                                        <div className="relative flex-1">
                                                            <span className="pointer-events-none absolute left-2 top-1/2 -translate-y-1/2 text-[11px] text-white/40">R$</span>
                                                            <input
                                                                type="text" inputMode="numeric" autoFocus value={metaInput}
                                                                onChange={(ev) => setMetaInput(ev.target.value)}
                                                                onKeyDown={(ev) => { if (ev.key === 'Enter') salvarMetaFat(); if (ev.key === 'Escape') setEditandoMeta(false); }}
                                                                className="w-full rounded-lg border border-ecf-yellow/40 bg-ecf-bg pl-7 pr-2 py-1 text-[12px] text-white/90 tabular-nums outline-none focus:border-ecf-yellow"
                                                                placeholder="3200000" />
                                                        </div>
                                                        <button type="button" onClick={salvarMetaFat} title="Salvar meta"
                                                            className="rounded-lg border border-emerald-500/30 bg-emerald-500/10 p-1.5 text-emerald-300 transition hover:bg-emerald-500/20"><Check size={13} /></button>
                                                        <button type="button" onClick={() => setEditandoMeta(false)} title="Cancelar"
                                                            className="rounded-lg border border-white/10 bg-white/[0.04] p-1.5 text-white/50 transition hover:text-white/80"><X size={13} /></button>
                                                    </div>
                                                ) : (
                                                    <button type="button" onClick={abrirEdicaoMeta}
                                                        className="inline-flex items-center gap-1 text-[11px] text-white/40 transition hover:text-ecf-yellow">
                                                        <Pencil size={11} /> Editar meta
                                                    </button>
                                                )} />
                                            <HeroKpi titulo="Empresas ativas" valor={totalAtivos} icone={Building2}
                                                sublabel={`${polosCk.length} ${polosCk.length === 1 ? 'polo' : 'polos'}`} />
                                            <HeroKpi titulo="Alertas" valor={fechado ? '—' : alertas.n} icone={AlertTriangle}
                                                glow={!fechado && alertas.n > 0 ? 'rose' : 'none'} alerta={!fechado && alertas.n > 0}
                                                sublabel={fechado ? 'sem ADS no mês fechado' : `${alertas.ads} ads off · ${alertas.prob} problema`} />
                                        </div>
                                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-3">
                                            <div className={cn(CARD, 'lg:col-span-2')}>
                                                <h3 className="text-white/70 text-sm font-semibold mb-3">Faturamento vs Meta</h3>
                                                <FatVsMetaChart polos={polosCk} corDoPolo={corDoPolo} fonteFaturamento={cockpit.fonteFaturamento} parcial={parcial} />
                                            </div>
                                            <div className={CARD}>
                                                <h3 className="text-white/70 text-sm font-semibold mb-3">Distribuição de status
                                                    <span className="ml-2 text-[11px] font-normal text-white/25">· clique p/ ver as empresas</span>
                                                </h3>
                                                {/* Mesma navegação do /polos: fatia → lista já filtrada, no mês da tela. */}
                                                <StatusDonut statusDist={cockpit.statusDist} height={240}
                                                    onSelecionar={(status) => router.visit(route('polos.empresas', { mes: mesEfetivo, status }))} />
                                            </div>
                                        </div>
                                        <div className="grid grid-cols-1 lg:grid-cols-3 gap-3">
                                            <div className={CARD}>
                                                <div className="mb-3">
                                                    <h3 className="text-white/70 text-sm font-semibold">Ranking de % da meta</h3>
                                                    {/* A barra é a Distribuição de status recortada por região — somando os polos dá o donut acima. */}
                                                    <p className="text-white/35 text-[11px]">Distribuição de status por região · ordenado por % no alvo</p>
                                                </div>
                                                <RankingProgresso polos={polosCk} corDoPolo={corDoPolo} onPolo={(p) => (p?.polo ? af.setOnly('polo', p.polo) : af.clearColumn('polo'))} fechado={fechado} />
                                            </div>
                                            <div className={CARD}>
                                                <h3 className="text-white/70 text-sm font-semibold mb-3">Saldo de ADS</h3>
                                                <AdsCard polos={polosCk} teto={cockpit.adsLimites?.teto ?? 3000} fechado={fechado} onPolo={(p) => (p?.polo ? af.setOnly('polo', p.polo) : af.clearColumn('polo'))} />
                                            </div>
                                            <div className={CARD}>
                                                <h3 className="text-white/70 text-sm font-semibold mb-3">Coorte M1</h3>
                                                <M1Card m1={cockpit.m1} fechado={fechado} />
                                            </div>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}
                    </div>
                )}

                {/* ── Centro de Operações (indicadores acionáveis) — oculto na aba Metas e na tela cheia ── */}
                {lente !== 'metas' && !telaCheia && <OperacoesPanel af={af} irPara={irPara} toneValor={toneValor} toneFase={toneFase} lente={lente} />}

                {/* ── Filtros ativos (breadcrumb clicável p/ remover) — oculto na aba Metas ── */}
                {lente !== 'metas' && af.activeCount > 0 && (
                    <div className="flex flex-wrap items-center gap-1.5">
                        <span className="text-white/35 text-[11px] font-semibold uppercase tracking-wider">Filtros ativos:</span>
                        {af.activeSummary().map((f) => (
                            <button key={f.key} type="button" onClick={() => af.clearColumn(f.key)}
                                title="Remover este filtro"
                                className="inline-flex items-center gap-1.5 rounded-lg border border-ecf-yellow/30 bg-ecf-yellow/[0.08] px-2 py-1 text-[11px] text-ecf-yellow transition hover:bg-ecf-yellow/15">
                                <span className="font-semibold">{f.label}:</span>
                                <span className="max-w-[220px] truncate text-white/80">
                                    {f.nMostrados === 0 ? '(nenhum)' : f.nMostrados <= 3 ? f.valores.join(', ') : `${f.nMostrados} de ${f.nPresentes}`}
                                </span>
                                <X size={11} />
                            </button>
                        ))}
                    </div>
                )}

                {/* ── Barra global (o resto da filtragem vive nos cabeçalhos) — oculta na aba Metas ── */}
                {lente !== 'metas' && (
                <div className="flex items-center gap-2 flex-wrap">
                    <span className="text-white/40 text-[12px] shrink-0">
                        Filtre pelos <span className="text-white/70 font-medium">funis</span> nos cabeçalhos das colunas.
                    </span>
                    {(af.activeCount > 0 || af.sort) && (
                        <button type="button" onClick={af.clearAll}
                            className="inline-flex items-center gap-1.5 rounded-lg border border-ecf-yellow/30 bg-ecf-yellow/[0.08] px-2.5 py-1.5 text-[12px] font-semibold text-ecf-yellow transition hover:bg-ecf-yellow/15">
                            <X size={12} /> Limpar todos os filtros{af.activeCount > 0 ? ` (${af.activeCount})` : ''}
                        </button>
                    )}
                    <div className="relative ml-auto">
                        <Search size={13} className="absolute left-2.5 top-1/2 -translate-y-1/2 text-white/30" />
                        <input type="text" value={busca} onChange={(ev) => setBusca(ev.target.value)} placeholder="Buscar empresa, cust_id ou e-mail…"
                            className="w-64 rounded-lg border border-white/[0.08] bg-white/[0.03] pl-8 pr-3 py-1.5 text-[12px] text-white/90 outline-none focus:border-ecf-yellow/40" />
                    </div>
                    {/* Na lente Onboarding o escopo M1–M4 não vale: a empresa nova nasce em M0. No
                        lugar dele, o escopo da lente ("Em onboarding"); o das outras lentes
                        continua como estava. */}
                    {naLenteOnboarding ? (
                    <button type="button" onClick={() => setOnbSoEmOnboarding((v) => !v)}
                        title={onbSoEmOnboarding
                            ? `Mostrando as criadas pelo Novo Onboarding que estão em onboarding (Aceite no Projeto, M0 ou sem fase). ${nForaDoOnboarding} estão em outras fases (Encaminhar Comercial, M1 a M4, Churn...) e ficam ocultas aqui — clique para incluir. As de M1 a M4 também aparecem nas outras lentes.`
                            : 'Mostrando todas as empresas criadas pelo Novo Onboarding, em qualquer fase — clique para voltar às que estão em onboarding.'}
                        className={cn('inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-[12px] font-semibold transition shrink-0',
                            onbSoEmOnboarding ? 'border-ecf-yellow/30 bg-ecf-yellow/[0.08] text-ecf-yellow hover:bg-ecf-yellow/15'
                                              : 'border-white/[0.1] bg-white/[0.03] text-white/50 hover:text-white/80')}>
                        <Filter size={12} /> {onbSoEmOnboarding ? 'Em onboarding' : 'Todas as fases'}
                        {onbSoEmOnboarding && nForaDoOnboarding > 0 && <span className="text-white/40 tabular-nums">(+{nForaDoOnboarding})</span>}
                    </button>
                    ) : (
                    <button type="button" onClick={() => setSoEscopo((v) => !v)}
                        title={soEscopo
                            ? `Mostrando só M1–M4. ${nForaDoEscopo} empresa(s) fora do escopo (Churn, Desistência, Protocolo Churn, Encerrado, Acompanhamento, Aceite no Projeto, M0, Fechamento, sem fase) estão ocultas — clique para incluir. As criadas pelo Novo Onboarding que estão em onboarding (M0) ficam na lente Onboarding.`
                            : 'Mostrando todas as fases, inclusive Churn/Encerrado — clique para voltar ao escopo M1–M4.'}
                        className={cn('inline-flex items-center gap-1.5 rounded-lg border px-2.5 py-1.5 text-[12px] font-semibold transition shrink-0',
                            soEscopo ? 'border-ecf-yellow/30 bg-ecf-yellow/[0.08] text-ecf-yellow hover:bg-ecf-yellow/15'
                                     : 'border-white/[0.1] bg-white/[0.03] text-white/50 hover:text-white/80')}>
                        <Filter size={12} /> {soEscopo ? 'Só M1–M4' : 'Todas as fases'}
                        {soEscopo && nForaDoEscopo > 0 && <span className="text-white/40 tabular-nums">(+{nForaDoEscopo})</span>}
                    </button>
                    )}
                    <span className="text-white/30 text-[12px] tabular-nums shrink-0">{filtradas.length}/{baseDaLente.length}</span>
                </div>
                )}

                {/* ── Lentes + Tela cheia ── */}
                <div className="flex items-center justify-between gap-2 flex-wrap">
                    <div className="flex items-center gap-1.5 flex-wrap">
                        {LENTES.map((l) => (
                            <button key={l.key} type="button" onClick={() => setLente(l.key)}
                                className={cn('rounded-lg px-3.5 py-1.5 text-[13px] font-semibold transition-all border',
                                    lente === l.key ? 'border-ecf-yellow/40 bg-ecf-yellow/10 text-ecf-yellow'
                                                    : 'border-transparent text-white/45 hover:text-white/80 hover:bg-white/[0.04]')}>
                                {l.label}
                            </button>
                        ))}
                    </div>
                    <div className="flex items-center gap-2 shrink-0">
                        {/* Personalização de colunas: só na Geral (as demais lentes são fixas). */}
                        {lente === 'geral' && !editandoCols && (
                            <button type="button" onClick={abrirEdicaoCols}
                                title="Reorganizar as colunas no próprio cabeçalho — mover pro lado, ocultar — e salvar no fim"
                                className="inline-flex items-center gap-1.5 rounded-lg border border-white/[0.1] bg-white/[0.04] px-3 py-1.5 text-[12px] font-semibold text-white/80 transition hover:border-white/25 hover:bg-white/[0.08]">
                                <Columns3 size={13} /> Editar colunas
                            </button>
                        )}
                        <button type="button" onClick={baixarPlanilha}
                            title="Baixar as linhas visíveis em .xlsx — uma coluna por campo, com filtro já ligado"
                            className="inline-flex items-center gap-1.5 rounded-lg border border-white/[0.1] bg-white/[0.04] px-3 py-1.5 text-[12px] font-semibold text-white/80 transition hover:border-white/25 hover:bg-white/[0.08]">
                            <Download size={13} /> Planilha
                            <span className="ml-0.5 rounded-full bg-white/[0.12] px-1.5 py-0.5 text-[10px] tabular-nums text-white/70">{filtradas.length}</span>
                        </button>
                        <button type="button" onClick={() => setMostrarArquivadas(true)}
                            title="Empresas arquivadas (fora do projeto Polos — não contam em nada)"
                            className="inline-flex items-center gap-1.5 rounded-lg border border-white/[0.1] bg-white/[0.04] px-3 py-1.5 text-[12px] font-semibold text-white/80 transition hover:border-white/25 hover:bg-white/[0.08]">
                            <Archive size={13} /> Arquivados
                            {arquivadas.length > 0 && (
                                <span className="ml-0.5 rounded-full bg-white/[0.12] px-1.5 py-0.5 text-[10px] tabular-nums text-white/70">{arquivadas.length}</span>
                            )}
                        </button>
                        <button type="button" onClick={toggleModoTv}
                            title={lente === 'metas'
                                ? (metaView === 'tarefas'
                                    ? 'Painel de parede da TV — abre a tela de TAREFAS (evolução das tarefas do time × meta). Setas ← → alternam entre as telas.'
                                    : 'Painel de parede da TV — abre a tela de METAS (entrantes × meta do mês). Setas ← → alternam entre as telas.')
                                : 'Painel de parede da TV — abre a tela de FATURAMENTO POLOS. Setas ← → alternam entre as telas.'}
                            className={cn('inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-[12px] font-semibold transition',
                                modoTv ? 'border-ecf-yellow/40 bg-ecf-yellow/10 text-ecf-yellow'
                                       : 'border-white/[0.1] bg-white/[0.04] text-white/80 hover:border-white/25 hover:bg-white/[0.08]')}>
                            <Tv size={13} /> Modo TV
                        </button>
                        <button type="button" onClick={toggleTelaCheia}
                            title={telaCheia ? 'Sair da tela cheia (Esc)' : 'Abrir a planilha em tela cheia'}
                            className={cn('inline-flex items-center gap-1.5 rounded-lg border px-3 py-1.5 text-[12px] font-semibold transition',
                                telaCheia ? 'border-ecf-yellow/40 bg-ecf-yellow/10 text-ecf-yellow'
                                          : 'border-white/[0.1] bg-white/[0.04] text-white/80 hover:border-white/25 hover:bg-white/[0.08]')}>
                            {telaCheia ? <Minimize2 size={13} /> : <Maximize2 size={13} />}
                            {telaCheia ? 'Sair da tela cheia' : 'Tela cheia'}
                        </button>
                    </div>
                </div>

                {/* ── Aba Metas (Entrantes M0 | Visão geral) OU Grade (planilha das lentes) ── */}
                {lente === 'metas' ? (
                    <div className="space-y-4">
                        {/* Sub-toggle da lente Metas */}
                        <div className="inline-flex items-center gap-1 rounded-lg border border-white/[0.08] bg-white/[0.02] p-0.5">
                            {[['entrantes', 'Entrantes (M0)'], ['torre', 'Visão geral'], ['tarefas', 'Tarefas do time']].map(([k, lbl]) => (
                                <button key={k} type="button" onClick={() => setMetaView(k)}
                                    className={cn('rounded-md px-3 py-1.5 text-[12px] font-semibold transition',
                                        metaView === k ? 'bg-ecf-yellow/15 text-ecf-yellow' : 'text-white/50 hover:text-white/80')}>
                                    {lbl}
                                </button>
                            ))}
                        </div>

                        {metaView === 'entrantes' ? (
                            <EntrantesM0Panel empresas={empresas} regioes={opcoes.polo ?? []} metasEntrada={metas} />
                        ) : metaView === 'tarefas' ? (
                            <TarefasPanel empresas={empresas} tarefas={tarefasMeta} usuarios={usuarios}
                                          onSalvar={salvarTarefa} onRemover={removerTarefa}
                                          proximosPassos={proximosPassos} onSalvarProximosPassos={salvarProximosPassos} />
                        ) : (
                            <MetasPanel
                                empresas={empresas}
                                regioes={opcoes.polo ?? []}
                                metasEntrada={metas}
                                onSalvarMeta={salvarMetaEntrada}
                                fin={fin}
                                finLoaded={fin !== null}
                                finErro={finErro}
                                isAdmin={isAdmin}
                            />
                        )}
                    </div>
                ) : (
                /* Altura limitada + overflow-auto: a barra de rolagem HORIZONTAL passa a ficar no
                    rodapé de uma caixa do tamanho da tela (não no fim de TODAS as linhas) — dá pra ir
                    pro lado sem descer tudo. thead sticky (nomes acompanham a rolagem vertical) e as 2
                    colunas fixas (Seleção + Empresa) congeladas à esquerda (empresa visível ao rolar). */
                <div ref={refCaixaTabela} className={cn('rounded-2xl border border-white/[0.08] bg-white/[0.02] overflow-auto', telaCheia ? 'min-h-0 flex-1' : 'max-h-[80vh]')}>
                    <table className="w-full text-left border-collapse">
                        <thead className="sticky top-0 z-20 bg-ecf-card shadow-[inset_0_-1px_0_0_rgba(255,255,255,0.12)]">
                            <tr className="border-b border-white/[0.12] bg-white/[0.02]">
                                <th className="sticky left-0 z-30 bg-ecf-card w-10 px-3 py-3">
                                    <button type="button" onClick={toggleTodasVisiveis} title="Selecionar todas as filtradas" className="align-middle">
                                        <CaixaSel state={headerSel} />
                                    </button>
                                </th>
                                <th className="sticky left-10 z-30 bg-ecf-card px-3 py-3 text-white/45 text-[11px] font-semibold uppercase tracking-wider min-w-[220px]">
                                    <div className="inline-flex items-center gap-1">
                                        <span>Empresa</span>
                                        <ColumnFilter
                                            label="Situação" showLabel={false} sortable={false}
                                            getOptions={() => af.optionsFor('situacao')}
                                            active={af.isColumnActive('situacao')}
                                            onToggle={(v) => af.toggleValue('situacao', v)}
                                            onSelectAll={(vals, chk) => af.selectAll('situacao', vals, chk)}
                                            onClear={() => af.clearColumn('situacao')}
                                            onSort={() => {}}
                                        />
                                    </div>
                                </th>
                                <CabecalhoLente keys={colsVisiveis} af={af} colunas={COLUNAS}
                                    edicao={editandoCols ? {
                                        ocultas: ocultasEdicao, arrastando: colArrastada,
                                        onMover: moverCol, onAlternar: alternarCol,
                                        onArrastar: setColArrastada, onSoltar: soltarCol,
                                    } : null} />
                            </tr>
                        </thead>
                        <tbody>
                            {filtradas.length === 0 && (
                                <tr><td colSpan={13} className="px-4 py-12 text-center text-sm text-white/20">
                                    {baseDaLente.length === 0 ? (naLenteOnboarding
                                        ? (empresasOnboardingTodas.length === 0
                                            ? 'Nenhuma empresa criada pelo Novo Onboarding ainda.'
                                            : 'Nenhuma empresa criada pelo Novo Onboarding está em onboarding agora. Use "Todas as fases" para ver as demais.')
                                        : (empresas.length === 0 ? 'Nenhuma empresa Polos cadastrada.' : 'Nenhuma empresa em M1–M4. Use "Todas as fases" para ver as demais.')) : (
                                        <div className="inline-flex flex-col items-center gap-2">
                                            <span>Nenhuma empresa neste filtro.</span>
                                            {af.activeCount > 0 && (
                                                <button type="button" onClick={af.clearAll}
                                                    className="inline-flex items-center gap-1.5 rounded-lg border border-ecf-yellow/30 bg-ecf-yellow/[0.08] px-3 py-1.5 text-[12px] font-semibold text-ecf-yellow transition hover:bg-ecf-yellow/15">
                                                    <X size={13} /> Limpar filtros
                                                </button>
                                            )}
                                        </div>
                                    )}
                                </td></tr>
                            )}
                            {/* Em edição o corpo vira amostra: mover coluna com a grade toda
                                montada é o que travava. */}
                            {(editandoCols ? filtradas.slice(0, LINHAS_AMOSTRA) : filtradas).map((e) => (
                                <LinhaPainel
                                    key={e.id}
                                    e={e}
                                    selecionada={selecionadas.has(e.id)}
                                    onToggleSel={toggleLinha}
                                    lente={lente}
                                    colunas={colsVisiveis}
                                    ocultas={ocultasEdicao}
                                    isAdmin={isAdmin}
                                    opcoes={opcoes}
                                    valoresPresentes={valoresPresentes}
                                    usuarios={usuarios}
                                    appUrl={appUrl}
                                    fin={finDe(e)}
                                    finLoaded={fin !== null}
                                    fechado={fechado}
                                    adsLimites={adsLimites}
                                    semanal={e.cust_id ? semanal[chaveSemanal(e.cust_id)] : null}
                                    ppas={ppas[e.id]}
                                    pendencias={pendencias[e.id]}
                                    aberta={expandida === e.id}
                                    notaEdit={editNota[e.id]}
                                    setEditNota={setEditNota}
                                    on={handlers}
                                />
                            ))}
                        </tbody>
                    </table>
                </div>
                )}
            </div>

            {/* ── Edição de colunas: barra de salvar/cancelar do rascunho ── */}
            {editandoCols && rascunhoCols && (
                <BarraEdicaoColunas
                    nVisiveis={colsVisiveis.filter((k) => !ocultasEdicao.has(k)).length}
                    nTotal={colsVisiveis.length}
                    nAmostra={Math.min(filtradas.length, LINHAS_AMOSTRA)}
                    nTotalLinhas={filtradas.length}
                    sujo={JSON.stringify(rascunhoCols) !== JSON.stringify(colsGeral)}
                    onRestaurar={() => setRascunhoCols(reconciliaColsGeral(null))}
                    onCancelar={sairEdicaoCols}
                    onSalvar={salvarEdicaoCols}
                />
            )}

            {/* ── Edição em massa (aparece só quando há seleção) ── */}
            {/* count=0 durante a edição de colunas: as duas barras dividem o mesmo rodapé. */}
            <BulkActionBar count={editandoCols ? 0 : nAlvo} onClear={limparSelecao} busy={loteBusy}>
                <AcaoLote icon={GitBranch}  label="Fase"        opcoes={opcFase}  onPick={aplicarFase} />
                <AcaoLote icon={MapPin}     label="Polo"        opcoes={opcPolo}  onPick={(v) => aplicarLote({ polo: v })} busca />
                <AcaoLote icon={Users}      label="Responsável" opcoes={opcResp}  onPick={(v) => aplicarLote({ responsavel_id: v })} busca />
                <AcaoLote icon={Send}       label="Envio"       opcoes={opcEnvio} onPick={(v) => aplicarLote({ status_envio: v })} />
                <button type="button" onClick={() => setDrawerLote(true)}
                    className="inline-flex items-center gap-1.5 rounded-lg border border-ecf-yellow/30 bg-ecf-yellow/[0.08] px-2.5 py-1.5 text-[12px] font-semibold text-ecf-yellow transition hover:bg-ecf-yellow/15">
                    <SlidersHorizontal size={13} /> Editar vários…
                </button>
                {loteBusy && <RefreshCw size={14} className="animate-spin text-white/50" />}
            </BulkActionBar>

            <DrawerLote
                aberto={drawerLote} onFechar={() => setDrawerLote(false)} count={nAlvo}
                semFichaCount={semFichaSel} campos={camposLote} busy={loteBusy}
                onAplicar={(changes) => aplicarLote(changes, { fecharDrawer: true })} />

            <ToastLote
                info={undoInfo} temUndo={!!undoData?.items?.length} onUndo={desfazerLote}
                onFechar={() => { setUndoInfo(null); setUndoData(null); }} busy={loteBusy} />

            {/* Modal "Ver" — mesma visão rápida do Onboarding (Link & Status · Configurar · Dados) */}
            {verModal && (
                <ImplModal
                    empresa={verModal}
                    checklist={checklist}
                    erp_opcoes={erp_opcoes}
                    integrador_opcoes={integrador_opcoes}
                    global_padroes={global_padroes}
                    onClose={() => setVerModal(null)}
                />
            )}

            {/* Modal "Arquivados" — empresas fora do projeto Polos (não contam em nada) */}
            {mostrarArquivadas && (
                <ArquivadasModal
                    arquivadas={arquivadas}
                    onDesarquivar={desarquivar}
                    onClose={() => setMostrarArquivadas(false)}
                />
            )}

            {/* Modo TV — overlay de parede. Fica por cima de tudo (inclusive da sidebar). */}
            {modoTv && (
                <ModoTV
                    empresas={empresas}
                    metasEntrada={metas}
                    tarefas={tarefasMeta}
                    proximosPassos={proximosPassos}
                    regioes={opcoes.polo ?? []}
                    cockpit={cockpit}
                    isAdmin={isAdmin}
                    lenteInicial={lente === 'metas' && metaView === 'tarefas' ? 'tarefas' : lente}
                    onSair={toggleModoTv}
                    onAtualizar={atualizarDadosTv}
                />
            )}
        </AppLayout>
    );
}

// ─── Edição das colunas da Geral ────────────────────────────────────
// A edição acontece NO PRÓPRIO CABEÇALHO (mover pro lado, ocultar) e mexe num RASCUNHO:
// nada é aplicado nem gravado até o "Salvar". Aplicar a cada passo obrigava a grade
// inteira a re-renderizar no meio do arrasto — o travamento que motivou este desenho.
function BarraEdicaoColunas({ nVisiveis, nTotal, nAmostra, nTotalLinhas, sujo, onRestaurar, onCancelar, onSalvar }) {
    return (
        <div className="pointer-events-none fixed inset-x-0 bottom-5 z-40 flex justify-center px-4 animate-in fade-in slide-in-from-bottom-4 duration-200">
            <div className="pointer-events-auto flex max-w-[95vw] items-center gap-2 overflow-x-auto rounded-2xl border border-ecf-yellow/30 bg-ecf-card/95 px-3 py-2 shadow-2xl shadow-black/60 ring-1 ring-black/20 backdrop-blur">
                <span className="inline-flex shrink-0 items-center gap-1.5 rounded-lg bg-ecf-yellow/15 px-2.5 py-1.5 text-[12px] font-bold text-ecf-yellow">
                    <Columns3 size={13} /> Editando colunas
                </span>
                <div className="hidden shrink-0 flex-col leading-tight sm:flex">
                    <span className="whitespace-nowrap text-[11px] tabular-nums text-white/60">{nVisiveis} de {nTotal} visíveis</span>
                    <span className="whitespace-nowrap text-[10.5px] text-white/30">amostra de {nAmostra} de {nTotalLinhas} linhas</span>
                </div>
                <div className="h-5 w-px shrink-0 bg-white/10" />
                <button type="button" onClick={onRestaurar} title="Voltar à ordem padrão, com todas as colunas visíveis"
                    className="inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1.5 text-[12px] text-white/55 transition hover:bg-white/[0.06] hover:text-white">
                    <RotateCcw size={12} /> Padrão
                </button>
                <button type="button" onClick={onCancelar} title="Sair sem aplicar nada do que foi mexido aqui"
                    className="inline-flex shrink-0 items-center gap-1 rounded-lg px-2 py-1.5 text-[12px] text-white/55 transition hover:bg-white/[0.06] hover:text-white">
                    <X size={13} /> Cancelar
                </button>
                <button type="button" onClick={onSalvar}
                    title={sujo ? 'Aplicar a nova ordem e voltar à grade completa' : 'Nada foi mexido — volta à grade completa'}
                    className={cn('inline-flex shrink-0 items-center gap-1.5 rounded-lg px-3 py-1.5 text-[12px] font-bold transition',
                        sujo ? 'bg-ecf-yellow text-black hover:bg-ecf-yellow/85' : 'bg-white/[0.07] text-white/45 hover:bg-white/[0.12]')}>
                    <Check size={13} /> Salvar
                </button>
            </div>
        </div>
    );
}

// ─── Cabeçalho de colunas por lente (com AutoFiltro nos funis) ──────────────────────
const TH = 'px-2.5 py-3 text-white/45 text-[11px] font-semibold uppercase tracking-wider whitespace-nowrap';

// Ordem das colunas de cada lente (batendo com as células do corpo em LinhaPainel).
const COLS_POR_LENTE = {
    // Geral = "planilha completa": união ordenada de todas as áreas (identidade → Acessos →
    // Produtos → Logística → Financeiro admin → Ações). As fin_* só entram p/ admin (colsDaLente).
    geral: [
        'data_cadastro',
        'fase', 'estagio', 'polo', 'responsavel', 'onboarding', 'envio',
        'acesso_colaborador', 'gmail_colaborador', 'adman_vinculo', 'ml_vinculo', 'reuniao_onboarding', 'canais_faturamento', 'data_solicitacao',
        'listagem', 'publicacao', 'anuncios_ativos', 'decola', 'campanha_criada', 'central_promocao', 'obs_publicacao', 'jardinagem',
        'contextos_logistica', 'me1', 'integracao_me1', 'integradora', 'produtos_perfil', 'places', 'erp',
        'fin_faturamento', 'fin_meta', 'fin_pct', 'fin_ads', 'fin_status',
        '__acoes__',
    ],
    acessos:    ['acesso_colaborador', 'gmail_colaborador', 'adman_vinculo', 'ml_vinculo', 'reuniao_onboarding', 'canais_faturamento', 'data_solicitacao'],
    // 'obs_publicacao' fecha o bloco: é a resposta do CLIENTE sobre a publicação, ao lado
    // das colunas que a equipe preenche sobre o mesmo assunto.
    // 'jardinagem' também é resposta do cliente, marcada logo abaixo da Planilha de Produtos.
    produtos:   ['listagem', 'publicacao', 'anuncios_ativos', 'decola', 'campanha_criada', 'central_promocao', 'obs_publicacao', 'jardinagem'],
    // 'produtos_perfil' vive aqui, ao lado do ME1: é a resposta do cliente que decide o ME1.
    logistica:  ['contextos_logistica', 'me1', 'integracao_me1', 'integradora', 'produtos_perfil', 'places', 'erp'],
    financeiro: ['fin_faturamento', 'fin_meta', 'fin_pct', 'fin_ads', 'fin_status'],
    // Lente Onboarding: o caminho da empresa nova — quando nasceu, fase, quem cuida, quanto do
    // formulário o cliente fez, se o link foi enviado e se ele já conectou o Mercado Livre.
    onboarding: ['onb_criado_em', 'fase', 'polo', 'responsavel', 'onboarding', 'envio', 'ml_vinculo', 'acesso_colaborador', 'reuniao_onboarding', '__acoes__'],
};

// Linhas mostradas enquanto se edita as colunas. O corpo inteiro re-renderizando a cada
// passo do arrasto é exatamente o travamento que a edição em rascunho veio resolver — com
// centenas de empresas × 35 colunas, cada mover custaria a grade toda. Cinco linhas bastam
// para conferir a ordem; o resto volta ao salvar ou cancelar.
const LINHAS_AMOSTRA = 5;

// Sem colunas ocultas — const de módulo p/ não criar um Set novo a cada render de linha.
const SEM_OCULTAS = new Set();

// Colunas financeiras alinhadas à direita (números) — vale na lente Financeiro E na Geral.
const FIN_ALIGN_RIGHT = ['fin_faturamento', 'fin_meta', 'fin_pct'];

// ─── Personalização das colunas da Geral (ordem + visibilidade) ─────────────────────
// A Geral é a "planilha completa" e cada time olha um recorte diferente dela — por isso
// SÓ ela é personalizável; as outras lentes são recortes curados por área e continuam
// fixas. A preferência é por navegador (localStorage, não sessionStorage: ordem de
// trabalho tem de sobreviver a fechar o navegador) e não vai para o banco.
const COLS_GERAL_STORAGE = 'polos-painel-cols-geral';

// Reconcilia o salvo com o catálogo ATUAL do código: chave que não existe mais é
// descartada e coluna NOVA entra visível, ancorada na vizinha canônica anterior. Sem
// isso, uma coluna adicionada depois nunca apareceria para quem já salvou preferência —
// exatamente o tipo de sumiço silencioso que já custou caro neste painel.
function reconciliaColsGeral(salvo) {
    const canon = COLS_POR_LENTE.geral;
    const ordem = Array.isArray(salvo?.ordem) ? salvo.ordem.filter((k) => canon.includes(k)) : [];
    canon.forEach((k, i) => {
        if (ordem.includes(k)) return;
        let pos = ordem.length;
        for (let j = i - 1; j >= 0; j--) {
            const idx = ordem.indexOf(canon[j]);
            if (idx >= 0) { pos = idx + 1; break; }
        }
        ordem.splice(pos, 0, k);
    });
    const ocultas = Array.isArray(salvo?.ocultas) ? salvo.ocultas.filter((k) => canon.includes(k)) : [];
    return { ordem, ocultas };
}

function carregarColsGeral() {
    if (typeof window === 'undefined') return reconciliaColsGeral(null);
    try { return reconciliaColsGeral(JSON.parse(window.localStorage.getItem(COLS_GERAL_STORAGE))); }
    catch (_) { return reconciliaColsGeral(null); }
}

// Colunas visíveis da lente. Na Geral (planilha completa) vale a ordem/visibilidade
// escolhida pelo usuário, e as fin_* só aparecem p/ admin (COLUNAS nem define fin_*
// p/ não-admin; sem o filtro o cabeçalho ficaria com <th> nulos).
function colsDaLente(lente, isAdmin, colsGeral = null) {
    let keys = COLS_POR_LENTE[lente] ?? [];
    if (lente === 'geral') {
        if (colsGeral) {
            const ocultas = new Set(colsGeral.ocultas ?? []);
            keys = (colsGeral.ordem ?? keys).filter((k) => !ocultas.has(k));
        }
        if (!isAdmin) return keys.filter((k) => !k.startsWith('fin_'));
    }
    return keys;
}

// Resposta que o CLIENTE deu no link do Onboarding. SÓ LEITURA de propósito: o valor mora
// em dados.itens.<id>.valor (JSON da ficha) e o Painel não tem caminho de escrita pra lá —
// os blocos de BLOCO_DE gravam colunas de mlb_implementacoes. Quem responde é o cliente.
// A grade mostra o rótulo curto; a frase inteira fica no title (hover).
// `curto` é opcional: a observação de publicação é texto livre e não tem dicionário de
// rótulo — cai no próprio valor. `maxW` porque uma frase escrita pelo cliente precisa de
// mais largura do que uma opção de select.
function CelResposta({ valor, curto = {}, maxW = 'max-w-[190px]' }) {
    if (!valor) return <span className="text-white/20 text-[12px]">—</span>;
    return (
        <div className={cn(maxW, 'truncate text-[12px] text-white/70')} title={valor}>
            {curto[valor] ?? valor}
        </div>
    );
}

// Observação livre escrita pelo CLIENTE: cabe uma linha na grade e o resto se perdia —
// `title` do navegador não quebra linha, atrasa ~1s e some ao mover o mouse, então uma
// observação de 3 parágrafos era ilegível na prática. Aqui a célula vira botão e a frase
// inteira abre num painel pequeno (Popover em portal — não é recortado pelo
// overflow-x-auto da tabela, que era o motivo de um popover comum não servir aqui).
function CelObs({ valor, empresa, maxW = 'max-w-[260px]' }) {
    if (!valor) return <span className="text-white/20 text-[12px]">—</span>;
    return (
        <Popover.Root>
            <Popover.Trigger asChild>
                <button type="button" title="Clique para ler a observação inteira"
                    className={cn(maxW, 'block w-full truncate rounded px-1 py-0.5 text-left text-[12px] text-white/70 underline decoration-white/15 decoration-dotted underline-offset-2 transition hover:bg-white/[0.06] hover:text-white')}>
                    {valor}
                </button>
            </Popover.Trigger>
            <Popover.Portal>
                <Popover.Content side="bottom" align="start" sideOffset={6} collisionPadding={12}
                    className="z-[70] w-[360px] max-w-[92vw] rounded-xl border border-white/10 bg-ecf-card p-3 text-white shadow-2xl shadow-black/60 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95">
                    <div className="mb-2 flex items-start justify-between gap-2">
                        <p className="text-[10px] font-semibold uppercase tracking-wider text-white/40">
                            Obs. publicação{empresa ? <span className="ml-1 normal-case tracking-normal text-white/60">· {empresa}</span> : null}
                        </p>
                        <Popover.Close asChild>
                            <button type="button" title="Fechar" className="-mr-1 -mt-1 rounded p-1 text-white/35 transition hover:bg-white/[0.08] hover:text-white"><X size={12} /></button>
                        </Popover.Close>
                    </div>
                    {/* whitespace-pre-wrap: o cliente escreve com quebras de linha e elas fazem parte do sentido. */}
                    <p className="max-h-[50vh] overflow-y-auto whitespace-pre-wrap break-words text-[12.5px] leading-relaxed text-white/85">{valor}</p>
                    <Popover.Arrow className="fill-ecf-card" />
                </Popover.Content>
            </Popover.Portal>
        </Popover.Root>
    );
}

// "Vínculo ML" (TKT-0051): o cliente autorizou o app da ECF no Mercado Livre pelo link do
// Onboarding (ml_oauth.conectado). Autorização com OUTRA conta (divergente) não conta como
// vínculo — o Cust ID da empresa não foi tocado e a conta pende conferência.
const vinculoMl = (e) => (e.ml_oauth?.conectado ? 'Vinculado' : 'Não vinculado');

function CelVinculoMl({ e }) {
    const o = e.ml_oauth;
    if (o?.conectado) {
        return (
            <span className="whitespace-nowrap text-[12px] font-medium text-emerald-300"
                title={`Autorizado${o.autorizado_em ? ` em ${o.autorizado_em}` : ''}${o.nickname ? ` · conta ${o.nickname}` : ''}`}>
                Vinculado
            </span>
        );
    }
    return (
        <span className="whitespace-nowrap text-[12px] font-medium text-red-300"
            title={o?.divergente
                ? `Autorizou com outra conta (${o.cust_id ?? '?'}), diferente do Cust ID cadastrado: confira antes de reenviar o link`
                : 'O cliente ainda não autorizou a conta do Mercado Livre pelo link do Onboarding'}>
            Não vinculado
        </span>
    );
}

// "Vínculo Adman" (TKT-0014): automático e SÓ LEITURA — vem da última resposta da Adman
// pela conta (o sistema confere M1–M4 às 13:00 e às 17:30). Nas demais fases (M0,
// Encerrado…) e sem Cust ID não há conferência, e a célula fica "—" em vez de afirmar algo.
function CelVinculoAdman({ e }) {
    if (e.adman_vinculo === 'Vinculado') {
        return (
            <span className="whitespace-nowrap text-[12px] font-medium text-emerald-300"
                title={`A Adman respondeu por esta conta${e.adman_lido_em ? ` em ${e.adman_lido_em}` : ''}`}>
                Vinculado
            </span>
        );
    }
    if (e.adman_vinculo === 'Não vinculado') {
        return (
            <span className="whitespace-nowrap text-[12px] font-medium text-red-300"
                title="A Adman não respondeu por esta conta nas últimas 72h: o seller ainda não deu acesso à ECF na Adman, ou o Cust ID está errado">
                Não vinculado
            </span>
        );
    }
    return (
        <span className="text-white/20 text-[12px]"
            title={e.cust_id ? 'O sistema confere o vínculo com a Adman só nas fases M1 a M4' : 'Sem Cust ID'}>
            —
        </span>
    );
}

// <th> com funil de filtro/ordenação. `alignRight` p/ colunas numéricas do financeiro.
function ThFiltro({ col, af, alignRight = false }) {
    if (!col) return null;
    const filterable = col.filter !== false;
    const sortable = col.sortable !== false;
    return (
        <th className={cn(TH, alignRight && 'text-right')} title={col.dica}>
            <ColumnFilter
                label={col.label} type={col.type ?? 'text'} filterable={filterable} sortable={sortable}
                getOptions={() => af.optionsFor(col.key)}
                active={af.isColumnActive(col.key)}
                sortDir={af.sort?.key === col.key ? af.sort.dir : null}
                onToggle={(v) => af.toggleValue(col.key, v)}
                onSelectAll={(vals, chk) => af.selectAll(col.key, vals, chk)}
                onClear={() => af.clearColumn(col.key)}
                onSort={(dir) => af.setSort(col.key, dir)}
                alignRight={alignRight}
            />
        </th>
    );
}

// <th> no modo de edição: sem funil (filtrar enquanto se reorganiza não faz sentido) —
// no lugar dele, mover pro lado e ocultar. Arrastar o próprio cabeçalho também reordena;
// as setas existem porque arrastar não funciona no teclado.
function ThEdicao({ chave, label, oculta, primeira, ultima, arrastando, onMover, onAlternar, onArrastar, onSoltar }) {
    return (
        <th draggable
            onDragStart={() => onArrastar(chave)}
            onDragOver={(ev) => { ev.preventDefault(); onSoltar(chave); }}
            onDragEnd={() => onArrastar(null)}
            className={cn(TH, 'cursor-grab select-none border-x border-white/[0.06] bg-white/[0.03]',
                arrastando && 'bg-ecf-yellow/10', oculta && 'opacity-45')}>
            <div className="flex items-center gap-0.5">
                <GripVertical size={12} className="shrink-0 text-white/25" />
                <button type="button" onClick={() => onMover(chave, -1)} disabled={primeira} title="Mover para a esquerda"
                    className="rounded p-0.5 text-white/35 transition hover:bg-white/[0.08] hover:text-white disabled:opacity-20"><ArrowLeft size={12} /></button>
                <span className={cn('max-w-[140px] truncate normal-case tracking-normal', oculta ? 'text-white/35 line-through' : 'text-white/75')} title={label}>{label}</span>
                <button type="button" onClick={() => onMover(chave, 1)} disabled={ultima} title="Mover para a direita"
                    className="rounded p-0.5 text-white/35 transition hover:bg-white/[0.08] hover:text-white disabled:opacity-20"><ArrowRight size={12} /></button>
                <button type="button" onClick={() => onAlternar(chave)} title={oculta ? 'Mostrar esta coluna' : 'Ocultar esta coluna'}
                    className={cn('rounded p-0.5 transition hover:bg-white/[0.08]', oculta ? 'text-white/30 hover:text-white/70' : 'text-ecf-yellow/70 hover:text-ecf-yellow')}>
                    {oculta ? <EyeOff size={12} /> : <Eye size={12} />}
                </button>
            </div>
        </th>
    );
}

function CabecalhoLente({ keys = [], af, colunas, edicao = null }) {
    // Em edição o cabeçalho vira o próprio controle: é onde a coluna é movida.
    if (edicao) {
        return (
            <>
                {keys.map((k, i) => (
                    <ThEdicao key={k} chave={k}
                        label={k === '__acoes__' ? 'Ações' : (colunas[k]?.label ?? k)}
                        oculta={edicao.ocultas.has(k)}
                        primeira={i === 0} ultima={i === keys.length - 1}
                        arrastando={edicao.arrastando === k}
                        onMover={edicao.onMover} onAlternar={edicao.onAlternar}
                        onArrastar={edicao.onArrastar} onSoltar={edicao.onSoltar} />
                ))}
            </>
        );
    }
    return (
        <>
            {keys.map((k) => {
                if (k === '__acoes__') return <th key={k} className={TH}>Ações</th>;
                // Números do financeiro alinhados à direita (por chave — funciona na Geral também).
                return <ThFiltro key={k} col={colunas[k]} af={af} alignRight={FIN_ALIGN_RIGHT.includes(k)} />;
            })}
        </>
    );
}

// Select de responsável — mesma economia do EditSelect: 23 usuários x uma linha cada dava
// ~4 mil <option> na página. A lista só entra no DOM quando o select vai abrir.
function SelectResponsavel({ e, usuarios, onTrocar }) {
    const [pronto, aoAbrir] = useOpcoesSobDemanda();
    const atual = e.responsavel_id ? String(e.responsavel_id) : '__sem__';
    const nomeAtual = e.responsavel_nome ?? usuarios.find((u) => String(u.id) === atual)?.name ?? '—';
    return (
        <select value={atual} onChange={(ev) => onTrocar(e, ev.target.value)} {...aoAbrir}
            style={{ backgroundColor: 'transparent' }}
            className={cn('w-40', CELL, e.responsavel_id ? 'text-white/85 font-medium' : 'text-white/30')}>
            <option value="__sem__" className="bg-ecf-card">Sem responsável</option>
            {pronto
                ? usuarios.map((u) => <option key={u.id} value={String(u.id)} className="bg-ecf-card text-white">{u.name}</option>)
                : (atual !== '__sem__' && <option value={atual} className="bg-ecf-card text-white">{nomeAtual}</option>)}
        </select>
    );
}

// Decola automático (TKT-0013): o Mercado Livre confirma o programa ativo na conta, e o
// sistema marca "Sim" sozinho todo dia às 08:30. O select segue editável, mas um valor
// diferente de "Sim" volta a "Sim" na leitura seguinte — o selo avisa quem for mexer.
function SeloDecolaMl() {
    return (
        <span className="mt-1 block whitespace-nowrap text-[10px] font-medium text-emerald-300/80"
            title='O Mercado Livre informa o Programa Decola ativo nesta conta. O sistema confere todo dia e marca "Sim" sozinho.'>
            automático · Mercado Livre
        </span>
    );
}

// Central de Promoção, ME1 e Places automáticos (TKT-0050): mesma ideia do Decola, às 08:50.
// O selo só aparece quando a leitura do dia confirmou; os outros valores (Solicitado, Em
// contratação, Falta certificado A1...) seguem manuais.
const DICA_AUTO_ML = {
    central_promocao: 'Automático: quando algum anúncio está numa campanha da Central de Promoções do Mercado Livre (as criadas pelo próprio seller não contam), o sistema marca "Sim" todo dia às 08:50. Os outros valores continuam manuais.',
    me1:              'Automático: quando o Mercado Livre mostra o ME1 habilitado na conta, o sistema marca "Ativo" todo dia às 08:50. Os outros valores continuam manuais.',
    places:           'Automático: quando o Mercado Livre mostra o Places (Agências) ativo na conta, o sistema marca "Ativo" todo dia às 08:50. Os outros valores continuam manuais.',
};

// Embaixo da "Integração anúncios ME1" (TKT-0053): de onde veio o valor. "auto" = a regra
// da Planilha de Produtos marcou "Configurar" (com o produto e o motivo); a equipe editando
// vira "alterado manualmente" — até o próximo produto entrar na regra.
function OrigemIntegracaoMe1({ e }) {
    if (e.integracao_me1_origem === 'auto' && e.integracao_me1_motivo) {
        return (
            <span className="mt-1 block max-w-[220px] truncate text-[10px] font-medium text-amber-300/80" title={e.integracao_me1_motivo}>
                auto · {e.integracao_me1_motivo}
            </span>
        );
    }
    if (e.integracao_me1_origem === 'manual') {
        return <span className="mt-1 block whitespace-nowrap text-[10px] text-white/40">alterado manualmente</span>;
    }
    return null;
}

function SeloAutomaticoMl({ titulo }) {
    return (
        <span className="mt-1 block whitespace-nowrap text-[10px] font-medium text-emerald-300/80" title={titulo}>
            automático · Mercado Livre
        </span>
    );
}

// ─── Linha ──────────────────────────────────────────────────────────────────────────
// memo(): sem ele, qualquer estado do painel (uma tecla na busca, uma caixa marcada, uma
// célula salva) redesenhava as ~180 linhas x ~32 colunas. Com as props estáveis acima, só a
// linha que de fato mudou é redesenhada.
const LinhaPainel = memo(function LinhaPainel({ e, selecionada, onToggleSel, lente, colunas = [], ocultas = SEM_OCULTAS, isAdmin, opcoes, valoresPresentes, usuarios, appUrl, fin, finLoaded, fechado, adsLimites = { teto: 3000, alerta1: 1000, alerta2: 2000 }, semanal, ppas, pendencias, aberta, notaEdit, setEditNota, on }) {
    const precisaAcao = e.problema || e.fora_do_prazo || e.status_envio === 'falta_enviar';
    const onb = e.onboarding_progresso;
    const td = 'px-2.5 py-3 align-middle';

    // ── Células por CHAVE de coluna ───────────────────────────────
    // Mapa key→<td>, e não blocos por área concatenados numa ordem fixa: cabeçalho e corpo
    // passam a ser gerados pela MESMA lista de chaves (`colunas`), então a ordem escolhida
    // pelo usuário na Geral vale para os dois e acabou o risco de o cabeçalho dizer uma
    // coisa e a célula mostrar outra.
    const celFin = (k) => <CelulaFinanceira campo={k} fin={fin} finLoaded={finLoaded} td={td} adsLimites={adsLimites} fechado={fechado} />;

    const cel = {
        // Cadastro no sistema (created_at) — read-only, automático; existe mesmo sem ficha.
        // Selo "novo": some depois que alguém editar a empresa ou a ficha (flag `e.novo`).
        data_cadastro: (
            <td className={td}>
                <div className="flex items-center gap-1.5 whitespace-nowrap min-w-[112px]">
                    <span className="text-white/60 text-[12px] tabular-nums">{e.data_cadastro ? fmtDataBR(e.data_cadastro) : '—'}</span>
                    {e.novo && (
                        <span className="rounded-full border border-emerald-400/30 bg-emerald-500/[0.12] px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-emerald-300">novo</span>
                    )}
                </div>
            </td>
        ),
        // Lente Onboarding: dia em que a ficha nasceu pelo "+ Novo Onboarding". Só leitura.
        onb_criado_em: (
            <td className={td}>
                <div className="flex items-center gap-1.5 whitespace-nowrap min-w-[112px]">
                    <span className="text-white/60 text-[12px] tabular-nums">{e.onb_criado_em ? fmtDataBR(e.onb_criado_em) : '—'}</span>
                    {e.novo && (
                        <span className="rounded-full border border-emerald-400/30 bg-emerald-500/[0.12] px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide text-emerald-300">novo</span>
                    )}
                </div>
            </td>
        ),

        // ── Identidade ──
        fase: <td className={td}><div className="min-w-[88px]"><EditSelect e={e} campo="fase" opcoes={opcoes.fase} presentes={valoresPresentes.fase} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corFase} criavel={false} /></div></td>,
        estagio: <td className={td}>{e.estagio ? <span className={cn('text-[11px] font-semibold px-2 py-0.5 rounded-full', corEstagio(e.estagio))}>{e.estagio}</span> : <span className="text-white/20 text-[12px]">—</span>}</td>,
        polo: <td className={td}><div className="min-w-[120px]"><EditSelect e={e} campo="polo" opcoes={opcoes.polo} presentes={valoresPresentes.polo} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} /></div></td>,
        responsavel: (
            <td className={td}>
                {e.impl_id ? (
                    <SelectResponsavel e={e} usuarios={usuarios} onTrocar={on.trocarResponsavel} />
                ) : <span className="text-white/40 text-[12px]">{e.empresa_responsavel_nome ?? '—'}</span>}
            </td>
        ),
        onboarding: (
            <td className={td}>
                {e.impl_id && onb ? (
                    <div className="flex items-center gap-2 min-w-[90px]"><div className="flex-1"><Barra pct={onb.pct} cor={onb.pct === 100 ? '#22c55e' : '#6366f1'} /></div><span className="text-white/40 text-[10px] tabular-nums">{onb.feitos}/{onb.total}</span></div>
                ) : <span className="text-white/20 text-[12px]">—</span>}
            </td>
        ),
        envio: (
            <td className={td}>
                {e.status_envio ? (
                    <div className="flex flex-col gap-0.5">
                        <span className={cn('text-[10px] font-semibold px-1.5 py-0.5 rounded-full border w-fit', STATUS_ENVIO_BADGE[e.status_envio])}>{STATUS_ENVIO_LABELS[e.status_envio]}</span>
                        {!e.link_enviado_em && e.status_envio !== 'concluido' && <button onClick={() => on.marcarEnviado(e)} className="text-emerald-300/70 hover:text-emerald-300 text-[10px] text-left transition">marcar enviado</button>}
                        {e.link_enviado_em && <button onClick={() => on.desfazerEnvio(e)} className="text-white/30 hover:text-white/60 text-[10px] text-left transition">desfazer</button>}
                    </div>
                ) : <span className="text-white/20 text-[12px]">—</span>}
            </td>
        ),

        // ── Acessos ──
        acesso_colaborador: <td className={td}><div className="min-w-[140px]"><EditSelect e={e} campo="acesso_colaborador" opcoes={opcoes.acesso_colaborador} presentes={valoresPresentes.acesso_colaborador} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,
        gmail_colaborador: <td className={td}><div className="min-w-[200px]"><EditText e={e} campo="gmail_colaborador" onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} placeholder="gmail…" wide /></div></td>,
        adman_vinculo: <td className={td}><CelVinculoAdman e={e} /></td>,
        ml_vinculo: <td className={td}><CelVinculoMl e={e} /></td>,
        anuncios_ativos: <td className={cn(td, 'text-right')}><AnunciosAtivosMl leitura={e.anuncios_ativos} className="text-[12px]" /></td>,
        reuniao_onboarding: <td className={td}><div className="min-w-[130px]"><EditSelect e={e} campo="reuniao_onboarding" opcoes={opcoes.reuniao_onboarding} presentes={valoresPresentes.reuniao_onboarding} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,
        canais_faturamento: <td className={td}><CelResposta valor={e.canais_faturamento} curto={CANAIS_CURTO} /></td>,
        data_solicitacao: <td className={td}><div className="min-w-[140px]"><EditDate e={e} campo="data_solicitacao" onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} /></div></td>,

        // ── Produtos & publicação ──
        listagem: <td className={td}><div className="min-w-[150px]"><EditSelect e={e} campo="listagem" opcoes={opcoes.listagem} presentes={valoresPresentes.listagem} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,
        publicacao: <td className={td}><div className="min-w-[130px]"><EditSelect e={e} campo="publicacao" opcoes={opcoes.publicacao} presentes={valoresPresentes.publicacao} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,
        decola: <td className={td}><div className="min-w-[140px]"><EditSelect e={e} campo="decola" opcoes={opcoes.decola} presentes={valoresPresentes.decola} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} />{e.decola_ml_ativo && <SeloDecolaMl />}</div></td>,
        campanha_criada: <td className={td}><EditToggle e={e} campo="campanha_criada" onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} /></td>,
        central_promocao: <td className={td}><div className="min-w-[150px]"><EditSelect e={e} campo="central_promocao" opcoes={opcoes.central_promocao} presentes={valoresPresentes.central_promocao} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} />{e.auto_ml?.central_promocao && <SeloAutomaticoMl titulo={DICA_AUTO_ML.central_promocao} />}</div></td>,
        // Observação escrita pelo CLIENTE no link do Onboarding — somente leitura, como as
        // demais respostas dele. A célula mostra o começo truncado; clicar abre o painel
        // com o texto inteiro (ver CelObs).
        obs_publicacao: <td className={td}><CelObs valor={e.obs_publicacao} empresa={e.nome} /></td>,
        // Opção de jardinagem/otimização marcada pelo CLIENTE no link — somente leitura.
        jardinagem: <td className={td}><CelResposta valor={e.jardinagem} /></td>,

        // ── Logística ──
        contextos_logistica: <td className={td}><div className="min-w-[240px]"><EditText e={e} campo="contextos_logistica" onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} placeholder="anotação…" wide /></div></td>,
        me1: <td className={td}><div className="min-w-[160px]"><EditSelect e={e} campo="me1" opcoes={opcoes.me1} presentes={valoresPresentes.me1} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} />{e.auto_ml?.me1 && <SeloAutomaticoMl titulo={DICA_AUTO_ML.me1} />}</div></td>,
        integracao_me1: <td className={td}><div className="min-w-[170px]"><EditSelect e={e} campo="integracao_me1" opcoes={opcoes.integracao_me1} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} criavel={false} /><OrigemIntegracaoMe1 e={e} /></div></td>,
        integradora: <td className={td}><div className="min-w-[130px]"><EditSelect e={e} campo="integradora" opcoes={opcoes.integradora} presentes={valoresPresentes.integradora} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,
        produtos_perfil: <td className={td}><CelResposta valor={e.produtos_perfil} curto={PERFIL_PRODUTOS_CURTO} /></td>,
        places: <td className={td}><div className="min-w-[150px]"><EditSelect e={e} campo="places" opcoes={opcoes.places} presentes={valoresPresentes.places} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} />{e.auto_ml?.places && <SeloAutomaticoMl titulo={DICA_AUTO_ML.places} />}</div></td>,
        erp: <td className={td}><div className="min-w-[130px]"><EditSelect e={e} campo="erp" opcoes={opcoes.erp} presentes={valoresPresentes.erp} onSave={on.salvarCampo} onCriar={() => on.criarOnboarding(e)} cor={corValor} /></div></td>,

        // ── Financeiro (admin) — uma célula por chave; ver CelulaFinanceira ──
        fin_faturamento: celFin('fin_faturamento'),
        fin_meta:        celFin('fin_meta'),
        fin_pct:         celFin('fin_pct'),
        fin_ads:         celFin('fin_ads'),
        fin_status:      celFin('fin_status'),

        // ── Ações ──
        __acoes__: (
            <td className={td}>
                <div className="flex items-center gap-1.5 whitespace-nowrap">
                    <button onClick={() => on.toggleProblema(e)} title={e.problema ? 'Alternar problema' : 'Marcar problema'}
                        className={cn('p-1.5 rounded-lg transition', e.problema ? 'text-red-300 bg-red-500/10 hover:bg-red-500/20' : 'text-white/40 hover:text-red-300 hover:bg-white/[0.06]')}><ShieldAlert size={13} /></button>
                    {e.impl_id ? (
                        <Link href={route('mlb.implementacao.ficha', e.impl_id)} className="inline-flex items-center gap-1 px-2 py-1.5 rounded-lg bg-white/[0.05] hover:bg-white/[0.1] text-white/60 hover:text-white text-[11px] transition" title="Abrir ficha completa (página inteira)"><FileText size={12} /></Link>
                    ) : (
                        <button onClick={() => on.criarOnboarding(e)} className="inline-flex items-center gap-1 px-2 py-1.5 rounded-lg bg-white/[0.05] hover:bg-white/[0.1] text-white/60 hover:text-white text-[11px] transition" title="Criar ficha de onboarding"><FilePlus2 size={12} /></button>
                    )}
                    <button onClick={() => on.arquivar(e)} title="Arquivar (sai do painel; não conta em nada — reversível)"
                        className="p-1.5 rounded-lg text-white/40 transition hover:text-amber-300 hover:bg-white/[0.06]"><Archive size={13} /></button>
                </div>
            </td>
        ),
    };

    return (
        <>
            <tr className={cn('border-b border-white/[0.05] transition-colors hover:bg-white/[0.025]', aberta && 'bg-white/[0.04]', selecionada && 'bg-ecf-yellow/[0.05]')}>
                {/* Seleção (congelada à esquerda) */}
                <td className="sticky left-0 z-10 bg-ecf-card px-3 py-3 align-middle">
                    <button type="button" onClick={(ev) => onToggleSel(e.id, ev.shiftKey)} title="Selecionar (Shift = intervalo)" className="align-middle">
                        <CaixaSel state={selecionada ? 'on' : 'off'} />
                    </button>
                </td>
                {/* Empresa (congelada à esquerda) */}
                <td className={cn('sticky left-10 z-10 bg-ecf-card px-3 py-3 align-middle', precisaAcao && 'border-l-2 border-l-amber-500/60')}>
                    <div className="flex items-start gap-2.5">
                        <button onClick={() => on.toggleExpandir(e)} className="mt-0.5 text-white/25 hover:text-white transition shrink-0" title="Detalhes">
                            {aberta ? <ChevronDown size={15} /> : <ChevronRight size={15} />}
                        </button>
                        <div className="min-w-0 flex-1">
                            <div className="flex items-center gap-2 flex-wrap">
                                {/* Nome editável inline (lápis no hover). Com ficha, o nome segue abrindo a visão rápida. */}
                                <NomeEmpresaCell
                                    e={e}
                                    onSalvar={on.salvarNome}
                                    onAbrir={e.impl_id ? on.verEmpresa : null}
                                    titulo="Ver (visão rápida do onboarding)"
                                    className="text-white text-[13.5px] font-semibold truncate max-w-[220px]"
                                />
                                <CustIdCell e={e} onSalvar={on.salvarCustId} />
                                {/* Fase SEMPRE visível, em qualquer lente — ver TagFase. */}
                                <TagFase fase={e.fase} polo={e.polo} />
                                {/* Roxo (cor do status Problema no donut) = problema que tira da meta. */}
                                {e.problema && (
                                    <span
                                        className={cn('inline-flex items-center gap-0.5 text-[9px] font-semibold px-1.5 py-0.5 rounded-full border',
                                            e.problema_desconsidera_meta
                                                ? 'text-purple-200 bg-purple-500/10 border-purple-500/25'
                                                : 'text-red-300 bg-red-500/10 border-red-500/20')}
                                        title={`${e.problema_nota ?? 'Problema'}${e.problema_desconsidera_meta ? ' — desconsiderada da meta' : ' — continua contando pra meta'}`}>
                                        <ShieldAlert size={9} /> problema{e.problema_desconsidera_meta ? ' · fora da meta' : ''}
                                    </span>
                                )}
                                {e.fora_do_prazo && <span className="text-[9px] font-semibold px-1.5 py-0.5 rounded-full text-red-300 bg-red-500/10 border border-red-500/20">fora do prazo</span>}
                                {e.ads_desligado && <span className="inline-flex items-center gap-0.5 text-[9px] px-1.5 py-0.5 rounded-full text-white/50 bg-white/[0.05] border border-white/10" title="ADS desligado"><MegaphoneOff size={9} /> ads off</span>}
                                {!e.impl_id && <span className="text-[9px] px-1.5 py-0.5 rounded-full text-amber-200/70 bg-amber-500/[0.08] border border-amber-500/20" title="Sem ficha de onboarding">sem ficha</span>}
                            </div>
                            {/* A fase virou tag fixa acima; aqui sobra o polo, e só quando a
                                coluna Polo não está na tela (na Geral ela é coluna). */}
                            {e.polo && !colunas.includes('polo') && (
                                <div className="text-[11px] mt-1 text-white/35">{e.polo}</div>
                            )}
                        </div>
                    </div>
                </td>

                {/* Colunas: a MESMA lista de chaves que montou o cabeçalho. Ordem e
                    visibilidade personalizadas na Geral valem aqui sem nenhum ajuste. */}
                {colunas.map((k) => (
                    <Fragment key={k}>
                        {/* Só em edição: coluna marcada p/ ocultar aparece apagada, para a amostra
                            mostrar como a grade vai ficar depois de salvar. */}
                        {ocultas.has(k)
                            ? <td className={cn(td, 'text-center text-[12px] text-white/15')}>·</td>
                            : (cel[k] ?? <td className={td} />)}
                    </Fragment>
                ))}
            </tr>

            {/* Drawer (detalhe pesado sob demanda) */}
            {aberta && (
                <tr className="bg-white/[0.02]">
                    {/* colSpan alto: o navegador limita ao total real de colunas (Geral, com
                        as 2 congeladas, chega a 39 desde a coluna "Vínculo Adman"). */}
                    <td colSpan={48} className="p-0">
                        {/* A célula tem a largura da tabela inteira; o conteúdo fica preso à
                            parte VISÍVEL da caixa rolável (sticky + largura medida em
                            refCaixaTabela), então a gaveta não rola para o lado com as colunas. */}
                        <div className="sticky left-0 px-5 py-4 space-y-4" style={{ width: 'var(--painel-largura-visivel, 100%)' }}>
                            <div className="grid grid-cols-1 lg:grid-cols-3 gap-4">
                                {/* Problema */}
                                <div className="rounded-xl border border-white/[0.06] bg-white/[0.02] p-3">
                                    <h4 className="text-white/60 text-[11px] font-semibold uppercase tracking-wider mb-2 flex items-center gap-1.5"><ShieldAlert size={12} /> Problema</h4>
                                    {e.problema ? (
                                        <div className="space-y-2">
                                            <textarea value={notaEdit ?? e.problema_nota ?? ''} onChange={(ev) => setEditNota((s) => ({ ...s, [e.id]: ev.target.value }))} rows={2} placeholder="Descreva o problema…"
                                                className="w-full rounded-lg border border-white/[0.08] bg-white/[0.03] text-white text-[12px] p-2 outline-none focus:border-ecf-yellow/40" />
                                            {/* Decide se ESTE problema tira a empresa da meta. Desmarcado (padrão)
                                                ela continua contando em No alvo / Em progresso / Não. */}
                                            <label className="flex items-start gap-2 cursor-pointer select-none rounded-lg bg-white/[0.02] border border-white/[0.06] p-2">
                                                <input type="checkbox" checked={e.problema_desconsidera_meta === true}
                                                    onChange={(ev) => on.alternarMeta(e, ev.target.checked)}
                                                    className="mt-0.5 h-3.5 w-3.5 rounded border-white/20 bg-transparent accent-purple-500" />
                                                <span className="text-[11px] leading-snug">
                                                    <span className="text-white/70 font-semibold">Desconsiderar da meta</span>
                                                    <span className="block text-white/35">
                                                        {e.problema_desconsidera_meta
                                                            ? 'Fica no status Problema e sai da meta do polo.'
                                                            : 'Segue contando pra meta (No alvo / Em progresso / Não).'}
                                                    </span>
                                                </span>
                                            </label>
                                            <div className="flex items-center gap-2">
                                                <button onClick={() => on.salvarNota(e)} className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-ecf-yellow/10 text-ecf-yellow text-[11px] font-semibold hover:bg-ecf-yellow/20 transition"><Pencil size={11} /> Salvar nota</button>
                                                <button onClick={() => on.removerProblema(e)} className="inline-flex items-center gap-1 px-2 py-1 rounded-lg bg-white/[0.04] text-white/50 text-[11px] hover:text-red-300 transition"><Trash2 size={11} /> Remover</button>
                                            </div>
                                        </div>
                                    ) : (
                                        // Duas portas de entrada: o problema comum (continua na meta) e o
                                        // que desconsidera. A escolha é feita no ato de marcar.
                                        <div className="flex flex-col gap-1.5 items-start">
                                            <button onClick={() => on.toggleProblema(e, false)} className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-white/[0.04] text-white/60 text-[12px] hover:text-red-300 hover:bg-red-500/10 transition"><ShieldAlert size={12} /> Marcar problema <span className="text-white/30">· conta pra meta</span></button>
                                            <button onClick={() => on.toggleProblema(e, true)} className="inline-flex items-center gap-1.5 px-2.5 py-1.5 rounded-lg bg-purple-500/[0.08] text-purple-200/80 text-[12px] hover:bg-purple-500/[0.16] transition"><ShieldAlert size={12} /> Marcar e tirar da meta</button>
                                        </div>
                                    )}
                                    {e.contexto && <p className="text-white/35 text-[11px] mt-2 italic">Contexto: {e.contexto}</p>}
                                </div>
                                {/* Links */}
                                <div className="rounded-xl border border-white/[0.06] bg-white/[0.02] p-3">
                                    <h4 className="text-white/60 text-[11px] font-semibold uppercase tracking-wider mb-2 flex items-center gap-1.5"><Link2 size={12} /> Links</h4>
                                    {e.token ? (
                                        <div className="flex flex-col gap-1.5">
                                            <a href={`${appUrl}/implementacao/${e.token}`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 text-[12px] text-sky-300 hover:text-sky-200 transition"><ExternalLink size={12} /> Workspace do cliente</a>
                                            <a href={`${appUrl}/implementacao/${e.token}/publicador`} target="_blank" rel="noopener noreferrer" className="inline-flex items-center gap-1.5 text-[12px] text-sky-300 hover:text-sky-200 transition"><BookUser size={12} /> Visão do publicador</a>
                                            {e.link_enviado_em && <span className="text-white/30 text-[10px] mt-1">Enviado por {e.link_enviado_por ?? '—'} em {e.link_enviado_em}</span>}
                                        </div>
                                    ) : <p className="text-white/30 text-[12px]">Sem ficha — crie o onboarding para gerar os links.</p>}
                                </div>
                                {/* Semanal (admin) */}
                                {isAdmin && (
                                    <div className="rounded-xl border border-white/[0.06] bg-white/[0.02] p-3">
                                        <h4 className="text-white/60 text-[11px] font-semibold uppercase tracking-wider mb-2 flex items-center gap-1.5"><Wallet size={12} /> Semanal do mês</h4>
                                        {!e.cust_id ? <p className="text-white/30 text-[12px]">Sem cust_id.</p>
                                            : semanal?.loading ? <p className="text-white/30 text-[12px] inline-flex items-center gap-1.5"><RefreshCw size={12} className="animate-spin" /> Carregando…</p>
                                            : semanal?.erro ? <p className="text-red-300/70 text-[12px]">Falha ao buscar.</p>
                                            : semanal ? <SparkSemanal semanas={semanal.semanas ?? []} total={semanal.total ?? 0} totalAds={semanal.totalAds ?? 0} fechado={fechado} />
                                            : <p className="text-white/30 text-[12px]">Abrindo…</p>}
                                    </div>
                                )}
                            </div>
                            {/* PPAs gerados para a empresa (PPA Polos + carteira, se vinculada) */}
                            <PpasDaEmpresa estado={ppas} />
                            {/* Histórico das pendências do Analista de Conta (TKT-0035) */}
                            <PendenciasContaDaEmpresa estado={pendencias} />
                        </div>
                    </td>
                </tr>
            )}
        </>
    );
});
LinhaPainel.displayName = 'LinhaPainel';

// ─── Célula financeira por CHAVE (admin, read-only) ─────────────────────────
function CelulaFinanceira({ campo, fin, finLoaded, td, adsLimites = { teto: 3000, alerta1: 1000, alerta2: 2000 }, fechado = false }) {
    const dir = FIN_ALIGN_RIGHT.includes(campo);
    // Estados "carregando"/"sem dado" eram UM <td colSpan={5}> — isso só vale enquanto as
    // cinco colunas forem vizinhas, garantia que a ordem personálizavel da Geral desfez.
    // Agora a mensagem fica na coluna de Faturamento e as demais mostram "—" (o texto
    // inteiro vai no title, então nada de informação se perde).
    const vazio = (texto, title) => (
        <td className={cn(td, dir && 'text-right')}><span className="text-white/20 text-[12px]" title={title}>{texto ?? '—'}</span></td>
    );

    if (!finLoaded) {
        if (campo !== 'fin_faturamento') return vazio();
        return <td className={cn(td, 'text-right')}><span className="text-white/25 text-[12px] inline-flex items-center gap-1.5"><RefreshCw size={11} className="animate-spin" /> carregando…</span></td>;
    }
    if (!fin) return vazio(campo === 'fin_faturamento' ? 'sem dado' : '—', 'Sem dado financeiro (não ativo / sem sync)');

    if (fin.tipo === 'm1') {
        if (campo === 'fin_faturamento') return <td className={cn(td, 'text-right')}><span className="text-white/80 text-[12px] tabular-nums">{formatCurrency(fin.faturamento ?? 0)}</span></td>;
        if (campo === 'fin_status') return <td className={td}>{fin.faturando ? <span className="inline-flex items-center gap-1 text-[10px] font-semibold text-emerald-300"><Sparkles size={10} /> Pronto p/ M2</span> : <span className="text-white/30 text-[11px]">M1 — não fatura</span>}</td>;
        return vazio();
    }

    if (campo === 'fin_faturamento') return (
        <td className={cn(td, 'text-right')}>
            <span className="inline-flex items-center justify-end gap-1.5">
                {/* Lançado à mão no Faturamento Polos (a Adman não tem dado do mês). */}
                {fin.faturamento_fonte === 'manual' && <SeloFonteFaturamento empresa={fin} />}
                <span className="text-white/90 text-[12px] font-semibold tabular-nums">{formatCurrency(fin.faturamento ?? 0)}</span>
            </span>
        </td>
    );
    if (campo === 'fin_meta') return <td className={cn(td, 'text-right text-white/40 text-[12px] tabular-nums')}>{formatCurrency(fin.meta ?? 0)}</td>;
    if (campo === 'fin_pct') {
        const cor = fin.pct >= 100 ? '#22c55e' : fin.pct > 0 ? '#ffe600' : '#ef4444';
        return <td className={cn(td, 'text-right')}><span className="text-[12px] font-semibold tabular-nums" style={{ color: cor }}>{fmtPct(fin.pct)}</span></td>;
    }
    if (campo === 'fin_ads') {
        // ADS: MESMA coluna de /polos/empresas — barra do gasto vs teto/empresa, cor por
        // limiar (corAds), com o teto visível. Mês fechado não tem fonte de ADS → "—".
        const ads    = fin.ads ?? 0;
        const adsPct = Math.min(ads / (adsLimites.teto || 3000) * 100, 100);
        return (
            <td className={td}>
                {fechado ? (
                    <span className="text-white/20 text-[12px]" title="ADS só é apurado no mês corrente">—</span>
                ) : (
                    <div className="flex items-center gap-2">
                        <div className="w-24 h-1.5 rounded-full bg-white/[0.08] overflow-hidden">
                            <div className="h-full rounded-full" style={{ width: `${adsPct}%`, background: corAds(ads, adsLimites) }} />
                        </div>
                        <span className="text-white/40 text-xs tabular-nums whitespace-nowrap">
                            {formatCurrency(ads)} <span className="text-white/20">/ {formatCurrency(adsLimites.teto)}</span>
                        </span>
                    </div>
                )}
            </td>
        );
    }
    return <td className={td}><StatusBadge status={fin.status} /></td>;
}
