<?php
/* Copyright (C) 2026 DOLIEXPERT
 * API publique — Pointage par badge NFC (pointeuse DoliPointage)
 *
 * Appelée par la pointeuse ESP32 à chaque badge présenté.
 *   Méthode : POST  (application/x-www-form-urlencoded)
 *   Body    : key=<CLE_API>&uid=<UID_HEX>
 *   Réponse : JSON { ok, status, user, type, section, heure, message, event_id }
 *
 * Réutilise le métier de DolipointageEvent (getNextExpected + create) :
 * seule l'identification change — UID de badge au lieu du token QR.
 *
 * Quand un UID inconnu est présenté, l'enregistre dans la file
 * dolipointage_pending_badges pour permettre l'enrôlement en un clic
 * depuis admin/badges.php.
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
if (!$res) { http_response_code(500); die(json_encode(['ok' => false, 'status' => 'ERROR', 'message' => 'Configuration introuvable'])); }

dol_include_once('/dolipointage/class/dolipointageevent.class.php');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Helper de sortie JSON + fermeture propre de la connexion
function reply($http, $arr)
{
    global $db;
    http_response_code($http);
    echo json_encode($arr, JSON_UNESCAPED_UNICODE);
    if (is_object($db)) { $db->close(); }
    exit;
}

// ── 1. POST obligatoire (un pointage modifie l'état) ─────────────────
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    reply(405, ['ok' => false, 'status' => 'METHOD', 'message' => 'POST requis']);
}

// ── 2. Vérification de la clé — seul consommateur de DOLIPOINTAGE_API_KEY
// depuis la suppression d'api_manquants.php le 24/08/2026.
$key_provided = GETPOST('key', 'alphanohtml');
$key_secret   = getDolGlobalString('DOLIPOINTAGE_API_KEY', '');
// La constante est chiffrée au repos (nom contenant "KEY") et getDolGlobalString
// ne la déchiffre pas seul : on applique le même filet que setup.php.
if (strpos($key_secret, 'dolcrypt:') === 0 && function_exists('dolDecrypt')) {
    $key_secret = dolDecrypt($key_secret);
}
// hash_equals et non !== : la comparaison de chaînes de PHP s'arrête au premier
// caractère qui diffère, et le temps de réponse varie donc avec le nombre de
// caractères justes en tête. Qui mesure ce temps reconstruit la clé caractère
// par caractère, au lieu d'avoir à l'essayer en entier.
//
// L'écart est infime et largement masqué par le réseau : ce n'est pas l'attaque
// la plus probable ici. Mais la parade tient dans un nom de fonction, et ce
// qu'elle protège est le droit d'enregistrer des pointages. C'était SEC-05.
if (empty($key_secret) || !hash_equals($key_secret, (string) $key_provided)) {
    reply(403, ['ok' => false, 'status' => 'FORBIDDEN', 'message' => 'Clé API invalide']);
}

// ── 3. Normalisation de l'UID ────────────────────────────────────────
// Quel que soit le format envoyé (avec ':' ou espaces), on ne garde que
// l'hexa, en MAJUSCULES → format canonique identique à la table badges.
$uid = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) GETPOST('uid', 'alphanohtml')));
if ($uid === '') {
    reply(400, ['ok' => false, 'status' => 'NO_UID', 'message' => 'UID manquant']);
}

// ── 4. Résolution UID → employé ──────────────────────────────────────
$sql = "SELECT b.fk_user, b.revoked, u.firstname, u.lastname, u.statut"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_badges b"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = b.fk_user"
    . " WHERE b.uid_hex = '" . $db->escape($uid) . "'"
    . " AND b.entity = " . (int) $conf->entity . " LIMIT 1";
$resq = $db->query($sql);
if (!$resq || $db->num_rows($resq) === 0) {
    // Badge inconnu : on l'enregistre dans la file d'attente d'enrôlement.
    // UPSERT atomique : insert si absent, sinon incrémente scan_count et MAJ last_seen.
    $now_sql = $db->idate(dol_now());
    $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_pending_badges"
        . " (entity, uid_hex, first_seen, last_seen, scan_count)"
        . " VALUES (" . (int) $conf->entity . ", '" . $db->escape($uid) . "',"
        . " '" . $now_sql . "', '" . $now_sql . "', 1)"
        . " ON DUPLICATE KEY UPDATE last_seen = VALUES(last_seen),"
        . " scan_count = scan_count + 1");

    // Purge des entrées de plus d'une heure (entretien automatique, très léger).
    $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_pending_badges"
        . " WHERE entity = " . (int) $conf->entity
        . " AND last_seen < (NOW() - INTERVAL 1 HOUR)");

    reply(200, ['ok' => false, 'status' => 'UNKNOWN_BADGE', 'message' => 'Badge non reconnu']);
}
$b = $db->fetch_object($resq);
$db->free($resq);

if ((int) $b->revoked === 1) { reply(200, ['ok' => false, 'status' => 'REVOKED',  'message' => 'Badge désactivé']); }
if ((int) $b->statut  === 0) { reply(200, ['ok' => false, 'status' => 'INACTIVE', 'message' => 'Compte inactif']); }

$fk_user = (int) $b->fk_user;
$nom     = trim($b->firstname . ' ' . $b->lastname);

// ── 5. Métier réutilisé : prochain pointage attendu ──────────────────
$event    = new DolipointageEvent($db);
$expected = $event->getNextExpected($fk_user);

if ($expected['type'] === 'DONE') {
    reply(200, ['ok' => true, 'status' => 'DONE', 'user' => $nom, 'message' => 'Journée déjà complète']);
}

// ── 6. Création du pointage ──────────────────────────────────────────
$ip     = getUserRemoteIP() ?: '';
$result = $event->create($fk_user, $expected['type'], $expected['section'], $ip, 'DoliPointage-NFC/1.0');

if ($result > 0) {
    $h   = (int) date('H');
    $msg = ($expected['type'] === 'IN') ? ($h < 12 ? 'Bonne journée !' : 'Bon après-midi !') : 'Bonne soirée !';
    reply(200, [
        'ok'       => true,
        'status'   => 'POINTED',
        'user'     => $nom,
        'type'     => $expected['type'],      // IN / OUT
        'section'  => $expected['section'],   // UNIQUE / MATIN / APREM
        'label'    => $expected['label'],     // libellé FR prêt à afficher
        'heure'    => date('H:i'),
        'message'  => $msg,
        'event_id' => (int) $result,
    ]);
}

reply(200, ['ok' => false, 'status' => 'ERROR', 'message' => $event->error ?: 'Erreur serveur']);