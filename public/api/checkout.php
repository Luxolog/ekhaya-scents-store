<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function out(int $status,array $body): never { http_response_code($status); echo json_encode($body,JSON_UNESCAPED_SLASHES); exit; }
function db(): PDO {
 $url=getenv('DATABASE_URL')?:''; if($url==='')throw new RuntimeException('Database unavailable');
 $p=parse_url($url); if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Database URL invalid');
 return new PDO('pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function payfast_signature(array $data,string $passphrase): string { $fields=['merchant_id','merchant_key','return_url','cancel_url','notify_url','notify_method','name_first','name_last','email_address','cell_number','m_payment_id','amount','item_name','item_description','custom_int1','custom_int2','custom_int3','custom_int4','custom_int5','custom_str1','custom_str2','custom_str3','custom_str4','custom_str5','email_confirmation','confirmation_address','currency','payment_method','subscription_type','billing_date','recurring_amount','frequency','cycles','subscription_notify_email','subscription_notify_webhook','subscription_notify_buyer'];$parts=[];foreach($fields as $k){if(!array_key_exists($k,$data))continue;$value=trim((string)$data[$k]);if($value==='')continue;$parts[]=$k.'='.urlencode($value);}if(trim($passphrase)!=='')$parts[]='passphrase='.urlencode(trim($passphrase));return md5(implode('&',$parts)); }
function input(): array { $v=json_decode(file_get_contents('php://input'),true); return is_array($v)?$v:[]; }
function start_session(): void {
 if(session_status()!==PHP_SESSION_ACTIVE){ini_set('session.use_strict_mode','1');session_set_cookie_params(['secure'=>(!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||((string)($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'),'httponly'=>true,'samesite'=>'Lax','path'=>'/']);session_start();}
}
try {
 $pdo=db(); $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='POST') {
  $in=input(); $action=(string)($in['action']??'');
  if($action==='register') {
   $name=trim((string)($in['name']??'')); $email=strtolower(trim((string)($in['email']??''))); $phone=trim((string)($in['phone']??'')); $pass=(string)($in['password']??'');
   if($name===''||strlen($name)>160||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||strlen($phone)>40||strlen($pass)<10||strlen($pass)>200)out(422,['ok'=>false,'error'=>'Enter your name, valid email and a password of at least 10 characters.']);
   try{$q=$pdo->prepare('INSERT INTO customers(first_name,email,phone,password_hash) VALUES(:name,:email,:phone,:hash) RETURNING id,first_name,email');$q->execute(['name'=>$name,'email'=>$email,'phone'=>$phone,'hash'=>password_hash($pass,PASSWORD_DEFAULT)]);}catch(PDOException $e){if($e->getCode()==='23505')out(409,['ok'=>false,'error'=>'An account already exists for this email.']);throw $e;}
   $u=$q->fetch(PDO::FETCH_ASSOC);start_session();session_regenerate_id(true);$_SESSION['customer_id']=(int)$u['id'];out(201,['ok'=>true,'customer'=>$u]);
  }
  if($action==='login') {
   $email=strtolower(trim((string)($in['email']??'')));$pass=(string)($in['password']??'');$q=$pdo->prepare('SELECT id,first_name,email,password_hash FROM customers WHERE email=:email');$q->execute(['email'=>$email]);$u=$q->fetch(PDO::FETCH_ASSOC);if(!$u||!password_verify($pass,$u['password_hash']))out(401,['ok'=>false,'error'=>'Email or password incorrect']);start_session();session_regenerate_id(true);$_SESSION['customer_id']=(int)$u['id'];unset($u['password_hash']);out(200,['ok'=>true,'customer'=>$u]);
  }
  if($action==='logout'){start_session();$_SESSION=[];session_destroy();out(200,['ok'=>true]);}
  if($action==='payfast') {
   $ref=trim((string)($in['reference']??''));$q=$pdo->prepare('SELECT id,order_number,email,customer_id,customer_name,amount,shipping_amount,payment_status FROM orders WHERE order_number=:ref');$q->execute(['ref'=>$ref]);$o=$q->fetch(PDO::FETCH_ASSOC);
   if(!$o)out(404,['ok'=>false,'error'=>'Order not found.']);
   if($o['payment_status']==='paid')out(409,['ok'=>false,'error'=>'This order is already paid.']);if((float)$o['shipping_amount']<=0)out(409,['ok'=>false,'error'=>'Shipping has not been calculated for this order. Payment is disabled until the delivery charge is confirmed.']);start_session();if(isset($o['customer_id'])&&$o['customer_id']!==null){if(empty($_SESSION['customer_id'])||(int)$_SESSION['customer_id']!==(int)$o['customer_id'])out(403,['ok'=>false,'error'=>'For security, sign in to the account that owns this order before starting payment.']);}else{if(!isset($_SESSION['guest_order_refs'])||!in_array($ref,$_SESSION['guest_order_refs'],true))out(403,['ok'=>false,'error'=>'For security, continue payment from the checkout session that created this guest order.']);}
   $required=['PAYFAST_MERCHANT_ID','PAYFAST_MERCHANT_KEY','PAYFAST_PASSPHRASE','APP_BASE_URL'];$cfg=[];foreach($required as $key){$cfg[$key]=trim((string)getenv($key));if($cfg[$key]==='')out(503,['ok'=>false,'error'=>'PayFast sandbox configuration is incomplete.']);}
   $sandbox=strtolower((string)getenv('PAYFAST_SANDBOX'))!=='false';$base=$sandbox?'https://sandbox.payfast.co.za/eng/process':'https://www.payfast.co.za/eng/process';
   if(!$sandbox)out(503,['ok'=>false,'error'=>'Live PayFast payments are disabled in this staging build.']);
   $customerName=trim((string)($o['customer_name']??'Customer'));$nameParts=preg_split('/\\s+/', $customerName, 2);$firstName=substr((string)($nameParts[0]??'Customer'),0,100);$lastName=substr((string)($nameParts[1]??''),0,100);$data=['merchant_id'=>$cfg['PAYFAST_MERCHANT_ID'],'merchant_key'=>$cfg['PAYFAST_MERCHANT_KEY'],'return_url'=>$cfg['APP_BASE_URL'].'/payment-return.html?order='.rawurlencode($o['order_number']),'cancel_url'=>$cfg['APP_BASE_URL'].'/payment-return.html?cancelled=1&order='.rawurlencode($o['order_number']),'notify_url'=>$cfg['APP_BASE_URL'].'/api/payfast-itn.php','name_first'=>$firstName,'name_last'=>$lastName,'email_address'=>$o['email'],'m_payment_id'=>$o['order_number'],'amount'=>number_format((float)$o['amount']+(float)$o['shipping_amount'],2,'.',''),'item_name'=>'Ekhaya Scents Order '.$o['order_number'],'custom_str1'=>$o['order_number']];
   $data['signature']=payfast_signature($data,$cfg['PAYFAST_PASSPHRASE']);out(200,['ok'=>true,'gateway'=>$base,'fields'=>$data,'sandbox'=>true,'message'=>'Sandbox payment form prepared. Order remains pending until verified ITN.']);
  }
  if($action==='order') {
   start_session();
   $customerId=isset($_SESSION['customer_id'])?(int)$_SESSION['customer_id']:null;
   $checkoutMode=(string)($in['checkoutMode']??'guest');
   if($checkoutMode==='account' && $customerId===null)out(401,['ok'=>false,'error'=>'Please sign in or create an account before placing an account order.']);
   if($checkoutMode==='guest' && $customerId!==null)out(409,['ok'=>false,'error'=>'You are signed in. Choose account checkout or sign out to place a guest order.']);
   $items=$in['items']??[];$email=strtolower(trim((string)($in['email']??'')));$name=trim((string)($in['name']??''));$phone=trim((string)($in['phone']??''));$area=trim((string)($in['area']??''));$shipping=99.00;$address=trim((string)($in['address']??''));$notes=trim((string)($in['notes']??''));
   if(!filter_var($email,FILTER_VALIDATE_EMAIL)||$name===''||$phone===''||$area===''||strlen($name)>160||strlen($phone)>40||strlen($area)>160||strlen($address)>500||strlen($notes)>1000||!is_array($items)||count($items)<1||count($items)>30)out(422,['ok'=>false,'error'=>'Complete customer and delivery details and add 1–30 items.']);
   $catalogueFile=dirname(__DIR__).'/data/catalogue.json';$catalogueData=json_decode((string)file_get_contents($catalogueFile),true);if(!is_array($catalogueData))out(503,['ok'=>false,'error'=>'Product catalogue unavailable.']);$catalogue=[];foreach($catalogueData as $product){if(!is_array($product)||!isset($product['id'],$product['name'])||!array_key_exists('price',$product)||$product['price']===null)continue;$catalogue[(string)$product['id']]=[(string)$product['name'],(float)$product['price']];}
   $clean=[];$total=0;foreach($items as $it){$id=(string)($it['id']??'');$qty=filter_var($it['quantity']??null,FILTER_VALIDATE_INT);if(!isset($catalogue[$id])||!$qty||$qty<1||$qty>30)out(422,['ok'=>false,'error'=>'Invalid item or quantity']);$p=$catalogue[$id];$line=round($p[1]*$qty,2);$clean[]=['id'=>$id,'name'=>$p[0],'quantity'=>$qty,'unitPrice'=>$p[1],'lineTotal'=>$line];$total+=$line;}
   if($customerId!==null){$cq=$pdo->prepare('SELECT first_name,email,phone FROM customers WHERE id=:id');$cq->execute(['id'=>$customerId]);$account=$cq->fetch(PDO::FETCH_ASSOC);if(!$account){$_SESSION=[];session_destroy();out(401,['ok'=>false,'error'=>'Please sign in again before placing your order.']);}if(strtolower($account['email'])!==$email)out(403,['ok'=>false,'error'=>'For an account order, use the email address on your signed-in account.']);$name=$account['first_name'];if(trim($account['phone']??'')!=='')$phone=$account['phone'];}
   $ref='EKS-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(4)));
   $pdo->beginTransaction();$q=$pdo->prepare('INSERT INTO orders(order_number,customer_id,email,customer_name,phone,delivery_area,delivery_address,notes,amount,shipping_amount,payment_status,fulfillment_status) VALUES(:ref,:customer,:email,:name,:phone,:area,:address,:notes,:amount,:shipping,\'pending\',\'pending\') RETURNING id');$q->execute(['ref'=>$ref,'customer'=>$customerId,'email'=>$email,'name'=>$name,'phone'=>$phone,'area'=>$area,'address'=>$address,'notes'=>$notes,'amount'=>$total,'shipping'=>$shipping]);$orderId=(int)$q->fetchColumn();$iq=$pdo->prepare('INSERT INTO order_items(order_id,product_code,product_name,quantity,unit_price,line_total) VALUES(:order,:code,:name,:qty,:price,:line)');foreach($clean as $it)$iq->execute(['order'=>$orderId,'code'=>$it['id'],'name'=>$it['name'],'qty'=>$it['quantity'],'price'=>$it['unitPrice'],'line'=>$it['lineTotal']]);$pdo->commit();if($customerId===null){if(!isset($_SESSION['guest_order_refs']))$_SESSION['guest_order_refs']=[];$_SESSION['guest_order_refs'][]=$ref;$_SESSION['guest_order_refs']=array_slice(array_unique($_SESSION['guest_order_refs']),-20);}out(201,['ok'=>true,'reference'=>$ref,'productTotal'=>round($total,2),'shippingPending'=>false,'shippingAmount'=>99.00,'total'=>round($total+99.00,2),'paymentStatus'=>'pending','message'=>'Order recorded with flat shipping of R99.00. Payment remains pending and this staging order is unpaid.']);
  }
  out(400,['ok'=>false,'error'=>'Unknown action']);
 }
 if($method==='GET'&&isset($_GET['order'])) {
  $ref=trim((string)$_GET['order']);$email=strtolower(trim((string)($_GET['email']??'')));
  if($ref===''||!filter_var($email,FILTER_VALIDATE_EMAIL))out(422,['ok'=>false,'error'=>'Enter an order reference and the email used for the order.']);
  $q=$pdo->prepare('SELECT id,order_number,customer_name,email,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders WHERE order_number=:ref AND lower(email)=:email');$q->execute(['ref'=>$ref,'email'=>$email]);$o=$q->fetch(PDO::FETCH_ASSOC);if(!$o)out(404,['ok'=>false,'error'=>'Order not found. Check your reference and email.']);
  $iq=$pdo->prepare('SELECT product_name,quantity,unit_price,line_total FROM order_items WHERE order_id=:id ORDER BY id');$iq->execute(['id'=>(int)$o['id']]);$o['items']=$iq->fetchAll(PDO::FETCH_ASSOC);unset($o['id']);out(200,['ok'=>true,'order'=>$o]);
 }
 if($method==='GET'){start_session();if(empty($_SESSION['customer_id']))out(401,['ok'=>false,'error'=>'Sign in required']);$q=$pdo->prepare('SELECT order_number,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders WHERE customer_id=:id ORDER BY created_at DESC LIMIT 50');$q->execute(['id'=>(int)$_SESSION['customer_id']]);out(200,['ok'=>true,'orders'=>$q->fetchAll(PDO::FETCH_ASSOC)]);}
 out(405,['ok'=>false,'error'=>'GET or POST required']);
}catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('Ekhaya checkout API: '.$e->getMessage());out(500,['ok'=>false,'error'=>'Checkout service temporarily unavailable']);}
