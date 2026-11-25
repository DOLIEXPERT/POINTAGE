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

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }

// ─────────────────────────────────────────────────────────────────────
// DEUX VUES, PARCE QUE CE SONT DEUX QUESTIONS — CONSTAT 3.3
//
//   Semaine   « qui fait quoi cette semaine » — tous les employés, sept
//             jours. C'est l'écran d'origine, inchangé.
//   Employé   « quels horaires Guillaume a-t-il eus en juillet » — un
//             employé, son mois, les jours en lignes.
//
// La seconde n'existait nulle part. On ne pouvait y répondre qu'en
// recoupant trois écrans : les horaires sur la saisie des plannings, les
// périodes de bascule dans l'historique en bas de cette même page, et les
// heures réalisées dans le récapitulatif.
//
// DEUX VUES, ET NON DEUX MISES EN PAGE DE LA MÊME VUE. La différence
// compte : deux dispositions pour une même question obligent à choisir,
// deux vues qui répondent à deux questions ne se confondent pas. Une
// grille mensuelle de sept employés avait été envisagée puis écartée pour
// cette raison — c'était une troisième question que personne n'avait
// posée.
//
// Le récapitulatif mensuel montre déjà un employé jour par jour, mais
// c'est LE DOCUMENT QU'ON IMPRIME ET QU'ON SIGNE : il doit rester stable.
// Une vue de consultation évolue, un document non.
// ─────────────────────────────────────────────────────────────────────
$vue = (GETPOST('vue', 'aZ09') === 'employe') ? 'employe' : 'semaine';

// ─────────────────────────────────────────────────────────────────────
// CALCUL DE LA SEMAINE AFFICHÉE
// ─────────────────────────────────────────────────────────────────────
$week_offset = (int) GETPOST('w', 'int');

$today      = dol_now();
$today_ymd  = dol_print_date($today, '%Y-%m-%d');
$dow        = (int) date('N', $today);
$lundi_ts   = strtotime(date('Y-m-d', $today) . ' -' . ($dow - 1) . ' days');
$lundi_ts  += $week_offset * 7 * 86400;

// Sept jours : samedi et dimanche se planifient comme les autres, ils doivent
// donc s'afficher. strftime() disparaît au passage — dépréciée depuis PHP 8.1,
// et son résultat n'était de toute façon pas utilisé.
$jours_courts = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];

$days = [];
for ($d = 0; $d < 7; $d++) {
    $ts     = $lundi_ts + $d * 86400;
    $ymd    = date('Y-m-d', $ts);
    $days[] = [
        'ts'    => $ts,
        'ymd'   => $ymd,
        'label' => $jours_courts[(int) date('N', $ts)] . ' ' . date('d/m', $ts),
        'past'  => ($ymd < $today_ymd),
        'today' => ($ymd === $today_ymd),
        // Scénario en vigueur ce jour-là, au niveau ATELIER. C'est une propriété
        // du JOUR et non de l'employé : elle se dit une fois en en-tête de
        // colonne, pas neuf fois dans les cellules.
        'scenario' => dolipointage_scenario_actif($db, 0, $ymd),
    ];
}

$week_start = $days[0]['ymd'];
$week_end   = $days[6]['ymd'];

$week_label = 'Semaine du ' . dol_print_date($lundi_ts, '%d %B %Y')
    . ' au ' . dol_print_date($lundi_ts + 6 * 86400, '%d %B %Y');

$nb_jours_degrades = 0;
foreach ($days as $d) {
    if ($d['scenario'] === 'DEGRADE') { $nb_jours_degrades++; }
}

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
     // Un pointage supprimé ne compte plus dans la vue hebdomadaire.
     . " AND e.deleted = 0"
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
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname"
     . " FROM " . MAIN_DB_PREFIX . "user u"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
     . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
     . " WHERE u.statut = 1 AND u.employee = 1"
     . " AND u.entity IN (0, " . (int)$conf->entity . ")"
     // Même périmètre que le tableau de bord : un compte sorti du pointage ne
     // doit pas réapparaître ici.
     . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
     . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp   = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) { $employees[] = $obj; }
    $db->free($res_emp);
}

// ─────────────────────────────────────────────────────────────────────
// ANALYSE — déléguée au moteur
//
// analyseJour() a disparu : elle rejouait, en moins complet et sur la seule
// base de DOLIPOINTAGE_MODE_JOURNEE, ce que fait getJourneeCalcul(). Le prévu,
// le réalisé, l'écart et la distinction entre jour de repos et journée
// planifiée non pointée viennent tous de là.
// ─────────────────────────────────────────────────────────────────────
$moteur = new DolipointageEvent($db);
$grille = [];

foreach ($employees as $emp) {
    $uid = (int) $emp->rowid;
    foreach ($days as $day) {
        $evs = isset($pointages[$uid][$day['ymd']]) ? $pointages[$uid][$day['ymd']] : [];
        $grille[$uid][$day['ymd']] = $moteur->getJourneeCalcul($uid, $day['ymd'], $evs);
    }
}

function plAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Horaires appliqués — DOLIPOINTAGE', '');

print load_fiche_titre('Horaires appliqués', '', 'dolipointage@dolipointage');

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
/* La colonne de la semaine : une seule par ligne, elle doit se distinguer des
   sept cases de jour sans les ecraser. */
