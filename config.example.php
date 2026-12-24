<?php

/**
 * Copy this file to config.php and fill in your own credentials.
 * Never commit config.php to version control.
 */
return [
    'api_id'        => 123456, // From https://my.telegram.org
    'api_hash'      => 'YOUR_TELEGRAM_API_HASH',
    'number'        => 989000000000,
    '2AF'           => 'YOUR_2FA_PASSWORD_IF_ENABLED',
    'admin_id'      => 123456789,
    'prefix'        => '.',
    'groq_key'      => 'YOUR_GROQ_API_KEY',
    'proxy_enabled' => PHP_OS_FAMILY === 'Windows',
    'proxy_host'    => '127.0.0.1',
    'proxy_port'    => 10808,
];
