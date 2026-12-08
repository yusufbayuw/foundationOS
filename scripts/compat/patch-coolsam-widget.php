<?php

/**
 * Temporary, reproducible compatibility adapter for coolsam/modules v5.3.2.
 *
 * Filament 5.12 adds a required Filesystem parameter to MakeWidgetCommand.
 * Both the released package and upstream 5.x still override handle() without
 * that parameter. Preserve the original command behavior and pass the argument
 * through. Remove this adapter after upgrading to an upstream fixed release.
 * Never edit a different vendor file/version or skip package discovery.
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
$file = $root.'/vendor/coolsam/modules/src/Commands/ModuleMakeFilamentWidgetCommand.php';
$original = 'b77d51f9570089fe2a3cc687fe556cd71c77813866d0423ea5cf58a809f726f4';
$patched = '7e1d4ee0d91a2dd2fb707c9886489f93193cf57bdc4c94b822664da6ec6270d9';
$temporary = null;

try {
    $contents = file_get_contents($file);
    if ($contents === false) {
        throw new RuntimeException('Coolsam widget command is missing.');
    }
    $digest = hash('sha256', $contents);
    if (hash_equals($patched, $digest)) {
        echo "Coolsam widget compatibility adapter already applied.\n";
        exit(0);
    }
    if (! hash_equals($original, $digest)) {
        throw new RuntimeException('Unexpected Coolsam widget source; review the upstream release and retire/update this adapter.');
    }

    $contents = str_replace(
        ['public function handle(): int', 'return parent::handle();'],
        ['public function handle(\\Illuminate\\Filesystem\\Filesystem $filesystem): int', 'return parent::handle($filesystem);'],
        $contents,
        $count,
    );
    if ($count !== 2 || ! hash_equals($patched, hash('sha256', $contents))) {
        throw new RuntimeException('Coolsam widget compatibility patch did not produce the expected digest.');
    }

    $temporary = tempnam(dirname($file), '.fos-widget-');
    $permissions = fileperms($file);
    if ($temporary === false || $permissions === false
        || file_put_contents($temporary, $contents, LOCK_EX) !== strlen($contents)
        || ! chmod($temporary, $permissions & 0777)
        || ! rename($temporary, $file)) {
        throw new RuntimeException('Unable to atomically apply Coolsam widget compatibility adapter.');
    }
    $temporary = null;
    echo "Applied verified Coolsam widget compatibility adapter.\n";
} catch (Throwable $exception) {
    if (is_string($temporary) && is_file($temporary)) {
        unlink($temporary);
    }
    fwrite(STDERR, 'Coolsam widget compatibility failure: '.$exception->getMessage()."\n");
    exit(1);
}
