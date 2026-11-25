<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Dépassements d'horaire, côté responsable
 *
 * Le pendant de « Mon espace » : là où le salarié explique ses propres
 * dépassements, le responsable les voit tous, lit ce qui a été écrit, et peut
 * écrire à la place de quelqu'un qui ne l'a pas fait.
 *
 * DEUX ASYMÉTRIES ASSUMÉES avec l'écran du salarié
 *
 * 1. Cet écran LIT ?fk_user=. C'est légitime ici — il est réservé aux
 *    porteurs de 'consulter_tous' — mais la valeur reçue est vérifiée contre
 *    le périmètre : un identifiant hors périmètre ne donne rien à voir et
 *    rien à écrire.
 *
 * 2. Le délai de grâce ne s'applique PAS au responsable. C'est ce que promet
 *    le bandeau du salarié sur un mois clos : « voyez votre responsable, qui
 *    peut encore saisir pour vous ». Un écran qui refuserait ici démentirait
 *    l'autre.
 *
 * Ce qui est écrit depuis cet écran porte l'origine RESPONSABLE. La
 * distinction n'est pas cosmétique : devant une contestation de paie, une
 * explication rapportée par le responsable et une explication écrite par
 * l'intéressé ne valent pas la même chose, et rien ne permettrait de les
 * départager après coup si on ne les séparait pas dès l'écriture.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))       { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))    { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php')) { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');
$langs->loadLangs(['dolipointage@dolipointage']);

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))                { accessforbidden('Module DOLIPOINTAGE non activé'); }

$peut_ecrire = $user->hasRight('dolipointage', 'corriger');

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES
// ─────────────────────────────────────────────────────────────────────
$month     = (int) (GETPOST('month', 'int') ?: date('m'));
$year      = (int) (GETPOST('year',  'int') ?: date('Y'));
$fk_filtre = (int) GETPOST('fk_user', 'int');
$action    = GETPOST('action', 'aZ09');

if ($month < 1 || $month > 12)     { $month = (int) date('m'); }
if ($year  < 2020 || $year > 2100) { $year  = (int) date('Y'); }

$date_start = sprintf('%04d-%02d-01', $year, $month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

// ─────────────────────────────────────────────────────────────────────
// PÉRIMÈTRE — établi AVANT tout traitement d'écriture
//
// L'ordre compte : c'est cette liste qui sert à valider le fk_user reçu en
// POST. La construire après le traitement laisserait la porte ouverte à une
// écriture sur un compte exclu du pointage.
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
    . " WHERE u.statut = 1 AND u.employee = 1"
    . " AND u.entity IN (0, " . (int) $conf->entity . ")"
    // Même règle que le tableau de bord : sans ligne de configuration,
    // l'employé est concerné par défaut.
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$employees = [];
$res_emp   = $db->query($sql_emp);
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $employees[(int) $obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
    }
    $db->free($res_emp);
}

// Un filtre qui désigne quelqu'un hors périmètre n'est pas une erreur à
// signaler : c'est un filtre sans objet, qu'on ignore.
if ($fk_filtre > 0 && !isset($employees[$fk_filtre])) { $fk_filtre = 0; }

$moteur = new DolipointageEvent($db);

// ─────────────────────────────────────────────────────────────────────
// SAISIE POUR LE COMPTE D'UN SALARIÉ
//
// Comme sur l'écran du salarié, ni l'écart ni le seuil ne viennent du
// formulaire : ils sont recalculés ici. Le seul champ d'identité accepté est
// vérifié contre le périmètre juste au-dessus.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'justifier') {
    if (!$peut_ecrire) { accessforbidden(); }

    $cible = (int) GETPOST('cible',  'int');
    $jour  =       GETPOST('jour',   'alpha');
    $type  =       GETPOST('type',   'alpha');
    $texte =       GETPOST('texte',  'alphanohtml');
    $erreur = '';

    if (!isset($employees[$cible])) {
        $erreur = 'Employé inconnu ou hors du périmètre du pointage.';
    } elseif (!in_array($type, ['HSUP', 'RETARD'], true)) {
        $erreur = 'Type d\'écart invalide.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour)) {
        $erreur = 'Date invalide.';
    } else {
        $calc = $moteur->getJourneeCalcul($cible, $jour);
        $deja = $moteur->getJustification($cible, $jour, $type);

        $justifiable = ($type === 'HSUP')
            ? !empty($calc['hsup_justifiable'])
            : !empty($calc['retard_justifiable']);

        $minutes = ($type === 'HSUP')
            ? (int) $calc['heures_sup']
            : (int) $calc['retard_minutes'];

        $seuil = ($type === 'HSUP')
            ? $moteur->seuilHsup($cible)
            : (int) $calc['retard_seuil'];

        if (!$justifiable && $deja === null) {
            $erreur = ($type === 'RETARD')
                ? 'Cette journée ne porte pas de retard à expliquer.'
                : 'Cette journée n\'appelle pas de justification.';
        } else {
            $res_j = $moteur->justifier(
                $cible,
                $jour,
                $type,
                $minutes,
                $seuil,
                $texte,
                'RESPONSABLE',
                (int) $user->id
            );
            if ($res_j > 0) {
                setEventMessages('Explication enregistrée pour '
                    . dol_escape_htmltag($employees[$cible]) . '.', null, 'mesgs');
            } else {
                $erreur = $moteur->error;
            }
        }
    }

    if ($erreur !== '') { setEventMessages($erreur, null, 'errors'); }

    header('Location: ' . $_SERVER['PHP_SELF'] . '?month=' . $month . '&year=' . $year
        . ($fk_filtre > 0 ? '&fk_user=' . $fk_filtre : ''));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES
