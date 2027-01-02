<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

function reply(int $status, array $data): never {
 http_response_code($status);
 echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
 exit;
}
function db(): PDO {
 $url=getenv('DATABASE_URL')?:'';
 if($url==='')throw new RuntimeException('Database unavailable');
 $p=parse_url($url);
 if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Database URL invalid');
 return new PDO(
  'pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',
  rawurldecode($p['user']??''),
  rawurldecode($p['pass']??''),
  [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]
 );
}
try {
 if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')reply(405,['ok'=>false,'error'=>'GET required']);
 $token=trim((string)(getenv('EKHAYA_ADMIN_TOKEN')?:''));
 $given=(string)($_SERVER['HTTP_X_ADMIN_TOKEN']??'');
 if($token===''||$given===''||!hash_equals($token,$given))reply(401,['ok'=>false,'error'=>'Admin authentication required']);
 $limit=max(1,min(100,(int)($_GET['limit']??50)));
 $status=strtolower(trim((string)($_GET['status']??'all')));
 $allowed=['all','pending','paid','failed','cancelled'];
 if(!in_array($status,$allowed,true))reply(422,['ok'=>false,'error'=>'Invalid payment status']);
 $pdo=db();
 $where=$status==='all'?'':'WHERE lower(payment_status)=:status';
 $sql='SELECT id,order_number,email,customer_name,phone,delivery_area,delivery_address,notes,amount,shipping_amount,payment_status,fulfillment_status,created_at,paid_at FROM orders '.$where.' ORDER BY created_at DESC LIMIT '.$limit;
 $q=$pdo->prepare($sql);
 if($status!=='all')$q->bindValue(':status',$status,PDO::PARAM_STR);
 $q->execute();
 $orders=$q->fetchAll(PDO::FETCH_ASSOC);
 if($orders){
  $ids=array_map(static fn($o)=>(int)$o['id'],$orders);
  $marks=implode(',',array_fill(0,count($ids),'?'));
  $iq=$pdo->prepare('SELECT order_id,product_code,product_name,quantity,unit_price,line_total FROM order_items WHERE order_id IN ('.$marks.') ORDER BY id');
  $iq->execute($ids);
  $items=[];
  foreach($iq->fetchAll(PDO::FETCH_ASSOC) as $item)$items[(int)$item['order_id']][]=$item;
  foreach($orders as &$order){$order['items']=$items[(int)$order['id']]??[];unset($order['id']);}
  unset($order);
 }
 reply(200,['ok'=>true,'orders'=>$orders,'count'=>count($orders),'limit'=>$limit,'status'=>$status]);
}catch(Throwable $e){
 error_log('Ekhaya admin orders API: '.$e->getMessage());
 reply(500,['ok'=>false,'error'=>'Unable to load orders']);
}
