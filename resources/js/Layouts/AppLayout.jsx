import { Head, Link, usePage, router } from '@inertiajs/react';
import { useState, useEffect, useMemo, useRef, useCallback } from 'react';
import {
    LayoutDashboard, Building2, Users, CalendarCheck, CalendarDays,
    Star, Target, FileText, ChevronLeft, ChevronRight, ChevronDown,
    LogOut, User, Menu, X, Trophy, Briefcase, ShieldCheck,
    BarChart2, LineChart, PlusCircle, Clock, ClipboardCheck, LayoutList, Store, ShoppingCart, BookOpen, FolderKanban, SlidersHorizontal,
    AlertTriangle, ListChecks, FileBarChart, Banknote, Package2, ScrollText,
    Code2, Crown, Shield, Send, Link2, TrendingUp, Settings, Inbox, PieChart, EyeOff,
    FileSignature, PencilLine,
    MessageSquareText, UsersRound, Ticket, Megaphone, Zap, Truck, UserCog, BadgePercent,
} from 'lucide-react';
import { cn } from '@/lib/utils';
import { itemOcultoPorPapel } from '@/lib/visibilidadeMenu';
import NotificationBell from '@/Components/NotificationBell';
import AvisoTicketRespondido from '@/Components/Chamados/AvisoTicketRespondido';
import ThemeToggle from '@/Components/ThemeToggle';
import { useModoTvLigado } from '@/hooks/useModoTv';

/**
 * Árvore de navegação com suporte a grupos colapsáveis.
 * Cada entrada é UM item de topo (link direto) OU um grupo { group, icon, children }.
 * Regras de gating (permission/excludeRoles) são idênticas ao array plano anterior.
 *
 * Grupo especial "Empresas": o header navega para companies.index ao clicar no label,
 * mas o chevron expande/recolhe os filhos independentemente.
 */
