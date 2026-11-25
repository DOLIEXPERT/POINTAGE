<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Export CSV
 *
 * DEUX EXPORTS DANS UN SEUL FICHIER
 *
 *   sans fk_user  → la synthèse du mois, une ligne par employé
 *   avec fk_user  → le détail d'un employé, une ligne par jour et un
 *                   sous-total par semaine
 *
 * Le second est le pendant du récapitulatif PDF : mêmes journées, mêmes
 * chiffres, mêmes sous-totaux — demande du client du 26/08, « export PDF ou CSV,
 * laisser le choix possible ».
 *
 * URL : pointage/export_csv.php?filter_month=7&filter_year=2026[&fk_user=12][&format=centiemes]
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
$fk_user_seul = (int) GETPOST('fk_user', 'int');
$format       = (GETPOST('format', 'alpha') === 'centiemes') ? 'centiemes' : 'hm';

if ($filter_month < 1 || $filter_month > 12) { $filter_month = (int) date('m'); }
if ($filter_year  < 2000 || $filter_year > 2100) { $filter_year = (int) date('Y'); }

$date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $filter_month, 1, $filter_year));

$mois_fr  = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
             'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
$jours_fr = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

// Le libellé de la colonne dit dans quelle unité on lit. Sans lui, « 6,70 » et
// « 6h 42min » se ressemblent assez pour qu'on additionne l'un en croyant
// l'autre.
$unite = ($format === 'centiemes') ? ' (centièmes)' : '';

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

// Un identifiant hors périmètre ne donne rien : on ne fabrique pas un document
// pour un compte que le tableau de bord ne montre pas. C'est le constat 4.16,
// que le récapitulatif porte encore et qu'on n'ouvre pas ici.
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
    // pointages du mois voisin. Les clés surnuméraires sont sans effet sur
    // getRecapMensuel(), qui ne lit que les dates de son mois.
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
// EN-TÊTE COMMUNE
// ─────────────────────────────────────────────────────────────────────
$suffixe = ($fk_user_seul > 0)
    ? '_' . preg_replace('/[^a-z0-9]+/i', '-', $employees[0]->login)
    : '';
$nom_fichier = sprintf('dolipointage_%s%s_%04d-%02d.csv',
    ($fk_user_seul > 0 ? 'detail' : 'synthese'), $suffixe, $filter_year, $filter_month);

header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $nom_fichier . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'w');

// BOM UTF-8 : sans lui, Excel affiche « MÉCANO » au lieu de « MECANO ».
fwrite($out, "\xEF\xBB\xBF");

// Point-virgule, et pas la virgule : c'est le séparateur décimal français, et
// le format « centièmes » l'utilise. Une virgule de colonne couperait 6,70 en
// deux cellules.
$sep = ';';

fputcsv($out, ['DoliPointage — '
    . ($fk_user_seul > 0
        ? 'détail de ' . trim($employees[0]->firstname . ' ' . $employees[0]->lastname)
        : 'synthèse')
    . ' — ' . $mois_fr[$filter_month] . ' ' . $filter_year], $sep);
fputcsv($out, ['Généré le ' . dol_print_date(dol_now(), 'dayhour')], $sep);
fputcsv($out, ['Durées exprimées en ' . ($format === 'centiemes'
    ? 'centièmes d\'heure (1,50 = 1h30)' : 'heures et minutes')], $sep);

// La règle d'arrondi, écrite DANS le fichier. Elle explique par avance un écart
// que quelqu'un finira par constater en additionnant lui-même la colonne.
if ($format === 'centiemes') {
    fputcsv($out, ['Les totaux sont calculés en minutes puis convertis une seule fois.'
        . ' Additionner les valeurs converties peut donner quelques minutes d\'écart.'], $sep);
}
fputcsv($out, [], $sep);

