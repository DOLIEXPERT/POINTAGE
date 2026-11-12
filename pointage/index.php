<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Tableau de bord DOLIPOINTAGE — Page d'accueil du module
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

// Le menu haut mène ici pour tout le monde. Un salarié qui n'a que 'monespace'
// n'a rien à faire sur le tableau de bord de l'atelier : on le réoriente vers
// son propre espace au lieu de lui opposer un refus, qui serait exact mais
// incompréhensible depuis un menu qu'on lui a affiché.
if (!$user->hasRight('dolipointage', 'consulter_tous')
    && $user->hasRight('dolipointage', 'monespace')) {
    header('Location: ' . dol_buildpath('/dolipointage/pointage/monespace.php', 1));
    exit;
}

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))         { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$filter_month = (int)(GETPOST('filter_month','int') ?: date('m'));
$filter_year  = (int)(GETPOST('filter_year', 'int') ?: date('Y'));
$action       = GETPOST('action', 'aZ09');

// ─────────────────────────────────────────────────────────────────────
// BASCULE GÉNÉRALE DU SCÉNARIO DE PLANNING
//
// Sous le droit 'corriger' et non 'parametrer_employes' : c'est un geste
// d'exploitation quotidienne — le responsable constate la canicule le matin —
// et non un acte de configuration. La distinction permet de confier la bascule
// à un chef d'équipe sans lui donner le pouvoir de réécrire les plannings.
// ─────────────────────────────────────────────────────────────────────
if (($action === 'basculer_degrade' || $action === 'retour_normal' || $action === 'annuler_periode')
    && $user->hasRight('dolipointage', 'corriger')) {

    if ($action === 'basculer_degrade') {
        // Les contrôles vivent dans la bibliothèque, pas ici : motif vide,
        // rétroactivité, chevauchement, dates incohérentes. Elle rend le motif
        // du refus, l'écran se contente de le montrer. Deux écrans pourraient
        // un jour ouvrir une bascule ; un seul jeu de règles.
        $res_bascule = dolipointage_scenario_ouvrir(
            $db,
            'DEGRADE',
            GETPOST('motif', 'alphanohtml'),
            $user->id,
            GETPOST('date_debut', 'alpha'),
            GETPOST('date_fin', 'alpha')
        );
        if ($res_bascule === true) {
            setEventMessages('Période de conditions anormales enregistrée.', null, 'mesgs');
        } else {
            setEventMessages($res_bascule, null, 'errors');
        }
    } elseif ($action === 'annuler_periode') {
        if (dolipointage_scenario_annuler($db, GETPOST('rowid', 'int'))) {
            setEventMessages('Période annulée.', null, 'mesgs');
        } else {
            // Deux causes de refus, et l'écran ne les distingue pas : la
            // période a commencé, ou elle n'existe plus. Les nommer toutes
            // deux coûte moins qu'une requête de plus, et évite d'affirmer
            // qu'une période a commencé quand elle n'a jamais existé.
            setEventMessages('Cette période ne peut plus être annulée : elle a commencé — elle se'
                . ' clôt alors, elle ne s\'annule plus — ou elle n\'existe plus.',
                null, 'errors');
        }
    } else {
        if (dolipointage_scenario_clore($db)) {
            setEventMessages('Retour au planning normal enregistré.', null, 'mesgs');
        } else {
            setEventMessages('Aucune période de conditions anormales à clore.', null, 'errors');
        }
    }

    header('Location: ' . $_SERVER['PHP_SELF']
        . '?filter_month=' . $filter_month . '&filter_year=' . $filter_year);
    exit;
}

$date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
$date_end   = date('Y-m-t', mktime(0,0,0,$filter_month,1,$filter_year));
$today_ymd  = date('Y-m-d');
// DOLIPOINTAGE_MODE_JOURNEE n'est plus lue ici : les sections comptees sont
// celles reellement enregistrees, et la duree theorique vient du planning.

// ─────────────────────────────────────────────────────────────────────
// LISTE DES EMPLOYÉS
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=u.rowid AND c.entity=".(int)$conf->entity
    . " WHERE u.statut=1 AND u.employee=1"
    . " AND u.entity IN (0,".(int)$conf->entity.")"
    // Périmètre : un employé sans ligne de configuration est concerné par défaut
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY u.lastname ASC, u.firstname ASC";
$res_emp = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

// ─────────────────────────────────────────────────────────────────────
// TOUS LES POINTAGES DU MOIS
// ─────────────────────────────────────────────────────────────────────
$sql_ev = "SELECT e.fk_user, e.type_pointage, e.section,"
    . " e.pointage_dt, e.is_anomaly, e.anomaly_type, e.corrected"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=e.fk_user AND c.entity=".(int)$conf->entity
    . " WHERE e.entity=" . (int)$conf->entity
    . " AND DATE(e.pointage_dt) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'"
    . " AND e.corrected=0"
    // Un pointage supprimé ne compte plus dans les heures ni les anomalies.
    . " AND e.deleted=0"
    // Même périmètre que la liste des employés : le compteur d'anomalies ne doit
    // pas remonter les événements d'un compte exclu du pointage
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY e.fk_user, e.pointage_dt ASC";
$res_ev = $db->query($sql_ev);

$all_events = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $all_events[$obj->fk_user][$ymd][] = $obj;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// LE COMPTEUR D'ANOMALIES SE COMPTE À PART, ET C'EST NÉCESSAIRE
//
// Il se déduisait de la boucle ci-dessus, donc de la requête ci-dessus,
// qui borne sur DATE(pointage_dt). Or une SORTIE_MANQUANTE n'a PAS
// d'horodatage — l'événement n'a pas eu lieu, il n'a pas d'heure — et
// « DATE(NULL) BETWEEN … » vaut NULL, donc faux. Ces lignes-là étaient
// invisibles au compteur.
//
// Relevé le 03/09/2026 sur un cas réel : le tableau de bord annonçait
// 4 anomalies, il y en avait 5. L'invisible était une sortie d'après-midi
// jamais badgée, c'est-à-dire UNE JOURNÉE SANS HEURE DE FIN — l'anomalie
// la plus coûteuse de toutes.
//
// POURQUOI UNE REQUÊTE SÉPARÉE, ET NON LA MÊME CLAUSE AJOUTÉE CI-DESSUS.
// Élargir la requête des pointages ferait entrer ces lignes dans
// $all_events, où la clé est date('Y-m-d', jdate(pointage_dt)) : un
// horodatage nul y produirait une journée fantôme en 1970, injectée dans
// le calcul mensuel et dans les pastilles de présence. Le compteur a
// besoin de ces lignes, le calcul des heures n'en veut pas. Deux besoins,
// deux requêtes.
//
// Le rattachement au mois se fait par date_creation, comme dans la liste
// des pointages : le contrôle du soir tourne à 20h le jour même, les deux
// dates coïncident. Ce n'est exact que tant que c'est vrai — voir le 4.9,
// qui reste ouvert sur la date propre de l'anomalie.
// ─────────────────────────────────────────────────────────────────────
$nb_anomalies_mois = 0;
$sql_ano = "SELECT COUNT(*) as nb"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=e.fk_user AND c.entity=".(int)$conf->entity
    . " WHERE e.entity=" . (int)$conf->entity
    . " AND e.is_anomaly = 1"
    . " AND ((DATE(e.pointage_dt) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."')"
    . "   OR (e.pointage_dt IS NULL AND DATE(e.date_creation) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'))"
    . " AND e.corrected=0"
    . " AND e.deleted=0"
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)";
$res_ano = $db->query($sql_ano);
if ($res_ano) {
    $o_ano = $db->fetch_object($res_ano);
    $nb_anomalies_mois = (int) $o_ano->nb;
    $db->free($res_ano);
}

