<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Vue planning hebdomadaire des présences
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
// CALCUL DE LA SEMAINE AFFICHÉE
// ─────────────────────────────────────────────────────────────────────
$week_offset = (int) GETPOST('w', 'int');

$today      = dol_now();
$today_ymd  = dol_print_date($today, '%Y-%m-%d');
$dow        = (int) date('N', $today);
$lundi_ts   = strtotime(date('Y-m-d', $today) . ' -' . ($dow - 1) . ' days');
$lundi_ts  += $week_offset * 7 * 86400;

$days = [];
for ($d = 0; $d < 5; $d++) {
    $ts       = $lundi_ts + $d * 86400;
    $days[]   = [
        'ts'    => $ts,
        'ymd'   => date('Y-m-d', $ts),
        'label' => strftime('%a %d/%m', $ts),
        'past'  => (date('Y-m-d', $ts) < $today_ymd),
        'today' => (date('Y-m-d', $ts) === $today_ymd),
    ];
}

$week_start = $days[0]['ymd'];
$week_end   = $days[4]['ymd'];

$week_label = 'Semaine du ' . dol_print_date($lundi_ts, '%d %B %Y')
    . ' au ' . dol_print_date($lundi_ts + 4 * 86400, '%d %B %Y');

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — Congés de la semaine
// ─────────────────────────────────────────────────────────────────────
$sql_cg = "SELECT c.fk_user, c.date_debut, c.date_fin, c.type_conge"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_conges c"
    . " WHERE c.entity = " . (int)$conf->entity
    . " AND c.statut = 'valide'"
    . " AND c.date_debut <= '" . $db->escape($week_end) . "'"
    . " AND c.date_fin >= '"   . $db->escape($week_start) . "'";
$res_cg = $db->query($sql_cg);

$conges_semaine = [];
if ($res_cg) {
    while ($obj = $db->fetch_object($res_cg)) {
        $dc = strtotime($obj->date_debut);
        $df = strtotime($obj->date_fin);
        for ($tc = $dc; $tc <= $df; $tc += 86400) {
            $ymd_c = date('Y-m-d', $tc);
            if ($ymd_c >= $week_start && $ymd_c <= $week_end) {
                $conges_semaine[$obj->fk_user][$ymd_c] = $obj->type_conge;
            }
        }
    }
    $db->free($res_cg);
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — Tous les pointages de la semaine
// ─────────────────────────────────────────────────────────────────────
$sql = "SELECT e.fk_user, e.type_pointage, e.section,"
     . " e.pointage_dt, e.is_anomaly, e.anomaly_type, e.corrected"
     . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
     . " WHERE e.entity = " . (int)$conf->entity
     . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape($week_start) . "'"
     . "   AND '" . $db->escape($week_end) . "'"
     . " AND e.corrected = 0"
     . " ORDER BY e.fk_user, e.pointage_dt ASC";

$res_ev = $db->query($sql);

$pointages = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $pointages[$obj->fk_user][$ymd][] = $obj;
    }
    $db->free($res_ev);
}

// ─────────────────────────────────────────────────────────────────────
// LISTE DES EMPLOYÉS
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname,"
     . " c.heure_entree_matin, c.seuil_retard_matin, c.alerte_retard"
     . " FROM " . MAIN_DB_PREFIX . "user u"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
     . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
     . " WHERE u.statut = 1 AND u.employee = 1"
     . " AND u.entity IN (0, " . (int)$conf->entity . ")"
     . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp   = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

$mode = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);

