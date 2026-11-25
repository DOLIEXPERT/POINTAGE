<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Espace personnel du salarié
 *
 * Le salarié y voit SON mois : ses horaires prévus, ses pointages, son solde.
 * C'est le document qui part en paie, et c'est celui qu'il doit pouvoir
 * vérifier avant qu'il ne parte.
 *
 * RÈGLE D'ISOLATION — la seule qui compte sur cet écran
 *
 * Cette page ne lit AUCUN paramètre d'identité. Pas de fk_user, pas de
 * filter_user, rien. L'employé affiché est $user->id, point.
 *
 * Ce n'est pas la même chose que « filtrer le paramètre » : un paramètre qu'on
 * ne lit pas ne peut pas être forcé. Six écrans de ce module acceptent
 * ?fk_user= sans contrôle d'appartenance — c'est correct tant qu'ils sont
 * réservés aux responsables, et c'est précisément pourquoi cet écran-ci est un
 * fichier séparé plutôt qu'un mode de recap.php.
 *
 * Le mois et l'année, eux, sont des paramètres légitimes : ils ne désignent
 * personne.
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

if (!$user->hasRight('dolipointage', 'monespace')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled))           { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// PARAMÈTRES — l'identité n'en est pas un
// ─────────────────────────────────────────────────────────────────────
$fk_user = (int) $user->id;

$month = (int) (GETPOST('month', 'int') ?: date('m'));
$year  = (int) (GETPOST('year',  'int') ?: date('Y'));
if ($month < 1 || $month > 12) { $month = (int) date('m'); }
if ($year  < 2020 || $year > 2100) { $year = (int) date('Y'); }

$date_start = sprintf('%04d-%02d-01', $year, $month);
$date_end   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

// ─────────────────────────────────────────────────────────────────────
// SAISIE D'UNE EXPLICATION
//
// Trois choses ne viennent JAMAIS du formulaire :
//   * l'employé concerné — c'est $user->id, comme partout sur cet écran ;
//   * l'écart constaté et le seuil — recalculés côté serveur au moment de
//     l'enregistrement. Les accepter du POST permettrait de figer n'importe
//     quel chiffre dans une ligne destinée à la paie ;
//   * l'origine — un salarié qui écrit ici écrit en EMPLOYE, point.
// ─────────────────────────────────────────────────────────────────────
$action = GETPOST('action', 'aZ09');

if ($action === 'justifier') {
    $jour  = GETPOST('jour',  'alpha');
    $type  = GETPOST('type',  'alpha');
    $texte = GETPOST('texte', 'alphanohtml');

    $moteur_w = new DolipointageEvent($db);
    $erreur   = '';

    if (!in_array($type, ['HSUP', 'RETARD'], true)) {
        $erreur = 'Type d\'écart invalide.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $jour)) {
        $erreur = 'Date invalide.';
    } elseif (!dolipointage_mois_ouvert($jour)) {
        $erreur = dolipointage_motif_mois_ferme($jour);
    } else {
        $calc  = $moteur_w->getJourneeCalcul($fk_user, $jour);
        $deja  = $moteur_w->getJustification($fk_user, $jour, $type);

        // Le montant et le seuil sont recalculés ici, jamais lus du formulaire.
        // Pour le retard, le recalcul est la SEULE source possible : le drapeau
        // écrit à l'écriture du pointage ne porte aucun nombre de minutes.
        $justifiable = ($type === 'HSUP')
            ? !empty($calc['hsup_justifiable'])
            : !empty($calc['retard_justifiable']);

        $minutes = ($type === 'HSUP')
            ? (int) $calc['heures_sup']
            : (int) $calc['retard_minutes'];

        $seuil = ($type === 'HSUP')
            ? $moteur_w->seuilHsup($fk_user)
            : (int) $calc['retard_seuil'];

        // Un écart qui n'appelle pas de justification n'en reçoit pas : sans ce
        // test, un POST forgé créerait des lignes sur n'importe quel jour.
        if (!$justifiable && $deja === null) {
            $erreur = ($type === 'RETARD')
                ? 'Cette journée ne porte pas de retard à expliquer.'
                : 'Cette journée n\'appelle pas de justification.';
        } else {
            $res_j = $moteur_w->justifier(
                $fk_user,
                $jour,
                $type,
                $minutes,
                $seuil,
                $texte,
                'EMPLOYE',
                (int) $user->id
            );
            if ($res_j > 0) {
                setEventMessages('Votre explication a été enregistrée.', null, 'mesgs');
            } else {
                $erreur = $moteur_w->error;
            }
        }
    }

    if ($erreur !== '') {
        setEventMessages($erreur, null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF'] . '?month=' . $month . '&year=' . $year);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES
// ─────────────────────────────────────────────────────────────────────
$sql_ev = "SELECT e.type_pointage, e.section, e.pointage_dt,"
    . " e.is_anomaly, e.anomaly_type"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
    . " WHERE e.entity = " . (int) $conf->entity
    . " AND e.fk_user = " . $fk_user
    . " AND DATE(e.pointage_dt) BETWEEN '" . $db->escape($date_start) . "'"
    . "   AND '" . $db->escape($date_end) . "'"
    . " AND e.corrected = 0"
    . " AND e.deleted = 0"
    . " ORDER BY e.pointage_dt ASC";

$res_ev        = $db->query($sql_ev);
$events_by_day = [];
if ($res_ev) {
    while ($obj = $db->fetch_object($res_ev)) {
        $ymd = date('Y-m-d', $db->jdate($obj->pointage_dt));
        $events_by_day[$ymd][] = $obj;
    }
    $db->free($res_ev);
}

$moteur = new DolipointageEvent($db);
$recap  = $moteur->getRecapMensuel($fk_user, $month, $year, $events_by_day);

$total_min   = $recap['total_minutes'];
$total_theo  = $recap['total_theorique'];

// ── R-13 : la journée en cours n'est pas une journée manquée ───────────
//
// LE PRINCIPE EST DÉJÀ ÉCRIT DANS LA VUE SEMAINE, il manquait ici :
// « annoncer un déficit avant l'heure de sortie, c'est rendre un verdict sur
// une journée encore ouverte. Un excédent, lui, est déjà acquis. »
//
// Sans cette retenue, un salarié qui ouvre son espace à 10h lit le théorique
// entier de sa journée en cours porté au débit — six heures de déficit sur la
// journée qu'il est en train de faire.
//
// La retenue tombe dès que la journée est close : une journée travaillée et
// sortie compte normalement, y compris si elle est courte. Elle ne joue donc
// que sur le jour même, et seulement tant qu'il est ouvert.
$today_ymd  = dol_print_date(dol_now(), '%Y-%m-%d');
$jour_ouvert = isset($recap['days'][$today_ymd])
    && in_array($recap['days'][$today_ymd]['statut'], ['partiel', 'absent'], true);
if ($jour_ouvert) {
    $total_theo -= (int) $recap['days'][$today_ymd]['theorique'];
}

$solde       = $total_min - $total_theo;
$seuil       = $moteur->seuilHsup($fk_user);

// Le repli n'est pas un planning : le dire, sinon l'écran annonce un théorique
// « prévu » qui n'a jamais été convenu avec le salarié.
$sur_repli = false;
foreach ($recap['days'] as $j) {
    if ($j['source'] === 'repli') { $sur_repli = true; break; }
}

// Les justifications déjà saisies sur le mois, en une requête.
$justifs = $moteur->getJustificationsMois($fk_user, $month, $year);

// Écarts appelant une justification et n'en ayant pas encore.
//
// La clé est (jour, type) et non le jour seul : une même journée peut porter
// un retard ET un dépassement — arriver vingt minutes en retard et repartir
// cinquante minutes plus tard suffit. Indexer par jour ferait disparaître le
// second, c'est-à-dire cacher au salarié une partie de ce qu'on attend de lui.
// Le retard passe avant le dépassement, ici comme sur les marqueurs : il porte
// sur l'arrivée, donc sur le début de la journée. C'est aussi lui que la
// fenêtre ouvrira d'elle-même sur une journée qui porte les deux.
$a_justifier = [];
foreach ($recap['days'] as $ymd => $j) {
    if (!empty($j['retard_justifiable']) && empty($justifs[$ymd]['RETARD'])) {
        $a_justifier[$ymd . '|RETARD'] = ['ymd' => $ymd, 'type' => 'RETARD', 'jour' => $j];
    }
    if (!empty($j['hsup_justifiable']) && empty($justifs[$ymd]['HSUP'])) {
        $a_justifier[$ymd . '|HSUP'] = ['ymd' => $ymd, 'type' => 'HSUP', 'jour' => $j];
    }
}

// Le mois est-il encore ouvert à la saisie ? La règle porte sur la journée ;
// toutes celles d'un même mois donnent le même verdict, on l'évalue une fois.
$mois_ouvert = dolipointage_mois_ouvert($date_start);
$motif_ferme = dolipointage_motif_mois_ferme($date_start);

// L'obligation d'expliquer s'applique-t-elle à CE salarié ? Retour client du
// 28/08, point 4. Quand elle ne s'applique pas, la fenêtre s'ouvre toujours —
// il doit voir son écart, c'est le sens de cet écran — mais elle garde son
// bouton Fermer. On informe au lieu de retenir.
//
// La règle « NULL ou 1 → obligation active » vit dans la classe, une seule
// fois : cet écran ne fait que la consulter.
$obligation = $moteur->justificationObligatoire($user->id);

// Les fils, pour l'affichage. Peu de justifications par mois : une requête
// chacune reste raisonnable, et évite de charger tous les fils de l'année.
$fils = [];
foreach ($justifs as $ymd => $par_type) {
    foreach (['HSUP', 'RETARD'] as $type) {
        if (!empty($par_type[$type])) {
            $fils[$ymd . '|' . $type] = $moteur->getFil($par_type[$type]['rowid']);
        }
    }
}

$mois_fr = [1=>'Janvier',2=>'Février',3=>'Mars',4=>'Avril',5=>'Mai',6=>'Juin',
            7=>'Juillet',8=>'Août',9=>'Septembre',10=>'Octobre',11=>'Novembre',12=>'Décembre'];
$jours_fr = [1=>'Lun',2=>'Mar',3=>'Mer',4=>'Jeu',5=>'Ven',6=>'Sam',7=>'Dim'];

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Mon espace — DOLIPOINTAGE', '');

print load_fiche_titre('Mon espace — ' . dol_escape_htmltag($user->getFullName($langs)), '', 'dolipointage@dolipointage');

print <<<CSS
<style>
.me-bar{display:flex;align-items:center;gap:10px;margin-bottom:18px;flex-wrap:wrap}
.me-mois{font-size:15px;font-weight:600;color:var(--color-text-primary)}
.me-boxes{display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px}
.me-box{border:1px solid #e5e7eb;border-left-width:4px;border-radius:8px;padding:10px 16px;min-width:120px}
.me-box .v{font-size:19px;font-weight:700;line-height:1.2}
.me-box .l{font-size:11px;color:#6b7280;margin-top:2px}
.me-b-h{border-left-color:#1B3A6B}
.me-b-p{border-left-color:#2E6DA4}
.me-b-plus{border-left-color:#1E7A45;color:#1E7A45}
.me-b-moins{border-left-color:#c0392b;color:#c0392b}
.me-b-j{border-left-color:#b45309;color:#b45309}
.me-t{width:100%;border-collapse:collapse;border:1px solid #e5e7eb;border-radius:8px;overflow:hidden}
.me-t thead tr{background:#1B3A6B}
.me-t th{color:#fff;font-size:11px;font-weight:500;padding:8px 10px;text-align:center}
.me-t th:first-child{text-align:left}
.me-t td{padding:7px 10px;font-size:12px;text-align:center;border-top:1px solid #f0f0f0}
.me-t td:first-child{text-align:left;font-weight:600}
.me-prevu{font-size:10px;color:#888;line-height:1.35}
tr.me-repos td{background:#fafafa;color:#aaa}
tr.me-abs td{background:#fdf0f0}
tr.me-ret td{background:#fff8e6}
tr.me-fut td{background:#f8fbff;color:#7d9dc0}
  /* Journée du jour : repérée, et elle prime sur la couleur du statut. */
  /* Le fond couvre la ligne entiere ; le lisere ne va QUE sur la premiere
     cellule. Sur « td » il se posait sur les huit, et la ligne du jour
     apparaissait striee de barres verticales. */
  tr.me-today td{background:#f0f7ff !important}
  tr.me-today td:first-child{box-shadow:inset 3px 0 0 #1B3A6B}
tr.me-cg  td{background:#eef6ff}
.me-flag{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:9px;font-size:10px;
         background:#fff3d6;color:#92400e;border:1px solid #f0d9a8;font-weight:700}
/* Le repère du 5.0 dans la liste : gris, discret, après l'étiquette verte —
   il ne remplace pas « expliqué », qui reste vrai. Le titre porte le détail. */
.me-recalc{display:inline-block;margin-left:6px;padding:1px 7px;border-radius:9px;font-size:10px;
         background:#f1f1f1;color:#555;border:1px solid #d9d9d9;font-weight:700;cursor:help}
.me-note{font-size:12px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;
         border-radius:8px;padding:10px 14px;margin-bottom:16px}
.me-repli{font-size:12px;color:#6b7280;background:#f9fafb;border:1px solid #e5e7eb;
          border-radius:8px;padding:10px 14px;margin-bottom:16px}
.me-hp{font-size:12px;color:#7f1d1d;background:#fef2f2;border:1px solid #fecaca;
       border-left:4px solid #b91c1c;border-radius:8px;padding:10px 14px;margin-bottom:16px}
.me-hp b{color:#b91c1c}
.me-hp .n{color:#9b6a6a;margin-top:6px;font-size:11px}
</style>
CSS;

// ── Navigation de mois ────────────────────────────────────────────────
$prev_m = $month - 1; $prev_y = $year;  if ($prev_m < 1)  { $prev_m = 12; $prev_y--; }
$next_m = $month + 1; $next_y = $year;  if ($next_m > 12) { $next_m = 1;  $next_y++; }

print '<div class="me-bar">';
print '<a class="button small" href="?month=' . $prev_m . '&year=' . $prev_y . '">◀ Mois préc.</a>';
print '<span class="me-mois">' . $mois_fr[$month] . ' ' . $year . '</span>';
print '<a class="button small" href="?month=' . $next_m . '&year=' . $next_y . '">Mois suiv. ▶</a>';
print '<a class="button small" href="?">Mois en cours</a>';
print '</div>';

// ── Bandeau : ce qui reste à justifier ────────────────────────────────
if (!empty($a_justifier)) {
    // Le bandeau compte des ÉCARTS, pas des journées : une même journée peut en
    // porter deux. Annoncer « 1 journée » alors que deux explications sont
    // attendues laisserait le salarié croire qu'il a terminé après la première.
    $n_hsup   = 0;
    $n_retard = 0;
    foreach ($a_justifier as $x) {
        if ($x['type'] === 'RETARD') { $n_retard++; } else { $n_hsup++; }
    }
    $n = $n_hsup + $n_retard;

    $quoi = [];
    if ($n_retard > 0) {
        $quoi[] = '<b>' . $n_retard . ' retard' . ($n_retard > 1 ? 's' : '') . '</b>';
    }
    if ($n_hsup > 0) {
        $quoi[] = '<b>' . $n_hsup . ' dépassement' . ($n_hsup > 1 ? 's' : '')
            . ' de plus de ' . $seuil . ' minutes</b>';
    }

    print '<div class="me-note">Votre mois comporte ' . implode(' et ', $quoi)
        . ' sans explication. ';
    if ($mois_ouvert) {
        print ($n > 1 ? 'Ils sont signalés' : 'Il est signalé') . ' ci-dessous : '
            . 'indiquez la raison en cliquant sur le repère de la ligne.';
    } else {
        print dol_escape_htmltag($motif_ferme);
    }
    print '</div>';
}

// ── Bandeau : pas de planning saisi ───────────────────────────────────
if ($sur_repli) {
    print '<div class="me-repli"><b>Aucun planning n\'est saisi pour vous.</b> '
        . 'Les heures « prévues » ci-dessous sont une durée par défaut de '
        . dolipointage_format_duration(480) . ' par jour ouvré, et non un horaire convenu. '
        . 'Aucun retard ni aucun dépassement n\'est calculé tant que votre planning '
        . 'n\'est pas renseigné.</div>';
}

// ── Bandeau : vous avez pointé un jour qui n'était pas prévu ──────────
//
// Le salarié doit le savoir, et par lui-même : c'est peut-être LUI qui s'est
// trompé de jour. Le lui apprendre par son responsable, trois jours plus
// tard, coûte une explication qui n'aurait pas eu lieu d'être.
//
// MÊME FENÊTRE DE TRENTE JOURS QUE LE TABLEAU DE BORD, pour que les deux
// écrans ne se contredisent jamais sur ce qu'ils montrent.
//
// LA DERNIÈRE PHRASE N'EST PAS DE LA POLITESSE. Un bandeau rouge sur son
// propre espace fait craindre au salarié que la journée ne soit pas comptée.
// Elle l'est — c'est toute la décision du client : on accepte le pointage.
// Le taire ici ferait dire à l'écran le contraire de la règle.
$np_recentes = $moteur->journeesNonPrevuesRecentes([$fk_user], 30);
if (!empty($np_recentes)) {
    print '<div class="me-hp">';
    foreach ($np_recentes as $np) {
        $quand_np = ($np['date'] === $today_ymd)
            ? 'aujourd\'hui'
            : 'le ' . dol_print_date(strtotime($np['date']), 'day');

        print '<div><b>Vous avez pointé ' . dol_escape_htmltag($quand_np)
            . ', un jour ' . dol_escape_htmltag($np['complement']) . '.</b> '
            . 'Voyez votre responsable.</div>';
    }
    print '<div class="n">Vos heures sont comptées normalement. '
        . 'Ce signalement ne les modifie pas.</div>';
    print '</div>';
}

// ── Chiffres du mois ──────────────────────────────────────────────────
print '<div class="me-boxes">';
print '<div class="me-box me-b-h"><div class="v">' . dolipointage_format_duration($total_min) . '</div><div class="l">Heures réalisées</div></div>';
// LE CHIFFRE QUI DIFFÈRE LE DIT. Quand la journée en cours est retenue, ces
// deux boîtes ne montrent plus le même théorique que les Horaires appliqués
// et le récapitulatif, qui décrivent le mois entier. Un écart muet entre deux
// écrans serait pire que le déficit qu'on vient d'enlever : l'étiquette porte
// donc la raison, et le mot « hors » dit que le chiffre est volontairement
// partiel.
$suffixe_jour = $jour_ouvert ? '<br><span style="font-size:10px;opacity:.75">hors journée en cours</span>' : '';
print '<div class="me-box me-b-p"><div class="v">' . dolipointage_format_duration($total_theo) . '</div><div class="l">'
    . ($sur_repli ? 'Théorique par défaut' : 'Heures prévues') . $suffixe_jour . '</div></div>';
print '<div class="me-box ' . ($solde < 0 ? 'me-b-moins' : 'me-b-plus') . '"><div class="v">'
    . ($solde < 0 ? '−' : '+') . dolipointage_format_duration(abs($solde))
    . '</div><div class="l">Solde du mois' . $suffixe_jour . '</div></div>';
if ($recap['nb_conges'] > 0) {
    print '<div class="me-box me-b-p"><div class="v">' . $recap['nb_conges'] . '</div><div class="l">Jours de congé</div></div>';
}
if (!empty($a_justifier)) {
    print '<div class="me-box me-b-j"><div class="v">' . count($a_justifier) . '</div><div class="l">À justifier</div></div>';
}
print '</div>';

// ── Le mois, jour par jour ────────────────────────────────────────────
print '<div class="div-table-responsive">';
print '<table class="me-t">';
print '<thead><tr><th>Jour</th><th>Prévu</th><th>Entrée</th><th>Sortie</th><th>Entrée</th><th>Sortie</th><th>Total</th><th>Statut</th></tr></thead><tbody>';

foreach ($recap['days'] as $ymd => $j) {
    $ts   = strtotime($ymd);
    $repos = (!$j['planifie'] && $j['minutes'] == 0);

    $cls = 'me-pres';
    // Hors suivi en premier : la journée n'a plus ni planning ni théorique et
    // tomberait sinon dans « Repos », ce qui dirait « jour de repos » d'un
    // mardi de juin où le module ne mesurait rien.
    if ($j['statut'] === 'hors_suivi') { $cls = 'me-repos'; }
    elseif ($repos)                   { $cls = 'me-repos'; }
    elseif ($j['futur'])              { $cls = 'me-fut'; }
    elseif ($j['statut'] === 'conge') { $cls = 'me-cg'; }
    elseif ($j['statut'] === 'ferie_chome')     { $cls = 'me-ferie'; }
    elseif ($j['statut'] === 'ferie_travaille') { $cls = 'me-pres'; }
    elseif ($j['statut'] === 'solidarite')      { $cls = 'me-pres'; }
    elseif ($j['statut'] === 'absent'){ $cls = 'me-abs'; }
    elseif ($j['statut'] === 'retard'){ $cls = 'me-ret'; }

    $lib = '';
    if ($j['statut'] === 'hors_suivi') { $lib = 'Non suivi'; }
    elseif ($repos)                    { $lib = 'Repos'; }
    elseif ($j['futur'])               { $lib = 'À venir'; }
    elseif ($j['statut'] === 'conge')  { $lib = 'Congé'; }
    elseif ($j['statut'] === 'ferie_chome')     { $lib = 'Férié chômé'; }
    elseif ($j['statut'] === 'ferie_travaille') { $lib = 'Férié travaillé'; }
    elseif ($j['statut'] === 'solidarite')      { $lib = 'Journée de solidarité'; }
    elseif ($j['statut'] === 'absent') { $lib = 'Absent'; }
    elseif ($j['statut'] === 'retard') { $lib = '⚠ Retard'; }
    elseif ($j['statut'] === 'present'){ $lib = '✓ Présent'; }
    // Même mot que les deux écrans « Horaires appliqués » : une journée non
    // close LE JOUR MÊME n'est pas incomplète, elle n'est pas finie.
    elseif ($j['statut'] === 'partiel'){ $lib = ($ymd === $today_ymd) ? 'En cours…' : '~ Incomplet'; }

    $vide = $repos || $j['futur'];

    // Le moteur renvoie des HORODATAGES sous les clés IN / OUT, pas des chaînes
    // déjà formatées : c'est à l'écran de choisir sa présentation.
    $reel = [];
    foreach ($j['paires'] as $p) {
        $reel[] = [
            'in'  => !empty($p['IN'])  ? date('H:i', $p['IN'])  : '',
            'out' => !empty($p['OUT']) ? date('H:i', $p['OUT']) : '',
        ];
    }
    $c1 = isset($reel[0]) ? $reel[0] : ['in' => '', 'out' => ''];
    $c2 = isset($reel[1]) ? $reel[1] : ['in' => '', 'out' => ''];

    $prevu = [];
    foreach ($j['creneaux'] as $c) { $prevu[] = $c['debut'] . '-' . $c['fin']; }

    // La journée du jour se repère, comme sur les Horaires appliqués.
    print '<tr class="' . $cls . ($ymd === $today_ymd ? ' me-today' : '') . '">';
    print '<td>' . $jours_fr[(int) date('N', $ts)] . ' ' . date('d', $ts);
    // Espace insécable : sans elle le marqueur colle au quantième, la marge CSS
    // ne suffisant pas toujours selon le thème. Même correctif que pour le
    // marqueur « horaires par planning » de Paramètres employés.
    //
    // Deux marqueurs possibles sur la même ligne, un par type. Le retard vient
    // en premier : il porte sur l'arrivée, donc sur le début de la journée.
    $marqueurs = [
        'RETARD' => ['lib' => 'retard',      'justifiable' => !empty($j['retard_justifiable'])],
        'HSUP'   => ['lib' => 'dépassement', 'justifiable' => !empty($j['hsup_justifiable'])],
    ];

    foreach ($marqueurs as $type => $m) {
        $ja  = isset($justifs[$ymd][$type]) ? $justifs[$ymd][$type] : null;
        $cle = $ymd . '|' . $type;

        if ($ja !== null) {
            print '&nbsp;<a href="#" class="me-flag me-ok" onclick="meFil(\'' . $cle . '\'); return false;">'
                . dol_escape_htmltag($m['lib']) . ' expliqué'
                . ($ja['nb_msg'] > 1 ? ' (' . (int) $ja['nb_msg'] . ')' : '') . '</a>';

            // LE REPÈRE DU 5.0, DANS LA LISTE ET PLUS SEULEMENT DANS LA
            // FENÊTRE — 4.37.h.
            //
            // Il n'existait que dans la fenêtre qui s'ouvre au clic. Le
            // salarié qui parcourait son mois voyait « Dépassement expliqué »
            // sans rien qui signale que l'explication ne correspond plus, et
            // il aurait dû ouvrir chaque journée pour le savoir. L'écran du
            // responsable, lui, portait l'étiquette dans son tableau depuis
            // le début : c'est cette asymétrie qui est corrigée.
            //
            // Aucune donnée nouvelle : $ja porte l'écart figé, $j la journée
            // recalculée. La comparaison était déjà dans cette portée.
            //
            // Le texte reste celui de la fenêtre — deux nombres, aucune
            // cause : un horaire corrigé, un pointage corrigé, un congé
            // ajouté sont trois causes possibles et rien ici ne permet de
            // trancher.
            $ea = ($type === 'HSUP') ? (int) $j['heures_sup'] : (int) $j['retard_minutes'];
            if ($ea !== (int) $ja['minutes']) {
                $t_rep = 'Cette explication porte sur un écart de '
                    . dolipointage_format_duration((int) $ja['minutes']) . '. Recalculé'
                    . ' aujourd\'hui, ' . ($ea === 0
                        ? 'cet écart est nul.'
                        : 'il est de ' . dolipointage_format_duration($ea) . '.')
                    . ' Votre explication reste attachée à cette journée ; elle ne décrit'
                    . ' plus la situation actuelle.';
                print '&nbsp;<span class="me-recalc" title="' . dol_escape_htmltag($t_rep) . '">'
                    . ($ea === 0 ? 'l\'écart a disparu' : 'écart recalculé') . '</span>';
            }
        } elseif ($m['justifiable']) {
            if ($mois_ouvert) {
                print '&nbsp;<a href="#" class="me-flag" onclick="meFil(\'' . $cle . '\'); return false;">'
                    . dol_escape_htmltag($m['lib']) . ' à expliquer</a>';
            } else {
                // Bouton inerte plutôt qu'absent : sans lui, le salarié ne saurait
                // pas s'il s'agit d'un défaut ou d'une règle.
                print '&nbsp;<span class="me-flag me-off" title="' . dol_escape_htmltag($motif_ferme) . '">'
                    . dol_escape_htmltag($m['lib']) . ' — mois clos</span>';
            }
        }
    }
    print '</td>';

    print '<td><span class="me-prevu">' . implode('<br>', array_map('dol_escape_htmltag', $prevu));
    if ($j['scenario'] === 'DEGRADE' && $j['planifie']) {
        print '<br><span style="color:#b45309;font-weight:700">cond. anormales</span>';
    }
    print '</span></td>';

    print '<td>' . ($c1['in']  ?: ($vide ? '' : '—')) . '</td>';
    print '<td>' . ($c1['out'] ?: ($vide ? '' : '—')) . '</td>';
    print '<td>' . ($c2['in']  ?: '') . '</td>';
    print '<td>' . ($c2['out'] ?: '') . '</td>';

    print '<td>';
    if ($j['minutes'] > 0) {
        print '<b>' . dolipointage_format_duration($j['minutes']) . '</b>';
        if ($j['ecart_jour'] != 0) {
            $col = $j['ecart_jour'] > 0 ? '#1565a8' : '#9a3412';
            print '<br><small style="color:' . $col . '">'
                . ($j['ecart_jour'] > 0 ? '+' : '−')
                . dolipointage_format_duration(abs($j['ecart_jour'])) . '</small>';
        }
    } else {
        print $vide ? '' : '—';
    }
    print '</td>';

    print '<td>' . $lib . '</td>';
    print '</tr>';
}

print '</tbody></table>';
print '</div>';

print '<br><div class="opacitymedium" style="font-size:11px">'
    . 'Ces chiffres sont ceux de votre récapitulatif mensuel. '
    . 'Une erreur ? Signalez-la à votre responsable, qui peut corriger un pointage.'
    . '</div>';

// ─────────────────────────────────────────────────────────────────────
// FENÊTRE D'EXPLICATION
//
// Une seule fenêtre, alimentée par un jeu de données préparé côté serveur.
// Le fil est écrit ici plutôt que chargé en Ajax : il y a au plus quelques
// justifications par mois, et une page qui se suffit à elle-même est plus
// simple à vérifier qu'un aller-retour de plus.
// ─────────────────────────────────────────────────────────────────────
// Une entrée par (jour, type). Deux fils séparés sur une journée mixte : un
// salarié qui explique son retard n'explique pas son dépassement, et mêler les
// deux rendrait le fil illisible le jour où il faudrait s'y référer.
$libelles = [
    'RETARD' => [
        'quoi'  => 'Retard constaté',
        'quand' => 'à votre arrivée',
    ],
    'HSUP' => [
        'quoi'  => 'Dépassement constaté',
        'quand' => 'sur la journée',
    ],
];

// Combien d'écarts restent à expliquer, à cet instant.
//
// Le client a signalé un « bug : la fenêtre reste en permanence même si une
// raison est saisie ». Le mécanisme était juste — la fenêtre enchaîne sur
// l'écart suivant — mais la seconde ressemble tellement à la première qu'on
// croit que la première n'a rien fait.
//
// UN RESTE, ET NON UN « 1 SUR 2 ». La demande écrivait « écart 1 sur 2 » puis
// « écart 2 sur 2 ». Ce libellé suppose de mémoriser le total du début à
// travers l'enregistrement et son rechargement — donc d'inventer un état de
// session, qui mentirait à la première actualisation de la page.
//
// Le décompte de ce qui reste dit la même chose et reste vrai à chaque
// instant : « 2 écarts à expliquer », puis « 1 écart à expliquer ». C'est le
// changement du chiffre qui manquait, pas sa forme.
$nb_a_justifier = count($a_justifier);

$jeu = [];
foreach ($recap['days'] as $ymd => $j) {
    foreach (['RETARD', 'HSUP'] as $type) {
        $ja = isset($justifs[$ymd][$type]) ? $justifs[$ymd][$type] : null;

        $justifiable = ($type === 'HSUP')
            ? !empty($j['hsup_justifiable'])
            : !empty($j['retard_justifiable']);

        if ($ja === null && !$justifiable) { continue; }

        $cle        = $ymd . '|' . $type;
        $lignes_fil = '';
        if ($ja !== null && !empty($fils[$cle])) {
            foreach ($fils[$cle] as $m) {
                $qui = ($m['origine'] === 'EMPLOYE') ? 'Vous' : dol_escape_htmltag($m['auteur']) . ' — responsable';
                $lignes_fil .= '<div class="me-msg">'
                    . '<div class="me-msg-h">' . $qui . ' · '
                    . dol_print_date($db->jdate($m['date_creation']), 'dayhour')
                    . ($m['retouche'] ? ' <span style="color:#c0392b" title="Cette entrée a été modifiée en base après sa création">· modifiée</span>' : '')
                    . '</div>'
                    . '<div>' . nl2br(dol_escape_htmltag($m['texte'])) . '</div>'
                    . '</div>';
            }
        }

        // Le montant affiché est celui figé s'il existe, sinon celui du moment.
        $ecart_actuel = ($type === 'HSUP') ? (int) $j['heures_sup'] : (int) $j['retard_minutes'];
        $minutes = ($ja !== null) ? (int) $ja['minutes'] : $ecart_actuel;

        $jeu[$cle] = [
            'titre'   => $jours_fr[(int) date('N', strtotime($ymd))] . ' ' . date('d/m/Y', strtotime($ymd)),
            'quoi'    => $libelles[$type]['quoi'],
            'quand'   => $libelles[$type]['quand'],
            'ecart'   => dolipointage_format_duration($minutes),
            'fige'    => ($ja !== null),
            // LE REPERE DU 5.0, cote salarie.
            //
            // L'explication porte sur l'ecart tel qu'il etait quand elle a ete
            // ecrite. Si l'horaire de la journee change ensuite, elle decrit un
            // ecart qui n'est plus celui d'aujourd'hui — parfois plus d'ecart
            // du tout. On ne l'efface pas, on l'etiquette.
            //
            // Le texte ne dit QUE les deux nombres : un horaire corrige, un
            // pointage corrige, un conge ajoute sont trois causes possibles, et
            // rien ici ne permet de trancher. Nommer une cause serait affirmer
            // plus qu'on ne sait.
            'recalc'  => (($ja !== null) && $ecart_actuel !== (int) $ja['minutes'])
                ? ($ecart_actuel === 0
                    ? 'Recalculé aujourd\'hui, cet écart est nul.'
                    : 'Recalculé aujourd\'hui, cet écart est de '
                        . dolipointage_format_duration($ecart_actuel) . '.')
                : '',
            // Trois états, et un seul est bloquant.
            //
            //   bloquante   — écart non expliqué sur un mois ouvert : le bouton
            //                 Fermer disparaît. Le salarié PEUT répondre, on lui
            //                 demande de le faire. Demande du client du 26/08.
            //   consultation— écart déjà expliqué : il relit, il complète, il
            //                 s'en va.
            //   lecture seule— mois clos : il ne peut PAS écrire. Une fenêtre
            //                 sans issue serait alors un piège et non une
            //                 contrainte — il a le droit de consulter juillet.
            //
            // Et une quatrième condition depuis le 28/08 : l'obligation peut
            // avoir été levée pour cet employé. La fenêtre s'ouvre alors comme
            // avant, avec son bouton Fermer — c'est un rappel, plus une
            // demande.
            'bloquant' => ($mois_ouvert && $ja === null && $obligation) ? 1 : 0,
            // Le reste ne vaut que pour un écart encore à expliquer : sur une
            // consultation, annoncer un décompte n'aurait aucun sens.
            'reste' => $nb_a_justifier,
            'type'    => $type,
            'jour'    => $ymd,
            'fil'     => $lignes_fil,
            'ouvert'  => $mois_ouvert ? 1 : 0,
        ];
    }
}

print <<<CSS2
<style>
.me-flag.me-ok{background:#e8f5ee;color:#1E7A45;border-color:#bfe3cd;text-decoration:none}
.me-flag.me-off{background:#f3f4f6;color:#9ca3af;border-color:#e5e7eb;cursor:not-allowed}
a.me-flag{text-decoration:none}
#me-modal{display:none;position:fixed;inset:0;background:rgba(0,0,0,.45);z-index:9999;
          align-items:center;justify-content:center}
#me-modal .bx{background:#fff;border-radius:10px;padding:22px 26px;max-width:560px;width:92%;
              max-height:82vh;overflow:auto;box-shadow:0 8px 30px rgba(0,0,0,.25)}
#me-modal h3{margin:0 0 4px;font-size:16px;color:#1B3A6B}
.me-ec{font-size:13px;color:#92400e;background:#fffbeb;border:1px solid #fde68a;
       border-radius:6px;padding:7px 11px;margin:10px 0 14px}
.me-msg{border-left:3px solid #d7dee8;padding:6px 0 6px 10px;margin-bottom:10px}
.me-msg-h{font-size:11px;color:#6b7280;margin-bottom:2px}
#me-modal textarea{width:100%;min-height:90px;font-family:inherit;font-size:13px;padding:8px}
</style>
CSS2;

print '<div id="me-modal"><div class="bx">';
print '<div id="me-rang" style="font-size:11px;font-weight:700;color:#92400e;'
    . 'background:#fffbeb;border:1px solid #fde68a;border-radius:9px;'
    . 'padding:2px 9px;display:none;margin-bottom:6px"></div>';
print '<h3 id="me-titre"></h3>';
print '<div class="me-ec" id="me-ecart"></div>';
print '<div id="me-fil"></div>';
print '<form method="POST" action="' . $_SERVER['PHP_SELF'] . '" id="me-form">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="justifier">';
print '<input type="hidden" name="month" value="' . $month . '">';
print '<input type="hidden" name="year"  value="' . $year . '">';
print '<input type="hidden" name="jour"  id="me-jour" value="">';
// Le type accompagne le jour : c'est lui qui distingue les deux fils d'une même
// journée. Il est revalidé côté serveur, comme tout le reste.
print '<input type="hidden" name="type"  id="me-type" value="">';
print '<div id="me-saisie">';
print '<label style="font-size:12px;font-weight:600" for="me-texte">Votre explication</label>';
// Cette phrase n'est pas décorative. La fenêtre bloquante s'ouvre aussi quand
// l'écart vient d'un DÉFAUT — une sortie non enregistrée, un badge qui n'a pas
// pris. Sans elle, le salarié bloqué par notre erreur n'a d'autre issue que
// d'inventer un motif, qui entrera dans une pièce qui accompagne la paie.
// Avec elle, « la sortie n'a pas été enregistrée » devient une réponse
// légitime, qui le débloque et que son responsable peut traiter.
print '<div id="me-aide" style="font-size:11px;color:#6b7280;margin-bottom:5px">'
    . 'Une erreur ? Un pointage manquant ? Écrivez-le ici : votre responsable le'
    . ' verra et pourra corriger.</div>';
print '<textarea name="texte" id="me-texte" maxlength="500" placeholder="Ex. : intervention urgente sur un véhicule client"></textarea>';
print '</div>';
print '<div style="margin-top:14px;text-align:right">';
print '<button type="button" class="button button-cancel" id="me-fermer" onclick="meClose()">Fermer</button> ';
print '<button type="submit" class="button button-save" id="me-envoi">Enregistrer</button>';
print '</div>';
print '</form>';
print '</div></div>';

$jeu_json = json_encode($jeu, JSON_UNESCAPED_UNICODE);

print <<<JS
<script>
var meData = {$jeu_json};

function meFil(cle) {
    var d = meData[cle];
    if (!d) { return; }
    // Le salarié voit le chiffre DESCENDRE quand il enregistre : 2, puis 1.
    // C'est ce mouvement qui prouve que son enregistrement a porté, et c'est
    // lui qui manquait — deux fenêtres identiques donnaient l'impression que
    // la première n'avait rien fait.
    var rangEl = document.getElementById('me-rang');
    if (d.bloquant && d.reste > 0) {
        rangEl.textContent = (d.reste > 1)
            ? d.reste + ' écarts à expliquer'
            : 'Dernier écart à expliquer';
        rangEl.style.display = 'inline-block';
    } else {
        rangEl.style.display = 'none';
    }
    document.getElementById('me-titre').textContent = d.titre;
    document.getElementById('me-ecart').innerHTML =
        d.quoi + ' ' + d.quand + ' : <b>' + d.ecart + '</b>'
        + (d.fige ? ' — figé au moment de votre explication.' : '.')
        + (d.recalc ? '<div style="margin-top:6px;font-size:12px;color:#666">'
             + d.recalc + ' Votre explication reste attachée à cette journée ;'
             + ' elle ne décrit plus la situation actuelle.</div>' : '');
    document.getElementById('me-fil').innerHTML = d.fil || '';
    document.getElementById('me-jour').value = d.jour;
    document.getElementById('me-type').value = d.type;
    document.getElementById('me-texte').value = '';
    // Mois clos : on montre le fil, on ne propose pas d'écrire.
    document.getElementById('me-saisie').style.display = d.ouvert ? '' : 'none';
    document.getElementById('me-envoi').style.display  = d.ouvert ? '' : 'none';
    // Le bouton Fermer ne disparaît QUE sur un écart non expliqué d'un mois
    // ouvert. Sur un mois clos, ou sur une explication déjà écrite, la fenêtre
    // est une consultation : la fermer doit rester possible.
    meBloque = !!d.bloquant;
    document.getElementById('me-fermer').style.display = meBloque ? 'none' : '';
    document.getElementById('me-modal').style.display  = 'flex';
    if (d.ouvert) { setTimeout(function(){ document.getElementById('me-texte').focus(); }, 80); }
}

// Vrai tant que la fenêtre affichée réclame une explication. Sert de garde à
// meClose : le bouton est masqué, mais un appel resterait possible depuis la
// console. Masquer sans refuser, ce serait tenir la porte fermée à la main.
var meBloque = false;

function meClose() {
    if (meBloque) { return; }
    document.getElementById('me-modal').style.display = 'none';
}

// Échap ne ferme pas non plus. Le navigateur ne le fait pas de lui-même sur
// cette fenêtre — elle n'est pas un <dialog> — mais l'écrire évite qu'un
// changement de balisage rouvre la sortie sans qu'on s'en aperçoive.
// Et quand elle NE bloque PAS, Échap la ferme — comme le bouton.
//
// Tant que la fenêtre était toujours bloquante, le fait qu'Échap ne fasse rien
// ne se voyait pas : c'était le comportement voulu. Depuis que l'obligation
// peut être levée, une fenêtre fermable qui ignore Échap laisse le salarié
// appuyer sans comprendre pourquoi rien ne se passe.
document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') { return; }
    if (meBloque) { e.preventDefault(); e.stopPropagation(); }
    else { meClose(); }
});

document.getElementById('me-form').addEventListener('submit', function (e) {
    if (!document.getElementById('me-texte').value.trim()) {
        e.preventDefault();
        // « L'explication est obligatoire » aurait cessé d'être vrai le jour
        // où l'obligation est levée pour cet employé. Ce qui reste vrai dans
        // les deux cas : on n'enregistre pas une explication vide.
        alert("Écrivez votre explication avant d'enregistrer.");
    }
});

// La fenêtre s'ouvre d'elle-même sur la première journée non expliquée : c'est
// le déclenchement retenu le 20/08, à l'ouverture de l'espace et non à la
// connexion — un trigger USER_LOGIN se serait exécuté pour tous les
// utilisateurs de l'instance, à chaque connexion.
JS;

// Clé (jour, type), et non le jour seul : sur une journée mixte, la fenêtre
// s'ouvre sur le retard, et le dépassement reste signalé par son marqueur.
$premier = '';
foreach ($a_justifier as $cle => $x) { $premier = $cle; break; }
if ($premier !== '' && $mois_ouvert) {
    // Appel direct, sans écouteur 'load'. Ce script est écrit APRÈS le balisage
    // de la fenêtre : tout ce dont meFil a besoin est déjà dans le document.
    // Un écouteur 'load' ne se déclenchait pas — l'événement avait déjà eu lieu
    // au moment où il s'enregistrait, et la fenêtre ne s'ouvrait jamais.
    // Le saut de ligne d'ouverture n'est pas décoratif : PHP retire le retour
    // chariot qui précède le marqueur de fin d'un heredoc, et l'appel se collait
    // donc à la fin de la ligne de commentaire précédente — il était commenté,
    // et ne s'exécutait pas.
    print PHP_EOL . "meFil('" . $premier . "');" . PHP_EOL;
}
print "</script>";

llxFooter();
$db->close();