const NAV_TREE = [
    // ══════════════════════════════════════════════════════════════════════════
    // Phase 56 v13.0 — Reorganização Multi-Marketplace
    //
    // Grupo Mercado Livre (aberto por default via `defaultOpen`) consolida
    // Performance + Polos num unico agrupamento achatado. Items topo Shopee/
    // Amazon com badge estatico apontam pro stub /em-desenvolvimento. Grupo
    // Publicacao (renomeado singular) fica FORA da pasta ML por ser setor
    // transversal (atende todos marketplaces). Grupo Polos velho foi absorvido
    // pelo grupo ML — nao existe mais como grupo separado.
    //
    // Sub-grupos aninhados nao foram implementados (decisao locked em
    // 56-CONTEXT.md) — divider tipo `{ divider: 'Polos' }` faz a separacao
    // visual dentro dos children do grupo.
    // ══════════════════════════════════════════════════════════════════════════
    // ── Dashboard ECF (topo — agregado da empresa toda através de marketplaces) ─
    // Ajuste pós-UAT Phase 58: ECF Dashboard sai do grupo Mercado Livre e vira
    // item de topo (dashboard da empresa englobando TODOS os marketplaces —
    // ML/Shopee/Amazon). Renomeado de "ECF Consolidado" para "ECF Dashboard".
    // Ajuste pós-UAT 2: page: 'Dashboard/EcfShell' (não mais 'Dashboard/Admin')
    // para que active-state do sidebar diferencie de /dashboard/mercadolivre.
    // Ajuste pós-UAT 3 (2026-07-07): admin-only — Analista/Estrategista/Líder
    // não devem ver esse item; carteira própria é a fonte deles.
    { label: 'ECF Dashboard', routeName: 'ecf.dashboard', page: 'Dashboard/EcfShell', icon: PieChart, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },

    // ── Grupo: Gestão ECF (transversal — Phase 93 v17.0) ────────────────────
    // Carteira, Desempenho e Metas atendem multi-marketplace (ML + Shopee) e
    // multi-serviço — não são específicos do Mercado Livre, então saem do
    // grupo ML e viram um grupo próprio. Fica logo abaixo de "ECF Dashboard"
    // e acima de "Mercado Livre" (D-93-01). Aberto por default (D-93-03) por
    // ser onde analista/estrategista vivem. Ver plano canônico
    // `plano-carteira-desempenho-multi-servico.md` §5 "Ajustar menu".
    // Empresas PERMANECE no grupo Mercado Livre (decisão do plano canônico —
    // não movida aqui, ver comentário no grupo ML abaixo).
    {
        group: 'Gestão ECF',
        icon: FolderKanban,
        defaultOpen: true,
        children: [
            { label: 'Carteira',   routeName: 'portfolio.own',     page: 'Portfolio', icon: Briefcase, permission: 'core.carteira' },
            // matchUrl: /publicacao/desempenho renderiza a MESMA page 'Performance/Index'
            // (indexPublicacao -> indexPolos), entao o casamento por componente acendia
            // este item junto com o 'Desempenho' do grupo Publicacao. Desempate por path.
            { label: 'Desempenho', routeName: 'performance.index', page: ['Performance/Index', 'Performance/Show', 'Desempenho/Configuracao'], matchUrl: ({ path }) => path === '/performance' || path.startsWith('/performance/') || path.startsWith('/performance?') || path.startsWith('/desempenho/configuracao'), icon: Trophy, permission: 'core.performance' },
            { label: 'Metas',      routeName: 'goals.index',       page: 'Goals',     icon: Target,    permission: 'core.metas' },
            // Auditoria de bônus (item 3/4 · 2026-07-21) — admin-only. Gate por
            // excludeRoles (mesmo padrão da Configuração NPS): esconde de todos
            // os papéis não-admin. A rota também é protegida por role:admin.
            { label: 'Auditoria de bônus', routeName: 'desempenho.auditoria-bonus', page: 'Desempenho/Auditoria', icon: Shield, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            // Fase 107 — Relatório de bonificação (admin-only, mesmo gate da Auditoria).
            { label: 'Relatório de bonificação', routeName: 'desempenho.relatorio-bonificacao', page: 'Desempenho/RelatorioBonificacao', icon: FileBarChart, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            // Fase 136 — Métricas manuais (admin-only, mesmo gate dos dois acima).
            // `excludeRoles` só ESCONDE o item; a autorização real é o role:admin
            // da rota mais o authorize() do StoreMetricaManualRequest.
            { label: 'Métricas manuais', routeName: 'desempenho.metricas-manuais.index', page: 'Desempenho/MetricasManuais', icon: PencilLine, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
        ],
    },

    {
        group: 'Mercado Livre',
        icon: Store,
        iconSrc: '/images/mercado-livre-87.svg',
        defaultOpen: true,
        children: [
            // ── Secao Performance ─────────────────────────
            // Ajuste pós-UAT Phase 58: dentro do grupo ML, item chama-se "Dashboard"
            // (contexto do grupo já implica Mercado Livre). Rota legacy `dashboard`
            // segue registrada para deep links (CONTEXT §5).
            // Ajuste UAT 2026-07-07: page virou array porque admin renderiza
            // Dashboard/Admin e analista/estrategista renderiza Performance/
            // Dashboard (branching no controller). Ambos devem highlightar
            // este item quando na rota /dashboard/mercadolivre.
            { label: 'Dashboard', routeName: 'mercadolivre.dashboard', page: ['Dashboard/Admin', 'Performance/Dashboard'], icon: LayoutDashboard, permission: 'core.dashboard' },
            // Phase 93 v17.0: Desempenho, Carteira e Metas foram movidos para o
            // grupo transversal "Gestão ECF" (acima) — atendem ML + Shopee, não
            // são exclusivos deste grupo. Empresas permanece aqui (decisão do
            // plano canônico — pergunta em aberto D-93, ver 93-01-PLAN.md).
            { label: 'Empresas',    routeName: 'companies.index',     page: 'Companies',    icon: Building2,       permission: 'core.empresas' },
            { label: 'Sugadores',   routeName: 'sugadores.index',     page: 'Sugadores',    icon: AlertTriangle,   permission: 'core.sugadores', showBadge: 'sugadores_pendentes' },
            { label: 'PPA',         routeName: 'ppa.index',           page: 'Ppa',          icon: FileText,        permission: 'core.ppa' },
            // Planejador FULL (15/10/2026): reposição do estoque no Fulfillment com dados da API do ML.
            // Sem permission: aberto a todos os logados (decisão de produto).
            { label: 'Planejador FULL', routeName: 'planejador-full.index', page: ['PlanejadorFull/Index', 'PlanejadorFull/Show'], icon: Truck },
            // ── Separator visual: Performance | Dados Estrategicos ─────
            // Feedback UAT 2026-07-03: dados vem do ECF Drive (fonte ML-only na
            // pratica), entao Dados Estrategicos e ML-especifico. Movido pra
            // dentro do grupo ML no lugar de ficar como grupo separado.
            { divider: 'Dados Estratégicos' },
            // ── Secao Dados Estrategicos ──────────────────
            // Phase 24 — Painel Executivo Carteira ECF (admin only)
            { label: 'Painel Executivo',        routeName: 'painel-executivo.index', page: 'PainelExecutivo',     icon: LineChart,      excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            // Phase 27 — Concentracao e Forecast 90d (admin only)
            { label: 'Concentração e Previsão', routeName: 'concentracao.index',    page: 'Concentracao',        icon: TrendingUp,     excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            // Phase 23 — Alertas Estrategicos (signals ECF Drive)
            { label: 'Alertas Estratégicos',    routeName: 'alertas.index',          page: 'AlertasEstrategicos', icon: AlertTriangle,  showBadge: 'alertas_criticos_count', excludeRoles: ['publicador', 'analista', 'gestor', 'lider'] },
            { label: 'Grants',                  routeName: 'grants.index',           page: 'Grants',              icon: ShieldCheck,    permission: 'core.grants' },
            // ── Separator visual: Dados Estrategicos | Polos ─────
            { divider: 'Polos' },
            // ── Secao Polos ───────────────────────────────
            // Painel Polos: aba unificada (operacional + financeiro admin-only) — quick 260630-edm.
            // Gate por permission (NÃO excludeRoles: bug conhecido esconde itens de admin com cargo de publicação).
            { label: 'Painel Polos',      routeName: 'mlb.polos-painel',        page: 'Polos/Painel',      icon: LayoutDashboard, permission: 'mlb.projetos' },
            // TKT-0047: "Onboarding" e "Empresas Polos" saíram do menu. As telas continuam no ar
            // (/mlb/implementacao e /mlb/polos-empresas) para links antigos e para a ficha; o
            // "+ Novo Onboarding" foi para o topo do Painel Polos.
            // PPA Polos (quick 260805-dzu): mesmo módulo do PPA de carteira, só com as
            // empresas POLOS. page 'Polos/Ppa' não colide com o item PPA (page 'Ppa'),
            // que casa por prefixo do nome do componente.
            { label: 'PPA Polos',         routeName: 'mlb.polos-ppa.index',     page: 'Polos/Ppa',          icon: FileText,   permission: 'mlb.projetos' },
            // Gate por permission dedicada mlb.faturamento_polos (concedida ao setor Polos).
            // Antes era excludeRoles admin-only; migrado p/ liberar o setor Polos ver o financeiro.
            { label: 'Faturamento Polos', routeName: 'polos.index',             page: 'Polos/Index',        icon: PieChart,   permission: 'mlb.faturamento_polos' },
            // Fila de revisão quinzenal por responsável (TKT-0027). Mesmo gate do Faturamento:
            // a fila mostra faturamento e bônus e grava comentário lá.
            { label: 'Fila de revisão',   routeName: 'mlb.polos-painel.fila',   page: 'Polos/Fila',         icon: ClipboardCheck, permission: 'mlb.faturamento_polos' },
            // Conferência de CP (TKT-0056): agenda semanal da Central de Promoções por carteira.
            // Mesmo gate da Fila de revisão.
            { label: 'Conferência de CP', routeName: 'mlb.polos-painel.conferencia-cp', page: 'Polos/ConferenciaCp', icon: BadgePercent, permission: 'mlb.faturamento_polos' },
            // Analista de Conta (TKT-0035): quem opera (mlb.analista_conta) e quem encaminha pela
            // fila de revisão, que acompanha o que pediu. O papel não dá o Faturamento Polos.
            { label: 'Analista de Conta', routeName: 'mlb.polos-painel.analista-conta', page: 'Polos/AnalistaConta', icon: UserCog, permission: ['mlb.analista_conta', 'mlb.faturamento_polos'] },
            // Relatório diário (TKT-0056): previsto x feito por pessoa. Da gestão — admin ou líder,
            // o mesmo gate do Acompanhamento do Analista de Conta (admin tem todas as permissões).
            { label: 'Relatório diário',  routeName: 'mlb.polos-painel.relatorio-diario', page: 'Polos/RelatorioDiario', icon: CalendarCheck, permission: 'lideranca.dashboard_setor' },
        ],
    },

    // ── Item de topo: Publicador (Fase 172 v24.0 — Publicador, Etapa 1) ─────
    // Módulo transversal (Publicação/Polos/Incubadora entram pelo mesmo
    // lugar, o programa é o filtro) — fica FORA do grupo "Mercado Livre" e
    // fora do grupo de setor "Publicação", que continua existindo com seu
    // próprio nome (decisão 1 do DECISOES.md). Gate por `permission`, não
    // `excludeRoles` (bug conhecido, ver itemOcultoPorPapel/comentário na
    // itemVisivel abaixo — esconderia o item de admin com cargo de
    // publicação). Decisão explícita do usuário nesta fase: o item nasce
    // visível direto para quem tem `mlb.anunciar` (hoje só admin, via
    // effectivePermissions()), SEM depender do toggle "ocultar módulo" do
    // Controle Dev — a spec original (ETAPA-1-navegacao.md §2) pedia
    // escondê-lo até a liberação, mas isso foi sobreposto aqui. `page` como
    // array cobre as seis telas do módulo (tela A, Produtos/Editor/
    // Alavancas do Publicador novo, Meus Anúncios, Em massa, Histórico e o
    // assistente antigo) — nenhuma colide por prefixo com o grupo
    // "Publicação" abaixo ('Mlb/Publicacoes', 'Mlb/Empresas', 'Mlb/
    // Historico', 'Mlb/Metas' etc. começam com letra diferente logo após
    // o prefixo comum 'Mlb/Publica'/'Mlb/'; a barra final de
    // 'Mlb/Publicador/' é o que evita colisão com páginas futuras daquele
    // mesmo namespace, não com 'Mlb/Publicacoes').
    {
        label: 'Publicador',
        routeName: 'mlb.anuncios.index',
        page: ['Mlb/AnunciosEmpresas', 'Mlb/Publicador/', 'Mlb/MeusAnuncios', 'Mlb/AnunciarMassa', 'Mlb/AnunciosHistorico', 'Mlb/AnunciarML'],
        icon: Megaphone,
        permission: 'mlb.anunciar',
    },

    // ── Item de topo: tarefas pós-publicação (09/10/2026) ─────────────────
    // "Publicados aguardando alavancas": gate pela chave PRÓPRIA `mlb.alavancas`
    // (admin tem todas) — quem usa as alavancas pode não ser admin nem ter o
    // Publicador. O badge conta as abertas que são minhas ou de ninguém
    // (`tarefas_alavancas`, HandleInertiaRequests).
    {
        label: 'Aguardando alavancas',
        routeName: 'mlb.anuncios.publicador.tarefas.index',
        page: 'Mlb/Publicador/Tarefas',
        icon: Zap,
        permission: 'mlb.alavancas',
        showBadge: 'tarefas_alavancas',
    },

    // ── Stubs marketplaces em desenvolvimento (Phase 58 v13.0) ──────────────
    // Ajuste pós-UAT Phase 59: apontam pras rotas dedicadas /dashboard/shopee
    // e /dashboard/amazon (Phase 58 DASH-03) que renderizam ShopeeShell.jsx
    // e AmazonShell.jsx. Antes ambos apontavam pra em-desenvolvimento com
    // page: 'EmDesenvolvimento' idêntico — o que fazia isActive() casar os
    // dois simultaneamente. Agora cada um tem page própria.
    // Badge estatico "Em breve" via `badgeText` (distinto de `showBadge`).
    // Phase 75 Plan 75-05 (DEC-3) — o stub de topo "Shopee — Em breve" virou um
    // grupo real (espelhando "Mercado Livre"). Filho "Empresas" gate por
    // permission:shopee.empresas (admin + Setor Shopee); o Dashboard segue como
    // stub "Em breve" (rota shopee.dashboard já existe). itemVisivel() esconde
    // "Empresas" de quem não tem a key e o grupo some se nenhum filho for visível.
    {
        group: 'Shopee',
        icon: ShoppingCart,
        iconSrc: '/images/shopee-icon.svg',
        children: [
            { label: 'Empresas',  routeName: 'shopee.empresas.index', page: 'Shopee/Empresas',      icon: Building2,       permission: 'shopee.empresas' },
            { label: 'Dashboard', routeName: 'shopee.dashboard',      page: 'Dashboard/ShopeeShell', icon: LayoutDashboard, badgeText: 'Em breve' },
        ],
    },
    {
        label: 'Amazon',
        routeName: 'amazon.dashboard',
        page: 'Dashboard/AmazonShell',
        icon: Package2,
        iconSrc: '/images/icons8-amazon.svg',
        badgeText: 'Em breve',
    },

    // ── Itens de topo (setores transversais) ────────────────────────────────
    // Feedback UAT 2026-07-03: grupo "Dados Estrategicos" que ficava aqui foi
    // movido pra dentro do grupo Mercado Livre (secao ML-especifica — dados
    // vem do ECF Drive que hoje serve so ML).
    // Phase 37 Plan 37-07 (REQ-37-09) — item "Serviços" removido do nivel raiz;
    // movido para dentro do grupo Comercial abaixo.
    // Phase 56 v13.0: Dashboard, Carteira, Empresas, Reunioes, Metas, PPA,
    // Sugadores, Desempenho movidos pra dentro do grupo Mercado Livre.
    // Autenticadores 2FA — cofre dos códigos TOTP das contas operadas pela ECF.
    // Sem `permission`/`excludeRoles`: visível a TODOS os colaboradores logados
    // (decisão de produto); o controle é o log de auditoria (visualização/cópia).
    { label: 'Autenticadores 2FA',  routeName: 'autenticadores.index',    page: 'Autenticadores/Index', icon: ShieldCheck },
    { label: 'Usuários',            routeName: 'users.index',             page: 'Users',            icon: Users,        permission: 'core.usuarios' },
    { label: 'Setores',             routeName: 'admin.setores.index',     page: 'Admin/Setores',    icon: Shield,       permission: 'sistema.setores' },
    // Feedback UAT 2026-07-03: Reunioes eh transversal (nao especifica de ML),
    // fica como item topo acima de "Enviar notificacao".
    // Agenda (16/09/2026): o Google Agenda de cada um com os eventos dos
    // onboardings. Mesma permissão de Reuniões, por decisão do negócio.
    { label: 'Agenda',              routeName: 'agenda.index',            page: 'Agenda',           icon: CalendarDays,  permission: 'core.reunioes' },
    { label: 'Reuniões',            routeName: 'meetings.index',          page: 'Meetings',         icon: CalendarCheck, permission: 'core.reunioes' },
    { label: 'Enviar notificação',  routeName: 'notificacoes.nova',       page: 'Notificacoes/Nova', icon: Send,        permission: 'notificacoes.criar' },
    // ── Grupo: NPS ───────────────────────────────────────────────────────────
    // Phase 32 — Plan 02: NPS vira grupo com sub-item "Configuração NPS" (admin only).
    // Phase 32 — Plan 04: sub-item "Emails enviados" (admin only) adicionado.
    {
        group: 'NPS',
        icon: Star,
        permission: 'core.nps',
        children: [
            { label: 'Pesquisas',        routeName: 'nps.index',                  page: 'Nps/Index',           icon: Star,     permission: 'core.nps' },
            { label: 'Configuração NPS', routeName: 'nps.configuracao.index',     page: 'Nps/Configuracao',    icon: Settings, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            { label: 'Envio automático', routeName: 'nps.envio-automatico.index', page: 'Nps/EnvioAutomatico', icon: Send,     excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            { label: 'Emails enviados',  routeName: 'nps.emails-enviados.index',  page: 'Nps/EmailsEnviados',  icon: Inbox,    excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
        ],
    },

    // ── Item de topo: Tickets — qualquer pessoa pede ajuda ao time dev ───
    { label: 'Tickets', routeName: 'chamados.index', page: 'Chamados', icon: Ticket, authFlag: 'tickets' },

    // ── Item de topo: Meu Setor (líder; admin excluído por ter visão global) ─
    { label: 'Meu Setor', routeName: 'lideranca.index', page: 'Lideranca', icon: Crown, permission: 'lideranca.dashboard_setor', excludeRoles: ['admin'] },

    // ── Grupo: Dev ──────────────────────────────────────────────────────────
    {
        group: 'Dev',
        icon: Code2,
        children: [
            // Demandas Dev — admin ou quem tem demanda atribuída (flag do HandleInertiaRequests).
            { label: 'Demandas Dev',   routeName: 'dev.demandas.index',  page: 'Dev/Demandas/Index',  icon: ListChecks, authFlag: 'demandas_dev' },
            { label: 'Log',            routeName: 'activity-log.index',  page: 'ActivityLog',        icon: ScrollText, permission: 'sistema.activity_log' },
            { label: 'Desenvolvimento', routeName: 'dev.desenvolvimento', page: 'Dev/Desenvolvimento', icon: Code2,     permission: 'sistema.desenvolvimento' },
            // Phase 42 D-02 / REQ-42-07: item de UI de onboarding (Plan 41-05) removido daqui.
            // Rota /dev/sugadores-ml-onboarding permanece acessivel via URL direta (role:admin) como ferramenta tecnica.
            { label: 'ML OAuth',       routeName: 'ml.oauth.index',      page: 'MlOAuth/Index',       icon: Link2,     permission: 'sistema.ml_oauth' },
            { label: 'Shopee OAuth',   routeName: 'shopee.oauth.index',  page: 'ShopeeOAuth/Index',   icon: Store,     permission: 'sistema.shopee_oauth' },
            // MVP Cargo Dev — painel de controle do Dev: cargo Dev + visibilidade de módulos (só o Dev vê).
            { label: 'Controle Dev', routeName: 'dev.modulos.index', page: 'Dev/Modulos', icon: EyeOff, devOnly: true },
        ],
    },

    // ── Grupo: Comercial ────────────────────────────────────────────────────
    // Phase 37 Plan 37-07 (REQ-37-09) — sidebar consolidada do setor Comercial.
    // Serviços migrou pra cá do nível raiz; HubSpot Line Items é UI nova admin
    // pra gerenciar mappings line_item → Servico (Plan 37-07 Task 1-2). Grupos
    // aponta para a aba Grupos da listagem (entregue no Plan 37-05).
    {
        group: 'Comercial',
        icon: Briefcase,
        children: [
            // Phase 37 Plan 37-05 — listagem unificada do Comercial (todos os setores)
            // com filtros snake_case empilháveis + 5 cards de pendência (apenas origem
            // HubSpot, REQ-37-10) + aba de Grupos integrada. Adicionado como PRIMEIRO
            // sub-item por ser a porta de entrada operacional do Comercial.
            // matchUrl: 'Grupos' aponta pra ESTA mesma page com ?tab=grupos — sem o
            // desempate por query os dois itens acendiam juntos.
            { label: 'Cadastro de Empresas', routeName: 'comercial.empresas.listagem', page: 'Comercial/EmpresasListagem', matchUrl: ({ path, query }) => path.startsWith('/comercial/empresas/listagem') && query.get('tab') !== 'grupos', icon: Building2, permission: 'comercial.cadastrar_empresa' },
            // 'Cadastrar empresa' removido do dropdown: o cadastro já é acessível pelo
            // botão dentro da aba 'Cadastro de Empresas'. A rota
            // 'comercial.empresas.novo' segue ativa (usada pelo botão da listagem).
            // Phase 37 Plan 37-07 — Grupos aponta para a mesma listagem unificada
            // com `?tab=grupos` (o helper de menu acima usa routeParams pra alimentar
            // Ziggy; segments fora do path viram query string automaticamente).
            { label: 'Grupos', routeName: 'comercial.empresas.listagem', routeParams: { tab: 'grupos' }, page: 'Comercial/EmpresasListagem', matchUrl: ({ path, query }) => path.startsWith('/comercial/empresas/listagem') && query.get('tab') === 'grupos', icon: ListChecks, permission: 'comercial.cadastrar_empresa' },
            // Fase 135 Plano 12 — painel operacional do onboarding geral por
            // serviço. Gate DEDICADO `core.onboarding` (Plano 09) — NÃO
            // reutiliza a permission do item "Onboarding" de Polos (grupo
            // Mercado Livre, alguns itens acima), que continua existindo
            // como item próprio e separado (D-02).
            // `page` como array cobre tanto a lista (Nível 1) quanto o
            // detalhe (Nível 2) — os dois acendem o mesmo item de menu.
            { label: 'Onboarding', routeName: 'onboarding.painel.index', page: ['Onboarding/Painel', 'Onboarding/Detalhe'], icon: ListChecks, permission: 'core.onboarding' },
            // Phase 37 Plan 37-07 (REQ-37-09) — Serviços movido do nivel raiz.
            // Permission 'sistema.servicos' preservada para manter o gating de
            // catalogo (admin sempre; outros usuarios via setor_permissoes).
            { label: 'Serviços', routeName: 'servicos.index', page: 'Servicos', icon: Briefcase, permission: 'sistema.servicos' },
            // Phase 37 Plan 37-07 (REQ-37-02) — UI admin do mapping HubSpot.
            // excludeRoles mantém o sub-item invisível para todos os papeis
            // não-admin (mesmo pattern do "Configuração NPS" do grupo NPS).
            // Sem permission_key dedicado: defesa em profundidade no controller
            // via grupo de rotas role:admin.
            { label: 'HubSpot Line Items', routeName: 'sistema.hubspot-line-items.index', page: 'Sistema/HubspotLineItems', icon: Link2, excludeRoles: ['consultor', 'mentor', 'publicador', 'analista', 'gestor', 'lider'] },
            // Item "Projetos" movido do grupo Polos para o Comercial (mesma rota/page/permission)
            { label: 'Projetos', routeName: 'mlb.projetos', page: 'Mlb/Projetos', icon: FolderKanban, permission: 'mlb.projetos' },
        ],
    },

    // ── Grupo: Publicação (setor transversal — atende todos marketplaces) ────
    // Phase 56 v13.0: renomeado de "Publicações" para "Publicação" (singular).
    // Sub-items ainda apontam pra rotas mlb.* — Phase 59 audita/generaliza.
    {
        group: 'Publicação',
        icon: BarChart2,
        children: [
            { label: 'Pub · Dashboard', routeName: 'mlb.dashboard',    page: 'Mlb/Dashboard',    icon: BarChart2,      permission: 'mlb.dashboard' },
            // matchUrl: ver nota no 'Desempenho' do grupo Gestao ECF — mesma page component.
            { label: 'Desempenho',      routeName: 'publicacao.desempenho.index', page: 'Performance/Index', matchUrl: ({ path }) => path.startsWith('/publicacao/desempenho'), icon: Trophy, permission: 'mlb.meu_painel' },
            { label: 'Treinamentos',    routeName: 'mlb.treinamentos', page: 'Mlb/Treinamentos', icon: BookOpen,       permission: 'mlb.treinamento' },
            // Admin/Gestor/Líder usam esta tela em modo supervisão (seletor de publicador via ?pub=ID); publicador/analista veem o próprio painel.
            { label: 'Meu Painel',      routeName: 'mlb.meu-painel',   page: 'Mlb/MeuPainel',    icon: LayoutList,     permission: 'mlb.meu_painel' },
            { label: 'Publicação',      routeName: 'mlb.publicacoes',  page: 'Mlb/Publicacoes',  icon: PlusCircle,     permission: 'mlb.publicacoes' },
            { label: 'Vendas',          routeName: 'mlb.vendas',       page: 'Mlb/Vendas',       icon: ShoppingCart,   permission: 'mlb.vendas' },
            { label: 'Histórico',       routeName: 'mlb.historico',    page: 'Mlb/Historico',    icon: Clock,          permission: 'mlb.historico' },
            { label: 'Revisão',         routeName: 'mlb.revisao',      page: 'Mlb/Revisao',      icon: ClipboardCheck, permission: 'mlb.revisao' },
            { label: 'Empresas',        routeName: 'mlb.empresas',     page: 'Mlb/Empresas',     icon: Store,          permission: 'mlb.empresas' },
            { label: 'Metas',           routeName: 'mlb.metas.index',  page: 'Mlb/Metas',        icon: SlidersHorizontal, permission: 'mlb.metas' },
        ],
    },

    // ── Grupo: Coordenação — REMOVIDO do menu na Fase 157 (D-D) ─────────────
    // A distribuição passou a ser ato do LÍDER do setor Performance, dentro da
    // aba Distribuição de `/companies`. Duas telas fazendo o mesmo divergem com
    // o tempo, então só uma fica no menu.
    //
    // A rota `coordenacao.distribuicao.*` e o controller continuam VIVOS e
    // acessíveis por URL — mesma disciplina da D-16 da Fase 151 com
    // `admin.empresas`: apagar tela junto com mudança de navegação mistura dois
    // riscos. A página até reusa o mesmo `LinhaDistribuicao` da aba nova, então
    // não há caminho divergente enquanto ela existir.

    // ── Grupo: Administrativo ────────────────────────────────────────────────
    // Phase 56 v13.0: grupo Polos (que ficava aqui) foi absorvido pelo grupo
    // Mercado Livre no topo — usa divider visual `{ divider: 'Polos' }`.
    {
        group: 'Administrativo',
        icon: Shield,
        children: [
            // Fase 151 Plano 08 (D-16) — item 'Empresas' SAIU do menu nesta
            // fase. Rota `admin.empresas`, `AdminController::empresas()`/
            // `updateEmpresa()` e `Pages/Admin/Empresas.jsx` continuam vivos
            // e acessíveis por URL direta — `updateEmpresa()` zera campos
            // omitidos no payload, o mesmo modo de falha que já apagou a
            // coluna "Link do Whats" no Painel Polos, então apagar a tela
            // junto com a mudança de navegação misturaria dois riscos. A
            // remoção real é trabalho próprio (ver 151-CONTEXT.md D-16).
            //
            // Fase 151 Plano 08 (D-15) tinha movido 'Contratos' para o grupo
            // Comercial; em 11/09 ele voltou para cá com 'Entrada' e
            // 'Boas-vindas' — ver o bloco logo abaixo.
            // 11/09 — Contrato, Entrada e Boas-vindas VOLTARAM da Área
            // Comercial para cá, a pedido do usuário. A Fase 151 (D-15) os
            // tinha movido para o Comercial sob um divider 'Administrativo';
            // na prática eles são trabalho do Administrativo e é aqui que se
            // procura por eles.
            //
            // routeName, page e permission IDÊNTICOS — só o grupo de menu
            // mudou. Nenhuma rota, controller ou página mudou de lugar, e
            // `ContratoAdminPermissaoTest` / `ComercEntradaPermissaoRotaTest`
            // seguem valendo: trocar qualquer permission aqui os deixa
            // vermelhos.
            { label: 'Contrato',    routeName: 'admin.contratos.index',   page: 'Admin/Contratos',           icon: FileSignature,     permission: 'admin.contratos' },
            // `page` como array: a listagem e a ficha da Entrada acendem o
            // mesmo item — a ficha nasceu em 11/09 e é a casa do checklist
            // administrativo.
            { label: 'Entrada',     routeName: 'comercial.entrada.index', page: ['Comercial/Entrada', 'Comercial/EntradaFicha'], icon: ListChecks, permission: 'comercial.entrada' },
            // Mesma permissão em OR da ficha (D-17): quem opera a Entrada
            // precisa ajustar o texto que envia.
            { label: 'Boas-vindas', routeName: 'admin.boas-vindas.index', page: 'Admin/BoasVindasTemplates', icon: MessageSquareText, permission: ['admin.contratos', 'comercial.entrada'] },
            { label: 'Relatório',  routeName: 'admin.relatorio',  page: 'Admin/Relatorio',  icon: FileBarChart, permission: 'admin.relatorio' },
            { label: 'Fechamento', routeName: 'admin.financeiro', page: 'Admin/Financeiro', icon: Banknote,     permission: 'admin.financeiro' },
            { label: 'Inventário', routeName: 'admin.inventario', page: 'Admin/Inventario', icon: Package2,     permission: 'admin.inventario' },
        ],
    },

    // ── Item de topo: rodapé (sem permission = visível a todos autenticados) ─
    { label: 'Manual do Sistema', routeName: 'manual.index', page: 'Manual', icon: BookOpen },
];

const roleLabel = { admin: 'Admin', consultor: 'Consultor', mentor: 'Mentor' };

// Chaves de sessionStorage para preservar o estado da sidebar entre navegações.
// O AppLayout NÃO é um layout persistente do Inertia (cada página o renderiza no
// próprio JSX), então toda visita remonta o componente — o que zerava o scroll do
// nav e recolhia os grupos abertos, fazendo a barra "pular pro topo".
const SIDEBAR_GROUPS_KEY = 'ecf-sidebar-open-groups';
const SIDEBAR_SCROLL_KEY = 'ecf-sidebar-scroll';
// Preferencia de sidebar FIXADA aberta (botao do header). Como a barra agora
// vive minimizada e so expande no hover, essa preferencia atravessa sessoes —
// por isso localStorage, e nao sessionStorage.
const SIDEBAR_PINNED_KEY = 'ecf-sidebar-pinned';
// Expansao TEMPORARIA (hover/toque). Precisa sobreviver ao remount que toda
// navegacao provoca: sem isso, clicar num item recolhia a barra debaixo do
// cursor e ela so voltava a abrir depois de sair e entrar de novo.
const SIDEBAR_HOVER_KEY  = 'ecf-sidebar-hover';

/**
 * Casa um item do NAV com a rota atual.
 *
 * `matchUrl` (opcional no item) desempata entradas que renderizam a MESMA page
 * component mas moram em rotas/abas diferentes — casos em que o casamento por
 * prefixo de componente acendia (e auto-abria) dois itens ao mesmo tempo:
 *   · 'Desempenho' de Gestao ECF e o de Publicacao sao ambos 'Performance/Index'
 *     (indexPublicacao delega pra indexPolos: mesma page, so muda o setor);
 *   · 'Cadastro de Empresas' e 'Grupos' sao ambos 'Comercial/EmpresasListagem',
 *     separados so pelo ?tab=grupos.
 * Quando o item define `matchUrl`, ele MANDA: se a URL nao bate, o item nao
 * acende mesmo que a page component case. Recebe { path, query } ja parseados
 * da URL atual do Inertia e devolve boolean.
 *
 * Sem `matchUrl`, mantem o comportamento classico: prefixo do nome do
 * componente, aceitando string ou array (mesma "area" renderizando paginas
 * diferentes por role).
 */
const navMatches = (entry, pageComponent, pageUrl) => {
    if (entry.matchUrl) {
        const raw = pageUrl || '';
        const qs  = raw.indexOf('?');
        return !!entry.matchUrl({
            path:  qs === -1 ? raw : raw.slice(0, qs),
            query: new URLSearchParams(qs === -1 ? '' : raw.slice(qs + 1)),
        });
    }
    const page = entry.page;
    if (!page) return false;
    const current = pageComponent || '';
    if (Array.isArray(page)) return page.some((p) => current.startsWith(p));
    return current.startsWith(page);
};

export default function AppLayout({ children, title }) {
    const { auth, flash, asset_url, sugadores_pendentes, alertas_criticos_count, tarefas_alavancas } = usePage().props;
    const badgeCounters = {
        sugadores_pendentes:    sugadores_pendentes    ?? 0,
        alertas_criticos_count: alertas_criticos_count ?? 0,  // null vira 0 → badge some
        tarefas_alavancas:      tarefas_alavancas      ?? 0,  // publicados aguardando alavancas (minhas ou de ninguém)
    };
    const { component: pageComponent, url: pageUrl } = usePage();
    const logoSrc = `${asset_url}/images/logo.png`;
    const user = auth?.user;

    // ── Sidebar minimizada por padrao, expandida no hover ────────────────────
    // `fixado`: preferencia explicita do usuario (botao do header). Ligada, a
    // barra fica sempre aberta e EMPURRA o conteudo — comportamento classico.
    // `hoverAberto`: expansao temporaria por cursor/toque. Ela SOBREPOE o
    // conteudo em vez de empurra-lo, que e o que impede o layout de "pular".
    const [fixado, setFixado] = useState(() => {
        try { return localStorage.getItem(SIDEBAR_PINNED_KEY) === '1'; } catch { return false; }
    });
    const [hoverAberto, setHoverAberto] = useState(() => {
        try { return sessionStorage.getItem(SIDEBAR_HOVER_KEY) === '1'; } catch { return false; }
    });
    const [mobileOpen, setMobileOpen] = useState(false);
    const [toast, setToast] = useState(null);
    // Painel de parede na tela (Modo TV do Painel Polos): nada de aviso flutuante por cima.
    const modoTv = useModoTvLigado();

    // `collapsed` continua sendo a variavel que todo o render consulta —
    // mudou apenas QUEM a decide.
    const collapsed = !(fixado || hoverAberto);

    useEffect(() => {
        try { localStorage.setItem(SIDEBAR_PINNED_KEY, fixado ? '1' : '0'); } catch { /* ignora */ }
    }, [fixado]);
    useEffect(() => {
        try { sessionStorage.setItem(SIDEBAR_HOVER_KEY, hoverAberto ? '1' : '0'); } catch { /* ignora */ }
    }, [hoverAberto]);

    const asideRef = useRef(null);
    useEffect(() => {
        if (fixado || !hoverAberto) return;
        const fecharSeForaDaBarra = (e) => {
            // Mouse ja fecha sozinho no pointerleave — aqui so o toque/caneta.
            if (e.pointerType === 'mouse') return;
            if (!asideRef.current?.contains(e.target)) setHoverAberto(false);
        };
        document.addEventListener('pointerdown', fecharSeForaDaBarra);
        return () => document.removeEventListener('pointerdown', fecharSeForaDaBarra);
    }, [fixado, hoverAberto]);

    const mainRole    = user?.role;
    const permissions = auth?.permissions ?? [];

    // MVP Cargo Dev — visibilidade de módulos no menu.
    // `isAdminDev` (users.is_dev, Fase 97): o cargo Dev vê TUDO, ignorando o gate.
    // `modulosOcultos`: route_prefixes marcados como ocultos na tela /dev/modulos.
    const isAdminDev     = auth?.is_admin_dev ?? false;
    const modulosOcultos = auth?.modulos_ocultos ?? [];

    // Conjunto de "papeis efetivos" do user: a role legacy (admin/consultor/mentor)
    // MAIS os cargos de PUBLICAÇÃO, mapeados pro short-form usado na NAV_TREE.
    // Sem isso, excludeRoles com cargos de publicação ('publicador','gestor',
    // 'lider','analista') nunca pegava — porque user.role é sempre consultor/
    // mentor/admin —, e telas como "Alertas Estratégicos" (grupo Dados
    // Estratégicos) vazavam pro publicador (que é role 'consultor').
    const CARGO_SHORT = {
        'gestor-de-publicacao': 'gestor',
        'lider-de-publicacao':  'lider',
        'publicador':           'publicador',
        'analista':             'analista',
    };
    const pubCargos = (auth?.setores ?? [])
        .map(s => CARGO_SHORT[s.cargo_slug] ?? s.cargo_slug)
        .filter(Boolean);

    /**
     * MVP Cargo Dev — uma rota está oculta quando casa com algum route_prefix
     * marcado como oculto (`auth.modulos_ocultos`). Entrada terminada em '.'
     * (ex.: 'admin.') é tratada como PREFIXO (esconde todo o namespace); as
     * demais exigem match exato do routeName.
     */
    const rotaOculta = (routeName) =>
        !!routeName && modulosOcultos.some(h => h.endsWith('.') ? routeName.startsWith(h) : routeName === h);

    /**
     * Regra de visibilidade de um item de menu.
     * Fase 159 (D-08, restrita pelo WR-10 da revisão): retorna false se o
     * papel do sistema OU QUALQUER cargo do user está em excludeRoles — com
     * a única exceção de analista/estrategista, em que um cargo de Desempenho
     * com acesso compensa o outro excluído (ver itemOcultoPorPapel).
     * Também retorna false se a permission requerida não consta na lista de
     * permissions do usuário.
     */
    const itemVisivel = (item) => {
        // Dividers (labels de separacao dentro de grupos) sao sempre visiveis.
        // Introduzidos na Phase 56 v13.0 pra separar "Performance" de "Polos"
        // dentro do grupo Mercado Livre sem precisar de sub-grupos aninhados.
        if (item.divider) return true;
        // Itens exclusivos do Dev (ex.: a própria tela de controle de visibilidade).
        if (item.devOnly && !isAdminDev) return false;
        // Item liberado por uma flag booleana do `auth` compartilhado (ex.: `demandas_dev`).
        if (item.authFlag && !auth?.[item.authFlag]) return false;
        // Gate de visibilidade por módulo — Dev vê tudo; demais não veem os ocultos.
        if (!isAdminDev && rotaOculta(item.routeName)) return false;
        if (itemOcultoPorPapel({ excludeRoles: item.excludeRoles, mainRole, cargos: pubCargos })) return false;
        // `permission` aceita ARRAY = OR entre chaves (Fase 152, D-17 em diante):
        // há rotas servidas por `permission:a,b` no backend, e usar só uma das
        // chaves aqui esconderia o item de metade de quem pode abri-lo.
        if (Array.isArray(item.permission)) {
            return item.permission.some(p => permissions.includes(p));
        }

        return item.permission ? permissions.includes(item.permission) : true;
    };

    /**
     * Filtra a NAV_TREE respeitando as regras de permissão.
     * Itens de topo: mesma regra de gating de sempre.
     * Grupos: filtra os filhos pela mesma regra; descarta o grupo inteiro se nenhum filho for visível.
     * Grupo com permission própria (ex: "Empresas"): descarta se itemVisivel falhar no grupo em si.
     */
    const filteredTree = useMemo(() => {
        // Remove dividers órfãos: um divider é órfão quando NÃO tem nenhum
        // item real (não-divider) entre ele e o próximo divider (ou o fim
        // da lista). Ajuste UAT 2026-07-07: divider "POLOS" ficava visível
        // pra Estrategista mesmo com todos os filhos abaixo dele gated.
        const removerDividersOrfaos = (children) => {
            const out = [];
            for (let i = 0; i < children.length; i++) {
                const item = children[i];
                if (!item.divider) { out.push(item); continue; }
                // Procura próximo item real entre este divider e o próximo divider
                let temRealAbaixo = false;
                for (let j = i + 1; j < children.length; j++) {
                    if (children[j].divider) break;
                    temRealAbaixo = true;
                    break;
                }
                if (temRealAbaixo) out.push(item);
            }
            return out;
        };

        return NAV_TREE.reduce((acc, entry) => {
            if (entry.group) {
                // Grupos com permission própria (ex: grupo "Empresas") são verificados também
                if (entry.permission && !itemVisivel(entry)) return acc;
                const filhos = removerDividersOrfaos(entry.children.filter(itemVisivel));
                // Phase 56 v13.0: se sobrou SO divider (sem items reais), esconder o grupo
                // — evita "grupo fantasma" com um label sem filhos abaixo.
                const filhosReais = filhos.filter(c => !c.divider);
                if (filhosReais.length > 0) acc.push({ ...entry, children: filhos });
            } else {
                if (itemVisivel(entry)) acc.push(entry);
            }
            return acc;
        }, []);
    }, [mainRole, permissions, pubCargos.join(','), isAdminDev, modulosOcultos.join(',')]); // eslint-disable-line react-hooks/exhaustive-deps

    /**
     * Estado de expansão dos grupos. Restaura os grupos abertos da sessão (para
     * sobreviver ao remount da navegação) e garante que o grupo da rota atual
     * comece aberto (auto-expand).
     */
    const [openGroups, setOpenGroups] = useState(() => {
        let saved = {};
        try {
            const raw = sessionStorage.getItem(SIDEBAR_GROUPS_KEY);
            if (raw) saved = JSON.parse(raw) || {};
        } catch { /* sessionStorage indisponível — ignora */ }
        NAV_TREE.forEach(entry => {
            if (entry.group) {
                // Auto-abrir grupo cuja rota atual esta ativa (comportamento historico).
                if (entry.children.some(c => c.page && navMatches(c, pageComponent, pageUrl))) {
                    saved[entry.group] = true;
                }
                // Phase 56 v13.0: `defaultOpen: true` mantem grupo aberto na PRIMEIRA
                // visita (sem preferencia salva). Se o user fechou o grupo manualmente,
                // sessionStorage guardou false — respeitamos essa escolha.
                if (entry.defaultOpen && !(entry.group in saved)) {
                    saved[entry.group] = true;
                }
            }
        });
        return saved;
    });

    // Persiste os grupos abertos a cada mudança (sobrevive ao remount da navegação).
    useEffect(() => {
        try { sessionStorage.setItem(SIDEBAR_GROUPS_KEY, JSON.stringify(openGroups)); } catch { /* ignora */ }
    }, [openGroups]);

    /** Alterna abertura/fechamento de um grupo. */
    const toggleGroup = (groupLabel) => {
        setOpenGroups(prev => ({ ...prev, [groupLabel]: !prev[groupLabel] }));
    };

    // ── Preservação da posição de scroll do nav entre navegações ─────────────
    // Callback ref ESTÁVEL (useCallback []) para o React não redisparar a
    // restauração a cada re-render; restaura o scrollTop salvo só uma vez por
    // montagem (navRestoredRef). onScroll grava a posição na sessão.
    const navRestoredRef = useRef(false);
    const setNavEl = useCallback((el) => {
        if (!el || navRestoredRef.current) return;
        try {
            const v = sessionStorage.getItem(SIDEBAR_SCROLL_KEY);
            if (v) el.scrollTop = parseInt(v, 10) || 0;
        } catch { /* ignora */ }
        navRestoredRef.current = true;
    }, []);
    const handleNavScroll = useCallback((e) => {
        try { sessionStorage.setItem(SIDEBAR_SCROLL_KEY, String(e.currentTarget.scrollTop)); } catch { /* ignora */ }
    }, []);

    useEffect(() => {
        if (flash?.success || flash?.error) {
            setToast({ message: flash.success || flash.error, type: flash.success ? 'success' : 'error' });
            const t = setTimeout(() => setToast(null), 4500);
            return () => clearTimeout(t);
        }
    }, [flash]);

    // Aceita string (comportamento clássico) ou array — matcha se QUALQUER
    // entrada do array for prefixo do pageComponent atual. Necessário pra
    // itens do NAV que representam a mesma "área" mas renderizam páginas
    // diferentes por role (ex: Dashboard admin vs Performance/Dashboard
    // do analista/estrategista — ambos ativam o mesmo item Dashboard).
    const isActive = (entry) => navMatches(entry, pageComponent, pageUrl);

    const initials = user?.name
        ? user.name.split(' ').map(p => p[0]).slice(0, 2).join('').toUpperCase()
        : '?';

    // Helper de RENDER (não é um componente): precisa ser invocado como função
    // — `renderSidebar({...})` — e NÃO como <Componente/>. Se fosse usado como
    // elemento JSX, o React o trataria como um tipo novo a cada render do
    // AppLayout (a função é recriada toda vez), remontando toda a sidebar e
    // zerando o scroll do nav sempre que um grupo era aberto/fechado.
    const renderSidebar = ({ mobile = false }) => {
        // No mobile a barra e sempre a versao completa (overlay de 256px) —
        // toda checagem de "modo icone" passa por `minimizado`.
        const minimizado = !mobile && collapsed;

        return (
        <div className={cn(
            'flex flex-col h-full w-full overflow-hidden',
            'bg-[#0b0c10] border-r border-white/[0.06]',
        )}>
            {/* Top gradient line */}
            <div className="h-[3px] shrink-0 bg-ecf-grad" />

            {/* Logo */}
            <div className={cn(
                'flex items-center h-[60px] border-b border-white/[0.06] shrink-0',
                minimizado ? 'justify-center px-2 cursor-pointer' : 'px-4 gap-3'
            )}
            // Sem cursor (toque), o cabecalho e o gatilho de expansao. No mouse
            // este onClick nunca dispara: ao chegar aqui o hover ja expandiu.
            onClick={minimizado ? () => setHoverAberto(true) : undefined}
            role={minimizado ? 'button' : undefined}
            aria-label={minimizado ? 'Expandir menu' : undefined}
            >
                {!minimizado ? (
                    <Link href={route('dashboard')} className="inline-flex items-center" aria-label="Ir para a página principal">
                        <img
                            src={logoSrc}
                            alt="ECF Consultoria"
                            className="ecf-logo h-7 w-auto object-contain"
                            onError={e => { e.currentTarget.style.display = 'none'; }}
                        />
                    </Link>
                ) : (
                    // Minimizado: em vez de um tile amarelo, o RECORTE do proprio
                    // logo.png na parte "ECF". Numeros medidos no arquivo (301x52):
                    // as letras ocupam x=13..127 e a barra de gradiente so comeca
                    // em x=136 — a janela de 44px com -4px de deslocamento mostra
                    // x~11..131, ou seja, ECF inteiro e nada da barra.
                    // A classe `ecf-logo` PRECISA continuar aqui: e ela que o
                    // modo claro inverte (light.css -> filter: brightness(0)).
                    <div className="h-[19px] w-[44px] overflow-hidden shrink-0" aria-hidden="true">
                        <img
                            src={logoSrc}
                            alt=""
                            className="ecf-logo h-[19px] w-auto max-w-none -ml-[4px]"
                            onError={e => { e.currentTarget.style.display = 'none'; }}
                        />
                    </div>
                )}
            </div>

            {/* Nav — só o desktop persiste scroll (mobile é overlay efêmero) */}
            <nav
                ref={mobile ? undefined : setNavEl}
                onScroll={mobile ? undefined : handleNavScroll}
                className="flex-1 py-3 px-2 space-y-0.5 overflow-y-auto overflow-x-hidden"
            >
                {filteredTree.map((entry, idx) => {
                    // ── Item de topo (link direto) ───────────────────────────
                    if (!entry.group) {
                        const active = isActive(entry);
                        return (
                            <Link
                                key={entry.routeName}
                                href={route(entry.routeName, entry.routeParams ?? {})}
                                // Modo icone: o nome do item so existe como tooltip.
                                title={minimizado ? entry.label : undefined}
                                aria-label={minimizado ? entry.label : undefined}
                                className={cn(
                                    'relative flex items-center rounded-[10px] py-2.5 text-[13px] font-medium transition-all duration-150',
                                    minimizado ? 'justify-center px-0' : 'gap-3 px-3',
                                    active
                                        ? 'bg-ecf-yellow/[0.12] text-ecf-yellow border border-ecf-yellow/20'
                                        : 'text-white/60 hover:text-white hover:bg-white/[0.05] border border-transparent'
                                )}
                            >
                                {entry.iconSrc ? (
                                    // Phase 56 v13.0: SVG externo (logo de marca) — usado para
                                    // marketplaces (Mercado Livre, Shopee, Amazon) que ganham
                                    // identidade visual propria em vez de icone lucide generico.
                                    <img
                                        src={entry.iconSrc}
                                        alt=""
                                        aria-hidden="true"
                                        className="shrink-0 h-[18px] w-[18px] object-contain"
                                    />
                                ) : (
                                    <entry.icon className={cn('shrink-0', active ? 'text-ecf-yellow' : 'text-white/40')} size={17} />
                                )}
                                {!minimizado && <span className="truncate">{entry.label}</span>}
                                {minimizado && ((entry.showBadge && badgeCounters[entry.showBadge] > 0) || entry.badgeText) && (
                                    // Minimizado: contador/selo viram um ponto - sinal sem texto.
                                    <span className={cn(
                                        'absolute top-1.5 right-1.5 w-[7px] h-[7px] rounded-full ring-2 ring-[#0b0c10]',
                                        entry.showBadge ? 'bg-red-400' : 'bg-white/40'
                                    )} />
                                )}
                                {entry.showBadge && badgeCounters[entry.showBadge] > 0 && !minimizado && (
                                    <span className="ml-auto inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full bg-red-500/20 border border-red-500/30 text-red-300 text-[10px] font-bold shrink-0">
                                        {badgeCounters[entry.showBadge] > 99 ? '99+' : badgeCounters[entry.showBadge]}
                                    </span>
                                )}
                                {entry.badgeText && !entry.showBadge && !minimizado && (
                                    // Phase 56 v13.0: badge estatico (ex: "Em breve") diferente do
                                    // showBadge (contador dinamico). Usado nos stubs Shopee/Amazon.
                                    <span className="ml-auto inline-flex items-center h-5 px-1.5 rounded-full bg-white/[0.08] border border-white/10 text-white/50 text-[10px] font-medium shrink-0">
                                        {entry.badgeText}
                                    </span>
                                )}
                                {active && !minimizado && !entry.showBadge && !entry.badgeText && (
                                    <span className="ml-auto w-1.5 h-1.5 rounded-full bg-ecf-yellow shrink-0" />
                                )}
                            </Link>
                        );
                    }

                    // ── Grupo colapsável ─────────────────────────────────────
                    const isOpen     = !!openGroups[entry.group];
                    // Grupo marcado como ativo se algum filho corresponde à rota atual.
                    // Dividers nao tem `page` — filtrar antes pra evitar coercao em isActive.
                    const groupActive = entry.children.some(c => c.page && isActive(c));
                    // Minimizado, o grupo esconde os filhos - mas ainda precisa
                    // avisar que ha pendencia la dentro.
                    const grupoTemBadge = entry.children.some(c => c.showBadge && badgeCounters[c.showBadge] > 0);

                    /**
                     * Clique num grupo com a barra minimizada (so acontece em
                     * toque — no mouse o hover ja expandiu): expande primeiro,
                     * depois abre o grupo.
                     */
                    const handleGroupClick = () => {
                        if (minimizado) {
                            // So acontece em toque (no mouse, o hover ja expandiu).
                            setHoverAberto(true);
                            setOpenGroups(prev => ({ ...prev, [entry.group]: true }));
                        } else {
                            toggleGroup(entry.group);
                        }
                    };

                    return (
                        <div key={`group-${entry.group}-${idx}`}>
                            {/* Header do grupo (item principal): mantém o destaque "active" em caixa amarela */}
                            <button
                                onClick={handleGroupClick}
                                title={minimizado ? entry.group : undefined}
                                aria-label={minimizado ? entry.group : undefined}
                                aria-expanded={minimizado ? undefined : isOpen}
                                className={cn(
                                    'relative w-full flex items-center rounded-[10px] py-2.5 text-[13px] font-medium transition-all duration-150',
                                    minimizado ? 'justify-center px-0' : 'gap-3 px-3',
                                    groupActive
                                        ? 'bg-ecf-yellow/[0.12] text-ecf-yellow border border-ecf-yellow/20'
                                        : 'text-white/60 hover:text-white hover:bg-white/[0.05] border border-transparent'
                                )}
                            >
                                {entry.iconSrc ? (
                                    <img
                                        src={entry.iconSrc}
                                        alt=""
                                        aria-hidden="true"
                                        className="shrink-0 h-[18px] w-[18px] object-contain"
                                    />
                                ) : (
                                    <entry.icon className={cn('shrink-0', groupActive ? 'text-ecf-yellow' : 'text-white/40')} size={17} />
                                )}
                                {minimizado && grupoTemBadge && (
                                    <span className="absolute top-1.5 right-1.5 w-[7px] h-[7px] rounded-full bg-red-400 ring-2 ring-[#0b0c10]" />
                                )}
                                {!minimizado && <span className="truncate flex-1 text-left">{entry.group}</span>}
                                {!minimizado && (
                                    <ChevronDown
                                        size={14}
                                        className={cn(
                                            'ml-auto shrink-0 transition-transform duration-200',
                                            isOpen ? 'rotate-180' : ''
                                        )}
                                    />
                                )}
                            </button>

                            {/* Filhos do grupo (visíveis somente quando aberto e não collapsed) */}
                            {isOpen && !minimizado && (
                                <div className="ml-3 border-l border-white/[0.06] pl-2 mt-0.5 space-y-0.5">
                                    {entry.children.map((child, childIdx) => {
                                        // Phase 56 v13.0: entry tipo `divider` renderiza um label
                                        // de secao dentro do grupo (sem link/hover). Introduzido
                                        // para separar Performance de Polos dentro do grupo ML.
                                        if (child.divider) {
                                            return (
                                                <div
                                                    key={`divider-${child.divider}-${childIdx}`}
                                                    className="pt-3 pb-1 px-3 text-[10px] uppercase tracking-wide text-white/40 select-none"
                                                >
                                                    {child.divider}
                                                </div>
                                            );
                                        }
                                        const childActive = isActive(child);
                                        return (
                                            <Link
                                                key={child.routeName + JSON.stringify(child.routeParams ?? {})}
                                                href={route(child.routeName, child.routeParams ?? {})}
                                                className={cn(
                                                    'flex items-center gap-3 rounded-[10px] px-3 py-2 text-[13px] font-medium transition-all duration-150',
                                                    // Sub-item ativo: SÓ a fonte amarela (sem caixa/borda/bg nem dot).
                                                    childActive
                                                        ? 'text-ecf-yellow'
                                                        : 'text-white/60 hover:text-white hover:bg-white/[0.05]'
                                                )}
                                            >
                                                <child.icon className={cn('shrink-0', childActive ? 'text-ecf-yellow' : 'text-white/40')} size={17} />
                                                <span className="truncate">{child.label}</span>
                                                {child.showBadge && badgeCounters[child.showBadge] > 0 && (
                                                    <span className="ml-auto inline-flex items-center justify-center min-w-[20px] h-5 px-1.5 rounded-full bg-red-500/20 border border-red-500/30 text-red-300 text-[10px] font-bold shrink-0">
                                                        {badgeCounters[child.showBadge] > 99 ? '99+' : badgeCounters[child.showBadge]}
                                                    </span>
                                                )}
                                            </Link>
                                        );
                                    })}
                                </div>
                            )}
                        </div>
                    );
                })}
            </nav>

            {/* User footer */}
            <div className="border-t border-white/[0.06] p-3 shrink-0">
                <div className={cn('flex items-center gap-3', minimizado ? 'justify-center' : '')}>
                    <div
                        className="w-8 h-8 rounded-full bg-ecf-yellow/20 border border-ecf-yellow/30 flex items-center justify-center shrink-0"
                        title={minimizado ? user?.name : undefined}
                    >
                        <span className="text-ecf-yellow text-xs font-bold">{initials}</span>
                    </div>
                    {!minimizado && (
                        <>
                            <div className="flex-1 min-w-0">
                                <p className="text-white text-[13px] font-semibold truncate leading-tight">{user?.name}</p>
                                <p className="text-ecf-yellow text-[11px] font-medium mt-0.5 truncate">
                                    {user?.is_admin
                                        ? 'Admin'
                                        : user?.setor_principal
                                            ? (user.setor_principal.cargo
                                                ? `${user.setor_principal.cargo} · ${user.setor_principal.nome}`
                                                : user.setor_principal.nome)
                                            : roleLabel[user?.role]}
                                </p>
                            </div>
                            <button
                                onClick={() => router.post(route('logout'))}
                                className="text-white/30 hover:text-white/60 transition-colors p-1 rounded"
                            >
                                <LogOut size={15} />
                            </button>
                        </>
                    )}
                </div>
            </div>
        </div>
        );
    };

    return (
        <div className="flex h-screen bg-[#050507] overflow-hidden">
            {/* Quick 261016-imr: o `title` virava só o <h1> do topo e a aba do navegador ficava
                "- ECF Admin" — com várias empresas abertas não dava para saber qual aba é qual.
                Página que tem <Head> próprio continua mandando: ele é renderizado depois deste. */}
            {typeof title === 'string' && title !== '' && <Head title={title} />}
            {/* Desktop sidebar — minimizada por padrao, expande no hover.
                O <aside> e so o TRILHO que reserva espaco no fluxo: enquanto a
                barra nao esta fixada, ele permanece com 64px e a expansao
                acontece por cima do conteudo (o painel abaixo e absolute).
                E isso que impede o conteudo principal de "pular" no hover. */}
            <aside
                ref={asideRef}
                className={cn(
                    'hidden md:block relative shrink-0 transition-[width] duration-200 ease-out',
                    fixado ? 'w-64' : 'w-16'
                )}
                onPointerEnter={(e) => { if (e.pointerType === 'mouse') setHoverAberto(true); }}
                // Reforco do enter: a cada navegacao o AppLayout remonta, e um
                // elemento novo debaixo do cursor parado nao dispara enter.
                onPointerMove={(e) => { if (e.pointerType === 'mouse' && collapsed) setHoverAberto(true); }}
                onPointerLeave={(e) => { if (e.pointerType === 'mouse') setHoverAberto(false); }}
                // Teclado: quem navega por Tab tambem precisa ver os rotulos.
                onFocusCapture={() => setHoverAberto(true)}
                onBlurCapture={(e) => {
                    if (!e.currentTarget.contains(e.relatedTarget)) setHoverAberto(false);
                }}
            >
                <div className={cn(
                    'absolute inset-y-0 left-0 z-40 transition-[width] duration-200 ease-out',
                    collapsed ? 'w-16' : 'w-64',
                    !fixado && !collapsed ? 'shadow-2xl shadow-black/60' : ''
                )}>
                    {renderSidebar({})}
                </div>
            </aside>

            {/* Mobile sidebar overlay */}
            {mobileOpen && (
                <div className="fixed inset-0 z-50 md:hidden">
                    <div
                        className="absolute inset-0 bg-black/70 backdrop-blur-sm"
                        onClick={() => setMobileOpen(false)}
                    />
                    <aside className="absolute left-0 top-0 h-full w-64 z-10">
                        {renderSidebar({ mobile: true })}
                    </aside>
                </div>
            )}

            {/* Main content */}
            <div className="flex-1 flex flex-col min-w-0 overflow-hidden">
                {/* Header */}
                <header className="h-[60px] shrink-0 flex items-center justify-between px-5 border-b border-white/[0.06] bg-[#0b0c10]/60 backdrop-blur-sm relative">
                    {/* Bottom gradient accent */}
                    <div className="absolute bottom-0 left-0 right-0 h-[2px] bg-ecf-grad opacity-40" />

                    <div className="flex items-center gap-3">
                        <button
                            onClick={() => setMobileOpen(true)}
                            className="md:hidden text-white/50 hover:text-white p-1.5 rounded-lg hover:bg-white/[0.05] transition-colors"
                        >
                            <Menu size={18} />
                        </button>
                        {/* O botao deixou de recolher/expandir: agora FIXA a barra
                            aberta (empurrando o conteudo) ou devolve o modo
                            minimizado-com-hover, que e o padrao. */}
                        <button
                            onClick={() => { setFixado(f => !f); setHoverAberto(false); }}
                            title={fixado ? 'Soltar menu (minimiza e expande no hover)' : 'Fixar menu aberto'}
                            aria-label={fixado ? 'Soltar menu' : 'Fixar menu aberto'}
                            aria-pressed={fixado}
                            className={cn(
                                'hidden md:flex p-1.5 rounded-lg hover:bg-white/[0.05] transition-colors',
                                fixado ? 'text-ecf-yellow/70 hover:text-ecf-yellow' : 'text-white/30 hover:text-white/60'
                            )}
                        >
                            {fixado ? <ChevronLeft size={16} /> : <ChevronRight size={16} />}
                        </button>
                        {title && (
                            <h1 className="text-white font-display font-bold text-base tracking-tight">{title}</h1>
                        )}
                    </div>

                    <div className="flex items-center gap-2">
                        {/* Sino de notificações — Phase 10 (SINO-01) */}
                        <NotificationBell />
                        {/* Alternância modo claro/escuro — ao lado do perfil */}
                        <ThemeToggle />
                        <Link
                            href={route('profile.edit')}
                            className="text-white/30 hover:text-white/60 p-1.5 rounded-lg hover:bg-white/[0.05] transition-colors"
                        >
                            <User size={16} />
                        </Link>
                    </div>
                </header>

                {/* Page content */}
                <main className="flex-1 overflow-y-auto p-6 animate-fade-in">
                    {children}
                </main>
            </div>

            {/* Canto inferior direito: avisos de ticket de quem abriu + toast — empilhados, sem sobrepor.
                Em Modo TV a pilha nem monta (o aviso segue não lido, para o dono ver no computador dele). */}
            {!modoTv && (
                <div className="fixed bottom-5 right-5 z-50 flex flex-col items-end gap-2">
                    <AvisoTicketRespondido />
                    {toast && (
                        <div className={cn(
                            'flex items-center gap-3 rounded-xl px-4 py-3 shadow-2xl text-sm font-semibold',
                            'border backdrop-blur-md',
                            toast.type === 'success'
                                ? 'bg-green-950/90 border-green-500/30 text-green-300'
                                : 'bg-red-950/90 border-red-500/30 text-red-300'
                        )}>
                            <span>{toast.message}</span>
                            <button onClick={() => setToast(null)} className="opacity-60 hover:opacity-100 transition-opacity">
                                <X size={14} />
                            </button>
                        </div>
                    )}
                </div>
            )}
        </div>
    );
}
