<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store, max-age=0');
function reply(int $s,array $d): never {http_response_code($s);echo json_encode($d,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
function admin_session(): void {if(session_status()!==PHP_SESSION_ACTIVE){ini_set('session.use_strict_mode','1');session_name('ekhaya_admin_session');session_set_cookie_params(['secure'=>((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'),'httponly'=>true,'samesite'=>'Strict','path'=>'/','lifetime'=>0]);session_start();}}
function db(): PDO {$u=getenv('DATABASE_URL')?:'';$p=parse_url($u);if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Database unavailable');return new PDO('pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
try{
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')reply(405,['ok'=>false,'error'=>'GET required']);
 admin_session();if(empty($_SESSION['ekhaya_admin']))reply(401,['ok'=>false,'error'=>'Admin sign in required']);
 $limit=max(1,min(100,(int)($_GET['limit']??50)));$status=strtolower(trim((string)($_GET['status']??'all')));$term=trim((string)($_GET['q']??''));$fulfilment=strtolower(trim((string)($_GET['fulfilment']??'all')));
 $allowed=['all','pending','paid','failed','cancelled'];$allowedFulfilment=['all','pending','processing','packed','shipped','delivered','cancelled'];if(!in_array($fulfilment,$allowedFulfilment,true))reply(422,['ok'=>false,'error'=>'Invalid fulfilment status']);if(!in_array($status,$allowed,true))reply(422,['ok'=>false,'error'=>'Invalid payment status']);if(strlen($term)>120)reply(422,['ok'=>false,'error'=>'Search is too long']);
 $pdo=db();$conditions=[];$params=[];if($status!=='all'){$conditions[]='lower(payment_status)=:status';$params['status']=$status;}
 if($fulfilment!=='all'){$conditions[]='lower(fulfillment_status)=:fulfilment';$params['fulfilment']=$fulfilment;}if($term!==''){$conditions[]="(order_number ILIKE :term OR customer_name ILIKE :term OR email ILIKE :term OR phone ILIKE :term)";$params['term']='%'.$term.'%';}
 $where=$conditions?'WHERE '.implode(' AND ',$conditions):'';
 $q=$pdo->prepare('SELECT id,order_number,email,customer_name,phone,delivery_area,delivery_address,notes,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders '.$where.' ORDER BY created_at DESC LIMIT '.$limit);$q->execute($params);$orders=$q->fetchAll(PDO::FETCH_ASSOC);
 if($orders){$ids=array_map(static fn($o)=>(int)$o['id'],$orders);$marks=implode(',',array_fill(0,count($ids),'?'));$iq=$pdo->prepare('SELECT order_id,product_code,product_name,quantity,unit_price,line_total FROM order_items WHERE order_id IN ('.$marks.') ORDER BY id');$iq->execute($ids);$items=[];foreach($iq->fetchAll(PDO::FETCH_ASSOC) as $i)$items[(int)$i['order_id']][]=$i;foreach($orders as &$o){$o['items']=$items[(int)$o['id']]??[];unset($o['id']);}unset($o);}
 reply(200,['ok'=>true,'orders'=>$orders,'count'=>count($orders),'limit'=>$limit,'status'=>$status,'fulfilment'=>$fulfilment,'query'=>$term]);
}catch(Throwable $e){error_log('Ekhaya admin orders: '.$e->getMessage());reply(500,['ok'=>false,'error'=>'Unable to load orders']);}
