<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Liste des pointages avec correction manuelle
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');
$langs->loadLangs(['dolipointage@dolipointage']);

if (!$user->hasRight('dolipointage', 'lire')) { accessforbidden(); }

$action  = GETPOST('action', 'aZ09');
$eventid = GETPOST('eventid', 'int');

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Correction manuelle
// ─────────────────────────────────────────────────────────────────────
if ($action === 'corriger' && $user->hasRight('dolipointage', 'corriger')) {
    $motif        = GETPOST('motif', 'alphanohtml');
    $nouveau_type = GETPOST('nouveau_type', 'aZ');
    $nouvelle_dt  = GETPOST('nouvelle_dt', 'alphanohtml');

    if (empty($motif)) {
        setEventMessages('Le motif de correction est obligatoire.', null, 'errors');
    } elseif (!in_array($nouveau_type, ['IN', 'OUT'])) {
        setEventMessages('Type de pointage invalide.', null, 'errors');
    } elseif (empty($nouvelle_dt)) {
        setEventMessages('La date/heure est obligatoire.', null, 'errors');
    } else {
        $pointageEvent = new DolipointageEvent($db);
        // Conversion datetime-local → format BDD
        $nouvelle_dt_sql = str_replace('T', ' ', $nouvelle_dt) . ':00';
        $result = $pointageEvent->corriger($eventid, $nouveau_type, $nouvelle_dt_sql, $motif, $user->id);
        if ($result > 0) {
            setEventMessages('Correction enregistrée avec succès (événement #' . $result . ').', null, 'mesgs');
        } else {
            setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
        }
    }
    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . GETPOST('filter_user', 'int')
        . '&filter_date=' . GETPOST('filter_date', 'alphanohtml'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// FILTRES
// ─────────────────────────────────────────────────────────────────────
$filter_user = GETPOST('filter_user', 'int');
$filter_date = GETPOST('filter_date', 'alphanohtml') ?: dol_print_date(dol_now(), '%Y-%m-%d');
$filter_anomaly = GETPOST('filter_anomaly', 'int');

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — Pointages selon filtres
// ─────────────────────────────────────────────────────────────────────
$sql = "SELECT e.rowid, e.fk_user, e.pointage_dt, e.type_pointage, e.section,"
     . " e.is_anomaly, e.anomaly_type, e.corrected,"
     . " e.fk_corrected_by, e.correction_note, e.correction_dt,"
     . " e.ip_address,"
     . " u.firstname, u.lastname,"
     . " uc.firstname as corr_firstname, uc.lastname as corr_lastname"
     . " FROM "     . MAIN_DB_PREFIX . "dolipointage_events e"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "user u  ON u.rowid  = e.fk_user"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "user uc ON uc.rowid = e.fk_corrected_by"
     . " WHERE e.entity = " . (int)$conf->entity
     . " AND (DATE(e.pointage_dt) = '" . $db->escape($filter_date) . "' OR (e.anomaly_type = 'SORTIE_MANQUANTE' AND e.date_creation LIKE '" . $db->escape($filter_date) . "%'))";

if ($filter_user > 0) {
    $sql .= " AND e.fk_user = " . (int)$filter_user;
}
if ($filter_anomaly) {
    $sql .= " AND e.is_anomaly = 1";
}

$sql .= " ORDER BY e.pointage_dt DESC";

$res_events = $db->query($sql);
$events = [];
if ($res_events) {
    while ($obj = $db->fetch_object($res_events)) { $events[] = $obj; }
    $db->free($res_events);
}

// Liste des employés pour le filtre
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
    . " WHERE u.statut=1 AND u.employee=1 AND u.entity IN (0," . (int)$conf->entity . ")"
    . " ORDER BY u.lastname ASC";
$res_emp = $db->query($sql_emp);
$list_emp = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $list_emp[$obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
    }
    $db->free($res_emp);
}

function listAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Liste des pointages — DOLIPOINTAGE', '');

print '<style>
.list-emp-cell{display:flex;align-items:center;gap:9px}
.list-av{width:26px;height:26px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
</style>';

print load_fiche_titre('Liste des pointages', '', 'dolipointage@dolipointage');

// ── Filtres ───────────────────────────────────────────────────────────
print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" class="nobottompadding">';
print '<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:16px;">';

// Filtre date
print '<div>';
print '<label style="font-weight:bold;margin-right:6px;">Date :</label>';
print '<input type="date" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '" class="flat">';
print '</div>';

// Filtre employé
print '<div>';
print '<label style="font-weight:bold;margin-right:6px;">Employé :</label>';
print '<select name="filter_user" class="flat minwidth150">';
print '<option value="0">— Tous —</option>';
foreach ($list_emp as $uid => $uname) {
    print '<option value="' . $uid . '"' . ($filter_user == $uid ? ' selected' : '') . '>'
        . dol_escape_htmltag($uname) . '</option>';
}
print '</select>';
print '</div>';

// Filtre anomalies
print '<div style="display:flex;align-items:center;gap:6px;">';
print '<input type="checkbox" name="filter_anomaly" value="1" id="cb_anomaly"' . ($filter_anomaly ? ' checked' : '') . ' class="flat">';
print '<label for="cb_anomaly">Anomalies uniquement</label>';
print '</div>';

print '<input type="submit" class="button" value="Filtrer">';

// Navigation jour précédent / suivant
$ts_date    = strtotime($filter_date);
$date_prev  = date('Y-m-d', $ts_date - 86400);
$date_next  = date('Y-m-d', $ts_date + 86400);
$date_today = date('Y-m-d');
print '<div style="display:flex;gap:6px;margin-left:auto;">';
print '<a href="?filter_date=' . $date_prev . '&filter_user=' . $filter_user . '" class="button small">◀ Jour préc.</a>';
print '<a href="?filter_date=' . $date_today . '&filter_user=' . $filter_user . '" class="button small">Aujourd\'hui</a>';
if ($filter_date < $date_today) {
    print '<a href="?filter_date=' . $date_next . '&filter_user=' . $filter_user . '" class="button small">Jour suiv. ▶</a>';
}
print '</div>';
print '</div>';
print '</form>';

// ── Résumé du jour ────────────────────────────────────────────────────
$nb_total    = count($events);
$nb_anomalies = count(array_filter($events, fn($e) => $e->is_anomaly && !$e->corrected));
$nb_corriges  = count(array_filter($events, fn($e) => $e->corrected));

print '<div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;">';
$stats = [
    ['label' => 'Pointages',  'val' => $nb_total,     'color' => '#1B3A6B'],
    ['label' => 'Anomalies',  'val' => $nb_anomalies,  'color' => $nb_anomalies > 0 ? '#c0392b' : '#1E7A45'],
    ['label' => 'Corrigés',   'val' => $nb_corriges,   'color' => '#E07B20'],
];
foreach ($stats as $s) {
    print '<div style="background:#f8f8f8;border-left:4px solid ' . $s['color'] . ';'
        . 'border-radius:6px;padding:10px 16px;min-width:120px;">';
    print '<div style="font-size:24px;font-weight:700;color:' . $s['color'] . '">' . $s['val'] . '</div>';
    print '<div style="font-size:13px;color:#666">' . $s['label'] . '</div>';
    print '</div>';
}
print '</div>';

// ── Tableau des pointages ─────────────────────────────────────────────
if (empty($events)) {
    print '<div class="opacitymedium" style="text-align:center;padding:40px;">'
        . 'Aucun pointage enregistré pour ce jour.</div>';
} else {
    print '<div class="div-table-responsive">';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<td>Employé</td>';
    print '<td class="center">Heure</td>';
    print '<td class="center">Type</td>';
    print '<td class="center">Section</td>';
    print '<td class="center">Statut</td>';
    print '<td class="center">IP</td>';
    print '<td class="center">Actions</td>';
    print '</tr>';

    foreach ($events as $i => $ev) {
        $nom = trim($ev->firstname . ' ' . $ev->lastname) ?: 'Employé #' . $ev->fk_user;
        $ts  = $db->jdate($ev->pointage_dt);

        // Couleur de la ligne
        $row_style = '';
        if ($ev->corrected) {
            $row_style = 'style="opacity:.55;text-decoration:line-through;"';
        } elseif ($ev->is_anomaly) {
            $row_style = 'style="background:#fff0f0;"';
        }

        print '<tr class="oddeven" ' . $row_style . '>';

        // Employé
        // Employé
$parts    = array_filter(explode(' ', $nom));
$initials = '';
foreach (array_slice(array_values($parts), 0, 2) as $p) {
    $initials .= strtoupper(mb_substr($p, 0, 1, 'UTF-8'));
}
$av_bg = listAvatarBg($ev->firstname ?? '', $ev->lastname ?? '');
print '<td>';
print '<div class="list-emp-cell">';
print '<div class="list-av" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>';
print '<b>'.dol_escape_htmltag($nom).'</b>';
print '</div>';
print '</td>';

        // Heure
        print '<td class="center">';
        if (empty($ev->pointage_dt) || $ev->pointage_dt === null) {
            print '<span class="opacitymedium">—</span>';
        } else {
            print dol_print_date($ts, 'hour');
        }
        print '</td>';

        // Type
        print '<td class="center">' . dolipointage_type_label($ev->type_pointage) . '</td>';

        // Section
        print '<td class="center">' . dolipointage_section_label($ev->section) . '</td>';

        // Statut
        print '<td class="center">';
        if ($ev->corrected) {
            $corr_nom = trim($ev->corr_firstname . ' ' . $ev->corr_lastname);
            print '<span class="badge" style="background:#e8e8e8;color:#555" '
                . 'title="Corrigé par ' . dol_escape_htmltag($corr_nom) . ' — ' . $ev->correction_note . '">'
                . 'Corrigé</span>';
        } elseif ($ev->is_anomaly) {
            $labels = [
                'DOUBLE_IN'         => 'Double entrée',
                'NO_IN'             => 'Sans entrée',
                'HEURE_INCOHERENTE' => 'Heure incohérente',
                'RETARD'            => 'Retard',
                'SECTION_MANQUANTE' => 'Section manquante',
            ];
            $anom_label = $labels[$ev->anomaly_type] ?? $ev->anomaly_type;
            print '<span class="badge badge-danger" title="' . dol_escape_htmltag($anom_label) . '">' . $anom_label . '</span>';
        } else {
            print '<span class="badge badge-success">OK</span>';
        }
        print '</td>';

        // IP
        print '<td class="center"><small class="opacitymedium">' . dol_escape_htmltag($ev->ip_address ?: '—') . '</small></td>';

        // Actions
        print '<td class="center">';
        if (!$ev->corrected && $user->hasRight('dolipointage', 'corriger')) {
            print '<a href="#" class="butAction" style="font-size:12px;padding:4px 8px;"'
                . ' onclick="openCorrection(' . $ev->rowid . ',\'' . dol_escape_js(dol_print_date($ts, 'dayrfc')) . '\','
                . '\'' . $ev->type_pointage . '\','
                . '\'' . dol_escape_js($nom) . '\'); return false;">'
                . 'Corriger</a>';
        }
        if ($ev->corrected && $ev->correction_note) {
            print '<span class="opacitymedium" style="font-size:11px;display:block;margin-top:2px;">'
                . dol_escape_htmltag(substr($ev->correction_note, 0, 40)) . (strlen($ev->correction_note) > 40 ? '…' : '')
                . '</span>';
        }
        print '</td>';

        print '</tr>';
    }
    print '</table>';
    print '</div>';
}

// ── Modal de correction ───────────────────────────────────────────────
print '<div id="modal-correction" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
    . 'background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;">';
print '<div style="background:#fff;border-radius:16px;padding:28px;max-width:460px;width:90%;margin:20px;">';
print '<h3 id="modal-title" style="margin-bottom:16px;color:#1B3A6B;">Corriger un pointage</h3>';

print '<form id="formCorrection" method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token"       value="' . newToken() . '">';
print '<input type="hidden" name="action"      value="corriger">';
print '<input type="hidden" name="eventid"     id="modal-eventid"     value="">';
print '<input type="hidden" name="filter_user" value="' . (int)$filter_user . '">';
print '<input type="hidden" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '">';

print '<table class="border centpercent">';

// Type
print '<tr><td style="width:40%"><b>Type de pointage</b></td><td>';
print '<select name="nouveau_type" id="modal-type" class="flat minwidth150">';
print '<option value="IN">Entrée</option>';
print '<option value="OUT">Sortie</option>';
print '</select>';
print '</td></tr>';

// Date/heure
print '<tr><td><b>Date et heure</b></td><td>';
print '<input type="datetime-local" name="nouvelle_dt" id="modal-dt" class="flat" style="width:200px">';
print '</td></tr>';

// Motif (obligatoire)
print '<tr><td><b>Motif <span style="color:red">*</span></b></td><td>';
print '<input type="text" name="motif" id="modal-motif" class="flat minwidth200"'
    . ' placeholder="Ex: Oubli de pointage, erreur de saisie…" maxlength="500">';
print '</td></tr>';

print '</table>';
print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeCorrection()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotif()">Enregistrer la correction</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

llxFooter();
$db->close();
?>
<script>
function openCorrection(id, date, type, nom) {
    document.getElementById('modal-eventid').value = id;
    document.getElementById('modal-title').textContent = 'Corriger le pointage de ' + nom;
    document.getElementById('modal-type').value = type;
    // Pré-remplit la date/heure avec la date du filtre + heure courante
    var now = new Date();
    var h = String(now.getHours()).padStart(2,'0');
    var m = String(now.getMinutes()).padStart(2,'0');
    document.getElementById('modal-dt').value = date + 'T' + h + ':' + m;
    document.getElementById('modal-motif').value = '';
    var modal = document.getElementById('modal-correction');
    modal.style.display = 'flex';
    setTimeout(function(){ document.getElementById('modal-motif').focus(); }, 100);
}
function closeCorrection() {
    document.getElementById('modal-correction').style.display = 'none';
}
function checkMotif() {
    if (!document.getElementById('modal-motif').value.trim()) {
        alert('Le motif de correction est obligatoire.');
        return false;
    }
    return true;
}
// Fermer en cliquant hors du modal
document.getElementById('modal-correction').addEventListener('click', function(e) {
    if (e.target === this) closeCorrection();
});
</script>