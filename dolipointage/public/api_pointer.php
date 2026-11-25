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
$sql = "SELECT b.fk_user, b.revoked, u.firstname, u.lastname, u.statut,"
    . " u.employee, c.concerne_pointage"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_badges b"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = b.fk_user"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = b.fk_user AND c.entity = " . (int) $conf->entity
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

// ── 4bis. Le périmètre du pointage ───────────────────────────────────
//
// Sans ce contrôle, un badge enrôlé pour un compte hors périmètre créait de
// VRAIS pointages, stockés en base et invisibles sur tous les écrans — qui
// filtrent tous sur le périmètre. Le salarié badgeait, croyait avoir pointé,
// et ses heures n'existaient nulle part. De la donnée fantôme sur le chemin
// de la paie : le pire des deux défauts, parce qu'il ne se voit pas.
//
// Refuser est plus honnête qu'accepter. Un badge qui ne sert plus doit le
// dire : celui qui n'obtient rien va voir son chef, et le problème se
// découvre le jour même au lieu du jour de la paie.
//
// Même définition du périmètre que partout ailleurs — NULL ou 1 le laisse
// dedans, seul un 0 explicite l'en sort.
$hors_perimetre = ((int) $b->employee !== 1)
    || ($b->concerne_pointage !== null && (int) $b->concerne_pointage === 0);

if ($hors_perimetre) {
    // ── LA TRACE ─────────────────────────────────────────────────────
    //
    // Sur le badge lui-même, et non dans un journal. Devant un « j'ai badgé,
    // pourtant », on ouvre l'écran Badges NFC — pas un fichier sur le serveur.
    //
    // Le journal ne pouvait pas porter cela. dol_syslog() n'écrit que si le
    // module « Journaux et traces de Debug » est actif ; il est éteint en
    // production et doit le rester. Et même actif sur gestion-backup, avec un
    // seuil laissant passer LOG_WARNING, le fichier est resté vide après deux
    // refus le 29/08 — on ignore encore pourquoi. Une trace dont on découvre
    // après coup qu'elle n'écrivait rien ne répond à personne.
    //
    // ÉCRASÉE, jamais empilée : deux colonnes qui ne grossissent pas.
    //
    // COALESCE et non « + 1 » seul : additionner à NULL rend NULL, et le
    // compteur resterait vide indéfiniment. Le premier refus doit écrire 1.
    $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_badges"
        . " SET refus_perimetre_dt = '" . $db->idate(dol_now()) . "',"
        . "     refus_perimetre_nb = COALESCE(refus_perimetre_nb, 0) + 1"
        . " WHERE uid_hex = '" . $db->escape($uid) . "'"
        . " AND entity = " . (int) $conf->entity);

    // Conservé en appoint, pour qui active le module le temps d'un diagnostic.
    // Ce n'est PAS la trace, voir ci-dessus.
    dol_syslog('DoliPointage : badge présenté par un compte hors périmètre du pointage'
        . ' — fk_user=' . $fk_user . ' (' . $nom . '), uid=' . $uid
        . '. Aucun pointage enregistré.', LOG_WARNING);

    // Aucun POINTAGE n'est créé, et rien n'entre dans la file d'enrôlement :
    // le badge est connu, il n'a rien à faire parmi les badges à enrôler. La
    // seule écriture est la trace ci-dessus, sur la ligne du badge — elle ne
    // produit aucune heure et n'entre dans aucun calcul.
    //
    // Le nom est renvoyé, comme sur un pointage réussi. Il dit à celui qui est
    // devant le lecteur qu'il a bien été reconnu, et que le refus porte sur son
    // compte et non sur son badge — « Badge non reconnu » l'enverrait chercher
    // une panne de matériel.
    //
    // Et le message dit ce qui le concerne, pas la règle : « hors périmètre »
    // ne veut rien dire pour qui n'a pas lu le paramétrage.
    reply(200, [
        'ok'      => false,
        'status'  => 'OUT_OF_SCOPE',
        'user'    => $nom,
        'message' => 'Pointage non suivi pour ce compte',
    ]);
}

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