// ─────────────────────────────────────────────────────────────────────
$cibles = ($fk_filtre > 0) ? [$fk_filtre => $employees[$fk_filtre]] : $employees;

// Tous les pointages du mois, en une requête pour tout le monde.
$sql_ev = "SELECT e.fk_user, e.type_pointage, e.section, e.pointage_dt,"
    . " e.is_anomaly, e.anomaly_type"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity = " . (int) $conf->entity
    . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape($date_start) . "'"
    . "   AND '" . $db->escape($date_end) . "'"
    . " AND e.corrected = 0 AND e.deleted = 0"
    . " ORDER BY e.fk_user, e.pointage_dt ASC";

$all_events = [];
$res_ev     = $db->query($sql_ev);
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $all_events[(int) $obj->fk_user][$ymd][] = $obj;
    }
    $db->free($res_ev);
}

$justifs_tous = $moteur->getJustificationsMoisTous($month, $year);

// Une ligne par journée concernée : soit elle appelle une explication, soit
// elle en a déjà reçu une. Les journées au-dessus du seuil mais sans planning
// connu n'y figurent pas — hsup_justifiable les exclut déjà, et réclamer une
// explication sur un écart mesuré contre un horaire de repli serait injuste.
$lignes      = [];
$nb_manquant = 0;

foreach ($cibles as $uid => $nom) {
    $recap = $moteur->getRecapMensuel(
        $uid, $month, $year,
        isset($all_events[$uid]) ? $all_events[$uid] : []
    );

    foreach ($recap['days'] as $ymd => $j) {
        // Une ligne par type. Le retard d'abord : il porte sur l'arrivée.
        foreach (['RETARD', 'HSUP'] as $type) {
            $ja = isset($justifs_tous[$uid][$ymd][$type]) ? $justifs_tous[$uid][$ymd][$type] : null;

            $justifiable = ($type === 'HSUP')
                ? !empty($j['hsup_justifiable'])
                : !empty($j['retard_justifiable']);

            if ($ja === null && !$justifiable) { continue; }

            if ($ja === null) {
                $etat = 'manquant';
                $nb_manquant++;
            } elseif (!empty($ja['par_employe'])) {
                $etat = 'employe';
            } else {
                $etat = 'responsable';
            }

            // LES HORAIRES RÉELLEMENT BADGÉS — demande de la réunion du 11/09/2026.
            // Les sessions retenues par le calcul, dans l'ordre chronologique
            // (getJourneeCalcul les trie déjà par heure d'entrée), et non les
            // badges bruts : ce sont elles qui font le « Réalisé » d'à côté.
            // Une session sans sortie s'écrit « 13:57-… » ; une sortie sans
            // entrée n'a rien à afficher ici, elle a son bandeau dans la liste.
            $badge = [];
            foreach ($j['paires'] as $p_b) {
                if (empty($p_b['IN'])) { continue; }
                $badge[] = date('H:i', $p_b['IN']) . '-' . (!empty($p_b['OUT']) ? date('H:i', $p_b['OUT']) : '…');
            }

            $lignes[] = [
                'uid'      => $uid,
                'nom'      => $nom,
                'ymd'      => $ymd,
                'type'     => $type,
                'prevu'    => $j['creneaux'],
                'badge'    => $badge,
                'minutes'  => $j['minutes'],
                'theo'     => $j['theorique'],
                // L'écart figé prime sur l'écart recalculé : c'est celui sur
                // lequel la personne s'est expliquée.
                'ecart'    => ($ja !== null)
                    ? (int) $ja['minutes']
                    : (($type === 'HSUP') ? (int) $j['heures_sup'] : (int) $j['retard_minutes']),
                'fige'     => ($ja !== null),
                // L'écart TEL QU'IL SE RECALCULE AUJOURD'HUI, à côté de celui
                // qui a été figé. C'est leur comparaison qui fait le repère du
                // 5.0 : quand un horaire change, une explication écrite peut se
                // retrouver à décrire un écart qui n'existe plus. On ne l'efface
                // pas — on l'étiquette, comme le « ne compte pas » des congés.
                // Aucun stockage : les deux valeurs sont déjà dans cette portée.
                'ecart_actuel' => ($type === 'HSUP')
                    ? (int) $j['heures_sup']
                    : (int) $j['retard_minutes'],
                'seuil'    => ($ja !== null)
                    ? (int) $ja['seuil']
                    : (($type === 'HSUP') ? $moteur->seuilHsup($uid) : (int) $j['retard_seuil']),
                'etat'     => $etat,
                'rowid'    => ($ja !== null) ? (int) $ja['rowid'] : 0,
            ];
        }
    }
}

