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

if (!$user->rights->dolipointage->tableau_bord) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))         { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$filter_month = (int)(GETPOST('filter_month','int') ?: date('m'));
$filter_year  = (int)(GETPOST('filter_year', 'int') ?: date('Y'));

$date_start = sprintf('%04d-%02d-01', $filter_year, $filter_month);
$date_end   = date('Y-m-t', mktime(0,0,0,$filter_month,1,$filter_year));
$today_ymd  = date('Y-m-d');
$mode       = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);

// ─────────────────────────────────────────────────────────────────────
// LISTE DES EMPLOYÉS
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname,"
    . " COALESCE(c.duree_journee, 480) as duree_journee"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user=u.rowid AND c.entity=".(int)$conf->entity
    . " WHERE u.statut=1 AND u.employee=1"
    . " AND u.entity IN (0,".(int)$conf->entity.")"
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
    . " WHERE e.entity=" . (int)$conf->entity
    . " AND DATE(e.pointage_dt) BETWEEN '".$db->escape($date_start)."' AND '".$db->escape($date_end)."'"
    . " AND e.corrected=0"
    . " ORDER BY e.fk_user, e.pointage_dt ASC";
$res_ev = $db->query($sql_ev);

$all_events = [];
$nb_anomalies_mois = 0;
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $all_events[$obj->fk_user][$ymd][] = $obj;
        if ($obj->is_anomaly) $nb_anomalies_mois++;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// CALCUL DES STATS MENSUELLES PAR EMPLOYÉ
// ─────────────────────────────────────────────────────────────────────
$nb_jours_mois  = (int) date('t', mktime(0,0,0,$filter_month,1,$filter_year));
$stats_employes = [];
$total_h_mois   = 0;
$total_absences = 0;
$total_retards  = 0;

// Nb jours ouvrés écoulés dans le mois (pour la progression)
$nb_jours_ouvres = 0;
for ($d = 1; $d <= $nb_jours_mois; $d++) {
    $date_d = sprintf('%04d-%02d-%02d', $filter_year, $filter_month, $d);
    $dow    = (int) date('N', strtotime($date_d));
    if ($dow < 6 && $date_d <= $today_ymd) $nb_jours_ouvres++;
}

foreach ($employees as $emp) {
    $uid        = (int)$emp->rowid;
    $duree_theo = (int)$emp->duree_journee;
    $minutes    = 0;
    $absences   = 0;
    $retards    = 0;
    $h_sup      = 0;

    for ($d = 1; $d <= $nb_jours_mois; $d++) {
        $date_d = sprintf('%04d-%02d-%02d', $filter_year, $filter_month, $d);
        $dow    = (int) date('N', strtotime($date_d));
        if ($dow >= 6) continue;
        if ($date_d > $today_ymd) continue;

        $evs_jour = $all_events[$uid][$date_d] ?? [];
        if (empty($evs_jour)) { $absences++; continue; }

        $min_jour = 0;
        $sections = ($mode == 2) ? ['MATIN','APREM'] : ['UNIQUE'];
        foreach ($sections as $sec) {
            $ts_in = $ts_out = null;
            foreach ($evs_jour as $ev) {
                if ($ev->section !== $sec) continue;
                if ($ev->type_pointage === 'IN'  && $ts_in  === null) $ts_in  = $db->jdate($ev->pointage_dt);
                if ($ev->type_pointage === 'OUT' && $ts_out === null) $ts_out = $db->jdate($ev->pointage_dt);
            }
            if ($ts_in && $ts_out && $ts_out > $ts_in) {
                $min_jour += (int) round(($ts_out - $ts_in) / 60);
            }
        }
        foreach ($evs_jour as $ev) {
            if ($ev->anomaly_type === 'RETARD') { $retards++; break; }
        }
        $h_sup   += max(0, $min_jour - $duree_theo);
        $minutes += $min_jour;
    }

    $total_h_mois   += $minutes;
    $total_absences += $absences;
    $total_retards  += $retards;

    $minutes_theo = $nb_jours_ouvres * $duree_theo;
    $pct = ($minutes_theo > 0) ? (int)round(($minutes / $minutes_theo) * 100) : 0;

    $stats_employes[$uid] = [
        'nom'      => trim($emp->firstname.' '.$emp->lastname),
        'minutes'  => $minutes,
        'absences' => $absences,
        'retards'  => $retards,
        'h_sup'    => $h_sup,
        'pct'      => $pct,
    ];
}

// ─────────────────────────────────────────────────────────────────────
// PRÉSENCE DU JOUR
// ─────────────────────────────────────────────────────────────────────
$today_status  = [];
$last_pointage = [];