// ─────────────────────────────────────────────────────────────────────
// CALCUL DES STATS MENSUELLES PAR EMPLOYÉ
// ─────────────────────────────────────────────────────────────────────
$nb_jours_mois  = (int) date('t', mktime(0,0,0,$filter_month,1,$filter_year));
$stats_employes = [];
$total_h_mois   = 0;
$total_absences = 0;
$total_retards  = 0;

// Le calcul jour par jour vit désormais dans la classe : getRecapMensuel() est
// la MÊME méthode que celle du récapitulatif mensuel. Les deux écrans portaient
// jusqu'ici deux boucles quasi identiques, qui divergeaient déjà sur le choix
// du pointage de sortie retenu.
//
// Les événements du mois, déjà chargés en une requête, lui sont passés : la
// méthode ne relance aucune requête par jour.
$dp_moteur = new DolipointageEvent($db);

// ─────────────────────────────────────────────────────────────────────
// JOURNÉES NON PRÉVUES — LES TRENTE DERNIERS JOURS
//
// Demande de Christophe DUCROS, 07/09/2026 : le pointage est accepté, mais
// il doit se voir. La ligne rouge de la liste ne suffit pas — il faut aller
// la chercher, et le filtre « anomalies uniquement » ne la ramène pas, ces
// journées n'étant pas des anomalies de badgeage.
//
// FENÊTRE DE TRENTE JOURS, ET NON DEPUIS TOUJOURS. La ligne de la liste,
// elle, reste pour toujours : c'est un fait, et un récapitulatif imprimé
// dans six mois doit encore le montrer. Mais une alerte qu'on ne peut pas
// fermer — il n'y a pas de verdict, le client l'a écarté — cesse d'être lue
// si elle ne s'éteint jamais.
//
// Elle ne suit pas le mois affiché : c'est un fait du jour, pas un cumul.
// Reculer d'un mois dans le tableau de bord ne change pas ce bandeau.
// ─────────────────────────────────────────────────────────────────────
$alertes_np = [];
$noms_np    = [];
foreach ($employees as $emp_np) {
    $noms_np[(int) $emp_np->rowid] = trim($emp_np->firstname . ' ' . $emp_np->lastname);
}
if (!empty($noms_np)) {
    $alertes_np = $dp_moteur->journeesNonPrevuesRecentes(array_keys($noms_np), 30);
}

// Les justifications du mois, pour tous les employés à la fois. Une requête
// par employé dans la boucle ci-dessous ferait un aller-retour par personne
// pour une information qui tient dans un seul balayage d'index.
$justifs_mois      = $dp_moteur->getJustificationsMoisTous($filter_month, $filter_year);
$total_a_justifier = 0;

foreach ($employees as $emp) {
    $uid = (int)$emp->rowid;

    $recap = $dp_moteur->getRecapMensuel(
        $uid, $filter_month, $filter_year,
        isset($all_events[$uid]) ? $all_events[$uid] : []
    );

    $total_h_mois   += $recap['total_minutes'];
    $total_absences += $recap['nb_absences'];
    $total_retards  += $recap['nb_retards'];

    // La durée théorique est la somme des journées PLANIFIÉES écoulées, et non
    // plus un forfait de 480 minutes multiplié par les jours ouvrés : elle suit
    // désormais le planning de chacun, samedi compris, jours de repos exclus.
    // Dépassements au-delà du seuil que personne n'a encore expliqués. Seules
    // comptent les journées où hsup_justifiable est vrai : une journée sans
    // planning connu tombe sur l'horaire de repli, et réclamer une explication
    // sur un écart mesuré contre un horaire supposé serait injuste.
    $a_justifier = 0;
    foreach ($recap['days'] as $ymd => $d) {
        foreach (['RETARD', 'HSUP'] as $t) {
            $justifiable = ($t === 'HSUP')
                ? !empty($d['hsup_justifiable'])
                : !empty($d['retard_justifiable']);
            if (!$justifiable) { continue; }
            if (isset($justifs_mois[$uid][$ymd][$t])) { continue; }
            $a_justifier++;
        }
    }
    $total_a_justifier += $a_justifier;

    $minutes_theo = $recap['total_theorique'];
    $pct = ($minutes_theo > 0) ? (int)round(($recap['total_minutes'] / $minutes_theo) * 100) : 0;

    $stats_employes[$uid] = [
        'nom'      => trim($emp->firstname.' '.$emp->lastname),
        'minutes'   => $recap['total_minutes'],
        'absences'  => $recap['nb_absences'],
        'retards'   => $recap['nb_retards'],
        'h_sup'     => $recap['nb_heures_sup'],
        'pct'       => $pct,
        'theorique' => $minutes_theo,
        'a_justifier' => $a_justifier,
    ];
}

// ─────────────────────────────────────────────────────────────────────
// PRÉSENCE DU JOUR
// ─────────────────────────────────────────────────────────────────────
$today_status  = [];
// Type de congé du jour, quand il y en a un : « Congé (MALADIE) » plutôt que
// « Congé » tout court, comme sur les autres écrans.
$today_conge   = [];
$last_pointage = [];
// Dernière ENTRÉE de la journée, avec sa section : sert à afficher l'écart à
// l'horaire prévu sur la pastille de présence.
$last_entree   = [];

