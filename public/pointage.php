<?php
/* Copyright (C) 2026 DOLIEXPERT — Page publique de pointage
 *
 * FLUX :
 *   1. Tablette ouvre bookmark : pointage.php?t=TOKEN
 *   2. Page identifie l'employé, ouvre la caméra en flux vidéo
 *   3. jsQR (local) analyse le flux en temps réel
 *   4. Détecte DOLIPOINTAGE (unique) ou DOLIPOINTAGE:IN/OUT → confirmation
 *   5. POST → enregistrement → succès
 */
define('NOCSRFCHECK',1); define('NOTOKENRENEWAL',1); define('NOREQUIREMENU',1);
define('NOREQUIREHTML',1); define('NOREQUIREAJAX',1); define('NOLOGIN',1);

$res=0;
if(!$res&&file_exists('../../../../main.inc.php')){$res=@include '../../../../main.inc.php';}
if(!$res&&file_exists('../../../main.inc.php')){$res=@include '../../../main.inc.php';}
if(!$res&&file_exists('../../main.inc.php')){$res=@include '../../main.inc.php';}
if(!$res&&file_exists('../main.inc.php')){$res=@include '../main.inc.php';}
if(!$res){http_response_code(500);die('Erreur configuration.');}

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');

$token_public = GETPOST('t','alphanohtml');
$action       = GETPOST('action','aZ09');
$societe      = getDolGlobalString('MAIN_INFO_SOCIETE_NOM','Atelier');

if(empty($token_public)){
    renderPage('invalid','QR Code de tablette invalide.','','','',0,false,$societe);
    $db->close();exit;
}
$sql="SELECT t.fk_user,t.revoked,u.firstname,u.lastname,u.statut"
    ." FROM ".MAIN_DB_PREFIX."dolipointage_tokens t"
    ." LEFT JOIN ".MAIN_DB_PREFIX."user u ON u.rowid=t.fk_user"
    ." WHERE t.token_public='".$db->escape($token_public)."'"
    ." AND t.entity=".(int)$conf->entity." LIMIT 1";
$res_t=$db->query($sql);
if(!$res_t||$db->num_rows($res_t)===0){
    renderPage('invalid','Tablette non reconnue.','','','',0,false,$societe);
    $db->close();exit;
}
$tok=$db->fetch_object($res_t);$db->free($res_t);
if($tok->revoked){renderPage('invalid','Tablette désactivée.','','','',0,false,$societe);$db->close();exit;}
if($tok->statut==0){renderPage('invalid','Compte inactif.','','','',0,false,$societe);$db->close();exit;}

$fk_user=(int)$tok->fk_user;
$employee_nom=trim($tok->firstname.' '.$tok->lastname);
$pointageEvent=new DolipointageEvent($db);
$expected=$pointageEvent->getNextExpected($fk_user);
$next_type=$expected['type'];
$next_section=$expected['section'];
$next_label=$expected['label'];

if($next_type==='DONE'){
    renderPage('done','Votre journée est complète. À demain !',$employee_nom,'',$token_public,0,false,$societe);
    $db->close();exit;
}
if($action==='pointer'&&$_SERVER['REQUEST_METHOD']==='POST'){
    $posted_type    = GETPOST('type_pointage','aZ');
    $posted_section = GETPOST('section','aZ');
    if(!in_array($posted_type,['IN','OUT'])||!in_array($posted_section,['UNIQUE','MATIN','APREM'])){
        renderPage('error','Données invalides.',$employee_nom,$next_label,$token_public,0,false,$societe,$next_type,$next_section);
        $db->close();exit;
    }
    $result=$pointageEvent->create($fk_user,$posted_type,$posted_section,getUserRemoteIP()?:'',substr($_SERVER['HTTP_USER_AGENT']??'',0,255));
    if($result>0){
        $h=(int)date('H');
        $msg=($posted_type==='IN')?($h<12?'Bonne journée !':'Bon après-midi !'):'Bonne soirée !';
        $lbl=($posted_type==='IN'?'Entrée':'Sortie');
        if($next_section==='MATIN') $lbl.=' — Matin';
        if($next_section==='APREM') $lbl.=' — Après-midi';
        renderPage('success',$msg,$employee_nom,$lbl,$token_public,$result,!empty($pointageEvent->is_anomaly),$societe);
    }else{
        renderPage('error',$pointageEvent->error?:'Erreur serveur.',$employee_nom,$next_label,$token_public,0,false,$societe,$next_type,$next_section);
    }
    $db->close();exit;
}
renderPage('main','',$employee_nom,$next_label,$token_public,0,false,$societe,$next_type,$next_section);
$db->close();


