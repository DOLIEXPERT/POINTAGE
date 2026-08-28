<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Gestion des congés et absences justifiées — DOLIPOINTAGE
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
$langs->loadLangs(['dolipointage@dolipointage']);

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }

$action  = GETPOST('action', 'aZ09');
$congeid = GETPOST('congeid', 'int');

// Types de congés
$types_conge = [
    'CP'        => ['label' => 'Congés payés'],
    'RTT'       => ['label' => 'RTT'],
    'MALADIE'   => ['label' => 'Maladie'],
    'FORMATION' => ['label' => 'Formation'],
    'AUTRE'     => ['label' => 'Autre'],
];

// ─────────────────────────────────────────────────────────────────────
// ACTIONS
// ─────────────────────────────────────────────────────────────────────
if ($action === 'create' && $user->hasRight('dolipointage', 'corriger')) {
    $fk_user_target = GETPOST('fk_user',    'int');
    $date_debut     = GETPOST('date_debut', 'alphanohtml');
    $date_fin       = GETPOST('date_fin',   'alphanohtml');
    $type_conge     = GETPOST('type_conge', 'aZ');
    $motif          = GETPOST('motif',      'alphanohtml');

    $error = 0;
    if ($fk_user_target <= 0)                             { $error++; setEventMessages('Employé obligatoire.', null, 'errors'); }
    if (empty($date_debut) || empty($date_fin))           { $error++; setEventMessages('Dates obligatoires.', null, 'errors'); }
    if (!empty($date_debut) && !empty($date_fin) && $date_fin < $date_debut) { $error++; setEventMessages('La date de fin est avant la date de début.', null, 'errors'); }
    if (!array_key_exists($type_conge, $types_conge))     { $error++; setEventMessages('Type invalide.', null, 'errors'); }

    // Le périmètre, vérifié PAR LE SERVEUR et pas seulement par le sélecteur.
    // Retirer un nom d'une liste déroulante n'empêche personne de poster son
    // identifiant : c'est le refus serveur qui protège, la liste ne fait que
    // guider. Onze tentatives d'écriture forgées ont été refusées en recette,
    // celle-ci ne doit pas faire exception.
    if (!$error && $fk_user_target > 0) {
        $sql_chk = "SELECT u.rowid FROM " . MAIN_DB_PREFIX . "user u"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
            . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
            . " WHERE u.rowid = " . (int)$fk_user_target
            . " AND u.statut = 1 AND u.employee = 1"
            . " AND u.entity IN (0, " . (int)$conf->entity . ")"
            . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
            . " LIMIT 1";
        $res_chk = $db->query($sql_chk);
        if (!$res_chk || $db->num_rows($res_chk) === 0) {
            $error++;
            // Le message nomme la conséquence, pas la règle : « hors périmètre »
            // ne dit rien à qui n'a pas lu le paramétrage.
            setEventMessages('Cet employé est hors du périmètre du pointage : un congé'
                . ' saisi pour lui ne retirerait aucune journée de son horaire théorique.'
                . ' Réintégrez-le dans Paramètres employés si le congé doit compter.',
                null, 'errors');
        }
        if ($res_chk) { $db->free($res_chk); }
    }

    if (!$error) {
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_conges"
            . " (entity, fk_user, date_debut, date_fin, type_conge, motif, statut, fk_cree_par, date_creation)"
            . " VALUES ("
            . (int)$conf->entity . ","
            . (int)$fk_user_target . ","
            . "'" . $db->escape($date_debut) . "',"
            . "'" . $db->escape($date_fin)   . "',"
            . "'" . $db->escape($type_conge) . "',"
            . ($motif ? "'" . $db->escape($motif) . "'" : "NULL") . ","
            . "'valide',"
            . (int)$user->id . ","
            . "'" . $db->idate(dol_now()) . "')";
        if ($db->query($sql)) {
            setEventMessages('Congé enregistré.', null, 'mesgs');
        } else {
            setEventMessages('Erreur : ' . $db->lasterror(), null, 'errors');
        }
    }
    header('Location: ' . $_SERVER['PHP_SELF']); exit;
}

if ($action === 'annuler' && $congeid > 0 && $user->hasRight('dolipointage', 'corriger')) {
    $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_conges"
        . " SET statut='annule', fk_valide_par=" . (int)$user->id
        . " WHERE rowid=" . $congeid . " AND entity=" . (int)$conf->entity);
    setEventMessages('Congé annulé.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']); exit;
}

