<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, max-age=0');
function reply(int $s,array $d):never{http_response_code($s);echo json_encode($d,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
function admin_session():void{if(session_status()!==PHP_SESSION_ACTIVE){ini_set('session.use_strict_mode','1');session_name('ekhaya_admin_session');session_set_cookie_params(['secure'=>((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'),'httponly'=>true,'samesite'=>'Strict','path'=>'/']);session_start();}}
function db():PDO{$u=getenv('DATABASE_URL')?:'';$p=parse_url($u);if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Database unavailable');return new PDO('pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
try{
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')reply(405,['ok'=>false,'error'=>'GET required']);
 admin_session();if(empty($_SESSION['ekhaya_admin']))reply(401,['ok'=>false,'error'=>'Admin sign in required']);
 $pdo=db();$email=strtolower(trim((string)($_GET['email']??'')));$term=trim((string)($_GET['q']??''));if(strlen($term)>120)reply(422,['ok'=>false,'error'=>'Search is too long']);
 if($email!==''){
  if(!filter_var($email,FILTER_VALIDATE_EMAIL))reply(422,['ok'=>false,'error'=>'Invalid customer email']);
  $q=$pdo->prepare("SELECT order_number,customer_name,email,phone,delivery_area,delivery_address,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders WHERE lower(email)=:email ORDER BY created_at DESC LIMIT 100");$q->execute(['email'=>$email]);$orders=$q->fetchAll(PDO::FETCH_ASSOC);
  reply(200,['ok'=>true,'email'=>$email,'orders'=>$orders,'count'=>count($orders)]);
 }
 $sql="SELECT lower(o.email) AS email,MAX(o.customer_name) AS customer_name,MAX(o.phone) AS phone,COUNT(*)::int AS order_count,COUNT(*) FILTER(WHERE lower(o.payment_status)='paid')::int AS paid_orders,COALESCE(SUM(o.amount+o.shipping_amount) FILTER(WHERE lower(o.payment_status)='paid'),0) AS lifetime_value,MAX(o.created_at) AS last_order,MIN(o.created_at) AS first_order FROM orders o WHERE COALESCE(trim(o.email),'')<>''";
 $params=[];if($term!==''){$sql.=" AND (o.email ILIKE :term OR o.customer_name ILIKE :term OR o.phone ILIKE :term)";$params['term']='%'.$term.'%';}
 $sql.=" GROUP BY lower(o.email) ORDER BY MAX(o.created_at) DESC LIMIT 250";
 $q=$pdo->prepare($sql);$q->execute($params);$rows=$q->fetchAll(PDO::FETCH_ASSOC);reply(200,['ok'=>true,'customers'=>$rows,'count'=>count($rows)]);
}catch(Throwable $e){error_log('Admin customers: '.$e->getMessage());reply(500,['ok'=>false,'error'=>'Customer management unavailable']);}
