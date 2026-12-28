<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Alexa Skill ID
    |--------------------------------------------------------------------------
    |
    | Identificador da skill registrado no Alexa Developer Console. Toda
    | requisição recebida deve trazer este mesmo applicationId na sessão.
    |
    */

    'application_id' => env('ALEXA_SKILL_ID'),

    /*
    |--------------------------------------------------------------------------
    | Timestamp tolerance
    |--------------------------------------------------------------------------
    |
    | Tolerância máxima, em segundos, entre o timestamp da requisição e o
    | relógio do servidor (padrão de certificação Amazon: 150 segundos).
    |
    */

    'timestamp_tolerance' => 150,

    /*
    |--------------------------------------------------------------------------
    | Certificate chain
    |--------------------------------------------------------------------------
    |
    | Regras para a URL HTTPS da cadeia de certificados da Amazon.
    |
    */

    'certificate' => [
        'required_san' => 'echo-api.amazon.com',
        'cache_ttl_hours' => 24,
        // Override opcional do bundle de CAs usado para ancorar a cadeia.
        // Null usa openssl.cafile ou o trust store padrão do SO/PHP.
        'trust_store' => env('ALEXA_CERT_TRUST_STORE'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Skill OAuth client (account linking)
    |--------------------------------------------------------------------------
    |
    | O client confidencial da skill é criado no Passport com as redirect URIs
    | copiadas do Alexa Developer Console. client_id e client_secret vivem
    | apenas no ambiente e nunca são versionados.
    |
    */

    'client' => [
        'name' => env('ALEXA_SKILL_CLIENT_NAME', 'Alexa Lista de Compras LGF'),
        'id' => env('ALEXA_SKILL_CLIENT_ID'),
        'secret' => env('ALEXA_SKILL_CLIENT_SECRET'),
        'redirect_uris' => [
            'pitangui' => env('ALEXA_SKILL_REDIRECT_URI_PITANGUI'),
            'layla' => env('ALEXA_SKILL_REDIRECT_URI_LAYLA'),
            'na' => env('ALEXA_SKILL_REDIRECT_URI_NA'),
        ],
    ],

    'scopes' => [
        'lista:read',
        'lista:write',
    ],

    /*
    |--------------------------------------------------------------------------
    | Rate limit (RNF-03)
    |--------------------------------------------------------------------------
    |
    | Limite duplo do endpoint POST /api/alexa: por token/usuário (fluxo de voz)
    | e por IP como guarda anti-DoS (IPs de egress da Amazon são compartilhados).
    |
    */

    'rate_limit' => [
        'per_token' => (int) env('ALEXA_RATE_LIMIT_PER_TOKEN', 60),
        'per_ip' => (int) env('ALEXA_RATE_LIMIT_PER_IP', 1000),
    ],

];
