<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Récapitulatif mensuel — page HTML optimisée impression / PDF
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

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$fk_user_target = (int)GETPOST('fk_user', 'int');
// filter_month / filter_year en second : depuis le 28/08, « Générer PDF » est
// un bouton de la barre du tableau de bord, et cette barre nomme sa période
// comme le tableau. Sans cet alias, le récapitulatif s'ouvrirait sur le mois
// courant tout en affichant le mois demandé dans son titre — un document faux.
$month          = (int)(GETPOST('month','int') ?: GETPOST('filter_month','int') ?: date('m'));
$year           = (int)(GETPOST('year', 'int') ?: GETPOST('filter_year', 'int') ?: date('Y'));

if ($fk_user_target <= 0) {
    header('Location: index.php'); exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES EMPLOYÉ
// ─────────────────────────────────────────────────────────────────────
$sql_u = "SELECT u.rowid, u.firstname, u.lastname"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=u.rowid AND c.entity=".(int)$conf->entity
    . " WHERE u.rowid=".$fk_user_target." LIMIT 1";
$res_u = $db->query($sql_u);
if (!$res_u || $db->num_rows($res_u)===0) { header('Location: index.php'); exit; }
$emp = $db->fetch_object($res_u); $db->free($res_u);

$nom_employe = trim($emp->firstname.' '.$emp->lastname);
// Ni durée forfaitaire ni mode global : la durée théorique se calcule jour par
// jour depuis le planning, et son cumul du mois sort de getRecapMensuel().
$societe     = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Atelier');

// ─────────────────────────────────────────────────────────────────────
// POINTAGES DU MOIS
// ─────────────────────────────────────────────────────────────────────
$date_start = sprintf('%04d-%02d-01', $year, $month);
$date_end   = date('Y-m-t', mktime(0,0,0,$month,1,$year));
$today_ymd  = date('Y-m-d');

$sql_ev = "SELECT e.type_pointage, e.section, e.pointage_dt,"
    . " e.is_anomaly, e.anomaly_type"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity=".(int)$conf->entity
    . " AND e.fk_user=".$fk_user_target
    // SEPT JOURS DE PLUS DE CHAQUE CÔTÉ. Les tranches hebdomadaires se
    // calculent sur la semaine civile entière : les journées du mois voisin
    // qui appartiennent à une semaine à cheval ont besoin de leurs pointages.
    // Les clés surnuméraires sont sans effet sur getRecapMensuel(), qui ne lit
    // que les dates de son mois.
    . " AND DATE(e.pointage_dt) BETWEEN '".$db->escape(date('Y-m-d', strtotime($date_start.' -7 days')))."'"
    . "   AND '".$db->escape(date('Y-m-d', strtotime($date_end.' +7 days')))."'"
    . " AND e.corrected=0"
    // Un pointage supprimé ne compte plus dans le récapitulatif mensuel.
    . " AND e.deleted=0"
    . " ORDER BY e.pointage_dt ASC";
$res_ev = $db->query($sql_ev);
$events_by_day = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $events_by_day[$ymd][] = $obj;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// CALCUL JOUR PAR JOUR
//
// Délégué à getRecapMensuel() : c'est la MÊME méthode que celle du tableau
// de bord. Les deux écrans portaient jusqu'ici deux boucles distinctes, qui
// ne retenaient déjà pas le même pointage de sortie.
// Les événements du mois, chargés plus haut en une requête, lui sont passés.
// ─────────────────────────────────────────────────────────────────────
$dp_moteur = new DolipointageEvent($db);
$recap     = $dp_moteur->getRecapMensuel($fk_user_target, $month, $year, $events_by_day);
// Les explications déjà écrites pour ce mois. Le récapitulatif est le document
// qui accompagne la paie : un dépassement qui y figure sans mention de son
// motif oblige à rouvrir l'écran pour savoir s'il a été expliqué ou non.
$justifs   = $dp_moteur->getJustificationsMois($fk_user_target, $month, $year);

$jours_fr = ['','Lun','Mar','Mer','Jeu','Ven','Sam','Dim'];
$mois_fr  = ['','janvier','février','mars','avril','mai','juin',
             'juillet','août','septembre','octobre','novembre','décembre'];

// Cet employé a-t-il un planning, ou passe-t-il par le repli vers l'ancienne
// configuration ? Dans le second cas, la durée « théorique » est un forfait de
// 480 minutes par jour ouvré que personne n'a choisi : l'annoncer comme un
// planning serait faux, et deux employés — l'un planifié, l'autre non —
// afficheraient les mêmes chiffres sans que rien ne les distingue.
$sur_repli = false;
foreach ($recap['days'] as $j) {
    if ($j['source'] === 'repli') { $sur_repli = true; break; }
}
$libelle_theorique = $sur_repli ? 'Théorique par défaut' : 'Théorique planifié';

/**
 * Heure d'entrée d'une session, mise en évidence selon son écart à l'horaire.
 *
 * Le rouge se pose sur l'heure réellement fautive, et sur elle seule : une
 * entrée à l'heure le matin ne doit pas passer pour un retard parce que la
 * reprise de l'après-midi l'était.
 *
 * @param  array $session          ['in','out','ecart','retard']
 * @param  bool  $vide_si_absent   true => cellule vide plutôt qu'un tiret
 * @return string                  HTML prêt à imprimer
 */
function dpHeureEntree($session, $vide_si_absent)
{
    if (empty($session['in'])) {
        return $vide_si_absent ? '' : '—';
    }

    $heure = htmlspecialchars($session['in']);
    $ecart = isset($session['ecart']) ? $session['ecart'] : null;
    $titre = ($ecart === null) ? '' : ' title="' . htmlspecialchars(dolipointage_ecart_label($ecart, false)) . '"';

    if (!empty($session['retard'])) {
        return '<span class="h-retard"' . $titre . '>' . $heure . '</span>';
    }
    // L'avance ne se signale qu'au-delà de cinq minutes. Colorer une minute
    // d'écart couvrait la colonne de bleu et rendait la couleur muette : quand
    // tout est signalé, plus rien ne l'est.
    if ($ecart !== null && $ecart <= -5) {
        return '<span class="h-avance"' . $titre . '>' . $heure . '</span>';
    }

    return $heure;
}

$jours_data  = [];
$total_min   = $recap['total_minutes'];
$total_theo  = $recap['total_theorique'];
$total_abs   = $recap['nb_absences'];
$total_conge = $recap['nb_conges'];
$total_ret   = $recap['nb_retards'];
$total_hsup  = $recap['nb_heures_sup'];

// Solde du mois : réalisé moins théorique. À ne pas confondre avec les
// dépassements cumulés, qui n'additionnent que les journées excédentaires.
// Guillaume affichait « +1h15 » de dépassements pour un mois en déficit de
// dix heures : le salarié signait un document qui disait l'inverse de sa
// situation réelle.
$total_solde = $total_min - $total_theo;

// Heures que les congés ont retirées du théorique. Sans cette précision, un
// lecteur qui connaît le planning (35 h/semaine) ne comprend pas pourquoi le
// théorique du mois n'est que de 124 h.
$total_conge_min = isset($recap['minutes_conges']) ? (int) $recap['minutes_conges'] : 0;
// Jours fériés : deux mesures distinctes. Les heures chômées justifient le
// maintien de salaire d'une journée où l'atelier était fermé ; les heures
// travaillées un jour de fermeture sont celles que le comptable aura à
// traiter. Le module ne les majore pas et ne dit pas si elles sont payées.
// Les tranches hebdomadaires, calculées une fois pour tout le document : la
// ligne de chaque semaine y lit la sienne, le bloc de synthèse lit le cumul.
//
// Les journées du mois voisin servent à reconstituer les semaines à cheval :
// sans elles, les tranches de la semaine du 30/11 au 06/12 vaudraient zéro sur
// novembre ET sur décembre.
$tr_complement = $dp_moteur->minutesSemainesACheval($fk_user_target, $year, $month, $events_by_day);
$tranches      = dolipointage_tranches($recap['days'], $tr_complement, sprintf('%04d-%02d', $year, $month));
$total_ferie_paye_min    = isset($recap['minutes_feries_chomees_payees']) ? (int) $recap['minutes_feries_chomees_payees'] : 0;
$total_ferie_npaye_min   = isset($recap['minutes_feries_chomees_non_payees']) ? (int) $recap['minutes_feries_chomees_non_payees'] : 0;
$total_ferie_trav_min  = isset($recap['minutes_feries_travaillees']) ? (int) $recap['minutes_feries_travaillees'] : 0;
$mention_conges  = ($total_conge_min > 0)
    ? ' (hors ' . dolipointage_format_duration($total_conge_min) . ' de congés)'
    : '';

foreach ($recap['days'] as $date_d => $j) {
    // Prévu : les créneaux du planning, tels qu'ils s'appliquaient CE jour-là
    $prevu = [];
    foreach ($j['creneaux'] as $c) { $prevu[] = $c['debut'].'-'.$c['fin']; }

    // Réalisé : les sessions réellement pointées, dans l'ordre chronologique,
    // quelle que soit leur section. Une journée continue et une journée en
    // deux services s'affichent de la même façon.
    $reel = [];
    foreach ($j['paires'] as $p) {
        $reel[] = [
            'in'      => $p['IN']  ? date('H:i', $p['IN'])  : '',
            'out'     => $p['OUT'] ? date('H:i', $p['OUT']) : '',
            // Écart et verdict de retard propres à CETTE session : ils
            // permettent de marquer la seule heure fautive.
            'ecart'   => isset($p['ECART_IN']) ? $p['ECART_IN'] : null,
            'retard'  => !empty($p['RETARD']),
        ];
    }

    // Semaine ISO : lundi = premier jour. La clé sert au regroupement, les deux
    // bornes servent au libellé — y compris quand elles sortent du mois, ce qui
    // est justement le cas qu'il faut montrer.
    $ts_jour   = strtotime($date_d);
    $lundi     = date('Y-m-d', strtotime('monday this week', $ts_jour));
    $dimanche  = date('Y-m-d', strtotime('sunday this week', $ts_jour));

    $jours_data[] = [
        'date'      => $date_d,
        'sem_cle'   => $lundi,
        'sem_debut' => $lundi,
        'sem_fin'   => $dimanche,
        'label'     => $jours_fr[$j['dow']].' '.substr($date_d, 8, 2),
        'planifie'  => $j['planifie'],
        'futur'     => $j['futur'],
        'statut'    => $j['statut'],
        'prevu'     => $prevu,
        'reel'      => $reel,
        'minutes'   => $j['minutes'],
        'theorique' => $j['theorique'],
        'heures_sup'=> $j['heures_sup'],
        'ecart_jour'=> $j['ecart_jour'],
        'retard'    => $j['retard'],
        'scenario'  => $j['scenario'],
        'conge'     => $j['conge'],
        // CE TABLEAU EST UNE LISTE BLANCHE, et c'est ce qui a produit le défaut
        // du 12/11/2026 : la ligne du jour affichait « (non payé) » sur un jour
        // payé. Non pas parce qu'elle lisait mal le réglage, mais parce que la
        // clé n'arrivait pas jusqu'ici — et une clé absente, empty() la lit
        // comme fausse, donc comme « non payé ». Le compteur du mois, lui,
        // lisait le récapitulatif directement et disait vrai : deux chiffres
        // contradictoires sur le même document.
        //
        // Toute nouvelle donnée de journée affichée par ce document doit être
        // ajoutée ICI. Le classeur et le CSV lisent $recap['days'] sans copie,
        // ce qui explique qu'eux n'aient jamais eu le défaut.
        'ferie_paye' => !empty($j['ferie_paye']),
        'hsup_a_justifier'   => !empty($j['hsup_justifiable']),
        'hsup_explique'      => isset($justifs[$date_d]['HSUP']),
        'retard_a_justifier' => !empty($j['retard_justifiable']),
        'retard_explique'    => isset($justifs[$date_d]['RETARD']),
    ];
}

$mois_label = ucfirst($mois_fr[$month]).' '.$year;
$generated  = date('d/m/Y à H:i');
$db->close();
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="UTF-8">
<title>Récapitulatif <?= htmlspecialchars($mois_label) ?> — <?= htmlspecialchars($nom_employe) ?></title>
<style>
/* ── Style écran ─────────────────────────────────────────── */
*{box-sizing:border-box;margin:0;padding:0}
body{font-family:Arial,sans-serif;font-size:12px;color:#222;background:#f0f0f0;padding:20px}
.page{background:#fff;max-width:800px;margin:0 auto;padding:30px;box-shadow:0 2px 12px rgba(0,0,0,.15)}
.no-print{text-align:center;margin-bottom:16px}
.btn-print{background:#1B3A6B;color:#fff;border:none;padding:10px 28px;border-radius:6px;
  font-size:14px;font-weight:700;cursor:pointer;margin-right:8px}
.btn-print:hover{background:#2E6DA4}
.btn-back{background:#888;color:#fff;border:none;padding:10px 18px;border-radius:6px;
  font-size:14px;cursor:pointer}

/* ── En-tête ─────────────────────────────────────────────── */
.header{background:#1B3A6B;color:#fff;padding:14px 20px;border-radius:4px 4px 0 0;margin-bottom:0}
.header h1{font-size:16px;font-weight:700}
.header p{font-size:11px;opacity:.8;margin-top:3px}
.info-band{background:#e8eef6;border:1px solid #c5d3e8;padding:10px 16px;
  display:flex;justify-content:space-between;align-items:center;margin-bottom:16px}
.info-band .emp-name{font-size:16px;font-weight:700;color:#1B3A6B}
.info-band .period{font-size:13px;color:#555}

/* ── Tableau ─────────────────────────────────────────────── */
table{width:100%;border-collapse:collapse;font-size:11px}
th{background:#1B3A6B;color:#fff;padding:6px 8px;text-align:center;border:1px solid #0f2548}
td{padding:5px 8px;border:1px solid #ddd;text-align:center}
td.day-label{text-align:left;font-weight:600}
tr.semaine td{background:#eef2f7;font-weight:700;border-top:1px solid #c9d4e2;border-bottom:1px solid #c9d4e2}
.sem-partielle{font-weight:400;color:#92400e;font-size:9px}
.sem-theo{font-weight:400;color:#666}
/* Posee dans la cellule du libelle, en ligne. nowrap pour qu'une mention longue
   passe a la ligne d'un bloc plutot que de se couper au milieu d'un horaire. */
.sem-tranches{font-size:8px;font-weight:400;color:#1d4ed8;white-space:nowrap}
.tranches{width:100%;border-collapse:collapse;margin-top:14px;font-size:11px}
.tranches td{padding:4px 8px;border-bottom:1px solid #eef2f7}
.tranches tr.tr-tot td{font-weight:700;background:#eef2f7;border-bottom:1px solid #c9d4e2}
.tranches td.tr-val{text-align:right;width:110px;font-variant-numeric:tabular-nums}
.tranches tr.tr-dont td:first-child{padding-left:26px;color:#1d4ed8}
.tranches tr.tr-dont td.tr-val{color:#1d4ed8}
.note-tranches{font-size:9px;color:#666;margin:6px 2px 0;line-height:1.5}
.note-cheval{font-size:10px;color:#92400e;background:#fffbeb;border:1px solid #fcd34d;border-radius:4px;padding:6px 8px;margin:8px 2px 0;line-height:1.5}

/* ── Les deux pages ──────────────────────────────────────────
   Les reperes ne paraissent QU'A L'IMPRESSION : a l'ecran le document est
   continu, et annoncer « page 1 sur 2 » sur une page qui defile serait faux.
   Chrome n'implemente pas les boites de marge CSS : un numero de page
   automatique est impossible. Ces deux mentions sont vraies par CONSTRUCTION,
   la structure etant toujours detail puis synthese. */
.repere-page{display:none}
.synthese-entete{display:none}
.synthese-qui{font-size:13px;font-weight:700;color:#1B3A6B}
.synthese-qui span{font-weight:400;color:#555;margin-left:8px}
.sem-plus{font-weight:700;color:#1565a8}
.sem-moins{font-weight:700;color:#9a3412}

tr.weekend td{background:#f0f0f0;color:#aaa}
tr.absent  td{background:#fff0f0;color:#c0392b}
/* Congé validé : violet, comme dans la vue hebdomadaire. Ni faute (rouge),
   ni journée travaillée (blanc). */
tr.conge   td{background:#faf5ff;color:#7e22ce}
/* Jour férié chômé : bleu, à lui seul. Ni le gris du repos — le repos
   hebdomadaire relève d'un autre régime —, ni le rouge de l'absence. Ce
   document sert à justifier un maintien de salaire. */
tr.ferie   td{background:#eff6ff;color:#1d4ed8}
.summary-box.s-ferie .val{color:#1d4ed8}
/* Fond ambré pour situer la journée, mais le texte reste lisible : seule
   l'heure réellement en retard est mise en évidence, par .h-retard. */
tr.retard  td{background:#fff8e1}
.h-retard{color:#c0392b;font-weight:700}
.h-avance{color:#2c6fa8}
.ecart-moins{color:#8a6d3b;font-weight:400}
tr.present td{background:#fff}
tr.present:nth-child(even) td{background:#f8fbff}
/* Même bleu d'attente que la vue hebdomadaire : les deux écrans doivent
   distinguer de la même façon une journée à venir d'une journée sans donnée. */
tr.futur   td{background:#f8fbff;color:#7d9dc0}
tr.totals  td{background:#1B3A6B;color:#fff;font-weight:700;border-color:#0f2548}

/* ── Résumé ──────────────────────────────────────────────── */
.summary{display:flex;gap:12px;margin-top:16px;flex-wrap:wrap}
.summary-box{flex:1;min-width:120px;border:2px solid;border-radius:6px;padding:10px;text-align:center}
.summary-box .val{font-size:20px;font-weight:700}
.summary-box .lbl{font-size:10px;color:#555;margin-top:2px}
.s-hours {border-color:#1B3A6B;color:#1B3A6B}
.s-absent{border-color:#c0392b;color:#c0392b}
.s-conge {border-color:#7e22ce;color:#7e22ce}
.s-retard{border-color:#e65100;color:#e65100}
.s-hsup  {border-color:#1565a8;color:#1565a8}
.hsup-ok {color:#15803d;font-weight:400}
.hsup-ko {color:#b45309;font-weight:700}
/* Le solde est la seule case qui compare le réalisé au prévu : il se lit
   avant toutes les autres, d'où le contraste. */
.s-solde-plus {border-color:#1E7A45;color:#1E7A45}
.s-solde-moins{border-color:#c0392b;color:#c0392b}

/* ── Signature ───────────────────────────────────────────── */
.signatures{display:flex;gap:40px;margin-top:28px}
.sig-box{flex:1;text-align:center}
.sig-box .sig-label{font-size:11px;color:#555;margin-bottom:6px}
.sig-line{border-bottom:1px solid #555;height:36px}

/* ── Pied de page ────────────────────────────────────────── */
.footer-doc{margin-top:16px;font-size:9px;color:#aaa;text-align:center;border-top:1px solid #eee;padding-top:8px}

/* ── Impression ──────────────────────────────────────────── */
@media print {
    body{background:#fff;padding:0}
    .page{box-shadow:none;padding:0;max-width:100%}
    .no-print{display:none !important}
    table{font-size:10px}

    /* LEVIER 3 — un pixel de moins par cellule. Trente-sept lignes sur le pire
       mois (mars et aout 2026 : 31 jours et six semaines), deux pixels chacune :
       c'est le plus gros gain du lot, et il ne retire aucune information. */
    th,td{padding:3px 6px}

    /* LEVIER 4 — trois millimetres de marge en moins. Large pour un document
       agrafe, et c'est de la hauteur utile rendue au tableau. */
    @page{margin:12mm 10mm}

    /* LEVIER 5 — le bloc des signatures resserre. Le trait reste assez haut
       pour une signature manuscrite. */
    .signatures{margin-top:18px}
    .sig-line{height:28px}

    /* LEVIER 6 — l'en-tete et le bandeau d'identite. */
    .header{padding:10px 20px}
    .info-band{padding:7px 16px;margin-bottom:12px}

    /* ── LA COUPURE CHOISIE ───────────────────────────────────────────
       La synthese part d'un seul morceau a la page suivante des qu'elle ne
       tient plus sous le tableau. Le tableau n'est donc jamais coupe : 219 mm
       pour 31 jours, 224 avec une sixieme semaine, contre 273 disponibles. */
    .bloc-synthese{break-inside: avoid; page-break-inside: avoid}

    /* Les deux reperes de page, et l'identite en tete de la page 2. */
    .repere-page{display:block;font-size:9px;color:#888;text-align:right;margin-top:6px}
    .synthese-entete{display:flex;justify-content:space-between;align-items:baseline;
        border-bottom:1px solid #c5d3e8;padding-bottom:4px;margin-bottom:4px}
    .synthese-entete .repere-page{margin-top:0;order:2}

    /* LE VERROU DU TFOOT. Chrome ne repete pas la ligne TOTAL ici — verifie le
       13/11/2026 sur octobre, elle ne sort qu'une fois — mais rien ne le
       garantit : un tfoot est un table-footer-group, et un navigateur a le
       droit de le repeter sur chaque page. Un total en double sur un document
       de paie est pire qu'une seconde page. On le fixe. */
    tfoot{display:table-row-group}

    /* ── LE GARDE-FOU ─────────────────────────────────────────────────
       Il ne gagne pas un millimetre. Il decide de ce qui se passe le jour ou
       le document debordera QUAND MEME : la page ne depend pas que de nous —
       un mois de 31 jours a six semaines, un navigateur, une imprimante.
       Alors il doit deborder PROPREMENT. Un encadre coupe en deux sur un
       document signe est pire qu'une seconde page. */
    .summary-box, .tranches, .signatures, .note-cheval, .note-tranches,
    tr.semaine, tr.totals {
        break-inside: avoid;
        page-break-inside: avoid;
    }
}
</style>
</head>
<body>

<!-- Boutons (masqués à l'impression) -->
<div class="no-print">
    <button class="btn-print" onclick="window.print()">🖨️ &nbsp;Imprimer / Enregistrer en PDF</button>
    <button class="btn-back" onclick="window.close()">✕ Fermer</button>
</div>

<div class="page">

    <!-- En-tête -->
    <div class="header">
        <h1>DOLIPOINTAGE — Récapitulatif mensuel</h1>
        <p><?= htmlspecialchars($societe) ?> &nbsp;—&nbsp; Généré le <?= $generated ?></p>
    </div>

    <!-- Infos employé -->
    <div class="info-band">
        <div>
            <div class="emp-name"><?= htmlspecialchars($nom_employe) ?></div>
            <div style="font-size:11px;color:#666;margin-top:3px;">
                <?= $libelle_theorique ?> : <?= dolipointage_format_duration($total_theo) ?><?= $mention_conges ?> &nbsp;|&nbsp;
                Réalisé : <?= dolipointage_format_duration($total_min) ?> &nbsp;|&nbsp;
                <?= (int)$recap['nb_jours_planifies'] ?> jour<?= $recap['nb_jours_planifies']>1?'s':'' ?>
                <?= $sur_repli ? 'comptés par défaut' : ('planifié'.($recap['nb_jours_planifies']>1?'s':'')) ?>
                <?php if ($sur_repli): ?>
                    <br><span style="color:#b45309;">Aucun planning n'est saisi pour cet employé :
                    les heures théoriques reposent sur la durée de journée par défaut,
                    du lundi au vendredi.</span>
                <?php endif; ?>
            </div>
        </div>
        <div class="period">
            <strong><?= htmlspecialchars($mois_label) ?></strong>
        </div>
    </div>

    <!-- Tableau des jours -->
    <table>
        <thead>
            <tr>
                <th style="text-align:left;width:70px">Jour</th>
                <th style="width:90px">Prévu</th>
                <th>Entrée</th>
                <th>Sortie</th>
                <th>Entrée</th>
                <th>Sortie</th>
                <th>Total</th>
                <th>Statut</th>
            </tr>
        </thead>
        <tbody>
        <?php
        // Sous-totaux hebdomadaires — demande du client du 26/08.
        //
        // Les semaines découpent le mois EXACTEMENT : chaque journée appartient
        // à une semaine et une seule, aucune n'est comptée deux fois. Les
        // sous-totaux s'additionnent donc au total du mois, qui reste la somme
        // des journées du mois, avec ses vraies dates.
        //
        // Ce qui est tronqué, c'est la SEMAINE, pas l'addition : celle du 31/08
        // au 06/09 n'apparaît sur le récapitulatif d'août que pour son lundi.
        // Le libellé le dit, sinon on croit à un oubli.
        $sem_minutes = [];
        $sem_theo    = [];
        $sem_jours   = [];
        $sem_fin     = [];
        foreach ($jours_data as $jr_s) {
            $k = $jr_s['sem_cle'];
            if (!isset($sem_minutes[$k])) {
                $sem_minutes[$k] = 0;
                $sem_theo[$k]    = 0;
                $sem_jours[$k]   = 0;
                $sem_fin[$k]     = $jr_s['sem_fin'];
            }
            $sem_minutes[$k] += (int) $jr_s['minutes'];

            // Le théorique de la semaine suit EXACTEMENT la règle du mois :
            // les journées à venir n'y entrent pas, un congé effectivement pris
            // en sort, et un jour férié chômé aussi — dans les trois cas le
            // salarié n'avait pas à faire ces heures.
            //
            // Reproduire cette règle n'est pas un raffinement : sans elle, la
            // somme des théoriques hebdomadaires ne ferait plus le théorique
            // du mois, et le document se contredirait d'une ligne à l'autre.
            // C'est exactement ce qui a été mesuré le 12/11/2026 sur le
            // classeur, dont le sous-total avait la même omission.
            $est_conge = (!empty($jr_s['conge']) && (int) $jr_s['minutes'] === 0);
            $est_ferie = ($jr_s['statut'] === 'ferie_chome');
            if (!$jr_s['futur'] && $jr_s['planifie'] && !$est_conge && !$est_ferie) {
                $sem_theo[$k] += (int) $jr_s['theorique'];
            }
            $sem_jours[$k]++;
        }
        $sem_precedente = null;

        // ── LA LIGNE DE SEMAINE, ÉCRITE UNE SEULE FOIS ──────────────────
        //
        // Elle était dupliquée : une fois avant la première ligne de la
        // semaine suivante, une fois après la dernière ligne du tableau. Le
        // 12/11/2026, j'ai ajouté les tranches à la première et pas à la
        // seconde : la DERNIÈRE semaine de chaque mois n'affichait donc aucune
        // tranche, alors que le mois les comptait. Sur octobre, un lecteur qui
        // additionnait les lignes trouvait 8h10 et lisait 11h28 dans le bloc.
        //
        // Deux rendus du même objet, c'est deux occasions de diverger — la
        // troisième fois cette semaine. Il n'en reste qu'un.
        $ligne_semaine_html = function ($k) use ($sem_minutes, $sem_theo, $sem_jours, $sem_fin, $tranches) {
            $ecart = $sem_minutes[$k] - $sem_theo[$k];
            $txt   = isset($tranches['semaines'][$k]['court']) ? $tranches['semaines'][$k]['court'] : '';

            print '<tr class="semaine">';
            print '<td class="day-label" colspan="6">Semaine du ' . dol_print_date(strtotime($k), 'day')
                . ' au ' . dol_print_date(strtotime($sem_fin[$k]), 'day');
            // 7 jours attendus ; moins, c'est que le mois coupe la semaine.
            if ($sem_jours[$k] < 7) {
                print ' <span class="sem-partielle">semaine à cheval — ' . (int) $sem_jours[$k]
                    . ' jour' . ($sem_jours[$k] > 1 ? 's' : '') . ' sur ce mois</span>';
            }
            // LES TRANCHES SE POSENT ICI, dans la cellule du libellé, et non
            // sous le total. Deux raisons, et la seconde n'est pas de mise en
            // page : elles QUALIFIENT LA SEMAINE, pas le chiffre à côté duquel
            // elles étaient. Et cette cellule fait six colonnes de large quand
            // celle du total en fait une : la ligne cesse d'occuper deux
            // hauteurs, ce qui vaut treize millimètres sur le document.
            //
            // Le texte est écrit par la bibliothèque : les tranches de la
            // semaine, « semaine entière : … » quand elle est à cheval et
            // portée par ce mois, ou « tranches portées sur décembre 2026 »
            // quand c'est l'autre mois qui la porte.
            if ($txt !== '') {
                print ' <span class="sem-tranches">' . htmlspecialchars($txt) . '</span>';
            }
            print '</td>';

            // Réalisé / théorique · écart — l'écart est la DIFFÉRENCE des deux,
            // comme le solde du mois, et non la somme des écarts journaliers :
            // une journée travaillée hors planning compte dans le réalisé sans
            // porter d'écart propre.
            print '<td>' . dolipointage_format_duration($sem_minutes[$k]);
            print ' <span class="sem-theo">/ ' . dolipointage_format_duration($sem_theo[$k]) . '</span>';
            print ' <span class="' . ($ecart < 0 ? 'sem-moins' : 'sem-plus') . '">&middot; '
                . ($ecart < 0 ? '&minus;' : '+') . dolipointage_format_duration(abs($ecart)) . '</span>';
            print '</td>';
            print '<td></td>';
            print '</tr>';
        };
        ?>
        <?php foreach ($jours_data as $i_jr => $jr): ?>
            <?php
            // Le sous-total se pose AVANT la première ligne de la semaine
            // suivante, et après la dernière ligne du tableau.
            // Le sous-total se pose AVANT la première ligne de la semaine
            // suivante, et après la dernière ligne du tableau. Deux appels, un
            // seul rendu.
            if ($sem_precedente !== null && $jr['sem_cle'] !== $sem_precedente) {
                $ligne_semaine_html($sem_precedente);
            }
            ?>
            <?php $sem_precedente = $jr['sem_cle']; ?>
            <?php
            // Le week-end n'est plus une catégorie : ce qui distingue une ligne,
            // c'est d'être planifiée ou non. Un samedi travaillé s'affiche comme
            // un lundi, un mercredi de repos comme un dimanche.
            $tr_class = 'present';
            if ($jr['statut']==='hors_suivi')             $tr_class = 'weekend';
            elseif (!$jr['planifie'] && $jr['minutes'] == 0) $tr_class = 'weekend';
            elseif ($jr['futur'])                        $tr_class = 'futur';
            elseif ($jr['statut']==='conge')             $tr_class = 'conge';
            // Un jour férié chômé n'est ni un congé ni une absence : il a sa
            // propre couleur, parce qu'il a son propre régime.
            elseif ($jr['statut']==='ferie_chome')       $tr_class = 'ferie';
            elseif ($jr['statut']==='ferie_travaille')   $tr_class = 'present';
            elseif ($jr['statut']==='solidarite')        $tr_class = 'present';
            elseif ($jr['statut']==='absent')            $tr_class = 'absent';
            elseif ($jr['statut']==='retard')            $tr_class = 'retard';

            $statut_label = '';
            // Avant le premier badgeage jamais enregistré, le module ne
            // mesurait rien : ce document ne réclame donc ni heures ni absence.
            if ($jr['statut']==='hors_suivi')             $statut_label = 'Non suivi';
            elseif (!$jr['planifie'] && $jr['minutes'] == 0) $statut_label = 'Repos';
            // Aligné sur la vue hebdomadaire : un jour planifié pas encore
            // arrivé est une attente, pas une absence de donnée. Le tiret les
            // rendait indiscernables.
            elseif ($jr['futur'])                        $statut_label = 'À venir';
            elseif ($jr['statut']==='conge')             $statut_label = 'Congé' . ($jr['conge'] && $jr['conge'] !== 'CP' ? ' (' . $jr['conge'] . ')' : '');
            elseif ($jr['statut']==='ferie_chome')       $statut_label = 'Férié chômé' . (empty($jr['ferie_paye']) ? ' (non payé)' : '');
            elseif ($jr['statut']==='ferie_travaille')   $statut_label = 'Férié travaillé';
            elseif ($jr['statut']==='solidarite')        $statut_label = 'Journée de solidarité';
            elseif ($jr['statut']==='absent')            $statut_label = 'Absent';
            // Le fond ambré ne colore plus le texte : le statut porte sa couleur.
            elseif ($jr['statut']==='retard')            $statut_label = '<span class="h-retard">⚠ Retard</span>';
            elseif ($jr['statut']==='present')           $statut_label = '✓ Présent';
            elseif ($jr['statut']==='partiel')           $statut_label = '~ Partiel';

            $vide = (!$jr['planifie'] && $jr['minutes'] == 0) || $jr['futur'];
            $c1 = isset($jr['reel'][0]) ? $jr['reel'][0] : ['in'=>'','out'=>'','ecart'=>null,'retard'=>false];
            $c2 = isset($jr['reel'][1]) ? $jr['reel'][1] : ['in'=>'','out'=>'','ecart'=>null,'retard'=>false];
            ?>
            <tr class="<?= $tr_class ?>">
                <td class="day-label"><?= htmlspecialchars($jr['label']) ?></td>
                <td style="font-size:9px;color:#888;line-height:1.4">
                    <?= implode('<br>', array_map('htmlspecialchars', $jr['prevu'])) ?>
                    <?php if ($jr['scenario'] === 'DEGRADE' && $jr['planifie']): ?>
                        <?php /* Ce jour-là l'atelier était basculé : les horaires affichés
                                 sont ceux du planning « conditions anormales », et non du
                                 planning normal. Sans ce repère, la ligne est incompréhensible. */ ?>
                        <br><span style="color:#b45309;font-weight:700">cond. anormales</span>
                    <?php endif; ?>
                </td>
                <td><?= dpHeureEntree($c1, $vide) ?></td>
                <td><?= $c1['out'] ?: ($vide ? '' : '—') ?></td>
                <td><?= dpHeureEntree($c2, true) ?></td>
                <td><?= $c2['out'] ?: '' ?></td>
                <td style="font-weight:<?= $jr['minutes']>0?'700':'400' ?>">
                    <?= $jr['minutes']>0 ? dolipointage_format_duration($jr['minutes']) : ($vide ? '' : '—') ?>
                    <?php if ($jr['ecart_jour'] > 0): ?>
                        <br><small style="color:#1565a8;font-weight:400">+<?= dolipointage_format_duration($jr['ecart_jour']) ?></small>
                        <?php /* La mention ne porte que sur les dépassements qui appellent
                                 une explication : au-delà du seuil, et sur une journée dont
                                 le planning est connu. Les autres n'ont rien à justifier,
                                 et les marquer « non justifié » serait un reproche infondé. */ ?>
                        <?php if ($jr['hsup_explique']): ?>
                            <br><small class="hsup-ok">expliqué</small>
                        <?php elseif ($jr['hsup_a_justifier']): ?>
                            <br><small class="hsup-ko">non justifié</small>
                        <?php endif; ?>
                    <?php elseif ($jr['ecart_jour'] < 0): ?>
                        <?php /* Le déficit s'affiche comme le dépassement : un décompte
                                 qui ne montrerait que les heures en plus serait partial. */ ?>
                        <br><small class="ecart-moins">&minus;<?= dolipointage_format_duration(abs($jr['ecart_jour'])) ?></small>
                    <?php endif; ?>
                </td>
                <td><?= $statut_label ?>
                    <?php /* La mention du retard va sous le STATUT, pas sous l'écart :
                             la colonne Total porte l'écart de la journée, qui est une
                             affaire de durée travaillée. Un retard est une affaire
                             d'heure d'arrivée. Les mêler dans la même case laisserait
                             croire qu'une seule explication couvre les deux. */ ?>
                    <?php if ($jr['retard_explique']): ?>
                        <br><small class="hsup-ok">expliqué</small>
                    <?php elseif ($jr['retard_a_justifier']): ?>
                        <br><small class="hsup-ko">non justifié</small>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if ($sem_precedente !== null) { $ligne_semaine_html($sem_precedente); } ?>
        </tbody>
        <tfoot>
            <tr class="totals">
                <td class="day-label">TOTAL</td>
                <td colspan="5" style="text-align:right;font-size:10px">
                    <?= $libelle_theorique ?> : <?= dolipointage_format_duration($total_theo) ?><?= $mention_conges ?>
                </td>
                <td><?= dolipointage_format_duration($total_min) ?></td>
                <td><?= $total_abs ?> abs.<?= $total_conge ? ' / '.$total_conge.' cong.' : '' ?> / <?= $total_ret ?> ret.</td>
            </tr>
        </tfoot>
    </table>

    <?php
    // ── POURQUOI CE DOCUMENT FAIT DEUX PAGES, ET POURQUOI C'EST ASSUMÉ ──
    //
    // MESURE DU 13/11/2026, déduite de la CSS : le tableau d'un mois de
    // 31 jours occupe 219 mm avec son en-tête, la synthèse 158 mm. Une page A4
    // à 12 mm de marges en offre 273. Les deux ensemble, 377 mm, ne tiennent
    // pas — et il manque 104 mm, pas trois.
    //
    // Pour tout faire entrer il faudrait descendre les lignes de jour de 5 mm
    // à 1,7 mm, soit une police de quatre pixels, avec quatre horaires, un
    // total, un écart et un statut par ligne. Un document de paie que personne
    // ne peut lire ne vaut pas mieux qu'un document de deux pages.
    //
    // DONC DEUX PAGES, MAIS LA COUPURE EST CHOISIE. Sans ce bloc, le navigateur
    // coupait le mois en deux — le 25 sur la page 1, le 26 sur la page 2 —, ce
    // qui est la seule frontière qui ne se lit pas. Elle tombe désormais entre
    // le DÉTAIL et la SYNTHÈSE, qui sont deux lectures différentes.
    //
    // break-inside sur le bloc entier, et non une coupure forcée : si un jour
    // la synthèse tenait sous le tableau, rien ne se forcerait.
    ?>
    <div class="repere-page">Page 1 sur 2 — détail du mois</div>

    <div class="bloc-synthese">
    <?php
    // LA PAGE 2 PORTE LES SIGNATURES : elle doit dire de qui elle parle. Sans
    // ce rappel, elle commençait par des encadrés anonymes, et un document
    // signé dont la page de signature ne nomme personne ne vaut rien.
    ?>
    <div class="synthese-entete">
        <div class="repere-page">Page 2 sur 2 — synthèse et signatures</div>
        <div class="synthese-qui"><?= htmlspecialchars($nom_employe) ?>
            <span><?= htmlspecialchars($mois_label) ?></span></div>
    </div>

    <!-- Résumé -->
    <div class="summary">
        <div class="summary-box s-hours">
            <div class="val"><?= dolipointage_format_duration($total_min) ?></div>
            <div class="lbl">Heures travaillées</div>
        </div>
        <div class="summary-box s-absent">
            <div class="val"><?= $total_abs ?></div>
            <div class="lbl">Jour<?= $total_abs>1?'s':'' ?> d'absence</div>
        </div>
        <div class="summary-box s-conge">
            <div class="val"><?= $total_conge ?></div>
            <div class="lbl">Jour<?= $total_conge>1?'s':'' ?> de congé</div>
        </div>
        <?php
        // DEUX LIGNES, PARCE QUE CE SONT DEUX CHOSES. Le maintien de salaire
        // n'est pas automatique : il suppose notamment une ancienneté. Le
        // module ne la vérifie pas — il présente ce que l'atelier a déclaré,
        // ventilé, pour que le comptable n'ait pas à le redemander.
        ?>
        <div class="summary-box s-ferie">
            <div class="val"><?= dolipointage_format_duration($total_ferie_paye_min) ?></div>
            <div class="lbl">Heures fériées chômées payées</div>
        </div>
        <div class="summary-box s-ferie">
            <div class="val"><?= dolipointage_format_duration($total_ferie_npaye_min) ?></div>
            <div class="lbl">Heures fériées chômées non payées</div>
        </div>
        <?php
        // AFFICHÉE MÊME À ZÉRO, et c'est délibéré : une ligne absente ne se
        // remarque pas, et c'est celle-là qui appellera un traitement de paie
        // le jour où un salarié aura travaillé un jour de fermeture. Le module
        // ne majore rien et ne décide pas de ce qui est payé : il rend visible.
        ?>
        <div class="summary-box s-ferie">
            <div class="val"><?= dolipointage_format_duration($total_ferie_trav_min) ?></div>
            <div class="lbl">Heures fériées travaillées</div>
        </div>
        <div class="summary-box s-retard">
            <div class="val"><?= $total_ret ?></div>
            <div class="lbl">Retard<?= $total_ret>1?'s':'' ?></div>
        </div>
        <div class="summary-box s-hsup">
            <div class="val"><?= $total_hsup>0?'+'.dolipointage_format_duration($total_hsup):'0' ?></div>
            <?php /* « au planning », et non « cumulés » : deux chiffres voisins
                     qui ne mesurent pas la même chose finissent additionnés. Celui-ci
                     est l'écart aux horaires prévus, justifiable par le salarié ; les
                     tranches ci-dessous comptent au-delà de 35 h par semaine. */ ?>
            <div class="lbl">Dépassements au planning</div>
        </div>
        <div class="summary-box <?= $total_solde < 0 ? 's-solde-moins' : 's-solde-plus' ?>">
            <div class="val"><?= ($total_solde < 0 ? '−' : '+') . dolipointage_format_duration(abs($total_solde)) ?></div>
            <div class="lbl">Solde du mois</div>
        </div>
    </div>

    <?php
    // ── LES TRANCHES DU MOIS ────────────────────────────────────────────
    //
    // Présentées comme le client les a écrites : le total, puis trois lignes
    // « dont ». Pas des encadrés : trois cases de plus dans la rangée
    // rendraient les onze illisibles, et surtout le mot « dont » dit ce
    // qu'aucune case ne peut dire — que ces heures sont DÉJÀ dans le total,
    // et qu'elles ne s'y ajoutent pas.
    //
    // Les trois paraissent même à zéro : c'est un document de paie, et une
    // ligne absente ne se remarque pas.
    $tr_lib = dolipointage_tranches_libelles();
    $tr_m   = $tranches['mois'];
    ?>
    <table class="tranches">
        <?php
        // PAS « Heures travaillées » : ce total ne compte que les semaines
        // RATTACHÉES à ce mois, et il inclut leurs journées du mois voisin. Sur
        // octobre 2026 il vaut 206h28 quand le mois réalise 188h06 — deux
        // chiffres de même nom qui diffèrent de dix-huit heures sur un document
        // de paie, c'est un piège. Celui-ci est la base des trois tranches, et
        // leur somme doit lui être égale : c'est l'invariant du bloc.
        ?>
        <tr class="tr-tot">
            <td>Heures des semaines rattachées à ce mois</td>
            <td class="tr-val"><?= dolipointage_format_duration($tr_m['minutes']) ?></td>
        </tr>
        <?php foreach (['c25', 's25', 's50'] as $tr_cle): ?>
            <tr class="tr-dont">
                <td><?= htmlspecialchars($tr_lib[$tr_cle]) ?></td>
                <td class="tr-val"><?= dolipointage_format_duration($tr_m[$tr_cle]) ?></td>
            </tr>
        <?php endforeach; ?>
    </table>
    <?php
    // LA MENTION QUI EMPÊCHE LE DOUBLE PAIEMENT. Elle n'apparaît que les mois
    // qui portent une semaine à cheval : une mise en garde affichée tous les
    // mois cesse d'être lue le troisième mois.
    $tr_mention = dolipointage_tranches_mention($tranches);
    if ($tr_mention !== ''): ?>
        <div class="note-cheval"><?= htmlspecialchars($tr_mention) ?></div>
    <?php endif; ?>
    <?php
    // UNE SEULE NOTE, et elle couvre les deux sujets. Les deux paragraphes
    // d'avant se répétaient : chacun expliquait que la somme des semaines fait
    // le mois, chacun parlait de la semaine à cheval. Huit lignes pour trois
    // idées. Rien n'est retiré, et l'encadré ambre ci-dessus est intact.
    ?>
    <div class="note-tranches">
        Les sous-totaux hebdomadaires s'additionnent au total du mois ; une semaine à
        cheval n'y figure que pour ses journées de ce mois-ci, les autres étant sur le
        récapitulatif du mois voisin. Les heures d'un congé pris ou d'un jour férié
        chômé n'entrent ni dans le prévu, ni dans les tranches : elles sont comptées à
        part ci-dessus. Les <b>tranches</b> se calculent sur la <b>semaine civile
        entière</b>, journées du mois voisin comprises, puis s'additionnent.
        <b>Le module ne calcule aucun montant</b> : il range les heures et rappelle le taux.
    </div>

    <!-- Signatures -->
    <div class="signatures">
        <div class="sig-box">
            <div class="sig-label">Signature de l'employé</div>
            <div class="sig-line"></div>
            <div style="font-size:10px;color:#888;margin-top:4px;"><?= htmlspecialchars($nom_employe) ?></div>
        </div>
        <div class="sig-box">
            <div class="sig-label">Signature du responsable</div>
            <div class="sig-line"></div>
            <div style="font-size:10px;color:#888;margin-top:4px;"><?= htmlspecialchars($societe) ?></div>
        </div>
    </div>

    <!-- Pied de page -->
    <div class="footer-doc">
        <?php
        // Les jours calculés sous un scénario dégradé ne sont signalés que
        // s'il y en a : sur un mois normal, cette ligne n'apparaît pas.
        $nb_degrade = 0;
        foreach ($jours_data as $jr) {
            if ($jr['scenario'] === 'DEGRADE' && $jr['planifie']) { $nb_degrade++; }
        }
        if ($nb_degrade > 0) {
            print '<div style="margin-bottom:6px;color:#b45309;">'
                . $nb_degrade . ' journée' . ($nb_degrade > 1 ? 's' : '')
                . ' calculée' . ($nb_degrade > 1 ? 's' : '')
                . ' sur le planning « conditions anormales », l\'atelier ayant été basculé'
                . ' ce' . ($nb_degrade > 1 ? 's' : '') . ' jour' . ($nb_degrade > 1 ? 's' : '') . '-là.</div>';
        }
        ?>
        <?php
        // Constat 4.11 — la date d'édition figurait déjà en pied de page sans
        // qu'on dise à quoi elle sert. Un pointage peut être corrigé après
        // coup ; le document reste alors imprimé, signé, et faux. Le gel des
        // mois passés rend ce cas rare, la dérogation le laisse possible :
        // autant que le document porte sa propre limite.
        ?>
        <div style="margin-bottom:6px;">
            Ce document reflète les pointages au moment de son édition.
            Une correction ultérieure peut le rendre obsolète.
        </div>
        Document généré par DOLIPOINTAGE — DOLIEXPERT &nbsp;|&nbsp; <?= $generated ?>
    </div>
    </div><!-- /.bloc-synthese -->

</div>

<script>
// Ouverture automatique de la boîte d'impression si paramètre autoprint
<?php if (GETPOST('autoprint','int')): ?>
window.addEventListener('load', function(){ window.print(); });
<?php endif; ?>
</script>
</body>
</html>
