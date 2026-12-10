<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS)
    |--------------------------------------------------------------------------
    |
    | La SPA Angular consume la API con cookies (Sanctum SPA), por lo que los
    | orígenes deben ser explícitos y `supports_credentials` debe estar en
    | true. Con `allowed_origins => ['*']` el navegador rechaza la cookie.
    |
    | En desarrollo se usa el proxy de Vite (:4200) y también se permiten los
    | accesos directos desde la IP LAN y el dominio Herd. En producción se
    | añade el dominio real vía FRONTEND_URL en .env.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    // Los orígenes de desarrollo solo se aceptan fuera de producción.
    'allowed_origins' => array_values(array_unique(array_filter(array_merge(
        env('APP_ENV') === 'production' ? [] : [
            'http://localhost:4200',
            'http://127.0.0.1:4200',
            'http://localhost:8000',
            'http://127.0.0.1:8000',
            'http://192.168.1.5:4200',
            'http://gestiorubycristancho.test:4200',
            'http://gestiorubycristancho.test',
        ],
        [env('FRONTEND_URL')],
    )))),

    'allowed_origins_patterns' => [],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => true,

];