// ─────────────────────────────────────────────────────────────────────
// EXPORT 1 — LE DÉTAIL D'UN EMPLOYÉ, JOUR PAR JOUR
// ─────────────────────────────────────────────────────────────────────
if ($fk_user_seul > 0) {

    $recap = $moteur->getRecapMensuel($fk_user_seul, $filter_month, $filter_year,
        isset($all_events[$fk_user_seul]) ? $all_events[$fk_user_seul] : []);

    fputcsv($out, [
        'Jour', 'Date', 'Prévu', 'Réalisé' . $unite, 'Théorique' . $unite,
        'Écart' . $unite, 'Statut', 'Réalisé (min)', 'Théorique (min)', 'Écart (min)',
    ], $sep);

    // Sous-totaux hebdomadaires, comme sur le récapitulatif PDF. Les semaines
    // découpent le mois exactement : leur somme fait le total du mois, et une
    // semaine à cheval n'apparaît que pour ses journées de ce mois-ci.
    // Les tranches, calculées avant la première ligne de semaine : la fermeture
    // de semaine y lit le texte déjà écrit, mentions comprises.
    $tranches = dolipointage_tranches(
        $recap['days'],
        $moteur->minutesSemainesACheval($fk_user_seul, $filter_year, $filter_month,
            isset($all_events[$fk_user_seul]) ? $all_events[$fk_user_seul] : []),
        sprintf('%04d-%02d', $filter_year, $filter_month)
    );

    $sem_cle   = null;
    $sem_min   = 0;
    $sem_theo  = 0;
    $sem_jours = 0;

    // La ligne de semaine portait le seul réalisé et laissait cinq colonnes
    // vides. Remarque du client : « les totaux (différences d'heures)
    // n'apparaissent pas dans les sous-totaux ». On remplit les colonnes qui
    // existent, on n'en ajoute pas.
    //
    // Le théorique suit la règle du mois — ni les journées à venir, ni les
    // congés pris, ni les jours fériés chômés — sans quoi la somme des semaines
    // ne ferait plus le total. L'omission des fériés a été mesurée le
    // 12/11/2026, sur le classeur Excel qui portait la même.
    $ligne_semaine = function ($cle, $min, $theo, $jours) use ($out, $sep, $format, $tranches) {
        $fin   = date('Y-m-d', strtotime('sunday this week', strtotime($cle)));
        $ecart = $min - $theo;
        // Les tranches de cette semaine, dans la colonne du statut, libre sur
        // une ligne de sous-total. Le texte vient de la bibliothèque : il dit
        // « tranches portées sur décembre 2026 » quand la semaine est à cheval
        // et rattachée à l'autre mois.
        $tr_sem = isset($tranches['semaines'][$cle]['court']) ? $tranches['semaines'][$cle]['court'] : '';
        fputcsv($out, [
            'Semaine',
            'du ' . date('d/m/Y', strtotime($cle)) . ' au ' . date('d/m/Y', strtotime($fin)),
            ($jours < 7 ? 'à cheval — ' . $jours . ' jour' . ($jours > 1 ? 's' : '') . ' sur ce mois' : ''),
            dolipointage_format_duree($min,  $format),
            dolipointage_format_duree($theo, $format),
            ($ecart < 0 ? '-' : '+') . dolipointage_format_duree(abs($ecart), $format),
            $tr_sem,
            $min, $theo, $ecart,
        ], $sep);
    };

    foreach ($recap['days'] as $ymd => $j) {
        $lundi = date('Y-m-d', strtotime('monday this week', strtotime($ymd)));

        if ($sem_cle !== null && $lundi !== $sem_cle) {
            $ligne_semaine($sem_cle, $sem_min, $sem_theo, $sem_jours);
            $sem_min = 0; $sem_theo = 0; $sem_jours = 0;
        }
        $sem_cle  = $lundi;
        $sem_min += (int) $j['minutes'];

        $est_conge = (!empty($j['conge']) && (int) $j['minutes'] === 0);
        $est_ferie = (($j['statut'] ?? '') === 'ferie_chome');
        if (empty($j['futur']) && !empty($j['planifie']) && !$est_conge && !$est_ferie) {
            $sem_theo += (int) $j['theorique'];
        }
        $sem_jours++;

        $prevu = [];
        foreach ($j['creneaux'] as $c) { $prevu[] = $c['debut'] . '-' . $c['fin']; }

        // « hors_suivi » passe avant : la journée n'a plus de planning, elle
        // serait sinon exportée comme un simple repos et le fichier tairait
        // que le module ne mesurait pas encore.
        //
        // Puis « hors_planning », décision du client le 07/09/2026 : « la
        // colonne Statut existe et porte present, retard, repos ; on y ajoute
        // la valeur, sans mise en forme. C'est un fichier de calcul, pas un
        // rapport. » Elle ne se pose que si la personne a pointé — sans quoi
        // tous les dimanches du fichier la porteraient.
        //
        // À CONNAÎTRE : la valeur est EXCLUSIVE. Une journée hors planning ET
        // en retard sort « hors_planning », pas « retard ». Le retard reste
        // lisible dans la colonne Écart et dans le total « x abs. / y ret. ».
        // Une seconde colonne les garderait tous les deux ; elle décalerait le
        // fichier, et D-03 dit déjà ce que coûte un décalage de colonnes.
        $statut = ($j['statut'] === 'hors_suivi')
            ? 'hors_suivi'
            : ((!$j['planifie'] && $j['minutes'] == 0) ? 'repos' : $j['statut']);

        if ($statut !== 'hors_suivi' && !empty($j['paires'])) {
            $np_csv = $moteur->journeeNonPrevue($fk_user_seul, $ymd);
            if ($np_csv !== null) {
                $statut = 'hors_planning';
            }
        }

        fputcsv($out, [
            $jours_fr[$j['dow']],
            date('d/m/Y', strtotime($ymd)),
            implode(' + ', $prevu),
            dolipointage_format_duree((int) $j['minutes'], $format),
            dolipointage_format_duree((int) $j['theorique'], $format),
            (($j['ecart_jour'] < 0) ? '-' : '+') . dolipointage_format_duree(abs((int) $j['ecart_jour']), $format),
            $statut,
            (int) $j['minutes'], (int) $j['theorique'], (int) $j['ecart_jour'],
        ], $sep);
    }

    // La dernière semaine, que la boucle n'a pas eu l'occasion de clore.
    if ($sem_cle !== null) {
        $ligne_semaine($sem_cle, $sem_min, $sem_theo, $sem_jours);
    }

    $solde = $recap['total_minutes'] - $recap['total_theorique'];
    fputcsv($out, [], $sep);
    // ── Les deux lignes des jours fériés ────────────────────────────────
    //
    // Elles sont SOUS le détail et AVANT le total, là où un comptable les
    // cherche. Elles paraissent même à zéro : une ligne absente ne se remarque
    // pas, et c'est la seconde qui appellera un traitement de paie le jour où
    // un salarié aura travaillé un jour de fermeture.
    //
    // Le module ne majore rien et ne dit pas ce qui est payé. Il montre.
    // ── LES TRANCHES DU MOIS ────────────────────────────────────────────
    //
    // Somme des tranches de chaque semaine civile, et non un découpage du total
    // du mois : 150 h sur un mois ne sont pas 115 h au-delà de 35.
    $tr_mois = $tranches['mois'];
    $tr_lib  = dolipointage_tranches_libelles();
    // La base des trois tranches, et SON VRAI NOM : ce total ne compte que les
    // semaines rattachées à ce mois, journées du mois voisin comprises. Il peut
    // dépasser le réalisé du mois. Sans cette ligne, les trois suivantes ne se
    // vérifient contre rien.
    fputcsv($out, ['Heures des semaines rattachées à ce mois', '', '',
        dolipointage_format_duree((int) $tr_mois['minutes'], $format),
        '', '', '',
        (int) $tr_mois['minutes'], '', '',
    ], $sep);
    foreach (['c25', 's25', 's50'] as $tr_cle) {
        fputcsv($out, [$tr_lib[$tr_cle], '', '',
            dolipointage_format_duree((int) $tr_mois[$tr_cle], $format),
            '', '', '',
            (int) $tr_mois[$tr_cle], '', '',
        ], $sep);
    }
    // La mention du rattachement, seulement les mois concernés. Dans un CSV
    // elle occupe une ligne à elle : un commentaire en pied de fichier ne se
    // lit pas dans un tableur, une ligne au milieu des chiffres se lit.
    $tr_mention = dolipointage_tranches_mention($tranches);
    if ($tr_mention !== '') {
        fputcsv($out, [$tr_mention, '', '', '', '', '', '', '', '', ''], $sep);
    }
    fputcsv($out, ['Heures fériées chômées PAYÉES', '', '',
        dolipointage_format_duree((int) ($recap['minutes_feries_chomees_payees'] ?? 0), $format),
        '', '', ((int) ($recap['nb_feries_chomes_payes'] ?? 0)) . ' jour(s)',
        (int) ($recap['minutes_feries_chomees_payees'] ?? 0), '', '',
    ], $sep);
    fputcsv($out, ['Heures fériées chômées NON PAYÉES', '', '',
        dolipointage_format_duree((int) ($recap['minutes_feries_chomees_non_payees'] ?? 0), $format),
        '', '', ((int) ($recap['nb_feries_chomes_non_payes'] ?? 0)) . ' jour(s)',
        (int) ($recap['minutes_feries_chomees_non_payees'] ?? 0), '', '',
    ], $sep);
    fputcsv($out, ['Heures fériées travaillées', '', '',
        dolipointage_format_duree((int) ($recap['minutes_feries_travaillees'] ?? 0), $format),
        '', '', '',
        (int) ($recap['minutes_feries_travaillees'] ?? 0), '', '',
    ], $sep);
    fputcsv($out, [], $sep);
    fputcsv($out, [
        'TOTAL', $mois_fr[$filter_month] . ' ' . $filter_year, '',
        dolipointage_format_duree($recap['total_minutes'], $format),
        dolipointage_format_duree($recap['total_theorique'], $format),
        ($solde < 0 ? '-' : '+') . dolipointage_format_duree(abs($solde), $format),
        $recap['nb_absences'] . ' abs. / ' . $recap['nb_retards'] . ' ret.',
        $recap['total_minutes'], $recap['total_theorique'], $solde,
    ], $sep);

    fclose($out);
    $db->close();
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// EXPORT 2 — LA SYNTHÈSE DU MOIS, UNE LIGNE PAR EMPLOYÉ
// ─────────────────────────────────────────────────────────────────────
$lignes = [];
$totaux = ['planifies' => 0, 'theo' => 0, 'reel' => 0, 'abs' => 0, 'conges' => 0, 'ret' => 0, 'sup' => 0];

foreach ($employees as $emp) {
    $uid   = (int) $emp->rowid;
    $recap = $moteur->getRecapMensuel(
        $uid, $filter_month, $filter_year,
        isset($all_events[$uid]) ? $all_events[$uid] : []
    );

    $solde = $recap['total_minutes'] - $recap['total_theorique'];

    // D'OÙ VIENT LE THÉORIQUE — la colonne qui manquait.
    //
    // Un employé sans planning est calculé contre une journée forfaitaire. Son
    // total sortait jusqu'ici identique à celui d'un employé qui a un horaire
    // réellement convenu, et rien dans le fichier ne les séparait. Sur un
    // export qui part en paie, présenter un forfait comme un « prévu » est un
    // mensonge par omission. Le récapitulatif porte cette distinction depuis le
    // 21/08 ; l'export ne l'avait pas.
    $source = 'planning';
    foreach ($recap['days'] as $j) {
        if ($j['source'] === 'repli') { $source = 'défaut'; break; }
    }

    // Les tranches de CE salarié, semaine par semaine : la colonne d'un
    // tableau ne peut pas servir d'unité de calcul. Les journées du mois voisin
    // reconstituent ses semaines à cheval.
    $tr_emp = dolipointage_tranches(
        $recap['days'],
        $moteur->minutesSemainesACheval($uid, $filter_year, $filter_month,
            isset($all_events[$uid]) ? $all_events[$uid] : []),
        sprintf('%04d-%02d', $filter_year, $filter_month)
    )['mois'];

    $lignes[] = [
        trim($emp->firstname . ' ' . $emp->lastname),
        $emp->login,
        $recap['nb_jours_planifies'],
        $source,
        dolipointage_format_duree($recap['total_theorique'], $format),
        dolipointage_format_duree($recap['total_minutes'], $format),
        ($solde < 0 ? '-' : '+') . dolipointage_format_duree(abs($solde), $format),
        $recap['nb_absences'],
        $recap['nb_conges'],
        $recap['nb_retards'],
        dolipointage_format_duree($recap['nb_heures_sup'], $format),
        // Les trois tranches hebdomadaires, cumulées sur le mois pour CE
        // salarié, précédées de leur base — faute de quoi aucune des trois ne
        // se vérifie.
        dolipointage_format_duree((int) $tr_emp['minutes'], $format),
        dolipointage_format_duree((int) $tr_emp['c25'], $format),
        dolipointage_format_duree((int) $tr_emp['s25'], $format),
        dolipointage_format_duree((int) $tr_emp['s50'], $format),
        // Les trois colonnes des jours fériés, dans le même ordre que les
        // lignes du bloc d'un employé seul : chômées payées, chômées non
        // payées, puis travaillées.
        dolipointage_format_duree((int) ($recap['minutes_feries_chomees_payees'] ?? 0), $format),
        dolipointage_format_duree((int) ($recap['minutes_feries_chomees_non_payees'] ?? 0), $format),
        dolipointage_format_duree((int) ($recap['minutes_feries_travaillees'] ?? 0), $format),
        // Les mêmes valeurs en minutes : un tableur ne sait additionner ni
        // « 6h 42min », ni une colonne de centièmes déjà arrondis.
        $recap['total_theorique'],
        $recap['total_minutes'],
        $solde,
    ];

    $totaux['planifies'] += $recap['nb_jours_planifies'];
    $totaux['theo']      += $recap['total_theorique'];
    $totaux['reel']      += $recap['total_minutes'];
    $totaux['abs']       += $recap['nb_absences'];
    $totaux['tr_min'] = ($totaux['tr_min'] ?? 0) + (int) $tr_emp['minutes'];
    $totaux['c25'] = ($totaux['c25'] ?? 0) + (int) $tr_emp['c25'];
    $totaux['s25'] = ($totaux['s25'] ?? 0) + (int) $tr_emp['s25'];
    $totaux['s50'] = ($totaux['s50'] ?? 0) + (int) $tr_emp['s50'];
    $totaux['fer_paye']  = ($totaux['fer_paye'] ?? 0) + (int) ($recap['minutes_feries_chomees_payees'] ?? 0);
    $totaux['fer_npaye'] = ($totaux['fer_npaye'] ?? 0) + (int) ($recap['minutes_feries_chomees_non_payees'] ?? 0);
    $totaux['fer_trav']  = ($totaux['fer_trav'] ?? 0) + (int) ($recap['minutes_feries_travaillees'] ?? 0);
    $totaux['conges']    += $recap['nb_conges'];
    $totaux['ret']       += $recap['nb_retards'];
    $totaux['sup']       += $recap['nb_heures_sup'];
}

fputcsv($out, [
    'Employé', 'Login', 'Jours planifiés', 'Source du théorique',
    'Heures théoriques' . $unite, 'Heures réalisées' . $unite, 'Solde' . $unite,
    'Absences', 'Jours de congé', 'Retards', 'Dépassements au planning' . $unite,
    'Heures des semaines rattachées' . $unite,
    'Contractuelles 35-39h +25%' . $unite, 'Supp. 39-43h +25%' . $unite,
    'Supp. au-dela de 43h +50%' . $unite,
    'Fériés chômés payés' . $unite, 'Fériés chômés non payés' . $unite,
    'Fériés travaillés' . $unite,
    'Théorique (min)', 'Réalisé (min)', 'Solde (min)',
], $sep);

foreach ($lignes as $l) { fputcsv($out, $l, $sep); }

$solde_total = $totaux['reel'] - $totaux['theo'];
fputcsv($out, [
    'TOTAL', '', $totaux['planifies'], '',
    dolipointage_format_duree($totaux['theo'], $format),
    dolipointage_format_duree($totaux['reel'], $format),
    ($solde_total < 0 ? '-' : '+') . dolipointage_format_duree(abs($solde_total), $format),
    $totaux['abs'], $totaux['conges'], $totaux['ret'],
    dolipointage_format_duree($totaux['sup'], $format),
    dolipointage_format_duree((int) ($totaux['tr_min'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['c25'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['s25'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['s50'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['fer_paye'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['fer_npaye'] ?? 0), $format),
    dolipointage_format_duree((int) ($totaux['fer_trav'] ?? 0), $format),
    $totaux['theo'], $totaux['reel'], $solde_total,
], $sep);

fclose($out);
$db->close();