// Tri chronologique, puis par employé : le responsable traite un mois dans
// l'ordre des jours, pas dans l'ordre alphabétique des noms.
usort($lignes, function ($a, $b) {
    if ($a['ymd'] !== $b['ymd']) { return strcmp($a['ymd'], $b['ymd']); }
    if ($a['nom'] !== $b['nom']) { return strcmp($a['nom'], $b['nom']); }
    // RETARD avant HSUP sur une même journée : l'ordre du déroulé, pas
    // l'alphabet. strcmp donnerait l'inverse.
    return ($a['type'] === 'RETARD') ? -1 : 1;
});

// Les fils, un par justification existante.
$fils = [];
foreach ($lignes as $l) {
    if ($l['rowid'] > 0) { $fils[$l['rowid']] = $moteur->getFil($l['rowid']); }
}

$mois_ouvert = dolipointage_mois_ouvert($date_start);

$mois_fr  = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',
             7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];
$jours_fr = [1=>'Lun',2=>'Mar',3=>'Mer',4=>'Jeu',5=>'Ven',6=>'Sam',7=>'Dim'];

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Retards et dépassements — DOLIPOINTAGE', '');

print load_fiche_titre('Retards et dépassements — ' . $mois_fr[$month] . ' ' . $year,
    '', 'dolipointage@dolipointage');

