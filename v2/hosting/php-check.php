<?php
declare(strict_types=1);

/*
 * Temporary, read-only cPanel compatibility check.
 * Upload only for a brief test, visit once, then DELETE this file.
 * Does not print environment variables, paths, credentials or phpinfo().
 */
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');

$required = ['PDO', 'pdo_mysql', 'curl', 'openssl', 'json', 'mbstring', 'fileinfo'];
$loaded = array_map('strtolower', get_loaded_extensions());
$checks = [
    'PHP >= 8.2' => version_compare(PHP_VERSION, '8.2.0', '>='),
    'PDO class' => class_exists(PDO::class),
    'PDO MySQL driver' => in_array('pdo_mysql', $loaded, true) && in_array('mysql', PDO::getAvailableDrivers(), true),
    'cURL' => function_exists('curl_init'),
    'OpenSSL' => extension_loaded('openssl'),
    'JSON' => extension_loaded('json'),
    'mbstring' => extension_loaded('mbstring'),
    'fileinfo' => extension_loaded('fileinfo'),
];
echo "Ekhaya Scents hosting compatibility check\n";
echo "PHP version: " . PHP_VERSION . "\n\n";
foreach ($checks as $name => $ok) {
    echo ($ok ? '[PASS] ' : '[CHECK] ') . $name . "\n";
}
echo "\nThis check does not connect to or modify any database.\n";
echo "Delete this diagnostic file immediately after checking.\n";