.pl-table th.pl-sem-col{background:#142d54;min-width:104px}
.pl-table td.pl-sem-col{background:#f8fafc;border-left:1px solid #e5e7eb;text-align:center;padding:8px 6px}
.pl-sem-val{font-size:13px;font-weight:600;color:#111}
.pl-sem-tr{font-size:9px;color:#1d4ed8;margin-top:2px;line-height:1.3}
.pl-cell{border-radius:6px;padding:7px 4px;text-align:center;cursor:default;min-height:52px;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px}
.pl-cell.clickable{cursor:pointer}
.pl-cell.clickable:hover{opacity:.85}
.pl-cell-icon{font-size:14px;line-height:1}
.pl-cell-val{font-size:11px;font-weight:500;line-height:1.3}
.pl-cell-sub{font-size:10px;opacity:.8}
/* Marqueur « journée non prévue ». Rouge et discret : il ne remplace
   pas la valeur de la case, il la qualifie. */
.pl-hp{font-size:10px;color:#b91c1c;font-weight:600;line-height:1.3;margin-top:2px}
/* Statuts — la couleur porte sur le conteneur, pas seulement sur la valeur :
   le prévu en hérite et reste lisible sur chaque fond, y compris le rouge
   d'une absence, au lieu d'un gris fixe qui s'y délavait. */
.pl-present{background:#f0fdf4;border:1px solid #bbf7d0;color:#166534}
.pl-present .pl-cell-val{color:#166534}
.pl-retard{background:#fff7ed;border:1px solid #fed7aa;color:#9a3412}
.pl-retard .pl-cell-val{color:#9a3412}
.pl-absent{background:#fef2f2;border:1px solid #fecaca;color:#991b1b}
.pl-absent .pl-cell-val{color:#991b1b}
.pl-partiel{background:#f0f9ff;border:1px solid #bae6fd;color:#0369a1}
.pl-partiel .pl-cell-val{color:#0369a1}
/* Journée planifiée encore à venir : bleu d'attente, pas le gris du néant */
.pl-futur{background:#f8fbff;border:1px dashed #c7ddf2;color:#5b7fa6}
.pl-futur .pl-cell-val{color:#7d9dc0;font-style:italic}
.pl-conge-cp{background:#faf5ff;border:1px solid #e9d5ff;color:#7e22ce}
.pl-conge-cp .pl-cell-val{color:#7e22ce}
.pl-conge-rtt{background:#faf5ff;border:1px solid #e9d5ff;color:#7e22ce}
.pl-conge-rtt .pl-cell-val{color:#7e22ce}
.pl-conge-mal{background:#faf5ff;border:1px solid #e9d5ff;color:#7e22ce}
.pl-conge-mal .pl-cell-val{color:#7e22ce}
.pl-conge-for{background:#faf5ff;border:1px solid #e9d5ff;color:#7e22ce}
.pl-conge-for .pl-cell-val{color:#7e22ce}
.pl-conge-aut{background:#f9fafb;border:1px solid #e5e7eb;color:#6b7280}
.pl-conge-aut .pl-cell-val{color:#6b7280}
/* KPIs */
.pl-kpi-row{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));gap:1px;background:#e8e8e8;border:1px solid #e8e8e8;border-radius:10px;overflow:hidden;margin-bottom:16px;max-width:780px}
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
/* Employe passe par le repli : signale une fois, dans sa colonne */
.pl-emp-sub{font-size:10px;color:#b45309;margin-top:1px;font-weight:400}
/* En-tetes : aujourd'hui, et jour couvert par une bascule */
.pl-th-sub{font-size:10px;opacity:.75;margin-top:1px;font-weight:400}
.pl-th-degrade{color:#fcd34d;opacity:1}
.pl-table th.degrade-col{background:#8a5a1a}
.pl-table td.degrade-col{background:#fffbf5}
/* Prevu au-dessus du realise : il herite de la couleur du statut, attenue par
   l'opacite. Plus petit et moins dense que le realise, donc subordonne, mais
   jamais delave — un gris fixe devenait illisible sur le rouge d'une absence. */
.pl-cell-prevu{font-size:10px;line-height:1.3;margin-bottom:2px;opacity:.72;font-weight:500}
/* Sur une journee a venir, le prevu EST l'information : on ne l'attenue pas. */
.pl-futur .pl-cell-prevu{opacity:1;font-weight:600;color:#3d6b99}
.pl-cell-ecart{font-size:10px;font-weight:600;margin-top:1px}
.pl-ecart-plus{color:#1565a8}
.pl-ecart-moins{color:#9a3412}
/* Jour de repos : distinct d'une journee planifiee non pointee */
.pl-repos{background:#fafafa;border:1px dashed #e5e7eb}
/* Ferie chome : bleu, et surtout PAS le gris du repos. Le repos hebdomadaire
   et le chomage d un jour ferie sont deux regimes differents. */
.pl-ferie{background:#eff6ff;border:1px solid #bfdbfe}
.pl-etat.pl-ferie{color:#1d4ed8}
.pl-repos .pl-cell-val{color:#c4c4c4;font-style:italic}
/* ─── Vue employé : des cellules de tableau, pas des boîtes flex ───────
   .pl-cell porte display:flex — c'est juste pour un <div> DANS une case
   de la grille hebdomadaire, où horaires, total et écart s'empilent.
   Posé sur un <td>, le même flex sort la cellule de l'algorithme de
   tableau : les six colonnes se rangent les unes SOUS les autres, la
   ligne monte à 360px et la page à 11 400px. Le HTML était juste, le
   rendu ne l'était pas — d'où une classe à part (04/09/2026). */
/* Pastille d'état de la vue employé. Elle ne porte AUCUNE couleur : fond,
   bordure et texte viennent des classes .pl-* de la vue semaine. Deux
   ajouts : .pl-repos ne pose sa couleur de texte que sur .pl-cell-val, qui
   n'existe pas ici, et l'italique de ces deux états-là est porté par la même
   règle. */
.pl-etat{display:inline-block;border-radius:9px;padding:2px 10px;font-size:11px;font-weight:500;line-height:1.5}
.pl-etat.pl-repos{color:#c4c4c4;font-style:italic}
.pl-etat.pl-futur{color:#5b7fa6;font-style:italic}
.pl-table.pl-emp-vue td.pl-jour-cell{display:table-cell;vertical-align:middle;padding:9px 8px;font-size:12px;text-align:center;line-height:1.4}
.pl-table.pl-emp-vue th:first-child{min-width:0}
.pl-table.pl-emp-vue tbody tr{border-bottom:0.5px solid #f0f0f0}
/* Bandeau de semaine couverte par une bascule */
.pl-bandeau-degrade{font-size:13px;padding:9px 14px;border-radius:8px;background:#fffbf5;
  border:1px solid #fed7aa;color:#9a3412;margin-bottom:14px}
</style>
CSS;

print '<div class="pl-page">';

// ── Onglets de vue ────────────────────────────────────────────────────
//
// Au-dessus de la navigation, et non à côté : la navigation APPARTIENT à
// la vue — des semaines pour l'une, des mois pour l'autre. Un sélecteur
// posé à côté d'elle laisserait croire qu'il la modifie.
//
// Deux onglets, pas trois. Un troisième supposerait une troisième
// question, et il n'y en a pas en attente : le moment d'en ajouter un
// sera celui où une question existera que ni l'une ni l'autre ne couvre.
print '<div style="display:flex;gap:2px;margin-bottom:16px;border-bottom:2px solid #e5e7eb">';
foreach ([
    'semaine' => 'Semaine',
    'employe' => 'Employé',
] as $v => $lib) {
    $actif = ($vue === $v);
    print '<a href="?vue=' . $v . '"'
        . ' style="padding:7px 18px;font-size:13px;text-decoration:none;border-radius:6px 6px 0 0;'
        . ($actif
            ? 'background:#1B3A6B;color:#fff;font-weight:600;'
            : 'background:#f3f4f6;color:#555;')
        . '">' . $lib . '</a>';
}
print '</div>';

// ─────────────────────────────────────────────────────────────────────
// VUE EMPLOYÉ — un employé, son mois, les jours en lignes
//
// Les données viennent de getRecapMensuel(), la MÊME méthode que le
// récapitulatif et le tableau de bord : rien n'est recalculé ici d'une
// autre façon. Elle rend déjà, pour chaque jour, les créneaux prévus, le
// réalisé, l'écart, le régime appliqué et le congé.
//
// Le coût est mesuré et non supposé : l'export mensuel fait exactement ce
// travail — huit employés sur trente jours — en 190 ms, dont environ 150
// de démarrage de Dolibarr. Un seul employé sur un mois en fait le
// trentième.
// ─────────────────────────────────────────────────────────────────────
// Types de congés : une seule table pour les DEUX vues. Elle était définie
// plus bas, après le bloc de la vue employé qui sort en exit — donc hors de
// sa portée. Deux vues qui nomment et colorent le même jour de la même façon
// doivent lire la même table, pas deux copies.
$conge_classes = [
    'CP'        => ['cls'=>'pl-conge-cp',  'icon'=>'🏖️', 'lbl'=>'Congés payés'],
    'RTT'       => ['cls'=>'pl-conge-rtt', 'icon'=>'📅',  'lbl'=>'RTT'],
    'MALADIE'   => ['cls'=>'pl-conge-mal', 'icon'=>'🤒',  'lbl'=>'Maladie'],
    'FORMATION' => ['cls'=>'pl-conge-for', 'icon'=>'📚',  'lbl'=>'Formation'],
    'AUTRE'     => ['cls'=>'pl-conge-aut', 'icon'=>'📋',  'lbl'=>'Congé'],
];

if ($vue === 'employe') {

    // L'employé demandé doit appartenir à la liste — c'est-à-dire au
    // périmètre du pointage. Sans ce contrôle, un fk_user posé dans l'URL
    // afficherait le mois d'un compte que cet écran n'a pas à montrer.
    $emp_cible = (int) GETPOST('fk_user', 'int');
    $connu     = false;
    foreach ($employees as $e) {
        if ((int) $e->rowid === $emp_cible) { $connu = true; break; }
    }
    if (!$connu) {
        $emp_cible = $employees ? (int) $employees[0]->rowid : 0;
    }
    $mois_v = (int) (GETPOST('month', 'int') ?: date('m'));
    $an_v   = (int) (GETPOST('year',  'int') ?: date('Y'));

    $mois_fr = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
                'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];

    // ── Sélecteur d'employé et navigation mensuelle ───────────────────
    print '<div class="pl-topbar">';
    print '<form method="GET" style="display:inline-flex;align-items:center;gap:8px;margin:0">';
    print '<input type="hidden" name="vue" value="employe">';
    print '<input type="hidden" name="month" value="' . $mois_v . '">';
    print '<input type="hidden" name="year" value="' . $an_v . '">';
    print '<select name="fk_user" class="flat" onchange="this.form.submit()">';
    foreach ($employees as $e) {
        $nom_e = trim($e->firstname . ' ' . $e->lastname);
        if ($nom_e === '') { $nom_e = 'Employé #' . (int) $e->rowid; }
        print '<option value="' . (int) $e->rowid . '"'
            . ((int) $e->rowid === $emp_cible ? ' selected' : '') . '>'
            . dol_escape_htmltag($nom_e) . '</option>';
    }
    print '</select>';
    print '</form>';

    $m_prev = $mois_v - 1; $a_prev = $an_v; if ($m_prev < 1)  { $m_prev = 12; $a_prev--; }
    $m_next = $mois_v + 1; $a_next = $an_v; if ($m_next > 12) { $m_next = 1;  $a_next++; }
    $lien = '?vue=employe&fk_user=' . $emp_cible;
    print '<a href="' . $lien . '&month=' . $m_prev . '&year=' . $a_prev . '"'
        . ' class="butAction" style="font-size:11px;padding:3px 8px;">&#9664; Mois préc.</a>';
    print '<span class="pl-week-label">' . $mois_fr[$mois_v] . ' ' . $an_v . '</span>';
    print '<a href="' . $lien . '&month=' . $m_next . '&year=' . $a_next . '"'
        . ' class="butAction" style="font-size:11px;padding:3px 8px;">Mois suiv. &#9654;</a>';
    print '</div>';

    if ($emp_cible <= 0) {
        print '<div class="pl-bandeau-degrade">Aucun employé à afficher.</div>';
        print '</div>';
        llxFooter(); $db->close(); exit;
    }

    // ── Les pointages du mois, en une requête ─────────────────────────
    $d_deb = sprintf('%04d-%02d-01', $an_v, $mois_v);
    $d_fin = date('Y-m-t', mktime(0, 0, 0, $mois_v, 1, $an_v));
    $ev_mois = [];
    $r_ev = $db->query("SELECT e.fk_user, e.type_pointage, e.section, e.pointage_dt,"
        . " e.is_anomaly, e.anomaly_type, e.corrected"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
        . " WHERE e.entity = " . (int) $conf->entity
        . " AND e.fk_user = " . (int) $emp_cible
        . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape($d_deb) . "'"
        . "   AND '" . $db->escape($d_fin) . "'"
        . " AND e.corrected = 0 AND e.deleted = 0"
        . " ORDER BY e.pointage_dt ASC");
    if ($r_ev) {
        while ($o = $db->fetch_object($r_ev)) {
            $ev_mois[date('Y-m-d', $db->jdate($o->pointage_dt))][] = $o;
        }
        $db->free($r_ev);
    }

    $recap_v = $moteur->getRecapMensuel($emp_cible, $mois_v, $an_v, $ev_mois);

    print '<div class="pl-table-wrap">';
    print '<table class="pl-table pl-emp-vue">';
    print '<thead><tr>';
    print '<th style="width:90px">Jour</th>';
    print '<th style="width:190px;text-align:left">Horaires appliqués</th>';
    print '<th style="width:130px">Régime</th>';
    print '<th style="width:110px">Réalisé</th>';
    print '<th style="width:110px">Écart</th>';
    // Largeur déclarée comme les cinq autres. Sans elle, « État » est la seule
    // colonne libre d'une table en width:100% : elle absorbe tout l'excédent et
    // grossit avec l'écran — 166px à 1280, davantage au-delà. Les six étant
    // déclarées, le navigateur répartit la place restante entre elles, et le
    // tableau occupe la largeur disponible comme en vue semaine.
    print '<th style="width:140px;text-align:left">État</th>';
    print '</tr></thead><tbody>';

    foreach ($recap_v['days'] as $ymd_v => $jv) {
        $est_aujourdhui = ($ymd_v === $today_ymd);
        $degrade = ($jv['scenario'] === 'DEGRADE');
        $repli   = ($jv['source'] === 'repli');

        print '<tr' . ($est_aujourdhui ? ' style="background:#f0f7ff"' : '') . '>';

        // Jour
        print '<td class="pl-jour-cell" style="text-align:left;padding-left:12px">'
            . $jours_courts[$jv['dow']] . ' ' . substr($ymd_v, 8, 2) . '</td>';

        // Horaires appliqués — LE CŒUR DE CET ÉCRAN.
        // Ce sont les créneaux de la version en vigueur CE JOUR-LÀ, pas
        // ceux d'aujourd'hui : c'est le 5.0 qui le permet.
        print '<td class="pl-jour-cell" style="text-align:left;padding-left:12px">';
        // Hors suivi : ni horaire ni repos. Écrire « repos » ici mettrait sur
        // la même ligne un mot qui affirme un jour chômé et un état qui dit
        // qu'on ne mesurait rien — les deux autres écrans laissent la case
        // vide, celui-ci doit faire pareil.
        if ($jv['statut'] === 'hors_suivi') {
            print '<span style="color:#c4c4c4">—</span>';
        } elseif ($repli) {
            print '<span style="color:#9a3412">forfait par défaut</span>';
        } elseif (empty($jv['creneaux'])) {
            print '<span style="color:#c4c4c4;font-style:italic">repos</span>';
        } else {
            $lst = [];
            foreach ($jv['creneaux'] as $c) { $lst[] = $c['debut'] . '-' . $c['fin']; }
            print dol_escape_htmltag(implode(' · ', $lst));
        }
        print '</td>';

        // Régime — PAR EMPLOYÉ, ce qui n'existait nulle part
        print '<td class="pl-jour-cell">';
        if ($repli || empty($jv['creneaux'])) {
            print '<span style="color:#c4c4c4">—</span>';
        } elseif ($degrade) {
            print '<span style="background:#fffbf5;border:1px solid #fed7aa;color:#9a3412;'
                . 'border-radius:9px;padding:1px 9px;font-size:11px;font-weight:600">conditions anormales</span>';
        } else {
            print '<span style="color:#888;font-size:11px">normal</span>';
        }
        print '</td>';

        // Réalisé et écart
        print '<td class="pl-jour-cell">'
            . ($jv['minutes'] > 0 ? dolipointage_format_duration($jv['minutes']) : '<span style="color:#c4c4c4">—</span>')
            . '</td>';

        print '<td class="pl-jour-cell">';
        if (!$jv['futur'] && $jv['planifie'] && $jv['minutes'] > 0) {
            $ec = (int) $jv['ecart_jour'];
            print '<span style="color:' . ($ec < 0 ? '#b91c1c' : ($ec > 0 ? '#1E7A45' : '#888')) . '">'
            // dolipointage_format_duration() rend « 0h 00min » pour TOUTE valeur
            // négative (lib ligne 169). Passée telle quelle, une journée
            // planifiée 7 h et travaillée 5 h afficherait « 0h 00min » au lieu
            // de « −2h 00min » : l'écran dirait zéro là où il manque deux
            // heures. Le signe se pose donc à la main sur la valeur absolue —
            // c'est ce que font déjà les sept autres appels du module.
                . ($ec > 0 ? '+' : ($ec < 0 ? '−' : ''))
                . dolipointage_format_duration(abs($ec)) . '</span>';
        } else {
            print '<span style="color:#c4c4c4">—</span>';
        }
        print '</td>';

        // État — DES MOTS, PAS DES CODES.
        //
        // $jv['statut'] vaut 'present', 'retard', 'partiel', 'absent',
        // 'conge', 'repos', 'futur' : ce sont des valeurs de base, et les
        // afficher telles quelles ferait de cette colonne un extrait de
        // table. Même règle que l'écran des écarts, qui écrit « Retard » et
        // « Dépassement » plutôt que RETARD et HSUP. Les libellés sont ceux
        // du récapitulatif, pour que les deux écrans nomment les mêmes
        // journées de la même façon.
        // LA COULEUR VIENT DE LA VUE SEMAINE, pas d'une seconde palette.
        // .pl-present, .pl-absent, .pl-retard, .pl-conge-*, .pl-futur et
        // .pl-repos sont les classes de la grille hebdomadaire, définies plus
        // haut dans ce même fichier. Un état lu ici et là-bas porte donc
        // exactement la même couleur — c'est tout l'objet.
        //
        // Avant ce jour : « Présent » et « Congé » en noir, « Absent » dans un
        // rouge qui n'était pas celui de la vue semaine, aucun fond nulle part.
        $et_cls = '';
        // Hors suivi d'abord : la journée n'a plus ni planning ni théorique,
        // elle tomberait sinon dans « Repos » — ce qui dirait « jour de repos »
        // d'un mardi de juin où le module n'existait pas encore.
        if ($jv['statut'] === 'hors_suivi')          { $et_cls = 'pl-repos'; }
        elseif (!$jv['planifie'] && $jv['minutes'] == 0)  { $et_cls = 'pl-repos'; }
        elseif ($jv['futur'])                         { $et_cls = 'pl-futur'; }
        elseif ($jv['statut'] === 'conge') {
            $tc = !empty($jv['conge']) ? $jv['conge'] : 'AUTRE';
            $et_cls = isset($conge_classes[$tc])
                ? $conge_classes[$tc]['cls'] : $conge_classes['AUTRE']['cls'];
        }
        elseif ($jv['statut'] === 'ferie_chome')      { $et_cls = 'pl-ferie'; }
        elseif ($jv['statut'] === 'ferie_travaille')  { $et_cls = 'pl-present'; }
        elseif ($jv['statut'] === 'solidarite')       { $et_cls = 'pl-present'; }
        elseif ($jv['statut'] === 'absent')           { $et_cls = 'pl-absent'; }
        elseif ($jv['statut'] === 'retard')           { $et_cls = 'pl-retard'; }
        elseif ($jv['statut'] === 'partiel')          { $et_cls = 'pl-partiel'; }
        elseif ($jv['statut'] === 'present')          { $et_cls = 'pl-present'; }

        print '<td class="pl-jour-cell" style="text-align:left;padding-left:12px">';
        print '<span class="pl-etat ' . dol_escape_htmltag($et_cls) . '">';
        if ($jv['statut'] === 'hors_suivi') {
            print 'Non suivi';
        } elseif (!$jv['planifie'] && $jv['minutes'] == 0) {
            print 'Repos';
        } elseif ($jv['futur']) {
            print 'À venir';
        } elseif ($jv['statut'] === 'conge') {
            print 'Congé' . (!empty($jv['conge']) && $jv['conge'] !== 'CP'
                ? ' (' . dol_escape_htmltag($jv['conge']) . ')' : '');
        } elseif ($jv['statut'] === 'ferie_chome') {
            print 'Férié chômé';
        } elseif ($jv['statut'] === 'ferie_travaille') {
            print 'Férié travaillé';
        } elseif ($jv['statut'] === 'solidarite') {
            print 'Journée de solidarité';
        } elseif ($jv['statut'] === 'absent') {
            print 'Absent';
        } elseif ($jv['statut'] === 'retard') {
            print '⚠ Retard';
        } elseif ($jv['statut'] === 'partiel') {
            // MÊME MOT QUE LES DEUX AUTRES ÉCRANS. La vue semaine (ligne 815) et
            // Mon espace (monespace.php:354) écrivent « Incomplet » ; cette vue
            // écrivait « Partiel » depuis sa livraison — trois écrans, deux mots,
            // pour la journée lue au même endroit.
            //
            // Et la nuance de la vue semaine avec : une journée non close LE JOUR
            // MÊME n'est pas incomplète, elle n'est pas finie. « Incomplet » sur
            // la ligne d'aujourd'hui rendrait un verdict sur une journée encore
            // ouverte, à quelqu'un qui n'a pas encore pointé sa sortie.
            print $est_aujourdhui ? 'En cours…' : '~ Incomplet';
        } elseif ($jv['statut'] === 'present') {
            print '✓ Présent';
        } else {
            print dol_escape_htmltag($jv['statut']);
        }
        print '</span>';

        // JOURNÉE NON PRÉVUE — même marqueur, même vocabulaire qu'en vue
        // semaine. Sous la pastille et non à sa place : « ✓ Présent » reste
        // vrai, le marqueur dit que cette journée n'était pas au planning.
        if (!empty($jv['paires'])) {
            $np_emp = $moteur->journeeNonPrevue($emp_cible, $ymd_v);
            if ($np_emp !== null) {
                // Même règle qu'en vue semaine : la pastille écrit déjà
                // « Congé (MALADIE) » sur ces journées-là. Le marqueur apporte
                // le fait qu'elle ne porte pas — il a badgé quand même.
                print '<div class="pl-hp">'
                    . ($jv['statut'] === 'conge' ? 'a pointé' : 'jour ' . dol_escape_htmltag($np_emp['complement']))
                    . '</div>';
            }
        }
        print '</td>';

        print '</tr>';
    }

    print '</tbody>';

    // ── Le total du mois ──────────────────────────────────────────────
    //
    // POURQUOI IL EST LÀ. C'est le seul écran du module où la colonne Écart
    // se lit sans solde à côté pour la corriger. Or elle n'écrit un chiffre
    // que sur une journée planifiée ET travaillée : une journée entièrement
    // absente et une journée travaillée hors planning n'y laissent qu'un
    // tiret. Sur février 2026 de Mécanicien 1, additionner la colonne donne
    // +11h 03 quand le mois vaut +22h 06 — l'écart est exactement les 23h 03
    // faites hors planning moins les 12h planifiées jamais faites.
    //
    // ET POURQUOI IL S'EXPLIQUE. Poser « +22h 06 » sous une colonne qui
    // s'additionne à +11h 03 fabriquerait une contradiction que le lecteur ne
    // pourrait pas résoudre. Le solde n'est donc PAS présenté comme le total
    // de la colonne — il ne l'est pas : il vaut réalisé moins théorique, la
    // même règle qu'au récapitulatif, qui affiche le même +22h 06. La note
    // dit d'où vient la différence.
    $tot_reel  = (int) $recap_v['total_minutes'];
    $tot_theo  = (int) $recap_v['total_theorique'];
    $tot_conge = (int) $recap_v['minutes_conges'];
    // Les heures fériées chômées ont quitté le théorique, comme les congés. Un
    // théorique diminué sans un mot sur la raison se lit comme une erreur.
    $tot_ferie = (int) ($recap_v['minutes_feries_chomees'] ?? 0);
    $solde     = $tot_reel - $tot_theo;

    // Un jour à venir n'entre dans aucun cumul (getRecapMensuel, « if
    // (!$futur) »). Sur un mois en cours le total est donc arrêté à
    // aujourd'hui, et l'écrire évite de le lire comme un mois complet.
    $mois_en_cours = false;
    foreach ($recap_v['days'] as $jv_t) { if ($jv_t['futur']) { $mois_en_cours = true; break; } }

    print '<tfoot><tr style="background:#eef2f7;font-weight:600;border-top:2px solid #c9d4e2">';
    print '<td class="pl-jour-cell" colspan="3" style="text-align:left;padding-left:12px">'
        . 'Total du mois' . ($mois_en_cours ? ' <span style="font-weight:400;color:#666">— arrêté à aujourd\'hui</span>' : '')
        . '<br><span style="font-weight:400;font-size:11px;color:#666">Théorique planifié : '
        . dolipointage_format_duration($tot_theo)
        . dolipointage_hors_theorique_txt($tot_conge, $tot_ferie)
        . '</span></td>';
    print '<td class="pl-jour-cell">' . dolipointage_format_duration($tot_reel) . '</td>';
    print '<td class="pl-jour-cell"><span style="color:'
        . ($solde < 0 ? '#b91c1c' : ($solde > 0 ? '#1E7A45' : '#888')) . '">'
        . ($solde > 0 ? '+' : ($solde < 0 ? '−' : ''))
        . dolipointage_format_duration(abs($solde)) . '</span></td>';
    print '<td class="pl-jour-cell" style="text-align:left;padding-left:12px">'
        . '<span style="font-weight:400;font-size:11px;color:#666">'
        . (int) $recap_v['nb_absences'] . ' absence' . ($recap_v['nb_absences'] > 1 ? 's' : '')
        . ' · ' . (int) $recap_v['nb_conges'] . ' congé' . ($recap_v['nb_conges'] > 1 ? 's' : '')
        . '</span></td>';
    print '</tr></tfoot>';

    print '</table>';
    print '<p style="font-size:11px;color:#666;margin:8px 2px 0;line-height:1.5">'
        . 'Le solde vaut <strong>réalisé moins théorique planifié</strong>, comme au récapitulatif. '
        . 'Ce n\'est pas la somme de la colonne Écart : celle-ci reste vide sur une journée '
        . 'travaillée hors planning et sur une journée planifiée entièrement absente, '
        . 'faute d\'horaire à comparer d\'un côté et d\'heures à comparer de l\'autre.</p>';
    print '</div>';

    print '</div>';
    llxFooter();
    $db->close();
    exit;
}

// ── Navigation semaine ────────────────────────────────────────────────
print '<div class="pl-topbar">';
print '<a href="?w=' . ($week_offset - 1) . '" class="butAction" style="font-size:11px;padding:3px 8px;">&#9664; Semaine préc.</a>';
if ($week_offset !== 0) {
    print '<a href="?w=0" class="butAction" style="font-size:11px;padding:3px 8px;">Cette semaine</a>';
}
print '<span class="pl-week-label">' . dol_escape_htmltag($week_label) . '</span>';
// Le planning prévisionnel se regarde en avant : c'est ce à quoi il sert. La
// borne « seulement si l'on vient du passé » n'était justifiée nulle part, et
// elle n'en était pas une — l'URL ?w=1 affichait déjà la semaine prochaine.
// « Semaine préc. » n'a d'ailleurs aucune limite symétrique.
print '<a href="?w=' . ($week_offset + 1) . '" class="butAction" style="font-size:11px;padding:3px 8px;">Semaine suiv. &#9654;</a>';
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
    // « Week-end » n'est plus une catégorie : samedi et dimanche se planifient
    // comme les autres jours. Ce qui distingue une cellule, c'est d'être
    // planifiée ou non.
    ['bg'=>'#f8fbff', 'border'=>'#c7ddf2', 'label'=>'À venir — planifié'],
    ['bg'=>'#fafafa', 'border'=>'#e5e7eb', 'label'=>'Repos — non planifié'],
    // Le férié chômé a sa propre entrée : une légende qui le rangerait avec le
    // repos effacerait la distinction que tout ce lot vient d'établir.
    ['bg'=>'#eff6ff', 'border'=>'#bfdbfe', 'label'=>'Férié chômé — atelier fermé'],
];
print '<div class="pl-legend">';
foreach ($legend_items as $li) {
    print '<div class="pl-leg-item">';
    print '<div style="width:12px;height:12px;border-radius:3px;background:'.dol_escape_htmltag($li['bg']).';border:1px solid '.dol_escape_htmltag($li['border']).'"></div>';
    print '<span>' . dol_escape_htmltag($li['label']) . '</span>';
    print '</div>';
}
print '</div>';

// Une bascule couvrant la semaine se dit une fois ici, en complément du
// marquage des colonnes — plutôt que dans chacune des cellules.
if ($nb_jours_degrades > 0) {
    print '<div class="pl-bandeau-degrade">';
    print '<b>' . (int) $nb_jours_degrades . ' jour' . ($nb_jours_degrades > 1 ? 's' : '') . '</b>'
        . ' de cette semaine ' . ($nb_jours_degrades > 1 ? 'sont couverts' : 'est couvert')
        . ' par une période de <b>conditions anormales</b> : les horaires prévus'
        . ' de ce' . ($nb_jours_degrades > 1 ? 's jours' : ' jour') . ' viennent du planning dégradé.';
    print ' <span class="opacitymedium">Un employé sans planning dégradé conserve ses horaires normaux.</span>';
    print '</div>';
}

if (empty($employees)) {
    print '<div style="text-align:center;padding:40px;font-size:14px;color:#aaa;">Aucun employé trouvé.</div>';
    llxFooter(); $db->close(); exit;
}

// ── Grille planning ───────────────────────────────────────────────────
print '<div class="pl-table-wrap">';
print '<table class="pl-table">';

// En-tête
print '<thead><tr>';
print '<th style="text-align:left;">Employé</th>';
foreach ($days as $day) {
    // Le scénario marque la colonne, pas les cellules : une bascule vaut pour
    // tout l'atelier, la répéter par employé n'ajouterait rien.
    $classes = ($day['today'] ? ' today-col' : '')
             . ($day['scenario'] === 'DEGRADE' ? ' degrade-col' : '');
    $th_style = ($day['ymd'] <= $today_ymd)
        ? ' style="cursor:pointer;" onclick="window.location=\'list.php?filter_date='.$day['ymd'].'&filter_user=0\'"'
        : '';

    print '<th class="'.$classes.'"'.$th_style.'>';
    print dol_escape_htmltag($day['label']);
    if ($day['today']) {
        print '<div class="pl-th-sub">Aujourd\'hui</div>';
    }
    if ($day['scenario'] === 'DEGRADE') {
        print '<div class="pl-th-sub pl-th-degrade">cond. anormales</div>';
    }
    print '</th>';
}
// LA COLONNE DE LA SEMAINE — et c'est la seule vue du module où la tranche est
// EXACTEMENT juste : la grille affiche une semaine civile entière, du lundi au
// dimanche. Sur un document mensuel, une semaine à cheval sur deux mois ne
// montre que ses journées du mois.
print '<th class="pl-sem-col">Semaine</th>';
print '</tr></thead><tbody>';

foreach ($employees as $emp) {
    $uid = (int) $emp->rowid;
    $nom = trim($emp->firstname . ' ' . $emp->lastname);

    // Un employé sans planning passe par le repli vers l'ancienne configuration :
    // il a une durée théorique forfaitaire mais aucun créneau. On le signale une
    // fois dans sa colonne — c'est une propriété de l'employé, pas du jour — et
    // on renonce à afficher un écart pour lui : la référence serait un forfait de
    // huit heures que personne n'a choisi.
    // 4.37.g — CE LIBELLE AFFIRMAIT CE QUE LES CASES D'A COTE CONTREDISAIENT.
    //
    // Il se levait des qu'UN SEUL jour de la semaine retombait sur le forfait,
    // et affichait alors « planning non saisi » sous un employe dont la ligne
    // montrait ses horaires. Depuis le versionnement du 5.0, le lundi 31 aout
    // precede la date de prise d'effet des plannings (1er septembre) : un jour
    // sur sept, anterieur a l'existence meme des horaires, suffisait a poser la
    // mention sur les QUATRE employes du perimetre.
    //
    // Mesure du 04/09/2026 : semaine du 24 au 30 aout, 4 mentions sur 4 ;
    // semaine du 31 aout au 6 septembre, 4 sur 4 ; semaine du 7 au 13
    // septembre, entierement posterieure a la version, zero.
    //
    // C'est une regression du 5.0 : avant lui un planning valait pour toute
    // l'eternite, aucun jour ne retombait sur le forfait, et le libelle etait
    // juste. Deux etats distincts, donc, et deux phrases qui disent chacune
    // ce qu'elle sait.
    $versions_emp   = dolipointage_planning_versions($db, $uid);
    $sans_planning  = empty($versions_emp);          // aucun horaire, jamais
    $depuis_le      = null;                          // ou : saisis a partir de
    if (!$sans_planning) {
        $premiere = end($versions_emp);              // la liste est triee DESC
        foreach ($days as $day) {
            if ($day['ymd'] < $premiere) { $depuis_le = $premiere; break; }
        }
    }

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
    print '<div>';
    print '<span>' . dol_escape_htmltag($nom) . '</span>';
    if ($sans_planning) {
        print '<div class="pl-emp-sub">planning non saisi</div>';
    } elseif ($depuis_le !== null) {
        // La mention explique les cases vides du debut de semaine au lieu de
        // les contredire : ces jours-la precedent la saisie des horaires.
        print '<div class="pl-emp-sub">horaires saisis à partir du '
            . dol_print_date(dol_stringtotime($depuis_le), 'day') . '</div>';
    }
    print '</div>';
    print '</div>';
    print '</td>';

    $sem_min_emp = 0;   // heures réellement travaillées par CE salarié
    foreach ($days as $day) {
        $ymd        = $day['ymd'];
        $j          = $grille[$uid][$ymd];
        $type_conge = isset($conges_semaine[$uid][$ymd]) ? $conges_semaine[$uid][$ymd] : null;
        $futur      = (!$day['past'] && !$day['today']);
        $repli      = ($j['source'] === 'repli');

        // Prévu : les créneaux du scénario applicable CE jour-là
        $prevu = [];
        foreach ($j['creneaux'] as $c) { $prevu[] = $c['debut'] . '-' . $c['fin']; }

        $sub   = '';
        $ecart = null;
        // La case va-t-elle porter elle-même le libellé du congé ? Si oui, le
        // marqueur ne doit pas le répéter — voir plus bas.
        $cell_dit_conge = false;

        // MÊME RÈGLE QUE LE MOTEUR : un jour de repos couvert par une période
        // de congés reste un jour de repos. Sans « planifie », cette grille
        // affichait sept jours de « Formation » d'affilée, week-end compris,
        // là où le décompte n'en retenait que quatre — et quiconque lit le
        // planning au mur compte sept jours de solde consommés.
        // LE FÉRIÉ CHÔMÉ DANS LA GRILLE DE LA SEMAINE — et c'est la recette
        // du 12/11 qui l'a révélé, en comparant les témoins du staging.
        //
        // CETTE VUE NE LIT PAS « statut ». Elle enchaîne ses propres conditions
        // sur getJourneeCalcul(). Une fois l'absence corrigée dans le moteur,
        // la journée du 11/11 ne tombait plus dans « absence » et finissait
        // dans le dernier « sinon » : la case annonçait « Incomplet ». Deux
        // écrans sur la même donnée, deux chaînes de décision : celle-ci
        // devait être reprise elle aussi.
        //
        // L'ORDRE EST CELUI DU MOTEUR. L'arrêt maladie garde son régime ; le
        // badgeage passe devant, et la case montre alors les heures faites ;
        // les congés payés s'effacent devant la fermeture de l'atelier, parce
        // qu'un jour de solde ne se consomme pas un jour où l'atelier ferme.
        //
        // UN JOUR À VENIR EST NOMMÉ, LUI AUSSI, et non « À venir » : une
        // fermeture connue d'avance est précisément ce qu'un planning doit
        // montrer avant la date, pas après.
        //
        // Les créneaux prévus RESTENT affichés, contrairement au congé : ces
        // heures restaient dues (L. 3133-3), et la case doit le laisser voir.
        if (!empty($j['ferie_chome']) && $j['planifie'] && $j['travaille'] == 0
            && ($type_conge === null || $type_conge === 'CP')) {
            $cell_cls = 'pl-ferie';
            $val      = 'Férié chômé';
        } elseif ($type_conge !== null && $j['travaille'] == 0 && $j['planifie']) {
            $cg       = isset($conge_classes[$type_conge]) ? $conge_classes[$type_conge] : $conge_classes['AUTRE'];
            $cell_cls = $cg['cls'];
            $val      = $cg['lbl'];
            $prevu    = [];
            $cell_dit_conge = true;
        } elseif (!$j['planifie'] && $j['travaille'] == 0) {
            // Jour de repos — à ne pas confondre avec une journée planifiée
            // restée sans pointage, qui est une absence.
            $cell_cls = 'pl-repos';
            $val      = 'Repos';
        } elseif ($futur) {
            // Journée planifiée pas encore arrivée. Un tiret la rendait
            // indiscernable d'une journée passée sans pointage — or l'une est
            // une attente, l'autre une absence.
            $cell_cls = 'pl-futur';
            $val      = 'À venir';
        } elseif ($j['travaille'] > 0) {
            $cell_cls = $j['retard'] ? 'pl-retard' : 'pl-present';
            $val      = dolipointage_format_duration($j['travaille']);
            if ($j['retard']) { $sub = 'retard'; }
            if (!$repli && $j['planifie'] && $j['theorique'] > 0) {
                $ecart = $j['travaille'] - $j['theorique'];
                // La journée en cours n'est pas finie : annoncer un déficit
                // avant l'heure de sortie, c'est rendre un verdict sur une
                // journée encore ouverte. Un excédent, lui, est déjà acquis
                // et reste affiché.
                if ($day['today'] && $ecart < 0) {
                    $ecart = null;
                    $sub   = ($sub === '') ? 'en cours' : $sub . ' · en cours';
                }
            }
        } elseif ($j['absence']) {
            $cell_cls = 'pl-absent';
            $val      = 'Absent';
        } else {
            // Des pointages existent mais aucune session n'est close. Sur la
            // journée en cours c'est normal — quelqu'un est entré et n'est pas
            // ressorti. Sur un jour passé, c'est un défaut : « En cours… »
            // laissait croire à une journée encore ouverte.
            $cell_cls = 'pl-partiel';
            $val      = $day['today'] ? 'En cours…' : 'Incomplet';
        }

        $clickable = $futur ? '' : ' clickable';
        // Le filtre porte sur l'employé de la ligne, et non sur tout le monde :
        // on clique sur une cellule pour voir CE jour de CETTE personne.
        $onclick   = $futur ? ''
            : ' onclick="window.location=\'list.php?filter_date=' . $ymd . '&filter_user=' . $uid . '\'"';

        print '<td' . ($day['scenario'] === 'DEGRADE' ? ' class="degrade-col"' : '') . '>';
        print '<div class="pl-cell ' . dol_escape_htmltag($cell_cls) . $clickable . '"' . $onclick . '>';

        if (!empty($prevu)) {
            print '<div class="pl-cell-prevu">' . implode('<br>', array_map('dol_escape_htmltag', $prevu)) . '</div>';
        }

        print '<div class="pl-cell-val">' . dol_escape_htmltag($val) . '</div>';

        if ($sub !== '') {
            print '<div class="pl-cell-sub">' . dol_escape_htmltag($sub) . '</div>';
        }

        // JOURNÉE NON PRÉVUE — le marqueur de la tranche 3.
        //
        // Il ne s'affiche QUE si la personne a effectivement pointé : sans
        // cette condition, tous les dimanches de la grille porteraient
        // « jour sans horaire prévu », ce qui est vrai et parfaitement inutile.
        // paires est non vide dès qu'un pointage existe, même sans sortie —
        // et l'entrée seule un jour d'arrêt maladie est le cas qui compte.
        //
        // Même vocabulaire que le tableau de bord et Mon espace : on nomme le
        // cas, jamais la catégorie. Un seul mot pour une seule chose, sur tous
        // les écrans.
        if (!empty($j['paires'])) {
            $np_sem = $moteur->journeeNonPrevue($uid, $ymd);
            if ($np_sem !== null) {
                // QUAND LA CASE NOMME DÉJÀ L'ABSENCE, LE MARQUEUR DIT AUTRE
                // CHOSE. « Maladie » suivi de « jour d'arrêt maladie » répète
                // et laisse de côté le seul fait neuf : la personne est venue.
                // La case nomme l'absence, le marqueur dit qu'il a badgé.
                print '<div class="pl-hp">'
                    . ($cell_dit_conge ? 'a pointé' : 'jour ' . dol_escape_htmltag($np_sem['complement']))
                    . '</div>';
            }
        }
        if ($ecart !== null && $ecart !== 0) {
            print '<div class="pl-cell-ecart ' . ($ecart > 0 ? 'pl-ecart-plus' : 'pl-ecart-moins') . '">'
                . ($ecart > 0 ? '+' : '−') . dol_escape_htmltag(dolipointage_format_duration(abs($ecart)))
                . '</div>';
        }

        print '</div>';
        print '</td>';

        // Même règle que les indicateurs du bas : une journée à venir n'entre
        // dans aucun cumul.
        if (!$futur) { $sem_min_emp += (int) $j['travaille']; }
    }

    // La cellule de la semaine : les heures, puis les tranches si elles
    // existent. Le taux est rappelé par la légende, pas répété treize fois.
    $tr_emp_txt = dolipointage_tranches_court(dolipointage_tranches_hebdo($sem_min_emp));
    print '<td class="pl-sem-col">';
    print '<div class="pl-sem-val">' . dol_escape_htmltag(dolipointage_format_duration($sem_min_emp)) . '</div>';
    if ($tr_emp_txt !== '') {
        print '<div class="pl-sem-tr">' . dol_escape_htmltag($tr_emp_txt) . '</div>';
    }
    print '</td>';

    print '</tr>';
}

print '</tbody></table></div>';

// ── KPIs semaine ──────────────────────────────────────────────────────
// Calculés sur la grille déjà construite : aucune analyse n'est rejouée.
$nb_presents       = 0;
$nb_retards        = 0;
$nb_absences       = 0;
$total_minutes_all = 0;
$total_theo_all    = 0;

foreach ($employees as $emp) {
    $uid = (int) $emp->rowid;
    foreach ($days as $day) {
        if (!$day['past'] && !$day['today']) { continue; }
        $j = $grille[$uid][$day['ymd']];

        if ($j['travaille'] > 0) { $nb_presents++; }
        if ($j['retard'])        { $nb_retards++; }
        if ($j['absence'])       { $nb_absences++; }

        $total_minutes_all += $j['travaille'];
        // Le théorique n'agrège que les employés réellement planifiés : ajouter
        // le forfait de repli mélangerait une référence choisie et une par défaut.
        if ($j['planifie'] && $j['source'] !== 'repli') {
            $total_theo_all += $j['theorique'];
        }
    }
}

print '<div class="pl-kpi-row">';
$kpis = [
    ['val'=>$nb_presents,                                    'lbl'=>'Jours présence',    'cls'=>'pl-green'],
    ['val'=>$nb_retards,                                     'lbl'=>'Retards',            'cls'=>$nb_retards  > 0 ? 'pl-amber' : ''],
    ['val'=>$nb_absences,                                    'lbl'=>'Absences',           'cls'=>$nb_absences > 0 ? 'pl-red'   : ''],
    ['val'=>dolipointage_format_duration($total_minutes_all),'lbl'=>'Total heures',       'cls'=>'pl-blue'],
    ['val'=>dolipointage_format_duration($total_theo_all),   'lbl'=>'Théorique planifié', 'cls'=>''],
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