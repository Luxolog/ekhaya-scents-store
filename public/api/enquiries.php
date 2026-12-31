<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$method=$_SERVER['REQUEST_METHOD']??'GET';
if($method==='OPTIONS'){header('Access-Control-Allow-Methods: POST, GET, OPTIONS');header('Access-Control-Allow-Headers: Content-Type, X-Admin-Token');http_response_code(204);exit;}
function reply(int $code,array $data): never {http_response_code($code);echo json_encode($data,JSON_UNESCAPED_SLASHES);exit;}
function db(): PDO {
 $url=getenv('DATABASE_URL')?:''; if($url==='')throw new RuntimeException('DATABASE_URL not configured');
 $p=parse_url($url); if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('Invalid DATABASE_URL');
 $dsn='pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require';
 return new PDO($dsn,rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
try {
 if($method==='POST'){
  $in=json_decode(file_get_contents('php://input'),true);if(!is_array($in))reply(400,['ok'=>false,'error'=>'Invalid JSON']);
  $name=trim((string)($in['customer']??''));$phone=trim((string)($in['phone']??''));$area=trim((string)($in['area']??''));$notes=trim((string)($in['note']??''));$items=$in['items']??[];
  if($name===''||strlen($name)>160||$phone===''||strlen($phone)>40||$area===''||strlen($area)>160||!is_array($items)||count($items)<1||count($items)>30)reply(422,['ok'=>false,'error'=>'Please provide buyer details and 1–30 valid items']);
  $catalogue=['isibindi'=>['Isibindi',285],'umoya'=>['Umoya',285],'amandla'=>['Amandla',285],'ulonwabo'=>['Ulonwabo',285],'ubulumko'=>['Ubulumko',285],'ubunono'=>['Ubunono',285],'car'=>['Car Perfume',65],'diffuser'=>['Reed Diffuser',299],'linen'=>['Linen Spray',149],'bundle'=>['Origin + Car Bundle',512.50]];
  $clean=[];$total=0;
  foreach($items as $it){$id=(string)($it['id']??'');$qty=filter_var($it['quantity']??null,FILTER_VALIDATE_INT);if(!isset($catalogue[$id])||!$qty||$qty<1||$qty>50)reply(422,['ok'=>false,'error'=>'Invalid product or quantity']);$p=$catalogue[$id];$clean[]=['id'=>$id,'name'=>$p[0],'quantity'=>$qty,'unitPrice'=>$p[1],'lineTotal'=>round($p[1]*$qty,2)];$total+=round($p[1]*$qty,2);}
  $ref='EKS-'.date('ymd').'-'.strtoupper(bin2hex(random_bytes(4)));$pdo=db();$q=$pdo->prepare('INSERT INTO enquiries(reference,customer_name,phone,delivery_area,notes,items,product_total) VALUES(:ref,:name,:phone,:area,:notes,:items,:total)');$q->execute(['ref'=>$ref,'name'=>$name,'phone'=>$phone,'area'=>$area,'notes'=>$notes,'items'=>json_encode($clean),'total'=>number_format($total,2,'.','')]);reply(201,['ok'=>true,'reference'=>$ref,'productTotal'=>$total,'status'=>'enquiry-received']);
 }
 if($method==='GET'){
  $token=getenv('EKHAYA_ADMIN_TOKEN')?:'';$given=$_SERVER['HTTP_X_ADMIN_TOKEN']??'';if($token===''||!hash_equals($token,$given))reply(401,['ok'=>false,'error'=>'Admin authentication required']);
  $limit=max(1,min(100,(int)($_GET['limit']??50)));$q=db()->prepare('SELECT reference,customer_name,phone,delivery_area,notes,items,product_total,status,created_at FROM enquiries ORDER BY created_at DESC LIMIT '.$limit);$q->execute();reply(200,['ok'=>true,'enquiries'=>$q->fetchAll(PDO::FETCH_ASSOC)]);
 }
 reply(405,['ok'=>false,'error'=>'POST or authenticated GET required']);
}catch(Throwable $e){error_log('Ekhaya enquiry API: '.$e->getMessage());reply(500,['ok'=>false,'error'=>'Service temporarily unavailable']);}
