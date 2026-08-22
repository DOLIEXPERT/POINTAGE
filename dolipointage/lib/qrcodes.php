<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Page de gestion des QR Codes personnels des employés
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
$langs->loadLangs(['dolipointage@dolipointage']);

// Droits
if (!$user->rights->dolipointage->gerer_tokens) {
    accessforbidden();
}

$action = GETPOST('action', 'aZ09');
$fk_user_target = GETPOST('fk_user', 'int');

// ─────────────────────────────────────────────────────────────────────
// ACTIONS
// ─────────────────────────────────────────────────────────────────────

// Génération d'un nouveau token pour un employé
if ($action === 'generate' && $fk_user_target > 0) {
    $token_public = bin2hex(random_bytes(12));       // 24 chars hex lisible
    $token_hash   = hash_hmac(
        'sha256',
        $token_public . '|' . $fk_user_target,
        getDolGlobalString('DOLIPOINTAGE_HMAC_SECRET', 'default_secret')
    );

    // Révoque l'éventuel token actif existant
    $db->query(
        "UPDATE " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " SET revoked = 1, revoked_dt = '" . $db->idate(dol_now()) . "',"
        . " fk_revoked_by = " . (int) $user->id
        . " WHERE fk_user = " . (int) $fk_user_target
        . " AND entity = " . (int) $conf->entity
        . " AND revoked = 0"
    );

    // Insère le nouveau token
    $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " (entity, fk_user, token_hash, token_public, revoked, date_creation)"
        . " VALUES ("
        . (int) $conf->entity . ","
        . (int) $fk_user_target . ","
        . "'" . $db->escape($token_hash) . "',"
        . "'" . $db->escape($token_public) . "',"
        . "0,"
        . "'" . $db->idate(dol_now()) . "'"
        . ")";

    if ($db->query($sql)) {
        setEventMessages('QR Code généré avec succès.', null, 'mesgs');
    } else {
        setEventMessages('Erreur lors de la génération : ' . $db->lasterror(), null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// Révocation d'un token
if ($action === 'revoke' && $fk_user_target > 0) {
    $db->query(
        "UPDATE " . MAIN_DB_PREFIX . "dolipointage_tokens"
        . " SET revoked = 1, revoked_dt = '" . $db->idate(dol_now()) . "',"
        . " fk_revoked_by = " . (int) $user->id
        . " WHERE fk_user = " . (int) $fk_user_target
        . " AND entity = " . (int) $conf->entity
        . " AND revoked = 0"
    );
    setEventMessages('QR Code révoqué.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — liste des employés et leur token actif
// ─────────────────────────────────────────────────────────────────────
$sql_employees = "SELECT u.rowid, u.firstname, u.lastname, u.login,"
    . " t.token_public, t.revoked, t.date_creation as token_dt"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_tokens t"
    . "   ON t.fk_user = u.rowid AND t.entity = " . (int) $conf->entity . " AND t.revoked = 0"
    . " WHERE u.statut = 1"
    . " AND u.entity IN (0, " . (int) $conf->entity . ")"
    . " AND u.employee = 1"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp = $db->query($sql_employees);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $employees[] = $obj;
    }
    $db->free($res_emp);
}

// URL de base de la page publique de pointage
$public_url = dol_buildpath('/dolipointage/public/pointage.php', 2); // URL absolue

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', $langs->trans('MenuPointageQRCodes'), '');

print load_fiche_titre(
    $langs->trans('MenuPointageQRCodes'),
    '',
    'dolipointage@dolipointage'
);

print '<p class="opacitymedium">';
print 'Générez un QR Code personnel pour chaque employé. ';
print 'Chaque QR Code est unique et permet l\'identification automatique au pointage.';
print '</p><br>';

if (empty($employees)) {
    print info_admin('Aucun employé (utilisateur actif avec statut "Employé") trouvé. '
        . 'Vérifiez que vos utilisateurs ont bien le statut Employé dans leur fiche utilisateur.', 0, 0, 'warning');
} else {
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<td>' . $langs->trans('PointageEmploye') . '</td>';
    print '<td class="center">Statut QR Code</td>';
    print '<td class="center">Généré le</td>';
    print '<td class="center">Actions</td>';
    print '</tr>';

    foreach ($employees as $i => $emp) {
        $nom = trim($emp->firstname . ' ' . $emp->lastname) ?: $emp->login;
        $has_token = !empty($emp->token_public);

        print '<tr class="' . ($i % 2 === 0 ? 'oddeven' : 'oddeven') . '">';

        // Nom
        print '<td><b>' . dol_escape_htmltag($nom) . '</b>';
        print '<br><small class="opacitymedium">' . dol_escape_htmltag($emp->login) . '</small></td>';

        // Statut
        print '<td class="center">';
        if ($has_token) {
            print '<span class="badge badge-success">' . $langs->trans('QRCodeActif') . '</span>';
        } else {
            print '<span class="badge badge-warning">' . $langs->trans('QRCodeAucun') . '</span>';
        }
        print '</td>';

        // Date génération
        print '<td class="center">';
        if ($has_token && $emp->token_dt) {
            print dol_print_date($db->jdate($emp->token_dt), 'dayhour');
        } else {
            print '—';
        }
        print '</td>';

        // Actions
        print '<td class="center">';

        // Bouton générer / regénérer
        $btn_label = $has_token ? '🔄 &nbsp;Regénérer' : '🆕 &nbsp;Générer';
        print '<a href="' . $_SERVER['PHP_SELF'] . '?action=generate&fk_user=' . (int) $emp->rowid . '"'
            . ' class="butAction" style="margin:2px;"'
            . ' onclick="return confirm(\'Générer un nouveau QR Code pour ' . dol_escape_js($nom) . ' ?\');">'
            . $btn_label . '</a>';

        // Bouton afficher le QR Code
        if ($has_token) {
            $qr_url = $public_url . '?t=' . urlencode($emp->token_public);
            print ' <a href="#" class="butActionNew" style="margin:2px;"'
                . ' onclick="showQR(\'' . dol_escape_js($qr_url) . '\', \'' . dol_escape_js($nom) . '\'); return false;">'
                . '📱 &nbsp;Afficher QR</a>';

            // Bouton révoquer
            print ' <a href="' . $_SERVER['PHP_SELF'] . '?action=revoke&fk_user=' . (int) $emp->rowid . '"'
                . ' class="butActionDelete" style="margin:2px;"'
                . ' onclick="return confirm(\'Révoquer le QR Code de ' . dol_escape_js($nom) . ' ?\');">'
                . '🚫 &nbsp;Révoquer</a>';
        }

        print '</td>';
        print '</tr>';
    }

    print '</table>';
}

// ── Modal d'affichage du QR Code ──────────────────────────────────────
print '<div id="qr-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%;'
    . ' background:rgba(0,0,0,0.7); z-index:9999; align-items:center; justify-content:center;">';
print '<div style="background:#fff; border-radius:16px; padding:32px; text-align:center; max-width:420px; margin:auto;">';
print '<h3 id="qr-modal-name" style="margin-bottom:20px;color:#1B3A6B;"></h3>';
print '<div id="qr-container"></div>';
print '<p id="qr-url-display" style="font-size:11px;color:#888;margin-top:12px;word-break:break-all;"></p>';
print '<br>';
print '<button onclick="closeQR()" class="button">Fermer</button>';
print ' &nbsp; ';
print '<button onclick="printQR()" class="button button-save">🖨️ Imprimer</button>';
print '</div></div>';

llxFooter();
$db->close();
?>
<script src="https://cdnjs.cloudflare.com/ajax/libs/qrcodejs/1.0.0/qrcode.min.js"></script>
<script>
var currentQRUrl = '';

function showQR(url, nom) {
    currentQRUrl = url;
    document.getElementById('qr-modal-name').textContent = nom;
    document.getElementById('qr-url-display').textContent = url;

    var container = document.getElementById('qr-container');
    container.innerHTML = '';
    new QRCode(container, {
        text: url,
        width: 240,
        height: 240,
        colorDark: '#000000',
        colorLight: '#ffffff',
        correctLevel: QRCode.CorrectLevel.H
    });
    var modal = document.getElementById('qr-modal');
    modal.style.display = 'flex';
}

function closeQR() {
    document.getElementById('qr-modal').style.display = 'none';
    document.getElementById('qr-container').innerHTML = '';
}

function printQR() {
    var win = window.open('', '_blank');
    var name = document.getElementById('qr-modal-name').textContent;
    var img = document.querySelector('#qr-container img');
    if (!img) return;
    win.document.write(
        '<html><head><title>QR Code — ' + name + '</title>'
        + '<style>body{font-family:Arial,sans-serif;text-align:center;padding:40px;}'
        + 'h2{margin-bottom:20px;} p{color:#666;font-size:12px;}</style></head><body>'
        + '<h2>' + name + '</h2>'
        + '<img src="' + img.src + '" style="width:280px;height:280px;">'
        + '<p>Scannez ce QR Code pour pointer votre présence</p>'
        + '</body></html>'
    );
    win.document.close();
    win.focus();
    setTimeout(function(){ win.print(); }, 500);
}

// Fermer le modal en cliquant en dehors
document.getElementById('qr-modal').addEventListener('click', function(e) {
    if (e.target === this) closeQR();
});
</script>
