<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Gestion des liens de pointage personnels (tokens) par employé
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
$langs->loadLangs(['dolipointage@dolipointage']);

if (!$user->hasRight('dolipointage', 'gerer_acces')) { accessforbidden(); }

$action         = GETPOST('action', 'aZ09');
$fk_user_target = GETPOST('fk_user', 'int');

// ─────────────────────────────────────────────────────────────────────
// ACTIONS
// ─────────────────────────────────────────────────────────────────────

if ($action === 'generate' && $fk_user_target > 0) {
    $token_public = bin2hex(random_bytes(12));
    $token_hash   = hash_hmac('sha256',
        $token_public . '|' . $fk_user_target,
        getDolGlobalString('DOLIPOINTAGE_HMAC_SECRET', 'default_secret')
    );
    // Révoque l'ancien token actif
    $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " SET revoked=1, revoked_dt='" . $db->idate(dol_now()) . "',"
        . " fk_revoked_by=" . (int)$user->id
        . " WHERE fk_user=" . (int)$fk_user_target
        . " AND entity=" . (int)$conf->entity . " AND revoked=0");
    // Insère le nouveau
    $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " (entity,fk_user,token_hash,token_public,revoked,date_creation) VALUES ("
        . (int)$conf->entity . "," . (int)$fk_user_target . ","
        . "'" . $db->escape($token_hash) . "','" . $db->escape($token_public) . "',"
        . "0,'" . $db->idate(dol_now()) . "')");
    setEventMessages('Lien de pointage généré avec succès.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']); exit;
}

if ($action === 'revoke' && $fk_user_target > 0) {
    $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " SET revoked=1, revoked_dt='" . $db->idate(dol_now()) . "',"
        . " fk_revoked_by=" . (int)$user->id
        . " WHERE fk_user=" . (int)$fk_user_target
        . " AND entity=" . (int)$conf->entity . " AND revoked=0");
    setEventMessages('Lien révoqué. L\'employé ne peut plus pointer jusqu\'à la génération d\'un nouveau lien.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']); exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname, u.login,"
    . " t.token_public, t.revoked, t.date_creation as token_dt"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_tokens t"
    . "   ON t.fk_user=u.rowid AND t.entity=" . (int)$conf->entity . " AND t.revoked=0"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config uc"
    . "   ON uc.fk_user=u.rowid AND uc.entity=" . (int)$conf->entity
    . " WHERE u.statut=1 AND u.entity IN (0," . (int)$conf->entity . ") AND u.employee=1"
    // Un compte hors périmètre n'a pas à se voir proposer un lien de pointage :
    // ce lien est un porteur permanent, et le proposer pour un compte de
    // service n'a aucun sens. Exception volontaire : s'il détient déjà un lien
    // actif, il reste affiché, sinon ce lien deviendrait irrévocable depuis
    // cet écran.
    . " AND (uc.concerne_pointage IS NULL OR uc.concerne_pointage=1 OR t.token_public IS NOT NULL)"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

// 4.37.c — QUI A REVOQUE UN LIEN, ET QUAND.
//
// revoked_dt et fk_revoked_by sont ecrits a chaque revocation, et la liste
// ci-dessus ne montre que les liens ACTIFS : l'historique etait donc
// structurellement invisible. Or c'est la preuve qu'une fenetre de secours a
// ete refermee apres une panne de pointeuse — aujourd'hui, l'absence de lien
// actif ne distingue pas « revoque ce soir » de « jamais genere ».
$revocations = [];
$res_rev = $db->query("SELECT t.fk_user, t.revoked_dt,"
    . " ue.firstname as e_firstname, ue.lastname as e_lastname, ue.login as e_login,"
    . " ur.firstname as r_firstname, ur.lastname as r_lastname"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_tokens t"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user ue ON ue.rowid = t.fk_user"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user ur ON ur.rowid = t.fk_revoked_by"
    . " WHERE t.entity = " . (int) $conf->entity
    . " AND t.revoked = 1 AND t.revoked_dt IS NOT NULL"
    . " ORDER BY t.revoked_dt DESC LIMIT 10");