if ($action === 'supprimer' && $congeid > 0 && $user->hasRight('dolipointage', 'corriger')) {
    $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_conges"
        . " WHERE rowid=" . $congeid . " AND entity=" . (int)$conf->entity);
    setEventMessages('Congé supprimé.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']); exit;
}

// ─────────────────────────────────────────────────────────────────────
// FILTRES
// ─────────────────────────────────────────────────────────────────────
$filter_user = GETPOST('filter_user', 'int');

// Le mois n'est plus obligatoire : 0 = toute l'année. Un congé d'été n'est
// visible qu'en juillet et août, ce qui rendait l'écran vide onze mois sur
// douze et donnait l'impression qu'aucun congé n'était enregistré.
// L'année accepte 0 à son tour = tout l'historique, ce qui permet de sortir
// la liste complète d'un employé en le choisissant dans la liste déroulante.
$filter_month = GETPOSTISSET('filter_month') ? (int) GETPOST('filter_month', 'int') : 0;
$filter_year  = GETPOSTISSET('filter_year')  ? (int) GETPOST('filter_year',  'int') : (int) date('Y');

if ($filter_year <= 0) {
    $date_start = null;                                   // tout l'historique
    $date_end   = null;
} elseif ($filter_month >= 1 && $filter_month <= 12) {
    $date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
    $date_end   = date('Y-m-t', mktime(0, 0, 0, $filter_month, 1, $filter_year));
} else {
    $filter_month = 0;
    $date_start   = sprintf('%04d-01-01', $filter_year);
    $date_end     = sprintf('%04d-12-31', $filter_year);
}

// Années réellement présentes en base, pour ne pas proposer des années vides
// ni masquer un congé saisi hors de la fenêtre courante.
$an_min = (int) date('Y');
$an_max = (int) date('Y');
$res_an = $db->query("SELECT MIN(YEAR(date_debut)) AS mn, MAX(YEAR(date_fin)) AS mx"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_conges"
    . " WHERE entity = " . (int) $conf->entity);
if ($res_an) {
    $o_an = $db->fetch_object($res_an);
    if ($o_an && $o_an->mn) { $an_min = min($an_min, (int) $o_an->mn); }
    if ($o_an && $o_an->mx) { $an_max = max($an_max, (int) $o_an->mx); }
    $db->free($res_an);
}
$an_max = max($an_max, (int) date('Y') + 1);

// ─────────────────────────────────────────────────────────────────────
// DONNÉES
// ─────────────────────────────────────────────────────────────────────
$sql_c = "SELECT c.rowid, c.fk_user, c.date_debut, c.date_fin,"
    . " c.type_conge, c.motif, c.statut, c.date_creation,"
    . " u.firstname, u.lastname,"
    . " cr.firstname as cr_firstname, cr.lastname as cr_lastname,"
    . " DATEDIFF(c.date_fin, c.date_debut)+1 as nb_jours,"
    // Ce congé sera-t-il pris en compte par le calcul ? La réponse tient à
    // l'employé, pas au congé : le moteur ne lit que les employés du périmètre.
    // Un congé saisi pour quelqu'un qui n'y est pas reste en base, reste
    // affiché — mais ne retire aucune journée de son théorique.
    //
    // On le calcule ici plutôt que de masquer la ligne. Cacher un congé
    // enregistré serait pire que l'afficher : il existe, quelqu'un l'a saisi,
    // et il redeviendra effectif si l'employé revient dans le périmètre.
    . " CASE WHEN u.statut = 1 AND u.employee = 1"
    . "       AND u.entity IN (0, " . (int)$conf->entity . ")"
    . "       AND (uc.concerne_pointage IS NULL OR uc.concerne_pointage = 1)"
    . "      THEN 1 ELSE 0 END AS dans_perimetre"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_conges c"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user u  ON u.rowid  = c.fk_user"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user cr ON cr.rowid = c.fk_cree_par"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config uc"
    . "   ON uc.fk_user = c.fk_user AND uc.entity = " . (int)$conf->entity
    . " WHERE c.entity = " . (int)$conf->entity;

// Sans borne de date, on sort tout l'historique : c'est le mode « liste
// complète », utile employé par employé.
if ($date_start !== null) {
    $sql_c .= " AND ("
        . "   (c.date_debut BETWEEN '" . $db->escape($date_start) . "' AND '" . $db->escape($date_end) . "')"
        . "   OR (c.date_fin BETWEEN '" . $db->escape($date_start) . "' AND '" . $db->escape($date_end) . "')"
        . "   OR (c.date_debut <= '" . $db->escape($date_start) . "' AND c.date_fin >= '" . $db->escape($date_end) . "')"
        . " )";
}
if ($filter_user > 0) $sql_c .= " AND c.fk_user = " . (int)$filter_user;
$sql_c .= " ORDER BY c.date_debut DESC, u.lastname ASC";