// ─────────────────────────────────────────────────────────────────────
// FONCTIONS LOCALES D'ANALYSE — INCHANGÉES
// ─────────────────────────────────────────────────────────────────────
function analyseJour($events_jour, $emp, $mode, $day, $type_conge = null) {
    global $db;

    $result = [
        'statut'      => 'absent',
        'minutes'     => 0,
        'has_retard'  => false,
        'has_anomaly' => false,
        'type_conge'  => $type_conge,
        'detail'      => '',
    ];

    if (!$day['past'] && !$day['today']) {
        $result['statut'] = $type_conge ? 'conge' : 'futur';
        return $result;
    }

    if ($type_conge && empty($events_jour)) {
        $result['statut'] = 'conge';
        return $result;
    }

    if (empty($events_jour)) {
        $result['statut'] = $day['today'] ? 'partiel' : 'absent';
        return $result;
    }

    $total_min = 0;
    $sections  = ($mode == 2) ? ['MATIN', 'APREM'] : ['UNIQUE'];

    foreach ($sections as $sec) {
        $ts_in  = null;
        $ts_out = null;
        foreach ($events_jour as $ev) {
            if ($ev->section !== $sec) continue;
            if ($ev->type_pointage === 'IN'  && $ts_in  === null) $ts_in  = $db->jdate($ev->pointage_dt);
            if ($ev->type_pointage === 'OUT' && $ts_out === null) $ts_out = $db->jdate($ev->pointage_dt);
        }
        if ($ts_in && $ts_out && $ts_out > $ts_in) {
            $total_min += (int) round(($ts_out - $ts_in) / 60);
        }
    }
    $result['minutes'] = $total_min;

    foreach ($events_jour as $ev) {
        if ($ev->anomaly_type === 'RETARD') { $result['has_retard'] = true; }
        if ($ev->is_anomaly && $ev->anomaly_type !== 'RETARD') { $result['has_anomaly'] = true; }
    }

    if ($total_min > 0) {
        $result['statut'] = $result['has_retard'] ? 'retard' : 'present';
    } else {
        $result['statut'] = 'partiel';
    }

    return $result;
}
function plAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Planning hebdomadaire — DOLIPOINTAGE', '');

print load_fiche_titre('Planning hebdomadaire', '', 'dolipointage@dolipointage');

