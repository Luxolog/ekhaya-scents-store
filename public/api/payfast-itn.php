<?php
declare(strict_types=1);
header('Content-Type: text/plain; charset=utf-8');
function db(): PDO {
 $url=getenv('DATABASE_URL')?:'';$p=parse_url($url);if(!$p||empty($p['host'])||empty($p['path']))throw new RuntimeException('DB config missing');
 return new PDO('pgsql:host='.$p['host'].';port='.($p['port']??5432).';dbname='.ltrim($p['path'],'/').';sslmode=require',rawurldecode($p['user']??''),rawurldecode($p['pass']??''),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false]);
}
function reject(string $why='Invalid ITN'): never {http_response_code(400);echo $why;exit;}
function signature(array $data,string $pass): string {$parts=[];foreach($data as $k=>$v){if($k==='signature')continue;$parts[]=$k.'='.urlencode(trim((string)$v));}$query=implode('&',$parts);if($pass!=='')$query.='&passphrase='.urlencode(trim($pass));return md5($query);}
function request_ip(): string {
 // Render terminates TLS and forwards the original caller address to Apache.
 $forwarded=trim((string)($_SERVER['HTTP_X_FORWARDED_FOR']??''));
 if($forwarded!==''){ $first=trim(explode(',', $forwarded)[0]); if(filter_var($first,FILTER_VALIDATE_IP))return $first; }
 $remote=trim((string)($_SERVER['REMOTE_ADDR']??''));
 return filter_var($remote,FILTER_VALIDATE_IP)?$remote:'';
}
try {
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')reject('POST required');
 $raw=file_get_contents('php://input');parse_str($raw,$data);if(!is_array($data)||!$data)reject('Missing payload');
 $merchant=trim((string)getenv('PAYFAST_MERCHANT_ID'));$pass=trim((string)getenv('PAYFAST_PASSPHRASE'));if($merchant===''||$pass==='')reject('Gateway configuration missing');
 $validHosts=['www.payfast.co.za','sandbox.payfast.co.za','w1w.payfast.co.za','w2w.payfast.co.za'];$validIps=[];foreach($validHosts as $host){$ips=gethostbynamel($host);if($ips!==false)$validIps=array_merge($validIps,$ips);} $sender=request_ip();if($sender===''||!in_array($sender,array_unique($validIps),true))reject('Untrusted source IP');
 $sig=(string)($data['signature']??'');if($sig===''||!hash_equals(signature($data,$pass),$sig))reject('Signature mismatch');
 if((string)($data['merchant_id']??'')!==$merchant)reject('Merchant mismatch');
 $sandbox=strtolower((string)getenv('PAYFAST_SANDBOX'))!=='false';if(!$sandbox)reject('Live callback disabled in staging');
 $ch=curl_init('https://sandbox.payfast.co.za/eng/query/validate');curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$raw,CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>10,CURLOPT_TIMEOUT=>20,CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);$response=curl_exec($ch);$status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);curl_close($ch);if($response===false||$status!==200||trim((string)$response)!=='VALID')reject('PayFast validation failed');
 $ref=trim((string)($data['m_payment_id']??''));$txn=trim((string)($data['pf_payment_id']??''));$grossRaw=(string)($data['amount_gross']??'');$state=strtoupper(trim((string)($data['payment_status']??'')));$currency=strtoupper(trim((string)($data['currency']??'')));if($ref===''||$txn===''||!preg_match('/^\d+\.\d{2}$/',$grossRaw)||!in_array($state,['COMPLETE','FAILED','PENDING','CANCELLED'],true)||$currency!=='ZAR')reject('Invalid payment fields');$amount=(float)$grossRaw;if($amount<=0)reject('Invalid payment amount');$receiver=(string)($data['receiver_email']??'');$expectedReceiver=trim((string)getenv('PAYFAST_MERCHANT_EMAIL'));if($expectedReceiver!==''&&strtolower($receiver)!==strtolower($expectedReceiver))reject('Receiver email mismatch');
 $pdo=db();$pdo->beginTransaction();$q=$pdo->prepare('SELECT id,order_number,amount,shipping_amount,payment_status FROM orders WHERE order_number=:ref FOR UPDATE');$q->execute(['ref'=>$ref]);$o=$q->fetch(PDO::FETCH_ASSOC);if(!$o){$pdo->rollBack();reject('Order reference not found');}
 $expected=round((float)$o['amount']+(float)$o['shipping_amount'],2);if(abs($expected-round($amount,2))>0.009){$pdo->rollBack();reject('Amount mismatch');}
 $ev=$pdo->prepare('INSERT INTO payment_events(order_id,provider,provider_event_id,event_type,payload) VALUES(:id,\'payfast\',:event,:type,CAST(:payload AS jsonb)) ON CONFLICT(provider,provider_event_id) DO UPDATE SET event_type=EXCLUDED.event_type,payload=EXCLUDED.payload,received_at=NOW() WHERE payment_events.order_id=EXCLUDED.order_id');$ev->execute(['id'=>(int)$o['id'],'event'=>$txn,'type'=>$state,'payload'=>json_encode($data,JSON_UNESCAPED_SLASHES)]);if($ev->rowCount()===0){$pdo->rollBack();reject('Payment transaction already associated with another order');}
 if($state==='COMPLETE'&&$o['payment_status']!=='paid'){$up=$pdo->prepare('UPDATE orders SET payment_status=\'paid\',payment_reference=:txn,paid_at=NOW() WHERE id=:id AND payment_status<>\'paid\'');$up->execute(['txn'=>$txn,'id'=>(int)$o['id']]);}
 $pdo->commit();http_response_code(200);echo 'OK';
}catch(Throwable $e){if(isset($pdo)&&$pdo->inTransaction())$pdo->rollBack();error_log('PayFast ITN validation error: '.$e->getMessage());http_response_code(500);echo 'Temporary error';}
