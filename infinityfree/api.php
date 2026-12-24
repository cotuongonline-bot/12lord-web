<?php
// Lord12 backend tren InfinityFree: PHP/MySQL chi giu API, file tinh o
// GitHub Pages (khong dot tran 50.000 hits/ngay vao anh/JS).
// Client tinh POST {action,args} vao day, tra {ok,result} nhu action
// tren Muse. Tai khoan: dang ky bang ten tai khoan, moi IP ket noi
// (REMOTE_ADDR, khong tin IP may khach khai) chi dang ky 1 tai khoan
// vinh vien (chi luu bam SHA-256, khong xoa dong, khong ban tai khoan
// nao vi IP, dang nhap khong kiem IP). Chong spam/do mat khau bang
// proof-of-work 15 bit gan tung lan thu nhu ban test.
// CHUA PORT: event/forge/game (su kien, lo ren, tai san/thuong tran)
// va chi so PK server cua ban test. Chua upload len InfinityFree cho
// toi khi port xong + test staging, theo quy trinh 1 zip 1 lan.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '') {
  header('Access-Control-Allow-Origin: ' . $origin);
  header('Vary: Origin');
  header('Access-Control-Allow-Methods: POST, OPTIONS');
  header('Access-Control-Allow-Headers: Content-Type');
}
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') { http_response_code(204); exit; }
error_reporting(0);

function reply($result){ echo json_encode(['ok'=>true,'result'=>$result], JSON_UNESCAPED_UNICODE); exit; }
function replyErr($msg,$code=400){ http_response_code($code); echo json_encode(['ok'=>false,'err'=>$msg], JSON_UNESCAPED_UNICODE); exit; }

$cfgFile = __DIR__ . '/api_config.php';
if (!file_exists($cfgFile)) replyErr('chua_cau_hinh',503);
$cfg = include $cfgFile;
if (!is_array($cfg)) replyErr('chua_cau_hinh',503);
try {
  if (!empty($cfg['sqlite'])) $pdo = new PDO('sqlite:' . $cfg['sqlite']);
  else {
    if (empty($cfg['pass']) || $cfg['pass'] === 'DIEN_MAT_KHAU_DB_VAO_DAY') replyErr('chua_cau_hinh',503);
    $pdo = new PDO('mysql:host='.$cfg['host'].';dbname='.$cfg['db'].';charset=utf8mb4',
      $cfg['user'], $cfg['pass'], [PDO::ATTR_TIMEOUT=>5]);
  }
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Exception $e) { replyErr('db_loi',503); }

