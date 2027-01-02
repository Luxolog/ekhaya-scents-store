<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
function reply(int $s,array $d): never {http_response_code($s);echo json_encode($d,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);exit;}
function db(): PDO {$u=getenv('DATABASE_URL')?:'';$p=parse_url($u);if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Database unavailable');return new PDO('pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);}
try{
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')reply(405,['ok'=>false,'error'=>'POST required']);
 $token=trim((string)(getenv('EKHAYA_ADMIN_TOKEN')?:''));$given=(string)($_SERVER['HTTP_X_ADMIN_TOKEN']??'');if($token===''||$given===''||!hash_equals($token,$given))reply(401,['ok'=>false,'error'=>'Admin authentication required']);
 $in=json_decode(file_get_contents('php://input'),true);if(!is_array($in))reply(400,['ok'=>false,'error'=>'Invalid request']);
 $ref=trim((string)($in['order_number']??''));$status=strtolower(trim((string)($in['fulfillment_status']??'')));
 $allowed=['pending','processing','packed','shipped','delivered','cancelled'];
 if($ref===''||!in_array($status,$allowed,true))reply(422,['ok'=>false,'error'=>'Valid order and fulfilment status required']);
 $pdo=db();$q=$pdo->prepare('UPDATE orders SET fulfillment_status=:status WHERE order_number=:ref RETURNING order_number,payment_status,fulfillment_status');
 $q->execute(['status'=>$status,'ref'=>$ref]);$order=$q->fetch(PDO::FETCH_ASSOC);if(!$order)reply(404,['ok'=>false,'error'=>'Order not found']);
 reply(200,['ok'=>true,'order'=>$order]);
}catch(Throwable $e){error_log('Ekhaya fulfilment update: '.$e->getMessage());reply(500,['ok'=>false,'error'=>'Unable to update fulfilment status']);}
