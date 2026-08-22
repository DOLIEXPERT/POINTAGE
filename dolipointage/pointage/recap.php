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

if (!$user->rights->dolipointage->tableau_bord) { accessforbidden(); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$fk_user_target = (int)GETPOST('fk_user', 'int');
$month          = (int)(GETPOST('month','int') ?: date('m'));
$year           = (int)(GETPOST('year', 'int') ?: date('Y'));

if ($fk_user_target <= 0) {
    header('Location: index.php'); exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES EMPLOYÉ
// ─────────────────────────────────────────────────────────────────────
$sql_u = "SELECT u.rowid, u.firstname, u.lastname,"
    . " COALESCE(c.duree_journee, 480) as duree_journee"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=u.rowid AND c.entity=".(int)$conf->entity
    . " WHERE u.rowid=".$fk_user_target." LIMIT 1";
$res_u = $db->query($sql_u);
if (!$res_u || $db->num_rows($res_u)===0) { header('Location: index.php'); exit; }
$emp = $db->fetch_object($res_u); $db->free($res_u);

$nom_employe = trim($emp->firstname.' '.$emp->lastname);
$duree_theo  = (int)$emp->duree_journee;
$mode        = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);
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
    . " AND DATE(e.pointage_dt) BETWEEN '".$db->escape($date_start)."'"
    . "   AND '".$db->escape($date_end)."'"
    . " AND e.corrected=0 ORDER BY e.pointage_dt ASC";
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
// ─────────────────────────────────────────────────────────────────────
$nb_jours   = (int)date('t', mktime(0,0,0,$month,1,$year));
$jours_data = [];
$total_min  = 0;
$total_abs  = 0;
$total_ret  = 0;
$total_hsup = 0;

$jours_fr = ['','Lun','Mar','Mer','Jeu','Ven','Sam','Dim'];
$mois_fr  = ['','janvier','février','mars','avril','mai','juin',
             'juillet','août','septembre','octobre','novembre','décembre'];

for ($d=1; $d<=$nb_jours; $d++) {
    $date_d = sprintf('%04d-%02d-%02d', $year, $month, $d);
    $dow    = (int)date('N', strtotime($date_d));
    $evs    = $events_by_day[$date_d] ?? [];
    $is_future = ($date_d > $today_ymd);

    $row = [
        'date'=>$date_d, 'dow'=>$dow,
        'label'    => $jours_fr[$dow].' '.sprintf('%02d',$d),
        'weekend'  => $dow>=6, 'futur'=>$is_future,
        'minutes'  => 0,
        'in_matin' =>'','out_matin'=>'',
        'in_aprem' =>'','out_aprem'=>'',
        'retard'=>false,'anomalie'=>false,'statut'=>'absent',
    ];

    if ($dow>=6||$is_future) { $jours_data[]=$row; continue; }
    if (empty($evs))         {
        $total_abs++;
        $jours_data[]=$row; continue;
    }

    $sections = ($mode==2) ? ['MATIN','APREM'] : ['UNIQUE'];
    $min_jour = 0;
    foreach ($sections as $sec) {
        $ts_in=$ts_out=null;
        foreach ($evs as $ev) {
            if ($ev->section!==$sec) continue;
            if ($ev->type_pointage==='IN'  && $ts_in===null)  $ts_in  = $db->jdate($ev->pointage_dt);
            if ($ev->type_pointage==='OUT' && $ts_out===null) $ts_out = $db->jdate($ev->pointage_dt);
        }
        $h_in  = $ts_in  ? date('H:i',$ts_in)  : '';
        $h_out = $ts_out ? date('H:i',$ts_out) : '';
        if ($sec==='MATIN'||$sec==='UNIQUE') {
            $row['in_matin']=$h_in; $row['out_matin']=$h_out;
        } else {
            $row['in_aprem']=$h_in; $row['out_aprem']=$h_out;
        }
        if ($ts_in&&$ts_out&&$ts_out>$ts_in) {
            $min_jour += (int)round(($ts_out-$ts_in)/60);
        }
    }
    foreach ($evs as $ev) {
        if ($ev->anomaly_type==='RETARD') $row['retard']=true;
        if ($ev->is_anomaly&&$ev->anomaly_type!=='RETARD') $row['anomalie']=true;
    }
    $row['minutes']=$min_jour;
    $row['statut'] = $min_jour>0 ? ($row['retard']?'retard':'present') : 'partiel';
    $hsup = max(0,$min_jour-$duree_theo);
    $total_min  += $min_jour;
    $total_hsup += $hsup;
    if ($row['retard']) $total_ret++;
    $jours_data[]=$row;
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

tr.weekend td{background:#f0f0f0;color:#aaa}
tr.absent  td{background:#fff0f0;color:#c0392b}
tr.retard  td{background:#fff8e1;color:#e65100}
tr.present td{background:#fff}
tr.present:nth-child(even) td{background:#f8fbff}
tr.futur   td{background:#fafafa;color:#ccc}
tr.totals  td{background:#1B3A6B;color:#fff;font-weight:700;border-color:#0f2548}

/* ── Résumé ──────────────────────────────────────────────── */
.summary{display:flex;gap:12px;margin-top:16px;flex-wrap:wrap}
.summary-box{flex:1;min-width:120px;border:2px solid;border-radius:6px;padding:10px;text-align:center}
.summary-box .val{font-size:20px;font-weight:700}
.summary-box .lbl{font-size:10px;color:#555;margin-top:2px}
.s-hours {border-color:#1B3A6B;color:#1B3A6B}
.s-absent{border-color:#c0392b;color:#c0392b}
.s-retard{border-color:#e65100;color:#e65100}
.s-hsup  {border-color:#1565a8;color:#1565a8}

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
    th,td{padding:4px 6px}
    @page{margin:15mm 10mm}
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
                Durée théorique : <?= dolipointage_format_duration($duree_theo) ?>/jour &nbsp;|&nbsp;
                Mode : <?= $mode==2 ? '2 sections (matin + après-midi)' : '1 section (journée entière)' ?>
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
                <th style="text-align:left;width:80px">Jour</th>
                <th>Entrée<?= $mode==2 ? '<br><small>Matin</small>' : '' ?></th>
                <th>Sortie<?= $mode==2 ? '<br><small>Matin</small>' : '' ?></th>
                <?php if ($mode==2): ?>
                <th>Entrée<br><small>A-midi</small></th>
                <th>Sortie<br><small>A-midi</small></th>
                <?php endif; ?>
                <th>Total</th>
                <th>Statut</th>
            </tr>
        </thead>
        <tbody>
        <?php foreach ($jours_data as $jr): ?>
            <?php
            $tr_class = 'present';
            if ($jr['weekend'])            $tr_class = 'weekend';
            elseif ($jr['futur'])          $tr_class = 'futur';
            elseif ($jr['statut']==='absent')  $tr_class = 'absent';
            elseif ($jr['statut']==='retard')  $tr_class = 'retard';

            $statut_label = '';
            if ($jr['weekend'])             $statut_label = 'Week-end';
            elseif ($jr['futur'])           $statut_label = '—';
            elseif ($jr['statut']==='absent')   $statut_label = 'Absent';
            elseif ($jr['statut']==='retard')   $statut_label = '⚠ Retard';
            elseif ($jr['statut']==='present')  $statut_label = '✓ Présent';
            elseif ($jr['statut']==='partiel')  $statut_label = '~ Partiel';
            ?>
            <tr class="<?= $tr_class ?>">
                <td class="day-label"><?= htmlspecialchars($jr['label']) ?></td>
                <td><?= $jr['in_matin']  ?: ($jr['weekend']||$jr['futur'] ? '' : '—') ?></td>
                <td><?= $jr['out_matin'] ?: ($jr['weekend']||$jr['futur'] ? '' : '—') ?></td>
                <?php if ($mode==2): ?>
                <td><?= $jr['in_aprem']  ?: ($jr['weekend']||$jr['futur'] ? '' : '—') ?></td>
                <td><?= $jr['out_aprem'] ?: ($jr['weekend']||$jr['futur'] ? '' : '—') ?></td>
                <?php endif; ?>
                <td style="font-weight:<?= $jr['minutes']>0?'700':'400' ?>">
                    <?= $jr['minutes']>0 ? dolipointage_format_duration($jr['minutes']) : ($jr['weekend']||$jr['futur']?'':'—') ?>
                </td>
                <td><?= $statut_label ?></td>
            </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr class="totals">
                <td class="day-label">TOTAL</td>
                <td colspan="<?= $mode==2?4:2 ?>"></td>
                <td><?= dolipointage_format_duration($total_min) ?></td>
                <td><?= $total_abs ?> abs. / <?= $total_ret ?> ret.</td>
            </tr>
        </tfoot>
    </table>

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
        <div class="summary-box s-retard">
            <div class="val"><?= $total_ret ?></div>
            <div class="lbl">Retard<?= $total_ret>1?'s':'' ?></div>
        </div>
        <div class="summary-box s-hsup">
            <div class="val"><?= $total_hsup>0?'+'.dolipointage_format_duration($total_hsup):'0' ?></div>
            <div class="lbl">Heures sup.</div>
        </div>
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
        Document généré par DOLIPOINTAGE — DOLIEXPERT &nbsp;|&nbsp; <?= $generated ?>
    </div>

</div>

<script>
// Ouverture automatique de la boîte d'impression si paramètre autoprint
<?php if (GETPOST('autoprint','int')): ?>
window.addEventListener('load', function(){ window.print(); });
<?php endif; ?>
</script>
</body>
</html>
