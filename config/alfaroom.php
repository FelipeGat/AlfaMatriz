<?php

/*
 * AlfaRoom: suporte e treinamento dentro do Matriz (decisão do dono,
 * 10/12/2026). Parte 1, o acesso remoto pelo RustDesk com servidor próprio.
 */
return [
    // O endereço que o navegador entrega ao RustDesk instalado em quem clica
    // em "Acessar". `{id}` vira o número do computador do cliente. Mora aqui,
    // e não na tela, para trocar sem mexer em código se uma versão do RustDesk
    // pedir outro formato.
    'rustdesk_url' => env('ALFAROOM_RUSTDESK_URL', 'rustdesk://connection/new/{id}'),

    // O link do RustDesk da Alfa, já apontado para o nosso servidor, que se
    // manda ao cliente novo pelo WhatsApp. Vazio até o servidor existir: a tela
    // diz isso em vez de mostrar um link que não funciona.
    'instalador_url' => env('ALFAROOM_INSTALADOR_URL'),

    // Parte 2, a chamada: o LiveKit, o mesmo servidor de chamada do emissor.
    // Sem `url`, a tela de Chamadas diz que o servidor não está configurado em
    // vez de gerar um link que não abre.
    'livekit' => [
        // Onde o NAVEGADOR encontra o servidor (wss://…). Também entra na CSP.
        'url' => env('ALFAROOM_LIVEKIT_URL', ''),
        // Onde o Matriz fala com ele para encerrar a sala (https://…). Vazio:
        // o mesmo endereço do navegador, trocando wss por https.
        'api' => env('ALFAROOM_LIVEKIT_API_URL', ''),
        'key' => env('ALFAROOM_LIVEKIT_API_KEY', ''),
        'secret' => env('ALFAROOM_LIVEKIT_API_SECRET', ''),
    ],
];
