<?php

require 'vendor/autoload.php';

use danog\MadelineProto\API;
use danog\MadelineProto\Logger;
use danog\MadelineProto\Settings;
use danog\MadelineProto\Settings\AppInfo;
use danog\MadelineProto\Settings\Logger as LoggerSettings;
use danog\MadelineProto\Settings\Connection;
use danog\MadelineProto\Stream\MTProtoTransport\ObfuscatedStream;
use danog\MadelineProto\Stream\Proxy\SocksProxy;

$config = require __DIR__ . '/config.php';

$connection = (new Connection())
    ->addProxy(
        SocksProxy::class,
        [
            'address' => '127.0.0.1',
            'port' => 10808,
            // 'secret' => 'eeNEgYdJvXrFGRMCIMJdCQ',
        ]
    );

$settings = (new Settings)
    ->setAppInfo(
        (new AppInfo)
            ->setApiId($config['api_id'])
            ->setApiHash($config['api_hash'])
    )
    ->setConnection($connection)
    ->setLogger(
        (new LoggerSettings)
            ->setType(Logger::LOGGER_ECHO)
            ->setLevel(Logger::NOTICE)
    );

$MadelineProto = new API(
    __DIR__ . '/session.madeline',
    $settings
);

$MadelineProto->start();

$me = $MadelineProto->getSelf();

echo "\n✅ وارد شدی: @{$me['username']} (ID: {$me['id']})\n";
echo "Admin ID: {$me['id']}\n";