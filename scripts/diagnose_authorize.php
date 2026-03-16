<?php
declare(strict_types=1);

// CLI diagnostic helper for callback authorization behavior.
if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "Run this script from CLI.\n");
    exit(1);
}

session_start();
$_GET['debug'] = '1';

$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Failed to resolve project root.\n");
    exit(1);
}

$callbackDir = $root . '/callback';
chdir($callbackDir);
require $callbackDir . '/auth.php';

$hardcodedUser = $argv[1] ?? 'rhodeskm';
$mockIdentities = [
    $hardcodedUser,
    $hardcodedUser . '@nih.gov',
    'kirby.rhodes@nih.gov',
];

echo "Auth diagnostics for hardcoded user: {$hardcodedUser}\n";
echo "Working directory: " . getcwd() . "\n\n";

foreach ($mockIdentities as $identity) {
    $_SESSION['user_data'] = [
        'userid' => preg_replace('/@.*/', '', $identity),
    ];

    echo "=== authorize(\"{$identity}\") ===\n";
    $result = authorize($identity);
    echo "\nRESULT: " . ($result ? 'AUTHORIZED' : 'DENIED') . "\n";
    echo "Session userid after authorize(): " . ($_SESSION['user_data']['userid'] ?? '') . "\n\n";
}

