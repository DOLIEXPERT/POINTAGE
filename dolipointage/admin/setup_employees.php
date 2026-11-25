<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Page de configuration des paramètres individuels par employé
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/dolipointage/lib/dolipointage.lib.php');
$langs->loadLangs(['dolipointage@dolipointage', 'admin']);

if (!$user->hasRight('dolipointage', 'parametrer_employes')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled)) { accessforbidden('Module DOLIPOINTAGE non activé'); }

$action = GETPOST('action', 'aZ09');

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT POST — sauvegarde des paramètres par employé
// ─────────────────────────────────────────────────────────────────────
if ($action === 'update_employees' && $user->hasRight('dolipointage', 'parametrer_employes')) {
    $error    = 0;
    $nb_saved = 0;

    // On reçoit des tableaux indexés par fk_user
    $user_ids          = GETPOST('user_ids',            'array:int');
    $heures_matin      = GETPOST('heure_entree_matin',  'array');
    $heures_aprem      = GETPOST('heure_entree_aprem',  'array');
    $seuils_matin      = GETPOST('seuil_retard_matin',  'array:int');
    $seuils_aprem      = GETPOST('seuil_retard_aprem',  'array:int');
    $durees            = GETPOST('duree_journee',        'array:int');
    // ⚠ LU EN 'array' ET NON 'array:int', ET C'EST TOUT LE POINT.
    //
    // 'array:int' transforme la case vide en 0 — or NULL veut dire « suivre le
    // seuil général » et 0 veut dire « aucune tolérance ». Les convertir l'un
    // en l'autre donnerait à chaque employé une tolérance nulle au premier
    // enregistrement de cet écran, sans que personne l'ait demandé : c'est
    // exactement le mécanisme du 4.24, où quatre employés sont passés de 15 à
    // 10 minutes parce qu'un écran écrivait ce qu'il croyait afficher.
    $seuils_hsup       = GETPOST('seuil_hsup',           'array');
    $alertes           = GETPOST('alerte_retard',        'array:int');
    $obligations       = GETPOST('justification_obligatoire', 'array:int');

    foreach ($user_ids as $uid) {
        $uid = (int) $uid;
        if ($uid <= 0) continue;

        // Récupération et validation des valeurs pour cet employé
        $heure_matin = isset($heures_matin[$uid]) ? $heures_matin[$uid] : '08:00';
        $heure_aprem = isset($heures_aprem[$uid]) ? $heures_aprem[$uid] : '13:30';
        // Même repli qu'à l'affichage : le seuil global, et non 10 en dur. Ce
        // cas ne se produit que si le champ manque du formulaire, mais les deux
        // valeurs doivent venir de la même source — sinon elles divergeront le
        // jour où l'une des deux sera corrigée seule.
        $seuil_global = getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10);
        $seuil_matin = isset($seuils_matin[$uid]) ? (int)$seuils_matin[$uid] : $seuil_global;
        $seuil_aprem = isset($seuils_aprem[$uid]) ? (int)$seuils_aprem[$uid] : $seuil_global;
        $duree       = isset($durees[$uid])        ? (int)$durees[$uid]       : 480;
        $alerte      = isset($alertes[$uid])       ? 1 : 0;
        // Cet écran écrit une valeur EXPLICITE pour chaque employé affiché,
        // exactement comme il le fait déjà pour alerte_retard : ce qui est à
        // l'écran est ce qui part en base. Le NULL disparaît donc au premier
        // enregistrement — sans changer aucun comportement, la case cochée
        // valant 1 et NULL valant déjà « obligation active ».
        // Ce que le NULL protégeait, c'était la MIGRATION : elle ne s'est pas
        // prononcée à la place du client. Un enregistrement de cet écran, si.
        $oblig       = isset($obligations[$uid])   ? 1 : 0;

        // Validation format heure HH:MM
        if (!preg_match('/^\d{2}:\d{2}$/', $heure_matin)) $heure_matin = '08:00';
        if (!preg_match('/^\d{2}:\d{2}$/', $heure_aprem)) $heure_aprem = '13:30';
        $seuil_matin = max(0, min(60, $seuil_matin));
        $seuil_aprem = max(0, min(60, $seuil_aprem));
        $duree       = max(60, min(720, $duree));

        // Le seuil d'heures supplémentaires : vide → NULL, sinon la valeur
        // bornée. Le SQL est préparé ici plutôt qu'en ligne, pour que les deux
        // requêtes ci-dessous écrivent la même chose sans se répéter.
        $hsup_brut = isset($seuils_hsup[$uid]) ? trim((string) $seuils_hsup[$uid]) : '';
        $hsup_sql  = ($hsup_brut === '')
            ? 'NULL'
            : (string) max(0, min(240, (int) $hsup_brut));

        // Format HH:MM:SS pour le champ TIME en base
        $heure_matin_sql = $heure_matin . ':00';
        $heure_aprem_sql = $heure_aprem . ':00';

        // UPSERT : INSERT ou UPDATE si existe déjà
        $sql_check = "SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_user_config"
            . " WHERE fk_user = " . $uid
            . " AND entity = " . (int)$conf->entity;
        $res_check = $db->query($sql_check);
        $exists    = ($res_check && $db->num_rows($res_check) > 0);
        if ($res_check) $db->free($res_check);

        if ($exists) {
            $sql = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_user_config SET"
                . " heure_entree_matin = '" . $db->escape($heure_matin_sql) . "',"
                . " heure_entree_aprem = '" . $db->escape($heure_aprem_sql) . "',"
                . " seuil_retard_matin = " . $seuil_matin . ","
                . " seuil_retard_aprem = " . $seuil_aprem . ","
                . " seuil_hsup = "         . $hsup_sql . ","
                . " duree_journee = "      . $duree . ","
                . " alerte_retard = "      . $alerte . ","
                . " justification_obligatoire = " . $oblig
                . " WHERE fk_user = " . $uid
                . " AND entity = " . (int)$conf->entity;
        } else {
            $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_user_config"
                . " (entity, fk_user, heure_entree_matin, heure_entree_aprem,"
                . "  seuil_retard_matin, seuil_retard_aprem, seuil_hsup,"
                . "  duree_journee, alerte_retard,"
                . "  justification_obligatoire, date_creation)"
                . " VALUES ("
                . (int)$conf->entity . ","
                . $uid . ","
                . "'" . $db->escape($heure_matin_sql) . "',"
                . "'" . $db->escape($heure_aprem_sql) . "',"
                . $seuil_matin . ","
                . $seuil_aprem . ","
                . $hsup_sql . ","
                . $duree . ","
                . $alerte . ","
                . $oblig . ","
                . "'" . $db->idate(dol_now()) . "')";
        }

        if ($db->query($sql)) {
            $nb_saved++;
        } else {
            $error++;
            setEventMessages('Erreur sauvegarde employé #' . $uid . ' : ' . $db->lasterror(), null, 'errors');
        }
    }

    if (!$error) {
        setEventMessages($nb_saved . ' employé(s) mis à jour avec succès.', null, 'mesgs');
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// DONNÉES — liste des employés + leur config actuelle
// ─────────────────────────────────────────────────────────────────────
$sql_emp = "SELECT u.rowid, u.firstname, u.lastname, u.login,"
    . " c.heure_entree_matin, c.heure_entree_aprem,"
    . " c.seuil_retard_matin, c.seuil_retard_aprem,"
    // 4.37.a — la surcharge individuelle du seuil d'heures supplémentaires.
    // La colonne existait, le moteur l'appliquait, et AUCUN écran ne la
    // montrait : elle n'était réglable qu'en base.
    . " c.seuil_hsup,"
    . " c.duree_journee, c.alerte_retard, c.justification_obligatoire"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
    . " WHERE u.statut = 1"
    . " AND u.entity IN (0, " . (int)$conf->entity . ")"
    . " AND u.employee = 1"
    // Même périmètre que les autres écrans : un compte sorti du pointage ne
    // doit pas réapparaître ici. C'était le seul écran qui les affichait encore.
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$res_emp  = $db->query($sql_emp);
$employees = [];
if ($res_emp) {
    while ($obj = $db->fetch_object($res_emp)) {
        $employees[] = $obj;
    }
    $db->free($res_emp);
}

// Mode journée global (pour afficher ou masquer la colonne "Heure après-midi")
$mode_journee = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);

