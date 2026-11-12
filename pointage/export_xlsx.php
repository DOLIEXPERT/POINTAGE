<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Export Excel (.xlsx) des heures mensuelles
 *
 * Demande du client du 02/11/2026 : depuis le tableau de bord, un classeur
 * Excel avec
 *   - en premier onglet, la synthèse de tout le monde : prévu, réalisé et
 *     écart par employé, en heures:minutes ET en centièmes d'heure ;
 *   - puis un onglet par employé : toutes ses journées, sous-totaux
 *     hebdomadaires, total du mois.
 *
 * Sans employé choisi : tout le monde. Avec fk_user : la synthèse de cet
 * employé seul et son onglet.
 *
 * URL : pointage/export_xlsx.php?filter_month=10&filter_year=2026[&fk_user=12]
 *
 * MÊMES CHIFFRES QUE LES ÉCRANS. La collecte ci-dessous reprend celle
 * d'export_csv.php à l'identique (périmètre, requête, getRecapMensuel()). La
 * mise en page vit dans lib/dolipointage_xlsx.lib.php, qui ne calcule rien.
 *
 * Bibliothèque : le PhpSpreadsheet LIVRÉ AVEC DOLIBARR (htdocs/includes),
 * celui de l'export Excel natif. Rien à installer sur l'hébergement.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))       { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))    { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php')) { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/files.lib.php';
dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))      { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// BIBLIOTHÈQUE EXCEL — vérifiée avant tout calcul
// ─────────────────────────────────────────────────────────────────────
$pss_autoload = DOL_DOCUMENT_ROOT . '/includes/phpoffice/phpspreadsheet/src/autoloader.php';
$psr_autoload = DOL_DOCUMENT_ROOT . '/includes/Psr/autoloader.php';
if (!file_exists($pss_autoload) || !class_exists('ZipArchive')) {
    accessforbidden('Export Excel indisponible sur ce serveur : '
        . (!class_exists('ZipArchive') ? 'extension PHP « zip » absente.' : 'PhpSpreadsheet introuvable dans Dolibarr.')
        . ' Utilisez l\'export CSV.');
}

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES — mêmes règles qu'export_csv.php
// ─────────────────────────────────────────────────────────────────────
$filter_month = (int) (GETPOST('filter_month', 'int') ?: date('m'));
$filter_year  = (int) (GETPOST('filter_year',  'int') ?: date('Y'));
$fk_user_seul = (int) GETPOST('fk_user', 'int');

if ($filter_month < 1 || $filter_month > 12) { $filter_month = (int) date('m'); }
if ($filter_year  < 2000 || $filter_year > 2100) { $filter_year = (int) date('Y'); }

$date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $filter_month, 1, $filter_year));

$mois_fr = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
            'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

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
    . ($fk_user_seul > 0 ? " AND u.rowid = " . $fk_user_seul : "")
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp   = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

if ($fk_user_seul > 0 && empty($employees)) {
    accessforbidden('Cet employé n\'est pas dans le périmètre du pointage.');
}

// ─────────────────────────────────────────────────────────────────────
// POINTAGES DU MOIS — une seule requête, puis distribution par employé
// ─────────────────────────────────────────────────────────────────────
$sql_ev = "SELECT e.fk_user, e.type_pointage, e.section,"
    . " e.pointage_dt, e.is_anomaly, e.anomaly_type, e.corrected"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity = " . (int) $conf->entity
    // Sept jours de plus de chaque côté : les semaines à cheval ont besoin des
    // pointages du mois voisin pour que leurs tranches soient calculées sur la
    // semaine entière.
    . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape(date('Y-m-d', strtotime($date_start . ' -7 days'))) . "'"
    . " AND '" . $db->escape(date('Y-m-d', strtotime($date_end . ' +7 days'))) . "'"
    . " AND e.corrected = 0"
    . " AND e.deleted = 0"
    . ($fk_user_seul > 0 ? " AND e.fk_user = " . $fk_user_seul : "")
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

$moteur = new DolipointageEvent($db);

// ─────────────────────────────────────────────────────────────────────
// DONNÉES DU CLASSEUR
// ─────────────────────────────────────────────────────────────────────
$donnees = [
    'societe'   => (isset($mysoc) && !empty($mysoc->name)) ? $mysoc->name : '',
    'periode'   => $mois_fr[$filter_month] . ' ' . $filter_year,
    'genere_le' => dol_print_date(dol_now(), 'dayhour', 'tzuser'),
    'employes'  => [],
    // Les libellés des tranches, écrits une seule fois dans la bibliothèque du
    // module : les quatre documents disent les mêmes mots, au caractère près.
    'tr_libelles' => dolipointage_tranches_libelles(),
];