// Le statut se lit sur le TYPE DU DERNIER POINTAGE, et rien d'autre.
//
// Il se lisait auparavant sur « une entrée ET une sortie dans la journée »,
// ce qui déclarait parti quiconque avait pris sa pause déjeuner : la sortie
// du matin suffisait à remplir la condition pour le reste de la journée. Et
// l'heure affichée était celle du dernier événement quel qu'en fût le type,
// si bien que le libellé collait le mot « Sorti » sur l'heure d'une ENTRÉE
// d'après-midi.
//
// Relevé le 03/09/2026 : trois salariés en atelier annoncés « Sorti à
// 13h52 », et un compteur « En atelier (0) ». Le défaut existait depuis la
// mise en service et se manifestait chaque après-midi, du retour de pause à
// la sortie du soir. Il n'est resté invisible que parce qu'on regardait
// l'écran après 18h, quand le libellé redevenait juste par accident.
foreach ($employees as $emp) {
    $uid       = (int)$emp->rowid;
    $evs       = $all_events[$uid][$today_ymd] ?? [];
    $last_ts   = null;
    $last_type = null;
    foreach ($evs as $ev) {
        $ts = $db->jdate($ev->pointage_dt);
        if ($last_ts === null || $ts >= $last_ts) {
            $last_ts   = $ts;
            $last_type = $ev->type_pointage;
        }
        // Dernière ENTRÉE de la journée : sert à l'écart affiché sur la
        // pastille, et ne retient donc que les entrées.
        if ($ev->type_pointage === 'IN') {
            $last_entree[$uid] = ['ts' => $ts, 'section' => $ev->section];
        }
    }
    if ($last_type === 'IN')      { $today_status[$uid] = 'present'; }
    elseif ($last_type === 'OUT') { $today_status[$uid] = 'parti'; }
    else {
        // PERSONNE N'A BADGÉ : RESTE À SAVOIR S'IL ÉTAIT ATTENDU.
        //
        // Cette branche écrivait « Absent » sans consulter ni le planning ni
        // les congés. En semaine tout le monde est attendu et le mot tombait
        // juste ; le PREMIER SAMEDI TRAVAILLÉ l'a démenti — trois personnes
        // annoncées absentes un jour où leur planning ne prévoit rien, dont
        // une en formation, pendant que le compteur du même écran affichait
        // « Absences 0 » et que la vue employé disait « Repos ».
        //
        // C'est la moitié oubliée du correctif du 03/09 : le statut de ceux
        // qui badgent avait été réparé, pas celui de ceux qui ne badgent pas.
        //
        // getJourneeCalcul() est déjà en cache — getRecapMensuel() l'a
        // calculée plus haut pour le mois courant — et les événements du jour
        // lui sont passés : aucune requête supplémentaire.
        $j_today = $dp_moteur->getJourneeCalcul($uid, $today_ymd, $evs);

        // MÊME RÈGLE QUE LE MOTEUR pour le congé un jour de repos : il reste
        // « Repos ». Poser « Congé » sur un samedi non travaillé laisserait
        // croire qu'un jour de solde a été consommé — et ferait diverger cet
        // écran de la vue employé, ce que ce correctif existe pour empêcher.
        // UN JOUR FÉRIÉ CHÔMÉ PASSE AVANT TOUT LE RESTE — sauf l'arrêt
        // maladie, dont le régime prime (le contrat est déjà suspendu). Sans
        // cette branche, le tableau de bord dirait « Absent » un jour où
        // l'atelier est fermé, ce qui se lit comme un manquement du salarié.
        $ferie_chome_today = !empty($j_today['ferie_chome']) && !empty($j_today['planifie']);
        $maladie_today     = (!empty($j_today['conge']) && $j_today['conge'] !== 'CP');

        if ($ferie_chome_today && $maladie_today && empty($j_today['travaille'])) {
            $today_status[$uid] = 'conge';
            $today_conge[$uid]  = $j_today['conge'];
        } elseif ($ferie_chome_today && !empty($j_today['travaille'])) {
            $today_status[$uid] = 'ferie_travaille';
        } elseif ($ferie_chome_today) {
            $today_status[$uid] = 'ferie_chome';
        } elseif (!empty($j_today['conge']) && !empty($j_today['planifie'])) {
            $today_status[$uid] = 'conge';
            $today_conge[$uid]  = $j_today['conge'];
        } elseif (empty($j_today['planifie'])) {
            $today_status[$uid] = 'repos';
        } elseif (($j_today['source'] ?? '') === 'repli') {
            // D-08 — ON NE DÉCLARE PAS ABSENT QUELQU'UN DONT ON IGNORE
            // L'HORAIRE.
            //
            // Sans planning saisi, le moteur retombe sur un forfait par défaut
            // du lundi au vendredi. La journée est donc « planifiée », et cette
            // branche écrivait « Absent » — une absence mesurée contre un
            // horaire que personne n'a convenu avec l'intéressé.
            //
            // Tout le reste du module refuse déjà ce jugement :
            // hsup_justifiable et retard_justifiable sont désactivés sur le
            // repli, Mon espace porte un bandeau qui le dit en toutes lettres,
            // et la vue employé écrit « forfait par défaut ». Le tableau de
            // bord était le seul écran à trancher sans le dire.
            //
            // Le samedi et le dimanche ne passent pas ici : le repli les laisse
            // non planifiés, ils tombent en « Repos » à la branche précédente,
            // et c'est juste.
            $today_status[$uid] = 'sans_planning';
        } else {
            $today_status[$uid] = 'absent';
        }
    }
    $last_pointage[$uid] = $last_ts;
}

$nb_presents_today = count(array_filter($today_status, fn($s) => $s === 'present'));
$nb_partis_today   = count(array_filter($today_status, fn($s) => $s === 'parti'));
$nb_absents_today  = count(array_filter($today_status, fn($s) => $s === 'absent'));
$nb_repos_today    = count(array_filter($today_status, fn($s) => $s === 'repos'));
$nb_conges_today   = count(array_filter($today_status, fn($s) => $s === 'conge'));
// Ceux-là sortent du compteur « Absent » : il ne compte plus que les absences
// établies contre un horaire convenu.
$nb_sans_plan_today = count(array_filter($today_status, fn($s) => $s === 'sans_planning'));
// Jours fériés : comptés à part, jamais parmi les absents.
$nb_ferie_chome_today = count(array_filter($today_status, fn($s) => $s === 'ferie_chome'));
$nb_ferie_trav_today  = count(array_filter($today_status, fn($s) => $s === 'ferie_travaille'));

// ─────────────────────────────────────────────────────────────────────
// LABELS MOIS
// ─────────────────────────────────────────────────────────────────────
$mois_labels_fr = ['','Janvier','Février','Mars','Avril','Mai','Juin',
                   'Juillet','Août','Septembre','Octobre','Novembre','Décembre'];
$mois_label = $mois_labels_fr[$filter_month].' '.$filter_year;

function dpAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Tableau de bord — DOLIPOINTAGE', '');

print load_fiche_titre('Tableau de bord DOLIPOINTAGE', '', 'dolipointage@dolipointage');

