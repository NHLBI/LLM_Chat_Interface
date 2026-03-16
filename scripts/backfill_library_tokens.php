#!/usr/bin/env php
<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from CLI.\n");
    exit(1);
}

chdir(dirname(__DIR__));

$options = getopt('', [
    'id::',
    'limit::',
    'force',
]);

require_once __DIR__ . '/../get_config.php';
require_once __DIR__ . '/../db.php';

$pdo = get_connection();
$GLOBALS['pdo'] = $pdo;

$libraryId = isset($options['id']) ? (int)$options['id'] : 0;
$limit = isset($options['limit']) ? max(1, (int)$options['limit']) : 0;
$force = isset($options['force']);

$where = ['deleted = 0'];
$params = [];

if ($libraryId > 0) {
    $where[] = 'id = :id';
    $params[':id'] = $libraryId;
} elseif (!$force) {
    $where[] = '(library_token_length IS NULL OR library_token_length <= 0)';
}

$sql = 'SELECT id, name, content, library_token_length FROM library WHERE ' . implode(' AND ', $where) . ' ORDER BY id ASC';
if ($limit > 0) {
    $sql .= ' LIMIT ' . (int)$limit;
}

$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

if (!$rows) {
    echo "No matching library rows.\n";
    exit(0);
}

$update = $pdo->prepare('UPDATE library SET library_token_length = :tokens WHERE id = :id');

$count = 0;
foreach ($rows as $row) {
    $id = (int)$row['id'];
    $content = (string)($row['content'] ?? '');
    $tokens = ($content === '') ? 0 : get_token_count($content, 'cl100k_base');

    $update->execute([
        ':tokens' => $tokens,
        ':id' => $id,
    ]);

    $count++;
    echo sprintf(
        "library_id=%d name=%s chars=%d tokens=%d\n",
        $id,
        (string)($row['name'] ?? ''),
        strlen($content),
        $tokens
    );
}

echo "Updated {$count} library row(s).\n";
