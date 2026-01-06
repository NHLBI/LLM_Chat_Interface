#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This helper must be run from the CLI.\n");
    exit(1);
}

$sessionData = [];
$userId = null;

if (!empty($argv[1]) && is_file($argv[1])) {
    $raw = file_get_contents($argv[1]);
    if ($raw !== false) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $sessionData = $decoded;
        }
    }
} else {
    $userId = $argv[1] ?? ('accessibility.user.' . date('YmdHis'));
}

$sessionId = bin2hex(random_bytes(16));

session_id($sessionId);
require_once __DIR__ . '/../session_init.php';
require_once __DIR__ . '/../get_config.php';

if (!isset($_SESSION['user_data'])) {
    $_SESSION['user_data'] = [];
}
if (!empty($sessionData['user_data']) && is_array($sessionData['user_data'])) {
    $_SESSION['user_data'] = array_merge($_SESSION['user_data'], $sessionData['user_data']);
}
if ($userId !== null) {
    $_SESSION['user_data']['userid'] = $userId;
}
if (empty($_SESSION['user_data']['userid'])) {
    $_SESSION['user_data']['userid'] = 'accessibility.user.' . date('YmdHis');
}

foreach ($sessionData as $key => $value) {
    if (in_array($key, ['user_data'], true)) {
        continue;
    }
    $_SESSION[$key] = $value;
}

$_SESSION['authorized'] = $_SESSION['authorized'] ?? true;
$_SESSION['splash'] = $_SESSION['splash'] ?? 'acknowledged';
$_SESSION['tokens'] = $_SESSION['tokens'] ?? [];
$_SESSION['tokens']['access_token'] = $_SESSION['tokens']['access_token'] ?? 'dev-token';
$_SESSION['LAST_ACTIVITY'] = time();
$_SESSION['LAST_REGEN'] = time();
$_SESSION['deployment'] = $_SESSION['deployment'] ?? ($config['azure']['default'] ?? 'azure-gpt4-turbo');
$_SESSION['temperature'] = $_SESSION['temperature'] ?? '0.7';
$_SESSION['reasoning_effort'] = $_SESSION['reasoning_effort'] ?? 'medium';
$_SESSION['verbosity'] = $_SESSION['verbosity'] ?? 'medium';

session_write_close();

echo 'PHPSESSID=' . $sessionId . PHP_EOL;
