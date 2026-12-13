<?php

use App\Support\SmtpConfiguration;

$smtpPort = (int) env('MAIL_PORT', 2525);
$smtpScheme = SmtpConfiguration::scheme(
    env('MAIL_SCHEME'),
    env('MAIL_ENCRYPTION'),
    $smtpPort,
);
$smtpUsername = env('MAIL_USERNAME');
$fromAddress = SmtpConfiguration::senderAddress(env('MAIL_FROM_ADDRESS'), $smtpUsername);
$smtpConfigured = SmtpConfiguration::smtpConfigured(
    env('MAIL_HOST'),
    $smtpPort,
    $smtpUsername,
    env('MAIL_PASSWORD'),
    $fromAddress,
);
$mailToken = trim((string) env('HOSTINGER_MAIL_API_TOKEN', ''));
$defaultMailer = env('MAIL_MAILER', 'log');

// Production must never fall back to a non-delivering log/array transport when
// a real provider has been configured. Explicit smtp/hostinger choices win.
$isProduction = env('APP_ENV', 'production') === 'production';
$defaultMailer = SmtpConfiguration::defaultMailer($defaultMailer, $isProduction, $mailToken, $smtpConfigured);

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

    'default' => $defaultMailer,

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
    | Supported: "smtp", "sendmail", "mailgun", "ses", "ses-v2",
    |            "postmark", "resend", "log", "array",
    |            "failover", "roundrobin"
    |
    */

    'mailers' => [

        'smtp' => [
            'transport' => 'smtp',
            'scheme' => $smtpScheme,
            'url' => env('MAIL_URL'),
            'host' => env('MAIL_HOST', '127.0.0.1'),
            'port' => $smtpPort,
            'username' => $smtpUsername,
            'password' => env('MAIL_PASSWORD'),
            'timeout' => (int) env('MAIL_TIMEOUT', 8),
            'local_domain' => env('MAIL_EHLO_DOMAIN', parse_url((string) env('APP_URL', 'http://localhost'), PHP_URL_HOST)),
        ],

        'hostinger' => [
            'transport' => 'hostinger',
            'api_token' => $mailToken,
            'mailbox_resource_id' => env('HOSTINGER_MAILBOX_RESOURCE_ID'),
            'timeout' => (int) env('MAIL_TIMEOUT', 10),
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
            'transport' => 'resend',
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
        'address' => $fromAddress,
        'name' => env('MAIL_FROM_NAME', env('APP_NAME', 'Laravel')),
    ],

];
