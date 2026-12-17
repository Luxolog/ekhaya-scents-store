<?php
declare(strict_types=1);

/**
 * End-to-end checkout API QA against a disposable MySQL schema.
 * Starts the real PHP API, requests CSRF, posts checkout, and asserts persisted
 * order/item/payment-event data plus invalid cart/fulfilment rejection.
 * PayFast hosted payment is not contacted; credentials are sandbox placeholders.
 */
$dsn = getenv('EKHAYA_TEST_DSN') ?: '';
$user = getenv('EKHAYA_TEST_DB_USER') ?: '';
$password = getenv('EKHAYA_TEST_DB_PASSWORD') ?: '';
if ($dsn === '') { fwrite(STDERR, "EKHAYA_TEST_DSN required\n"); exit(2); }

$pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("DELETE FROM payment_events");
$pdo->exec("DELETE FROM order_items");
$pdo->exec("DELETE FROM orders");
$pdo->exec("DELETE FROM product_variants");
$pdo->exec("DELETE FROM products");
$pdo->exec("INSERT INTO products (id,sku,name,slug,product_type,status,regular_price,sale_price,manage_stock,stock_quantity,stock_status,requires_shipping) VALUES (990001,'QA-API-001','QA API Product','qa-api-product','simple','published',120.00,NULL,1,8,'in_stock',1),(990002,'QA-API-DRAFT','QA Draft Product','qa-api-draft','simple','draft',50.00,NULL,0,NULL,'in_stock',1)");

