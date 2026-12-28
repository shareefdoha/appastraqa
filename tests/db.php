<?php
/**
 * Test helper: talks to the DISPOSABLE test database named by the KNZ_TEST_DB_* variables.
 *   php tests/db.php reset          drop every knz_ table
 *   php tests/db.php exec "SQL"     run a statement
 *   php tests/db.php query "SQL"    print the rows as JSON
 * Refuses to touch a database whose name does not contain "test".
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$host = getenv('KNZ_TEST_DB_HOST') ?: '127.0.0.1';
$name = getenv('KNZ_TEST_DB_NAME') ?: 'knz_test';
$user = getenv('KNZ_TEST_DB_USER') ?: 'root';
$pass = getenv('KNZ_TEST_DB_PASS') ?: '';
if (stripos($name, 'test') === false) {
    fwrite(STDERR, "Refusing to run: database name \"$name\" does not contain \"test\".\n");
    exit(2);
}
$port = '';
if (preg_match('/^(.+):(\d+)$/', $host, $m)) {
    $host = $m[1];
    $port = ';port=' . $m[2];
}
$pdo = new PDO("mysql:host=$host$port;dbname=$name;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$mode = $argv[1] ?? '';
$sql = $argv[2] ?? '';
if ($mode === 'reset') {
    foreach ($pdo->query("SHOW TABLES LIKE 'knz\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $pdo->exec('DROP TABLE `' . str_replace('`', '', $table) . '`');
    }
} elseif ($mode === 'exec') {
    $pdo->exec($sql);
} elseif ($mode === 'query') {
    echo json_encode($pdo->query($sql)->fetchAll());
} else {
    fwrite(STDERR, "Usage: php tests/db.php reset|exec|query [SQL]\n");
    exit(2);
}
