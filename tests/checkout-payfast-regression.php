<?php
declare(strict_types=1);

/**
 * Deterministic checkout/PayFast regression and source-contract checks.
 * These do not simulate live network ITN validation or a full HTTP/API+DB flow;
 * those require a separate disposable-database integration environment.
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
$assert(PayFast::signature($fields, 'test-pass') === $fields['signature'], 'Recomputing a checkout signature must be stable.');
$tampered = $fields;
$tampered['amount'] = '0.01';
$assert(!hash_equals($fields['signature'], PayFast::signature($tampered, 'test-pass')), 'Changing a signed checkout amount must invalidate its signature.');
$wrongPassphrase = PayFast::signature($fields, 'wrong-passphrase');
$assert(!hash_equals($fields['signature'], $wrongPassphrase), 'Wrong passphrase must produce a different signature.');

$missingCredentialsRejected = false;
try {
    PayFast::checkoutFields(PayFast::settings(['payfast' => []]), $order, $buyer, 'https://example.test');
} catch (RuntimeException $e) {
    $missingCredentialsRejected = str_contains($e->getMessage(), 'credentials are not configured');
}
$assert($missingCredentialsRejected, 'Checkout must reject missing PayFast credentials before generating hosted fields.');
$assert(PayFast::validateNotification([], $settings) === false, 'Empty ITN payload must be rejected without contacting PayFast.');

$api = file_get_contents(__DIR__ . '/../v2/server/public/api/index.php');
$assert(is_string($api), 'Checkout API source must be readable.');
$assert(str_contains($api, "FILTER_VALIDATE_INT") && str_contains($api, "quantity_limit_exceeded"), 'Checkout must validate integer IDs/quantities and aggregate quantity limits.');
$assert(str_contains($api, "JOIN product_variants v ON v.product_id=p.id WHERE p.id=? AND v.id=?"), 'Variant lookup must enforce variant-to-product ownership.');
$assert(str_contains($api, "status='published'"), 'Checkout must only select published products.');
$assert(str_contains($api, "pending_payment") && str_contains($api, "paid_stock_review"), 'Payment flow must distinguish pending payment and paid stock-review states.');
$assert(str_contains($api, "ON DUPLICATE KEY UPDATE verification_status='verified'"), 'Payment event write must be idempotent on its unique key.');
$assert(str_contains($api, "UPDATE orders SET status='paid'") && str_contains($api, "UPDATE product_variants SET"), 'Verified payment path must mark order paid and conditionally deduct managed variant stock.');
$assert(str_contains($api, "PayFast::validateNotification(\$_POST,\$pf)"), 'ITN route must validate the PayFast notification before order processing.');
$assert(str_contains($api, "amount_gross") && str_contains($api, "grand_total") && str_contains($api, "MISMATCH"), 'ITN route must compare received gross amount against the server order total.');
$assert(str_contains($api, "SELECT id,status FROM orders WHERE id=? FOR UPDATE"), 'ITN processing must lock the order row during state transition.');
$assert(str_contains($api, "status='pending_payment'") && str_contains($api, "payment_status"), 'ITN must gate paid transition on the expected payment state and status.');
$assert(str_contains($api, "paid_stock_review") && str_contains($api, "stockOk"), 'ITN must route paid-but-stock-conflicted orders to manual review.');
$payfastSource = file_get_contents(__DIR__ . '/../v2/server/src/PayFast.php');
$assert(is_string($payfastSource) && str_contains($payfastSource, "self::validSourceIp") && str_contains($payfastSource, "/eng/query/validate"), 'PayFast verifier must check source IP and server-side validation response.');


$checkoutPage = file_get_contents(__DIR__ . '/../v2/server/public/checkout.html');
$assert(is_string($checkoutPage), 'Browser checkout page must be readable.');
$assert(str_contains($checkoutPage, 'credentials:"same-origin"') && str_contains($checkoutPage, 'X-CSRF-Token'), 'Browser checkout must use same-origin session credentials and API CSRF token.');
$assert(str_contains($checkoutPage, 'result.payment_url') && str_contains($checkoutPage, 'result.payment_fields') && str_contains($checkoutPage, 'pay.submit()'), 'Browser checkout must POST API-returned PayFast URL and hidden fields rather than rebuilding payment data.');
$assert(str_contains($checkoutPage, 'Collection — Free (address to be confirmed)') && str_contains($checkoutPage, 'no collection address is published yet'), 'Customer checkout must clearly disclose collection address is unconfirmed and unpublished.');
$assert(str_contains($checkoutPage, 'delivery.hidden=v!=="delivery"'), 'Delivery address fields must be hidden for collection.');
$assert(str_contains($api, "'collection_address'=>$collectionAddress") && str_contains($api, "'fulfilment_method'=>'collection'"), 'Collection address is stored only in order fulfilment snapshot, not exposed in checkout response.');
$assert(str_contains($api, 'if($status===\'COMPLETE\'&&$locked&&$locked[\'status\']===\'pending_payment\')'), 'ITN stock decrement and paid transition must only execute once from pending_payment state.');
$assert(str_contains($api, \'ON DUPLICATE KEY UPDATE verification_status=\'verified\'\') && str_contains($api, \'$ref\') && str_contains($api, \'$status\'), 'Repeated same-status ITNs must reuse their event idempotency key.');
\necho "PASS: {$checks} checkout/PayFast regression checks\n";
