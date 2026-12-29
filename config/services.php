<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    // O segredo do webhook do GitHub (#211): o mesmo valor configurado em cada
    // repositório. Vazio, a rota recusa tudo — ver `GitHubWebhookController`.
    'github' => [
        'webhook_secret' => env('GITHUB_WEBHOOK_SECRET'),
    ],

    // O grupo de alertas do Telegram, onde o vigia de logs avisa (#219). Sem
    // os dois, o aviso não sai e fica registrado no log — ver `AvisoNoTelegram`.
    // O AlfaMonitor (#394). `url` é a web dele, para o NAVEGADOR de quem
    // olha: abre o `link` relativo de cada alerta. `api_url` é por onde o
    // SERVIDOR do Matriz chega à API de leitura (`/api/v1/…`) — separada
    // porque os dois caminhos não são o mesmo: a ACL do Tailscale não deixa o
    // container do Matriz chegar ao monitor, e a API vai pela rede interna do
    // alfa-server (`http://10.0.3.146:8080`, combinado com a Central
    // AlfaMonitor em 17/10/2026; o tráfego não sai do host). Sem `api_url`,
    // vale a `url`. `api_token` é o token de MÁQUINA só de leitura que o
    // monitor emite em Config → "API de leitura" — outro, e no sentido
    // contrário, do `alfa:monitor-token` do webhook. Sem eles, as telas
    // dizem que o monitor não está ligado em vez de quebrar.
    // Orçamentos VixCard (docs/specs/orcamentos-vixcard): o PDF sai pelo Chromium do sistema.
    'orcamentos' => [
        // Caminho absoluto: o PHP-FPM roda sem PATH (clear_env).
        'chromium' => env('ORCAMENTOS_CHROMIUM', '/usr/bin/chromium'),
    ],

    // O número de suporte na WhatsApp Cloud API oficial (docs/specs/suporte-pedro-whatsapp).
    // Credencial da Meta, não de IA: mora no .env do servidor. A versão segue a do Gestor.
    'whatsapp_suporte' => [
        'phone_number_id' => env('WHATSAPP_SUPORTE_PHONE_NUMBER_ID'),
        'token' => env('WHATSAPP_SUPORTE_TOKEN'),
        'app_secret' => env('WHATSAPP_SUPORTE_APP_SECRET'),
        'verify_token' => env('WHATSAPP_SUPORTE_VERIFY_TOKEN'),
        'graph_version' => env('WHATSAPP_SUPORTE_GRAPH_VERSION', 'v20.0'),
    ],

    // O Pedro (suporte-pedro-whatsapp, etapa 2): a IA é a do runner da conta abaixo, sem ferramentas.
    // O 4042-4157 é do Gestor: ele repassa os eventos e envia o que o Pedro e a
    // equipe respondem (Gestor: docs/specs/whatsapp-pedro). Sem url e token, o
    // canal fala direto com a Meta, como antes.
    'suporte_gestor' => [
        'url' => env('SUPORTE_GESTOR_URL'),
        'token' => env('SUPORTE_GESTOR_TOKEN'),
    ],

    // De quem é cada área em Acompanhamentos (Felipe, 07/11/2026: "tudo que for suporte é Alexandre, tudo que for
    // suporte e desenvolvimento é Rossini, tudo que for comercial e administrativo para mim"), pelo e-mail da conta,
    // como os responsáveis do suporte. Só diz de quem é na tela; quem recebe o aviso continua o mesmo.
    'areas' => [
        'comercial' => env('AREA_COMERCIAL', 'felipehenriquegat@gmail.com'),
        'administrativo' => env('AREA_ADMINISTRATIVO', 'felipehenriquegat@gmail.com'),
        'suporte' => env('AREA_SUPORTE', 'alexandreblankl@outlook.com'),
        'desenvolvimento' => env('AREA_DESENVOLVIMENTO', 'rossinidesouza06@gmail.com'),
    ],

    // API Executiva de leitura (spec api-executiva-leitura): a ÚNICA conta que o token `executivo:ler` pode
    // representar, e a validade dele. Fixa por e-mail e não por parâmetro: nenhuma rota recebe `user_id`.
    'executivo' => [
        'conta' => env('EXECUTIVO_CONTA', 'felipehenriquegat@gmail.com'),
        'validade_dias' => (int) env('EXECUTIVO_TOKEN_DIAS', 30),
        // Sem leitura da caixa há mais que isso, o e-mail vai como `desatualizado`. 60 é escolha, não medida.
        'email_desatualizado_min' => (int) env('EXECUTIVO_EMAIL_DESATUALIZADO_MIN', 60),
        // Desde quando o Matriz é a fonte do financeiro da Alfa (antes, o Gestor). Premissa a confirmar com o Felipe.
        'financeiro_desde' => env('EXECUTIVO_FINANCEIRO_DESDE', '2026-10-01'),
    ],

    // As conversas do T3 ligadas às tarefas (T-942): a ÚNICA conta que vê e grava o link. É por e-mail e não por
    // perfil porque os outros administradores também não veem: a conversa mora no computador desta pessoa.
    't3' => [
        'conta' => env('T3_CONTA', 'rossinidesouza06@gmail.com'),
    ],

    'suporte_pedro' => [
        'ligado' => env('SUPORTE_PEDRO_LIGADO', true),
        'conta' => env('SUPORTE_PEDRO_CONTA', 'felipehenriquegat@gmail.com'),
        'responsaveis' => array_filter(explode(',', (string) env('SUPORTE_PEDRO_RESPONSAVEIS', 'rossinidesouza06@gmail.com,alexandreblankl@outlook.com'))),
        // Quem responde pelo chamado que o Pedro abre (Felipe, 06/11/2026: o nº 710, o 839 e o 837 ficaram sem ninguém
        // enquanto o cliente ouvia que a equipe retornaria), pelo e-mail do usuário dele no Gestor.
        'responsavel_chamados' => env('SUPORTE_PEDRO_RESPONSAVEL_CHAMADOS', 'alexandreblankl@outlook.com'),
        'agente' => env('SUPORTE_PEDRO_AGENTE', 'claude'),
        'modelo' => env('SUPORTE_PEDRO_MODELO', 'sonnet'),
        // O horário da equipe e do cliente do cadastro (Felipe, 31/10/2026: "das 08:00 às 18:00").
        'inicio' => env('SUPORTE_PEDRO_INICIO', '08:00'),
        'fim' => env('SUPORTE_PEDRO_FIM', '18:00'),
        // Gravar o atendimento NO Gestor de produção pela máquina: liberado pelo Felipe em 21/10/2026
        // ("não registrar no Matriz; quando o pedido vier de cliente, Wallas ou Alexandre, sempre ir
        // para o Gestor"). Com false no .env, volta a ser tarefa no Matriz para lançar à mão.
        'gestor_gravar' => (bool) env('SUPORTE_PEDRO_GESTOR_GRAVAR', true),
        // As empresas do Gestor cujos clientes o Pedro atende (T-488, dono em 22/10/2026), pelo nome no retrato.
        'empresas' => array_filter(explode(',', (string) env('SUPORTE_PEDRO_EMPRESAS', 'INVEST,GW,DELTA'))),
        // A garantia: o mesmo assunto concluído há até tantos dias é reaberto, e não aberto de novo.
        'garantia_dias' => (int) env('SUPORTE_PEDRO_GARANTIA_DIAS', 90),
        // Sem resposta da IA nesse tempo, o Matriz responde sozinho e abre o atendimento.
        'reserva_segundos' => (int) env('SUPORTE_PEDRO_RESERVA_SEGUNDOS', 120),
        // A máquina reservou a gravação no Gestor e não respondeu nesse tempo: quem pediu ouve para conferir lá (T-494).
        'gravacao_sem_retorno_minutos' => (int) env('SUPORTE_PEDRO_GRAVACAO_SEM_RETORNO_MINUTOS', 10),
        // Quanto o Pedro tenta antes de passar ao especialista: o que vier primeiro.
        'limite_respostas' => (int) env('SUPORTE_PEDRO_LIMITE_RESPOSTAS', 6),
        'limite_minutos' => (int) env('SUPORTE_PEDRO_LIMITE_MINUTOS', 30),
        // Quem escreve o conhecimento do Pedro (roteiros e apresentação); quem tem `suporte` só vê.
        'editores' => array_filter(explode(',', (string) env('SUPORTE_PEDRO_EDITORES', 'felipehenriquegat@gmail.com'))),
        // Quem administra o Pedro: a lista da casa, a agenda automática e o que ele sabe (Felipe, 06/11/2026: o Alexandre
        // opera o Pedro pelo Matriz). A `conta` administra sempre, e continua sendo só ela a do runner e a dona do retrato.
        'administradores' => array_filter(explode(',', (string) env('SUPORTE_PEDRO_ADMINISTRADORES', 'felipehenriquegat@gmail.com,alexandreblankl@outlook.com'))),
    ],

    'alfamonitor' => [
        'url' => env('ALFAMONITOR_URL'),
        'api_url' => env('ALFAMONITOR_API_URL', env('ALFAMONITOR_URL')),
        'api_token' => env('ALFAMONITOR_API_TOKEN'),
    ],

    // VixOrganize (docs/specs/secretario-vixorganize): endereço e chave são da
    // conta, em Secretário → Configurações. Isto só libera http e IP privado no
    // teste local ponta a ponta — em produção, fica desligado.
    'vixorganize' => [
        'permite_local' => env('VIXORGANIZE_PERMITE_LOCAL') === 'sim',
    ],

    // Boleto da revenda (cobranca-revendas-boleto): a mesma conta do Mercado Pago
    // do Gestor (Felipe, 18/10/2026). Só no .env do servidor; sem ele, nada emite.
    'mercadopago' => [
        'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
    ],

    'telegram' => [
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id_alertas' => env('TELEGRAM_CHAT_ID_ALERTAS'),
    ],

    // Bot e grupo PRÓPRIOS dos avisos do suporte (T-822): as chaves acima são do
    // vigia, que o dono quer fora do Telegram. A chave interna repete
    // `chat_id_alertas` para o AvisoNoTelegram ler as duas do mesmo jeito.
    'telegram_suporte' => [
        'bot_token' => env('TELEGRAM_SUPORTE_BOT_TOKEN'),
        'chat_id_alertas' => env('TELEGRAM_SUPORTE_CHAT_ID'),
    ],

    // Google Agenda do Secretário (docs/specs/secretario-agenda): cliente OAuth
    // "Aplicativo da Web" da PRÓPRIA conta do dono. Sem os dois, a tela diz
    // que a integração não está configurada e nada mais muda.
    'google_secretario' => [
        'client_id' => env('GOOGLE_SECRETARIO_CLIENT_ID'),
        'client_secret' => env('GOOGLE_SECRETARIO_CLIENT_SECRET'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