$res_c  = $db->query($sql_c);
$conges = [];
if ($res_c) {
    while ($obj = $db->fetch_object($res_c)) { $conges[] = $obj; }
    $db->free($res_c);
}

// DEUX LISTES, ET C'EST VOULU.
//
// Celle-ci sert au FILTRE de la liste : tous les employés, périmètre ou non.
// La restreindre empêcherait de retrouver les congés d'un employé qu'on vient
// d'en sortir — cacher une donnée réelle vaut pire que l'afficher, et c'est le
// même raisonnement que sur la liste des pointages.
//
// $employees_perimetre, plus bas, sert au FORMULAIRE D'AJOUT : on ne restreint
// que l'écriture. Un congé saisi hors périmètre ne compterait jamais, et
// l'écran l'acceptait sans rien dire.
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
    . " WHERE u.statut=1 AND u.employee=1 AND u.entity IN (0,".(int)$conf->entity.")"
    . " ORDER BY u.lastname ASC";
$res_emp = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

// Le périmètre du pointage — la même définition que dans les neuf autres
// écrans du module. C'est cette liste, et elle seule, que propose l'ajout.
$sql_per = "SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
    . " WHERE u.statut=1 AND u.employee=1 AND u.entity IN (0,".(int)$conf->entity.")"
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY u.lastname ASC";
$res_per = $db->query($sql_per);
$employees_perimetre = [];
if ($res_per) {
    while ($obj = $db->fetch_object($res_per)) { $employees_perimetre[] = $obj; }
    $db->free($res_per);
}