print <<<CSS
<style>
.pl-page{padding:4px 0 32px}
.pl-topbar{display:flex;align-items:center;gap:10px;margin-bottom:20px;flex-wrap:wrap}
.pl-week-label{font-size:15px;font-weight:500;color:var(--color-text-primary)}
.pl-legend{display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;align-items:center}
.pl-leg-item{display:flex;align-items:center;gap:5px;font-size:12px;color:#555}
.pl-leg-dot{width:10px;height:10px;border-radius:2px;flex-shrink:0}
.pl-table-wrap{border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;margin-bottom:24px}
.pl-table{width:100%;border-collapse:collapse}
.pl-table thead tr{background:#1B3A6B}
.pl-table th{font-size:12px;font-weight:500;color:#fff;padding:10px 12px;text-align:center;border-right:1px solid rgba(255,255,255,.1)}
.pl-table th:first-child{text-align:left;min-width:160px;border-right:1px solid rgba(255,255,255,.15)}
.pl-table th.today-col{background:#2E6DA4}
.pl-table th:last-child{border-right:none}
.pl-table tbody tr{border-bottom:0.5px solid #f3f4f6}
.pl-table tbody tr:last-child{border-bottom:none}
.pl-table tbody tr:hover{background:#fafafa}
.pl-table td{padding:4px;vertical-align:middle;border-right:0.5px solid #f3f4f6}
.pl-table td:last-child{border-right:none}
.pl-table td.emp-col{padding:10px 14px;font-size:13px;font-weight:500;color:#111;border-left:3px solid #1B3A6B;border-right:1px solid #e5e7eb}
.pl-cell{border-radius:6px;padding:7px 4px;text-align:center;cursor:default;min-height:52px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px}
.pl-cell.clickable{cursor:pointer}
.pl-cell.clickable:hover{opacity:.85}
.pl-cell-icon{font-size:14px;line-height:1}
.pl-cell-val{font-size:11px;font-weight:500;line-height:1.3}
.pl-cell-sub{font-size:10px;opacity:.8}
/* Statuts */
.pl-present{background:#f0fdf4;border:1px solid #bbf7d0}
.pl-present .pl-cell-val{color:#166534}
.pl-retard{background:#fff7ed;border:1px solid #fed7aa}
.pl-retard .pl-cell-val{color:#9a3412}
.pl-absent{background:#fef2f2;border:1px solid #fecaca}
.pl-absent .pl-cell-val{color:#991b1b}
.pl-partiel{background:#f0f9ff;border:1px solid #bae6fd}
.pl-partiel .pl-cell-val{color:#0369a1}
.pl-futur{background:#f9fafb;border:1px solid #f3f4f6}
.pl-futur .pl-cell-val{color:#d1d5db}
.pl-conge-cp{background:#faf5ff;border:1px solid #e9d5ff}
.pl-conge-cp .pl-cell-val{color:#7e22ce}
.pl-conge-rtt{background:#faf5ff;border:1px solid #e9d5ff}
.pl-conge-rtt .pl-cell-val{color:#7e22ce}
.pl-conge-mal{background:#faf5ff;border:1px solid #e9d5ff}
.pl-conge-mal .pl-cell-val{color:#7e22ce}
.pl-conge-for{background:#faf5ff;border:1px solid #e9d5ff}
.pl-conge-for .pl-cell-val{color:#7e22ce}
.pl-conge-aut{background:#f9fafb;border:1px solid #e5e7eb}
.pl-conge-aut .pl-cell-val{color:#6b7280}
/* KPIs */
.pl-kpi-row{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:1px;background:#e8e8e8;border:1px solid #e8e8e8;border-radius:10px;overflow:hidden;margin-bottom:16px;max-width:600px}
.pl-kpi{background:#fff !important;padding:14px 20px}
.pl-kpi-val{font-size:22px;font-weight:500;color:#111;line-height:1}
.pl-kpi-val.pl-green{color:#166534}
.pl-kpi-val.pl-amber{color:#92400e}
.pl-kpi-val.pl-red{color:#991b1b}
.pl-kpi-val.pl-blue{color:#1B3A6B}
.pl-kpi-lbl{font-size:12px;color:#aaa;margin-top:4px}
.pl-tip{font-size:12px;color:#aaa;margin-top:12px}
.pl-emp-cell{display:flex;align-items:center;gap:9px}
.pl-av{width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
</style>
CSS;

print '<div class="pl-page">';

// ── Navigation semaine ────────────────────────────────────────────────
print '<div class="pl-topbar">';
print '<a href="?w=' . ($week_offset - 1) . '" class="butAction" style="font-size:11px;padding:3px 8px;">&#9664; Semaine préc.</a>';
if ($week_offset !== 0) {
    print '<a href="?w=0" class="butAction" style="font-size:11px;padding:3px 8px;">Cette semaine</a>';
}
print '<span class="pl-week-label">' . dol_escape_htmltag($week_label) . '</span>';
if ($week_offset < 0) {
    print '<a href="?w=' . ($week_offset + 1) . '" class="butAction" style="font-size:11px;padding:3px 8px;">Semaine suiv. &#9654;</a>';
}
print '</div>';

// ── Légende ───────────────────────────────────────────────────────────
$legend_items = [
    ['bg'=>'#f0fdf4', 'border'=>'#bbf7d0', 'label'=>'Présent'],
    ['bg'=>'#fff7ed', 'border'=>'#fed7aa', 'label'=>'Retard'],
    ['bg'=>'#fef2f2', 'border'=>'#fecaca', 'label'=>'Absent'],
    ['bg'=>'#f0f9ff', 'border'=>'#bae6fd', 'label'=>'En cours / partiel'],
    ['bg'=>'#fdf4ff', 'border'=>'#f0abfc', 'label'=>'Congés payés'],
    ['bg'=>'#fdf4ff', 'border'=>'#f0abfc', 'label'=>'RTT'],
    ['bg'=>'#fdf4ff', 'border'=>'#f0abfc', 'label'=>'Maladie'],
    ['bg'=>'#fdf4ff', 'border'=>'#f0abfc', 'label'=>'Formation'],
    ['bg'=>'#f9fafb', 'border'=>'#e5e7eb', 'label'=>'Week-end / futur'],
];
print '<div class="pl-legend">';
foreach ($legend_items as $li) {
    print '<div class="pl-leg-item">';
    print '<div style="width:12px;height:12px;border-radius:3px;background:'.dol_escape_htmltag($li['bg']).';border:1px solid '.dol_escape_htmltag($li['border']).'"></div>';
    print '<span>' . dol_escape_htmltag($li['label']) . '</span>';
    print '</div>';
}
print '</div>';

if (empty($employees)) {
    print '<div style="text-align:center;padding:40px;font-size:14px;color:#aaa;">Aucun employé trouvé.</div>';
    llxFooter(); $db->close(); exit;
}

// ── Grille planning ───────────────────────────────────────────────────
$conge_classes = [
    'CP'        => ['cls'=>'pl-conge-cp',  'icon'=>'🏖️', 'lbl'=>'Congés payés'],
    'RTT'       => ['cls'=>'pl-conge-rtt', 'icon'=>'📅',  'lbl'=>'RTT'],
    'MALADIE'   => ['cls'=>'pl-conge-mal', 'icon'=>'🤒',  'lbl'=>'Maladie'],
    'FORMATION' => ['cls'=>'pl-conge-for', 'icon'=>'📚',  'lbl'=>'Formation'],
    'AUTRE'     => ['cls'=>'pl-conge-aut', 'icon'=>'📋',  'lbl'=>'Congé'],
];

print '<div class="pl-table-wrap">';
print '<table class="pl-table">';

// En-tête
print '<thead><tr>';
print '<th style="text-align:left;">Employé</th>';
foreach ($days as $day) {
    $today_cls = $day['today'] ? ' today-col' : '';
$jours_fr  = [1=>'Lun',2=>'Mar',3=>'Mer',4=>'Jeu',5=>'Ven',6=>'Sam',7=>'Dim'];
$day_label = $jours_fr[(int)date('N', $day['ts'])] . ' ' . date('d/m', $day['ts']);
$is_past_or_today = ($day['ymd'] <= $today_ymd);
$th_style = $is_past_or_today
    ? ' style="cursor:pointer;" onclick="window.location=\'list.php?filter_date='.$day['ymd'].'&filter_user=0\'"'
    : '';
print '<th class="'.$today_cls.'"'.$th_style.'>';
print dol_escape_htmltag($day_label);
if ($day['today']) print '<div style="font-size:10px;opacity:.75;margin-top:1px;">Aujourd\'hui</div>';
print '</th>';
}
print '</tr></thead><tbody>';

foreach ($employees as $emp) {
    $uid = (int) $emp->rowid;
    $nom = trim($emp->firstname . ' ' . $emp->lastname);

    print '<tr>';
    $parts    = array_filter(explode(' ', $nom));
$initials = '';
foreach (array_slice(array_values($parts), 0, 2) as $p) {
    $initials .= strtoupper(mb_substr($p, 0, 1, 'UTF-8'));
}
$av_bg = plAvatarBg($emp->firstname ?? '', $emp->lastname ?? '');

print '<td class="emp-col">';
print '<div class="pl-emp-cell">';
print '<div class="pl-av" style="background:' . dol_escape_htmltag($av_bg) . ';">' . dol_escape_htmltag($initials) . '</div>';
print '<span>' . dol_escape_htmltag($nom) . '</span>';
print '</div>';
print '</td>';

    foreach ($days as $day) {
        $ymd         = $day['ymd'];
        $events_jour = $pointages[$uid][$ymd] ?? [];
        $type_conge  = $conges_semaine[$uid][$ymd] ?? null;
        $analyse     = analyseJour($events_jour, $emp, $mode, $day, $type_conge);

        // Classe CSS de la cellule
        if ($analyse['statut'] === 'conge') {
            $cg = $conge_classes[$analyse['type_conge'] ?? 'AUTRE'] ?? $conge_classes['AUTRE'];
            $cell_cls = $cg['cls'];
            $icon     = '';
            $val      = $cg['lbl'];
            $sub      = '';
        } elseif ($analyse['statut'] === 'present') {
            $cell_cls = 'pl-present';
            $icon     = '';
            $val      = dolipointage_format_duration($analyse['minutes']);
            $sub      = '';
        } elseif ($analyse['statut'] === 'retard') {
            $cell_cls = 'pl-retard';
            $icon     = '';
            $val      = dolipointage_format_duration($analyse['minutes']);
            $sub      = 'Retard';
        } elseif ($analyse['statut'] === 'absent') {
            $cell_cls = 'pl-absent';
            $icon     = '';
            $val      = 'Absent';
            $sub      = '';
        } elseif ($analyse['statut'] === 'partiel') {
            $cell_cls = 'pl-partiel';
            $icon     = '';
            $val      = 'En cours…';
            $sub      = '';
        } else {
            $cell_cls = 'pl-futur';
            $icon     = '';
            $val      = '—';
            $sub      = '';
        }

        $clickable = ($analyse['statut'] !== 'futur') ? ' clickable' : '';
$onclick   = ($analyse['statut'] !== 'futur')
    ? ' onclick="window.location=\'list.php?filter_date='.$ymd.'&filter_user=0\'"'
    : '';

        print '<td>';
        print '<div class="pl-cell '.dol_escape_htmltag($cell_cls).$clickable.'"'.$onclick.'>';
        print '<div class="pl-cell-val">'.dol_escape_htmltag($val).'</div>';
        if ($sub) print '<div class="pl-cell-sub">'.dol_escape_htmltag($sub).'</div>';
        if ($analyse['has_anomaly']) print '<div class="pl-cell-sub" style="color:#991b1b;">anomalie</div>';
        print '</div>';
        print '</td>';
    }

    print '</tr>';
}

print '</tbody></table></div>';

// ── KPIs semaine ──────────────────────────────────────────────────────
$nb_presents       = 0;
$nb_retards        = 0;
$nb_absences       = 0;
$total_minutes_all = 0;

foreach ($employees as $emp) {
    $uid = (int) $emp->rowid;
    foreach ($days as $day) {
        if (!$day['past'] && !$day['today']) continue;
        $events_jour = $pointages[$uid][$day['ymd']] ?? [];
        $analyse     = analyseJour($events_jour, $emp, $mode, $day);
        if ($analyse['statut'] === 'present' || $analyse['statut'] === 'retard') $nb_presents++;
        if ($analyse['statut'] === 'retard')  $nb_retards++;
        if ($analyse['statut'] === 'absent')  $nb_absences++;
        $total_minutes_all += $analyse['minutes'];
    }
}

print '<div class="pl-kpi-row">';
$kpis = [
    ['val'=>$nb_presents,                                    'lbl'=>'Jours présence',  'cls'=>'pl-green'],
    ['val'=>$nb_retards,                                     'lbl'=>'Retards',          'cls'=>$nb_retards  > 0 ? 'pl-amber' : ''],
    ['val'=>$nb_absences,                                    'lbl'=>'Absences',         'cls'=>$nb_absences > 0 ? 'pl-red'   : ''],
    ['val'=>dolipointage_format_duration($total_minutes_all),'lbl'=>'Total heures',     'cls'=>'pl-blue'],
];
foreach ($kpis as $k) {
    print '<div class="pl-kpi">';
    print '<div class="pl-kpi-val '.dol_escape_htmltag($k['cls']).'">'.dol_escape_htmltag((string)$k['val']).'</div>';
    print '<div class="pl-kpi-lbl">'.dol_escape_htmltag($k['lbl']).'</div>';
    print '</div>';
}
print '</div>';

print '<div class="pl-tip">Cliquez sur une cellule pour voir le détail des pointages de ce jour.</div>';

print '</div>'; // .pl-page

llxFooter();
$db->close();