foreach ($employees as $emp) {
    $uid   = (int) $emp->rowid;
    $recap = $moteur->getRecapMensuel($uid, $filter_month, $filter_year,
        isset($all_events[$uid]) ? $all_events[$uid] : []);

    // Source du théorique : même règle que la synthèse CSV.
    $source = 'planning';
    foreach ($recap['days'] as $j) {
        if ($j['source'] === 'repli') { $source = 'défaut'; break; }
    }

    // Statut final de chaque jour : même règle que le détail CSV (repos,
    // hors_suivi, puis « hors_planning » quand la personne a pointé une
    // journée que son planning ne prévoyait pas).
    $statuts = [];
    foreach ($recap['days'] as $ymd => $j) {
        $statut = ($j['statut'] === 'hors_suivi')
            ? 'hors_suivi'
            : ((!$j['planifie'] && $j['minutes'] == 0) ? 'repos' : $j['statut']);
        if ($statut !== 'hors_suivi' && !empty($j['paires'])) {
            if ($moteur->journeeNonPrevue($uid, $ymd) !== null) {
                $statut = 'hors_planning';
            }
        }
        $statuts[$ymd] = $statut;
    }

    $tranches_emp = dolipointage_tranches(
        $recap['days'],
        $moteur->minutesSemainesACheval($uid, $filter_year, $filter_month,
            isset($all_events[$uid]) ? $all_events[$uid] : []),
        sprintf('%04d-%02d', $filter_year, $filter_month)
    );

    $donnees['employes'][] = [
        'nom'     => trim($emp->firstname . ' ' . $emp->lastname),
        'login'   => $emp->login,
        'source'  => $source,
        'recap'   => $recap,
        'statuts' => $statuts,
        // LES TRANCHES SONT CALCULÉES ICI, et non dans le classeur : ce
        // fichier-là ne connaît pas Dolibarr et ne calcule aucune heure. Il
        // reçoit, il met en page. Même découpage que pour les statuts
        // ci-dessus, et pour la même raison.
        'tranches' => $tranches_emp,
    ];

    // La mention du rattachement ne dépend que du calendrier, pas du salarié :
    // elle est donc la même pour tous, et le classeur la lit une seule fois.
    $donnees['tr_mention'] = dolipointage_tranches_mention($tranches_emp);
}

// ─────────────────────────────────────────────────────────────────────
// GÉNÉRATION
//
// Le PhpSpreadsheet de Dolibarr date d'avant PHP 8 : il émet des avis
// « Deprecated » à l'écriture. Inoffensifs, mais un seul avis affiché avant
// les octets du fichier suffit à le rendre illisible pour Excel. On les coupe
// le temps de la génération, on écrit dans un fichier temporaire, on vide
// toute sortie parasite, et seulement ensuite on envoie le fichier.
// ─────────────────────────────────────────────────────────────────────
$niveau_erreurs = error_reporting();
error_reporting($niveau_erreurs & ~E_DEPRECATED & ~E_USER_DEPRECATED & ~E_NOTICE & ~E_WARNING);
ob_start();

require_once $pss_autoload;
if (file_exists($psr_autoload)) { require_once $psr_autoload; }
dol_include_once('/dolipointage/lib/dolipointage_xlsx.lib.php');

$dir_tmp = !empty($conf->dolipointage->dir_temp) ? $conf->dolipointage->dir_temp : DOL_DATA_ROOT . '/dolipointage/temp';
dol_mkdir($dir_tmp);
$fichier_tmp = $dir_tmp . '/export_xlsx_' . (int) $user->id . '_' . dol_print_date(dol_now(), '%Y%m%d%H%M%S') . '_' . mt_rand(1000, 9999) . '.xlsx';

$erreur = '';
try {
    $classeur = dolipointage_xlsx_construire($donnees);
    $writer   = new \PhpOffice\PhpSpreadsheet\Writer\Xlsx($classeur);
    $writer->save($fichier_tmp);
    $classeur->disconnectWorksheets();
    unset($writer, $classeur);
} catch (\Throwable $ex) {
    $erreur = $ex->getMessage();
    dol_syslog('dolipointage export_xlsx : ' . $erreur, LOG_ERR);
}

while (ob_get_level() > 0) { ob_end_clean(); }
error_reporting($niveau_erreurs);

if ($erreur !== '' || !file_exists($fichier_tmp) || filesize($fichier_tmp) === 0) {
    @unlink($fichier_tmp);
    accessforbidden('La génération du fichier Excel a échoué' . ($erreur !== '' ? ' : ' . dol_escape_htmltag($erreur) : '.')
        . ' L\'export CSV reste disponible.');
}

// ─────────────────────────────────────────────────────────────────────
// ENVOI
// ─────────────────────────────────────────────────────────────────────
$suffixe = ($fk_user_seul > 0)
    ? '_' . preg_replace('/[^a-z0-9]+/i', '-', $employees[0]->login)
    : '';
$nom_fichier = sprintf('dolipointage_heures%s_%04d-%02d.xlsx', $suffixe, $filter_year, $filter_month);

header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
header('Content-Disposition: attachment; filename="' . $nom_fichier . '"');
header('Content-Length: ' . filesize($fichier_tmp));
header('Cache-Control: no-store');

readfile($fichier_tmp);
@unlink($fichier_tmp);
$db->close();
exit;
