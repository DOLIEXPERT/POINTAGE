<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Liste des pointages avec correction manuelle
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

$action  = GETPOST('action', 'aZ09');
$eventid = GETPOST('eventid', 'int');

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Correction manuelle
// ─────────────────────────────────────────────────────────────────────
if ($action === 'corriger' && $user->hasRight('dolipointage', 'corriger')) {
    $motif        = GETPOST('motif', 'alphanohtml');
    $nouveau_type = GETPOST('nouveau_type', 'aZ');
    $nouvelle_dt  = GETPOST('nouvelle_dt', 'alphanohtml');

    if (empty($motif)) {
        setEventMessages('Le motif de correction est obligatoire.', null, 'errors');
    } elseif (!in_array($nouveau_type, ['IN', 'OUT'])) {
        setEventMessages('Type de pointage invalide.', null, 'errors');
    } elseif (empty($nouvelle_dt)) {
        setEventMessages('La date/heure est obligatoire.', null, 'errors');
    } else {
        $pointageEvent = new DolipointageEvent($db);
        // Conversion datetime-local → format BDD
        $nouvelle_dt_sql = str_replace('T', ' ', $nouvelle_dt) . ':00';
        $result = $pointageEvent->corriger($eventid, $nouveau_type, $nouvelle_dt_sql, $motif, $user->id);
        if ($result > 0) {
            setEventMessages('Correction enregistrée avec succès (événement #' . $result . ').', null, 'mesgs');
        } else {
            setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
        }
    }
    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . GETPOST('filter_user', 'int')
        . '&filter_date=' . GETPOST('filter_date', 'alphanohtml')
        . '&filter_scope=' . GETPOST('filter_scope', 'aZ09'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Suppression logique d'un pointage
// La ligne n'est jamais effacée de la base : elle reste affichée barrée.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'supprimer' && $user->hasRight('dolipointage', 'corriger')) {
    $motif = GETPOST('motif_suppression', 'alphanohtml');

    $pointageEvent = new DolipointageEvent($db);
    if ($pointageEvent->supprimer($eventid, $motif, $user->id) > 0) {
        setEventMessages('Pointage supprimé. Il reste consultable, barré, dans la liste.', null, 'mesgs');
    } else {
        setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . GETPOST('filter_user', 'int')
        . '&filter_date=' . GETPOST('filter_date', 'alphanohtml')
        . '&filter_scope=' . GETPOST('filter_scope', 'aZ09'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Restauration d'un pointage supprimé
// ─────────────────────────────────────────────────────────────────────
if ($action === 'restaurer' && $user->hasRight('dolipointage', 'corriger')) {
    $pointageEvent = new DolipointageEvent($db);
    if ($pointageEvent->restaurer($eventid, $user->id) > 0) {
        setEventMessages('Pointage restauré : il compte de nouveau.', null, 'mesgs');
    } else {
        setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . GETPOST('filter_user', 'int')
        . '&filter_date=' . GETPOST('filter_date', 'alphanohtml')
        . '&filter_scope=' . GETPOST('filter_scope', 'aZ09'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// FILTRES
// ─────────────────────────────────────────────────────────────────────
$filter_user = GETPOST('filter_user', 'int');
$filter_date = GETPOST('filter_date', 'alphanohtml') ?: dol_print_date(dol_now(), '%Y-%m-%d');
$filter_anomaly = GETPOST('filter_anomaly', 'int');

// Portée de la liste : la journée seule ne permettait aucun recul. Le mois et
// l'année ouvrent la même liste sur une fenêtre plus large, à partir de la
// même date de référence.
$filter_scope = GETPOST('filter_scope', 'aZ09');
if (!in_array($filter_scope, ['jour', 'mois', 'annee'], true)) {
    $filter_scope = 'jour';
}

$ts_ref = strtotime($filter_date) ?: dol_now();
if ($filter_scope === 'annee') {
    $date_start    = date('Y-01-01', $ts_ref);
    $date_end      = date('Y-12-31', $ts_ref);
    $periode_label = 'Année ' . date('Y', $ts_ref);
} elseif ($filter_scope === 'mois') {
    $date_start    = date('Y-m-01', $ts_ref);
    $date_end      = date('Y-m-t',  $ts_ref);
    $mois_fr_lst   = ['', 'Janvier', 'Février', 'Mars', 'Avril', 'Mai', 'Juin',
                      'Juillet', 'Août', 'Septembre', 'Octobre', 'Novembre', 'Décembre'];
    $periode_label = $mois_fr_lst[(int) date('n', $ts_ref)] . ' ' . date('Y', $ts_ref);
} else {
    $date_start    = date('Y-m-d', $ts_ref);
    $date_end      = $date_start;
    $periode_label = dol_print_date($ts_ref, 'day');
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — Pointages selon filtres
// ─────────────────────────────────────────────────────────────────────
$sql = "SELECT e.rowid, e.fk_user, e.pointage_dt, e.type_pointage, e.section,"
     . " e.is_anomaly, e.anomaly_type, e.corrected,"
     . " e.fk_corrected_by, e.correction_note, e.correction_dt,"
     . " e.deleted, e.deleted_dt, e.deletion_note,"
     . " e.ip_address, e.date_creation,"
     . " u.firstname, u.lastname,"
     . " uc.firstname as corr_firstname, uc.lastname as corr_lastname,"
     . " ud.firstname as del_firstname, ud.lastname as del_lastname"
     . " FROM "     . MAIN_DB_PREFIX . "dolipointage_events e"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "user u  ON u.rowid  = e.fk_user"
     . " LEFT JOIN " . MAIN_DB_PREFIX . "user uc ON uc.rowid = e.fk_corrected_by"
     // Les pointages supprimés RESTENT dans cette liste — c'est le seul écran
     // qui les montre. Tout le reste du module les ignore.
     . " LEFT JOIN " . MAIN_DB_PREFIX . "user ud ON ud.rowid = e.fk_deleted_by"
     . " WHERE e.entity = " . (int)$conf->entity
     // Les anomalies SORTIE_MANQUANTE n'ont pas d'horodatage : elles se
     // rattachent à leur journée par date_creation, comme dans le moteur.
     . " AND ((DATE(e.pointage_dt) BETWEEN '" . $db->escape($date_start) . "' AND '" . $db->escape($date_end) . "')"
     . "   OR (e.pointage_dt IS NULL AND DATE(e.date_creation) BETWEEN '" . $db->escape($date_start) . "' AND '" . $db->escape($date_end) . "'))";

if ($filter_user > 0) {
    $sql .= " AND e.fk_user = " . (int)$filter_user;
}
if ($filter_anomaly) {
    $sql .= " AND e.is_anomaly = 1";
}

// Garde-fou : une année entière pour tout l'atelier peut représenter des
// milliers de lignes. On plafonne et on le dit, plutôt que de faire ramer
// l'écran en silence.
$LIMITE_LIGNES = 3000;
$sql .= " ORDER BY e.pointage_dt DESC LIMIT " . ($LIMITE_LIGNES + 1);

$res_events = $db->query($sql);
$events = [];
if ($res_events) {
    while ($obj = $db->fetch_object($res_events)) { $events[] = $obj; }
    $db->free($res_events);
}
$tronque = (count($events) > $LIMITE_LIGNES);
if ($tronque) { array_pop($events); }

// Liste des employés pour le filtre
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
    . " WHERE u.statut=1 AND u.employee=1 AND u.entity IN (0," . (int)$conf->entity . ")"
    . " ORDER BY u.lastname ASC";
$res_emp = $db->query($sql_emp);
$list_emp = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $list_emp[$obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
    }
    $db->free($res_emp);
}

function listAvatarBg($firstname, $lastname) {
    $palette = ['#1B3A6B','#2E6DA4','#166534','#9a3412',
                '#7e22ce','#0369a1','#92400e','#991b1b','#065f46','#b45309'];
    return $palette[abs(crc32($firstname . $lastname)) % count($palette)];
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Liste des pointages — DOLIPOINTAGE', '');

print '<style>
.list-emp-cell{display:flex;align-items:center;gap:9px}
.list-av{width:26px;height:26px;border-radius:50%;display:inline-flex;align-items:center;justify-content:center;font-size:10px;font-weight:700;color:#fff;flex-shrink:0}
</style>';

print load_fiche_titre('Liste des pointages', '', 'dolipointage@dolipointage');

// ── Filtres ───────────────────────────────────────────────────────────
print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" class="nobottompadding">';
print '<div style="display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:16px;">';

// Filtre date + portée
print '<div>';
print '<label style="font-weight:bold;margin-right:6px;">Date :</label>';
print '<input type="date" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '" class="flat">';
print '</div>';

print '<div>';
print '<label style="font-weight:bold;margin-right:6px;">Voir :</label>';
print '<select name="filter_scope" class="flat">';
foreach (['jour' => 'La journée', 'mois' => 'Le mois', 'annee' => 'L\'année'] as $sc => $lbl) {
    print '<option value="' . $sc . '"' . ($filter_scope === $sc ? ' selected' : '') . '>' . $lbl . '</option>';
}
print '</select>';
print '</div>';

// Filtre employé
print '<div>';
print '<label style="font-weight:bold;margin-right:6px;">Employé :</label>';
print '<select name="filter_user" class="flat minwidth150">';
print '<option value="0">— Tous —</option>';
foreach ($list_emp as $uid => $uname) {
    print '<option value="' . $uid . '"' . ($filter_user == $uid ? ' selected' : '') . '>'
        . dol_escape_htmltag($uname) . '</option>';
}
print '</select>';
print '</div>';

// Filtre anomalies
print '<div style="display:flex;align-items:center;gap:6px;">';
print '<input type="checkbox" name="filter_anomaly" value="1" id="cb_anomaly"' . ($filter_anomaly ? ' checked' : '') . ' class="flat">';
print '<label for="cb_anomaly">Anomalies uniquement</label>';
print '</div>';

print '<input type="submit" class="button" value="Filtrer">';

// Navigation : le pas suit la portée choisie.
$date_today = date('Y-m-d');
if ($filter_scope === 'annee') {
    $date_prev = date('Y-m-d', strtotime('-1 year', $ts_ref));
    $date_next = date('Y-m-d', strtotime('+1 year', $ts_ref));
    $lbl_prev = '◀ Année préc.'; $lbl_next = 'Année suiv. ▶'; $lbl_now = 'Cette année';
} elseif ($filter_scope === 'mois') {
    // Le 1er du mois comme point d'appui : partir du 31 donnerait un « mois
    // précédent » faux pour les mois de 30 jours.
    $date_prev = date('Y-m-d', strtotime('-1 month', strtotime(date('Y-m-01', $ts_ref))));
    $date_next = date('Y-m-d', strtotime('+1 month', strtotime(date('Y-m-01', $ts_ref))));
    $lbl_prev = '◀ Mois préc.'; $lbl_next = 'Mois suiv. ▶'; $lbl_now = 'Ce mois';
} else {
    $date_prev = date('Y-m-d', $ts_ref - 86400);
    $date_next = date('Y-m-d', $ts_ref + 86400);
    $lbl_prev = '◀ Jour préc.'; $lbl_next = 'Jour suiv. ▶'; $lbl_now = 'Aujourd\'hui';
}
$nav = '&filter_user=' . (int) $filter_user . '&filter_scope=' . $filter_scope;
print '<div style="display:flex;gap:6px;margin-left:auto;">';
print '<a href="?filter_date=' . $date_prev . $nav . '" class="button small">' . $lbl_prev . '</a>';
print '<a href="?filter_date=' . $date_today . $nav . '" class="button small">' . $lbl_now . '</a>';
if ($date_end < $date_today) {
    print '<a href="?filter_date=' . $date_next . $nav . '" class="button small">' . $lbl_next . '</a>';
}
print '</div>';
print '</div>';
print '</form>';

// ── Résumé du jour ────────────────────────────────────────────────────
// Un pointage supprimé ne compte plus nulle part : ni dans le total, ni dans
// les anomalies. Il a son propre compteur pour rester visible.
$nb_supprimes = count(array_filter($events, fn($e) => $e->deleted));
$nb_total     = count($events) - $nb_supprimes;
$nb_anomalies = count(array_filter($events, fn($e) => $e->is_anomaly && !$e->corrected && !$e->deleted));
$nb_corriges  = count(array_filter($events, fn($e) => $e->corrected && !$e->deleted));

print '<div style="font-weight:600;margin-bottom:8px;">' . dol_escape_htmltag($periode_label);
if ($tronque) {
    print ' <span style="font-weight:400;color:#c0392b;font-size:12px;">— affichage limité aux '
        . $LIMITE_LIGNES . ' pointages les plus récents de la période, affinez le filtre</span>';
}
print '</div>';

print '<div style="display:flex;gap:12px;margin-bottom:16px;flex-wrap:wrap;">';
$stats = [
    ['label' => 'Pointages',  'val' => $nb_total,     'color' => '#1B3A6B'],
    ['label' => 'Anomalies',  'val' => $nb_anomalies,  'color' => $nb_anomalies > 0 ? '#c0392b' : '#1E7A45'],
    ['label' => 'Corrigés',   'val' => $nb_corriges,   'color' => '#E07B20'],
    ['label' => 'Supprimés',  'val' => $nb_supprimes,  'color' => '#8a8a8a'],
];
foreach ($stats as $s) {
    print '<div style="background:#f8f8f8;border-left:4px solid ' . $s['color'] . ';'
        . 'border-radius:6px;padding:10px 16px;min-width:120px;">';
    print '<div style="font-size:24px;font-weight:700;color:' . $s['color'] . '">' . $s['val'] . '</div>';
    print '<div style="font-size:13px;color:#666">' . $s['label'] . '</div>';
    print '</div>';
}
print '</div>';

// ── Tableau des pointages ─────────────────────────────────────────────
if (empty($events)) {
    print '<div class="opacitymedium" style="text-align:center;padding:40px;">'
        . 'Aucun pointage enregistré pour ce jour.</div>';
} else {
    print '<div class="div-table-responsive">';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<td>Employé</td>';
    // Sur un mois ou une année, l'heure seule ne situe plus rien.
    if ($filter_scope !== 'jour') { print '<td class="center">Date</td>'; }
    print '<td class="center">Heure</td>';
    print '<td class="center">Écart</td>';
    print '<td class="center">Type</td>';
    print '<td class="center">Section</td>';
    print '<td class="center">Statut</td>';
    print '<td class="center">IP</td>';
    print '<td class="center">Actions</td>';
    print '</tr>';

    // Un seul objet pour toute la boucle : ses caches de planning et de
    // configuration servent alors à toutes les lignes.
    $calculateur = new DolipointageEvent($db);

    foreach ($events as $i => $ev) {
        $nom = trim($ev->firstname . ' ' . $ev->lastname) ?: 'Employé #' . $ev->fk_user;
        $ts  = $db->jdate($ev->pointage_dt);

        // Couleur de la ligne. La suppression prime sur tout le reste :
        // un pointage supprimé ne compte plus, son anomalie éventuelle non plus.
        $row_style = '';
        if ($ev->deleted) {
            $row_style = 'style="opacity:.45;text-decoration:line-through;background:#f2f2f2;"';
        } elseif ($ev->corrected) {
            $row_style = 'style="opacity:.55;text-decoration:line-through;"';
        } elseif ($ev->is_anomaly) {
            $row_style = 'style="background:#fff0f0;"';
        }

        print '<tr class="oddeven" ' . $row_style . '>';

        // Employé
        // Employé
$parts    = array_filter(explode(' ', $nom));
$initials = '';
foreach (array_slice(array_values($parts), 0, 2) as $p) {
    $initials .= strtoupper(mb_substr($p, 0, 1, 'UTF-8'));
}
$av_bg = listAvatarBg($ev->firstname ?? '', $ev->lastname ?? '');
print '<td>';
print '<div class="list-emp-cell">';
print '<div class="list-av" style="background:'.dol_escape_htmltag($av_bg).';">'.dol_escape_htmltag($initials).'</div>';
print '<b>'.dol_escape_htmltag($nom).'</b>';
print '</div>';
print '</td>';

        // Date (hors vue journalière)
        if ($filter_scope !== 'jour') {
            print '<td class="center"><small>';
            if (empty($ev->pointage_dt)) {
                // Anomalie sans horodatage : c'est sa date de création qui la situe.
                print dol_print_date($db->jdate($ev->date_creation ?? null), 'day');
            } else {
                print dol_print_date($ts, 'day');
            }
            print '</small></td>';
        }

        // Heure
        print '<td class="center">';
        if (empty($ev->pointage_dt) || $ev->pointage_dt === null) {
            print '<span class="opacitymedium">—</span>';
        } else {
            print dol_print_date($ts, 'hour');
        }
        print '</td>';

        // Écart à l'horaire prévu, aux DEUX bouts de la journée.
        //
        // Les sorties en étaient exclues jusqu'au 01/09/2026 : « une sortie
        // s'apprécie sur la durée travaillée, pas sur une heure de fin
        // théorique ». C'était vrai du CALCUL des heures — qui n'a pas changé —
        // mais pas de la lecture : un salarié parti avant la fin de son créneau
        // ne le voyait nulle part, et son responsable non plus. Demande de
        // CM Services, premier jour d'usage réel.
        //
        // Deux libellés distincts, et non le même appliqué deux fois : sur une
        // sortie, « 18 min de retard » en rouge dirait le contraire de ce qui
        // s'est passé. Voir dolipointage_ecart_sortie_label().
        print '<td class="center">';
        if ($ev->deleted) {
            print '<span class="opacitymedium">&mdash;</span>';
        } elseif ($ev->type_pointage === 'IN') {
            print dolipointage_ecart_label($calculateur->ecartEntree($ev->fk_user, $ev->section, $ts));
        } elseif ($ev->type_pointage === 'OUT') {
            print dolipointage_ecart_sortie_label($calculateur->ecartSortie($ev->fk_user, $ev->section, $ts));
        } else {
            print '<span class="opacitymedium">&mdash;</span>';
        }
        print '</td>';

        // Type
        print '<td class="center">' . dolipointage_type_label($ev->type_pointage) . '</td>';

        // Section
        print '<td class="center">' . dolipointage_section_label($ev->section) . '</td>';

        // Statut
        print '<td class="center">';
        if ($ev->deleted) {
            $del_nom = trim($ev->del_firstname . ' ' . $ev->del_lastname);
            $del_tip = 'Supprimé' . ($del_nom ? ' par ' . $del_nom : '')
                . ($ev->deleted_dt ? ' le ' . dol_print_date($db->jdate($ev->deleted_dt), 'dayhour') : '')
                . ($ev->deletion_note ? ' — ' . $ev->deletion_note : '');
            print '<span class="badge" style="background:#d8d8d8;color:#444" '
                . 'title="' . dol_escape_htmltag($del_tip) . '">Supprimé</span>';
        } elseif ($ev->corrected) {
            $corr_nom = trim($ev->corr_firstname . ' ' . $ev->corr_lastname);
            print '<span class="badge" style="background:#e8e8e8;color:#555" '
                . 'title="Corrigé par ' . dol_escape_htmltag($corr_nom) . ' — ' . $ev->correction_note . '">'
                . 'Corrigé</span>';
        } elseif ($ev->is_anomaly) {
            $labels = [
                'DOUBLE_IN'         => 'Double entrée',
                'NO_IN'             => 'Sans entrée',
                'HEURE_INCOHERENTE' => 'Heure incohérente',
                'RETARD'            => 'Retard',
                'SECTION_MANQUANTE' => 'Section manquante',
            ];
            $anom_label = $labels[$ev->anomaly_type] ?? $ev->anomaly_type;
            print '<span class="badge badge-danger" title="' . dol_escape_htmltag($anom_label) . '">' . $anom_label . '</span>';
        } else {
            print '<span class="badge badge-success">OK</span>';
        }
        print '</td>';

        // IP
        print '<td class="center"><small class="opacitymedium">' . dol_escape_htmltag($ev->ip_address ?: '—') . '</small></td>';

        // Actions
        print '<td class="center">';
        if ($ev->deleted && $user->hasRight('dolipointage', 'corriger')) {
            print '<a href="?action=restaurer&token=' . newToken() . '&eventid=' . (int) $ev->rowid
                . '&filter_user=' . (int) $filter_user
                . '&filter_scope=' . dol_escape_htmltag($filter_scope)
                . '&filter_date=' . dol_escape_htmltag($filter_date) . '"'
                . ' class="butAction" style="font-size:12px;padding:4px 8px;"'
                . ' onclick="return confirm(\'Restaurer ce pointage ? Il comptera de nouveau dans les heures.\');">'
                . 'Restaurer</a>';
        }
        if (!$ev->deleted && !$ev->corrected && $user->hasRight('dolipointage', 'corriger')) {
            print '<a href="#" class="butAction" style="font-size:12px;padding:4px 8px;"'
                // Horodatage COMPLET du pointage corrigé, pas la seule date :
                // le champ était pré-rempli avec l'heure du navigateur, si bien
                // que corriger un motif sans toucher au champ déplaçait le
                // pointage à l'heure du clic, en silence. Relevé le 24/08/2026.
                . ' onclick="openCorrection(' . $ev->rowid . ',\''
                . dol_escape_js(dol_print_date($ts, '%Y-%m-%d') . 'T' . dol_print_date($ts, '%H:%M')) . '\','
                . '\'' . $ev->type_pointage . '\','
                . '\'' . dol_escape_js($nom) . '\'); return false;">'
                . 'Corriger</a>';
            print '<a href="#" class="butActionDelete" style="font-size:12px;padding:4px 8px;margin-left:4px;"'
                . ' onclick="openSuppression(' . (int) $ev->rowid . ',\'' . dol_escape_js($nom) . '\','
                . '\'' . dol_escape_js(empty($ev->pointage_dt) ? '—' : dol_print_date($ts, 'hour')) . '\'); return false;">'
                . 'Supprimer</a>';
        }
        if ($ev->deleted && $ev->deletion_note) {
            print '<span class="opacitymedium" style="font-size:11px;display:block;margin-top:2px;">'
                . dol_escape_htmltag(dol_trunc($ev->deletion_note, 40)) . '</span>';
        }
        if ($ev->corrected && $ev->correction_note) {
            print '<span class="opacitymedium" style="font-size:11px;display:block;margin-top:2px;">'
                . dol_escape_htmltag(substr($ev->correction_note, 0, 40)) . (strlen($ev->correction_note) > 40 ? '…' : '')
                . '</span>';
        }
        print '</td>';

        print '</tr>';
    }
    print '</table>';
    print '</div>';
}

// ── Modal de correction ───────────────────────────────────────────────
print '<div id="modal-correction" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
    . 'background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;">';
print '<div style="background:#fff;border-radius:16px;padding:28px;max-width:460px;width:90%;margin:20px;">';
print '<h3 id="modal-title" style="margin-bottom:16px;color:#1B3A6B;">Corriger un pointage</h3>';

print '<form id="formCorrection" method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token"       value="' . newToken() . '">';
print '<input type="hidden" name="action"      value="corriger">';
print '<input type="hidden" name="eventid"     id="modal-eventid"     value="">';
print '<input type="hidden" name="filter_user" value="' . (int)$filter_user . '">';
print '<input type="hidden" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '">';
print '<input type="hidden" name="filter_scope" value="' . dol_escape_htmltag($filter_scope) . '">';

print '<table class="border centpercent">';

// Type
print '<tr><td style="width:40%"><b>Type de pointage</b></td><td>';
print '<select name="nouveau_type" id="modal-type" class="flat minwidth150">';
print '<option value="IN">Entrée</option>';
print '<option value="OUT">Sortie</option>';
print '</select>';
print '</td></tr>';

// Date/heure
print '<tr><td><b>Date et heure</b></td><td>';
print '<input type="datetime-local" name="nouvelle_dt" id="modal-dt" class="flat" style="width:200px">';
print '</td></tr>';

// Motif (obligatoire)
print '<tr><td><b>Motif <span style="color:red">*</span></b></td><td>';
print '<input type="text" name="motif" id="modal-motif" class="flat minwidth200"'
    . ' placeholder="Ex: Oubli de pointage, erreur de saisie…" maxlength="500">';
print '</td></tr>';

print '</table>';
print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeCorrection()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotif()">Enregistrer la correction</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

// ── Modal de suppression ──────────────────────────────────────────────
print '<div id="modal-suppression" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
    . 'background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;">';
print '<div style="background:#fff;border-radius:16px;padding:28px;max-width:460px;width:90%;margin:20px;">';
print '<h3 id="suppr-title" style="margin-bottom:8px;color:#8a2b2b;">Supprimer un pointage</h3>';
print '<p class="opacitymedium" style="font-size:13px;margin-bottom:16px;">'
    . 'Le pointage ne sera pas effacé de la base : il restera affiché barré, avec votre nom et ce motif, '
    . 'et cessera de compter dans les heures. Vous pourrez le restaurer.</p>';

print '<form id="formSuppression" method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token"       value="' . newToken() . '">';
print '<input type="hidden" name="action"      value="supprimer">';
print '<input type="hidden" name="eventid"     id="suppr-eventid"     value="">';
print '<input type="hidden" name="filter_user" value="' . (int) $filter_user . '">';
print '<input type="hidden" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '">';
print '<input type="hidden" name="filter_scope" value="' . dol_escape_htmltag($filter_scope) . '">';

print '<table class="border centpercent">';
print '<tr><td style="width:40%"><b>Motif <span style="color:red">*</span></b></td><td>';
print '<input type="text" name="motif_suppression" id="suppr-motif" class="flat minwidth200"'
    . ' placeholder="Ex: badge testé, doublon, pointage d\'essai…" maxlength="500">';
print '</td></tr>';
print '</table>';
print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeSuppression()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotifSuppression()">Supprimer le pointage</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

llxFooter();
$db->close();
?>
<script>
function openCorrection(id, date, type, nom) {
    document.getElementById('modal-eventid').value = id;
    document.getElementById('modal-title').textContent = 'Corriger le pointage de ' + nom;
    document.getElementById('modal-type').value = type;
    // Horodatage du pointage corrigé, transmis complet par le serveur. Ne
    // JAMAIS y substituer l'heure du navigateur : corriger un motif se ferait
    // alors au prix d'un déplacement silencieux du pointage.
    document.getElementById('modal-dt').value = date;
    document.getElementById('modal-motif').value = '';
    var modal = document.getElementById('modal-correction');
    modal.style.display = 'flex';
    setTimeout(function(){ document.getElementById('modal-motif').focus(); }, 100);
}
function closeCorrection() {
    document.getElementById('modal-correction').style.display = 'none';
}
function checkMotif() {
    if (!document.getElementById('modal-motif').value.trim()) {
        alert('Le motif de correction est obligatoire.');
        return false;
    }
    return true;
}
// Fermer en cliquant hors du modal
document.getElementById('modal-correction').addEventListener('click', function(e) {
    if (e.target === this) closeCorrection();
});

function openSuppression(id, nom, heure) {
    document.getElementById('suppr-eventid').value = id;
    document.getElementById('suppr-title').textContent = 'Supprimer le pointage de ' + nom + ' (' + heure + ')';
    document.getElementById('suppr-motif').value = '';
    var modal = document.getElementById('modal-suppression');
    modal.style.display = 'flex';
    setTimeout(function(){ document.getElementById('suppr-motif').focus(); }, 100);
}
function closeSuppression() {
    document.getElementById('modal-suppression').style.display = 'none';
}
function checkMotifSuppression() {
    if (!document.getElementById('suppr-motif').value.trim()) {
        alert('Le motif de suppression est obligatoire.');
        return false;
    }
    return true;
}
document.getElementById('modal-suppression').addEventListener('click', function(e) {
    if (e.target === this) closeSuppression();
});
</script>