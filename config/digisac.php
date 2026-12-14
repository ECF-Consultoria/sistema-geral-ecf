<?php

/*
 * Configuração da integração Digisac (WhatsApp) — v15.5.
 *
 * Valores default padrões vêm daqui e são sobrescritos por Configuracao::get
 * quando o admin persiste alterações em `/nps/envio-automatico`. Ou seja:
 *   ambiente/env → config('digisac.default_service_id')
 *   admin editou → Configuracao::get('nps_digisac_service_id')
 *
 * O dispatcher (NpsDigisacDispatchService) prefere Configuracao quando existe,
 * cai em config() quando vazio.
 */

return [

    // URL base da API Digisac — ex: https://ecf.digisac.chat
    'base_url' => rtrim((string) env('DIGISAC_BASE_URL', ''), '/'),

    // Bearer token da conta Digisac (env: DIGISAC_TOKEN).
    'token' => env('DIGISAC_TOKEN'),

    // Conexão WhatsApp padrão — usada como fallback global quando a empresa
    // não define digisac_service_id proprio.
    'default_service_id' => env('DIGISAC_DEFAULT_SERVICE_ID'),

    // Usuário Digisac que aparece como origem do envio (bot user).
    'default_user_id' => env('DIGISAC_DEFAULT_USER_ID'),

    // Timeout em segundos para chamadas Digisac. O envio mensal roda no comando
    // (síncrono) — timeout curto evita segurar o batch por muito tempo.
    'timeout' => (int) env('DIGISAC_TIMEOUT', 15),

    // Origem enviada no payload de POST /messages. "bot" é o valor típico
    // quando a mensagem parte de automação e não do atendente humano.
    'origin' => env('DIGISAC_ORIGIN', 'bot'),

    // Conexões onde ficam os grupos de clientes (TKT-0045), ids separados por vírgula.
    // Padrão: "Whatsapp Polos" e "Whatspp Mentoria Comercial" (nomes como estão na Digisac).
    'conexoes_clientes' => array_values(array_filter(array_map('trim', explode(',', (string) env(
        'DIGISAC_CONEXOES_CLIENTES',
        'f2597b4d-c069-46af-9b8d-a4b80400dc28,12ef59bf-18d3-4595-8506-fb0946268fb0',
    ))))),

    // Fila do WhatsApp dos Polos no Relatório diário (TKT-0057): a conexão "Whatsapp Polos"
    // (número final 9918) e o departamento "Central - Polos", onde a conversa aberta pelo seller
    // espera alguém assumir ou passar para o analista.
    'fila_polos_conexao'      => env('DIGISAC_FILA_POLOS_CONEXAO', 'f2597b4d-c069-46af-9b8d-a4b80400dc28'),
    'fila_polos_departamento' => env('DIGISAC_FILA_POLOS_DEPARTAMENTO', '94493c40-298f-4bb2-9ca5-8718c401993e'),

];
