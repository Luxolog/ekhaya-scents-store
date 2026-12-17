<?php
declare(strict_types=1);

/*
 * Bootstrap defensively: report missing files/config as JSON instead of
 * allowing PHP to emit an HTML 500 page before the router's main try/catch.
 */
$documentedRoot = dirname(__DIR__, 2);
$environmentRoot = trim((string)($_SERVER['EKHAYA_PRIVATE_ROOT'] ?? getenv('EKHAYA_PRIVATE_ROOT') ?: ''));

/*
 * Prefer the directory derived from this API file's real location.
 * A stale EKHAYA_PRIVATE_ROOT can point to an older deployment that has
 * Database.php but is missing newer classes such as PayFast.php.
 */
$candidates = array_values(array_unique(array_filter([$documentedRoot, $environmentRoot])));
$dependencyNames = ['Database.php', 'Response.php', 'Auth.php', 'Mailer.php', 'PayFast.php'];
$privateRoot = '';
foreach ($candidates as $candidate) {
    $resolved = realpath($candidate);
    if ($resolved === false || !is_dir($resolved)) {
        continue;
    }
    $allDependenciesPresent = true;
    foreach ($dependencyNames as $dependencyName) {
        if (!is_file($resolved . '/src/' . $dependencyName) || !is_readable($resolved . '/src/' . $dependencyName)) {
            $allDependenciesPresent = false;
            break;
        }
    }
    if ($allDependenciesPresent) {
        $privateRoot = rtrim($resolved, DIRECTORY_SEPARATOR);
        break;
    }
}

$failBootstrap = static function (string $reason, array $diagnostic = []): never {
    error_log('[ekhaya-api-bootstrap] ' . $reason);
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode([
        'ok' => false,
        'error' => 'api_bootstrap_failed',
        'diagnostic' => $diagnostic,
    ], JSON_UNESCAPED_SLASHES);
    exit;
};

if ($privateRoot === '') {
    $failBootstrap('Private server directory not found.', [
        'stage' => 'private_root',
        'configured_root_set' => $environmentRoot !== '',
        'documented_root_exists' => is_dir($documentedRoot),
        'documented_root_has_src' => is_dir($documentedRoot . '/src'),
        'documented_root_has_database_file' => is_file($documentedRoot . '/src/Database.php'),
    ]);
}

$requiredFiles = [
    $privateRoot . '/src/Database.php',
    $privateRoot . '/src/Response.php',
    $privateRoot . '/src/Auth.php',
    $privateRoot . '/src/Mailer.php',
    $privateRoot . '/src/PayFast.php',
];
foreach ($requiredFiles as $requiredFile) {
    if (!is_file($requiredFile) || !is_readable($requiredFile)) {
        $failBootstrap('Required PHP dependency missing or unreadable: ' . basename($requiredFile), [
            'stage' => 'dependency',
            'missing_file' => basename($requiredFile),
            'private_root_found' => true,
        ]);
    }
}

try {
    foreach ($requiredFiles as $requiredFile) {
        require_once $requiredFile;
    }
} catch (Throwable $e) {
    $failBootstrap(get_class($e) . ' while loading API dependencies: ' . $e->getMessage());
}

$configPath = $privateRoot . '/config.local.php';
if (!is_file($configPath) || !is_readable($configPath)) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok' => false, 'error' => 'application_not_configured'], JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    $config = require $configPath;
    if (!is_array($config)) {
        $failBootstrap('config.local.php must return a PHP array.');
    }
} catch (Throwable $e) {
    $failBootstrap(get_class($e) . ' while loading config.local.php: ' . $e->getMessage());
}

