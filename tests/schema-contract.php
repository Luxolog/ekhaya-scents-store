<?php
declare(strict_types=1);

/** Static contract checks for checkout-critical MySQL schema columns and constraints. */
$schema = file_get_contents(dirname(__DIR__) . '/v2/database/schema.sql');
if (!is_string($schema) || $schema === '') {
    fwrite(STDERR, "FAIL: schema.sql missing or empty\n");
    exit(1);
}
$checks = [
    'products publishes status and prices' => '/CREATE TABLE IF NOT EXISTS products\\s*\\([\\s\\S]*?status ENUM\\([\\'draft\\',\\'published\\',\\'archived\\']\\)[\\s\\S]*?regular_price DECIMAL\\(12,2\\)[\\s\\S]*?sale_price DECIMAL\\(12,2\\) NULL/s',
    'variant table carries product ownership and pricing' => '/CREATE TABLE IF NOT EXISTS product_variants\\s*\\([\\s\\S]*?product_id BIGINT UNSIGNED NOT NULL[\\s\\S]*?regular_price DECIMAL\\(12,2\\)[\\s\\S]*?sale_price DECIMAL\\(12,2\\) NULL/s',
    'orders preserve total and payment lifecycle fields' => '/CREATE TABLE IF NOT EXISTS orders\\s*\\([\\s\\S]*?order_number VARCHAR\\(50\\) NOT NULL[\\s\\S]*?status VARCHAR\\(40\\) NOT NULL[\\s\\S]*?grand_total DECIMAL\\(12,2\\)[\\s\\S]*?payment_method VARCHAR/s',
    'order items snapshot product price and quantity' => '/CREATE TABLE IF NOT EXISTS order_items\\s*\\([\\s\\S]*?product_name_snapshot VARCHAR\\(190\\) NOT NULL[\\s\\S]*?quantity DECIMAL\\(12,3\\) NOT NULL[\\s\\S]*?unit_price DECIMAL\\(12,2\\)[\\s\\S]*?line_total DECIMAL\\(12,2\\)/s',
    'payment events support gateway idempotency' => '/CREATE TABLE IF NOT EXISTS payment_events\\s*\\([\\s\\S]*?gateway VARCHAR\\(40\\) NOT NULL[\\s\\S]*?verification_status ENUM\\([\\s\\S]*?unverified[\\s\\S]*?verified[\\s\\S]*?idempotency_key VARCHAR\\(190\\) NULL[\\s\\S]*?UNIQUE KEY/s',
    'auth rate limit table supports action bucket locking' => '/CREATE TABLE IF NOT EXISTS auth_rate_limits\\s*\\([\\s\\S]*?bucket_hash CHAR\\(64\\) NOT NULL[\\s\\S]*?action VARCHAR\\(80\\) NOT NULL[\\s\\S]*?attempts INT NOT NULL[\\s\\S]*?window_started_at DATETIME NOT NULL[\\s\\S]*?blocked_until DATETIME NULL[\\s\\S]*?UNIQUE KEY/s',
];
$failed = [];
foreach ($checks as $name => $pattern) {
    if (!preg_match($pattern, $schema)) {
        $failed[] = $name;
        fwrite(STDERR, "FAIL: " . $name . "\n");
    }
}
if ($failed) exit(1);
echo "PASS: " . count($checks) . " checkout schema contract checks\n";
