<?php

declare(strict_types=1);

// Each PHPUnit process must have an isolated key and must bypass any application config cache.
$testConfiguration = [
    'APP_KEY' => 'base64:'.base64_encode(random_bytes(32)),
    'APP_CONFIG_CACHE' => sys_get_temp_dir().'/foundationos-phpunit-'.bin2hex(random_bytes(16)).'.php',
];

foreach ($testConfiguration as $name => $value) {
    $_ENV[$name] = $_SERVER[$name] = $value;
    putenv("{$name}={$value}");
}

require dirname(__DIR__).'/vendor/autoload.php';
