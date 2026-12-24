<?php
// Presence + PK ban co, port tu web_staging/site/online.php (luat jar).
// Chi api.php goi ham nay sau khi da kiem phien dang nhap.
// CHUA DONG BO BAN TEST: chi so PK con lay tu ping cua may khach nhu
// staging cu, chua port characterOf/Ho Ve/Kich an cua ban test.
function failOnline($m,$c=400){ throw new Exception($m); }
function online_handle($pdo,$cfg,$in){
$now=time(); $ip=$_SERVER['REMOTE_ADDR']??'';
$autoInc = !empty($cfg['sqlite']) ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'INT AUTO_INCREMENT PRIMARY KEY';
$pdo->exec("CREATE TABLE IF NOT EXISTS onl_presence(
  token VARCHAR(64) PRIMARY KEY, name VARCHAR(60), map VARCHAR(40),
  x DOUBLE, y DOUBLE, face INT, level INT, atk INT, def INT, maxhp INT,
  updated INT, ip VARCHAR(45), appearance TEXT, skills TEXT, elem INT)");
$pdo->exec("CREATE TABLE IF NOT EXISTS onl_challenges(
  id $autoInc, a_token VARCHAR(64), b_token VARCHAR(64),
  a_name VARCHAR(60), b_name VARCHAR(60), status VARCHAR(12),
  board TEXT, turn VARCHAR(64), a_hp INT, b_hp INT, a_max INT, b_max INT,
  a_mp INT, b_mp INT, a_rage INT, b_rage INT,
  a_atk INT, b_atk INT, a_def INT, b_def INT,
  log TEXT, winner VARCHAR(64), created INT, updated INT,
  a_level INT,b_level INT,a_app TEXT,b_app TEXT,a_skills TEXT,b_skills TEXT,
  a_shield INT,b_shield INT,a_buff INT,b_buff INT,seq INT,last_action TEXT,
  left_turns INT,a_elem INT,b_elem INT,a_buffm DOUBLE,b_buffm DOUBLE,
  a_dot INT,b_dot INT,a_dotn INT,b_dotn INT,a_weak DOUBLE,b_weak DOUBLE,
  a_weakn INT,b_weakn INT)");
$in = $GLOBALS['__online_in'];
$act = preg_replace('/[^a-z_]/','', (string)($in['act'] ?? ''));
$token = preg_replace('/[^A-Za-z0-9_-]/','', (string)($in['token'] ?? ''));
if (strlen($token) < 8 || strlen($token) > 64) failOnline('token_sai');
$now = time();
$ip = $_SERVER['REMOTE_ADDR'] ?? '';

function cleanName($s){ $s = trim(preg_replace('/\s+/u',' ', (string)$s)); return mb_substr($s,0,40); }
function clampI($v,$lo,$hi){ return max($lo, min($hi, (int)$v)); }

// ---------- Ban co doi ngoc (luat jar) ----------
// 0 kiem,1 tim,2 mana,3 no,4 nuoc,5 sao,6 vang,8 kiem lua (khop chess0..8 cua game)
function gemNew(){
  $r = mt_rand(1,1000);
  if ($r<=15) return 8;    // kiem lua 1.5%
  if ($r<=115) return 0;   // kiem 10%
  if ($r<=225) return 2;   // mana 11%
  if ($r<=345) return 3;   // no 12%
  if ($r<=480) return 1;   // tim 13.5%
  if ($r<=630) return 6;   // vang 15%
  if ($r<=800) return 4;   // nuoc 17%
  return 5;                // sao 20%
}
function kt($t){ return $t===8?0:$t; }
function runsOf($g){ // ban 8 cot x 12 hang nhu tran danh quai goc
  $runs=[];
  for($y=0;$y<12;$y++){ $x=0; while($x<8){ $t=kt($g[$y*8+$x]); $x2=$x+1;
    while($x2<8 && kt($g[$y*8+$x2])===$t) $x2++;
    if($x2-$x>=3){ $c=[]; for($i=$x;$i<$x2;$i++)$c[]=$y*8+$i; $runs[]=$c; } $x=$x2; } }
  for($x=0;$x<8;$x++){ $y=0; while($y<12){ $t=kt($g[$y*8+$x]); $y2=$y+1;
    while($y2<12 && kt($g[$y2*8+$x])===$t) $y2++;
    if($y2-$y>=3){ $c=[]; for($i=$y;$i<$y2;$i++)$c[]=$i*8+$x; $runs[]=$c; } $y=$y2; } }
  return $runs;
}
function hasMove($g){
  for($a=0;$a<96;$a++){ foreach([1,8] as $d){ $b=$a+$d;
    if($b>95||($d===1&&$a%8===7)) continue;
    $t=$g[$a];$g[$a]=$g[$b];$g[$b]=$t; $ok=!!runsOf($g); $t=$g[$a];$g[$a]=$g[$b];$g[$b]=$t;
    if($ok) return true; } }
  return false;
}
function newBoard(){
  do { $g=[];
    for($i=0;$i<96;$i++){ do{ $t=gemNew(); }while(
      ($i%8>1 && kt($g[$i-1])===kt($t) && kt($g[$i-2])===kt($t)) ||
      ($i>=16 && kt($g[$i-8])===kt($t) && kt($g[$i-16])===kt($t)) );
      $g[]=$t; }
  } while (!hasMove($g));
  return $g;
}
function resolveBoard(&$g){
  $tot=['sword'=>0,'flame'=>0,'heart'=>0,'mana'=>0,'rage'=>0,'maxrun'=>0,'chains'=>0,'extra'=>0];
  while(true){
    $runs = runsOf($g); if(!$runs) break;
    $tot['chains']++; $cells=[];
    foreach($runs as $r){ $tot['maxrun']=max($tot['maxrun'],count($r));
      if(count($r)>=4) $tot['extra']+=count($r)>=5?2:1;
      foreach($r as $c) $cells[$c]=true; }
    foreach(array_keys($cells) as $c){
      $t=$g[$c];
      if($t===0)$tot['sword']++; elseif($t===8){$tot['sword']++;$tot['flame']++;}
      elseif($t===1)$tot['heart']++; elseif($t===2)$tot['mana']++;
      elseif($t===3)$tot['rage']++;
      $g[$c]=-1;
    }
    for($x=0;$x<8;$x++){ $col=[];
      for($y=11;$y>=0;$y--) if($g[$y*8+$x]>=0) $col[]=$g[$y*8+$x];
      while(count($col)<12) $col[]=gemNew();
      for($y=11,$i=0;$y>=0;$y--,$i++) $g[$y*8+$x]=$col[$i];
    }
  }
  if (!hasMove($g)) $g = newBoard();
  return $tot;
}

// ---------- Presence ----------
if ($act === 'ping') {
  $name = cleanName($in['name'] ?? ''); if ($name==='') failOnline('thieu_ten');
  $map = preg_replace('/[^A-Za-z0-9_-]/','', (string)($in['map'] ?? 'hoalu'));
  $x = max(0,min(6000,(float)($in['x'] ?? 0))); $y = max(0,min(2000,(float)($in['y'] ?? 0)));
  $face = (($in['face'] ?? 1) < 0) ? -1 : 1;
  $level = clampI($in['level'] ?? 1,1,250);
  $atk = clampI($in['atk'] ?? (10+$level*2),1,5000);
  $def = clampI($in['def'] ?? (5+$level),0,3000);
  $maxhp = clampI($in['maxhp'] ?? (100+$level*20),50,100000);
  $ap = is_array($in['appearance'] ?? null) ? $in['appearance'] : [];
  $eqIn = is_array($ap['eq'] ?? null) ? $ap['eq'] : [];
  $eq = [];
  foreach (['cloth','hat','weapon','wing'] as $k) {
    $v = preg_replace('/[^A-Za-z0-9_-]/','', (string)($eqIn[$k] ?? ''));
    if ($v !== '') $eq[$k] = substr($v,0,40);
  }
  $appearance = json_encode(['gender'=>($ap['gender'] ?? 'm')==='f'?'f':'m','eq'=>$eq]);
  $skillsIn = is_array($in['skills'] ?? null) ? array_slice($in['skills'],0,12) : [];
  $skills = [];
  foreach ($skillsIn as $sk) {
    if (!is_array($sk)) continue;
    $f=function($k,$lo,$hi)use($sk){return max($lo,min($hi,(float)($sk[$k]??0)));};
    $pair=function($k)use($sk){$v=is_array($sk[$k]??null)?$sk[$k]:[];return [(float)($v[0]??0),(float)($v[1]??0)];};
    $bd=is_array($sk['bd']??null)?$sk['bd']:[];
    $skills[] = ['id'=>substr(preg_replace('/[^A-Za-z0-9_-]/','',(string)($sk['id']??'')),0,40),
      'n'=>cleanName($sk['n']??'Tuyệt chiêu'),'cost'=>clampI($sk['cost']??30,5,100),
      'fx'=>substr(preg_replace('/[^a-z_]/','',(string)($sk['fx']??'')),0,24),
      'lv'=>clampI($sk['lv']??1,1,10),'d'=>mb_substr((string)($sk['d']??''),0,200),
      'p'=>$f('p',0,300),'t'=>clampI($sk['t']??1,1,3),'heal'=>$f('heal',0,1),'drain'=>$f('drain',0,1),
      'dot'=>$pair('dot'),'stun'=>$f('stun',0,1),'sh'=>$f('sh',0,1),'buff'=>$pair('buff'),
      'weak'=>$pair('weak'),'ex'=>clampI($sk['ex']??0,0,3),'mp'=>clampI($sk['mp']??0,0,100),
      'rage'=>clampI($sk['rage']??0,0,100),'fl'=>clampI($sk['fl']??0,0,8),'sw'=>clampI($sk['sw']??0,0,8),
      'hr'=>clampI($sk['hr']??0,0,12),'yy'=>clampI($sk['yy']??0,0,12),'pc'=>clampI($sk['pc']??0,0,12),
      'bd'=>['m'=>clampI($bd['m']??0,0,6),'cr'=>clampI($bd['cr']??0,0,6),'bs'=>clampI($bd['bs']??0,0,24),
             'ln'=>clampI($bd['ln']??0,0,6),'sf'=>clampI($bd['sf']??0,0,1)]];
  }
  $skillsJson = json_encode($skills, JSON_UNESCAPED_UNICODE);
  $elem = clampI($in['elem'] ?? 0,0,3);
  $st = $pdo->prepare("SELECT updated FROM onl_presence WHERE token=?");
  $st->execute([$token]); $old = $st->fetch(PDO::FETCH_ASSOC);
  if (!$old || $now - (int)$old['updated'] >= 3) {
    $sql = !empty($cfg['sqlite'])
      ? "INSERT INTO onl_presence(token,name,map,x,y,face,level,atk,def,maxhp,updated,ip,appearance,skills,elem) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON CONFLICT(token) DO UPDATE SET name=excluded.name,map=excluded.map,x=excluded.x,y=excluded.y,face=excluded.face,level=excluded.level,atk=excluded.atk,def=excluded.def,maxhp=excluded.maxhp,updated=excluded.updated,ip=excluded.ip,appearance=excluded.appearance,skills=excluded.skills,elem=excluded.elem"
      : "INSERT INTO onl_presence(token,name,map,x,y,face,level,atk,def,maxhp,updated,ip,appearance,skills,elem) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE name=VALUES(name),map=VALUES(map),x=VALUES(x),y=VALUES(y),face=VALUES(face),level=VALUES(level),atk=VALUES(atk),def=VALUES(def),maxhp=VALUES(maxhp),updated=VALUES(updated),ip=VALUES(ip),appearance=VALUES(appearance),skills=VALUES(skills),elem=VALUES(elem)";
    $pdo->prepare($sql)->execute([$token,$name,$map,$x,$y,$face,$level,$atk,$def,$maxhp,$now,$ip,$appearance,$skillsJson,$elem]);
  }
  $pdo->prepare("DELETE FROM onl_presence WHERE updated < ?")->execute([$now-30]);
  $pdo->prepare("DELETE FROM onl_challenges WHERE status='wait' AND created < ?")->execute([$now-60]);
  $st = $pdo->prepare("SELECT token,name,x,y,face,level,appearance FROM onl_presence WHERE map=? AND token<>? AND updated>=? LIMIT 40");
  $st->execute([$map,$token,$now-20]); $others = $st->fetchAll(PDO::FETCH_ASSOC);
  $st = $pdo->prepare("SELECT id,a_name FROM onl_challenges WHERE b_token=? AND status='wait' ORDER BY id DESC LIMIT 3");
  $st->execute([$token]); $invites = $st->fetchAll(PDO::FETCH_ASSOC);
  $st = $pdo->prepare("SELECT id,status,b_name,a_name FROM onl_challenges WHERE (a_token=? OR b_token=?) AND status IN('wait','play') ORDER BY id DESC LIMIT 1");
  $st->execute([$token,$token]); $mine = $st->fetch(PDO::FETCH_ASSOC) ?: null;
  return (['ok'=>true,'others'=>$others,'invites'=>$invites,'mine'=>$mine]);
}

// ---------- Thach dau ----------
if ($act === 'challenge') {
  $to = preg_replace('/[^A-Za-z0-9_-]/','', (string)($in['to'] ?? ''));
  if ($to==='' || $to===$token) failOnline('doi_thu_sai');
  $st=$pdo->prepare("SELECT * FROM onl_presence WHERE token IN(?,?) AND updated>=?");
  $st->execute([$token,$to,$now-20]); $rows=$st->fetchAll(PDO::FETCH_ASSOC);
  if (count($rows)<2) failOnline('doi_thu_offline');
  $me=null;$foe=null; foreach($rows as $r){ if($r['token']===$token)$me=$r; else $foe=$r; }
  $st=$pdo->prepare("SELECT id FROM onl_challenges WHERE status IN('wait','play') AND (a_token IN(?,?) OR b_token IN(?,?)) LIMIT 1");
  $st->execute([$token,$to,$token,$to]); if($st->fetch()) failOnline('dang_co_tran');
  $pdo->prepare("INSERT INTO onl_challenges(a_token,b_token,a_name,b_name,status,board,turn,a_hp,b_hp,a_max,b_max,a_mp,b_mp,a_rage,b_rage,a_atk,b_atk,a_def,b_def,log,winner,created,updated,a_level,b_level,a_app,b_app,a_skills,b_skills,seq,last_action,left_turns,a_elem,b_elem)
    VALUES(?,?,?,?,'wait',?,?,?,?,?,?,0,0,0,0,?,?,?,?,?,'',?,?,?,?,?,?,?,?,0,NULL,1,?,?)")
    ->execute([$token,$to,$me['name'],$foe['name'],json_encode(newBoard()),$token,
      $me['maxhp'],$foe['maxhp'],$me['maxhp'],$foe['maxhp'],
      $me['atk'],$foe['atk'],$me['def'],$foe['def'],'[]',$now,$now,
      (int)$me['level'],(int)$foe['level'],$me['appearance']??'{}',$foe['appearance']??'{}',$me['skills']??'[]',$foe['skills']??'[]',
      (int)($me['elem']??0),(int)($foe['elem']??0)]);
  return (['ok'=>true,'id'=>(int)$pdo->lastInsertId()]);
}

function getChallenge($pdo,$id){ $st=$pdo->prepare("SELECT * FROM onl_challenges WHERE id=?"); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC); }
function pubState($c,$token){
  $isA = $c['a_token']===$token;
  return ['ok'=>true,'id'=>(int)$c['id'],'status'=>$c['status'],
    'me'=>$isA?$c['a_name']:$c['b_name'],'foe'=>$isA?$c['b_name']:$c['a_name'],
    'board'=>json_decode($c['board'],true),'myTurn'=>$c['turn']===$token,
    'myHp'=>(int)($isA?$c['a_hp']:$c['b_hp']),'myMax'=>(int)($isA?$c['a_max']:$c['b_max']),
    'foeHp'=>(int)($isA?$c['b_hp']:$c['a_hp']),'foeMax'=>(int)($isA?$c['b_max']:$c['a_max']),
    'myMp'=>(int)($isA?$c['a_mp']:$c['b_mp']),'myRage'=>(int)($isA?$c['a_rage']:$c['b_rage']),
    'foeMp'=>(int)($isA?$c['b_mp']:$c['a_mp']),'foeRage'=>(int)($isA?$c['b_rage']:$c['a_rage']),
    'myLevel'=>(int)($isA?($c['a_level']??1):($c['b_level']??1)),
    'foeLevel'=>(int)($isA?($c['b_level']??1):($c['a_level']??1)),
    'myApp'=>json_decode(($isA?($c['a_app']??'{}'):($c['b_app']??'{}'))?:'{}',true),
    'foeApp'=>json_decode(($isA?($c['b_app']??'{}'):($c['a_app']??'{}'))?:'{}',true),
    'mySkills'=>json_decode(($isA?($c['a_skills']??'[]'):($c['b_skills']??'[]'))?:'[]',true),
    'myShield'=>(int)($isA?($c['a_shield']??0):($c['b_shield']??0)),
    'foeShield'=>(int)($isA?($c['b_shield']??0):($c['a_shield']??0)),
    'myElem'=>(int)($isA?($c['a_elem']??0):($c['b_elem']??0)),
    'foeElem'=>(int)($isA?($c['b_elem']??0):($c['a_elem']??0)),
    'myAtk'=>(int)($isA?$c['a_atk']:$c['b_atk']),'foeAtk'=>(int)($isA?$c['b_atk']:$c['a_atk']),
    'seq'=>(int)($c['seq']??0),'myLeft'=>(int)($c['left_turns']??1),
    'lastAction'=>($la=json_decode($c['last_action']??'null',true)) ? array_merge($la,['byMe'=>($la['by']??'')===($isA?'a':'b')]) : null,
    'log'=>json_decode($c['log']?:'[]',true),
    'winner'=>$c['winner']===''?null:($c['winner']===$token?'me':'foe'),
    'updated'=>(int)$c['updated']];
}

// ---------- Hieu ung tuyet chieu dung mo ta (nhu danh quai, PK khong khac he) ----------
function hurtFoe(&$c,$isA,$dmg){ // khien hap thu truoc, tra sat thuong thuc vao mau
  if($dmg<=0) return 0;
  $shKey=$isA?'b_shield':'a_shield'; $sh=(int)($c[$shKey]??0);
  if($sh>0){$abs=min($sh,$dmg);$c[$shKey]=$sh-$abs;$dmg-=$abs;}
  if($isA)$c['b_hp']=max(0,(int)$c['b_hp']-$dmg); else $c['a_hp']=max(0,(int)$c['a_hp']-$dmg);
  return $dmg;
}
function healSelf(&$c,$isA,$n){
  $max=(int)($isA?$c['a_max']:$c['b_max']); $hp=(int)($isA?$c['a_hp']:$c['b_hp']);
  $h=max(0,min($max-$hp,(int)round($n)));
  if($isA)$c['a_hp']=$hp+$h; else $c['b_hp']=$hp+$h;
  return $h;
}
function gainRes(&$c,$isA,$mp,$rage){
  if($isA){$c['a_mp']=min(100,(int)$c['a_mp']+$mp);$c['a_rage']=min(100,(int)$c['a_rage']+$rage);}
  else{$c['b_mp']=min(100,(int)$c['b_mp']+$mp);$c['b_rage']=min(100,(int)$c['b_rage']+$rage);}
}
function boardTotalsApply(&$c,$isA,$res,&$log,$who){ // ngoc vo/day chuyen tinh hieu ung cho nguoi di
  $atk=(int)($isA?$c['a_atk']:$c['b_atk']); $def=(int)($isA?$c['b_def']:$c['a_def']);
  if((int)($isA?($c['a_buff']??0):($c['b_buff']??0))>0) $atk=(int)round($atk*(float)($isA?($c['a_buffm']??1.25):($c['b_buffm']??1.25)));
  $dmg=0;
  if($res['sword']>0){
    $dmg=max(1,(int)round($atk*($res['sword']+2*$res['flame'])/3)-$def);
    $wk=(int)($isA?($c['a_weakn']??0):($c['b_weakn']??0));
    if($wk>0)$dmg=max(1,(int)round($dmg*(1-(float)($isA?($c['a_weak']??0):($c['b_weak']??0)))));
    $rage=(int)($isA?$c['a_rage']:$c['b_rage']);
    if($rage>=100){$dmg*=2;if($isA)$c['a_rage']=0;else $c['b_rage']=0;}
    $dmg=hurtFoe($c,$isA,$dmg);
    if($dmg>0)$log[]=$who.' gây '.$dmg.' sát thương';
  }
  $heal=(int)round(($isA?$c['a_max']:$c['b_max'])/25)*$res['heart'];
  if($heal>0){$h=healSelf($c,$isA,$heal);if($h>0)$log[]=$who.' hồi '.$h.' máu';}
  gainRes($c,$isA,$res['mana']*8,$res['rage']*10);
  return (int)($res['extra']??0);
}
function collapseBoard(&$g){
  for($x=0;$x<8;$x++){$col=[];
    for($y=11;$y>=0;$y--)if($g[$y*8+$x]>=0)$col[]=$g[$y*8+$x];
    while(count($col)<12)$col[]=gemNew();
    for($y=11,$i=0;$y>=0;$y--,$i++)$g[$y*8+$x]=$col[$i];}
}
function finishAction(&$c,$isA,$extra,&$log){ // tra [turnToken,left,status,winner]
  $who=$isA?$c['a_name']:$c['b_name']; $foeName=$isA?$c['b_name']:$c['a_name'];
  $foeHp=$isA?(int)$c['b_hp']:(int)$c['a_hp']; $myHp=$isA?(int)$c['a_hp']:(int)$c['b_hp'];
  $meTok=$isA?$c['a_token']:$c['b_token']; $foeTok=$isA?$c['b_token']:$c['a_token'];
  if($foeHp<=0){$log[]=$who.' thắng!';return [$meTok,1,'done',$meTok];}
  if($myHp<=0){$log[]=$foeName.' thắng!';return [$foeTok,1,'done',$foeTok];}
  $left=max(0,(int)($c['left_turns']??1)-1)+(int)$extra;
  if($left>0) return [$meTok,$left,'play',''];
  // het luot cua nguoi di: buff/weak cua nguoi di giam 1 luot
  if($isA){if((int)($c['a_buff']??0)>0)$c['a_buff']--;if((int)($c['a_weakn']??0)>0)$c['a_weakn']--;}
  else{if((int)($c['b_buff']??0)>0)$c['b_buff']--;if((int)($c['b_weakn']??0)>0)$c['b_weakn']--;}
  // dot thiêu đốt tick dau luot cua nguoi bi dot
  $dotn=(int)($isA?($c['b_dotn']??0):($c['a_dotn']??0));
  if($dotn>0){
    $per=(int)($isA?($c['b_dot']??0):($c['a_dot']??0));
    if($isA)$c['b_dotn']=$dotn-1;else $c['a_dotn']=$dotn-1;
    $d=hurtFoe($c,$isA,$per);
    $log[]=$foeName.' bị thiêu đốt '.$d.' máu';
    if(($isA?(int)$c['b_hp']:(int)$c['a_hp'])<=0){$log[]=$who.' thắng!';return [$meTok,1,'done',$meTok];}
  }
  return [$foeTok,1,'play',''];
}
function saveChallenge($pdo,$c,$g,$turn,$log,$status,$winner,$now,$la,$left,$id){
  $pdo->prepare("UPDATE onl_challenges SET board=?,turn=?,a_hp=?,b_hp=?,a_mp=?,b_mp=?,a_rage=?,b_rage=?,log=?,status=?,winner=?,updated=?,a_shield=?,b_shield=?,a_buff=?,b_buff=?,a_buffm=?,b_buffm=?,a_dot=?,b_dot=?,a_dotn=?,b_dotn=?,a_weak=?,b_weak=?,a_weakn=?,b_weakn=?,seq=COALESCE(seq,0)+1,last_action=?,left_turns=? WHERE id=?")
    ->execute([json_encode($g),$turn,$c['a_hp'],$c['b_hp'],$c['a_mp'],$c['b_mp'],$c['a_rage'],$c['b_rage'],
      json_encode(array_slice($log,-8),JSON_UNESCAPED_UNICODE),$status,$winner,$now,
      (int)($c['a_shield']??0),(int)($c['b_shield']??0),(int)($c['a_buff']??0),(int)($c['b_buff']??0),
      (float)($c['a_buffm']??0),(float)($c['b_buffm']??0),(int)($c['a_dot']??0),(int)($c['b_dot']??0),
      (int)($c['a_dotn']??0),(int)($c['b_dotn']??0),(float)($c['a_weak']??0),(float)($c['b_weak']??0),
      (int)($c['a_weakn']??0),(int)($c['b_weakn']??0),$la,$left,$id]);
}

if ($act === 'respond') {
  $id = (int)($in['id'] ?? 0); $c = getChallenge($pdo,$id);
  if (!$c || $c['b_token']!==$token || $c['status']!=='wait') failOnline('khong_co_loi_moi');
  $accept = !empty($in['accept']);
  $pdo->prepare("UPDATE onl_challenges SET status=?,updated=? WHERE id=?")
      ->execute([$accept?'play':'declined',$now,$id]);
  return (pubState(getChallenge($pdo,$id),$token));
}
if ($act === 'state') {
  $id = (int)($in['id'] ?? 0); $c = getChallenge($pdo,$id);
  if (!$c || ($c['a_token']!==$token && $c['b_token']!==$token)) failOnline('khong_co_tran');
  return (pubState($c,$token));
}
if ($act === 'surrender') {
  $id = (int)($in['id'] ?? 0); $c = getChallenge($pdo,$id);
  if (!$c || ($c['a_token']!==$token && $c['b_token']!==$token)) failOnline('khong_co_tran');
  if ($c['status']==='play') {
    $win = $c['a_token']===$token ? $c['b_token'] : $c['a_token'];
    $la=json_encode(['by'=>$c['a_token']===$token?'a':'b','type'=>'surrender']);
    $pdo->prepare("UPDATE onl_challenges SET status='done',winner=?,updated=?,seq=COALESCE(seq,0)+1,last_action=? WHERE id=?")->execute([$win,$now,$la,$id]);
  } elseif ($c['status']==='wait') {
    $pdo->prepare("UPDATE onl_challenges SET status='declined',updated=? WHERE id=?")->execute([$now,$id]);
  }
  return (pubState(getChallenge($pdo,$id),$token));
}
if ($act === 'pass') {
  $id = (int)($in['id'] ?? 0); $c = getChallenge($pdo,$id);
  if (!$c || $c['status']!=='play') failOnline('tran_chua_bat_dau');
  if ($c['turn']!==$token) failOnline('chua_toi_luot');
  $isA = $c['a_token']===$token;
  $g=json_decode($c['board'],true); $log=json_decode($c['log']?:'[]',true);
  $la=json_encode(['by'=>$isA?'a':'b','type'=>'pass','boardBefore'=>$g]);
  list($turn,$left,$status,$winner)=finishAction($c,$isA,0,$log);
  saveChallenge($pdo,$c,$g,$turn,$log,$status,$winner,$now,$la,$left,$id);
  return (pubState(getChallenge($pdo,$id),$token));
}
if ($act === 'move') {
  $id = (int)($in['id'] ?? 0); $a=(int)($in['a'] ?? -1); $b=(int)($in['b'] ?? -1);
  $c = getChallenge($pdo,$id);
  if (!$c || $c['status']!=='play') failOnline('tran_chua_bat_dau');
  if ($c['turn']!==$token) failOnline('chua_toi_luot');
  if ($now - (int)$c['updated'] < 1 && (int)$c['updated'] !== (int)$c['created']) { /* chong spam nhe */ }
  if ($a<0||$a>95||$b<0||$b>95) failOnline('o_sai');
  $dx=abs(($a%8)-($b%8)); $dy=abs(intdiv($a,8)-intdiv($b,8));
  if ($dx+$dy!==1) failOnline('chi_doi_o_ke');
  $g = json_decode($c['board'],true);
  if (count($g)!==96) failOnline('ban_co_cu'); // tran 8x8 cu: bo, thach dau lai
  $boardBefore=$g;
  $tmp=$g[$a]; $g[$a]=$g[$b]; $g[$b]=$tmp;
  if (!runsOf($g)) failOnline('khong_tao_hang_3');
  $isA = $c['a_token']===$token;
  $res = resolveBoard($g);
  $log = json_decode($c['log']?:'[]',true);
  $who = $isA?$c['a_name']:$c['b_name'];
  $extra = boardTotalsApply($c,$isA,$res,$log,$who);
  if ($res['maxrun']>=4) $log[] = $who.' ăn nhóm '.$res['maxrun'].', được đi thêm lượt';
  $la=json_encode(['by'=>$isA?'a':'b','type'=>'move','a'=>$a,'b'=>$b,'boardBefore'=>$boardBefore]);
  list($turn,$left,$status,$winner)=finishAction($c,$isA,$extra,$log);
  saveChallenge($pdo,$c,$g,$turn,$log,$status,$winner,$now,$la,$left,$id);
  return (pubState(getChallenge($pdo,$id),$token));
}
// ---------- Tuyet chieu PvP (khong dung item hoi mau/MP) ----------
if (in_array($act,['item','use_item','potion','use','bag'],true)) failOnline('pvp_khong_dung_item');
if ($act === 'skill') {
  $id=(int)($in['id']??0); $sid=preg_replace('/[^A-Za-z0-9_-]/','',(string)($in['skill']??''));
  $c=getChallenge($pdo,$id);
  if (!$c || $c['status']!=='play') failOnline('tran_chua_bat_dau');
  if ($c['turn']!==$token) failOnline('chua_toi_luot');
  $isA=$c['a_token']===$token;
  $list=json_decode(($isA?($c['a_skills']??'[]'):($c['b_skills']??'[]'))?:'[]',true);
  $sk=null; foreach($list as $x){ if((string)$x['id']===$sid){$sk=$x;break;} }
  if (!$sk) failOnline('chieu_khong_co');
  // Bang hieu ung goc SKD (36 chieu, id=he*10+1..9): server tu tra theo ma chieu,
  // khong tin heal/sh/drain/buff client gui (client cu thieu field thi chieu ket hop
  // nhu Song bang 21 mat phan hoi mau). Chieu la/ma test cu giu nguyen nhu client gui.
  $SKFX=[
    '07'=>['buff'=>[1.5,2]],
    '21'=>['heal'=>.08],'22'=>['heal'=>.15],'23'=>['heal'=>.30],
    '27'=>['sh'=>.20],'28'=>['sh'=>.30,'heal'=>.10],'29'=>['sh'=>.50,'heal'=>.20],
    '31'=>['heal'=>.30],'32'=>['heal'=>.45],'33'=>['heal'=>.70],
    '34'=>['drain'=>.5],'35'=>['drain'=>.7],'36'=>['drain'=>1.0],
    '37'=>['buff'=>[1.4,3]],'38'=>['buff'=>[1.8,2],'heal'=>.10],
    '39'=>['heal'=>.50,'sh'=>.20],
  ];
  $skKey=ctype_digit($sid)?str_pad($sid,2,'0',STR_PAD_LEFT):$sid;
  // Chi ap bang cho chieu goc co hieu ung tren; cac chieu goc con lai (01-06,08,09,
  // 11-19,24-26) khong co heal/sh/drain/buff nen cung phai xoa field client tu che.
  $isKnown=preg_match('/^[0-3][1-9]$/',$skKey)===1;
  if($isKnown){
    $fx=$SKFX[$skKey]??[];
    $sk['heal']=$fx['heal']??0; $sk['sh']=$fx['sh']??0;
    $sk['drain']=$fx['drain']??0; $sk['buff']=$fx['buff']??[0,0];
  }
  $cost=clampI($sk['cost']??30,5,100);
  $mp=(int)($isA?$c['a_mp']:$c['b_mp']);
  if ($mp<$cost) failOnline('khong_du_mp');
  if($isA)$c['a_mp']=$mp-$cost; else $c['b_mp']=$mp-$cost;
  $who=$isA?$c['a_name']:$c['b_name']; $foeName=$isA?$c['b_name']:$c['a_name'];
  $atk=(int)($isA?$c['a_atk']:$c['b_atk']);
  $myMax=(int)($isA?$c['a_max']:$c['b_max']);
  $lv=clampI($sk['lv']??1,1,10); $k=1+.25*($lv-1);
  $level=(int)($isA?($c['a_level']??1):($c['b_level']??1));
  $g=json_decode($c['board'],true); $boardBefore=$g; $log=json_decode($c['log']?:'[]',true);
  $notes=[]; $extra=(int)($sk['ex']??0);
  // 1) Sat thuong nen p (dung cong thuc danh quai, PK khong khac he) + hut mau
  $p=(float)($sk['p']??0); $t=clampI($sk['t']??1,1,3);
  $base=$p+$level*($t===1?2:3)+$atk*.6;
  if($p>0){
    $dmg=(int)round($base*$k);
    if((int)($isA?($c['a_weakn']??0):($c['b_weakn']??0))>0)
      $dmg=max(1,(int)round($dmg*(1-(float)($isA?($c['a_weak']??0):($c['b_weak']??0)))));
    $dealt=hurtFoe($c,$isA,$dmg);
    $notes[]='gây '.$dealt.' sát thương';
    if(!empty($sk['drain'])){
      // Hut theo sat thuong thuc vao mau (sau khien dich), chi hoi cho nguoi dung chieu
      $h=healSelf($c,$isA,$dealt*(float)$sk['drain']);
      $notes[]='hút '.$h.' máu';
    }
  }
  // 2) Hoi mau % mau toi da
  if(!empty($sk['heal'])){
    $h=healSelf($c,$isA,$myMax*(float)$sk['heal']*(1+.1*($lv-1)));
    $notes[]='hồi '.$h.' máu';
  }
  // 3) Thieu dot, khien cong don, buff nhan don danh, lam yeu dich
  if(!empty($sk['dot'][0])){
    $per=max(2,(int)round($base*(float)$sk['dot'][1]*$k));
    if($isA){$c['b_dot']=$per;$c['b_dotn']=(int)$sk['dot'][0];}
    else{$c['a_dot']=$per;$c['a_dotn']=(int)$sk['dot'][0];}
    $notes[]='thiêu đốt '.$per.' máu/'.$sk['dot'][0].' lượt';
  }
  if(!empty($sk['sh'])){
    $sh=(int)round($myMax*(float)$sk['sh']);
    if($isA)$c['a_shield']=(int)($c['a_shield']??0)+$sh; else $c['b_shield']=(int)($c['b_shield']??0)+$sh;
    $notes[]='khiên +'.$sh;
  }
  if(!empty($sk['buff'][0])){
    if($isA){$c['a_buffm']=(float)$sk['buff'][0];$c['a_buff']=(int)$sk['buff'][1]+1;} // +1 bu luot dung chieu, nhu danh quai
    else{$c['b_buffm']=(float)$sk['buff'][0];$c['b_buff']=(int)$sk['buff'][1]+1;}
    $notes[]='đòn đánh ×'.$sk['buff'][0].' trong '.$sk['buff'][1].' lượt';
  }
  if(!empty($sk['weak'][0])){
    if($isA){$c['b_weak']=(float)$sk['weak'][0];$c['b_weakn']=(int)$sk['weak'][1];}
    else{$c['a_weak']=(float)$sk['weak'][0];$c['a_weakn']=(int)$sk['weak'][1];}
    $notes[]=$foeName.' yếu -'.round((float)$sk['weak'][0]*100).'% sát thương '.$sk['weak'][1].' lượt';
  }
  if(!empty($sk['mp'])||!empty($sk['rage'])){
    gainRes($c,$isA,(int)($sk['mp']??0),(int)($sk['rage']??0));
    if(!empty($sk['mp']))$notes[]='+'.(int)$sk['mp'].' nội lực';
    if(!empty($sk['rage']))$notes[]='+'.(int)$sk['rage'].' nộ';
  }
  // 4) Choang: dich mat luot ke tiep (nguoi dung di tiep)
  if(!empty($sk['stun']) && mt_rand()/mt_getrandmax() < (float)$sk['stun']){
    $extra+=1; $notes[]=$foeName.' bị choáng, mất lượt';
  }
  // 5) Pha ban co dung hinh mo ta: thien thach 3x3 / chu thap / o ngau nhien / hang-cot / xao tron
  $bd=is_array($sk['bd']??null)?$sk['bd']:[];
  $cells=[];
  $addC=function($x,$y)use(&$cells){if($x>=0&&$x<8&&$y>=0&&$y<12)$cells[$y*8+$x]=true;};
  for($i=0;$i<(int)($bd['m']??0);$i++){$x=mt_rand(1,6);$y=mt_rand(1,10);
    for($dy=-1;$dy<=1;$dy++)for($dx=-1;$dx<=1;$dx++)$addC($x+$dx,$y+$dy);}
  for($i=0;$i<(int)($bd['cr']??0);$i++){$x=mt_rand(1,6);$y=mt_rand(1,10);
    $addC($x,$y);$addC($x-1,$y);$addC($x+1,$y);$addC($x,$y-1);$addC($x,$y+1);}
  for($i=0;$i<(int)($bd['bs']??0);$i++)$addC(mt_rand(0,7),mt_rand(0,11));
  for($i=0;$i<(int)($bd['ln']??0);$i++){$hz=mt_rand(0,1);$r=mt_rand(0,$hz?11:7);
    for($q=0;$q<($hz?8:12);$q++)$addC($hz?$q:$r,$hz?$r:$q);}
  $changed=false;
  if(!empty($bd['sf'])){shuffle($g);$changed=true;$notes[]='xáo trộn bàn cờ';}
  if($cells){
    $res=['sword'=>0,'flame'=>0,'heart'=>0,'mana'=>0,'rage'=>0,'maxrun'=>0,'chains'=>0,'extra'=>0];
    foreach(array_keys($cells) as $ci){$ty=$g[$ci];
      if($ty===0)$res['sword']++;elseif($ty===8){$res['sword']++;$res['flame']++;}
      elseif($ty===1)$res['heart']++;elseif($ty===2)$res['mana']++;elseif($ty===3)$res['rage']++;
      $g[$ci]=-1;}
    collapseBoard($g); $changed=true;
    $notes[]='phá '.count($cells).' ô';
    $extra+=boardTotalsApply($c,$isA,$res,$log,$who);
  }
  // 6) Tao/doi o: kiem lua, kiem, tim, am duong, dao no khi
  $put=function($n,$ty)use(&$g){$a=[];for($i=0;$i<96;$i++)if($g[$i]!==8&&$g[$i]!==$ty)$a[]=$i;
    for($i=0;$i<$n&&$a;$i++){$j=array_splice($a,mt_rand(0,count($a)-1),1)[0];$g[$j]=$ty;}};
  $made=false;
  if(!empty($sk['fl'])){$put((int)$sk['fl'],8);$made=true;$notes[]='tạo '.(int)$sk['fl'].' kiếm lửa';}
  if(!empty($sk['sw'])){$put((int)$sk['sw'],0);$made=true;$notes[]='đổi '.(int)$sk['sw'].' ô thành kiếm';}
  if(!empty($sk['hr'])){$put((int)$sk['hr'],1);$made=true;$notes[]='đổi '.(int)$sk['hr'].' ô thành tim';}
  if(!empty($sk['yy'])){$put((int)$sk['yy'],2);$made=true;$notes[]='đổi '.(int)$sk['yy'].' ô thành âm dương';}
  if(!empty($sk['pc'])){$put((int)$sk['pc'],3);$made=true;$notes[]='đổi '.(int)$sk['pc'].' ô thành đào nộ khí';}
  if($made)$changed=true;
  // 7) Day chuyen sau khi pha/doi o tinh hieu ung cho nguoi dung chieu
  if($changed && runsOf($g)){
    $res=resolveBoard($g);
    $extra+=boardTotalsApply($c,$isA,$res,$log,$who);
    if($res['maxrun']>=4)$log[]=$who.' ăn nhóm '.$res['maxrun'].', được đi thêm lượt';
  }
  if((int)($sk['ex']??0)>0)$notes[]='đi thêm '.(int)$sk['ex'].' lượt';
  $log[]=$who.' dùng '.$sk['n'].($notes?', '.implode(', ',$notes):'');
  $la=json_encode(['by'=>$isA?'a':'b','type'=>'skill','skill'=>$sid,'boardBefore'=>$boardBefore]);
  list($turn,$left,$status,$winner)=finishAction($c,$isA,$extra,$log);
  saveChallenge($pdo,$c,$g,$turn,$log,$status,$winner,$now,$la,$left,$id);
  return (pubState(getChallenge($pdo,$id),$token));
}
failOnline('act_sai');

}