$GLOBALS['ekhaya_config']=$config;
$rateSecret=(string)($config['security']['rate_limit_secret'] ?? '');
if ($rateSecret !== '') putenv('EKHAYA_RATE_LIMIT_SECRET='.$rateSecret);
date_default_timezone_set($config['app']['timezone'] ?? 'Africa/Johannesburg');
$origin=$_SERVER['HTTP_ORIGIN'] ?? '';
$allowed=$config['app']['allowed_origins'] ?? [];
if ($origin!=='' && in_array($origin,$allowed,true)) {
 header('Access-Control-Allow-Origin: '.$origin); header('Access-Control-Allow-Credentials: true'); header('Vary: Origin');
}
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
header('X-Content-Type-Options: nosniff'); header('Referrer-Policy: strict-origin-when-cross-origin'); header('Cache-Control: no-store');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET')==='OPTIONS') { http_response_code(204); exit; }
$path=parse_url($_SERVER['REQUEST_URI'] ?? '/',PHP_URL_PATH) ?: '/';
$method=$_SERVER['REQUEST_METHOD'] ?? 'GET';
try {
 $pdo=null;
 $db=static function() use (&$pdo,$config): PDO { if (!$pdo) $pdo=Database::connection($config); return $pdo; };
 $body=static function(): array { $data=json_decode(file_get_contents('php://input') ?: '{}',true); return is_array($data)?$data:[]; };
 $json=static function(array $data,int $status=200): never { Response::json($data,$status); };
 if ($method==='GET' && preg_match('~/api/?$~',$path)) $json(['ok'=>true,'service'=>'ekhaya-scents-api','environment'=>$config['app']['environment'] ?? 'staging','version'=>'0.3.0']);
 if ($method==='GET' && preg_match('~/api/health/?$~',$path)) { $db()->query('SELECT 1'); $json(['ok'=>true,'database'=>'connected','time'=>gmdate('c')]); }
 if ($method==='GET' && preg_match('~/api/referrals/([a-z0-9-]+)/?$~',$path,$m)) {
  $q=$db()->query("SELECT r.id,r.referral_code,c.first_name,c.last_name FROM reseller_accounts r JOIN customers c ON c.id=r.customer_id WHERE r.reseller_type='referral_partner' AND r.status='approved' AND r.approved_at IS NOT NULL AND c.account_status='active' AND c.email_verified_at IS NOT NULL");
  $matches=[]; foreach ($q->fetchAll() as $row) { $slug=strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',trim((string)$row['first_name'].' '.$row['last_name'])),'-')); if ($slug===$m[1]) $matches[]=$row; }
  if (count($matches)!==1) $json(['ok'=>false,'error'=>'referral_link_unavailable'],404);
  $json(['ok'=>true,'referrer'=>['name'=>trim($matches[0]['first_name'].' '.$matches[0]['last_name']),'referral_code'=>$matches[0]['referral_code']]]);
 }
 if ($method==='GET' && preg_match('~/api/auth/csrf/?$~',$path)) { Auth::start(); $json(['ok'=>true,'csrf_token'=>Auth::csrfToken()]); }
 if ($method==='POST' && preg_match('~/api/newsletter/subscribe/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $email=strtolower(trim((string)($body()['email'] ?? '')));
  if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190) $json(['ok'=>false,'error'=>'invalid_email'],422);
  Auth::rateLimit($db(),'newsletter_subscribe',$email,6);
  $db()->prepare("INSERT INTO newsletter_subscribers (email,status,consented_at,source) VALUES (?,'subscribed',UTC_TIMESTAMP(),'storefront_popup') ON DUPLICATE KEY UPDATE status='subscribed',consented_at=UTC_TIMESTAMP(),unsubscribed_at=NULL,source='storefront_popup'")->execute([$email]);
  $json(['ok'=>true,'message'=>'newsletter_subscription_saved']);
 }
 if ($method==='POST' && preg_match('~/api/auth/register/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $data=$body();
  $email=strtolower(trim((string)($data['email'] ?? ''))); $password=(string)($data['password'] ?? '');
  $first=trim((string)($data['first_name'] ?? '')); $last=trim((string)($data['last_name'] ?? ''));
  if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($email)>190 || strlen($password)<12 || strlen($password)>200 || strlen($first)>100 || strlen($last)>100) $json(['ok'=>false,'error'=>'invalid_registration_details'],422);
  Auth::rateLimit($db(),'register',$email,5);
  $referralSlug=strtolower(trim((string)($data['referral_slug'] ?? '')));
  $referralCode=strtoupper(trim((string)($data['referral_code'] ?? '')));
  $referrer=null;
  if ($referralSlug!=='') {
   if (!preg_match('/^[a-z0-9-]{2,100}$/',$referralSlug)) $json(['ok'=>false,'error'=>'invalid_referral_link'],422);
   $rq=$db()->query("SELECT r.id,r.referral_code,c.first_name,c.last_name FROM reseller_accounts r JOIN customers c ON c.id=r.customer_id WHERE r.reseller_type='referral_partner' AND r.status='approved' AND r.approved_at IS NOT NULL AND c.account_status='active' AND c.email_verified_at IS NOT NULL");
   $matches=[]; foreach ($rq->fetchAll() as $row) { $slug=strtolower(trim(preg_replace('/[^a-z0-9]+/i','-',trim((string)$row['first_name'].' '.$row['last_name'])),'-')); if ($slug===$referralSlug) $matches[]=$row; }
   if (count($matches)!==1) $json(['ok'=>false,'error'=>'invalid_referral_link'],422);
   $referrer=$matches[0]; $referralCode=(string)$referrer['referral_code'];
  } elseif ($referralCode!=='') {
   if (!preg_match('/^EKH[A-F0-9]{8}$/',$referralCode)) $json(['ok'=>false,'error'=>'invalid_referral_code'],422);
   $rq=$db()->prepare("SELECT id,referral_code FROM reseller_accounts WHERE referral_code=? AND reseller_type='referral_partner' AND status='approved' AND approved_at IS NOT NULL LIMIT 1");
   $rq->execute([$referralCode]); $referrer=$rq->fetch();
   if (!$referrer) $json(['ok'=>false,'error'=>'invalid_referral_code'],422);
  }
  try { $db()->prepare('INSERT INTO customers (email,password_hash,first_name,last_name,account_status) VALUES (?,?,?,?,?)')->execute([$email,password_hash($password,PASSWORD_DEFAULT),$first ?: null,$last ?: null,'pending']); }
  catch (PDOException $e) { if ($e->getCode()==='23000') $json(['ok'=>false,'error'=>'account_already_exists'],409); throw $e; }
  $customerId=(int)$db()->lastInsertId();
  if ($referrer) {
   $db()->prepare("INSERT INTO referrals (referrer_reseller_id,referred_customer_id,referral_code,attribution_status) VALUES (?,?,?,'pending')")
    ->execute([(int)$referrer['id'],$customerId,$referralCode]);
  }
  $token=bin2hex(random_bytes(32));
  $db()->prepare('INSERT INTO email_verification_tokens (customer_id,token_hash,expires_at) VALUES (?,?,?)')->execute([$customerId,hash('sha256',$token),gmdate('Y-m-d H:i:s',time()+86400)]);
  $url=rtrim($config['app']['base_url'],'/').'/verify-email.html?token='.urlencode($token);
  Mailer::send($config,$email,'Verify your Ekhaya Scents account',Mailer::verificationHtml($first,$url));
  $json(['ok'=>true,'message'=>'account_created_verification_sent'],201);
 }
 if ($method==='POST' && preg_match('~/api/auth/verify-email/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $token=(string)($body()['token'] ?? '');
  if (!preg_match('/^[a-f0-9]{64}$/',$token)) $json(['ok'=>false,'error'=>'invalid_or_expired_token'],400);
  $q=$db()->prepare('SELECT customer_id FROM email_verification_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() LIMIT 1');
  $q->execute([hash('sha256',$token)]); $row=$q->fetch();
  if (!$row) $json(['ok'=>false,'error'=>'invalid_or_expired_token'],400);
  $db()->beginTransaction();
  try {
   $db()->prepare("UPDATE customers SET email_verified_at=UTC_TIMESTAMP(),account_status='active' WHERE id=? AND account_status='pending'")->execute([(int)$row['customer_id']]);
   $db()->prepare('UPDATE email_verification_tokens SET used_at=UTC_TIMESTAMP() WHERE customer_id=? AND used_at IS NULL')->execute([(int)$row['customer_id']]);
   $db()->commit();
  } catch (Throwable $e) { if ($db()->inTransaction()) $db()->rollBack(); throw $e; }
  $json(['ok'=>true,'message'=>'email_verified_account_activated']);
 }
 if ($method==='POST' && preg_match('~/api/auth/password/forgot/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $email=strtolower(trim((string)($body()['email'] ?? '')));
  Auth::rateLimit($db(),'password_forgot',$email,5);
  if (filter_var($email,FILTER_VALIDATE_EMAIL)) {
   $q=$db()->prepare('SELECT id,first_name FROM customers WHERE email=? LIMIT 1'); $q->execute([$email]); $customer=$q->fetch();
   if ($customer) {
    $token=bin2hex(random_bytes(32));
    $db()->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE customer_id=? AND used_at IS NULL')->execute([(int)$customer['id']]);
    $db()->prepare('INSERT INTO password_reset_tokens (customer_id,token_hash,expires_at) VALUES (?,?,?)')->execute([(int)$customer['id'],hash('sha256',$token),gmdate('Y-m-d H:i:s',time()+3600)]);
    $url=rtrim($config['app']['base_url'],'/').'/reset-password.html?token='.urlencode($token);
    Mailer::send($config,$email,'Reset your Ekhaya Scents password',Mailer::resetHtml((string)$customer['first_name'],$url));
   }
  }
  $json(['ok'=>true,'message'=>'if_account_exists_reset_email_sent']);
 }
 if ($method==='POST' && preg_match('~/api/auth/password/reset/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $data=$body(); $token=(string)($data['token'] ?? ''); $password=(string)($data['password'] ?? '');
  if (!preg_match('/^[a-f0-9]{64}$/',$token) || strlen($password)<12 || strlen($password)>200) $json(['ok'=>false,'error'=>'invalid_reset_details'],422);
  $q=$db()->prepare('SELECT customer_id FROM password_reset_tokens WHERE token_hash=? AND used_at IS NULL AND expires_at>UTC_TIMESTAMP() LIMIT 1');
  $q->execute([hash('sha256',$token)]); $row=$q->fetch();
  if (!$row) $json(['ok'=>false,'error'=>'invalid_or_expired_token'],400);
  $db()->beginTransaction();
  try {
   $db()->prepare('UPDATE customers SET password_hash=? WHERE id=?')->execute([password_hash($password,PASSWORD_DEFAULT),(int)$row['customer_id']]);
   $db()->prepare('UPDATE password_reset_tokens SET used_at=UTC_TIMESTAMP() WHERE customer_id=? AND used_at IS NULL')->execute([(int)$row['customer_id']]);
   $db()->commit();
  } catch (Throwable $e) { if ($db()->inTransaction()) $db()->rollBack(); throw $e; }
  $json(['ok'=>true,'message'=>'password_reset']);
 }
 if ($method==='POST' && preg_match('~/api/auth/login/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $data=$body();
  $email=strtolower(trim((string)($data['email'] ?? ''))); $password=(string)($data['password'] ?? '');
  Auth::rateLimit($db(),'login',$email,8);
  $q=$db()->prepare('SELECT id,email,password_hash,first_name,last_name,account_status,email_verified_at FROM customers WHERE email=? LIMIT 1');
  $q->execute([$email]); $customer=$q->fetch();
  if (!$customer || !$customer['password_hash'] || !password_verify($password,$customer['password_hash'])) $json(['ok'=>false,'error'=>'invalid_email_or_password'],401);
  if ($customer['account_status']!=='active' || empty($customer['email_verified_at'])) $json(['ok'=>false,'error'=>'account_not_active'],403);
  session_regenerate_id(true); $_SESSION['customer_id']=(int)$customer['id']; $_SESSION['csrf']=bin2hex(random_bytes(32));
  $json(['ok'=>true,'customer'=>['id'=>(int)$customer['id'],'email'=>$customer['email'],'first_name'=>$customer['first_name'],'last_name'=>$customer['last_name']],'csrf_token'=>$_SESSION['csrf']]);
 }
 if ($method==='GET' && preg_match('~/api/auth/me/?$~',$path)) {
  Auth::start(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>true,'customer'=>null]);
  $q=$db()->prepare('SELECT id,email,first_name,last_name,account_status,email_verified_at FROM customers WHERE id=?'); $q->execute([$id]); $customer=$q->fetch();
  if (!$customer || $customer['account_status']!=='active' || empty($customer['email_verified_at'])) $json(['ok'=>true,'customer'=>null]);
  unset($customer['email_verified_at']); $json(['ok'=>true,'customer'=>$customer]);
 }
 if ($method==='POST' && preg_match('~/api/auth/logout/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $_SESSION=[];
  if (ini_get('session.use_cookies')) { $p=session_get_cookie_params(); setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$p['path'],'domain'=>$p['domain'],'secure'=>$p['secure'],'httponly'=>$p['httponly'],'samesite'=>'Lax']); }
  session_destroy(); $json(['ok'=>true]);
 }
 if ($method==='GET' && preg_match('~/api/account/profile/?$~',$path)) {
  Auth::start(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $q=$db()->prepare('SELECT id,email,first_name,last_name,phone,created_at FROM customers WHERE id=? AND account_status=\'active\' AND email_verified_at IS NOT NULL');
  $q->execute([$id]); $customer=$q->fetch(); if (!$customer) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $json(['ok'=>true,'customer'=>$customer]);
 }
 if ($method==='POST' && preg_match('~/api/account/profile/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $data=$body(); $first=trim((string)($data['first_name'] ?? '')); $last=trim((string)($data['last_name'] ?? '')); $phone=trim((string)($data['phone'] ?? ''));
  if (strlen($first)>100 || strlen($last)>100 || strlen($phone)>40) $json(['ok'=>false,'error'=>'invalid_profile_details'],422);
  $q=$db()->prepare("UPDATE customers SET first_name=?,last_name=?,phone=? WHERE id=? AND account_status='active' AND email_verified_at IS NOT NULL");
  $q->execute([$first ?: null,$last ?: null,$phone ?: null,$id]);
  $json(['ok'=>true,'message'=>'profile_updated']);
 }
 if ($method==='GET' && preg_match('~/api/account/orders/?$~',$path)) {
  Auth::start(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $q=$db()->prepare("SELECT o.id,o.order_number,o.status,o.currency,o.subtotal,o.discount_total,o.shipping_total,o.tax_total,o.grand_total,o.created_at,o.paid_at,o.completed_at FROM orders o JOIN customers c ON c.id=o.customer_id WHERE o.customer_id=? AND c.account_status='active' AND c.email_verified_at IS NOT NULL ORDER BY o.created_at DESC,o.id DESC LIMIT 50");
  $q->execute([$id]); $orders=$q->fetchAll();
  if (!$orders) {
   $active=$db()->prepare("SELECT id FROM customers WHERE id=? AND account_status='active' AND email_verified_at IS NOT NULL");
   $active->execute([$id]); if (!$active->fetchColumn()) $json(['ok'=>false,'error'=>'authentication_required'],401);
  }
  if ($orders) {
   $ids=array_map(static fn($o)=>(int)$o['id'],$orders); $marks=implode(',',array_fill(0,count($ids),'?'));
   $items=$db()->prepare("SELECT order_id,product_name_snapshot,sku_snapshot,quantity,unit_price,line_total FROM order_items WHERE order_id IN ($marks) ORDER BY id");
   $items->execute($ids); $byOrder=[];
   foreach ($items->fetchAll() as $item) { $byOrder[(int)$item['order_id']][]=$item; }
   foreach ($orders as &$order) { $order['items']=$byOrder[(int)$order['id']] ?? []; unset($order['id']); } unset($order);
  }
  $json(['ok'=>true,'orders'=>$orders]);
 }
 if ($method==='GET' && preg_match('~/api/account/addresses/?$~',$path)) {
  Auth::start(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $q=$db()->prepare("SELECT a.id,a.address_type,a.first_name,a.last_name,a.company,a.phone,a.address_1,a.address_2,a.city,a.province,a.postcode,a.country_code,a.is_default FROM customer_addresses a JOIN customers c ON c.id=a.customer_id WHERE a.customer_id=? AND c.account_status='active' AND c.email_verified_at IS NOT NULL ORDER BY a.is_default DESC,a.id DESC");
  $q->execute([$id]); $addresses=$q->fetchAll();
  if (!$addresses) {
   $active=$db()->prepare("SELECT id FROM customers WHERE id=? AND account_status='active' AND email_verified_at IS NOT NULL");
   $active->execute([$id]); if (!$active->fetchColumn()) $json(['ok'=>false,'error'=>'authentication_required'],401);
  }
  $json(['ok'=>true,'addresses'=>$addresses]);
 }
 if ($method==='POST' && preg_match('~/api/account/addresses/save/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $active=$db()->prepare("SELECT id FROM customers WHERE id=? AND account_status='active' AND email_verified_at IS NOT NULL");
  $active->execute([$id]); if (!$active->fetchColumn()) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $d=$body(); $addressId=(int)($d['id'] ?? 0); $type=(string)($d['address_type'] ?? 'shipping');
  $allowedTypes=['billing','shipping','other'];
  $fields=['first_name'=>100,'last_name'=>100,'company'=>150,'phone'=>40,'address_1'=>190,'address_2'=>190,'city'=>100,'province'=>100,'postcode'=>20];
  if (!in_array($type,$allowedTypes,true)) $json(['ok'=>false,'error'=>'invalid_address_type'],422);
  $values=[]; foreach ($fields as $key=>$max) { $v=trim((string)($d[$key] ?? '')); if (strlen($v)>$max) $json(['ok'=>false,'error'=>'invalid_address_details'],422); $values[$key]=$v ?: null; }
  if (!$values['first_name'] || !$values['last_name'] || !$values['address_1'] || !$values['city'] || !$values['province'] || !$values['postcode']) $json(['ok'=>false,'error'=>'required_address_fields_missing'],422);
  $country=strtoupper(trim((string)($d['country_code'] ?? 'ZA'))); if (!preg_match('/^[A-Z]{2}$/',$country)) $json(['ok'=>false,'error'=>'invalid_country_code'],422);
  $default=!empty($d['is_default']) ? 1 : 0;
  $db()->beginTransaction();
  try {
   if ($default) $db()->prepare('UPDATE customer_addresses SET is_default=0 WHERE customer_id=? AND address_type=?')->execute([$id,$type]);
   if ($addressId>0) {
    $sql='UPDATE customer_addresses SET address_type=?,first_name=?,last_name=?,company=?,phone=?,address_1=?,address_2=?,city=?,province=?,postcode=?,country_code=?,is_default=? WHERE id=? AND customer_id=?';
    $update=$db()->prepare($sql);
    $update->execute([$type,...array_values($values),$country,$default,$addressId,$id]);
    if ($update->rowCount()===0) {
     $exists=$db()->prepare('SELECT id FROM customer_addresses WHERE id=? AND customer_id=? LIMIT 1');
     $exists->execute([$addressId,$id]);
     if (!$exists->fetchColumn()) throw new RuntimeException('Address not found for this account.');
    }
   } else {
    $sql='INSERT INTO customer_addresses (customer_id,address_type,first_name,last_name,company,phone,address_1,address_2,city,province,postcode,country_code,is_default) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)';
    $db()->prepare($sql)->execute([$id,$type,...array_values($values),$country,$default]);
   }
   $db()->commit();
  } catch (Throwable $e) { if ($db()->inTransaction()) $db()->rollBack(); throw $e; }
  $json(['ok'=>true,'message'=>'address_saved']);
 }
 if ($method==='POST' && preg_match('~/api/account/addresses/delete/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); $id=(int)($_SESSION['customer_id'] ?? 0); if (!$id) $json(['ok'=>false,'error'=>'authentication_required'],401);
  $addressId=(int)($body()['id'] ?? 0); if ($addressId<1) $json(['ok'=>false,'error'=>'invalid_address_id'],422);
  $q=$db()->prepare("DELETE a FROM customer_addresses a JOIN customers c ON c.id=a.customer_id WHERE a.id=? AND a.customer_id=? AND c.account_status='active' AND c.email_verified_at IS NOT NULL"); $q->execute([$addressId,$id]);
  $json(['ok'=>true,'deleted'=>$q->rowCount()===1]);
 }
 // Reseller portal: every price response is guarded by the authenticated server-side approval state.
 $currentCustomer=static function() use ($db): array {
  Auth::start(); $id=(int)($_SESSION['customer_id'] ?? 0);
  if ($id<1) Response::json(['ok'=>false,'error'=>'authentication_required'],401);
  $q=$db()->prepare("SELECT id,email,first_name,last_name,account_status,email_verified_at FROM customers WHERE id=? LIMIT 1");
  $q->execute([$id]); $customer=$q->fetch();
  if (!$customer || $customer['account_status']!=='active' || empty($customer['email_verified_at'])) Response::json(['ok'=>false,'error'=>'authentication_required'],401);
  return $customer;
 };
 $adminCustomer=static function() use ($currentCustomer,$config): array {
  $customer=$currentCustomer(); $admins=array_map('strtolower',array_filter($config['security']['admin_emails'] ?? []));
  if (!$admins || !in_array(strtolower((string)$customer['email']),$admins,true)) Response::json(['ok'=>false,'error'=>'admin_access_required'],403);
  return $customer;
 };
 // Public checkout attribution choices: only currently approved and active reseller accounts.
 if ($method==='GET' && preg_match('~/api/checkout/partners/?$~',$path)) {
  $q=$db()->query("SELECT r.id,r.reseller_type,c.first_name,c.last_name FROM reseller_accounts r JOIN customers c ON c.id=r.customer_id WHERE r.status='approved' AND r.approved_at IS NOT NULL AND c.account_status='active' AND c.email_verified_at IS NOT NULL ORDER BY c.first_name,c.last_name,r.id");
  $partners=[];
  foreach($q->fetchAll() as $row) {
   $name=trim((string)($row['first_name'] ?? '').' '.(string)($row['last_name'] ?? ''));
   $partners[]=['id'=>(int)$row['id'],'type'=>$row['reseller_type'],'name'=>$name!==''?$name:'Ekhaya partner'];
  }
  $json(['ok'=>true,'partners'=>$partners]);
 }
 if ($method==='GET' && preg_match('~/api/reseller/status/?$~',$path)) {
  $customer=$currentCustomer();
  $q=$db()->prepare('SELECT id,reseller_type,status,referral_code,approved_at,created_at FROM reseller_accounts WHERE customer_id=? LIMIT 1');
  $q->execute([(int)$customer['id']]); $account=$q->fetch() ?: null;
  $json(['ok'=>true,'reseller'=>$account]);
 }
 if ($method==='POST' && preg_match('~/api/reseller/apply/?$~',$path)) {
  $customer=$currentCustomer(); Auth::verifyCsrf(); Auth::rateLimit($db(),'reseller_apply',(string)$customer['email'],3);
  $data=$body(); $type=(string)($data['reseller_type'] ?? '');
  if (!in_array($type,['referral_partner','stock_buyer'],true)) $json(['ok'=>false,'error'=>'invalid_reseller_type'],422);
  $existing=$db()->prepare('SELECT id,status FROM reseller_accounts WHERE customer_id=? LIMIT 1'); $existing->execute([(int)$customer['id']]);
  if ($existing->fetch()) $json(['ok'=>false,'error'=>'application_already_exists'],409);
  $db()->prepare("INSERT INTO reseller_accounts (customer_id,reseller_type,status) VALUES (?,?,'pending')")->execute([(int)$customer['id'],$type]);
  $id=(int)$db()->lastInsertId();
  $db()->prepare("INSERT INTO audit_logs (actor_customer_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)")
    ->execute([(int)$customer['id'],'reseller.application_submitted','reseller_account',$id,json_encode(['reseller_type'=>$type],JSON_THROW_ON_ERROR)]);
  $json(['ok'=>true,'message'=>'application_submitted_pending_review','status'=>'pending'],201);
 }
 if ($method==='GET' && preg_match('~/api/reseller/catalog/?$~',$path)) {
  $customer=$currentCustomer();
  $q=$db()->prepare('SELECT reseller_type,status FROM reseller_accounts WHERE customer_id=? LIMIT 1'); $q->execute([(int)$customer['id']]); $account=$q->fetch();
  if (!$account || $account['status']!=='approved') $json(['ok'=>false,'error'=>'reseller_approval_required'],403);
  if ($account['reseller_type']!=='stock_buyer') $json(['ok'=>false,'error'=>'stock_buyer_access_required'],403);
  $json(['ok'=>true,'currency'=>'ZAR','products'=>[
   ['sku'=>'ORIGIN-30','name'=>'Origin perfume','size'=>'30ml','price'=>99.00,'available'=>true],
   ['sku'=>'ORIGIN-50','name'=>'Origin perfume','size'=>'50ml','price'=>135.00,'available'=>true],
   ['sku'=>'CAR-7','name'=>'Car perfume','size'=>'7ml','price'=>25.00,'available'=>true],
   ['sku'=>'HOME-DIFFUSER','name'=>'Reed diffuser','size'=>null,'price'=>null,'available'=>false,'stock_status'=>'out_of_stock'],
   ['sku'=>'HOME-LINEN','name'=>'Linen spray','size'=>null,'price'=>null,'available'=>false,'stock_status'=>'out_of_stock']
  ]]);
 }
 if ($method==='GET' && preg_match('~/api/reseller/dashboard/?$~',$path)) {
  $customer=$currentCustomer();
  $q=$db()->prepare("SELECT id,reseller_type,status,referral_code,approved_at FROM reseller_accounts WHERE customer_id=? LIMIT 1");
  $q->execute([(int)$customer['id']]); $account=$q->fetch();
  if (!$account || $account['status']!=='approved' || $account['reseller_type']!=='referral_partner') $json(['ok'=>false,'error'=>'approved_referral_partner_required'],403);
  $rq=$db()->prepare("SELECT r.id,r.attribution_status,r.created_at,c.first_name,c.last_name,c.email,r.first_qualifying_order_id FROM referrals r LEFT JOIN customers c ON c.id=r.referred_customer_id WHERE r.referrer_reseller_id=? ORDER BY r.created_at DESC LIMIT 200");
  $rq->execute([(int)$account['id']]); $referrals=$rq->fetchAll();
  foreach($referrals as &$referral) {
   $email=(string)($referral['email'] ?? ''); $parts=explode('@',$email,2);
   $referral['email_masked']=count($parts)===2 ? substr($parts[0],0,1).'***@'.$parts[1] : '';
   unset($referral['email']);
  } unset($referral);
  $lq=$db()->prepare("SELECT id,order_id,entry_type,amount,status,description,created_at FROM reseller_commission_ledger WHERE reseller_id=? ORDER BY created_at DESC,id DESC LIMIT 200");
  $lq->execute([(int)$account['id']]); $ledger=$lq->fetchAll();
  $totals=$db()->prepare("SELECT COALESCE(SUM(CASE WHEN status IN ('pending','approved','payable') AND entry_type<>'payout' THEN amount ELSE 0 END),0) AS outstanding,COALESCE(SUM(CASE WHEN status='paid' AND entry_type<>'payout' THEN amount ELSE 0 END),0) AS paid FROM reseller_commission_ledger WHERE reseller_id=?");
  $totals->execute([(int)$account['id']]);
  $pq=$db()->prepare("SELECT l.id AS ledger_id,l.order_id,l.amount,a.created_at AS paid_at,JSON_UNQUOTE(JSON_EXTRACT(a.details,'$.payout_reference')) AS payout_reference FROM reseller_commission_ledger l JOIN audit_logs a ON a.entity_type='reseller_commission_ledger' AND a.entity_id=l.id AND a.action='commission.mark_paid' WHERE l.reseller_id=? ORDER BY a.created_at DESC LIMIT 100");
  $pq->execute([(int)$account['id']]); $payouts=$pq->fetchAll();
  $json(['ok'=>true,'referral_code'=>$account['referral_code'],'referral_url'=>rtrim((string)$config['app']['base_url'],'/').'/register.html?ref='.rawurlencode((string)$account['referral_code']),'referrals'=>$referrals,'ledger'=>$ledger,'payouts'=>$payouts,'totals'=>$totals->fetch()]);
 }
 if ($method==='POST' && preg_match('~/api/reseller/orders/?$~',$path)) {
  $customer=$currentCustomer(); Auth::verifyCsrf(); Auth::rateLimit($db(),'reseller_order',(string)$customer['email'],8);
  $q=$db()->prepare("SELECT id,status,reseller_type FROM reseller_accounts WHERE customer_id=? LIMIT 1");
  $q->execute([(int)$customer['id']]); $account=$q->fetch();
  if (!$account || $account['status']!=='approved' || $account['reseller_type']!=='stock_buyer') $json(['ok'=>false,'error'=>'approved_stock_reseller_required'],403);
  $data=$body(); $items=$data['items'] ?? [];
  if (!is_array($items) || count($items)<1 || count($items)>20) $json(['ok'=>false,'error'=>'invalid_order_items'],422);
  $catalog=[
   'ORIGIN-30'=>['name'=>'Origin perfume 30ml','price'=>99.00,'available'=>true],
   'ORIGIN-50'=>['name'=>'Origin perfume 50ml','price'=>135.00,'available'=>true],
   'CAR-7'=>['name'=>'Car perfume 7ml','price'=>25.00,'available'=>true]
  ];
  $normal=[]; $subtotal=0.00;
  foreach($items as $item) {
   if (!is_array($item)) $json(['ok'=>false,'error'=>'invalid_order_item'],422);
   $sku=(string)($item['sku'] ?? ''); $qty=filter_var($item['quantity'] ?? null,FILTER_VALIDATE_INT);
   if (!isset($catalog[$sku]) || $qty===false || $qty<1 || $qty>100) $json(['ok'=>false,'error'=>'invalid_or_unavailable_product'],422);
   $price=$catalog[$sku]['price']; $line=round($price*$qty,2); $subtotal=round($subtotal+$line,2);
   $normal[]=['sku'=>$sku,'name'=>$catalog[$sku]['name'],'quantity'=>$qty,'price'=>$price,'line'=>$line];
  }
  $orderNumber='RS'.gmdate('ymd').strtoupper(bin2hex(random_bytes(4)));
  $db()->beginTransaction();
  try {
   $db()->prepare("INSERT INTO orders (order_number,customer_id,email,status,currency,subtotal,grand_total,customer_note) VALUES (?,?,?,'reseller_request_pending','ZAR',?,?,?)")
    ->execute([$orderNumber,(int)$customer['id'],(string)$customer['email'],$subtotal,$subtotal,substr(trim((string)($data['note'] ?? '')),0,1000) ?: null]);
   $orderId=(int)$db()->lastInsertId();
   $insert=$db()->prepare('INSERT INTO order_items (order_id,product_name_snapshot,sku_snapshot,quantity,unit_price,line_total,metadata) VALUES (?,?,?,?,?,?,?)');
   foreach($normal as $line) $insert->execute([$orderId,$line['name'],$line['sku'],$line['quantity'],$line['price'],$line['line'],json_encode(['reseller_account_id'=>(int)$account['id']],JSON_THROW_ON_ERROR)]);
   $db()->prepare('INSERT INTO audit_logs (actor_customer_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)')
    ->execute([(int)$customer['id'],'reseller.order_request_submitted','order',$orderId,json_encode(['order_number'=>$orderNumber,'subtotal'=>$subtotal,'currency'=>'ZAR'],JSON_THROW_ON_ERROR)]);
   $db()->commit();
  } catch(Throwable $e) { if($db()->inTransaction()) $db()->rollBack(); throw $e; }

  // Send best-effort notifications after the order transaction commits. Mail failure
  // must never undo or misreport the saved order request.
  $notificationStatus=['customer'=>false,'admin'=>false];
  $summary=[];
  foreach($normal as $line) $summary[]=$line['name'].' × '.$line['quantity'].' — R'.number_format($line['line'],2);
  $safeOrder=htmlspecialchars($orderNumber,ENT_QUOTES,'UTF-8');
  $safeSummary=implode('<br>',array_map(static fn($line)=>htmlspecialchars($line,ENT_QUOTES,'UTF-8'),$summary));
  $safeTotal=number_format($subtotal,2,'.','');
  try {
   Mailer::send($config,(string)$customer['email'],'Ekhaya reseller order request received — '.$orderNumber,
    '<div style="font-family:Arial,sans-serif;color:#24211d"><h2>Ekhaya Scents</h2><p>We received your reseller order request <strong>'.$safeOrder.'</strong>.</p><p>'.$safeSummary.'</p><p>Request subtotal: <strong>R'.$safeTotal.'</strong></p><p>This is not a payment confirmation or stock reservation. Our team will confirm availability, delivery charges and payment instructions.</p></div>');
   $notificationStatus['customer']=true;
  } catch(Throwable $mailError) { error_log('[ekhaya-reseller] customer notification failed for '.$orderNumber.': '.$mailError->getMessage()); }
  $adminEmails=array_filter($config['security']['admin_emails'] ?? [],static fn($email)=>filter_var($email,FILTER_VALIDATE_EMAIL));
  foreach($adminEmails as $adminEmail) {
   try {
    Mailer::send($config,(string)$adminEmail,'New Ekhaya reseller order request — '.$orderNumber,
     '<div style="font-family:Arial,sans-serif;color:#24211d"><h2>New reseller order request</h2><p>Order: <strong>'.$safeOrder.'</strong></p><p>Reseller: '.htmlspecialchars((string)$customer['email'],ENT_QUOTES,'UTF-8').'</p><p>'.$safeSummary.'</p><p>Request subtotal: <strong>R'.$safeTotal.'</strong></p><p>Review availability and contact the reseller. No payment has been collected and no stock has been reserved.</p></div>');
    $notificationStatus['admin']=true;
   } catch(Throwable $mailError) { error_log('[ekhaya-reseller] admin notification failed for '.$orderNumber.': '.$mailError->getMessage()); }
  }
  $json(['ok'=>true,'message'=>'reseller_order_request_received','order_number'=>$orderNumber,'status'=>'reseller_request_pending','currency'=>'ZAR','subtotal'=>$safeTotal,'items'=>$normal,'notifications'=>$notificationStatus],201);
 }
 if ($method==='GET' && preg_match('~/api/admin/resellers/?$~',$path)) {
  $adminCustomer=$adminCustomer();
  $q=$db()->query("SELECT r.id,r.reseller_type,r.status,r.referral_code,r.created_at,r.approved_at,c.email,c.first_name,c.last_name,c.phone FROM reseller_accounts r JOIN customers c ON c.id=r.customer_id ORDER BY FIELD(r.status,'pending','approved','rejected','suspended'),r.created_at ASC LIMIT 200");
  $json(['ok'=>true,'resellers'=>$q->fetchAll()]);
 }
 if ($method==='POST' && preg_match('~/api/admin/resellers/review/?$~',$path)) {
  $adminCustomer=$adminCustomer(); Auth::verifyCsrf();
  $data=$body(); $id=(int)($data['reseller_id'] ?? 0); $decision=(string)($data['decision'] ?? '');
  if ($id<1 || !in_array($decision,['approve','reject','suspend'],true)) $json(['ok'=>false,'error'=>'invalid_review_request'],422);
  $status=['approve'=>'approved','reject'=>'rejected','suspend'=>'suspended'][$decision];
  $db()->beginTransaction();
  try {
   $q=$db()->prepare('SELECT id,status FROM reseller_accounts WHERE id=? FOR UPDATE'); $q->execute([$id]); $row=$q->fetch();
   if (!$row) { $db()->rollBack(); $json(['ok'=>false,'error'=>'reseller_not_found'],404); }
   $code=null;
   if ($decision==='approve') {
    $code='EKH'.strtoupper(bin2hex(random_bytes(4)));
    $db()->prepare('UPDATE reseller_accounts SET status=?,approved_at=UTC_TIMESTAMP(),referral_code=? WHERE id=?')->execute([$status,$code,$id]);
   } else {
    $db()->prepare('UPDATE reseller_accounts SET status=?,approved_at=NULL WHERE id=?')->execute([$status,$id]);
   }
   $db()->prepare('INSERT INTO audit_logs (actor_customer_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)')
    ->execute([(int)$adminCustomer['id'],'reseller.application_'.$decision,'reseller_account',$id,json_encode(['previous_status'=>$row['status'],'new_status'=>$status],JSON_THROW_ON_ERROR)]);
   $db()->commit();
  } catch (Throwable $e) { if ($db()->inTransaction()) $db()->rollBack(); throw $e; }
  $json(['ok'=>true,'status'=>$status,'referral_code'=>$code]);
 }
 if ($method==='GET' && preg_match('~/api/admin/commissions/?$~',$path)) {
  $adminCustomer=$adminCustomer();
  $q=$db()->query("SELECT l.id,l.reseller_id,l.order_id,l.entry_type,l.amount,l.status,l.description,l.created_at,c.email,r.referral_code FROM reseller_commission_ledger l JOIN reseller_accounts r ON r.id=l.reseller_id JOIN customers c ON c.id=r.customer_id ORDER BY FIELD(l.status,'pending','approved','payable','held','paid','reversed'),l.created_at ASC LIMIT 300");
  $json(['ok'=>true,'commissions'=>$q->fetchAll()]);
 }
 if ($method==='POST' && preg_match('~/api/admin/commissions/review/?$~',$path)) {
  $admin=$adminCustomer(); Auth::verifyCsrf();
  $data=$body(); $id=(int)($data['ledger_id'] ?? 0); $decision=(string)($data['decision'] ?? '');
  $reference=trim((string)($data['payout_reference'] ?? ''));
  if ($id<1 || !in_array($decision,['approve','make_payable','mark_paid'],true) || strlen($reference)>190) $json(['ok'=>false,'error'=>'invalid_commission_review'],422);
  if ($decision==='mark_paid' && $reference==='') $json(['ok'=>false,'error'=>'payout_reference_required'],422);
  $db()->beginTransaction();
  try {
   $q=$db()->prepare('SELECT id,reseller_id,order_id,entry_type,amount,status FROM reseller_commission_ledger WHERE id=? FOR UPDATE');
   $q->execute([$id]); $entry=$q->fetch();
   if (!$entry) { $db()->rollBack(); $json(['ok'=>false,'error'=>'commission_not_found'],404); }
   $next=['approve'=>['pending','approved'],'make_payable'=>['approved','payable'],'mark_paid'=>['payable','paid']];
   [$expected,$newStatus]=$next[$decision];
   if ($entry['status']!==$expected || $entry['entry_type']==='payout' || (float)$entry['amount']<=0) {
    $db()->rollBack(); $json(['ok'=>false,'error'=>'invalid_commission_status_transition'],409);
   }
   $db()->prepare('UPDATE reseller_commission_ledger SET status=? WHERE id=?')->execute([$newStatus,$id]);
   $details=['previous_status'=>$expected,'new_status'=>$newStatus,'payout_reference'=>$decision==='mark_paid'?$reference:null];
   $db()->prepare('INSERT INTO audit_logs (actor_customer_id,action,entity_type,entity_id,details) VALUES (?,?,?,?,?)')
    ->execute([(int)$admin['id'],'commission.'.$decision,'reseller_commission_ledger',$id,json_encode($details,JSON_THROW_ON_ERROR)]);
   $db()->commit();
  } catch(Throwable $e) { if($db()->inTransaction()) $db()->rollBack(); throw $e; }
  $json(['ok'=>true,'ledger_id'=>$id,'status'=>$newStatus]);
 }

 if ($method==='POST' && preg_match('~/api/checkout/create/?$~',$path)) {
  Auth::start(); Auth::verifyCsrf(); Auth::rateLimit($db(),'checkout_create',hash('sha256',(string)($_SERVER['REMOTE_ADDR'] ?? 'unknown')),10);
  $d=$body(); $items=$d['items'] ?? []; $fulfilment=(string)($d['fulfilment_method'] ?? '');
  if (!is_array($items) || count($items)<1 || count($items)>30) $json(['ok'=>false,'error'=>'invalid_cart'],422);
  if (!in_array($fulfilment,['delivery','collection'],true)) $json(['ok'=>false,'error'=>'invalid_fulfilment_method'],422);
  $limits=['first_name'=>100,'last_name'=>100,'email'=>190,'phone'=>40,'address_1'=>190,'address_2'=>190,'city'=>100,'province'=>100,'postcode'=>20]; $b=[];
  foreach($limits as $k=>$max){$v=trim((string)($d[$k]??''));if(strlen($v)>$max)$json(['ok'=>false,'error'=>'invalid_checkout_details'],422);$b[$k]=$v;}
  if(!filter_var($b['email'],FILTER_VALIDATE_EMAIL)||!$b['first_name']||!$b['last_name']||!$b['phone']) $json(['ok'=>false,'error'=>'required_checkout_fields_missing'],422);
  if($fulfilment==='delivery' && (!$b['address_1']||!$b['city']||!$b['province']||!$b['postcode'])) $json(['ok'=>false,'error'=>'delivery_address_required'],422);
  $customerId=(int)($_SESSION['customer_id']??0);
  if($customerId){$q=$db()->prepare("SELECT id,email,first_name,last_name,phone FROM customers WHERE id=? AND account_status='active' AND email_verified_at IS NOT NULL");$q->execute([$customerId]);$c=$q->fetch();if(!$c)$json(['ok'=>false,'error'=>'authentication_required'],401);$b['email']=$c['email'];$b['first_name']=$b['first_name']?:($c['first_name']??'');$b['last_name']=$b['last_name']?:($c['last_name']??'');$b['phone']=$b['phone']?:($c['phone']??'');}else{$customerId=null;}
  // Fulfilment terms are configuration, not hardcoded customer-facing promises.
  $fulfilmentConfig=$config['fulfilment']??[];
  $deliveryFeeRaw=$fulfilmentConfig['delivery_fee']??'';
  $deliveryEstimate=trim((string)($fulfilmentConfig['delivery_estimate']??''));
  $collectionAddress=trim((string)($fulfilmentConfig['collection_address']??''));
  if($fulfilment==='delivery' && (!is_numeric($deliveryFeeRaw)|| (float)$deliveryFeeRaw<0 || $deliveryEstimate==='')) $json(['ok'=>false,'error'=>'delivery_terms_not_configured'],503);
  $shipping=$fulfilment==='delivery'?round((float)$deliveryFeeRaw,2):0.00;
  // Fail closed before creating an order if sandbox checkout is unavailable.
  $pf=PayFast::settings($config);
  if(!$pf['sandbox']) $json(['ok'=>false,'error'=>'live_payments_disabled_during_testing'],503);
  if($pf['merchant_id']===''||$pf['merchant_key']==='') $json(['ok'=>false,'error'=>'payfast_sandbox_not_configured'],503);
  $normal=[]; $subtotal=0.0;
  $grouped=[]; foreach($items as $cartItem){if(!is_array($cartItem))$json(['ok'=>false,'error'=>'invalid_cart_item'],422);$gp=filter_var($cartItem['product_id']??null,FILTER_VALIDATE_INT);$gv=isset($cartItem['variant_id'])&&$cartItem['variant_id']!==''?filter_var($cartItem['variant_id'],FILTER_VALIDATE_INT):0;$gq=filter_var($cartItem['quantity']??null,FILTER_VALIDATE_INT);if($gp===false||$gp<1||$gv===false||$gq===false||$gq<1||$gq>20)$json(['ok'=>false,'error'=>'invalid_cart_item'],422);$key=$gp.':'.$gv;$grouped[$key]=['product_id'=>$gp,'variant_id'=>$gv?:null,'quantity'=>($grouped[$key]['quantity']??0)+$gq];if($grouped[$key]['quantity']>20)$json(['ok'=>false,'error'=>'quantity_limit_exceeded'],422);} $items=array_values($grouped);
  $db()->beginTransaction();
  try {
   foreach($items as $it){
    if(!is_array($it)) throw new DomainException('invalid_cart_item');
    $pid=filter_var($it['product_id']??null,FILTER_VALIDATE_INT); $vid=isset($it['variant_id'])&&$it['variant_id']!==''?filter_var($it['variant_id'],FILTER_VALIDATE_INT):null;
    $qty=filter_var($it['quantity']??null,FILTER_VALIDATE_INT);
    if($pid===false||$pid<1||($vid!==null&&$vid===false)||$qty===false||$qty<1||$qty>20) throw new DomainException('invalid_cart_item');
    if($vid!==null){
     $q=$db()->prepare("SELECT p.id AS product_id,p.name,p.sku AS product_sku,p.status,p.manage_stock,p.stock_quantity AS product_stock,p.stock_status AS product_stock_status,p.product_type,v.id AS variant_id,v.sku AS variant_sku,v.regular_price,v.sale_price,v.stock_quantity,v.stock_status FROM products p JOIN product_variants v ON v.product_id=p.id WHERE p.id=? AND v.id=? AND p.status='published' FOR UPDATE");
     $q->execute([$pid,$vid]); $row=$q->fetch();
     if(!$row) throw new DomainException('product_or_variant_unavailable');
     $price=(float)(($row['sale_price']!==null&&$row['sale_price']!=='')?$row['sale_price']:$row['regular_price']);
     if($price<=0) throw new DomainException('product_price_not_configured');
     if($row['stock_status']!=='in_stock') throw new DomainException('product_out_of_stock');
     if($row['stock_quantity']!==null&&(float)$row['stock_quantity']<$qty) throw new DomainException('insufficient_stock');
     $sku=(string)($row['variant_sku']?:$row['product_sku']?:'');
     $name=(string)$row['name']; $meta=['variant_id'=>(int)$vid];
    } else {
     $q=$db()->prepare("SELECT id,name,sku,product_type,regular_price,sale_price,manage_stock,stock_quantity,stock_status FROM products WHERE id=? AND status='published' FOR UPDATE");
     $q->execute([$pid]); $row=$q->fetch();
     if(!$row || $row['product_type']==='variable') throw new DomainException('product_variant_required');
     $price=(float)(($row['sale_price']!==null&&$row['sale_price']!=='')?$row['sale_price']:$row['regular_price']);
     if($price<=0) throw new DomainException('product_price_not_configured');
     if($row['stock_status']!=='in_stock') throw new DomainException('product_out_of_stock');
     if((int)$row['manage_stock']===1 && $row['stock_quantity']!==null && (float)$row['stock_quantity']<$qty) throw new DomainException('insufficient_stock');
     $sku=(string)($row['sku']??''); $name=(string)$row['name']; $meta=[];
    }
    $line=round($price*$qty,2); $subtotal=round($subtotal+$line,2);
    $normal[]=['product_id'=>(int)$pid,'variant_id'=>$vid===false?null:$vid,'name'=>$name,'sku'=>$sku,'qty'=>$qty,'price'=>$price,'line'=>$line,'metadata'=>$meta];
   }
   $grand=round($subtotal+$shipping,2);
   $orderNo='ES'.gmdate('ymd').strtoupper(bin2hex(random_bytes(5)));
   $billing=['first_name'=>$b['first_name'],'last_name'=>$b['last_name'],'phone'=>$b['phone'],'email'=>$b['email'],'country_code'=>'ZA'];
   $shippingSnapshot=$fulfilment==='delivery'?['fulfilment_method'=>'delivery','delivery_estimate'=>$deliveryEstimate,'first_name'=>$b['first_name'],'last_name'=>$b['last_name'],'phone'=>$b['phone'],'address_1'=>$b['address_1'],'address_2'=>$b['address_2'],'city'=>$b['city'],'province'=>$b['province'],'postcode'=>$b['postcode'],'country_code'=>'ZA']:['fulfilment_method'=>'collection','collection_address'=>$collectionAddress];
   $db()->prepare("INSERT INTO orders (order_number,customer_id,email,status,currency,subtotal,shipping_total,grand_total,payment_method,billing_address_snapshot,shipping_address_snapshot,customer_note) VALUES (?,?,?,'pending_payment','ZAR',?,?,?,'payfast',?,?,?)")
    ->execute([$orderNo,$customerId,$b['email'],$subtotal,$shipping,$grand,json_encode($billing,JSON_THROW_ON_ERROR),json_encode($shippingSnapshot,JSON_THROW_ON_ERROR),'Fulfilment: '.$fulfilment]);
   $oid=(int)$db()->lastInsertId();
   $ins=$db()->prepare('INSERT INTO order_items (order_id,product_id,product_name_snapshot,sku_snapshot,quantity,unit_price,line_total,metadata) VALUES (?,?,?,?,?,?,?,?)');
   foreach($normal as $n)$ins->execute([$oid,$n['product_id'],$n['name'],$n['sku'],$n['qty'],$n['price'],$n['line'],json_encode($n['metadata'],JSON_THROW_ON_ERROR)]);
   $db()->prepare("INSERT INTO payment_events (order_id,gateway,event_type,amount,currency,verification_status,idempotency_key,safe_payload) VALUES (?,'payfast','checkout_created',?,'ZAR','unverified',?,?)")
    ->execute([$oid,$grand,$orderNo,json_encode(['environment'=>'sandbox','fulfilment_method'=>$fulfilment],JSON_THROW_ON_ERROR)]);
   $db()->commit();
  } catch(DomainException $e) { if($db()->inTransaction())$db()->rollBack(); $json(['ok'=>false,'error'=>$e->getMessage()],422); }
    catch(Throwable $e) { if($db()->inTransaction())$db()->rollBack(); throw $e; }
  $payAddress=['first_name'=>$b['first_name'],'last_name'=>$b['last_name'],'email'=>$b['email'],'phone'=>$b['phone']];
  $fields=PayFast::checkoutFields($pf,['order_number'=>$orderNo,'grand_total'=>$grand],$payAddress,(string)$config['app']['base_url']);
  $json(['ok'=>true,'order_number'=>$orderNo,'subtotal'=>number_format($subtotal,2,'.',''),'shipping'=>number_format($shipping,2,'.',''),'fulfilment_method'=>$fulfilment,'delivery_estimate'=>$fulfilment==='delivery'?$deliveryEstimate:null,'grand_total'=>number_format($grand,2,'.',''),'payment_url'=>'https://'.$pf['host'].'/eng/process','payment_fields'=>$fields],201);
 }
 if($method==='POST'&&preg_match('~/api/payments/payfast/itn/?$~',$path)){
  $pf=PayFast::settings($config);if(!PayFast::validateNotification($_POST,$pf)){http_response_code(400);echo 'INVALID';exit;}
  $ref=(string)$_POST['m_payment_id'];$q=$db()->prepare('SELECT id,status,grand_total FROM orders WHERE order_number=? LIMIT 1');$q->execute([$ref]);$o=$q->fetch();if(!$o){http_response_code(404);echo 'ORDER NOT FOUND';exit;}
  $amount=round((float)($_POST['amount_gross']??0),2);if(abs($amount-(float)$o['grand_total'])>0.01||(string)($_POST['merchant_id']??'')!==$pf['merchant_id']){http_response_code(400);echo 'MISMATCH';exit;}
  $status=(string)$_POST['payment_status'];$db()->beginTransaction();try{
   $lock=$db()->prepare('SELECT id,status FROM orders WHERE id=? FOR UPDATE');$lock->execute([(int)$o['id']]);$locked=$lock->fetch();
   if($status==='COMPLETE'&&$locked&&$locked['status']==='pending_payment'){
    $lines=$db()->prepare('SELECT product_id,quantity,metadata FROM order_items WHERE order_id=? FOR UPDATE');$lines->execute([(int)$o['id']]);$stockOk=true;$orderLines=$lines->fetchAll();
    foreach($orderLines as $line){$meta=json_decode((string)($line['metadata']??'{}'),true)?:[];$variantId=(int)($meta['variant_id']??0);$qty=(float)$line['quantity'];$pid=(int)($line['product_id']??0);if($pid<1)continue;
     if($variantId>0){$sq=$db()->prepare('SELECT stock_quantity,stock_status FROM product_variants WHERE id=? AND product_id=? FOR UPDATE');$sq->execute([$variantId,$pid]);$stock=$sq->fetch();if(!$stock||$stock['stock_status']!=='in_stock'||($stock['stock_quantity']!==null&&(float)$stock['stock_quantity']<$qty))$stockOk=false;}
     else{$sq=$db()->prepare('SELECT manage_stock,stock_quantity,stock_status FROM products WHERE id=? FOR UPDATE');$sq->execute([$pid]);$stock=$sq->fetch();if(!$stock||$stock['stock_status']!=='in_stock'||((int)$stock['manage_stock']===1&&$stock['stock_quantity']!==null&&(float)$stock['stock_quantity']<$qty))$stockOk=false;}
    }
    if($stockOk){
     foreach($orderLines as $line){$meta=json_decode((string)($line['metadata']??'{}'),true)?:[];$variantId=(int)($meta['variant_id']??0);$qty=(float)$line['quantity'];$pid=(int)($line['product_id']??0);if($pid<1)continue;
      if($variantId>0){$db()->prepare("UPDATE product_variants SET stock_status=IF(stock_quantity-?<=0,'out_of_stock',stock_status),stock_quantity=GREATEST(0,stock_quantity-?) WHERE id=? AND product_id=? AND stock_quantity IS NOT NULL")->execute([$qty,$qty,$variantId,$pid]);}
      else{$db()->prepare("UPDATE products SET stock_status=IF(stock_quantity-?<=0,'out_of_stock',stock_status),stock_quantity=GREATEST(0,stock_quantity-?) WHERE id=? AND manage_stock=1 AND stock_quantity IS NOT NULL")->execute([$qty,$qty,$pid]);}
     }
     $db()->prepare("UPDATE orders SET status='paid',payment_reference=?,paid_at=UTC_TIMESTAMP() WHERE id=? AND status='pending_payment'")->execute([(string)($_POST['pf_payment_id']??''),(int)$o['id']]);
    }else{$db()->prepare("UPDATE orders SET status='paid_stock_review',payment_reference=?,paid_at=UTC_TIMESTAMP() WHERE id=? AND status='pending_payment'")->execute([(string)($_POST['pf_payment_id']??''),(int)$o['id']]);}
   }elseif(in_array($status,['FAILED','CANCELLED'],true)){$db()->prepare("UPDATE orders SET status='payment_failed' WHERE id=? AND status='pending_payment'")->execute([(int)$o['id']]);}
   $db()->prepare("INSERT INTO payment_events (order_id,gateway,gateway_reference,event_type,amount,currency,verification_status,idempotency_key,safe_payload) VALUES (?,'payfast',?,?,?,'ZAR','verified',?,?) ON DUPLICATE KEY UPDATE verification_status='verified'")->execute([(int)$o['id'],(string)($_POST['pf_payment_id']??''),$status,$amount,$ref.':'.$status,json_encode(['payment_status'=>$status],JSON_THROW_ON_ERROR)]);
   $db()->commit();
  }catch(Throwable $e){if($db()->inTransaction())$db()->rollBack();throw $e;}http_response_code(200);echo 'OK';exit;
 }

 if ($method==='GET' && preg_match('~/api/categories/?$~',$path)) {
  $categories=$db()->query("SELECT c.id,c.name,c.slug,c.description,c.parent_id,c.sort_order,COUNT(DISTINCT pc.product_id) AS product_count FROM categories c LEFT JOIN product_categories pc ON pc.category_id=c.id LEFT JOIN products p ON p.id=pc.product_id AND p.status='published' WHERE c.is_active=1 GROUP BY c.id,c.name,c.slug,c.description,c.parent_id,c.sort_order ORDER BY c.sort_order,c.name")->fetchAll();
  $json(['ok'=>true,'categories'=>$categories]);
 }
 if ($method==='GET' && preg_match('~/api/products/?$~',$path)) {
  $category=trim((string)($_GET['category'] ?? ''));
  $search=trim((string)($_GET['search'] ?? ''));
  $limit=max(1,min(100,(int)($_GET['limit'] ?? 60)));
  $sql="SELECT DISTINCT p.id,p.sku,p.name,p.slug,p.product_type,p.short_description,p.regular_price,p.sale_price,p.stock_status,p.stock_quantity,pi.source_path AS image_path,(SELECT GROUP_CONCAT(CONCAT(c.id,':',c.name,':',c.slug) SEPARATOR '|') FROM product_categories pc JOIN categories c ON c.id=pc.category_id WHERE pc.product_id=p.id AND c.is_active=1) AS category_data FROM products p LEFT JOIN product_images pi ON pi.product_id=p.id AND pi.is_primary=1 WHERE p.status='published'";
  $params=[];
  if ($category!=='') { $sql.=" AND EXISTS (SELECT 1 FROM product_categories pc JOIN categories c ON c.id=pc.category_id WHERE pc.product_id=p.id AND c.slug=? AND c.is_active=1)"; $params[]=$category; }
  if ($search!=='') { $sql.=" AND (p.name LIKE ? OR p.sku LIKE ? OR p.short_description LIKE ?)"; $term='%'.$search.'%'; array_push($params,$term,$term,$term); }
  $sql.=" ORDER BY p.created_at DESC,p.id DESC LIMIT ".$limit;
  $q=$db()->prepare($sql); $q->execute($params); $products=$q->fetchAll();
  foreach ($products as &$product) {
   $product['categories']=[];
   if (!empty($product['category_data'])) foreach (explode('|',$product['category_data']) as $part) {
    $bits=explode(':',$part,3);
    if (count($bits)===3) $product['categories'][]=['id'=>(int)$bits[0],'name'=>$bits[1],'slug'=>$bits[2]];
   }
   unset($product['category_data']);
  }
  unset($product);
  $json(['ok'=>true,'products'=>$products]);
 }
 if ($method==='GET' && preg_match('~/api/products/([a-zA-Z0-9-]+)/?$~',$path,$match)) {
  $slug=$match[1];
  $q=$db()->prepare("SELECT p.id,p.sku,p.name,p.slug,p.product_type,p.description,p.short_description,p.brand_line,p.regular_price,p.sale_price,p.stock_status,p.stock_quantity,p.weight_kg,p.requires_shipping FROM products p WHERE p.slug=? AND p.status='published' LIMIT 1");
  $q->execute([$slug]); $product=$q->fetch();
  if (!$product) $json(['ok'=>false,'error'=>'product_not_found'],404);
  $q=$db()->prepare('SELECT source_path,alt_text,sort_order,is_primary FROM product_images WHERE product_id=? ORDER BY is_primary DESC,sort_order,id');
  $q->execute([(int)$product['id']]); $product['images']=$q->fetchAll();
  $q=$db()->prepare('SELECT v.id,v.sku,v.option_values,v.regular_price,v.sale_price,v.stock_quantity,v.stock_status FROM product_variants v WHERE v.product_id=? ORDER BY v.id');
  $q->execute([(int)$product['id']]); $product['variants']=$q->fetchAll();
  $q=$db()->prepare('SELECT c.id,c.name,c.slug FROM categories c JOIN product_categories pc ON pc.category_id=c.id WHERE pc.product_id=? AND c.is_active=1 ORDER BY c.sort_order,c.name');
  $q->execute([(int)$product['id']]); $product['categories']=$q->fetchAll();
  $json(['ok'=>true,'product'=>$product]);
 }
 $json(['ok'=>false,'error'=>'not_found'],404);
} catch (Throwable $e) {
 error_log('[ekhaya-api] '.get_class($e).': '.$e->getMessage());
 Response::json(['ok'=>false,'error'=>'server_error'],500);
}