$mois_fr = ['','Janvier','Février','Mars','Avril','Mai','Juin',
            'Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
            

function cgAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Congés & Absences — DOLIPOINTAGE', '');

print load_fiche_titre('Congés & Absences justifiées', '', 'dolipointage@dolipointage');

print <<<CSS
<style>
.cg-page{padding:4px 0 32px}
.cg-section{font-size:15px;font-weight:600;color:#000000;margin:0 0 16px}
.cg-divider{height:1px;background:#ebebeb;margin:28px 0}

/* Formulaire */
.cg-form-card{border:1px solid #e5e7eb;border-radius:10px;padding:20px 24px;margin-bottom:28px;background:#fafafa}
.cg-form-grid{display:flex;gap:12px;flex-wrap:wrap;align-items:flex-end}
.cg-field{display:flex;flex-direction:column;gap:5px}
.cg-field label{font-size:12px;color:#555;font-weight:500}
.cg-field select,.cg-field input[type=date],.cg-field input[type=text]{font-size:13px;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111;height:34px}
.cg-field input[type=text]{height:34px}
.cg-field-wide{flex:1;min-width:200px}
.cg-btn-save{font-size:13px;padding:6px 18px;border-radius:6px;background:#7c5cbf;color:#fff;border:none;cursor:pointer;height:34px;white-space:nowrap}
.cg-btn-save:hover{background:#6a4daa}

/* Filtres */
.cg-filters{display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:20px}
.cg-filters label{font-size:13px;color:#555}
.cg-filters select{font-size:13px;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111;height:34px}
.cg-btn-filter{font-size:13px;padding:6px 16px;border-radius:6px;background:#7c5cbf;color:#fff;border:none;cursor:pointer;height:34px}
.cg-btn-filter:hover{background:#6a4daa}
.cg-sep{width:1px;height:24px;background:#e5e7eb;flex-shrink:0}

/* Tableau */
.cg-table-wrap{border:1px solid #e5e7eb;border-radius:10px;overflow:hidden}
.cg-table{width:100%;border-collapse:collapse;table-layout:fixed}
.cg-table thead tr{background:#f9fafb}
.cg-table th{font-size:14px;font-weight:500;color:#555;text-transform:uppercase;letter-spacing:.5px;padding:10px 16px;border-bottom:1px solid #e5e7eb}
.cg-table th.c{text-align:center}
.cg-table th.r{text-align:right}
.cg-table tbody tr{border-bottom:1px solid #f3f4f6}
.cg-table tbody tr:last-child{border-bottom:none}
.cg-table tbody tr:hover{background:#fafafa}
.cg-table tbody tr.annule{opacity:.4}
.cg-table tbody tr.annule td{text-decoration:line-through;text-decoration-color:#aaa}
.cg-table td{font-size:13px;padding:11px 16px;color:#111;vertical-align:middle}
.cg-table td.c{text-align:center}
.cg-table td.r{text-align:right}
.cg-emp-cell{display:flex;align-items:center;gap:9px}
.cg-av{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
.cg-type{display:inline-flex;align-items:center;gap:6px;font-size:12px;padding:3px 10px;border-radius:20px;border:1px solid #e5e7eb;background:#f9fafb;color:#374151;white-space:nowrap}
.cg-type-dot{width:7px;height:7px;border-radius:50%;flex-shrink:0}
.cg-dot-cp{background:#7c3aed}
.cg-dot-rtt{background:#d97706}
.cg-dot-mal{background:#2563eb}
.cg-dot-for{background:#16a34a}
.cg-dot-aut{background:#9ca3af}
.cg-statut-ok{display:inline-flex;align-items:center;gap:4px;font-size:12px;padding:3px 10px;border-radius:20px;background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.cg-statut-ann{display:inline-flex;align-items:center;gap:4px;font-size:12px;padding:3px 10px;border-radius:20px;background:#f9fafb;color:#9ca3af;border:1px solid #e5e7eb}
.cg-muted{font-size:12px;color:#555}
.cg-actions{display:flex;gap:6px;justify-content:flex-end;align-items:center}
.cg-btn-ann{font-size:12px;padding:4px 12px;border:1px solid #fecaca;border-radius:6px;background:#fff;color:#b91c1c;cursor:pointer;text-decoration:none;white-space:nowrap}
.cg-btn-ann:hover{background:#fef2f2}
.cg-btn-del{font-size:12px;padding:4px 9px;border:1px solid #e5e7eb;border-radius:6px;background:#fff;color:#9ca3af;cursor:pointer;text-decoration:none}
.cg-btn-del:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.cg-empty{text-align:center;padding:48px 20px;font-size:14px;color:#aaa}
/* Congé enregistré pour un employé hors périmètre : il existe, il ne compte pas */
.cg-mark{font-size:11px;font-weight:700;color:#92400e;background:#fffbeb;
         border:1px solid #fde68a;border-radius:9px;padding:2px 8px;white-space:nowrap}
</style>
CSS;

print '<div class="cg-page">';

// ── Section 1 : Formulaire d'ajout ────────────────────────────────────
if ($user->hasRight('dolipointage', 'corriger')) {
    print '<div class="cg-section">Déclarer un congé ou une absence</div>';
    print '<div class="cg-form-card">';
    print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'">';
    print '<input type="hidden" name="token"  value="'.newToken().'">';
    print '<input type="hidden" name="action" value="create">';
    print '<div class="cg-form-grid">';

    // Employé
    print '<div class="cg-field">';
    print '<label>Employé <span style="color:#b91c1c">*</span></label>';
    print '<select name="fk_user" required style="min-width:170px;">';
    print '<option value="">— Choisir —</option>';
    // Le périmètre, et non tous les employés : un congé saisi pour quelqu'un
    // hors périmètre ne retirerait aucune journée de son théorique, le calcul
    // ne le lisant pas. L'écran l'acceptait sans rien dire.
    foreach ($employees_perimetre as $emp) {
        $nom = trim($emp->firstname.' '.$emp->lastname);
        $sel = ($filter_user == $emp->rowid) ? ' selected' : '';
        print '<option value="'.$emp->rowid.'"'.$sel.'>'.dol_escape_htmltag($nom).'</option>';
    }
    print '</select></div>';

    // Type
    print '<div class="cg-field">';
    print '<label>Type <span style="color:#b91c1c">*</span></label>';
    print '<select name="type_conge" required style="min-width:140px;">';
    foreach ($types_conge as $code => $t) {
        print '<option value="'.$code.'">'.dol_escape_htmltag($t['label']).'</option>';
    }
    print '</select></div>';

    // Date début
    print '<div class="cg-field">';
    print '<label>Du <span style="color:#b91c1c">*</span></label>';
    print '<input type="date" name="date_debut" required value="'.date('Y-m-d').'">';
    print '</div>';

    // Date fin
    print '<div class="cg-field">';
    print '<label>Au <span style="color:#b91c1c">*</span></label>';
    print '<input type="date" name="date_fin" required value="'.date('Y-m-d').'">';
    print '</div>';

    // Motif
    print '<div class="cg-field cg-field-wide">';
    print '<label>Motif (optionnel)</label>';
    print '<input type="text" name="motif" placeholder="Ex : congés d\'été, arrêt maladie…" maxlength="255">';
    print '</div>';

    // Bouton
    print '<div class="cg-field">';
    print '<label style="visibility:hidden">.</label>';
    print '<button type="submit" class="butAction" style="font-size:14px;padding:6px 14px;">Enregistrer</button>';
    print '</div>';

    print '</div>'; // .cg-form-grid
    print '</form>';
    print '</div>'; // .cg-form-card
}

print '<div class="cg-divider"></div>';

// ── Section 2 : Liste des congés ──────────────────────────────────────
// Titre calé sur la sélection : l'utilisateur doit lire ce qu'il regarde.
if ($filter_year <= 0)          { $periode_label = 'tout l\'historique'; }
elseif ($filter_month >= 1)     { $periode_label = $mois_fr[$filter_month] . ' ' . $filter_year; }
else                            { $periode_label = 'année ' . $filter_year; }

$nb_jours_total = 0;
foreach ($conges as $c_tot) {
    if ($c_tot->statut !== 'annule') { $nb_jours_total += (int) $c_tot->nb_jours; }
}

print '<div class="cg-section">Congés enregistrés — ' . dol_escape_htmltag($periode_label);
if (!empty($conges)) {
    print ' <span style="font-weight:400;color:#666;font-size:13px;">('
        . count($conges) . ' ligne' . (count($conges) > 1 ? 's' : '')
        . ' · ' . $nb_jours_total . ' jour' . ($nb_jours_total > 1 ? 's' : '') . ')</span>';
}
print '</div>';

// Filtres liste
print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" style="display:contents;">';
print '<div class="cg-filters">';
print '<label>Période</label>';
print '<select name="filter_month">';
print '<option value="0"' . ($filter_month == 0 ? ' selected' : '') . '>— Toute l\'année —</option>';
for ($m = 1; $m <= 12; $m++) {
    $sel = ($m == $filter_month) ? ' selected' : '';
    print '<option value="'.$m.'"'.$sel.'>'.dol_escape_htmltag($mois_fr[$m]).'</option>';
}
print '</select>';
print '<select name="filter_year">';
print '<option value="0"' . ($filter_year <= 0 ? ' selected' : '') . '>— Toutes les années —</option>';
for ($y = $an_min; $y <= $an_max; $y++) {
    $sel = ($y == $filter_year) ? ' selected' : '';
    print '<option value="'.$y.'"'.$sel.'>'.$y.'</option>';
}
print '</select>';
print '<div class="cg-sep"></div>';
print '<label>Employé</label>';
print '<select name="filter_user" style="min-width:150px;">';
print '<option value="0">— Tous —</option>';
foreach ($employees as $emp) {
    $nom = trim($emp->firstname.' '.$emp->lastname);
    $sel = ($filter_user == $emp->rowid) ? ' selected' : '';
    print '<option value="'.$emp->rowid.'"'.$sel.'>'.dol_escape_htmltag($nom).'</option>';
}
print '</select>';
print '<button type="submit" class="butAction" style="font-size:14px;padding:6px 14px;">Filtrer</button>';
print '</div>';
print '</form>';

// Tableau
if (empty($conges)) {
    print '<div class="cg-empty">Aucun congé enregistré sur cette période'
        . ($filter_user > 0 ? ' pour cet employé' : '')
        . '.' . ($filter_year > 0 ? ' Choisissez « Toutes les années » pour voir tout l\'historique.' : '')
        . '</div>';
} else {
    // Map dot classes
    $dot_map = ['CP'=>'cg-dot-cp','RTT'=>'cg-dot-rtt','MALADIE'=>'cg-dot-mal','FORMATION'=>'cg-dot-for','AUTRE'=>'cg-dot-aut'];

    print '<div class="cg-table-wrap">';
    print '<table class="cg-table">';
    print '<colgroup>';
    print '<col style="width:20%"><col style="width:14%"><col style="width:11%">';
    print '<col style="width:11%"><col style="width:8%"><col style="width:13%">';
    print '<col style="width:10%"><col style="width:13%"><col style="width:14%">';
    print '</colgroup>';
    print '<thead><tr>';
    print '<th>Employé</th>';
    print '<th class="c">Type</th>';
    print '<th class="c">Du</th>';
    print '<th class="c">Au</th>';
    print '<th class="c">Durée</th>';
    print '<th>Motif</th>';
    print '<th class="c">Statut</th>';
    print '<th class="c">Saisi par</th>';
    print '<th class="r">Actions</th>';
    print '</tr></thead><tbody>';

    foreach ($conges as $cg) {
        $nom    = trim($cg->firstname.' '.$cg->lastname) ?: 'Employé #'.$cg->fk_user;
        $cr_nom = trim($cg->cr_firstname.' '.$cg->cr_lastname);
        $annule = ($cg->statut === 'annule');
        $type   = $types_conge[$cg->type_conge] ?? $types_conge['AUTRE'];
        $dot    = $dot_map[$cg->type_conge] ?? 'cg-dot-aut';

        // Initiales
        $parts    = array_filter(explode(' ', $nom));
        $initials = '';
        foreach (array_slice(array_values($parts), 0, 2) as $p) $initials .= strtoupper(substr($p, 0, 1));

        $tr_class = $annule ? ' class="annule"' : '';
        print '<tr'.$tr_class.'>';

        // Employé
        print '<td><div class="cg-emp-cell">';
        $av_bg = cgAvatarBg($cg->firstname ?? '', $cg->lastname ?? '');
print '<div class="cg-av" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>';
        print dol_escape_htmltag($nom);
        // Le congé est là, il ne compte pas, et l'écran le dit. Ces lignes ne
        // sont plus créables depuis le 28/08 — celles qui restent sont
        // antérieures, ou concernent un employé sorti du périmètre depuis.
        if (empty($cg->dans_perimetre)) {
            print ' <span class="cg-mark" title="Cet employé est hors du périmètre du pointage.'
                . ' Ce congé reste enregistré, mais il ne retire aucune journée de son horaire'
                . ' théorique. Il redeviendra effectif s\'il réintègre le périmètre.">'
                . 'ne compte pas</span>';
        }
        print '</div></td>';

        // Type
        print '<td class="c">';
        print '<span class="cg-type">';
        print '<span class="cg-type-dot '.dol_escape_htmltag($dot).'"></span>';
        print dol_escape_htmltag($type['label']);
        print '</span></td>';

        // Dates
        $ts_debut = strtotime($cg->date_debut . ' 00:00:00');
        $ts_fin   = strtotime($cg->date_fin   . ' 00:00:00');
        print '<td class="c">'.dol_print_date($ts_debut, 'day').'</td>';
        print '<td class="c">'.dol_print_date($ts_fin,   'day').'</td>';

        // Durée
        print '<td class="c"><span class="cg-duree">'.((int)$cg->nb_jours).' j</span></td>';

        // Motif
        $motif_txt = $cg->motif ?: '';
        $motif_display = $motif_txt ? (strlen($motif_txt) > 30 ? substr($motif_txt, 0, 30).'…' : $motif_txt) : '—';
        print '<td><span class="'.($motif_txt ? '' : 'cg-muted').'"';
        if ($motif_txt && strlen($motif_txt) > 30) print ' title="'.dol_escape_htmltag($motif_txt).'"';
        print '>'.dol_escape_htmltag($motif_display).'</span></td>';

        // Statut
        print '<td class="c">';
        if ($annule) {
            print '<span class="cg-statut-ann">Annulé</span>';
        } else {
            print '<span class="cg-statut-ok">Valide</span>';
        }
        print '</td>';

        // Saisi par
        print '<td class="c"><span class="cg-muted">'.dol_escape_htmltag($cr_nom).'</span></td>';

        // Actions
        print '<td class="r"><div class="cg-actions">';
        if (!$annule && $user->hasRight('dolipointage', 'corriger')) {
            print '<a href="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?action=annuler&congeid='.$cg->rowid.'"'
                . ' class="butActionDelete" style="font-size:13px;padding:6px 14px;"'
                . ' onclick="return confirm(\'Annuler ce congé ?\');">Annuler</a>';
        }
        if ($user->hasRight('dolipointage', 'corriger')) {
            print '<a href="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'?action=supprimer&congeid='.$cg->rowid.'"'
                . ' class="butActionDelete" style="font-size:14px;padding:6px 14px;"'
                . ' onclick="return confirm(\'Supprimer définitivement ?\');">&#128465;</a>';
        }
        print '</div></td>';

        print '</tr>';
    }

    print '</tbody></table></div>';
}

print '</div>'; // .cg-page

llxFooter();
$db->close();