// Qui dispose d'un planning hebdomadaire ? Pour ceux-là, l'heure d'arrivée et
// la durée théorique ci-dessous ne pilotent plus rien : c'est le planning qui
// gouverne. On le dit à l'écran plutôt que de laisser croire le contraire.
$synthese      = dolipointage_planning_synthese($db);
$nb_planifies  = 0;
foreach ($employees as $emp) {
    if (!empty($synthese[(int) $emp->rowid]['NORMAL'])) {
        $nb_planifies++;
    }
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Paramètres employés — DOLIPOINTAGE', '');

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">'
    . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre('DOLIPOINTAGE — Paramètres employés', $linkback, 'dolipointage@dolipointage');

$head = dolipointage_admin_prepare_head();
print dol_get_fiche_head($head, 'employees', 'Paramètres individuels par employé', -1, 'dolipointage@dolipointage');
print dol_get_fiche_end();

if (empty($employees)) {
    print info_admin('Aucun employé trouvé. Vérifiez que vos utilisateurs ont le statut "Employé" dans leur fiche utilisateur.', 0, 0, 'warning');
    llxFooter(); $db->close(); exit;
}

// Portée réelle de cet écran depuis la mise en service des plannings, et
// depuis que le retard ne se calcule plus que sur un créneau de planning.
$msg_portee = '<b>Les retards ne se calculent que sur un planning.</b> '
    . 'L\'heure attendue vient du créneau du jour, saisi dans l\'onglet '
    . '<a href="planning.php">Plannings prévisionnels</a>. '
    . 'Un employé sans planning ne peut plus être déclaré en retard : on ne '
    . 'juge pas une arrivée contre un horaire qui n\'a pas été convenu.';
if ($nb_planifies > 0) {
    $msg_portee .= '<br><span class="opacitymedium">' . $nb_planifies . ' employé'
        . ($nb_planifies > 1 ? 's ont' : ' a') . ' un planning : '
        . ($nb_planifies > 1 ? 'leurs lignes sont signalées' : 'sa ligne est signalée')
        . ' ci-dessous.</span>';
} else {
    $msg_portee .= '<br><span class="opacitymedium">Aucun planning n\'est saisi à ce jour : '
        . 'aucun retard ne peut donc être détecté.</span>';
}
// Dire ce qui reste piloté ici évite de laisser croire que l'écran ne sert
// plus à rien — trois de ses cinq colonnes gouvernent encore un calcul.
$msg_portee .= '<br><span class="opacitymedium">Restent pilotées ici : la '
    . '<b>tolérance de retard</b> et les <b>alertes</b>, pour les employés '
    . 'ayant un planning ; la <b>durée journée théorique</b>, qui sert d\'horaire '
    . 'de référence aux employés sans planning ; et l\'<b>heure d\'arrivée '
    . 'après-midi</b>, qui leur sert de bascule entre matin et après-midi à la '
    . 'pointeuse.</span>';
print info_admin($msg_portee, 0, 0, 'warning');

// Info mode journée
$mode_label = ($mode_journee == 2) ? '2 sections (Matin + Après-midi)' : '1 section (Journée entière)';
print info_admin('Mode journée actuel : <b>' . $mode_label . '</b>. '
    . 'Modifiable dans l\'onglet <a href="setup.php">Paramètres généraux</a>. '
    . ($mode_journee == 1 ? 'La colonne "Heure après-midi" est masquée car non applicable.' : ''), 0, 0, 'info');
print '<br>';

// Griser les champs devenus inopérants sans les désactiver : un champ désactivé
// ne serait pas transmis au POST, et la sauvegarde le remettrait à sa valeur
// par défaut. On les laisse fonctionnels, seulement estompés.
print '<style>';
print 'tr.dp-planifie td.dp-inop input{opacity:.45}';
print 'tr.dp-planifie td.dp-inop{background:#fbfbfb}';
print 'span.dp-mark{display:inline-block;margin-left:7px;padding:1px 6px;border-radius:9px;';
print 'font-size:.75em;background:#eef4fb;color:#31708f;border:1px solid #c9dcee;vertical-align:middle}';
print '</style>';

print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update_employees">';

print '<div class="div-table-responsive">';
print '<table class="noborder centpercent">';

// En-têtes
print '<tr class="liste_titre">';
print '<td style="min-width:160px">Employé</td>';
print '<td class="center" style="min-width:110px">Heure arrivée<br><small>Matin</small></td>';
if ($mode_journee == 2) {
    print '<td class="center" style="min-width:110px">Heure arrivée<br><small>Après-midi</small></td>';
}
print '<td class="center" style="min-width:90px">Tolérance<br><small>retard matin</small></td>';
if ($mode_journee == 2) {
    print '<td class="center" style="min-width:90px">Tolérance<br><small>retard aprem</small></td>';
}
print '<td class="center" style="min-width:110px">Heures sup.<br><small>seuil individuel</small></td>';
print '<td class="center" style="min-width:100px">Durée journée<br><small>théorique</small></td>';
print '<td class="center" style="min-width:80px">Alertes<br><small>retard</small></td>';
// Retour client du 28/08, point 4. Décochée, la fenêtre de l'espace employé
// s'ouvre toujours mais garde son bouton Fermer.
print '<td class="center" style="min-width:110px"'
    . ' title="Décochée : la fenêtre s\'ouvre toujours sur l\'écart, mais le salarié peut la fermer sans répondre.">'
    . 'Justification<br><small>obligatoire</small></td>';
print '</tr>';

foreach ($employees as $i => $emp) {
    $uid  = (int) $emp->rowid;
    $nom  = trim($emp->firstname . ' ' . $emp->lastname) ?: $emp->login;

    // Valeurs par défaut si pas de config individuelle
    $h_matin = $emp->heure_entree_matin ? substr($emp->heure_entree_matin, 0, 5) : '08:00';
    $h_aprem = $emp->heure_entree_aprem ? substr($emp->heure_entree_aprem, 0, 5) : '13:30';
    // Le repli est le SEUIL GLOBAL, et non 10 en dur.
    //
    // Sans ligne de configuration, le moteur applique DOLIPOINTAGE_RETARD_DEFAUT
    // (voir checkRetard et getJourneeCalcul, qui replient tous deux sur cette
    // constante). Écrire 10 ici affichait 10 à un employé qui bénéficiait de 15
    // — un écran qui ment sur une tolérance, donc sur un retard, donc sur une
    // pièce qui accompagne la paie.
    //
    // Et comme cet écran réécrit ce qu'il affiche, le premier enregistrement
    // transformait l'affichage faux en valeur en base : quatre employés sont
    // passés de 15 à 10 minutes le 28/08, sans que personne l'ait demandé.
    $seuil_global = getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10);
    // Le seuil général d'heures supplémentaires, montré en filigrane dans la
    // case vide : l'utilisateur voit ce qui s'appliquera s'il n'écrit rien.
    $seuil_hsup_global = getDolGlobalInt('DOLIPOINTAGE_SEUIL_HSUP', 10);
    $s_matin = ($emp->seuil_retard_matin !== null) ? (int)$emp->seuil_retard_matin : $seuil_global;
    $s_aprem = ($emp->seuil_retard_aprem !== null) ? (int)$emp->seuil_retard_aprem : $seuil_global;
    $duree   = $emp->duree_journee ? (int)$emp->duree_journee : 480;

    // SEUIL D'HEURES SUPPLÉMENTAIRES — LE SEUL CHAMP NULLABLE DE CET ÉCRAN,
    // ET IL FAUT LE TRAITER COMME TEL.
    //
    // NULL veut dire « suivre le seuil global », ce qui n'est PAS zéro : zéro
    // est une valeur légitime qui signifie « aucune tolérance, tout
    // dépassement compte ». Les deux doivent rester distinguables, à
    // l'affichage comme à l'enregistrement.
    //
    // On n'écrit donc pas le global dans la case quand elle est vide, à la
    // différence des tolérances de retard juste au-dessus : ici le vide est
    // une information. Le global est montré en filigrane par le placeholder.
    $s_hsup  = ($emp->seuil_hsup === null || $emp->seuil_hsup === '') ? '' : (int) $emp->seuil_hsup;

    $alerte  = ($emp->alerte_retard !== null) ? (int)$emp->alerte_retard : 1;
    // Même lecture que dans la classe : NULL → obligation active. La colonne
    // est NULL partout au lendemain de la migration, qui n'a rien écrit.
    $oblig   = ($emp->justification_obligatoire !== null) ? (int)$emp->justification_obligatoire : 1;

    // Affichage durée journée en heures/minutes
    $duree_h   = intdiv($duree, 60);
    $duree_min = $duree % 60;

    // Indicateur config personnalisée ou par défaut
    $has_config = ($emp->heure_entree_matin !== null);
    $badge = $has_config
        ? '<span class="badge badge-success" title="Configuration personnalisée">⚙</span>'
        : '<span class="badge" style="background:#e8e8e8;color:#888" title="Valeurs par défaut">défaut</span>';

    // Cet employé a-t-il un planning ? Si oui, l'heure d'arrivée et la durée
    // théorique ci-contre sont ignorées par le moteur de calcul.
    $a_planning = !empty($synthese[$uid]['NORMAL']);
    $cls_inop   = $a_planning ? ' dp-inop' : '';

    print '<tr class="oddeven' . ($a_planning ? ' dp-planifie' : '') . '">';

    // Champ caché avec l'ID
    print '<input type="hidden" name="user_ids[]" value="' . $uid . '">';

    // Nom
    print '<td>';
    print '<b>' . dol_escape_htmltag($nom) . '</b> ' . $badge;
    if ($a_planning) {
        print '&nbsp;';   // le marqueur colle à l'engrenage sans cette espace insécable
        print '<span class="dp-mark" title="Les horaires de cet employé viennent de son planning hebdomadaire.'
            . ' Les champs horaires de cette ligne ne sont pas pris en compte.">horaires par planning</span>';
    }
    print '<br><small class="opacitymedium">' . dol_escape_htmltag($emp->login) . '</small>';
    print '</td>';

    // Heure entrée matin
    print '<td class="center' . $cls_inop . '">';
    print '<input type="time" name="heure_entree_matin[' . $uid . ']"'
        . ' value="' . dol_escape_htmltag($h_matin) . '"'
        . ' class="flat" style="width:90px;text-align:center">';
    print '</td>';

    // Heure entrée après-midi (uniquement mode 2 sections)
    if ($mode_journee == 2) {
        print '<td class="center' . $cls_inop . '">';
        print '<input type="time" name="heure_entree_aprem[' . $uid . ']"'
            . ' value="' . dol_escape_htmltag($h_aprem) . '"'
            . ' class="flat" style="width:90px;text-align:center">';
        print '</td>';
    }

    // Seuil retard matin
    print '<td class="center">';
    print '<input type="number" name="seuil_retard_matin[' . $uid . ']"'
        . ' value="' . $s_matin . '" min="0" max="60"'
        . ' class="flat" style="width:60px;text-align:center"> min';
    print '</td>';

    // Seuil retard après-midi (mode 2 sections)
    if ($mode_journee == 2) {
        print '<td class="center">';
        print '<input type="number" name="seuil_retard_aprem[' . $uid . ']"'
            . ' value="' . $s_aprem . '" min="0" max="60"'
            . ' class="flat" style="width:60px;text-align:center"> min';
        print '</td>';
    }

    // Seuil d'heures supplémentaires — vide = seuil global
    print '<td class="center">';
    print '<input type="number" name="seuil_hsup[' . $uid . ']"'
        . ' value="' . dol_escape_htmltag((string) $s_hsup) . '" min="0" max="240"'
        . ' placeholder="' . (int) $seuil_hsup_global . '"'
        . ' title="Laisser vide pour suivre le seuil général (' . (int) $seuil_hsup_global . ' min)."'
        . ' class="flat" style="width:60px;text-align:center"> min';
    print '<br><small class="opacitymedium">'
        . ($s_hsup === '' ? 'seuil général' : 'propre à l\'employé') . '</small>';
    print '</td>';

    // Durée journée (en minutes, affichée en H:MM)
    print '<td class="center' . $cls_inop . '">';
    print '<input type="number" name="duree_journee[' . $uid . ']"'
        . ' value="' . $duree . '" min="60" max="720"'
        . ' class="flat" style="width:70px;text-align:center"'
        . ' title="Durée en minutes (ex: 480 = 8h)"> min';
    print '<br><small class="opacitymedium" id="duree_label_' . $uid . '">'
        . $duree_h . 'h' . ($duree_min > 0 ? str_pad($duree_min, 2, '0', STR_PAD_LEFT) : '') . '</small>';
    print '</td>';

    // Alertes retard
    print '<td class="center">';
    print '<input type="checkbox" name="alerte_retard[' . $uid . ']"'
        . ' value="1"' . ($alerte ? ' checked' : '')
        . ' class="flat" style="width:18px;height:18px;cursor:pointer">';
    print '</td>';

    // Justification obligatoire
    print '<td class="center">';
    print '<input type="checkbox" name="justification_obligatoire[' . $uid . ']"'
        . ' value="1"' . ($oblig ? ' checked' : '')
        . ' class="flat" style="width:18px;height:18px;cursor:pointer">';
    print '</td>';

    print '</tr>';
}

print '</table>';
print '</div>';

print '<br>';
print '<div class="center">';
print '<input type="submit" class="button button-save" value="Enregistrer tous les paramètres">';
print ' &nbsp; ';
print '<a href="setup.php" class="button button-cancel">Annuler</a>';
print '</div>';
print '</form>';

// JS : mise à jour du label "Xh" en temps réel quand on change la durée
print '<script>';
print 'document.querySelectorAll("input[name^=\'duree_journee\']").forEach(function(input) {';
print '  var uid = input.name.match(/\[(\d+)\]/)[1];';
print '  input.addEventListener("input", function() {';
print '    var min = parseInt(this.value) || 0;';
print '    var h = Math.floor(min/60), m = min%60;';
print '    var el = document.getElementById("duree_label_" + uid);';
print '    if (el) el.textContent = h + "h" + (m > 0 ? String(m).padStart(2,"0") : "");';
print '  });';
print '});';
print '</script>';

llxFooter();
$db->close();
