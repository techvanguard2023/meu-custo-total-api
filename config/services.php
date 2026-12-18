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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Bot API do Telegram (cada loja usa o bot dela; a URL só muda em teste)
    'telegram' => [
        'api_url' => env('TELEGRAM_API_URL', 'https://api.telegram.org'),
        // Bot da plataforma (avisos da loja no Telegram do dono): criado no @BotFather pela equipe
        'platform_token' => env('PLATFORM_TELEGRAM_BOT_TOKEN'),
        'platform_username' => env('PLATFORM_TELEGRAM_BOT_USERNAME'),
        // Segredo do webhook (telegram:set-webhook). Vazio = sem webhook: o app lê as atualizações quando precisa
        'webhook_secret' => env('TELEGRAM_WEBHOOK_SECRET'),
        // Atendimento pelo bot da loja (fase 5): endereço público https onde o Telegram entrega as mensagens.
        // Vazio = APP_URL.
        'bot_webhook_base' => env('TELEGRAM_BOT_WEBHOOK_BASE'),
    ],

    'stripe' => [
        'price_essential' => env('STRIPE_PRICE_ESSENTIAL'),
        'price_pro' => env('STRIPE_PRICE_PRO'),
    ],

    'waha' => [
        'url' => env('WAHA_URL'),
        'api_key' => env('WAHA_API_KEY'),
        // Webhook do fluxo do bot (n8n) aplicado em toda sessão nova — o lojista não vê nem edita
        'default_webhook_url' => env('WAHA_DEFAULT_WEBHOOK_URL'),
    ],

    // Fluxos do n8n chamados pelo backend. Texto de oferta por IA: webhook do fluxo "Texto de oferta (IA)";
    // o segredo vai no header X-Webhook-Secret e o fluxo recusa chamada sem ele.
    'n8n' => [
        'offer_text_webhook' => env('N8N_OFFER_TEXT_WEBHOOK_URL'),
        'webhook_secret' => env('N8N_WEBHOOK_SECRET'),
        // Webhook do fluxo do bot de atendimento (o mesmo que o WAHA chama): o atendimento pelo Telegram repassa
        // as conversas para ele no formato do WAHA. Vazio = sem atendimento pelo Telegram.
        'bot_webhook' => env('N8N_BOT_WEBHOOK_URL'),
    ],

    // Custos da OpenAI na área admin (Financeiro): chave de ADMINISTRADOR da organização (sk-admin-...), só leitura
    // de custos — não é a chave usada pelo bot/IA. Sem ela, o custo da OpenAI fica de fora do lucro.
    'openai' => [
        'admin_key' => env('OPENAI_ADMIN_KEY'),
    ],

    // Contas da plataforma (separadas por vírgula) que veem as configurações técnicas: webhook, tokens, endpoints
    'platform' => [
        'admin_emails' => array_values(array_filter(array_map(
            fn ($email) => strtolower(trim($email)),
            explode(',', (string) env('PLATFORM_ADMIN_EMAILS', ''))
        ))),
        // Área admin só com login em dois fatores ligado
        'require_2fa' => (bool) env('PLATFORM_ADMIN_REQUIRE_2FA', true),
        // Chamados de suporte: WhatsApp de quem atende (separados por vírgula) e a sessão da WAHA que envia o aviso
        'support_whatsapp' => array_values(array_filter(array_map(
            fn ($phone) => preg_replace('/\D/', '', $phone),
            explode(',', (string) env('PLATFORM_SUPPORT_WHATSAPP', ''))
        ))),
        'support_waha_session' => env('PLATFORM_WAHA_SESSION'),
        // Teste grátis do Pro pra quem se cadastra (dias; 0 desliga)
        'pro_trial_days' => (int) env('PRO_TRIAL_DAYS', 14),
    ],

    // API de afiliados da Shopee (Achadinhos): endereço oficial do Brasil; trocar só pra testes
    'shopee_affiliate' => [
        'endpoint' => env('SHOPEE_AFFILIATE_ENDPOINT'),
    ],

    // Domínio próprio do catálogo (Pro): cadastra o domínio do lojista no projeto do frontend na Vercel
    'vercel' => [
        'token' => env('VERCEL_API_TOKEN'),
        'project_id' => env('VERCEL_PROJECT_ID'),
        'team_id' => env('VERCEL_TEAM_ID'),
    ],

    // Pagamento online (Pro): app da plataforma no Mercado Pago. Cada loja conecta a própria conta pelo botão
    // "Conectar com Mercado Pago" (OAuth) — o dinheiro cai direto na conta da loja.
    'mercadopago' => [
        'client_id' => env('MERCADOPAGO_CLIENT_ID'),
        'client_secret' => env('MERCADOPAGO_CLIENT_SECRET'),
        // Assinatura secreta dos webhooks (confere o x-signature de cada aviso)
        'webhook_secret' => env('MERCADOPAGO_WEBHOOK_SECRET'),
        // Precisa ser igual à "URL de redirecionamento" cadastrada no app
        'redirect_uri' => env('MERCADOPAGO_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/mercadopago/callback'),
        // Só para testes locais: Access Token de uma conta de teste vendedora (dispensa o OAuth)
        'test_access_token' => env('MERCADOPAGO_TEST_ACCESS_TOKEN'),
    ],

    // Pagamento online pelo PagBank (alternativa ao Mercado Pago; a loja usa um dos dois). Aplicação da plataforma
    // no PagBank Connect: cada loja autoriza a própria conta e o dinheiro cai direto nela.
    'pagbank' => [
        // true = sandbox (sandbox.api.pagseguro.com / connect.sandbox.pagbank.com.br). Em produção é sempre a API
        // real, mesmo com PAGBANK_SANDBOX=true esquecido no .env; fora dela, sandbox por padrão.
        'sandbox' => env('APP_ENV') === 'production' ? false : (bool) env('PAGBANK_SANDBOX', true),
        // Aplicação Connect (POST /oauth2/application): client_id e client_secret
        'client_id' => env('PAGBANK_CLIENT_ID'),
        'client_secret' => env('PAGBANK_CLIENT_SECRET'),
        // Token da conta PagBank da plataforma: troca do código pelo acesso da loja e chave pública dos webhooks
        'platform_token' => env('PAGBANK_PLATFORM_TOKEN'),
        // Precisa ser igual ao redirect_uri cadastrado na aplicação
        'redirect_uri' => env('PAGBANK_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/pagbank/callback'),
        // Endereço que o PagBank chama nos avisos de pagamento (precisa ser público, HTTPS em produção)
        'webhook_url' => env('PAGBANK_WEBHOOK_URL', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/webhooks/pagbank'),
        // Só para testes locais: token de uma conta sandbox vendedora (dispensa o Connect)
        'test_access_token' => env('PAGBANK_TEST_ACCESS_TOKEN'),
    ],

    // Frete (Melhor Envio): app da plataforma cadastrado em Integrações → Área Dev; cada loja conecta a própria conta
    // Chave do fluxo do bot no n8n (um fluxo para todas as lojas): com o cabeçalho X-Bot-Session, a chamada vale para
    // a loja dona daquela sessão do WhatsApp. Ver App\Http\Middleware\ResolveBotSession.
    'bot' => [
        'service_token' => env('BOT_SERVICE_TOKEN'),
    ],

    'melhorenvio' => [
        'client_id' => env('MELHORENVIO_CLIENT_ID'),
        'client_secret' => env('MELHORENVIO_CLIENT_SECRET'),
        'sandbox' => (bool) env('MELHORENVIO_SANDBOX', false),
        // Só para desenvolvimento: aponta para um servidor de mentira no lugar do Melhor Envio
        'base_url' => env('MELHORENVIO_BASE_URL'),
        // Precisa ser igual à "URL de redirecionamento" cadastrada no app
        'redirect_uri' => env('MELHORENVIO_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/api/v1/melhorenvio/callback'),
        // Identificação exigida pela API no User-Agent: "Nome (e-mail de contato)"
        'user_agent' => env('MELHORENVIO_USER_AGENT', 'Meu Custo Total (suporte@meucustototal.com.br)'),
        // Só para testes locais: token do sandbox gerado no painel (dispensa o OAuth)
        'test_access_token' => env('MELHORENVIO_TEST_ACCESS_TOKEN'),
    ],

    // Skill da Alexa (Pro): a Alexa pergunta pelas entregas em POST /api/v1/alexa
    'alexa' => [
        // ID da skill no Alexa Developer Console (amzn1.ask.skill....): requisição de outra skill é recusada
        'skill_id' => env('ALEXA_SKILL_ID'),
        // Ligação de conta (Account Linking no console): o mesmo Client ID e Secret cadastrados lá
        'client_id' => env('ALEXA_CLIENT_ID'),
        'client_secret' => env('ALEXA_CLIENT_SECRET'),
        // "Alexa Redirect URLs" que o console mostra, separadas por vírgula
        'redirect_uris' => env('ALEXA_REDIRECT_URIS'),
        // Só pra testar antes do login da loja existir: este usuário da Alexa fala com a loja deste e-mail
        'dev_user_id' => env('ALEXA_DEV_USER_ID'),
        'dev_email' => env('ALEXA_DEV_EMAIL'),
        // Resumo diário (lembrete): Client ID e Secret do Skill Messaging — no console, aba "Permissions" da skill
        'messaging_client_id' => env('ALEXA_MESSAGING_CLIENT_ID'),
        'messaging_client_secret' => env('ALEXA_MESSAGING_CLIENT_SECRET'),
        // Conta de teste da certificação: entregas de demonstração renovadas todo dia (alexa:demo-deliveries)
        'demo_email' => env('ALEXA_DEMO_EMAIL'),
    ],

    // Instagram (Login do Instagram, conta profissional): app da Meta → Instagram → "API setup with Instagram login".
    // Redirect padrão: APP_URL/api/v1/instagram/callback (cadastre o mesmo no app da Meta).
    'instagram' => [
        'client_id' => env('INSTAGRAM_CLIENT_ID'),
        'client_secret' => env('INSTAGRAM_CLIENT_SECRET'),
        'redirect_uri' => env('INSTAGRAM_REDIRECT_URI'),
        // Apps novos da Meta (sem "Login do Instagram"): ID da configuração do login unificado em
        // Casos de uso → API do Instagram → "Configuração da API com login unificado". Usa o app do Facebook.
        'config_id' => env('INSTAGRAM_CONFIG_ID'),
        'graph_version' => env('INSTAGRAM_GRAPH_VERSION', 'v23.0'),
    ],

    // Página do Facebook: app da Meta com "Login do Facebook" (pages_show_list, pages_manage_posts, pages_read_engagement).
    // Redirect padrão: APP_URL/api/v1/facebook/callback (cadastre o mesmo no app da Meta).
    'facebook' => [
        'app_id' => env('FACEBOOK_APP_ID'),
        'app_secret' => env('FACEBOOK_APP_SECRET'),
        'redirect_uri' => env('FACEBOOK_REDIRECT_URI'),
        'graph_version' => env('FACEBOOK_GRAPH_VERSION', 'v23.0'),
    ],

    'frontend_url' => env('FRONTEND_URL', 'http://localhost:3000'),

    // Site de apresentação (links de indicação: LANDING_URL/?ref=CODIGO)
    'landing_url' => env('LANDING_URL', 'https://www.meucustototal.com.br'),

];