$privateRoot = dirname(__DIR__) . '/v2/server';
$configPath = $privateRoot . '/config.local.php';
$config = [
 'app'=>['environment'=>'test','base_url'=>'http://127.0.0.1:18765','timezone'=>'Africa/Johannesburg','allowed_origins'=>[],'session_cookie_secure'=>false],
 'database'=>['host'=>'127.0.0.1','port'=>'3306','name'=>getenv('EKHAYA_TEST_DB_NAME') ?: 'ekhaya_checkout_qa','user'=>$user,'password'=>$password],
 'security'=>['rate_limit_secret'=>'integration-test-secret','admin_emails'=>[]],
 'fulfilment'=>['delivery_fee'=>'99.00','delivery_estimate'=>'2-3 days','collection_address'=>'QA collection point'],
 'payfast'=>['environment'=>'sandbox','merchant_id'=>'sandbox-test-merchant','merchant_key'=>'sandbox-test-key','passphrase'=>'sandbox-test-passphrase']
];
file_put_contents($configPath, "<?php\nreturn " . var_export($config,true) . ";\n");
$serverLog = sys_get_temp_dir() . '/ekhaya-api-qa-server.log';
$server = proc_open([PHP_BINARY,'-S','127.0.0.1:18765','-t',$privateRoot.'/public',$privateRoot.'/public/api/index.php'],[0=>['pipe','r'],1=>['file',$serverLog,'a'],2=>['file',$serverLog,'a']],$pipes,$privateRoot);
if (!is_resource($server)) { unlink($configPath); throw new RuntimeException('Could not start test API server'); }
$checks=0;
$assert=static function(bool $ok,string $msg) use (&$checks):void { ++$checks; if(!$ok){fwrite(STDERR,"FAIL: ".$msg."\n");exit(1);} };
// PHP's built-in server starts asynchronously; wait for the real API socket before testing.
$ready=false;
for($attempt=0;$attempt<30;$attempt++){
 $socket=@fsockopen('127.0.0.1',18765,$errno,$errstr,0.2);
 if($socket){fclose($socket);$ready=true;break;}
 usleep(100000);
}
$assert($ready,'real API test server becomes ready');
$http=static function(string $path,string $method='GET',array $payload=[],string $cookie='',string $csrfToken='') {
 $headers=['Accept: application/json','Content-Type: application/json'];
 if($cookie!=='')$headers[]='Cookie: '.$cookie;
 if($csrfToken!=='')$headers[]='X-CSRF-Token: '.$csrfToken;
 $ch=curl_init('http://127.0.0.1:18765'.$path);
 curl_setopt_array($ch,[
  CURLOPT_RETURNTRANSFER=>true,
  CURLOPT_HEADER=>true,
  CURLOPT_HTTPHEADER=>$headers,
  CURLOPT_CUSTOMREQUEST=>$method,
  CURLOPT_POSTFIELDS=>$method==='GET'?null:json_encode($payload,JSON_THROW_ON_ERROR),
  CURLOPT_CONNECTTIMEOUT=>3,
  CURLOPT_TIMEOUT=>8,
 ]);
 $raw=curl_exec($ch);
 if($raw===false){$error=curl_error($ch);curl_close($ch);throw new RuntimeException('Checkout API HTTP client failed: '.$error);}
 $status=(int)curl_getinfo($ch,CURLINFO_RESPONSE_CODE);
 $headerSize=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE);
 curl_close($ch);
 $rawHeaders=substr($raw,0,$headerSize);
 $body=substr($raw,$headerSize);
 $responseHeaders=preg_split('/\\r?\\n/',trim($rawHeaders))?:[];
 return [$status,json_decode($body,true),$responseHeaders];
};
try {
 $csrf=$http('/api/auth/csrf');
 $assert($csrf[0]===200 && !empty($csrf[1]['csrf_token']),'real API CSRF endpoint responds');
 $cookie=''; foreach($csrf[2] as $h) if(stripos($h,'Set-Cookie:')===0)$cookie=trim(explode(';',substr($h,strlen('Set-Cookie:')))[0]);
 $assert($cookie!=='','API session cookie is issued');
 $assert(str_contains($cookie,'ekhaya_session='),'expected Ekhaya session cookie name');
 // Prove the cookie actually resumes the same PHP session before attempting a CSRF-protected POST.
 $resumed=$http('/api/auth/csrf','GET',[],$cookie);
 fwrite(STDERR, 'SESSION DEBUG cookie=' . json_encode($cookie) . ' first_headers=' . json_encode($csrf[2]) . ' resumed_headers=' . json_encode($resumed[2]) . ' serverlog=' . (@file_get_contents($serverLog) ?: '') . "\n");
 $assert($resumed[0]===200 && hash_equals((string)$csrf[1]['csrf_token'],(string)($resumed[1]['csrf_token']??'')),'session cookie resumes CSRF session (HTTP '.$resumed[0].'; token_match='.(isset($resumed[1]['csrf_token'])&&hash_equals((string)$csrf[1]['csrf_token'],(string)$resumed[1]['csrf_token'])?'yes':'no').'; response='.json_encode($resumed[1]).')');
 $post=static function(array $data) use ($cookie,$csrf,$http) {
  return $http('/api/checkout/create','POST',$data,$cookie,(string)$csrf[1]['csrf_token']);
 };
$payload=['items'=>[['product_id'=>990001,'quantity'=>2]],'fulfilment_method'=>'collection','first_name'=>'QA','last_name'=>'Buyer','email'=>'qa-buyer@example.test','phone'=>'0820000000'];
 $created=$post($payload);
 $assert($created[0]===201 && ($created[1]['ok']??false)===true,'real checkout API creates Sandbox checkout order (HTTP '.$created[0].'; error='.($created[1]['error']??'none').'; response='.json_encode($created[1]).')');
 $assert($created[1]['subtotal']==='240.00' && $created[1]['grand_total']==='240.00','server catalogue price and collection total are authoritative');
 $assert(str_starts_with((string)$created[1]['order_number'],'ES'),'checkout returns generated order reference');
 $q=$pdo->prepare('SELECT id,status,subtotal,shipping_total,grand_total,payment_method FROM orders WHERE order_number=?');
 $q->execute([$created[1]['order_number']]); $order=$q->fetch();
 $assert($order && $order['status']==='pending_payment' && $order['payment_method']==='payfast','database stores pending PayFast order');
 $q=$pdo->prepare('SELECT product_id,quantity,unit_price,line_total FROM order_items WHERE order_id=?');$q->execute([$order['id']]);$line=$q->fetch();
 $assert($line && (int)$line['product_id']===990001 && (int)$line['quantity']===2 && (float)$line['unit_price']===120.00 && (float)$line['line_total']===240.00,'order item snapshots catalogue product, quantity and price');
 $q=$pdo->prepare("SELECT gateway,verification_status,idempotency_key,safe_payload FROM payment_events WHERE order_id=?");$q->execute([$order['id']]);$event=$q->fetch();
 $assert($event && $event['gateway']==='payfast' && $event['verification_status']==='unverified' && $event['idempotency_key']===$created[1]['order_number'],'checkout creates unverified PayFast event before payment');
 $bad=$post(array_merge($payload,['items'=>[['product_id'=>990002,'quantity'=>1]]]));
 $assert($bad[0]===422 && ($bad[1]['ok']??true)===false,'unpublished product is rejected by actual checkout API');
 $bad=$post(array_merge($payload,['items'=>[['product_id'=>990001,'quantity'=>21]]]));
 $assert($bad[0]===422,'quantity above API limit is rejected');
 $bad=$post(array_merge($payload,['fulfilment_method'=>'invalid']));
 $assert($bad[0]===422,'invalid fulfilment method is rejected');
 echo "PASS: {$checks} real checkout API + MySQL integration assertions\n";
} finally {
 proc_terminate($server); proc_close($server);
 if(is_file($configPath))unlink($configPath);
}
