<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

if (in_array('--help', $argv ?? [], true) || in_array('-h', $argv ?? [], true)) {
    echo "Usage: php scripts/make_master_key.php [--length=32]\n";
    echo "Generates a random break-glass master key (min 24 chars) and its bcrypt hash.\n";
    exit(0);
}

$length = 32;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--length=')) {
        $length = max(24, (int)substr($arg, 9));
    }
}

$alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789!@#$%^&*_-+=';
$maxIdx = strlen($alphabet) - 1;
$key = '';
for ($i = 0; $i < $length; $i++) {
    $key .= $alphabet[random_int(0, $maxIdx)];
}

$hash = password_hash($key, PASSWORD_BCRYPT, ['cost' => 12]);
if ($hash === false) {
    fwrite(STDERR, "Failed to hash master key.\n");
    exit(1);
}

echo "Generated Master Key (save in your password manager; shown ONCE):\n";
echo $key . "\n\n";
echo "Add these lines to your .env:\n";
echo "MASTER_KEY_ENABLED=true\n";
echo "PLATFORM_MASTER_KEY_HASH=" . $hash . "\n";
