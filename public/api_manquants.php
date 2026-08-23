<?php
/* Copyright (C) 2026 DOLIEXPERT
 * API publique — Employés sans pointage de sortie
 * Appelée par n8n chaque soir pour envoyer une alerte WhatsApp
 *
 * URL : dolipointage/public/api_manquants.php?key=VOTRE_CLE_SECRETE
 * Retourne : JSON avec la liste des employés sans sortie
 */

define('NOCSRFCHECK', 1);
define('NOTOKENRENEWAL', 1);
define('NOREQUIREMENU', 1);
define('NOREQUIREHTML', 1);
define('NOREQUIREAJAX', 1);
define('NOLOGIN', 1);

$res = 0;
if (!$res && file_exists('../../../../main.inc.php')) { $res = @include '../../../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))    { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))       { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res) { http_response_code(500); die(json_encode(['error' => 'Configuration introuvable'])); }

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// ─────────────────────────────────────────────────────────────────────
// VÉRIFICATION DE LA CLÉ SECRÈTE
// ─────────────────────────────────────────────────────────────────────
$key_provided = GETPOST('key', 'alphanohtml');
$key_secret   = getDolGlobalString('DOLIPOINTAGE_API_KEY', '');

// Filet : Dolibarr 22 chiffre au repos les const dont le nom contient "KEY".
// getDolGlobalString ne déchiffre pas automatiquement, on s'en charge ici.
if (strpos($key_secret, 'dolcrypt:') === 0 && function_exists('dolDecrypt')) {
    $key_secret = dolDecrypt($key_secret);
}

if (empty($key_secret) || $key_provided !== $key_secret) {
    http_response_code(403);
    die(json_encode(['error' => 'Clé API invalide ou non configurée']));
}

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$today    = date('Y-m-d');
$date_req = GETPOST('date', 'alpha') ?: $today; // permet de tester sur une date passée

// Libellés des sections, dans l'ordre d'affichage souhaité. Le nombre de
// sections n'est PAS lu ici : la cadence dépend désormais du planning de chaque
// employé, et ce sont ses pointages du jour qui disent la forme réelle de sa
// journée. Une entrée sans sortie est une sortie manquante, que l'employé
// travaille en journée continue ou en deux services.
$labels_section = ['UNIQUE' => 'Journée', 'MATIN' => 'Matin', 'APREM' => 'Après-midi'];

// ─────────────────────────────────────────────────────────────────────
// RÉCUPÉRATION DES EMPLOYÉS ACTIFS
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname,"
    . " COALESCE(c.heure_entree_matin, '08:00:00') as heure_entree_matin,"
    . " COALESCE(c.heure_entree_aprem, '13:30:00') as heure_entree_aprem"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
    . " WHERE u.statut = 1 AND u.employee = 1"
    . " AND u.entity IN (0, " . (int)$conf->entity . ")"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp   = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $employees[] = $obj;
    }
    $db->free($res_emp);
}

// ─────────────────────────────────────────────────────────────────────
// RÉCUPÉRATION DES POINTAGES DU JOUR
// ─────────────────────────────────────────────────────────────────────
$sql_ev = "SELECT e.fk_user, e.type_pointage, e.section, e.pointage_dt"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity = " . (int)$conf->entity
    . " AND DATE(e.pointage_dt) = '" . $db->escape($date_req) . "'"
    . " AND e.corrected = 0"
    // Un pointage supprimé ne déclenche plus d'alerte de sortie manquante.
    . " AND e.deleted = 0"
    . " ORDER BY e.fk_user, e.pointage_dt ASC";

$res_ev    = $db->query($sql_ev);
$pointages = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $section = $obj->section;
        $type    = $obj->type_pointage;
        $uid     = (int)$obj->fk_user;
        $ts      = $db->jdate($obj->pointage_dt);
        $pointages[$uid][$section][$type] = $ts;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// ANALYSE — DÉTECTION DES SORTIES MANQUANTES
// ─────────────────────────────────────────────────────────────────────
$manquants = [];

foreach ($employees as $emp) {
    $uid  = (int)$emp->rowid;
    $nom  = trim($emp->firstname . ' ' . $emp->lastname);
    $evs  = $pointages[$uid] ?? [];

    $problemes = [];

    foreach ($labels_section as $section => $libelle) {
        $ts_in  = $evs[$section]['IN']  ?? null;
        $ts_out = $evs[$section]['OUT'] ?? null;

        if ($ts_in && !$ts_out) {
            $problemes[] = [
                'section' => $libelle,
                'type'    => 'SORTIE_MANQUANTE',
                'entree'  => date('H:i', $ts_in),
            ];
        }
    }

    if (!empty($problemes)) {
        $manquants[] = [
            'nom'       => $nom,
            'uid'       => $uid,
            'problemes' => $problemes,
        ];
    }
}

// ─────────────────────────────────────────────────────────────────────
// RÉPONSE JSON
// ─────────────────────────────────────────────────────────────────────
$societe = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Atelier');

// Le jeton Telegram et l'identifiant de conversation ne sont PLUS renvoyés.
// Ils l'étaient pour épargner un réglage à l'automate externe, ce qui revenait
// à livrer le bot à quiconque détient la clé de cette API — la même clé que
// celle stockée dans la flash de la pointeuse, récupérable en démontant le
// boîtier. L'envoi de l'alerte se fait désormais côté serveur, par le travail
// planifié « DoliPointage — contrôle des sorties manquantes ».
echo json_encode([
    'date'      => $date_req,
    'societe'   => $societe,
    'total'     => count($manquants),
    'manquants' => $manquants,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

$db->close();