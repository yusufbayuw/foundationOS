<?php

/** Compare the historical CI key with the active release configuration. */
declare(strict_types=1);

use Illuminate\Foundation\Bootstrap\LoadEnvironmentVariables;

if (PHP_SAPI !== 'cli') {
    exit(3);
}

if (! defined('FOUNDATIONOS_ISOLATED_KEY_COMPARE')) {
    $status = 3;

    if (function_exists('proc_open')) {
        try {
            $process = @proc_open(
                [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', '-r',
                    'define("FOUNDATIONOS_ISOLATED_KEY_COMPARE", true); require $argv[1];',
                    __FILE__],
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', '/dev/null', 'w'],
                    2 => ['file', '/dev/null', 'w'],
                ],
                $pipes,
            );

            if (is_resource($process)) {
                $status = proc_close($process);
            }
        } catch (Throwable) {
            $status = 3;
        }
    }

    $status = in_array($status, [0, 2], true) ? $status : 3;
    fwrite(STDOUT, match ($status) {
        0 => "NO MATCH\n",
        2 => "MATCH\n",
        default => "NOT VERIFIED\n",
    });

    exit($status);
}

// Only the child handles key material. Its diagnostic streams are discarded.
$root = dirname(__DIR__, 2);
$revision = 'c86503e705fab8872b26033b61dc1235deb854e0';
$source = $revision.':.github/workflows/tests.yml';

$keyBytes = static function (mixed $key): ?string {
    if (! is_string($key) || $key === '') {
        return null;
    }

    $bytes = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

    return is_string($bytes) && $bytes !== '' ? $bytes : null;
};

try {
    $lines = [];
    $gitStatus = 1;
    exec('git -C '.escapeshellarg($root).' show '.escapeshellarg($source), $lines, $gitStatus);

    if ($gitStatus !== 0 || ! preg_match('/^\h*APP_KEY\h*:\h*["\x27]?(base64:[A-Za-z0-9+\/=]+)["\x27]?\h*$/m', implode("\n", $lines), $matches)) {
        exit(3);
    }

    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $historical = $keyBytes($matches[1]);

    if ($app->configurationIsCached()) {
        $cached = require $app->getCachedConfigPath();
        $current = $keyBytes($cached['app']['key'] ?? null);
    } else {
        (new LoadEnvironmentVariables)->bootstrap($app);
        $config = require $root.'/config/app.php';
        $current = $keyBytes($config['key'] ?? null);
    }

    exit($current === null || $historical === null ? 3 : (hash_equals($historical, $current) ? 2 : 0));
} catch (Throwable) {
    exit(3);
}