// CSS
print <<<CSS
<style>
.dp-page{padding:4px 0 32px}
.dp-topbar{display:flex;align-items:flex-end;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:28px}
.dp-title{font-size:20px;font-weight:500;margin:0}
.dp-sub{font-size:13px;color:#888;margin-top:3px}
.dp-btn-primary{font-size:13px;padding:6px 18px;border-radius:6px;background:var(--butactionbg);color:var(--textbutaction);border:none;cursor:pointer;height:34px}
.dp-btn-primary:hover{opacity:.85}
.dp-section{font-size:15px;font-weight:500;color:#397f8c;text-transform:uppercase;letter-spacing:.8px;margin:0 0 14px;align-items:center;gap:10px}
.dp-section::after{content:"";flex:1;height:1px;background:#ebebeb}
.dp-divider{height:1px;background:#ebebeb;margin:24px 0}
.dp-kpi-row{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1px;background:#e8e8e8;border:1px solid #e8e8e8;border-radius:10px;overflow:hidden;margin-bottom:28px}
.dp-kpi{background:#fff;padding:18px 22px}
.dp-kpi-lbl{font-size:14px;color:#888;margin-bottom:6px}
.dp-kpi-val{font-size:28px;font-weight:500;color:#111;line-height:1}
.dp-kpi-val.v-alert{color:#b91c1c}
.dp-kpi-val.v-warn{color:#b45309}
.dp-kpi-note{font-size:13px;color:#bbb;margin-top:5px}
.dp-legend{display:flex;gap:16px;margin-bottom:12px;flex-wrap:wrap}
.dp-alerte{background:#fef2f2;border:1px solid #fecaca;border-left:4px solid #b91c1c;
           border-radius:8px;padding:10px 14px;margin-bottom:14px}
.dp-alerte-t{font-size:12px;font-weight:700;color:#b91c1c;margin-bottom:6px}
.dp-alerte-l{font-size:12px;color:#7f1d1d;line-height:1.7}
.dp-alerte-l a{color:#7f1d1d;text-decoration:underline}
.dp-alerte-n{font-size:11px;color:#9b6a6a;margin-top:6px}
.dp-leg-item{display:flex;align-items:center;gap:6px;font-size:14px;color:#666}
.dp-dot{width:7px;height:7px;border-radius:50%;flex-shrink:0}
.dp-dot-green{background:#16a34a}
.dp-dot-blue{background:#2563eb}
.dp-dot-gray{background:#d1d5db}
.dp-dot-pale{background:#f3f4f6;border:1px solid #d1d5db;box-sizing:border-box}
.dp-dot-violet{background:#7e22ce}
/* Ferie chome : bleu. Ni le gris pale du repos, ni le violet du conge —
   un jour de fermeture legale n'est ni l'un ni l'autre. */
.dp-dot-ferie{background:#1d4ed8}
/* Creux, et non plein : les autres pastilles disent un etat, celle-ci
   dit qu'on n'en connait pas. */
.dp-dot-forfait{background:#fff;border:2px solid #d97706;box-sizing:border-box}
.dp-pills{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:28px}
.dp-pill{display:flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;cursor:pointer;text-decoration:none}
.dp-pill:hover{background:#f9fafb}
.dp-pill-av{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
.dp-pill-name{font-size:15px;color:#111;line-height:1.3}
.dp-pill-sub{font-size:13px;color:#aaa;margin-top:1px}
/* SUR PETIT ÉCRAN, LE TABLEAU DÉFILE AU LIEU DE S'ÉCRASER — réunion du 11/09.
   Largeur fixe par colonne : en dessous de 760 px, chaque colonne devenait trop
   étroite pour son contenu, et les boutons d'actions débordaient sur la barre
   de progression. Le cadre garde ses coins arrondis (overflow autre que
   visible), et c'est lui qui défile, pas la page. */
.dp-table-wrap{border:1px solid #e5e7eb;border-radius:10px;overflow-x:auto;overflow-y:hidden;margin-bottom:28px}
.dp-table{width:100%;min-width:760px;border-collapse:collapse;table-layout:fixed}
.dp-table thead tr{background:#f9fafb}
.dp-table th{font-size:13px;font-weight:500;color:#aaa;text-transform:uppercase;letter-spacing:.5px;padding:10px 16px;border-bottom:1px solid #e5e7eb}
.dp-table th.r{text-align:right}
.dp-table th.c{text-align:center}
.dp-table tbody tr{border-bottom:1px solid #f3f4f6}
.dp-table tbody tr:last-child{border-bottom:none}
.dp-table tbody tr:hover{background:#fafafa}
.dp-table td{padding:11px 16px;font-size:15px;color:#111;vertical-align:middle}
.dp-table td.r{text-align:right}
.dp-table td.c{text-align:center}
.dp-emp-cell{display:flex;align-items:center;gap:10px}
.dp-av-sm{width:28px;height:28px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
.dp-val-muted{color:#ccc}
.dp-val-alert{color:#b91c1c;font-weight:500}
.dp-val-warn{color:#b45309;font-weight:500}
.dp-bar-wrap{display:flex;align-items:center;gap:8px}
.dp-bar-bg{flex:1;height:3px;background:#f3f4f6;border-radius:2px;overflow:visible}
.dp-bar-fg{height:3px;border-radius:2px;background:#9ca3af}
.dp-bar-pct{font-size:13px;color:#bbb;min-width:28px;text-align:right}
.dp-btn-sm{font-size:12px;padding:4px 12px;border:1px solid #e5e7eb;border-radius:6px;background:#fff;color:#555;cursor:pointer;text-decoration:none;display:inline-block}
.dp-btn-sm:hover{background:#f9fafb;color:#111}
/* LES BOUTONS PASSENT À LA LIGNE, ILS NE DÉBORDENT PLUS — réunion du 11/09.
   Alignés à droite sans retour à la ligne, ils sortaient de leur cellule PAR
   LA GAUCHE quand la colonne était trop étroite, et « Pointages », le premier,
   recouvrait la barre de progression. Plus compacts aussi, mais pas au point
   de devenir difficiles à toucher au doigt : 28 px de haut environ. */
.dp-actions{display:flex;flex-wrap:wrap;gap:4px;justify-content:flex-end}
.dp-actions .butAction{font-size:12px;padding:5px 9px;margin:0;line-height:1.4}
.dp-shortcuts{display:flex;gap:8px;flex-wrap:wrap;margin-top:24px}
.dp-shortcut{font-size:13px;padding:7px 14px;border:1px solid #e5e7eb;border-radius:6px;color:#555;text-decoration:none;background:#fff}
.dp-shortcut:hover{background:#f9fafb;color:#111}
.dp-shortcut.danger{color:#b91c1c;border-color:#fecaca}
.dp-shortcut.danger:hover{background:#fff5f5}
/* Scenario de planning — bascule generale */
.dp-scenario{border:1px solid #e5e7eb;border-radius:10px;padding:14px 18px;margin-bottom:24px;background:#fff}
.dp-scenario-normal{border-left:3px solid #16a34a}
.dp-scenario-degrade{border-left:3px solid #b45309;background:#fffbf5}
.dp-scenario-row{display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap}
.dp-scenario-etat{font-size:15px;color:#111;display:flex;align-items:center;gap:9px}
.dp-scenario-pastille{width:9px;height:9px;border-radius:50%;flex-shrink:0;background:#16a34a}
.dp-scenario-degrade .dp-scenario-pastille{background:#b45309}
.dp-scenario-depuis{font-size:14px;color:#666;font-weight:400}
.dp-scenario-form{display:flex;align-items:center;gap:8px;margin:0}
.dp-scenario-motif{font-size:13px;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;height:34px;min-width:210px}
.dp-scenario-lbl{font-size:12px;color:#6b7280;margin:0 2px 0 6px}
.dp-scenario-date{font-size:13px;padding:5px 8px;border:1px solid #d1d5db;border-radius:6px;height:34px}
.dp-scenario-dernier{font-size:11px;font-weight:700;color:#92400e;background:#fffbeb;border:1px solid #fde68a;border-radius:9px;padding:2px 9px;margin-left:8px}
.dp-scenario-note{font-size:13px;color:#888;margin-top:10px;line-height:1.5}
.dp-scenario-avert{border-top:1px dashed #e5e7eb;padding-top:9px}
.dp-btn-primary:disabled{opacity:.45;cursor:not-allowed}
/* Barre d'outils unique — periode, employe, format et les trois actions */
.dp-toolbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;width:100%;margin:0}
.dp-toolbar select{font-size:13px;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111;height:34px}
/* Les deux exports forment un bloc insécable : la colonne de Dolibarr fait
   760 px et la barre en demande 880, elle se replie donc sur deux lignes.
   Sans ce groupe, « Exporter CSV » restait seul en bout de première ligne et
   « Générer PDF » tombait à la seconde — deux boutons de même nature séparés
   par un retour à la ligne. */
.dp-toolbar .dp-toolbar-exports{display:flex;align-items:center;gap:8px;margin-left:10px}
.dp-toolbar .dp-pdf-wrap{display:inline-flex}
</style>
CSS;

print '<div class="dp-page">';

// ── Barre d'outils ────────────────────────────────────────────────────
// UNE SEULE barre, demande du client du 28/08. Le bloc « Export PDF mensuel »
// qui vivait en bas de page rejouait les mêmes sélecteurs de mois et d'année
// que celui du haut : deux périodes à l'écran, et rien ne disait laquelle
// s'appliquait à quoi. Il n'y en a plus qu'une.
//
// Le sélecteur d'employé NE FILTRE PAS le tableau — il désigne la cible des
// deux exports, rien d'autre. C'est pour cela que le calcul du tableau ne lit
// jamais $export_fk_user : la variable ne sert qu'à réafficher le choix.

// Format des durées, pour l'export CSV de cet écran. Demande du client du
// 26/08 : « en centièmes d'heure ou en heures normales (1,5 heure = 1h30) ».
$format_export  = (GETPOST('format', 'alpha') === 'centiemes') ? 'centiemes' : 'hm';
$export_fk_user = (int) GETPOST('fk_user', 'int');

print '<div class="dp-topbar">';
print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="dp-toolbar">';

print '<select name="filter_month">';
for ($m = 1; $m <= 12; $m++) {
    $sel = ($m == $filter_month) ? ' selected' : '';
    print '<option value="'.$m.'"'.$sel.'>'.dol_escape_htmltag($mois_labels_fr[$m]).'</option>';
}
print '</select>';
print '<select name="filter_year">';
for ($y = (int)date('Y')-1; $y <= (int)date('Y')+1; $y++) {
    $sel = ($y == $filter_year) ? ' selected' : '';
    print '<option value="'.$y.'"'.$sel.'>'.$y.'</option>';
}
print '</select>';

print '<select name="fk_user" id="dp-export-user" style="min-width:190px"'
    . ' title="Employé visé par les exports. Le tableau, lui, affiche toujours tout le monde.">';
print '<option value="">Tous les employés</option>';
foreach ($employees as $emp_o) {
    $uid_o = (int) $emp_o->rowid;
    $sel   = ($uid_o === $export_fk_user) ? ' selected' : '';
    print '<option value="'.$uid_o.'"'.$sel.'>'.dol_escape_htmltag(trim($emp_o->firstname.' '.$emp_o->lastname)).'</option>';
}
print '</select>';

// Le PDF sort toujours en heures et minutes : c'est un document qu'on imprime
// et qu'on signe. Le titre le dit plutôt que de laisser croire que ce choix
// vaut pour les deux boutons.
print '<select name="format" title="Format des durées de l\'export CSV. Le récapitulatif PDF reste en heures et minutes.">';
print '<option value="hm"' . ($format_export === 'hm' ? ' selected' : '') . '>heures et minutes</option>';
print '<option value="centiemes"' . ($format_export === 'centiemes' ? ' selected' : '') . '>centièmes d\'heure</option>';
print '</select>';

print '<button type="submit" class="dp-btn-primary">Afficher</button>';

print '<span class="dp-toolbar-exports">';

// BOUTONS DE SOUMISSION, ET NON DES LIENS. Un lien portait le mois DÉJÀ
// CHARGÉ : changer le sélecteur sans cliquer « Afficher » exportait le mois
// précédent, sans que rien ne le signale. Le chef de projet a exporté août en
// croyant exporter juillet. formaction envoie les sélecteurs tels qu'ils sont
// à l'écran — les boutons ne peuvent plus mentir sur ce qu'ils exportent.
print '<button type="submit" formaction="export_csv.php" class="dp-btn-primary" id="dp-csv-btn"'
    . ' title="'.dol_escape_htmltag($export_fk_user > 0
        ? 'Le détail jour par jour de l\'employé choisi, avec les sous-totaux hebdomadaires'
        : 'Une ligne par employé : heures théoriques et réalisées, solde, absences, congés, retards').'">'
    . 'Exporter CSV</button>';

// Classeur Excel, demande du client du 02/11/2026 : onglet de synthèse (prévu,
// réalisé, écart en heures:minutes ET en centièmes), puis un onglet par employé
// jour par jour avec sous-totaux hebdomadaires. Les deux formats y figurent :
// le sélecteur « format » ne le concerne pas.
print '<button type="submit" formaction="export_xlsx.php" class="dp-btn-primary" id="dp-xlsx-btn"'
    . ' title="'.dol_escape_htmltag($export_fk_user > 0
        ? 'Classeur Excel de l\'employé choisi : synthèse + son détail jour par jour'
        : 'Classeur Excel : synthèse de tous les employés + un onglet par employé, jour par jour').'">'
    . 'Exporter Excel</button>';

// Le récapitulatif est le document d'UN employé. Sans employé choisi, il n'y a
// pas de document à produire : le bouton est grisé et dit pourquoi, plutôt que
// d'ouvrir celui d'un employé pris au hasard dans la liste.
// L'infobulle est portée par l'enveloppe : un bouton désactivé ne reçoit pas
// les événements de souris, et son propre title ne s'afficherait jamais.
print '<span class="dp-pdf-wrap" id="dp-pdf-wrap" title="'.dol_escape_htmltag($export_fk_user > 0
        ? 'Le récapitulatif mensuel de l\'employé choisi, prêt à imprimer'
        : 'Choisissez un employé pour générer son récapitulatif').'">';
print '<button type="submit" formaction="recap.php" formtarget="_blank" class="dp-btn-primary" id="dp-pdf-btn"'
    . ($export_fk_user > 0 ? '' : ' disabled').'>Générer PDF</button>';
print '</span>';   // .dp-pdf-wrap
print '</span>';   // .dp-toolbar-exports

print '</form>';
print '</div>';

print <<<'JSBAR'
<script>
(function () {
    var sel  = document.getElementById('dp-export-user');
    var btn  = document.getElementById('dp-pdf-btn');
    var wrap = document.getElementById('dp-pdf-wrap');
    var csv  = document.getElementById('dp-csv-btn');
    var xlsx = document.getElementById('dp-xlsx-btn');
    if (!sel || !btn || !wrap) { return; }
    var PDF_OK   = "Le récapitulatif mensuel de l'employé choisi, prêt à imprimer";
    var PDF_VIDE = "Choisissez un employé pour générer son récapitulatif";
    var CSV_UN   = "Le détail jour par jour de l'employé choisi, avec les sous-totaux hebdomadaires";
    var CSV_TOUS = "Une ligne par employé : heures théoriques et réalisées, solde, absences, congés, retards";
    function maj() {
        var un = (sel.value !== '');
        btn.disabled = !un;
        wrap.setAttribute('title', un ? PDF_OK : PDF_VIDE);
        if (csv) { csv.setAttribute('title', un ? CSV_UN : CSV_TOUS); }
        if (xlsx) { xlsx.setAttribute('title', un
            ? "Classeur Excel de l'employé choisi : synthèse + son détail jour par jour"
            : "Classeur Excel : synthèse de tous les employés + un onglet par employé, jour par jour"); }
    }
    sel.addEventListener('change', maj);
    maj();
})();
</script>
JSBAR;
print PHP_EOL;

// ── Santé du contrôle du soir ────────────────────────────────────────
//
// MUET QUAND TOUT VA BIEN. Un bandeau permanent annonçant que tout est normal
// cesse d'être lu en trois jours, et c'est le premier jour anormal qu'on rate.
//
// Il répond à deux questions que rien n'exposait : le contrôle a-t-il tourné,
// et a-t-il pu prévenir ? Le registre des travaux planifiés de Dolibarr ne les
// voit pas — la tâche de l'hébergeur appelle le module directement (4.30) — et
// le fichier journal ne s'ouvre pas tout seul : il a fallu dix jours pour y
// découvrir un Telegram tombé (4.23).
$alerte_controle = dolipointage_controle_soir_alerte($db);
if ($alerte_controle !== null) {
    $grave = ($alerte_controle['ton'] === 'grave');
    print '<div style="border:1px solid ' . ($grave ? '#fecaca' : '#fde68a') . ';'
        . 'border-left:3px solid ' . ($grave ? '#b91c1c' : '#b45309') . ';'
        . 'background:' . ($grave ? '#fff5f5' : '#fffbeb') . ';'
        . 'border-radius:10px;padding:13px 18px;margin-bottom:24px">';
    print '<div style="font-size:15px;font-weight:600;color:'
        . ($grave ? '#b91c1c' : '#92400e') . '">'
        . dol_escape_htmltag($alerte_controle['titre']) . '</div>';
    print '<div style="font-size:13px;color:#666;margin-top:4px;line-height:1.5">'
        . dol_escape_htmltag($alerte_controle['detail']) . '</div>';
    print '</div>';
}

// ── Scénario de planning ─────────────────────────────────────────────
$periode_scenario = dolipointage_scenario_periode_courante($db);
$synth_planning   = dolipointage_planning_synthese($db);

// Une bascule n'a d'effet que pour les employés dont le planning « conditions
// anormales » diffère réellement du normal. Si personne n'est dans ce cas,
// basculer ne changerait rien — et un responsable qui bascule sans rien voir
// changer perd confiance dans la fonction.
$nb_bascule_utile = 0;
foreach ($employees as $emp) {
    if (!empty($synth_planning[(int)$emp->rowid]['utile'])) { $nb_bascule_utile++; }
}
$peut_basculer = $user->hasRight('dolipointage', 'corriger');

// Une période close aujourd'hui COUVRE ENCORE aujourd'hui : le jour du retour
// reste compté en conditions anormales, l'atelier ayant travaillé sous ce
// régime une partie de la journée. C'est la règle, et elle est juste.
//
// Mais l'écran doit le dire. Sans ce drapeau, cliquer « Revenir au planning
// normal » laissait le bandeau afficher « Conditions anormales » et reproposer
// le même bouton : le responsable croyait que son clic n'avait rien fait, et
// recommençait.
$scenario_dernier_jour = ($periode_scenario
    && !empty($periode_scenario->date_fin)
    && $periode_scenario->date_fin === date('Y-m-d'));

print '<div class="dp-scenario '.($periode_scenario ? 'dp-scenario-degrade' : 'dp-scenario-normal').'">';
print '<div class="dp-scenario-row">';

print '<div class="dp-scenario-etat">';
if ($periode_scenario) {
    $ts_debut = strtotime($periode_scenario->date_debut.' 00:00:00');
    print '<span class="dp-scenario-pastille"></span><b>Conditions anormales</b>';
    print ' <span class="dp-scenario-depuis">depuis le '.dol_print_date($ts_debut, 'day');
    // Une période peut désormais porter une fin annoncée : la taire laisserait
    // croire qu'elle dure indéfiniment, alors qu'elle s'arrêtera toute seule.
    if (!empty($periode_scenario->date_fin)) {
        print ' et jusqu\'au '.dol_print_date(strtotime($periode_scenario->date_fin.' 00:00:00'), 'day');
    }
    if (!empty($periode_scenario->motif)) {
        print ' — '.dol_escape_htmltag($periode_scenario->motif);
    }
    print '</span>';
    if ($scenario_dernier_jour) {
        print ' <span class="dp-scenario-dernier">dernier jour — retour au planning normal demain</span>';
    }
} else {
    print '<span class="dp-scenario-pastille"></span><b>Planning normal</b>';
}
print '</div>';

if ($peut_basculer) {
    print '<form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" class="dp-scenario-form">';
    print '<input type="hidden" name="token" value="'.newToken().'">';
    print '<input type="hidden" name="filter_month" value="'.(int)$filter_month.'">';
    print '<input type="hidden" name="filter_year" value="'.(int)$filter_year.'">';

    if ($scenario_dernier_jour) {
        // Le retour est déjà enregistré : reproposer le bouton ferait croire
        // qu'il n'a pas pris. Désactivé plutôt qu'absent — un bouton qui
        // disparaît laisse penser qu'on a perdu la main.
        print '<button type="button" class="dp-btn-primary" disabled'
            . ' title="Le retour au planning normal est enregistré. La journée d\'aujourd\'hui reste'
            . ' comptée en conditions anormales : l\'atelier y a travaillé sous ce régime.">'
            . 'Retour au normal enregistré</button>';
    } elseif ($periode_scenario) {
        // Toujours actif : sans quoi on resterait prisonnier d'une période ouverte
        // le jour où les plannings dégradés sont modifiés ou supprimés.
        print '<input type="hidden" name="action" value="retour_normal">';
        print '<button type="submit" class="dp-btn-primary"'
            . ' onclick="return confirm(\'Revenir au planning normal ? La période en cours sera close'
            . ' à la date d\\\'aujourd\\\'hui.\');">Revenir au planning normal</button>';
    } elseif ($nb_bascule_utile > 0) {
        print '<input type="hidden" name="action" value="basculer_degrade">';
        print '<input type="text" name="motif" maxlength="255" required placeholder="Motif — ex. canicule"'
            . ' class="dp-scenario-motif">';
        // Le début est pré-rempli à aujourd'hui et ne descend pas plus bas : une
        // bascule rétroactive réécrirait des heures déjà constatées, parfois
        // déjà justifiées. Le serveur le refuse aussi — le champ ne fait
        // qu'éviter d'avoir à essayer pour l'apprendre.
        print '<label class="dp-scenario-lbl">du</label>';
        print '<input type="date" name="date_debut" class="dp-scenario-date"'
            . ' value="'.dol_escape_htmltag(date('Y-m-d')).'"'
            . ' min="'.dol_escape_htmltag(date('Y-m-d')).'" required>';
        // La fin est facultative : sans elle, la période dure jusqu'à ce qu'on
        // constate le retour au normal, comme avant.
        print '<label class="dp-scenario-lbl">au</label>';
        print '<input type="date" name="date_fin" class="dp-scenario-date"'
            . ' min="'.dol_escape_htmltag(date('Y-m-d')).'"'
            . ' title="Facultatif. Sans date de fin, la période dure jusqu\'à ce que vous reveniez au planning normal.">';
        print '<button type="submit" class="dp-btn-primary">Enregistrer la période</button>';
    } else {
        print '<button type="button" class="dp-btn-primary" disabled'
            . ' title="Aucun employé n\'a de planning « conditions anormales » distinct de son planning'
            . ' normal : la bascule serait sans effet.">Basculer en conditions anormales</button>';
    }
    print '</form>';
}

print '</div>';

if ($peut_basculer && !$periode_scenario && $nb_bascule_utile === 0) {
    print '<div class="dp-scenario-note">Aucun employé n\'a de planning « conditions anormales »'
        . ' distinct de son planning normal : basculer n\'aurait aujourd\'hui aucun effet.</div>';
}

// ── Les périodes annoncées, qui n'ont pas encore commencé ─────────────
//
// Les taire serait le pire des deux mondes : le responsable croirait l'atelier
// en planning normal pour les semaines à venir, et découvrirait la bascule le
// matin où elle prend effet.
$aujourd_hui = date('Y-m-d');
foreach (dolipointage_scenario_periodes_a_venir($db) as $p) {
    if ($p->date_debut <= $aujourd_hui) { continue; }   // celle en cours est déjà affichée plus haut

    print '<div class="dp-scenario-note">';
    print '<b>Période annoncée</b> — conditions anormales du '
        . dol_print_date(strtotime($p->date_debut.' 00:00:00'), 'day');
    if (!empty($p->date_fin)) {
        print ' au ' . dol_print_date(strtotime($p->date_fin.' 00:00:00'), 'day');
    } else {
        print ', sans fin annoncée';
    }
    if (!empty($p->motif)) { print ' — ' . dol_escape_htmltag($p->motif); }

    if ($peut_basculer) {
        // Annulable tant qu'elle n'a pas commencé : une période qui n'a jamais
        // pris effet n'est la trace de rien. Une fois commencée, elle a modifié
        // des horaires théoriques et se clôt — elle ne s'efface plus.
        print ' <form method="POST" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" style="display:inline">';
        print '<input type="hidden" name="token" value="'.newToken().'">';
        print '<input type="hidden" name="action" value="annuler_periode">';
        print '<input type="hidden" name="rowid" value="'.(int) $p->rowid.'">';
        print '<input type="hidden" name="filter_month" value="'.(int)$filter_month.'">';
        print '<input type="hidden" name="filter_year" value="'.(int)$filter_year.'">';
        print '<button type="submit" class="dp-btn-sm" style="margin-left:8px"'
            . ' onclick="return confirm(\'Annuler cette période annoncée ?\');">Annuler</button>';
        print '</form>';
    }
    print '</div>';
}

print '</div>';

// ── KPIs mensuels ────────────────────────────────────────────────────
print '<div class="dp-section">Récapitulatif — '.dol_escape_htmltag($mois_label).'</div>';
print '<div class="dp-kpi-row">';
$kpis = [
    ['lbl'=>'Total heures',  'val'=>dolipointage_format_duration($total_h_mois), 'cls'=>'',                                    'note'=>'mois en cours'],
    ['lbl'=>'Absences',      'val'=>$total_absences,                             'cls'=>$total_absences>0?'v-alert':'',        'note'=>'jours-employés'],
    ['lbl'=>'Retards',       'val'=>$total_retards,                              'cls'=>$total_retards>0?'v-warn':'',          'note'=>'ce mois'],
    ['lbl'=>'Anomalies',     'val'=>$nb_anomalies_mois,                          'cls'=>$nb_anomalies_mois>0?'v-warn':'',      'note'=>'à corriger'],
    // « sans explication » et non « à justifier » : le compteur ne dit pas que
    // ces heures sont dues, il dit que personne n'a encore écrit pourquoi elles
    // ont été faites.
    ['lbl'=>'À justifier',   'val'=>$total_a_justifier,                          'cls'=>$total_a_justifier>0?'v-warn':'',      'note'=>'retards et dépassements'],
];
foreach ($kpis as $k) {
    print '<div class="dp-kpi">';
    print '<div class="dp-kpi-lbl">'.dol_escape_htmltag($k['lbl']).'</div>';
    print '<div class="dp-kpi-val '.dol_escape_htmltag($k['cls']).'">'.dol_escape_htmltag((string)$k['val']).'</div>';
    print '<div class="dp-kpi-note">'.dol_escape_htmltag($k['note']).'</div>';
    print '</div>';
}
print '</div>';

// Accès permanent à l'écran des dépassements, et pas seulement par le compteur
// de la colonne : celui-ci disparaît quand tout est expliqué, or c'est
// précisément l'état où l'on veut pouvoir relire ce qui a été écrit.
print '<div style="margin:-6px 0 4px">';
print '<a href="justifications.php?month='.$filter_month.'&year='.$filter_year.'"'
    . ' class="butAction" style="font-size:13px;padding:6px 14px;margin:0">'
    . 'Retards et dépassements</a>';
print '</div>';

print '<div class="dp-divider"></div>';

// ── Présence du jour ─────────────────────────────────────────────────
print '<div class="dp-section">Présence aujourd\'hui — '.dol_print_date(dol_now(),'day').'</div>';

// ── Bandeau des journées non prévues ─────────────────────────────────
//
// EN TÊTE DU BLOC, avant les pastilles de présence : le chef doit le voir
// sans le chercher. Il n'apparaît que s'il y a quelque chose à dire — un
// bandeau permanent qui annonce « rien » finit par ne plus être lu.
//
// La phrase ne porte AUCUN pronom. Le module ne connaît pas le genre de ses
// salariés, et « alors qu'il est en congé » sur Karine VIAL serait faux.
// « Maxime NEDELLEC a pointé aujourd\'hui, un jour de congé » dit la même
// chose et ne se trompe sur personne.
if (!empty($alertes_np)) {
    print '<div class="dp-alerte">';
    print '<div class="dp-alerte-t">Pointage un jour non prévu</div>';
    foreach ($alertes_np as $a_np) {
        $nom_np = isset($noms_np[$a_np['fk_user']])
            ? $noms_np[$a_np['fk_user']]
            : 'Employé #' . $a_np['fk_user'];

        $quand_np = ($a_np['date'] === $today_ymd)
            ? 'aujourd\'hui'
            : 'le ' . dol_print_date(strtotime($a_np['date']), 'day');

        // Le lien mène là où l'on agit : la journée de l'intéressé dans la
        // liste des pointages, où Corriger et Supprimer sont à portée.
        $lien_np = DOL_URL_ROOT . '/custom/dolipointage/pointage/list.php'
            . '?filter_user=' . (int) $a_np['fk_user']
            . '&filter_date=' . urlencode($a_np['date'])
            . '&filter_scope=jour';

        print '<div class="dp-alerte-l">'
            . '<a href="' . dol_escape_htmltag($lien_np) . '">'
            . dol_escape_htmltag($nom_np) . ' a pointé ' . dol_escape_htmltag($quand_np)
            . ', un jour ' . dol_escape_htmltag($a_np['complement']) . '.'
            . '</a></div>';
    }
    print '<div class="dp-alerte-n">Les trente derniers jours. '
        . 'Les heures sont comptées normalement : ce signalement ne les touche pas.</div>';
    print '</div>';
}

print '<div class="dp-legend">';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-green"></span>En atelier ('.$nb_presents_today.')</div>';
// « Parti » et non « Sorti » : à midi, la personne est partie en pause et
// reviendra. « Sorti » laisserait entendre que sa journée est finie, ce que
// le dernier pointage ne dit pas. Choix du chef de projet, 03/09/2026.
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-blue"></span>Parti ('.$nb_partis_today.')</div>';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-gray"></span>Absent ('.$nb_absents_today.')</div>';
// « Repos » et « Congé » sont montrés MÊME À ZÉRO : une légende dont les
// entrées apparaissent et disparaissent se relit mal, et leur absence un
// jour de semaine est en soi une information.
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-pale"></span>Repos ('.$nb_repos_today.')</div>';
// Montrée même à zéro, comme « Repos » et « Congé » : une légende dont les
// entrées apparaissent et disparaissent se relit à chaque fois.
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-ferie"></span>Férié chômé ('.$nb_ferie_chome_today.')</div>';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-violet"></span>Congé ('.$nb_conges_today.')</div>';
// Montré même à zéro, comme les deux précédents — et ici c'est une sentinelle :
// le jour où un salarié est créé sans que son planning soit saisi, ce compteur
// quitte le zéro et personne n'a à le chercher.
print '<div class="dp-leg-item" title="Aucun horaire saisi pour eux : le module '
    . 'retombe sur un forfait par défaut, et ne peut pas dire s\'ils sont absents.">'
    . '<span class="dp-dot dp-dot-forfait"></span>Sans planning ('.$nb_sans_plan_today.')</div>';
print '</div>';

print '<div class="dp-pills">';
foreach ($employees as $emp) {
    $uid    = (int)$emp->rowid;
    $nom    = trim($emp->firstname.' '.$emp->lastname);
    $statut = $today_status[$uid] ?? 'absent';
    $last   = $last_pointage[$uid] ?? null;

    $parts    = array_filter(explode(' ', $nom));
    $initials = '';
    foreach (array_slice(array_values($parts), 0, 2) as $p) $initials .= strtoupper(substr($p, 0, 1));

    if ($statut === 'present') {
        $dot = 'dp-dot-green';
        $sub = 'En atelier'.($last ? ' depuis '.date('H\hi', $last) : '');
        // Écart à l'horaire prévu, affiché seulement s'il y en a un : arriver à
        // l'heure ne mérite pas de commentaire.
        $ent = $last_entree[$uid] ?? null;
        if ($ent) {
            $ecart = $dp_moteur->ecartEntree($uid, $ent['section'], $ent['ts']);
            if (!empty($ecart)) {
                $sub .= ' — ' . dolipointage_ecart_label($ecart, false);
            }
        }
    } elseif ($statut === 'parti') {
        $dot = 'dp-dot-blue';
        $sub = 'Parti'.($last ? ' à '.date('H\hi', $last) : '');
    } elseif ($statut === 'conge') {
        $dot = 'dp-dot-violet';
        $ct  = $today_conge[$uid] ?? '';
        $sub = 'Congé' . (($ct !== '' && $ct !== 'CP') ? ' (' . $ct . ')' : '');
    } elseif ($statut === 'ferie_chome') {
        $dot = 'dp-dot-ferie';
        $sub = 'Férié chômé';
    } elseif ($statut === 'ferie_travaille') {
        $dot = 'dp-dot-ferie';
        $sub = 'Férié travaillé';
    } elseif ($statut === 'repos') {
        $dot = 'dp-dot-pale';
        $sub = 'Repos';
    } elseif ($statut === 'sans_planning') {
        $dot = 'dp-dot-forfait';
        $sub = 'Sans planning';
    } else {
        $dot = 'dp-dot-gray';
        $sub = 'Absent';
    }

    $url = 'list.php?filter_date='.date('Y-m-d').'&filter_user='.$uid;
    print '<a href="'.dol_escape_htmltag($url).'" class="dp-pill">';
    print '<span class="dp-dot '.dol_escape_htmltag($dot).'"></span>';
    $av_bg = dpAvatarBg($emp->firstname ?? '', $emp->lastname ?? '');
print '<div class="dp-pill-av" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>';
    print '<div>';
    print '<div class="dp-pill-name">'.dol_escape_htmltag($nom).'</div>';
    print '<div class="dp-pill-sub">'.dol_escape_htmltag($sub).'</div>';
    print '</div>';
    print '</a>';
}
print '</div>';

print '<div class="dp-divider"></div>';

// ── Tableau par employé ───────────────────────────────────────────────
print '<div class="dp-section">Détail par employé</div>';

if (!empty($stats_employes)) {
    print '<div class="dp-table-wrap">';
    print '<table class="dp-table">';
    print '<colgroup>';
    print '<col style="width:24%"><col style="width:13%"><col style="width:10%">';
    print '<col style="width:10%"><col style="width:11%"><col style="width:14%">';
    print '<col style="width:18%">';
    print '</colgroup>';
    print '<thead><tr>';
    print '<th>Employé</th><th class="r">Heures</th><th class="c">Absences</th>';
    print '<th class="c">Retards</th>';
    print '<th class="c" title="Retards et dépassements au-delà du seuil, pour lesquels'
        . ' aucune explication n\'a encore été écrite. Une même journée peut en compter'
        . ' deux.">À justifier</th>';
    print '<th>Progression</th><th class="r">Actions</th>';
    print '</tr></thead><tbody>';

    foreach ($stats_employes as $uid => $s) {
        $parts    = array_filter(explode(' ', $s['nom']));
        $initials = '';
        foreach (array_slice(array_values($parts), 0, 2) as $p) $initials .= strtoupper(substr($p, 0, 1));

        $h_cls  = ($s['minutes'] === 0) ? 'dp-val-muted' : '';
        $ab_cls = ($s['absences'] > 0)  ? 'dp-val-alert' : 'dp-val-muted';
        $rt_cls = ($s['retards'] > 0)   ? 'dp-val-warn'  : 'dp-val-muted';
        $pct    = $s['pct'];

        print '<tr>';
$emp_obj = current(array_filter($employees, fn($e) => (int)$e->rowid === $uid));
$av_bg   = $emp_obj ? dpAvatarBg($emp_obj->firstname ?? '', $emp_obj->lastname ?? '') : '#1B3A6B';
print '<td><div class="dp-emp-cell">'
    . '<div class="dp-av-sm" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>'
    . dol_escape_htmltag($s['nom'])
    . '</div></td>';
        print '<td class="r '.$h_cls.'">'.dolipointage_format_duration($s['minutes']).'</td>';
        print '<td class="c '.$ab_cls.'">'.$s['absences'].'</td>';
        print '<td class="c '.$rt_cls.'">'.$s['retards'].'</td>';
        $dj_cls = ($s['a_justifier'] > 0) ? 'dp-val-warn' : 'dp-val-muted';
        print '<td class="c '.$dj_cls.'">';
        if ($s['a_justifier'] > 0 && $user->hasRight('dolipointage', 'consulter_tous')) {
            print '<a href="justifications.php?fk_user='.$uid.'&month='.$filter_month
                . '&year='.$filter_year.'" title="Voir ces journées">'.$s['a_justifier'].'</a>';
        } else {
            print $s['a_justifier'];
        }
        print '</td>';
$bar_color = '#16a34a';
$bar_width = min($pct, 100);
print '<td><div class="dp-bar-wrap"><div class="dp-bar-bg"><div class="dp-bar-fg" style="width:'.$bar_width.'%;background:'.$bar_color.'"></div></div><span class="dp-bar-pct" style="color:'.($pct>100?'#16a34a':'#bbb').'">'.$pct.'%</span></div></td>';
        print '<td><div class="dp-actions">';
        print '<a href="list.php?filter_user='.$uid.'&filter_date='.date('Y-m-d').'" class="butAction">Pointages</a>';
        print '<a href="recap.php?fk_user='.$uid.'&month='.$filter_month.'&year='.$filter_year.'" class="butAction">PDF</a>';
        // Le même document en CSV — « laisser le choix possible », demande du
        // 26/08. Mêmes journées, mêmes sous-totaux de semaine, mêmes chiffres :
        // c'est le récapitulatif, dans un format qui s'additionne.
        print '<a href="export_csv.php?fk_user='.$uid.'&filter_month='.$filter_month
            . '&filter_year='.$filter_year.'&format='.dol_escape_htmltag($format_export).'"'
            . ' class="butAction"'
            . ' title="Le détail du mois, jour par jour, avec les sous-totaux hebdomadaires">CSV</a>';
        // Paramètres de l'employé : planning prévisionnel et périmètre du pointage
        if ($user->hasRight('dolipointage', 'parametrer_employes')) {
            print '<a href="../admin/planning.php?fk_user='.$uid.'" class="dp-btn-sm"'
                . ' style="padding:6px 11px;font-size:14px;line-height:1;"'
                . ' title="Planning et paramètres de cet employé">&#9881;</a>';
        }
        print '</div></td>';
        print '</tr>';
    }
    print '</tbody></table></div>';
}

// Le bloc « Export PDF mensuel » se tenait ici. Il a rejoint la barre d'outils
// du haut le 28/08 : deux jeux de sélecteurs de période sur le même écran, et
// rien pour dire lequel commandait quoi.

// ── Raccourcis ────────────────────────────────────────────────────────
print '<div class="dp-shortcuts">';
print '<a href="planning.php" class="butAction" style="font-size:13px;padding:6px 14px;">Planning hebdomadaire</a>';
print '<a href="list.php" class="butAction" style="font-size:13px;padding:6px 14px;">Liste des pointages</a>';
print '<a href="qrcodes.php" class="butAction" style="font-size:13px;padding:6px 14px;">Liens de pointage</a>';
if ($user->hasRight('dolipointage', 'administrer')) {
    print '<a href="../admin/setup.php" class="butActionDelete" style="font-size:13px;padding:6px 14px;">Paramètres</a>';
}
print '</div>';

print '</div>'; // .dp-page

llxFooter();
$db->close();