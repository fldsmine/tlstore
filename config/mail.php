<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Mailer
    |--------------------------------------------------------------------------
    |
    | This option controls the default mailer that is used to send all email
    | messages unless another mailer is explicitly specified when sending
    | the message. All additional mailers can be configured within the
    | "mailers" array. Examples of each type of mailer are provided.
    |
    */

    'default' => env('MAIL_MAILER', 'smtp'),

    /*
    |--------------------------------------------------------------------------
    | Mailer Configurations
    |--------------------------------------------------------------------------
    |
    | Here you may configure all of the mailers used by your application plus
    | their respective settings. Several examples have been configured for
    | you and you are free to add your own as your application requires.
    |
    | Laravel supports a variety of mail "transport" drivers that can be used
    | when delivering an email. You may specify which one you're using for
    | your mailers below. You may also add additional mailers if needed.
    |
    | Supported: "smtp", "sendmail", "ses", "ses-v2", "postmark", "log", "array",
    |            "failover", "roundrobin"
    |
    | The configured "mailgun", "resend" and "mailjet" entries use SMTP relays.
    | "brevo" is a custom transport (App\Application\Mail\BrevoTransport) that
    | posts to Brevo's transactional API over HTTPS; see docs/mail-brevo.md.
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => env('MAIL_SCHEME'),
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => env('MAIL_PORT', 2525),
            'username' => env('MAIL_USERNAME'),
            'password' => env('MAIL_PASSWORD'),
            'timeout' => null,
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'mailgun' => [
            'transport' => 'smtp',
            'scheme' => env('MAILGUN_SCHEME', 'smtp'),
            'host' => env('MAILGUN_SMTP_HOST', 'smtp.mailgun.org'),
            'port' => env('MAILGUN_SMTP_PORT', 587),
            'username' => env('MAILGUN_SMTP_USERNAME'),
            'password' => env('MAILGUN_SMTP_PASSWORD'),
            'timeout' => null,
        ],

        // Mailjet's SMTP relay uses the API key as the username and secret key as password.
        'mailjet' => [
            'transport' => 'smtp',
            'scheme' => env('MAILJET_SCHEME', 'smtp'),
            'host' => env('MAILJET_SMTP_HOST', 'in-v3.mailjet.com'),
            'port' => env('MAILJET_SMTP_PORT', 587),
            'username' => env('MAILJET_API_KEY'),
            'password' => env('MAILJET_SECRET_KEY'),
            'timeout' => null,
        ],

        'ses' => [
            'transport' => 'ses',
        ],

        'postmark' => [
            'transport' => 'postmark',
            // 'message_stream_id' => env('POSTMARK_MESSAGE_STREAM_ID'),
            // 'client' => [
            //     'timeout' => 5,
            // ],
        ],

        'resend' => [
            // Resend's SMTP relay avoids a separate transport package.
            'transport' => 'smtp',
            'scheme' => env('RESEND_SCHEME', 'smtps'),
            'host' => env('RESEND_SMTP_HOST', 'smtp.resend.com'),
            'port' => env('RESEND_SMTP_PORT', 465),
            'username' => env('RESEND_SMTP_USERNAME', 'resend'),
            'password' => env('RESEND_API_KEY'),
            'timeout' => null,
        ],

        // Brevo (ex-Sendinblue) is called over HTTPS: the dashboard key
        // (`xkeysib-…`) is an API key, not an SMTP password. The transport is
        // registered in AppServiceProvider with Mail::extend('brevo', …).
        // A host that cannot reach api.brevo.com can use the `smtp` mailer
        // against smtp-relay.brevo.com instead; see docs/mail-brevo.md.
        'brevo' => [
            'transport' => 'brevo',
            'api_key' => env('BREVO_API_KEY'),
            'base_url' => env('BREVO_BASE_URL', 'https://api.brevo.com'),
            'timeout' => (int) env('BREVO_TIMEOUT', 15),
        ],

        'sendmail' => [
            'transport' => 'sendmail',
            'path' => env('MAIL_SENDMAIL_PATH', '/usr/sbin/sendmail -bs -i'),
        ],

        'log' => [
            'transport' => 'log',
            'channel' => env('MAIL_LOG_CHANNEL'),
        ],

        'array' => [
            'transport' => 'array',
        ],

        'failover' => [
            'transport' => 'failover',
            'mailers' => [
                'smtp',
                'log',
            ],
            'retry_after' => 60,
        ],

        'roundrobin' => [
            'transport' => 'roundrobin',
            'mailers' => [
                'ses',
                'postmark',
            ],
            'retry_after' => 60,
        ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | You may wish for all emails sent by your application to be sent from
    | the same address. Here you may specify a name and address that is
    | used globally for all emails that are sent by your application.
    |
    */

    'from' => [
        'address' => env('MAIL_FROM_ADDRESS', 'hello@example.com'),
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
