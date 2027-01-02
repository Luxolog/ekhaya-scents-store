<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
function reply(int $s,array $d): never { http_response_code($s); echo json_encode($d,JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE); exit; }
function start_admin_session(): void {
 if(session_status()!==PHP_SESSION_ACTIVE){
  ini_set('session.use_strict_mode','1');
  session_name('ekhaya_admin_session');
  session_set_cookie_params(['secure'=>((!empty($_SERVER['HTTPS'])&&$_SERVER['HTTPS']!=='off')||($_SERVER['HTTP_X_FORWARDED_PROTO']??'')==='https'),'httponly'=>true,'samesite'=>'Strict','path'=>'/','lifetime'=>0]);
  session_start();
 }
}
try {
 start_admin_session();
 $method=$_SERVER['REQUEST_METHOD']??'GET';
 if($method==='GET'){
  if(empty($_SESSION['ekhaya_admin'])) reply(200,['ok'=>true,'authenticated'=>false]);
  if(empty($_SESSION['csrf'])) $_SESSION['csrf']=bin2hex(random_bytes(32));
  reply(200,['ok'=>true,'authenticated'=>true,'csrf'=>$_SESSION['csrf']]);
 }
 if($method!=='POST') reply(405,['ok'=>false,'error'=>'GET or POST required']);
 $in=json_decode(file_get_contents('php://input'),true); if(!is_array($in))$in=[];
 $action=(string)($in['action']??'');
 if($action==='login'){
  $email=strtolower(trim((string)($in['email']??'')));$password=(string)($in['password']??'');
  $expectedEmail=strtolower(trim((string)getenv('EKHAYA_ADMIN_EMAIL')));$expectedPassword=(string)getenv('EKHAYA_ADMIN_PASSWORD');
  if($expectedEmail===''||$expectedPassword==='') reply(503,['ok'=>false,'error'=>'Admin login is not configured. Set EKHAYA_ADMIN_EMAIL and EKHAYA_ADMIN_PASSWORD in Render.']);
  if(!hash_equals($expectedEmail,$email)||!hash_equals($expectedPassword,$password)) { usleep(350000); reply(401,['ok'=>false,'error'=>'Email or password incorrect.']); }
  session_regenerate_id(true);$_SESSION['ekhaya_admin']=true;$_SESSION['csrf']=bin2hex(random_bytes(32));
  reply(200,['ok'=>true,'authenticated'=>true,'csrf'=>$_SESSION['csrf']]);
 }
 if($action==='logout'){
  if(!empty($_SESSION['ekhaya_admin'])&&!hash_equals((string)($_SESSION['csrf']??''),(string)($_SERVER['HTTP_X_CSRF_TOKEN']??''))) reply(403,['ok'=>false,'error'=>'Security check failed.']);
  $_SESSION=[];if(ini_get('session.use_cookies')){$p=session_get_cookie_params();setcookie(session_name(),'',time()-42000,$p['path'],$p['domain']??'',(bool)$p['secure'],(bool)$p['httponly']);}session_destroy();reply(200,['ok'=>true,'authenticated'=>false]);
 }
 reply(400,['ok'=>false,'error'=>'Unknown action.']);
}catch(Throwable $e){error_log('Ekhaya admin auth: '.$e->getMessage());reply(500,['ok'=>false,'error'=>'Admin authentication unavailable.']);}
