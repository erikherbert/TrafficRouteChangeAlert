#!/usr/bin/env php
<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo 'This script can only be executed from the command line.' . PHP_EOL;
    exit(1);
}

require __DIR__ . '/src/GoogleRoutesClient.php';
require __DIR__ . '/src/Storage.php';
require __DIR__ . '/src/Mailer.php';
require __DIR__ . '/src/RouteChecker.php';

$arguments = $argv;
array_shift($arguments);

$resetReference = false;

foreach ($arguments as $argument) {
    if ($argument === '--reset-reference') {
        $resetReference = true;
        continue;
    }

    fwrite(STDERR, sprintf('Unknown option: %s%s', $argument, PHP_EOL));
    fwrite(STDERR, 'Supported: php check-route.php [--reset-reference]' . PHP_EOL);
    exit(1);
}

try {
    $config = RouteChecker::loadConfigFile(__DIR__ . '/config.php');
    $storage = new Storage($config['storage_file']);
    $client = new GoogleRoutesClient($config['google_api_key']);
    $mailer = new Mailer($config['notify_email'], $config['from_email']);
    $checker = new RouteChecker($config, $client, $storage, $mailer);
    $result = $checker->run($resetReference);

    echo '[RouteChecker] ' . $result['message'] . PHP_EOL;
    echo 'Status: ' . $result['status'] . PHP_EOL;
    echo 'Email sent: ' . ($result['email_sent'] ? 'yes' : 'no') . PHP_EOL;

    if (!empty($result['reasons']) && is_array($result['reasons'])) {
        echo 'Reasons:' . PHP_EOL;

        foreach ($result['reasons'] as $reason) {
            echo '- ' . $reason . PHP_EOL;
        }
    }

    exit($result['ok'] ? 0 : 1);
} catch (Throwable $exception) {
    fwrite(STDERR, '[RouteChecker] Error: ' . $exception->getMessage() . PHP_EOL);
    exit(1);
}