if ($res_rev) {
    while ($o = $db->fetch_object($res_rev)) { $revocations[] = $o; }
    $db->free($res_rev);
}

$res_emp = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

// URL de base de la page publique (absolue)
$base_url = dol_buildpath('/dolipointage/public/pointage.php', 2);

function qrAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Liens de pointage — DOLIPOINTAGE', '');

print load_fiche_titre('Liens de pointage par tablette', '', 'dolipointage@dolipointage');

// ── CSS sobre ─────────────────────────────────────────────────────────
print <<<CSS
<style>
.qr-intro{font-size:13px;color:#555;margin-bottom:6px;line-height:1.6}
.qr-hint{font-size:13px;color:#888;margin-bottom:20px;padding:10px 14px;background:#fafafa;border:1px solid #e5e7eb;border-radius:8px;border-left:3px solid #d1d5db}
.qr-table-wrap{border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;margin-bottom:20px}
.qr-table{width:100%;border-collapse:collapse}
.qr-table thead tr{background:#f9fafb}
.qr-table th{font-size:11px;font-weight:500;color:#aaa;text-transform:uppercase;letter-spacing:.5px;padding:10px 16px;border-bottom:1px solid #e5e7eb}
.qr-table th.c{text-align:center}
.qr-table tbody tr{border-bottom:1px solid #f3f4f6}
.qr-table tbody tr:last-child{border-bottom:none}
.qr-table tbody tr:hover{background:#fafafa}
.qr-table td{padding:12px 16px;font-size:13px;color:#111;vertical-align:middle}
.qr-table td.c{text-align:center}
.qr-emp{font-weight:500}
.qr-login{font-size:11px;color:#aaa}
.qr-statut-ok{display:inline-flex;align-items:center;gap:5px;font-size:12px;padding:3px 10px;border-radius:20px;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.qr-statut-none{display:inline-flex;align-items:center;gap:5px;font-size:12px;padding:3px 10px;border-radius:20px;background:#f9fafb;color:#9ca3af;border:1px solid #e5e7eb}
.qr-dot{width:6px;height:6px;border-radius:50%;flex-shrink:0}
.qr-dot-green{background:#16a34a}
.qr-dot-gray{background:#d1d5db}
.qr-link-wrap{display:flex;align-items:center;gap:6px}
.qr-link-input{font-size:11px;padding:4px 6px;border:1px solid #e5e7eb;border-radius:4px;flex:1;min-width:0;background:#f9fafb;color:#555;cursor:pointer}
.qr-copy-lbl{font-size:11px;color:#888;white-space:nowrap;cursor:pointer}
.qr-actions{display:flex;gap:4px;flex-wrap:wrap;justify-content:center}
.qr-section-wall{background:#f8f8f8;border:1px solid #e0e0e0;border-radius:10px;padding:20px 24px;margin-top:8px}
.qr-section-title{font-size:15px;font-weight:600;color:#1a7a45;margin:0 0 8px}
.qr-emp-cell{display:flex;align-items:center;gap:9px}
.qr-av{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
</style>
CSS;

print '<p class="qr-intro">Chaque employé dispose d\'un <b>lien personnel sécurisé</b> à mettre en raccourci sur sa tablette. Ce lien contient son identifiant unique — il suffit de l\'ouvrir, puis de scanner le QR Code mural <b>ENTRÉE</b> ou <b>SORTIE</b>.</p>';
print '<p class="qr-hint">💡 Pour configurer une tablette facilement : cliquez "Configurer tablette" → scannez le QR affiché avec la tablette → mettez la page en favori.</p>';

if (empty($employees)) {
    print info_admin('Aucun employé trouvé. Vérifiez que vos utilisateurs ont le statut "Employé" dans leur fiche.', 0, 0, 'warning');
} else {
    print '<div class="qr-table-wrap">';
    print '<table class="qr-table">';
    print '<thead><tr>';
    print '<th>Employé</th>';
    print '<th class="c">Statut du lien</th>';
    print '<th class="c">Généré le</th>';
    print '<th>Lien tablette</th>';
    print '<th class="c">Actions</th>';
    print '</tr></thead><tbody>';

    foreach ($employees as $i => $emp) {
        $nom       = trim($emp->firstname . ' ' . $emp->lastname) ?: $emp->login;
        $has_token = !empty($emp->token_public);
        $link_url  = $has_token ? ($base_url . '?t=' . urlencode($emp->token_public)) : '';

        print '<tr>';

        // Nom
$parts    = array_filter(explode(' ', $nom));
$initials = '';
foreach (array_slice(array_values($parts), 0, 2) as $p) {
    $initials .= strtoupper(mb_substr($p, 0, 1, 'UTF-8'));
}
$av_bg = qrAvatarBg($emp->firstname ?? '', $emp->lastname ?? '');

print '<td>';
print '<div class="qr-emp-cell">';
print '<div class="qr-av" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>';
print '<div>';
print '<div class="qr-emp">'.dol_escape_htmltag($nom).'</div>';
print '<div class="qr-login">'.dol_escape_htmltag($emp->login).'</div>';
print '</div>';
print '</div>';
print '</td>';
        // Statut
        print '<td class="c">';
        if ($has_token) {
            print '<span class="qr-statut-ok"><span class="qr-dot qr-dot-green"></span>Actif</span>';
        } else {
            print '<span class="qr-statut-none"><span class="qr-dot qr-dot-gray"></span>Aucun lien</span>';
        }
        print '</td>';

        // Date
        print '<td class="c" style="font-size:12px;color:#555;">';
        echo $has_token ? dol_print_date($db->jdate($emp->token_dt), 'dayhour') : '<span style="color:#ccc">—</span>';
        print '</td>';

        // Lien
        print '<td style="max-width:260px">';
        if ($has_token) {
            print '<div class="qr-link-wrap">';
            $uid_copy = (int)$emp->rowid;
            print '<input type="text" readonly value="' . dol_escape_htmltag($link_url) . '"'
                . ' id="link-' . $uid_copy . '"'
                . ' class="qr-link-input" title="Cliquer pour copier">';
            print '<span class="qr-copy-lbl" onclick="copyLink(\'link-' . $uid_copy . '\', this)">📋 copier</span>';
            print '</div>';
        } else {
            print '<span style="font-size:12px;color:#bbb">— Générez d\'abord un lien</span>';
        }
        print '</td>';

        // Actions
        print '<td class="c"><div class="qr-actions">';
        $lbl_gen = $has_token ? 'Regénérer' : 'Générer le lien';
        print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?action=generate&fk_user=' . (int)$emp->rowid . '"'
            . ' class="butAction" style="font-size:11px;padding:3px 8px;margin:2px;"'
            . ' onclick="return confirm(\'Générer un nouveau lien pour ' . dol_escape_js($nom)
            . ' ?\nL\\\'ancien lien sera immédiatement révoqué.\');">'
            . dol_escape_htmltag($lbl_gen) . '</a>';

        if ($has_token) {
            print '<a href="#" class="butAction" style="font-size:11px;padding:3px 8px;margin:2px;"'
                . ' onclick="showSetupQR(\'' . dol_escape_js($link_url) . '\',\''
                . dol_escape_js($nom) . '\'); return false;">'
                . 'Configurer tablette</a>';
            print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?action=revoke&fk_user=' . (int)$emp->rowid . '"'
                . ' class="butActionDelete" style="font-size:11px;padding:3px 8px;margin:2px;"'
                . ' onclick="return confirm(\'Révoquer le lien de ' . dol_escape_js($nom)
                . ' ?\nL\\\'employé ne pourra plus pointer.\');">'
                . 'Révoquer</a>';
        }
        print '</div></td>';
        print '</tr>';
    }
    print '</tbody></table></div>';
}

// ── QR Codes muraux — CODE ORIGINAL INTACT ────────────────────────────
print '<div class="qr-section-wall">';
print '<div class="qr-section-title">QR Codes muraux à imprimer</div>';
print '<p class="opacitymedium" style="margin-bottom:20px;">';
print 'Ce QR Code unique est à plastifier et afficher dans l\'atelier. ';
print 'Il est <b>identique pour tous les employés</b>. ';
print 'Le système détecte automatiquement si c\'est une ENTRÉE ou une SORTIE.';
print '</p>';
print '<div style="display:flex;gap:24px;flex-wrap:wrap;">';
print '<div style="text-align:center">';
print '<div style="background:#1B3A6B;border-radius:16px;padding:20px;display:inline-block;">';
print '<div id="qr-wall-unique" style="background:#fff;border-radius:8px;padding:8px;display:inline-block;"></div>';
print '<div style="color:#fff;font-weight:900;font-size:20px;letter-spacing:3px;margin-top:10px;">POINTAGE</div>';
print '</div>';
print '<br><small class="opacitymedium" style="display:block;margin:6px 0;">À afficher dans l\'atelier — Entrée ou Sortie automatique</small>';
print '<a href="#" onclick="printWallQR(); return false;" class="butAction" style="display:inline-block;margin-top:4px;font-size:11px;padding:3px 8px;">🖨️ Imprimer</a>';
print '</div>';
print '</div>';
print '</div>';

// ── Modal configuration tablette — CODE ORIGINAL INTACT ───────────────
print '<div id="setup-modal" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
    . 'background:rgba(0,0,0,.7);z-index:9999;align-items:center;justify-content:center;">';
print '<div style="background:#fff;border-radius:20px;padding:32px;text-align:center;max-width:440px;'
    . 'margin:20px;box-shadow:0 20px 60px rgba(0,0,0,.3);">';
print '<h3 id="setup-modal-name" style="color:#1B3A6B;margin-bottom:6px;"></h3>';
print '<p style="color:#666;font-size:13px;margin-bottom:16px;">'
    . 'Scannez ce QR Code avec la tablette pour ouvrir directement la page de pointage, '
    . 'puis ajoutez-la en favori / raccourci sur l\'écran d\'accueil.</p>';
print '<div id="setup-qr-container" style="margin:0 auto 16px;"></div>';
print '<div id="setup-url-display" style="font-size:10px;color:#aaa;word-break:break-all;'
    . 'background:#f5f5f5;padding:8px;border-radius:6px;margin-bottom:16px;"></div>';
print '<div style="display:flex;gap:8px;justify-content:center;">';
print '<button onclick="closeSetupModal()" class="button">Fermer</button>';
print '<button onclick="copySetupUrl()" class="button button-save">📋 Copier le lien</button>';
print '</div>';
print '</div></div>';

// ── Historique des revocations ───────────────────────────────────────
if (!empty($revocations)) {
    print '<div class="qr-section-wall" style="margin-top:22px">';
    print '<div class="qr-section-title">Liens révoqués</div>';
    print '<p class="qr-intro" style="margin-bottom:12px">Un lien révoqué ne fonctionne plus'
        . ' dès la requête suivante. Cette liste est la preuve qu\'un accès a été refermé —'
        . ' sans elle, l\'absence de lien actif ne distingue pas « révoqué » de'
        . ' « jamais généré ».</p>';
    print '<table class="qr-table"><thead><tr>';
    print '<th>Employé</th><th>Révoqué le</th><th>Par</th>';
    print '</tr></thead><tbody>';
    foreach ($revocations as $rv) {
        $nom_e = trim(($rv->e_firstname ?? '') . ' ' . ($rv->e_lastname ?? '')) ?: ($rv->e_login ?? '—');
        $nom_r = trim(($rv->r_firstname ?? '') . ' ' . ($rv->r_lastname ?? ''));
        print '<tr>';
        print '<td class="qr-emp">' . dol_escape_htmltag($nom_e) . '</td>';
        print '<td>' . dol_print_date($db->jdate($rv->revoked_dt), 'dayhour') . '</td>';
        print '<td>' . dol_escape_htmltag($nom_r !== '' ? $nom_r : '—') . '</td>';
        print '</tr>';
    }
    print '</tbody></table>';
    print '</div>';
}

llxFooter();
$db->close();
?>

<script src="../public/js/qrcode.min.js"></script>
<script>
// QR Codes muraux — CODE ORIGINAL INTACT
document.addEventListener('DOMContentLoaded', function() {
    if (typeof QRCode === 'undefined') return;
    var el = document.getElementById('qr-wall-unique');
    if (el) new QRCode(el, {
        text: 'DOLIPOINTAGE', width: 200, height: 200,
        colorDark: '#000', colorLight: '#fff',
        correctLevel: QRCode.CorrectLevel.H
    });
});

// Modal configuration tablette — CODE ORIGINAL INTACT
var currentSetupUrl = '';
function showSetupQR(url, nom) {
    currentSetupUrl = url;
    document.getElementById('setup-modal-name').textContent = '📱 Configurer la tablette de ' + nom;
    document.getElementById('setup-url-display').textContent = url;
    var c = document.getElementById('setup-qr-container');
    c.innerHTML = '';
    new QRCode(c, { text: url, width: 240, height: 240,
        colorDark: '#000', colorLight: '#fff', correctLevel: QRCode.CorrectLevel.H });
    var m = document.getElementById('setup-modal');
    m.style.display = 'flex';
}
function closeSetupModal() {
    document.getElementById('setup-modal').style.display = 'none';
    document.getElementById('setup-qr-container').innerHTML = '';
}
function copySetupUrl() {
    navigator.clipboard.writeText(currentSetupUrl).then(function() {
        alert('Lien copié !');
    }).catch(function() {
        var el = document.getElementById('setup-url-display');
        var range = document.createRange();
        range.selectNode(el);
        window.getSelection().removeAllRanges();
        window.getSelection().addRange(range);
        document.execCommand('copy');
        alert('Lien copié !');
    });
}

// Copie lien inline avec feedback visuel
function copyLink(inputId, spanEl) {
    var input = document.getElementById(inputId);
    if (!input) return;
    var url = input.value;
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(url).then(function() {
            spanEl.textContent = '✅ copié !';
            setTimeout(function() { spanEl.textContent = '📋 copier'; }, 2000);
        }).catch(function() {
            fallbackCopy(input, spanEl);
        });
    } else {
        fallbackCopy(input, spanEl);
    }
}
function fallbackCopy(input, spanEl) {
    input.select();
    input.setSelectionRange(0, 99999);
    try {
        document.execCommand('copy');
        spanEl.textContent = '✅ copié !';
        setTimeout(function() { spanEl.textContent = '📋 copier'; }, 2000);
    } catch(e) {
        alert('Copie manuelle : ' + input.value);
    }
}

// Impression QR Code mural
function printWallQR() {
    var el = document.getElementById('qr-wall-unique');
    var img = el ? el.querySelector('img') : null;
    if (!img) { alert('QR Code pas encore chargé, réessayez.'); return; }
    var win = window.open('', '_blank');
    win.document.write(
        '<html><head><title>POINTAGE</title>'
        + '<style>*{margin:0;padding:0;box-sizing:border-box}'
        + 'body{display:flex;align-items:center;justify-content:center;min-height:100vh;background:#1B3A6B;}'
        + '.box{text-align:center;padding:48px;}'
        + '.box img{width:320px;height:320px;display:block;margin:0 auto 24px;background:#fff;border-radius:16px;padding:16px;}'
        + '.box h1{color:#fff;font-family:Arial,sans-serif;font-size:48px;font-weight:900;letter-spacing:6px;margin-bottom:16px;}'
        + '.box p{color:rgba(255,255,255,.75);font-family:Arial,sans-serif;font-size:16px;}'
        + '</style></head><body>'
        + '<div class="box"><img src="' + img.src + '">'
        + '<h1>POINTAGE</h1>'
        + '<p>Scannez pour pointer votre entrée ou sortie</p>'
        + '</div></body></html>'
    );
    win.document.close();
    setTimeout(function(){ win.print(); }, 600);
}

// Fermer modal en cliquant dehors
document.getElementById('setup-modal').addEventListener('click', function(e) {
    if (e.target === this) closeSetupModal();
});
</script>