foreach ($employees as $emp) {
    $uid     = (int)$emp->rowid;
    $evs     = $all_events[$uid][$today_ymd] ?? [];
    $has_in  = false;
    $has_out = false;
    $last_ts = null;
    foreach ($evs as $ev) {
        if ($ev->type_pointage === 'IN')  { $has_in  = true; $last_ts = $db->jdate($ev->pointage_dt); }
        if ($ev->type_pointage === 'OUT') { $has_out = true; $last_ts = $db->jdate($ev->pointage_dt); }
    }
    if ($has_in && $has_out) $today_status[$uid] = 'sorti';
    elseif ($has_in)          $today_status[$uid] = 'present';
    else                      $today_status[$uid] = 'absent';
    $last_pointage[$uid] = $last_ts;
}

$nb_presents_today = count(array_filter($today_status, fn($s) => $s === 'present'));
$nb_sortis_today   = count(array_filter($today_status, fn($s) => $s === 'sorti'));
$nb_absents_today  = count(array_filter($today_status, fn($s) => $s === 'absent'));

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
.dp-period{display:flex;align-items:center;gap:6px}
.dp-period select{font-size:13px;padding:6px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111;height:34px}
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
.dp-leg-item{display:flex;align-items:center;gap:6px;font-size:14px;color:#666}
.dp-dot{width:7px;height:7px;border-radius:50%;flex-shrink:0}
.dp-dot-green{background:#16a34a}
.dp-dot-blue{background:#2563eb}
.dp-dot-gray{background:#d1d5db}
.dp-pills{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:28px}
.dp-pill{display:flex;align-items:center;gap:8px;padding:8px 12px;border:1px solid #e5e7eb;border-radius:8px;background:#fff;cursor:pointer;text-decoration:none}
.dp-pill:hover{background:#f9fafb}
.dp-pill-av{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
.dp-pill-name{font-size:15px;color:#111;line-height:1.3}
.dp-pill-sub{font-size:13px;color:#aaa;margin-top:1px}
.dp-table-wrap{border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;margin-bottom:28px}
.dp-table{width:100%;border-collapse:collapse;table-layout:fixed}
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
.dp-actions{display:flex;gap:6px;justify-content:flex-end}
.dp-export{display:flex;align-items:center;gap:8px;padding:14px 16px;border:1px solid #e5e7eb;border-radius:10px;flex-wrap:wrap;background:#fafafa}
.dp-export select{font-size:13px;padding:5px 10px;border:1px solid #d1d5db;border-radius:6px;background:#fff;color:#111;height:32px}
.dp-export .dp-lbl{font-size:12px;color:#888;white-space:nowrap}
.dp-btn-export{font-size:13px;padding:5px 18px;border-radius:6px;background:#111;color:#fff;border:none;cursor:pointer;height:32px;margin-left:auto}
.dp-btn-export:hover{background:#333}
.dp-shortcuts{display:flex;gap:8px;flex-wrap:wrap;margin-top:24px}
.dp-shortcut{font-size:13px;padding:7px 14px;border:1px solid #e5e7eb;border-radius:6px;color:#555;text-decoration:none;background:#fff}
.dp-shortcut:hover{background:#f9fafb;color:#111}
.dp-shortcut.danger{color:#b91c1c;border-color:#fecaca}
.dp-shortcut.danger:hover{background:#fff5f5}
</style>
CSS;

print '<div class="dp-page">';

// ── Barre supérieure ──────────────────────────────────────────────────
print '<div class="dp-topbar">';
print '<form method="GET" action="'.dol_escape_htmltag($_SERVER['PHP_SELF']).'" style="display:contents;">';
print '<div class="dp-period">';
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
print '<button type="submit" class="dp-btn-primary">Afficher</button>';
print '</div>';
print '</form>';
print '</div>';

// ── KPIs mensuels ────────────────────────────────────────────────────
print '<div class="dp-section">Récapitulatif — '.dol_escape_htmltag($mois_label).'</div>';
print '<div class="dp-kpi-row">';
$kpis = [
    ['lbl'=>'Total heures',  'val'=>dolipointage_format_duration($total_h_mois), 'cls'=>'',                                    'note'=>'mois en cours'],
    ['lbl'=>'Absences',      'val'=>$total_absences,                             'cls'=>$total_absences>0?'v-alert':'',        'note'=>'jours-employés'],
    ['lbl'=>'Retards',       'val'=>$total_retards,                              'cls'=>$total_retards>0?'v-warn':'',          'note'=>'ce mois'],
    ['lbl'=>'Anomalies',     'val'=>$nb_anomalies_mois,                          'cls'=>$nb_anomalies_mois>0?'v-warn':'',      'note'=>'à corriger'],
];
foreach ($kpis as $k) {
    print '<div class="dp-kpi">';
    print '<div class="dp-kpi-lbl">'.dol_escape_htmltag($k['lbl']).'</div>';
    print '<div class="dp-kpi-val '.dol_escape_htmltag($k['cls']).'">'.dol_escape_htmltag((string)$k['val']).'</div>';
    print '<div class="dp-kpi-note">'.dol_escape_htmltag($k['note']).'</div>';
    print '</div>';
}
print '</div>';

print '<div class="dp-divider"></div>';

// ── Présence du jour ─────────────────────────────────────────────────
print '<div class="dp-section">Présence aujourd\'hui — '.dol_print_date(dol_now(),'day').'</div>';
print '<div class="dp-legend">';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-green"></span>En atelier ('.$nb_presents_today.')</div>';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-blue"></span>Sorti ('.$nb_sortis_today.')</div>';
print '<div class="dp-leg-item"><span class="dp-dot dp-dot-gray"></span>Absent ('.$nb_absents_today.')</div>';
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
    } elseif ($statut === 'sorti') {
        $dot = 'dp-dot-blue';
        $sub = 'Sorti'.($last ? ' à '.date('H\hi', $last) : '');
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
    print '<col style="width:28%"><col style="width:14%"><col style="width:11%">';
    print '<col style="width:11%"><col style="width:16%"><col style="width:20%">';
    print '</colgroup>';
    print '<thead><tr>';
    print '<th>Employé</th><th class="r">Heures</th><th class="c">Absences</th>';
    print '<th class="c">Retards</th><th>Progression</th><th class="r">Actions</th>';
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
$bar_color = '#16a34a';
$bar_width = min($pct, 100);
print '<td><div class="dp-bar-wrap"><div class="dp-bar-bg"><div class="dp-bar-fg" style="width:'.$bar_width.'%;background:'.$bar_color.'"></div></div><span class="dp-bar-pct" style="color:'.($pct>100?'#16a34a':'#bbb').'">'.$pct.'%</span></div></td>';
        print '<td><div class="dp-actions">';
        print '<a href="list.php?filter_user='.$uid.'&filter_date='.date('Y-m-d').'" class="butAction" style="font-size:13px;padding:6px 14px;">Pointages</a>';
        print '<a href="recap.php?fk_user='.$uid.'&month='.$filter_month.'&year='.$filter_year.'" class="butAction" style="font-size:13px;padding:6px 14px;">PDF</a>';
        print '</div></td>';
        print '</tr>';
    }
    print '</tbody></table></div>';
}

// ── Export PDF ────────────────────────────────────────────────────────
print '<div class="dp-divider"></div>';
print '<div class="dp-section">Export PDF mensuel</div>';
print '<form method="GET" action="recap.php" target="_blank">';
print '<div class="dp-export">';
print '<span class="dp-lbl">Employé</span>';
print '<select name="fk_user" required style="min-width:180px;">';
print '<option value="">— Choisir —</option>';
foreach ($employees as $emp) {
    $uid = (int)$emp->rowid;
    $nom = trim($emp->firstname.' '.$emp->lastname);
    print '<option value="'.$uid.'">'.dol_escape_htmltag($nom).'</option>';
}
print '</select>';
print '<select name="month">';
for ($m = 1; $m <= 12; $m++) {
    $sel = ($m == $filter_month) ? ' selected' : '';
    print '<option value="'.$m.'"'.$sel.'>'.dol_escape_htmltag($mois_labels_fr[$m]).'</option>';
}
print '</select>';
print '<select name="year">';
for ($y = (int)date('Y')-1; $y <= (int)date('Y')+1; $y++) {
    $sel = ($y == $filter_year) ? ' selected' : '';
    print '<option value="'.$y.'"'.$sel.'>'.$y.'</option>';
}
print '</select>';
print '<button type="submit" class="butAction" style="font-size:13px;padding:6px 14px;margin-left:auto;">Générer PDF</button>';
print '</div>';
print '</form>';

// ── Raccourcis ────────────────────────────────────────────────────────
print '<div class="dp-shortcuts">';
print '<a href="planning.php" class="butAction" style="font-size:13px;padding:6px 14px;">Planning hebdomadaire</a>';
print '<a href="list.php" class="butAction" style="font-size:13px;padding:6px 14px;">Liste des pointages</a>';
print '<a href="qrcodes.php" class="butAction" style="font-size:13px;padding:6px 14px;">Liens de pointage</a>';
if ($user->admin) {
    print '<a href="../admin/setup.php" class="butActionDelete" style="font-size:13px;padding:6px 14px;">Paramètres</a>';
}
print '</div>';

print '</div>'; // .dp-page

llxFooter();
$db->close();