print <<<CSS
<style>
.jz-bar{display:flex;align-items:center;gap:10px;margin-bottom:16px;flex-wrap:wrap}
.jz-mois{font-size:15px;font-weight:600;color:var(--color-text-primary)}
.jz-t{width:100%;border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden}
.jz-t thead tr{background:#1B3A6B}
.jz-t th{color:#fff;font-size:11px;font-weight:500;padding:8px 10px;text-align:center}
.jz-t th:first-child,.jz-t th:nth-child(2){text-align:left}
.jz-t td{padding:7px 10px;font-size:12px;text-align:center;border-top:1px solid #f0f0f0}
.jz-t td:first-child,.jz-t td:nth-child(2){text-align:left}
.jz-t td:first-child{font-weight:600}
tr.jz-ko td{background:#fffbeb}
.jz-prevu{font-size:10px;color:#888;line-height:1.35}
.jz-tag{display:inline-block;padding:1px 8px;border-radius:9px;font-size:10px;font-weight:700;
        border:1px solid;text-decoration:none}
.jz-ko-tag{background:#fff3d6;color:#92400e;border-color:#f0d9a8}
.jz-emp-tag{background:#e8f5ee;color:#1E7A45;border-color:#bfe3cd}
.jz-resp-tag{background:#eef3fb;color:#1B3A6B;border-color:#ccd9ee}
/* Le repère du 5.0 : gris, discret, à côté de l'état — il ne remplace pas
   l'explication, il la situe. Curseur d'aide, le titre porte le détail. */
.jz-recalc{background:#f1f1f1;color:#555;border-color:#d9d9d9;cursor:help;margin-left:5px}
.jz-note{font-size:12px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;
         border-radius:8px;padding:10px 14px;margin-bottom:16px}
.jz-info{font-size:12px;color:#6b7280;background:#f9fafb;border:1px solid #e5e7eb;
         border-radius:8px;padding:10px 14px;margin-bottom:16px}
#jz-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9999;
          align-items:center;justify-content:center}
#jz-modal .bx{background:#fff;border-radius:10px;padding:22px 26px;max-width:560px;width:92%;
              max-height:82vh;overflow:auto;box-shadow:0 8px 30px rgba(0,0,0,.25)}
#jz-modal h3{margin:0 0 4px;font-size:16px;color:#1B3A6B}
.jz-ec{font-size:13px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;
       border-radius:6px;padding:7px 11px;margin:10px 0 14px}
.jz-msg{border-left:3px solid #d7dee8;padding:6px 0 6px 10px;margin-bottom:10px}
.jz-msg-h{font-size:11px;color:#6b7280;margin-bottom:2px}
.jz-msg-r{border-left-color:#1B3A6B}
#jz-modal textarea{width:100%;min-height:90px;font-family:inherit;font-size:13px;padding:8px}
</style>
CSS;

// ── Navigation ────────────────────────────────────────────────────────
$prev_m = $month - 1; $prev_y = $year; if ($prev_m < 1)  { $prev_m = 12; $prev_y--; }
$next_m = $month + 1; $next_y = $year; if ($next_m > 12) { $next_m = 1;  $next_y++; }
$suffixe = ($fk_filtre > 0) ? '&fk_user=' . $fk_filtre : '';

print '<div class="jz-bar">';
print '<a class="button small" href="?month=' . $prev_m . '&year=' . $prev_y . $suffixe . '">◀ Mois préc.</a>';
print '<span class="jz-mois">' . $mois_fr[$month] . ' ' . $year . '</span>';
print '<a class="button small" href="?month=' . $next_m . '&year=' . $next_y . $suffixe . '">Mois suiv. ▶</a>';

print '<form method="GET" action="' . $_SERVER['PHP_SELF'] . '" style="display:inline-flex;gap:6px;margin-left:12px">';
print '<input type="hidden" name="month" value="' . $month . '">';
print '<input type="hidden" name="year"  value="' . $year . '">';
print '<select name="fk_user" onchange="this.form.submit()">';
print '<option value="0">Tous les employés</option>';
foreach ($employees as $uid => $nom) {
    print '<option value="' . $uid . '"' . ($fk_filtre === $uid ? ' selected' : '') . '>'
        . dol_escape_htmltag($nom) . '</option>';
}
print '</select>';
print '</form>';
print '</div>';

// ── Ce que l'écran montre, et ce qu'il ne montre pas ──────────────────
if (!$mois_ouvert) {
    print '<div class="jz-info">Ce mois est clos pour les salariés : ils ne peuvent plus'
        . ' saisir eux-mêmes. Vous, si — c\'est ce que leur écran leur annonce.'
        . ' Une explication saisie ici portera la mention <b>rapportée par le responsable</b>.</div>';
}

if ($nb_manquant > 0) {
    // On compte des ÉCARTS et non des journées : une même journée peut porter
    // un retard ET un dépassement, et annoncer « 1 journée » pour deux
    // explications attendues serait faux.
    print '<div class="jz-note"><b>' . $nb_manquant . ' écart' . ($nb_manquant > 1 ? 's' : '')
        . ' sans explication.</b> Cliquez sur le repère pour lire le fil ou écrire.</div>';
}

// ── Tableau ───────────────────────────────────────────────────────────
if (empty($lignes)) {
    print '<div class="jz-info">Aucun retard ni dépassement au-delà du seuil sur ce mois.'
        . ' Les journées sans planning connu n\'y figurent pas : leur écart serait mesuré'
        . ' contre un horaire de repli, et non contre un horaire convenu.</div>';
} else {
    print '<div class="div-table-responsive">';
    print '<table class="jz-t">';
    print '<thead><tr>';
    print '<th>Employé</th><th>Jour</th><th>Écart</th><th>Prévu</th><th>Badgé</th><th>Réalisé</th>';
    print '<th>Ampleur</th><th>État</th>';
    print '</tr></thead><tbody>';

    foreach ($lignes as $i => $l) {
        $prevu = [];
        foreach ($l['prevu'] as $c) { $prevu[] = $c['debut'] . '-' . $c['fin']; }

        print '<tr class="' . ($l['etat'] === 'manquant' ? 'jz-ko' : '') . '">';
        print '<td>' . dol_escape_htmltag($l['nom']) . '</td>';
        print '<td>' . $jours_fr[(int) date('N', strtotime($l['ymd']))] . ' '
            . date('d/m/Y', strtotime($l['ymd'])) . '</td>';
        // « Retard » / « Dépassement » et non « RETARD » / « HSUP » : la colonne
        // se lit, elle n'est pas un extrait de base.
        print '<td>' . ($l['type'] === 'RETARD' ? 'Retard' : 'Dépassement') . '</td>';
        print '<td class="jz-prevu">' . implode('<br>', array_map('dol_escape_htmltag', $prevu)) . '</td>';
        print '<td class="jz-prevu">' . (empty($l['badge']) ? '—' : implode('<br>', array_map('dol_escape_htmltag', $l['badge']))) . '</td>';
        print '<td>' . dolipointage_format_duration($l['minutes']) . '</td>';
        // Le retard se compte à l'arrivée, le dépassement sur la journée : le
        // signe « + » n'a de sens que pour le second.
        print '<td><b>' . ($l['type'] === 'HSUP' ? '+' : '')
            . dolipointage_format_duration($l['ecart']) . '</b></td>';

        print '<td>';
        $cls = ($l['etat'] === 'manquant') ? 'jz-ko-tag'
             : (($l['etat'] === 'employe') ? 'jz-emp-tag' : 'jz-resp-tag');
        $lib = ($l['etat'] === 'manquant') ? 'sans explication'
             : (($l['etat'] === 'employe') ? 'expliqué par l\'intéressé' : 'rapporté par le responsable');
        print '<a href="#" class="jz-tag ' . $cls . '" onclick="jzFil(' . (int) $i . '); return false;">'
            . $lib . '</a>';

        // ── LE REPÈRE DU 5.0 ─────────────────────────────────────────
        //
        // Une explication porte sur l'écart tel qu'il était au moment où elle
        // a été écrite. Si l'horaire de la journée change ensuite, elle décrit
        // un écart qui n'est plus celui d'aujourd'hui — parfois plus d'écart
        // du tout.
        //
        // On ne l'efface pas : elle a été écrite de bonne foi, et l'effacer
        // ferait disparaître une pièce du dossier. On l'étiquette, comme le
        // « ne compte pas » des congés.
        //
        // LE TEXTE NE DIT QUE LES DEUX NOMBRES, ET AUCUNE CAUSE. Un horaire
        // corrigé, un pointage corrigé, un congé ajouté : trois causes
        // possibles, et rien ici ne permet de trancher entre elles. Écrire
        // « l'horaire a changé » serait affirmer l'une des trois.
        if (!empty($l['fige']) && (int) $l['ecart_actuel'] !== (int) $l['ecart']) {
            $disparu = ((int) $l['ecart_actuel'] === 0);
            $titre = 'Cette explication porte sur un écart de '
                . dolipointage_format_duration($l['ecart']) . '. Recalculé aujourd\'hui, '
                . ($disparu
                    ? 'cet écart est nul.'
                    : 'il est de ' . dolipointage_format_duration($l['ecart_actuel']) . '.')
                . ' L\'explication reste attachée à la journée ; elle ne décrit plus la'
                . ' situation actuelle.';
            print ' <span class="jz-tag jz-recalc" title="' . dol_escape_htmltag($titre) . '">'
                . ($disparu ? 'l\'écart a disparu' : 'écart recalculé') . '</span>';
        }

        print '</td>';
        print '</tr>';
    }

    print '</tbody></table></div>';
}

// ─────────────────────────────────────────────────────────────────────
// FENÊTRE — lecture du fil et saisie
// ─────────────────────────────────────────────────────────────────────
$jeu = [];
foreach ($lignes as $i => $l) {
    $lignes_fil = '';
    if ($l['rowid'] > 0 && !empty($fils[$l['rowid']])) {
        foreach ($fils[$l['rowid']] as $m) {
            $resp = ($m['origine'] === 'RESPONSABLE');
            $qui  = $resp
                ? dol_escape_htmltag($m['auteur']) . ' — responsable'
                : dol_escape_htmltag($l['nom']) . ' — l\'intéressé';
            $lignes_fil .= '<div class="jz-msg' . ($resp ? ' jz-msg-r' : '') . '">'
                . '<div class="jz-msg-h">' . $qui . ' · '
                . dol_print_date($db->jdate($m['date_creation']), 'dayhour')
                . ($m['retouche'] ? ' <span style="color:#c0392b" title="Cette entrée a été modifiée en base après sa création">· modifiée</span>' : '')
                . '</div>'
                . '<div>' . nl2br(dol_escape_htmltag($m['texte'])) . '</div>'
                . '</div>';
        }
    }

    $jeu[$i] = [
        // Pas d'échappement HTML ici : ce titre est posé par textContent, qui
        // ne fabrique pas de balisage. L'échapper ferait apparaître les
        // entités à l'écran sur un nom contenant une apostrophe.
        'titre'  => $l['nom'] . ' — '
            . $jours_fr[(int) date('N', strtotime($l['ymd']))] . ' ' . date('d/m/Y', strtotime($l['ymd'])),
        'quoi'   => ($l['type'] === 'RETARD') ? 'Retard constaté à l\'arrivée' : 'Dépassement constaté sur la journée',
        'ecart'  => dolipointage_format_duration($l['ecart']),
        'fige'   => $l['fige'] ? 1 : 0,
        'seuil'  => (int) $l['seuil'],
        'fil'    => $lignes_fil,
        'uid'    => (int) $l['uid'],
        'ymd'    => $l['ymd'],
        'type'   => $l['type'],
        'ouvert' => $peut_ecrire ? 1 : 0,
    ];
}

print '<div id="jz-modal"><div class="bx">';
print '<h3 id="jz-titre"></h3>';
print '<div class="jz-ec" id="jz-ecart"></div>';
print '<div id="jz-fil"></div>';
print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '" id="jz-form">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action"  value="justifier">';
print '<input type="hidden" name="month"   value="' . $month . '">';
print '<input type="hidden" name="year"    value="' . $year . '">';
print '<input type="hidden" name="fk_user" value="' . $fk_filtre . '">';
print '<input type="hidden" name="cible"   id="jz-cible" value="">';
print '<input type="hidden" name="jour"    id="jz-jour"  value="">';
print '<input type="hidden" name="type"    id="jz-type"  value="">';
print '<div id="jz-saisie">';
print '<label style="font-size:12px;font-weight:600" for="jz-texte">Explication rapportée</label>';
print '<div style="font-size:11px;color:#6b7280;margin-bottom:4px">Ce que vous écrivez ici sera'
    . ' identifié comme rapporté par vous, et non comme écrit par l\'intéressé.</div>';
print '<textarea name="texte" id="jz-texte" maxlength="500" placeholder="Ex. : intervention urgente, motif recueilli oralement"></textarea>';
print '</div>';
print '<div style="margin-top:14px;text-align:right">';
print '<button type="button" class="button button-cancel" onclick="jzClose()">Fermer</button> ';
print '<button type="submit" class="button button-save" id="jz-envoi">Enregistrer</button>';
print '</div>';
print '</form>';
print '</div></div>';

$jeu_json = json_encode($jeu, JSON_UNESCAPED_UNICODE);

print <<<JS
<script>
var jzData = {$jeu_json};

function jzFil(i) {
    var d = jzData[i];
    if (!d) { return; }
    document.getElementById('jz-titre').textContent = d.titre;
    document.getElementById('jz-ecart').innerHTML =
        d.quoi + ' : <b>' + d.ecart + '</b>'
        + (d.fige ? ' — figé au moment de la première explication' : '')
        + ', seuil de ' + d.seuil + ' min.';
    document.getElementById('jz-fil').innerHTML = d.fil || '';
    document.getElementById('jz-cible').value = d.uid;
    document.getElementById('jz-jour').value  = d.ymd;
    document.getElementById('jz-type').value  = d.type;
    document.getElementById('jz-texte').value = '';
    // Sans le droit 'corriger', l'écran reste consultable : on montre le fil,
    // on ne propose pas d'écrire.
    document.getElementById('jz-saisie').style.display = d.ouvert ? '' : 'none';
    document.getElementById('jz-envoi').style.display  = d.ouvert ? '' : 'none';
    document.getElementById('jz-modal').style.display  = 'flex';
    if (d.ouvert) { setTimeout(function(){ document.getElementById('jz-texte').focus(); }, 80); }
}

function jzClose() { document.getElementById('jz-modal').style.display = 'none'; }

document.getElementById('jz-form').addEventListener('submit', function (e) {
    if (!document.getElementById('jz-texte').value.trim()) {
        e.preventDefault();
        alert("L'explication est obligatoire.");
    }
});
</script>
JS;

llxFooter();
$db->close();
