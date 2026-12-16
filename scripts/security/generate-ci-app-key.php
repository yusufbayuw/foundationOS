<?php

declare(strict_types=1);

$environmentFile = getenv('GITHUB_ENV');

if (getenv('GITHUB_ACTIONS') !== 'true' || ! is_string($environmentFile) || $environmentFile === '') {
    fwrite(STDERR, "Expected a GitHub Actions environment file.\n");
    exit(1);
}

$key = 'base64:'.base64_encode(random_bytes(32));
$assignment = "APP_KEY={$key}\n";

fwrite(STDOUT, "::add-mask::{$key}\n");

if (@file_put_contents($environmentFile, $assignment, FILE_APPEND | LOCK_EX) !== strlen($assignment)) {
    fwrite(STDERR, "Could not write the CI application key.\n");
    exit(1);
}
