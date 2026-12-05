<?php

$root = '/var/lib/rental-chain-backend-test';
$release = trim(file_get_contents($root.'/backend-path'));
if (getenv('APP_ENV') !== 'testing' || getenv('DB_DATABASE') !== $root.'/test.sqlite'
    || getenv('APP_CONFIG_CACHE') !== $root.'/config.php'
    || ! preg_match('~\A/opt/rental/releases/[a-zA-Z0-9-]+/backend\z~D', $release)) {
    throw new RuntimeException('The payment harness can only use the isolated test database.');
}

require $release.'/vendor/autoload.php';
$app = require $release.'/bootstrap/app.php';
$app->useEnvironmentPath($root);
$app->useStoragePath($root.'/storage');
