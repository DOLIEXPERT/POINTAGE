<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Export CSV de la synthèse mensuelle, tous employés
 *
 * Une ligne par employé pour le mois demandé : jours planifiés, heures
 * théoriques et réalisées, solde, absences, congés, retards, dépassements.
 *
 * URL : pointage/export_csv.php?filter_month=7&filter_year=2026
 *
 * Les chiffres sont produits par getRecapMensuel(), la MÊME méthode que le
 * tableau de bord et le récapitulatif mensuel : un export qui recalculerait de
 * son côté finirait par diverger des écrans.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))       { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))    { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php')) { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))      { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$filter_month = (int) (GETPOST('filter_month', 'int') ?: date('m'));
$filter_year  = (int) (GETPOST('filter_year',  'int') ?: date('Y'));
if ($filter_month < 1 || $filter_month > 12) { $filter_month = (int) date('m'); }
if ($filter_year  < 2000 || $filter_year > 2100) { $filter_year = (int) date('Y'); }

$date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $filter_month, 1, $filter_year));

// ─────────────────────────────────────────────────────────────────────
// EMPLOYÉS — même périmètre que le tableau de bord
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname, u.login"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
    . " WHERE u.statut = 1 AND u.employee = 1"
    . " AND u.entity IN (0," . (int) $conf->entity . ")"
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp   = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

// ─────────────────────────────────────────────────────────────────────
// POINTAGES DU MOIS — une seule requête, puis distribution par employé
// ─────────────────────────────────────────────────────────────────────
$sql_ev = "SELECT e.fk_user, e.type_pointage, e.section,"
    . " e.pointage_dt, e.is_anomaly, e.anomaly_type, e.corrected"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity = " . (int) $conf->entity
    . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape($date_start) . "' AND '" . $db->escape($date_end) . "'"
    . " AND e.corrected = 0"
    . " AND e.deleted = 0"
    . " ORDER BY e.fk_user, e.pointage_dt ASC";

$res_ev     = $db->query($sql_ev);
$all_events = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $all_events[$obj->fk_user][$ymd][] = $obj;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// CALCUL
// ─────────────────────────────────────────────────────────────────────
$moteur = new DolipointageEvent($db);
$lignes = [];
$totaux = ['planifies' => 0, 'theo' => 0, 'reel' => 0, 'abs' => 0, 'conges' => 0, 'ret' => 0, 'sup' => 0];

foreach ($employees as $emp) {
    $uid   = (int) $emp->rowid;
    $recap = $moteur->getRecapMensuel(
        $uid, $filter_month, $filter_year,
        isset($all_events[$uid]) ? $all_events[$uid] : []
    );

    $solde = $recap['total_minutes'] - $recap['total_theorique'];

    $lignes[] = [
        trim($emp->firstname . ' ' . $emp->lastname),
        $emp->login,
        $recap['nb_jours_planifies'],
        dolipointage_format_duration($recap['total_theorique']),
        dolipointage_format_duration($recap['total_minutes']),
        ($solde < 0 ? '-' : '+') . dolipointage_format_duration(abs($solde)),
        $recap['nb_absences'],
        $recap['nb_conges'],
        $recap['nb_retards'],
        dolipointage_format_duration($recap['nb_heures_sup']),
        // Les mêmes valeurs en minutes : un tableur ne sait pas additionner « 6h 42min ».
        $recap['total_theorique'],
        $recap['total_minutes'],
        $solde,
    ];

    $totaux['planifies'] += $recap['nb_jours_planifies'];
    $totaux['theo']      += $recap['total_theorique'];
    $totaux['reel']      += $recap['total_minutes'];
    $totaux['abs']       += $recap['nb_absences'];
    $totaux['conges']    += $recap['nb_conges'];
    $totaux['ret']       += $recap['nb_retards'];
    $totaux['sup']       += $recap['nb_heures_sup'];
}

// ─────────────────────────────────────────────────────────────────────
// SORTIE CSV
// ─────────────────────────────────────────────────────────────────────
$mois_fr = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
            'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
$nom_fichier = sprintf('dolipointage_synthese_%04d-%02d.csv', $filter_year, $filter_month);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $nom_fichier . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');

// BOM UTF-8 : sans lui, Excel affiche « MÉCANO » au lieu de « MECANO ».
fwrite($out, "\xEF\xBB\xBF");

// Point-virgule : séparateur attendu par Excel en configuration française.
$sep = ';';

fputcsv($out, ['DoliPointage — synthèse ' . $mois_fr[$filter_month] . ' ' . $filter_year], $sep);
fputcsv($out, ['Généré le ' . dol_print_date(dol_now(), 'dayhour')], $sep);
fputcsv($out, [], $sep);

fputcsv($out, [
    'Employé', 'Login', 'Jours planifiés', 'Heures théoriques', 'Heures réalisées',
    'Solde', 'Absences', 'Jours de congé', 'Retards', 'Dépassements cumulés',
    'Théorique (min)', 'Réalisé (min)', 'Solde (min)',
], $sep);

foreach ($lignes as $l) { fputcsv($out, $l, $sep); }

$solde_total = $totaux['reel'] - $totaux['theo'];
fputcsv($out, [
    'TOTAL', '', $totaux['planifies'],
    dolipointage_format_duration($totaux['theo']),
    dolipointage_format_duration($totaux['reel']),
    ($solde_total < 0 ? '-' : '+') . dolipointage_format_duration(abs($solde_total)),
    $totaux['abs'], $totaux['conges'], $totaux['ret'],
    dolipointage_format_duration($totaux['sup']),
    $totaux['theo'], $totaux['reel'], $solde_total,
], $sep);

fclose($out);
$db->close();
