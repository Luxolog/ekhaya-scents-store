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
function input(): array { $v=json_decode(file_get_contents('php://input'),true); return is_array($v)?$v:[]; }
try {
 $pdo=db(); $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='POST') {
  $in=input(); $action=(string)($in['action']??'');
  if($action==='register') {
   $name=trim((string)($in['name']??'')); $email=strtolower(trim((string)($in['email']??''))); $phone=trim((string)($in['phone']??'')); $pass=(string)($in['password']??'');
   if($name===''||strlen($name)>160||!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||strlen($phone)>40||strlen($pass)<10||strlen($pass)>200)out(422,['ok'=>false,'error'=>'Enter your name, valid email and a password of at least 10 characters.']);
   $q=$pdo->prepare('INSERT INTO customers(first_name,email,phone,password_hash) VALUES(:name,:email,:phone,:hash) RETURNING id,first_name,email');$q->execute(['name'=>$name,'email'=>$email,'phone'=>$phone,'hash'=>password_hash($pass,PASSWORD_DEFAULT)]);$u=$q->fetch(PDO::FETCH_ASSOC);session_start();session_regenerate_id(true);$_SESSION['customer_id']=(int)$u['id'];out(201,['ok'=>true,'customer'=>$u]);
  }
  if($action==='login') {
   $email=strtolower(trim((string)($in['email']??'')));$pass=(string)($in['password']??'');$q=$pdo->prepare('SELECT id,first_name,email,password_hash FROM customers WHERE email=:email');$q->execute(['email'=>$email]);$u=$q->fetch(PDO::FETCH_ASSOC);if(!$u||!password_verify($pass,$u['password_hash']))out(401,['ok'=>false,'error'=>'Email or password incorrect']);session_start();session_regenerate_id(true);$_SESSION['customer_id']=(int)$u['id'];unset($u['password_hash']);out(200,['ok'=>true,'customer'=>$u]);
  }
  if($action==='logout'){session_start();$_SESSION=[];session_destroy();out(200,['ok'=>true]);}
  if($action==='order') {
   $items=$in['items']??[];$email=strtolower(trim((string)($in['email']??'')));$name=trim((string)($in['name']??''));$phone=trim((string)($in['phone']??''));$area=trim((string)($in['area']??''));$address=trim((string)($in['address']??''));$notes=trim((string)($in['notes']??''));
   if(!filter_var($email,FILTER_VALIDATE_EMAIL)||$name===''||$phone===''||$area===''||!is_array($items)||count($items)<1||count($items)>30)out(422,['ok'=>false,'error'=>'Complete customer and delivery details and add 1–30 items.']);
   $catalogue=['isibindi'=>['Isibindi',285],'umoya'=>['Umoya',285],'amandla'=>['Amandla',285],'ulonwabo'=>['Ulonwabo',285],'ubulumko'=>['Ubulumko',285],'ubunono'=>['Ubunono',285],'car'=>['Car Perfume',65],'diffuser'=>['Reed Diffuser',299],'linen'=>['Linen Spray',149],'bundle'=>['Origin + Car Bundle',512.50]];
   $clean=[];$total=0;foreach($items as $it){$id=(string)($it['id']??'');$qty=filter_var($it['quantity']??null,FILTER_VALIDATE_INT);if(!isset($catalogue[$id])||!$qty||$qty<1||$qty>30)out(422,['ok'=>false,'error'=>'Invalid item or quantity']);$p=$catalogue[$id];$line=round($p[1]*$qty,2);$clean[]=['id'=>$id,'name'=>$p[0],'quantity'=>$qty,'unitPrice'=>$p[1],'lineTotal'=>$line];$total+=$line;}
   session_start();$customerId=isset($_SESSION['customer_id'])?(int)$_SESSION['customer_id']:null;$ref='EKS-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(4)));$guestHash=password_hash(bin2hex(random_bytes(24)),PASSWORD_DEFAULT);
   $pdo->beginTransaction();$q=$pdo->prepare('INSERT INTO orders(order_number,customer_id,email,customer_name,phone,delivery_area,delivery_address,notes,amount,shipping_amount,payment_status,fulfillment_status,guest_lookup_hash) VALUES(:ref,:customer,:email,:name,:phone,:area,:address,:notes,:amount,0,\'pending\',\'pending\',:lookup) RETURNING id');$q->execute(['ref'=>$ref,'customer'=>$customerId,'email'=>$email,'name'=>$name,'phone'=>$phone,'area'=>$area,'address'=>$address,'notes'=>$notes,'amount'=>$total,'lookup'=>$guestHash]);$orderId=(int)$q->fetchColumn();$iq=$pdo->prepare('INSERT INTO order_items(order_id,product_code,product_name,quantity,unit_price,line_total) VALUES(:order,:code,:name,:qty,:price,:line)');foreach($clean as $it)$iq->execute(['order'=>$orderId,'code'=>$it['id'],'name'=>$it['name'],'qty'=>$it['quantity'],'price'=>$it['unitPrice'],'line'=>$it['lineTotal']]);$pdo->commit();out(201,['ok'=>true,'reference'=>$ref,'productTotal'=>round($total,2),'shipping'=>0,'total'=>round($total,2),'paymentStatus'=>'pending','message'=>'Order recorded. Payment gateway integration is the next step.']);
  }
  out(400,['ok'=>false,'error'=>'Unknown action']);
 }
 if($method==='GET'){session_start();if(empty($_SESSION['customer_id']))out(401,['ok'=>false,'error'=>'Sign in required']);$q=$pdo->prepare('SELECT order_number,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders WHERE customer_id=:id ORDER BY created_at DESC LIMIT 50');$q->execute(['id'=>(int)$_SESSION['customer_id']]);out(200,['ok'=>true,'orders'=>$q->fetchAll(PDO::FETCH_ASSOC)]);}
 out(405,['ok'=>false,'error'=>'GET or POST required']);
}catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('Ekhaya checkout API: '.$e->getMessage());out(500,['ok'=>false,'error'=>'Checkout service temporarily unavailable']);}
