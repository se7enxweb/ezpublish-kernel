<?php

/**
 * Checks that a job has the database it is meant to have.
 *
 * database-check.php <mysql|mariadb|postgresql> <version> <empty|used>
 *
 * "empty": no tables yet, before the tests. "used": the tests have left their tables with content in it.
 */
[, $product, $version, $state] = $argv + ['', '', '', ''];

$url = parse_url((string)getenv('DATABASE'));
$name = ltrim($url['path'] ?? '', '/');
$driver = $url['scheme'] ?? '';
$connection = new PDO(
    sprintf('%s:host=%s;port=%d;dbname=%s', $driver, $url['host'] ?? '', $url['port'] ?? 0, $name),
    $url['user'] ?? '',
    $url['pass'] ?? '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);

$found = (string)$connection->query('SELECT VERSION()')->fetchColumn();
if ($driver === 'pgsql') {
    $foundProduct = 'postgresql';
    $foundVersion = (string)$connection->query('SHOW server_version')->fetchColumn();
} else {
    $foundProduct = stripos($found, 'mariadb') !== false ? 'mariadb' : 'mysql';
    $foundVersion = $found;
}

$problems = [];
if ($foundProduct !== $product || preg_match('/^' . preg_quote($version, '/') . '(\D|$)/', $foundVersion) !== 1) {
    $problems[] = "expected $product $version";
}

$schema = $driver === 'pgsql' ? 'current_schema()' : 'DATABASE()';
$tables = (int)$connection
    ->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = $schema")
    ->fetchColumn();
$rows = 0;
if ($state === 'empty' && $tables !== 0) {
    $problems[] = 'the database is not empty';
}
if ($state === 'used') {
    $rows = $tables === 0 ? 0 : (int)$connection->query('SELECT COUNT(*) FROM ezcontentobject')->fetchColumn();
    if ($rows === 0) {
        $problems[] = 'the tests did not use this database';
    }
}

echo "$found\n$tables tables" . ($state === 'used' ? ", $rows content items" : '') . "\n";
echo $problems === [] ? "This is the expected database.\n" : 'WRONG: ' . implode(', ', $problems) . "\n";
exit($problems === [] ? 0 : 1);
