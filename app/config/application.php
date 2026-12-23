<?php
// Ambiente e segredos: docs/design-docs/configuracao-ambiente.md. Sem APP_ENV vale produção.
$dev = in_array(getenv('APP_ENV'), ['development', 'test'], true);

if (!$dev)
{
    ini_set('display_errors', '0'); // o padrão do PHP sem php.ini é exibir
}

foreach (['APP_SEED', 'REST_KEY'] as $variavel)
{
    if (trim((string) getenv($variavel)) === '')
    {
        throw new RuntimeException("Variável de ambiente obrigatória ausente: {$variavel}");
    }
}

$cors = array_values(array_filter(array_map('trim', explode(',', (string) getenv('CORS_ALLOWED_ORIGINS')))));

return [
    'general' =>  [
        'timezone' => 'America/Sao_Paulo',
        'language' => 'pt',
        'application' => 'template',
        'title' => 'Adianti Template 8.1',
        'theme' => 'zoo',
        'seed' => getenv('APP_SEED'),
        'rest_key' => getenv('REST_KEY'),
        'multiunit' => '0',
        'public_view' => '0',
        'public_entry' => '',
        'debug' => $dev ? '1' : '0',
        'strict_request' => '0',
        'multi_lang' => '1',
        'require_terms' => '0',
        'concurrent_sessions' => '1',
        'lang_options' => [
          'pt' => 'Português',
          'en' => 'English',
          'es' => 'Español',
        ],
        'multi_database' => '0',
        'validate_strong_pass' => '1',
        'notification_login' => '0',
        'welcome_message' => 'Have a great jorney!',
        'request_log_service' => 'SystemRequestLogService',
        'request_log' => '0',
        'request_log_types' => 'cli,web,rest',
        /*'password_renewal_interval' => '',*/
    ],
    'recaptcha' => [
        'enabled' => '0',
        'key' => '...',
        'secret' => '...'
    ],
    'permission' =>  [
        'public_classes' => [
          'SystemRequestPasswordResetForm',
          'SystemPasswordResetForm',
          'SystemPasswordRenewalForm',
          'SystemConcurrentAccessView'
        ],
        'user_register' => '0',
        'reset_password' => '1',
        'default_groups' => '2',
        'default_screen' => '30',
        'default_units' => '1',
    ],
    'highlight' => [
        'comment' => '#808080',
        'default' => '#FFFFFF',
        'html' => '#C0C0C0',
        'keyword' => '#62d3ea',
        'string' => '#FFC472',
    ],
    'login' => [
        'logo' => '',
        'background' => ''
    ],
    'security' => [
        // Origens autorizadas para CORS (apps nativos ignoram CORS).
        // Fora de desenvolvimento só vale a lista de CORS_ALLOWED_ORIGINS; '*' é ignorado.
        'cors_allowed_origins' => $dev ? ($cors ?: ['*']) : array_values(array_diff($cors, ['*'])),
    ],
    'rate_limit' => [
        'login_max'     => 5,    // tentativas
        'login_window'  => 300,  // segundos
        'login_lockout' => 900,  // segundos de bloqueio por login após exceder
        'ip_max'        => 20,
        'ip_window'     => 300,
    ],
    'template' => [
        'navbar' => [
            'has_program_search' => '1',
            'has_notifications' => '1',
            'has_messages' => '1',
            'has_docs' => '1',
            'has_contacts' => '1',
            'has_support_form' => '1',
            'has_wiki' => '1',
            'has_news' => '1',
            'has_menu_mode_switch' => '1',
            'has_main_mode_switch' => '1'
        ],
        'dialogs' => [
            'use_swal' => '1'
        ],
        'theme' => [
            'menu_dark_color' => '#0f172a',
            'menu_mode'  => 'light',
            'main_mode'  => 'light'
        ]
    ]
];
