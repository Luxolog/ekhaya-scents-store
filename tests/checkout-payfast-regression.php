<?php
declare(strict_types=1);

/**
 * Lightweight checkout/PayFast regression checks.
 * These are deterministic unit/source-contract tests; DB transactions and real
 * PayFast ITN validation require a disposable MySQL fixture and network-enabled
 * integration environment and are intentionally not simulated here.
 */
require_once __DIR__ . '/../v2/server/src/PayFast.php';

$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$message}\n");
        exit(1);
    }
};

$settings = PayFast::settings([
    'payfast' => ['environment' => 'sandbox', 'merchant_id' => 'sandbox-merchant', 'merchant_key' => 'sandbox-key', 'passphrase' => 'test-pass']
]);
$assert($settings['sandbox'] === true, 'Sandbox must be the default payment environment.');
$assert($settings['host'] === 'sandbox.payfast.co.za', 'Sandbox must target the PayFast sandbox host.');
$assert(PayFast::settings(['payfast' => ['environment' => 'live']])['host'] === 'www.payfast.co.za', 'Live host selection should only occur when explicitly configured.');

$order = ['order_number' => 'ES260101ABCDEF1234', 'grand_total' => 348.00];
$buyer = ['first_name' => 'Test', 'last_name' => 'Buyer', 'email' => 'buyer@example.test', 'phone' => '0820000000'];
$fields = PayFast::checkoutFields($settings, $order, $buyer, 'https://example.test/');
$assert($fields['amount'] === '348.00', 'Hosted checkout amount must use formatted server order total.');
$assert($fields['m_payment_id'] === $order['order_number'], 'Payment reference must use the order number.');
$assert($fields['notify_url'] === 'https://example.test/api/payments/payfast/itn', 'ITN endpoint must use configured base URL.');
$assert(isset($fields['signature']) && hash_equals($fields['signature'], PayFast::signature($fields, 'test-pass')), 'Checkout fields must contain a matching signature.');

$missingCredentialsRejected = false;
try {
    PayFast::checkoutFields(PayFast::settings(['payfast' => []]), $order, $buyer, 'https://example.test');
} catch (RuntimeException $e) {
    $missingCredentialsRejected = str_contains($e->getMessage(), 'credentials are not configured');
}
$assert($missingCredentialsRejected, 'Checkout must reject missing PayFast credentials before generating hosted fields.');

$api = file_get_contents(__DIR__ . '/../v2/server/public/api/index.php');
$assert(is_string($api), 'Checkout API source must be readable.');
$assert(str_contains($api, "FILTER_VALIDATE_INT") && str_contains($api, "quantity_limit_exceeded"), 'Checkout must validate integer IDs/quantities and aggregate quantity limits.');
$assert(str_contains($api, "JOIN product_variants v ON v.product_id=p.id WHERE p.id=? AND v.id=?"), 'Variant lookup must enforce variant-to-product ownership.');
$assert(str_contains($api, "status='published'"), 'Checkout must only select published products.');
$assert(str_contains($api, "pending_payment") && str_contains($api, "paid_stock_review"), 'Payment flow must distinguish pending payment and paid stock-review states.');
$assert(str_contains($api, "ON DUPLICATE KEY UPDATE verification_status='verified'"), 'Payment event write must be idempotent on its unique key.');
$assert(str_contains($api, "UPDATE orders SET status='paid'") && str_contains($api, "UPDATE product_variants SET"), 'Verified payment path must mark order paid and conditionally deduct managed variant stock.');

echo "PASS: {$checks} checkout/PayFast regression checks\n";