function renderPage($status,$message,$nom,$label,$token,$event_id,$is_anomaly,$societe,$next_type='',$next_section=''){
    $bg='#1a7f4b';
    if(in_array($status,['invalid','error']))   $bg='#7f1a1a';
    elseif($status==='done')                     $bg='#1a4a7f';
    elseif(strpos($label,'Sortie')!==false)      $bg='#c0392b';
    elseif(strpos($label,'Après-midi')!==false)  $bg='#1565a8';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $form_url=htmlspecialchars($_SERVER['PHP_SELF']).'?t='.urlencode($token).'&action=pointer';
?><!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width,initial-scale=1,maximum-scale=1,user-scalable=no">
<meta name="theme-color" content="<?=$bg?>">
<title>Pointage — <?=htmlspecialchars($societe)?></title>
<!-- jsQR hébergé localement — CDN externe bloqué sur ce serveur -->
<script src="js/jsQR.js"></script>
<style>
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,sans-serif;background:<?=$bg?>;color:#fff}
.page{min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:20px}
.card{background:rgba(255,255,255,.14);border-radius:24px;padding:28px 22px;width:100%;max-width:400px;text-align:center}
.company{font-size:13px;font-weight:600;opacity:.7;margin-bottom:4px}
.employee{font-size:28px;font-weight:700;margin:10px 0 6px;line-height:1.2}
.badge{display:inline-block;background:rgba(255,255,255,.2);border:2px solid rgba(255,255,255,.45);
  border-radius:30px;padding:6px 20px;font-size:13px;font-weight:700;letter-spacing:1px;
  text-transform:uppercase;margin-bottom:16px}
/* Zone vidéo */
.scan-wrap{position:relative;width:260px;height:260px;margin:0 auto 12px;
  border-radius:16px;overflow:hidden;background:#000}
#video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover}
#canvas{display:none}
/* Cadre de visée */
.viewfinder{position:absolute;inset:0;pointer-events:none}
.vf-corner{position:absolute;width:30px;height:30px;border-color:#fff;border-style:solid;opacity:.9}
.vf-corner.tl{top:16px;left:16px;border-width:4px 0 0 4px;border-radius:4px 0 0 0}
.vf-corner.tr{top:16px;right:16px;border-width:4px 4px 0 0;border-radius:0 4px 0 0}
.vf-corner.bl{bottom:16px;left:16px;border-width:0 0 4px 4px;border-radius:0 0 0 4px}
.vf-corner.br{bottom:16px;right:16px;border-width:0 4px 4px 0;border-radius:0 0 4px 0}
/* Laser animé */
.laser{position:absolute;left:16px;right:16px;height:2px;
  background:linear-gradient(90deg,transparent,#ff4444,transparent);
  animation:sweep 2s ease-in-out infinite}
@keyframes sweep{0%,100%{top:16px}50%{top:calc(100% - 18px)}}
/* Statut */
.scan-status{font-size:13px;opacity:.85;margin-bottom:8px;min-height:32px;line-height:1.5}
.dot{display:inline-block;width:8px;height:8px;background:#4cff8a;border-radius:50%;
  margin-left:5px;vertical-align:middle;animation:blink .8s infinite}
@keyframes blink{0%,100%{opacity:1}50%{opacity:.1}}
/* Confirmation */
.confirm-type{font-size:24px;font-weight:700;margin:8px 0 4px}
.confirm-time{font-size:52px;font-weight:300;letter-spacing:2px;margin:8px 0}
.confirm-date{font-size:13px;opacity:.75;margin-bottom:20px;text-transform:capitalize}
.btn-confirm{display:block;width:100%;padding:20px;border:2px solid rgba(255,255,255,.6);
  border-radius:16px;background:rgba(255,255,255,.18);color:#fff;font-size:19px;
  font-weight:700;cursor:pointer;-webkit-tap-highlight-color:transparent}
.btn-confirm:active{background:rgba(255,255,255,.32);transform:scale(.97)}
.btn-confirm:disabled{opacity:.5}
.btn-back{width:100%;margin-top:10px;padding:12px;border:1px solid rgba(255,255,255,.3);
  border-radius:12px;background:transparent;color:rgba(255,255,255,.75);font-size:14px;cursor:pointer}
/* Résultats */
.icon{font-size:64px;display:block;margin-bottom:12px}
.result-title{font-size:26px;font-weight:700;margin-bottom:8px}
.result-msg{font-size:16px;opacity:.9;line-height:1.6}
.result-big{font-size:22px;font-weight:700;margin-top:14px}
.anomaly{background:rgba(255,200,0,.2);border:1px solid rgba(255,200,0,.5);
  border-radius:10px;padding:10px;margin-top:12px;font-size:13px;color:#ffe082}
.event-id{margin-top:12px;font-size:11px;opacity:.3}
.state{display:none}.state.active{display:block}
/* Confirmation auto-submit */
.confirm-auto{font-size:14px;opacity:.75;margin-top:16px}
.confirm-auto span{font-weight:700;font-size:18px;transition:opacity .3s}
</style>
</head>
<body>
<div class="page"><div class="card">
<div class="company"><?=htmlspecialchars($societe)?></div>

<?php if($status==='invalid'||$status==='error'): ?>
  <span class="icon"><?=$status==='invalid'?'🚫':'⚠️'?></span>
  <div class="result-title"><?=$status==='invalid'?'Accès refusé':'Erreur'?></div>
  <div class="result-msg"><?=htmlspecialchars($message)?></div>

<?php elseif($status==='done'): ?>
  <span class="icon">🏁</span>
  <div class="employee" id="employee-name"><?=htmlspecialchars($nom)?></div>
  <div class="result-title">Journée terminée</div>
  <div class="result-msg"><?=htmlspecialchars($message)?></div>

<?php elseif($status==='success'): ?>
  <span class="icon">✅</span>
  <div class="employee"><?=htmlspecialchars($nom)?></div>
  <div class="result-title">Pointage enregistré</div>
  <div class="result-msg"><strong><?=htmlspecialchars($label)?></strong><br><?=date('H:i')?></div>
  <?php if($is_anomaly): ?><div class="anomaly">⚠️ Anomalie signalée.</div><?php endif;?>
  <div class="result-big"><?=htmlspecialchars($message)?></div>
  <div class="event-id">#<?=(int)$event_id?></div>

<?php else: // main — scanner ?>

  <div class="employee"><?=htmlspecialchars($nom)?></div>
  <div class="badge"><?=htmlspecialchars($label)?></div>

  <!-- État 1 : scanner vidéo -->
  <div id="state-scan" class="state active">
    <div class="scan-wrap">
      <video id="video" autoplay muted playsinline webkit-playsinline></video>
      <canvas id="canvas"></canvas>
      <div class="viewfinder">
        <div class="vf-corner tl"></div>
        <div class="vf-corner tr"></div>
        <div class="vf-corner bl"></div>
        <div class="vf-corner br"></div>
        <div class="laser"></div>
      </div>
    </div>
    <div class="scan-status" id="scan-status">Démarrage…</div>
  </div>

  <!-- État 2 : confirmation avec auto-submit 3s -->
  <div id="state-confirm" class="state">
    <div class="confirm-type" id="confirm-type"></div>
    <div class="confirm-time" id="confirm-time"></div>
    <div class="confirm-date" id="confirm-date"></div>
    <div class="confirm-auto">Validation automatique dans <span id="countdown">3</span>s…</div>
    <form id="formPointage" method="POST" action="<?=$form_url?>">
      <input type="hidden" name="token"         value="<?=newToken()?>">
      <input type="hidden" name="type_pointage" id="input-type"    value="">
      <input type="hidden" name="section"       id="input-section" value="<?=htmlspecialchars($next_section)?>">
    </form>
  </div>

  <script>
  var EXPECTED_TYPE = "<?=htmlspecialchars($next_type)?>";
  var J=['Dimanche','Lundi','Mardi','Mercredi','Jeudi','Vendredi','Samedi'];
  var M=['janvier','février','mars','avril','mai','juin','juillet','août','septembre','octobre','novembre','décembre'];
  function pad(n){return n<10?'0'+n:n;}

  var video     = document.getElementById('video');
  var canvas    = document.getElementById('canvas');
  var ctx       = canvas.getContext('2d', {willReadFrequently:true});
  var statusEl  = document.getElementById('scan-status');
  var stateScan = document.getElementById('state-scan');
  var stateConf = document.getElementById('state-confirm');
  var stream    = null;
  var timer     = null;

  function setStatus(txt, active) {
    statusEl.innerHTML = txt + (active ? '<span class="dot"></span>' : '');
  }

  // ── Démarrage caméra ──────────────────────────────────────────────
  function startCamera() {
    setStatus('Démarrage caméra…', false);
    if (stream) { stream.getTracks().forEach(function(t){t.stop();}); stream=null; }
    if (timer)  { clearInterval(timer); timer=null; }

    navigator.mediaDevices.getUserMedia({
      video: { facingMode: {ideal:'environment'}, width:{ideal:1280}, height:{ideal:720} },
      audio: false
    })
    .then(function(s) {
      stream = s;
      video.srcObject = s;
      // iOS a besoin d'un geste utilisateur pour play() — ici autoplay suffit grâce à muted+playsinline
      video.play().catch(function(){});
    })
    .catch(function(err) {
      setStatus('⚠️ Caméra refusée : ' + err.name + '. Vérifiez les autorisations.', false);
    });
  }

  // ── Démarrage du scan dès que la vidéo joue ────────────────────────
  // 'playing' est l'événement le plus fiable sur iOS/Chrome
  video.addEventListener('playing', function() {
    setStatus('Pointez vers le QR Code mural', true);
    if (timer) clearInterval(timer);
    // Scan toutes les 250ms — bon compromis réactivité / CPU sur mobile
    timer = setInterval(scanFrame, 250);
  });

  // ── Analyse d'une frame ───────────────────────────────────────────
  function scanFrame() {
    if (!video || video.paused || video.ended) return;
    if (video.videoWidth === 0) return;
    if (typeof jsQR === 'undefined') return;

    // Synchronise les dimensions du canvas avec la vidéo
    if (canvas.width !== video.videoWidth) canvas.width = video.videoWidth;
    if (canvas.height !== video.videoHeight) canvas.height = video.videoHeight;

    // Capture la frame courante
    ctx.drawImage(video, 0, 0, canvas.width, canvas.height);
    var d = ctx.getImageData(0, 0, canvas.width, canvas.height);

    // ── Vérification de luminosité ────────────────────────────────
    // On échantillonne 200 pixels répartis sur la frame pour calculer
    // la luminosité moyenne. Si < 20 (frame très sombre = caméra en
    // cours d'ajustement d'exposition) → on ignore cette frame.
    var brightness = 0;
    var step = Math.floor(d.data.length / (200 * 4)) * 4;
    for (var i = 0; i < d.data.length; i += step) {
      brightness += (d.data[i] + d.data[i+1] + d.data[i+2]) / 3;
    }
    brightness = brightness / 200;
    if (brightness < 20) return; // frame trop sombre → caméra en ajustement

    // ── Décodage jsQR ─────────────────────────────────────────────
    var code = jsQR(d.data, d.width, d.height, {inversionAttempts:'attemptBoth'});

    if (code && code.data) {
      var val = code.data.trim().toUpperCase();
      if (val === 'DOLIPOINTAGE' || val === 'DOLIPOINTAGE:IN' || val === 'DOLIPOINTAGE:OUT') {
        stopCamera();
        // QR unique → utilise le type attendu automatiquement
        // QR IN/OUT explicite → utilise le type du QR (rétrocompatibilité)
        var type = (val === 'DOLIPOINTAGE') ? EXPECTED_TYPE
                 : (val === 'DOLIPOINTAGE:IN' ? 'IN' : 'OUT');
        showConfirm(type);
      }
      // Autre QR → on ignore et continue
    }
  }

  // ── Arrêt caméra ─────────────────────────────────────────────────
  function stopCamera() {
    if (timer)  { clearInterval(timer); timer=null; }
    if (stream) { stream.getTracks().forEach(function(t){t.stop();}); stream=null; }
    video.srcObject = null;
  }

  // ── Affichage confirmation + auto-submit 3s ──────────────────────
  function showConfirm(type) {
    document.getElementById('input-type').value = type;

    var label = type==='IN' ? '🟢 ENTRÉE' : '🔴 SORTIE';
    if (type !== EXPECTED_TYPE) label += ' ⚠️';

    var now = new Date();
    document.getElementById('confirm-type').textContent = label;
    document.getElementById('confirm-time').textContent = pad(now.getHours())+':'+pad(now.getMinutes());
    document.getElementById('confirm-date').textContent =
      J[now.getDay()]+' '+pad(now.getDate())+' '+M[now.getMonth()]+' '+now.getFullYear();

    stateScan.classList.remove('active');
    stateConf.classList.add('active');

    // Compte à rebours 3s puis soumission automatique
    var n = 3;
    var countEl = document.getElementById('countdown');
    var tick = setInterval(function(){
      n--;
      if (countEl) {
        countEl.textContent = n;
        // Clignotement sur la dernière seconde
        if (n <= 1) countEl.style.opacity = countEl.style.opacity === '0.3' ? '1' : '0.3';
      }
      if (n <= 0) {
        clearInterval(tick);
        document.getElementById('formPointage').submit();
      }
    }, 1000);
  }

  // ── GO ────────────────────────────────────────────────────────────
  startCamera();
  </script>

<?php endif;?>
</div></div>
</body></html>
<?php
}