$long = !empty($cfg['sqlite']) ? 'TEXT' : 'LONGTEXT';
$pdo->exec("CREATE TABLE IF NOT EXISTS accounts(
  id VARCHAR(64) PRIMARY KEY, email VARCHAR(190) NOT NULL UNIQUE,
  username VARCHAR(190) UNIQUE, salt VARCHAR(64) NOT NULL,
  pass_hash VARCHAR(128) NOT NULL, recovery_hash VARCHAR(128),
  banned INT NOT NULL DEFAULT 0, created INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS signup_ips(
  ip_hash VARCHAR(64) PRIMARY KEY, account_id VARCHAR(64) NOT NULL, created INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS sessions(
  token_hash VARCHAR(64) PRIMARY KEY, account_id VARCHAR(64) NOT NULL,
  kind VARCHAR(16) NOT NULL, expires INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS saves(
  account_id VARCHAR(64) PRIMARY KEY, data $long NOT NULL, updated_at VARCHAR(40) NOT NULL)");
foreach (['event_state','forge_state','game_state'] as $t)
  $pdo->exec("CREATE TABLE IF NOT EXISTS $t(
    account_id VARCHAR(64) PRIMARY KEY, data $long NOT NULL, updated INT NOT NULL)");
$pdo->exec("CREATE TABLE IF NOT EXISTS game_kv(
  kind VARCHAR(40) NOT NULL, k VARCHAR(120) NOT NULL, data $long NOT NULL,
  PRIMARY KEY(kind,k))");
$pdo->exec("CREATE TABLE IF NOT EXISTS rate_hits(
  k VARCHAR(160) PRIMARY KEY, n INT NOT NULL, reset_at INT NOT NULL)");

$in = json_decode(file_get_contents('php://input'), true);
if (!is_array($in)) replyErr('json_sai');
$action = (string)($in['action'] ?? '');
$args = is_array($in['args'] ?? null) ? $in['args'] : [];
$now = time();

function sha($s){ return hash('sha256',$s); }
function randHex($n){ return bin2hex(random_bytes($n)); }
function hashPassword($pw,$saltHex){
  return bin2hex(hash_pbkdf2('sha256',$pw,hex2bin($saltHex),120000,32,true));
}
function cleanName($v){ return mb_substr(strtolower(trim((string)$v)),0,120); }
function weakPassword($p,$name){
  static $weak=['12345678','123456789','1234567890','password','password1','qwerty123',
    '11111111','00000000','87654321','matkhau1','matkhau123','lord1234','12341234',
    'abcd1234','1q2w3e4r','qwertyuiop','iloveyou','admin123'];
  $base = explode('@',$name)[0];
  return strlen($p)<8 || strlen($p)>128 || in_array(strtolower($p),$weak,true)
    || strtolower($p)===$base;
}
// Proof-of-work nhu ban test: challenge ky HMAC, dung 1 lan/5 phut.
function powSecret($pdo){
  $st=$pdo->prepare("SELECT data FROM game_kv WHERE kind='pow' AND k='secret'");
  $st->execute(); $row=$st->fetch(PDO::FETCH_ASSOC);
  if ($row && $row['data']) return $row['data'];
  $secret=randHex(32);
  try { $pdo->prepare("INSERT INTO game_kv(kind,k,data) VALUES('pow','secret',?)")->execute([$secret]); }
  catch (Exception $e) {
    $st->execute(); $row=$st->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row['data'];
  }
  return $secret;
}
function leadingZeroBits($hex){
  $bits=0;
  foreach (str_split($hex) as $ch){
    $v=hexdec($ch);
    if ($v===0){ $bits+=4; continue; }
    $bits += $v<2?3:($v<4?2:($v<8?1:0));
    break;
  }
  return $bits;
}
function powVerify($pdo,$purpose,$attempt,$pow){
  if (!is_array($pow)) return false;
  $challenge=(string)($pow['challenge']??''); $solution=(string)($pow['solution']??'');
  if (strlen($challenge)>180 || !preg_match('/^[0-9]{1,12}$/',$solution)) return false;
  $parts=explode('.',$challenge);
  if (count($parts)!==3) return false;
  [$expRaw,$nonce,$sig]=$parts; $exp=(int)$expRaw; $now=time();
  if ($nonce===''||$sig===''||$exp<$now||$exp>$now+600) return false;
  $want=hash_hmac('sha256',"$purpose|".sha($attempt)."|$exp|$nonce",powSecret($pdo));
  if (!hash_equals($want,$sig)) return false;
  if (leadingZeroBits(sha("$challenge:$solution"))<15) return false;
  $usedKey=substr(sha('pow-used:'.$challenge),0,40);
  try {
    $pdo->prepare("INSERT INTO game_kv(kind,k,data) VALUES('pow_used',?,?)")
      ->execute([$usedKey,json_encode(['exp'=>$exp])]);
  } catch (Exception $e) { return false; }
  return true;
}
function sessionReply($pdo,$acc,$extra=[]){
  $now=time(); $access=randHex(32); $refresh=randHex(32);
  $pdo->prepare("DELETE FROM sessions WHERE account_id=? AND expires<?")->execute([$acc['id'],$now]);
  $ins=$pdo->prepare("INSERT INTO sessions(token_hash,account_id,kind,expires) VALUES(?,?,?,?)");
  $ins->execute([sha($access),$acc['id'],'access',$now+24*3600]);
  $ins->execute([sha($refresh),$acc['id'],'refresh',$now+30*24*3600]);
  $name=$acc['username'] ?? $acc['email'];
  return ['status'=>200,'body'=>json_encode(array_merge([
    'access_token'=>$access,'refresh_token'=>$refresh,'expires_in'=>24*3600,
    'user'=>['id'=>$acc['id'],'email'=>$name,'username'=>$name]],$extra),JSON_UNESCAPED_UNICODE)];
}
function accountOf($pdo,$token){
  if (!preg_match('/^[0-9a-f]{64}$/',(string)$token)) return null;
  $st=$pdo->prepare("SELECT a.* FROM sessions s JOIN accounts a ON a.id=s.account_id
    WHERE s.token_hash=? AND s.kind='access' AND s.expires>=?");
  $st->execute([sha($token),time()]); $acc=$st->fetch(PDO::FETCH_ASSOC);
  if (!$acc || (int)$acc['banned']) return null;
  return $acc;
}
function newRecoveryCode(){
  $alpha='ABCDEFGHJKMNPQRSTUVWXYZ23456789'; $chars='';
  foreach (str_split(random_bytes(16)) as $b) $chars.=$alpha[ord($b)%strlen($alpha)];
  return implode('-',str_split($chars,4));
}
function cleanCode($v){ return substr(preg_replace('/[^A-Z0-9]/','',strtoupper((string)$v)),0,32); }
function recoveryHashOf($id,$code){ return sha("lord12-recovery:$id:".cleanCode($code)); }
function backendErr($status,$msg,$code=''){
  return ['status'=>$status,'body'=>json_encode(
    ['msg'=>$msg,'message'=>$msg,'error_code'=>$code],JSON_UNESCAPED_UNICODE)];
}
function backendOk($v,$status=200){
  return ['status'=>$status,'body'=>json_encode($v,JSON_UNESCAPED_UNICODE)];
}
function rateOk($pdo,$k,$cap){
  $now=time();
  $st=$pdo->prepare("SELECT n,reset_at FROM rate_hits WHERE k=?"); $st->execute([$k]);
  $row=$st->fetch(PDO::FETCH_ASSOC);
  if (!$row || $now>=(int)$row['reset_at']){
    $sql = $GLOBALS['__sqlite']
      ? "INSERT INTO rate_hits(k,n,reset_at) VALUES(?,1,?) ON CONFLICT(k) DO UPDATE SET n=1,reset_at=excluded.reset_at"
      : "INSERT INTO rate_hits(k,n,reset_at) VALUES(?,1,?) ON DUPLICATE KEY UPDATE n=1,reset_at=VALUES(reset_at)";
    $pdo->prepare($sql)->execute([$k,$now+60]); return true;
  }
  if ((int)$row['n']>=$cap) return false;
  $pdo->prepare("UPDATE rate_hits SET n=n+1 WHERE k=?")->execute([$k]);
  return true;
}
$GLOBALS['__sqlite']=!empty($cfg['sqlite']);

if ($action==='version') reply(['version'=>'24.12-githubpages']);

if ($action==='online'){
  $payload=json_decode((string)($args['payload']??''),true);
  if (!is_array($payload)) reply(['payload'=>json_encode(['ok'=>false,'err'=>'json_sai'])]);
  $acc=accountOf($pdo,(string)($payload['auth']??''));
  if (!$acc) reply(['payload'=>json_encode(['ok'=>false,'err'=>'chua_dang_nhap'])]);
  if (!rateOk($pdo,'online:'.$acc['id'],900))
    reply(['payload'=>json_encode(['ok'=>false,'err'=>'qua_nhanh'])]);
  require __DIR__ . '/online_core.php';
  $GLOBALS['__online_in']=$payload;
  try { $out=online_handle($pdo,$cfg,$payload); }
  catch (Exception $e) { $out=['ok'=>false,'err'=>$e->getMessage()]; }
  reply(['payload'=>json_encode($out,JSON_UNESCAPED_UNICODE)]);
}

if ($action==='event'||$action==='forge'||$action==='game'||$action==='sync'){
  // Chua port tu ban test: tra loi ro thay vi am tham lam sai tai san.
  $err=['ok'=>false,'err'=>'chua_port_php'];
  if ($action==='sync')
    reply(['payload'=>json_encode(['ok'=>false,'ev'=>$err,'fg'=>$err,'gm'=>$err])]);
  reply(['payload'=>json_encode($err)]);
}

if ($action!=='backend') replyErr('action_sai');

$path=(string)($args['path']??''); $method=strtoupper((string)($args['method']??'GET'));
$bodyText=(string)($args['body']??''); $token=(string)($args['token']??'');
if (strlen($bodyText)>1500000) reply(backendErr(413,'Dữ liệu gửi lên quá lớn.'));
$body=json_decode($bodyText,true); if (!is_array($body)) $body=[];
$p=explode('?',$path)[0];

if ($p==='/auth/v1/pow' && $method==='POST'){
  $purpose=(string)($body['purpose']??''); $attemptHash=(string)($body['attemptHash']??'');
  if (!in_array($purpose,['signup','login','recover'],true)
      || !preg_match('/^[0-9a-f]{64}$/',$attemptHash))
    reply(backendErr(400,'Thao tác chưa qua kiểm tra chống spam, thử lại.','pow_required'));
  $exp=$now+300; $nonce=randHex(16);
  $sig=hash_hmac('sha256',"$purpose|$attemptHash|$exp|$nonce",powSecret($pdo));
  reply(backendOk(['challenge'=>"$exp.$nonce.$sig",'bits'=>15,'expires'=>$exp]));
}

if ($p==='/auth/v1/signup' && $method==='POST'){
  $username=cleanName($body['username']??($body['email']??''));
  $password=(string)($body['password']??'');
  $reserved=['admin','administrator','system','support','moderator','mod','gm',
    'lord12','lord12online','muse','root','server'];
  if (!preg_match('/^[a-z][a-z0-9_]{3,19}$/',$username) || in_array($username,$reserved,true))
    reply(backendErr(400,'Tài khoản 4–20 ký tự, bắt đầu bằng chữ, chỉ gồm chữ thường không dấu, số và dấu gạch dưới.'));
  if (weakPassword($password,$username))
    reply(backendErr(400,'Mật khẩu tối thiểu 8 ký tự và không dùng mật khẩu quá dễ đoán.','weak_password'));
  // Khoa cung theo IP ket noi that, bo qua IP may khach khai (gia duoc).
  $ip=(string)($_SERVER['REMOTE_ADDR']??'');
  if ($ip==='' || filter_var($ip,FILTER_VALIDATE_IP)===false)
    reply(backendErr(400,'Không xác định được địa chỉ IP, kiểm tra mạng rồi thử lại.','ip_unknown'));
  if (str_starts_with($ip,'::ffff:')) $ip=substr($ip,7);
  if (!powVerify($pdo,'signup',"signup|$username|$password",$body['pow']??null))
    reply(backendErr(400,'Thao tác chưa qua kiểm tra chống spam, thử lại.','pow_required'));
  $ipHash=sha('lord12-signup-ip:'.$ip);
  $pdo->beginTransaction();
  try {
    $st=$pdo->prepare("SELECT id FROM accounts WHERE username=? OR email=?");
    $st->execute([$username,$username]);
    if ($st->fetch()){ $pdo->rollBack(); reply(backendErr(400,'User already registered','user_already_exists')); }
    $st=$pdo->prepare("SELECT account_id FROM signup_ips WHERE ip_hash=?");
    $st->execute([$ipHash]);
    if ($st->fetch()){ $pdo->rollBack();
      reply(backendErr(400,'Địa chỉ IP này đã đăng ký 1 tài khoản rồi. Mỗi IP chỉ đăng ký được 1 tài khoản.','ip_already_registered')); }
    $salt=randHex(16);
    $id=sprintf('%s-%s-4%s-%s-%s',randHex(4),randHex(2),substr(randHex(2),1),
      dechex(8+random_int(0,3)).substr(randHex(2),1),randHex(6));
    $recovery=newRecoveryCode();
    $acc=['id'=>$id,'email'=>$username,'username'=>$username];
    $pdo->prepare("INSERT INTO accounts(id,email,username,salt,pass_hash,recovery_hash,banned,created)
      VALUES(?,?,?,?,?,?,0,?)")
      ->execute([$id,$username,$username,$salt,hashPassword($password,$salt),
        recoveryHashOf($id,$recovery),$now]);
    $pdo->prepare("INSERT INTO signup_ips(ip_hash,account_id,created) VALUES(?,?,?)")
      ->execute([$ipHash,$id,$now]);
    $pdo->commit();
  } catch (Exception $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    reply(backendErr(400,'User already registered','user_already_exists'));
  }
  reply(sessionReply($pdo,$acc,['recovery_code'=>$recovery]));
}

if ($p==='/auth/v1/token' && $method==='POST'){
  if (str_contains($path,'grant_type=refresh_token')){
    $rt=(string)($body['refresh_token']??'');
    if (!preg_match('/^[0-9a-f]{64}$/',$rt))
      reply(backendErr(400,'Phiên đăng nhập đã hết hạn, đăng nhập lại.'));
    $st=$pdo->prepare("SELECT * FROM sessions WHERE token_hash=?");
    $st->execute([sha($rt)]); $sess=$st->fetch(PDO::FETCH_ASSOC);
    if (!$sess || $sess['kind']!=='refresh' || (int)$sess['expires']<$now)
      reply(backendErr(400,'Phiên đăng nhập đã hết hạn, đăng nhập lại.'));
    $st=$pdo->prepare("SELECT * FROM accounts WHERE id=?");
    $st->execute([$sess['account_id']]); $acc=$st->fetch(PDO::FETCH_ASSOC);
    if (!$acc || (int)$acc['banned'])
      reply(backendErr(400,'Phiên đăng nhập đã hết hạn, đăng nhập lại.'));
    $pdo->prepare("UPDATE sessions SET expires=? WHERE token_hash=?")
      ->execute([min((int)$sess['expires'],$now+60),$sess['token_hash']]);
    reply(sessionReply($pdo,$acc));
  }
  $name=cleanName($body['username']??($body['email']??''));
  $password=(string)($body['password']??'');
  if ($name==='' || strlen($password)>128)
    reply(backendErr(400,'Invalid login credentials','invalid_credentials'));
  if (!powVerify($pdo,'login',"login|$name|$password",$body['pow']??null))
    reply(backendErr(400,'Thao tác chưa qua kiểm tra chống spam, thử lại.','pow_required'));
  $st=$pdo->prepare("SELECT * FROM accounts WHERE username=? OR email=?");
  $st->execute([$name,$name]); $acc=$st->fetch(PDO::FETCH_ASSOC);
  $got=hashPassword($password,$acc['salt']??str_repeat('00',16));
  if (!$acc || !hash_equals($acc['pass_hash'],$got)){
    usleep(350000);
    reply(backendErr(400,'Invalid login credentials','invalid_credentials'));
  }
  if ((int)$acc['banned']) reply(backendErr(403,'Tài khoản đã bị khóa.','account_banned'));
  reply(sessionReply($pdo,$acc));
}

if ($p==='/auth/v1/logout' && $method==='POST'){
  $acc=accountOf($pdo,$token);
  if ($acc){
    $pdo->prepare("DELETE FROM sessions WHERE token_hash=?")->execute([sha($token)]);
    $rt=(string)($body['refresh_token']??'');
    if (preg_match('/^[0-9a-f]{64}$/',$rt))
      $pdo->prepare("DELETE FROM sessions WHERE token_hash=? AND account_id=?")
        ->execute([sha($rt),$acc['id']]);
  }
  reply(backendOk(new stdClass()));
}

if ($p==='/auth/v1/recover-reset' && $method==='POST'){
  $name=cleanName($body['username']??($body['email']??''));
  $code=cleanCode($body['code']??''); $password=(string)($body['password']??'');
  if (weakPassword($password,$name))
    reply(backendErr(400,'Mật khẩu mới tối thiểu 8 ký tự và không dùng mật khẩu quá dễ đoán.','weak_password'));
  if (!powVerify($pdo,'recover',"recover|$name|$code|$password",$body['pow']??null))
    reply(backendErr(400,'Thao tác chưa qua kiểm tra chống spam, thử lại.','pow_required'));
  $st=$pdo->prepare("SELECT * FROM accounts WHERE username=? OR email=?");
  $st->execute([$name,$name]); $acc=$st->fetch(PDO::FETCH_ASSOC);
  if (!$acc || (int)$acc['banned'] || !$acc['recovery_hash'] || strlen($code)!==16
      || !hash_equals($acc['recovery_hash'],recoveryHashOf($acc['id'],$code))){
    usleep(350000);
    reply(backendErr(400,'Tài khoản hoặc mã khôi phục chưa đúng.'));
  }
  $salt=randHex(16); $recovery=newRecoveryCode();
  $pdo->beginTransaction();
  $pdo->prepare("UPDATE accounts SET salt=?,pass_hash=?,recovery_hash=? WHERE id=?")
    ->execute([$salt,hashPassword($password,$salt),recoveryHashOf($acc['id'],$recovery),$acc['id']]);
  $pdo->prepare("DELETE FROM sessions WHERE account_id=?")->execute([$acc['id']]);
  $pdo->commit();
  reply(backendOk(['recovery_code'=>$recovery]));
}
if ($p==='/auth/v1/recover')
  reply(backendErr(400,'Bấm Quên mật khẩu rồi nhập mã khôi phục đã lưu lúc đăng ký để đặt lại mật khẩu.'));

if ($p==='/auth/v1/recovery-code' && $method==='POST'){
  $acc=accountOf($pdo,$token);
  if (!$acc) reply(backendErr(401,'Chưa đăng nhập.'));
  $got=hashPassword(substr((string)($body['password']??''),0,128),$acc['salt']);
  if (!hash_equals($acc['pass_hash'],$got)){ usleep(400000);
    reply(backendErr(400,'Mật khẩu hiện tại chưa đúng.')); }
  $code=newRecoveryCode();
  $pdo->prepare("UPDATE accounts SET recovery_hash=? WHERE id=?")
    ->execute([recoveryHashOf($acc['id'],$code),$acc['id']]);
  reply(backendOk(['recovery_code'=>$code]));
}
if ($p==='/auth/v1/change-password' && $method==='POST'){
  $acc=accountOf($pdo,$token);
  if (!$acc) reply(backendErr(401,'Chưa đăng nhập.'));
  $password=(string)($body['password']??'');
  if (weakPassword($password,$acc['username']??$acc['email']))
    reply(backendErr(400,'Mật khẩu mới tối thiểu 8 ký tự và không dùng mật khẩu quá dễ đoán.','weak_password'));
  $got=hashPassword(substr((string)($body['current']??''),0,128),$acc['salt']);
  if (!hash_equals($acc['pass_hash'],$got)){ usleep(400000);
    reply(backendErr(400,'Mật khẩu hiện tại chưa đúng.')); }
  $salt=randHex(16);
  $pdo->beginTransaction();
  $pdo->prepare("UPDATE accounts SET salt=?,pass_hash=? WHERE id=?")
    ->execute([$salt,hashPassword($password,$salt),$acc['id']]);
  $pdo->prepare("DELETE FROM sessions WHERE account_id=?")->execute([$acc['id']]);
  $pdo->commit();
  reply(sessionReply($pdo,$acc));
}

if ($p==='/rest/v1/saves'){
  $acc=accountOf($pdo,$token);
  if (!$acc) reply(backendErr(401,'Chưa đăng nhập.'));
  $st=$pdo->prepare("SELECT data,updated_at FROM saves WHERE account_id=?");
  $st->execute([$acc['id']]); $row=$st->fetch(PDO::FETCH_ASSOC);
  if ($method==='GET'){
    if (!$row) reply(backendOk([]));
    reply(backendOk([['data'=>json_decode($row['data'],true),'updated_at'=>$row['updated_at']]]));
  }
  if ($method==='POST'){
    if (!rateOk($pdo,'save:'.$acc['id'],90))
      reply(backendErr(429,'Thao tác quá nhanh, chờ một lát rồi thử lại.','rate_limited'));
    $data=$body['data']??null;
    if (!is_array($data) || ($data['schema']??null)!==2)
      reply(backendErr(400,'Dữ liệu game không đúng định dạng.'));
    // Cong luu: may khach chi gui vi tri + du lieu game thu hai, tai san
    // lay tu ban server giu. Tao nhan vat qua action game (chua port).
    $old=$row?json_decode($row['data'],true):null;
    $merged=is_array($old)?$old:[]; $merged['schema']=2;
    foreach (['hv','art2'] as $k){
      if (!array_key_exists($k,$data)) continue;
      if (strlen(json_encode($data[$k]))<=262144) $merged[$k]=$data[$k];
    }
    $od=$old['sq12']??null;
    if (is_array($od) && trim((string)($od['name']??''))!==''){
      $cd=$data['sq12']??null;
      if (is_array($cd)){
        if (in_array($cd['gender']??'',['m','f'],true)) $od['gender']=$cd['gender'];
        if (is_int($cd['elem']??null) && $cd['elem']>=0 && $cd['elem']<=3) $od['elem']=$cd['elem'];
        if (is_numeric($cd['wx']??null)) $od['wx']=max(0,min(6000,(float)$cd['wx']));
        if (is_numeric($cd['wy']??null)) $od['wy']=max(0,min(2000,(float)$cd['wy']));
      }
      $merged['sq12']=$od;
    } elseif (isset($old['sq12'])) $merged['sq12']=$old['sq12'];
    $json=json_encode($merged,JSON_UNESCAPED_UNICODE);
    $upd=gmdate('Y-m-d\TH:i:s.000\Z');
    if ($row) $pdo->prepare("UPDATE saves SET data=?,updated_at=? WHERE account_id=?")
      ->execute([$json,$upd,$acc['id']]);
    else $pdo->prepare("INSERT INTO saves(account_id,data,updated_at) VALUES(?,?,?)")
      ->execute([$acc['id'],$json,$upd]);
    reply(backendOk([]));
  }
}
if ($p==='/rest/v1/hv_names'){
  $acc=accountOf($pdo,$token);
  if (!$acc) reply(backendErr(401,'Chưa đăng nhập.'));
  if ($method==='GET'){
    $st=$pdo->prepare("SELECT k,data FROM game_kv WHERE kind='hv_name'"); $st->execute();
    $out=[]; foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r)
      $out[]=['key'=>$r['k'],'name'=>$r['data']];
    reply(backendOk($out));
  }
  reply(backendErr(403,'Bản test không sửa tên chung này.'));
}
if (str_starts_with($p,'/rest/v1/'))
  reply($method==='GET'?backendOk([]):backendErr(403,'Bản test không sửa dữ liệu chung này.'));
reply(backendErr(404,'Không có đường này trên server.'));
