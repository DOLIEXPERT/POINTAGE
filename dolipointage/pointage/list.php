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
// LE GEL DES MOIS PASSÉS — CONSTAT 4.11
//
// Un pointage de juillet se supprimait depuis un écran d'août, sans le
// moindre garde-fou, et le récapitulatif de juillet changeait sur-le-champ.
// La règle des mois clos existait pourtant déjà — elle gouvernait les
// justifications et les horaires — mais pas les heures elles-mêmes, qui
// sont pourtant ce qu'un récapitulatif engage.
//
// TROIS GESTES SONT CONCERNÉS, et ils passent tous par cet écran, qui est
// leur seul appelant dans tout le module :
//   supprimer   retire des heures d'un mois clos
//   restaurer   lui en rajoute
//   corriger    en déplace — ET IL PORTE DEUX DATES, celle qu'a le pointage
//               et celle qu'on lui donne. Ne contrôler que l'une laisse
//               l'autre porte ouverte : on sortirait un pointage d'un mois
//               clos, ou on en ferait entrer un.
//
// CE QUI N'EST PAS CONCERNÉ, et c'est pourquoi la règle est ici et non dans
// la classe : create() écrit toujours dol_now(), checkRetard() marque la
// ligne qu'il vient de créer, mais createSortieManquante() et
// leverSortieManquante() acceptent une DATE EN PARAMÈTRE. Une règle posée
// dans la classe bloquerait le contrôle du soir s'il tournait en retard —
// après une panne, c'est-à-dire quand il sert le plus — et interdirait tout
// rattrapage futur. Le geste humain est dans l'écran, la règle y reste.
//
// LA DÉROGATION N'EST PAS UNE BARRIÈRE, ET IL FAUT L'ÉCRIRE COMME TELLE.
// Les six comptes actifs de l'instance sont administrateurs : les quatre
// personnes de CM Services qui atteignent cet écran peuvent toutes forcer.
// Personne n'est au-dessus d'elles pour les arrêter. Ce qui protège, c'est
// donc le message — qui doit nommer le mois, sa date de fermeture et le sens
// du mouvement — et la trace, qui est définitive.
// ─────────────────────────────────────────────────────────────────────

/**
 * Date effective d'un pointage, pour la règle du mois clos.
 *
 * Une anomalie SORTIE_MANQUANTE n'a pas d'horodatage : l'événement n'a pas
 * eu lieu. Elle se rattache à sa journée par date_creation, comme dans le
 * compteur d'anomalies et dans la requête de cette liste. Sans ce repli,
 * dolipointage_mois_ouvert('') renvoie faux et l'on bloquerait une anomalie
 * du jour même.
 *
 * @param  DoliDB $db       Base
 * @param  int    $id_event ID du pointage
 * @return string|null      'Y-m-d', ou null si le pointage est introuvable
 */
function dp411_date_evenement($db, $id_event)
{
    global $conf;

    $res = $db->query("SELECT pointage_dt, date_creation"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
        . " WHERE rowid = " . (int) $id_event
        . " AND entity = " . (int) $conf->entity);
    if (!$res || $db->num_rows($res) === 0) {
        return null;
    }
    $o = $db->fetch_object($res);
    $db->free($res);

    $dt = !empty($o->pointage_dt) ? $o->pointage_dt : $o->date_creation;
    $dt = substr((string) $dt, 0, 10);

    return ($dt === '') ? null : $dt;
}

/**
 * Le mois d'une date, et le jour où il s'est fermé.
 *
 * Un mois M se ferme le (grâce + 1) du mois suivant : avec cinq jours de
 * grâce, juillet est clos le 6 août. Le message le dit, parce que « ce mois
 * est clos » sans date laisse croire à une règle arbitraire.
 *
 * @param  string $date 'Y-m-d'
 * @return array        ['mois' => 'juillet 2026', 'ferme' => '06/08/2026']
 */
function dp411_mois_clos_texte($date)
{
    $ts    = strtotime(substr((string) $date, 0, 7) . '-01');
    $grace = getDolGlobalInt('DOLIPOINTAGE_HSUP_JOURS_GRACE', 5);

    return [
        'mois'  => dol_print_date($ts, '%B %Y'),
        'ferme' => dol_print_date(strtotime('+1 month +' . (int) $grace . ' day', $ts), 'day'),
    ];
}

/**
 * La trace d'une dérogation, ajoutée au motif que l'utilisateur a écrit.
 *
 * Aucune colonne nouvelle : elle vit sur la ligne qu'elle concerne, la liste
 * l'affiche déjà, et elle part dans les exports et les sauvegardes — ce
 * qu'un fichier de journal ne ferait pas, d'autant que dol_syslog() n'écrit
 * rien sur cette instance (voir 4.29). En majuscules pour se voir dans une
 * colonne de texte libre.
 *
 * @param  string $motif Motif saisi
 * @param  string $date  Date du pointage concerné
 * @return string        Motif enrichi
 */
function dp411_trace_derogation($motif, $date)
{
    global $user;

    $m = dp411_mois_clos_texte($date);

    return trim($motif) . ' — DÉROGATION MOIS CLOS (' . $m['mois'] . ') — '
        . trim($user->firstname . ' ' . $user->lastname) . ', '
        . dol_print_date(dol_now(), 'dayhour');
}

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Correction manuelle
// ─────────────────────────────────────────────────────────────────────
if ($action === 'corriger' && $user->hasRight('dolipointage', 'corriger')) {
    $motif        = GETPOST('motif', 'alphanohtml');
    $nouveau_type = GETPOST('nouveau_type', 'aZ');
    $nouvelle_dt  = GETPOST('nouvelle_dt', 'alphanohtml');
    // D-11 — la section fait partie de la correction. Sans elle, réparer une
    // inversion entrée/sortie laissait les sections en travers des heures et
    // la journée tombait à zéro.
    $nouvelle_section = GETPOST('nouvelle_section', 'aZ09');

    if (empty($motif)) {
        setEventMessages('Le motif de correction est obligatoire.', null, 'errors');
    } elseif (!in_array($nouveau_type, ['IN', 'OUT'])) {
        setEventMessages('Type de pointage invalide.', null, 'errors');
    } elseif (!in_array($nouvelle_section, ['UNIQUE', 'MATIN', 'APREM'], true)) {
        setEventMessages('Section invalide.', null, 'errors');
    } elseif (empty($nouvelle_dt)) {
        setEventMessages('La date/heure est obligatoire.', null, 'errors');
    } elseif (str_replace('T', ' ', $nouvelle_dt) . ':00' > dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S')) {
        // B-05 — PAS DE DATE FUTURE. Une ligne datée demain rendait le délai
        // de 120 s inerte jusqu'à cette heure-là (create() compare au dernier
        // pointage), et annonçait des heures qui n'ont pas encore eu lieu.
        // Décidé le 21/09/2026, avec l'ajout manuel qui suit la même règle.
        setEventMessages('La date et l\'heure ne peuvent pas être dans le futur.', null, 'errors');
    } else {
        // Conversion datetime-local → format BDD
        $nouvelle_dt_sql = str_replace('T', ' ', $nouvelle_dt) . ':00';

        // LES DEUX DATES, pas seulement la nouvelle : celle qu'a le pointage
        // et celle qu'on lui donne. Ne contrôler que l'une permettrait de
        // sortir un pointage d'un mois clos, ou d'en faire entrer un.
        $d_actuelle = dp411_date_evenement($db, $eventid);
        $d_nouvelle = substr($nouvelle_dt_sql, 0, 10);
        $deroge     = ((int) GETPOST('deroger', 'int') === 1);

        $clos = [];
        if ($d_actuelle !== null && !dolipointage_mois_ouvert($d_actuelle)) {
            $clos[] = $d_actuelle;
        }
        if (!dolipointage_mois_ouvert($d_nouvelle)
            && substr($d_nouvelle, 0, 7) !== substr((string) $d_actuelle, 0, 7)) {
            $clos[] = $d_nouvelle;
        }

        if (!empty($clos) && !$deroge) {
            $m   = dp411_mois_clos_texte($clos[0]);
            $msg = 'Cette correction touche un mois clos — ' . $m['mois']
                 . ', fermé depuis le ' . $m['ferme'] . '.';
            if ($d_actuelle !== null && substr($d_nouvelle, 0, 7) !== substr($d_actuelle, 0, 7)) {
                $ma = dp411_mois_clos_texte($d_actuelle);
                $mn = dp411_mois_clos_texte($d_nouvelle);
                $msg .= ' Elle déplace ce pointage de ' . $ma['mois'] . ' vers ' . $mn['mois']
                      . ' : les deux récapitulatifs changeront.';
            } else {
                $msg .= ' Le récapitulatif de ce mois changera immédiatement —'
                      . ' s\'il a été imprimé ou signé, il cessera d\'être exact.';
            }
            $msg .= ' Cochez « Corriger quand même » pour le faire : votre nom et la date'
                  . ' seront inscrits dans le motif, de façon définitive.';
            setEventMessages($msg, null, 'errors');
        } else {
            if (!empty($clos)) {
                $motif = dp411_trace_derogation($motif, $clos[0]);
            }
            $pointageEvent = new DolipointageEvent($db);
            $result = $pointageEvent->corriger($eventid, $nouveau_type, $nouvelle_dt_sql, $motif,
                                               $user->id, $nouvelle_section);
            if ($result > 0) {
                setEventMessages('Correction enregistrée avec succès (événement #' . $result . ').', null, 'mesgs');
                // L'avertissement des journées sans session complète n'est PAS
                // un message éclair : il est recalculé à l'affichage de la
                // liste, juste sous les filtres. Voir plus bas — il survit au
                // rechargement, alors qu'un message éclair disparaît au clic
                // suivant et laisse la journée cassée sans témoin.
            } else {
                setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
            }
        }
    }
    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . GETPOST('filter_user', 'int')
        . '&filter_date=' . GETPOST('filter_date', 'alphanohtml')
        . '&filter_scope=' . GETPOST('filter_scope', 'aZ09'));
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Ajout manuel d'un pointage — B-17, décidé le 21/09/2026
// ─────────────────────────────────────────────────────────────────────
//
// LA SEULE FAÇON DE RENDRE LES HEURES D'UN JOUR SANS BADGE. Le 14/09/2026 la
// pointeuse est restée muette : deux salariés n'avaient aucune ligne, et cet
// écran ne savait que corriger, supprimer ou restaurer.
//
// MÊMES RÈGLES QU'UNE CORRECTION — c'est le même geste humain, une heure écrite
// à la place de la pointeuse : droit « corriger », motif obligatoire, mois clos
// avec dérogation tracée, pas de date future. Deux règles de plus :
//   - LE PÉRIMÈTRE. La liste des employés du filtre ne le respecte pas
//     (constat 4.25) : sans ce contrôle, on créerait des heures qu'aucun écran
//     n'affiche. La pointeuse NFC refuse ces comptes pour la même raison.
//   - PAS DE DOUBLON. L'appariement prend la première entrée et la première
//     sortie de chaque section : une seconde entrée du matin changerait les
//     heures sans le dire. Changer une heure existante, c'est « Corriger ».

/**
 * Le salarié est-il actif et dans le périmètre du pointage ?
 * Même définition que la pointeuse (api_pointer.php, 4bis) : NULL ou 1 le
 * laisse dedans, seul un 0 explicite l'en sort.
 *
 * @param  DoliDB $db
 * @param  int    $fk_user
 * @return bool
 */
function dp17_dans_perimetre($db, $fk_user)
{
    global $conf;

    if ((int) $fk_user <= 0) {
        return false;
    }
    $res = $db->query("SELECT u.rowid FROM " . MAIN_DB_PREFIX . "user u"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
        . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
        . " WHERE u.rowid = " . (int) $fk_user
        . " AND u.statut = 1 AND u.employee = 1"
        . " AND u.entity IN (0, " . (int) $conf->entity . ")"
        . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage <> 0)");
    $ok = ($res && $db->num_rows($res) > 0);
    if ($res) { $db->free($res); }

    return $ok;
}

/**
 * Les salariés à qui l'on peut ajouter un pointage : actifs, dans le périmètre.
 *
 * @param  DoliDB $db
 * @return array  [rowid => 'Prénom Nom']
 */
function dp17_liste_perimetre($db)
{
    global $conf;

    $out = [];
    $res = $db->query("SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
        . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
        . " WHERE u.statut = 1 AND u.employee = 1"
        . " AND u.entity IN (0, " . (int) $conf->entity . ")"
        . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage <> 0)"
        . " ORDER BY u.lastname ASC, u.firstname ASC");
    if ($res) {
        while ($o = $db->fetch_object($res)) {
            $out[(int) $o->rowid] = trim($o->firstname . ' ' . $o->lastname);
        }
        $db->free($res);
    }

    return $out;
}

/**
 * Existe-t-il déjà, ce jour-là, un pointage vivant de même type et même section ?
 *
 * @param  DoliDB $db
 * @param  int    $fk_user
 * @param  string $type
 * @param  string $section
 * @param  string $jour     'Y-m-d'
 * @return bool
 */
function dp17_doublon($db, $fk_user, $type, $section, $jour)
{
    global $conf;

    $res = $db->query("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "dolipointage_events"
        . " WHERE fk_user = " . (int) $fk_user
        . " AND entity = " . (int) $conf->entity
        . " AND type_pointage = '" . $db->escape($type) . "'"
        . " AND section = '" . $db->escape($section) . "'"
        . " AND pointage_dt IS NOT NULL"
        . " AND DATE(pointage_dt) = '" . $db->escape($jour) . "'"
        . " AND deleted = 0 AND corrected = 0");
    if (!$res) {
        return false;
    }
    $o = $db->fetch_object($res);
    $db->free($res);

    return ((int) $o->nb > 0);
}

if ($action === 'ajouter' && $user->hasRight('dolipointage', 'corriger')) {
    $a_user    = (int) GETPOST('ajout_user', 'int');
    $motif     = GETPOST('motif', 'alphanohtml');
    $a_type    = GETPOST('ajout_type', 'aZ');
    $a_section = GETPOST('ajout_section', 'aZ09');
    $a_dt      = (string) GETPOST('ajout_dt', 'alphanohtml');
    $a_dt_sql  = ($a_dt !== '') ? str_replace('T', ' ', $a_dt) . ':00' : '';
    $a_jour    = substr($a_dt_sql, 0, 10);
    $deroge    = ((int) GETPOST('deroger', 'int') === 1);
    $lib_sec   = ['UNIQUE' => 'Journée', 'MATIN' => 'Matin', 'APREM' => 'Après-midi'];
    $erreur    = '';

    if (!dp17_dans_perimetre($db, $a_user)) {
        $erreur = 'Ce salarié n\'est pas dans le périmètre du pointage : aucun pointage ne peut lui être ajouté.';
    } elseif (trim((string) $motif) === '') {
        $erreur = 'Le motif est obligatoire.';
    } elseif (!in_array($a_type, ['IN', 'OUT'], true)) {
        $erreur = 'Type de pointage invalide.';
    } elseif (!in_array($a_section, ['UNIQUE', 'MATIN', 'APREM'], true)) {
        $erreur = 'Section invalide.';
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:00$/', $a_dt_sql)) {
        $erreur = 'La date et l\'heure sont obligatoires.';
    } elseif ($a_dt_sql > dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S')) {
        $erreur = 'La date et l\'heure ne peuvent pas être dans le futur.';
    } elseif (dp17_doublon($db, $a_user, $a_type, $a_section, $a_jour)) {
        $erreur = 'Ce salarié a déjà ' . ($a_type === 'IN' ? 'une entrée' : 'une sortie')
            . ' en section « ' . $lib_sec[$a_section] . ' » ce jour-là. Pour changer son heure,'
            . ' utilisez « Corriger » sur la ligne existante.';
    } elseif (!dolipointage_mois_ouvert($a_jour) && !$deroge) {
        $m = dp411_mois_clos_texte($a_jour);
        $erreur = 'Ce pointage tombe dans un mois clos — ' . $m['mois'] . ', fermé depuis le ' . $m['ferme'] . '.'
            . ' Le récapitulatif de ce mois changera immédiatement — s\'il a été imprimé ou signé,'
            . ' il cessera d\'être exact. Cochez « Ajouter quand même » pour le faire : votre nom'
            . ' et la date seront inscrits dans le motif, de façon définitive.';
    }

    if ($erreur !== '') {
        setEventMessages($erreur, null, 'errors');
    } else {
        if (!dolipointage_mois_ouvert($a_jour)) {
            $motif = dp411_trace_derogation($motif, $a_jour);
        }
        $pointageEvent = new DolipointageEvent($db);
        $result = $pointageEvent->ajouter($a_user, $a_type, $a_dt_sql, $a_section, $motif, $user->id);
        if ($result > 0) {
            setEventMessages('Pointage ajouté (événement #' . $result . ').', null, 'mesgs');
        } else {
            setEventMessages('Erreur : ' . $pointageEvent->error, null, 'errors');
        }
    }

    // Retour sur la journée visée et le salarié visé : l'effet se voit aussitôt,
    // bandeaux compris. En cas d'erreur, la même journée, pour recommencer.
    $retour_user = ($a_user > 0) ? $a_user : (int) GETPOST('filter_user', 'int');
    $retour_date = ($a_jour !== '') ? $a_jour : (string) GETPOST('filter_date', 'alphanohtml');
    header('Location: ' . $_SERVER['PHP_SELF'] . '?filter_user=' . $retour_user
        . '&filter_date=' . urlencode($retour_date) . '&filter_scope=jour');
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT — Suppression logique d'un pointage
// La ligne n'est jamais effacée de la base : elle reste affichée barrée.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'supprimer' && $user->hasRight('dolipointage', 'corriger')) {
    $motif  = GETPOST('motif_suppression', 'alphanohtml');
    $date_e = dp411_date_evenement($db, $eventid);
    $deroge = ((int) GETPOST('deroger', 'int') === 1);

    if ($date_e !== null && !dolipointage_mois_ouvert($date_e) && !$deroge) {
        $m = dp411_mois_clos_texte($date_e);
        setEventMessages(
            $m['mois'] . ' est clos depuis le ' . $m['ferme'] . '.'
            . ' Supprimer ce pointage retirera des heures d\'un mois déjà arrêté, et le'
            . ' récapitulatif changera immédiatement — s\'il a été imprimé ou signé, il'
            . ' cessera d\'être exact.'
            . ' Cochez « Supprimer quand même » pour le faire : votre nom et la date seront'
            . ' inscrits dans le motif, de façon définitive.',
            null, 'errors'
        );
    } else {
        if ($date_e !== null && !dolipointage_mois_ouvert($date_e)) {
            $motif = dp411_trace_derogation($motif, $date_e);
        }
        $pointageEvent = new DolipointageEvent($db);
        if ($pointageEvent->supprimer($eventid, $motif, $user->id) > 0) {
            setEventMessages('Pointage supprimé. Il reste consultable, barré, dans la liste.', null, 'mesgs');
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
// TRAITEMENT — Restauration d'un pointage supprimé
// ─────────────────────────────────────────────────────────────────────
if ($action === 'restaurer' && $user->hasRight('dolipointage', 'corriger')) {
    $motif  = GETPOST('motif_restauration', 'alphanohtml');
    $date_e = dp411_date_evenement($db, $eventid);
    $deroge = ((int) GETPOST('deroger', 'int') === 1);
    $clos   = ($date_e !== null && !dolipointage_mois_ouvert($date_e));

    // Sur un mois clos, LE MOTIF EST OBLIGATOIRE — arbitrage du chef de
    // projet, 03/09/2026 : c'est le seul des trois gestes qui ajoute des
    // heures, et le seul qui n'en demandait aucun.
    if ($clos && (!$deroge || trim($motif) === '')) {
        $m = dp411_mois_clos_texte($date_e);
        setEventMessages(
            $m['mois'] . ' est clos depuis le ' . $m['ferme'] . '.'
            . ' Restaurer ce pointage AJOUTERA des heures à un mois déjà arrêté.'
            . ' Un motif est obligatoire dans ce cas — il restera attaché à ce pointage.',
            null, 'errors'
        );
    } else {
        $note = $clos
            ? dp411_trace_derogation('RESTAURÉ — ' . $motif, $date_e)
            : null;
        $pointageEvent = new DolipointageEvent($db);
        if ($pointageEvent->restaurer($eventid, $user->id, $note) > 0) {
            setEventMessages('Pointage restauré : il compte de nouveau.', null, 'mesgs');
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
// FILTRES
// ─────────────────────────────────────────────────────────────────────
$filter_user = GETPOST('filter_user', 'int');
$filter_date = GETPOST('filter_date', 'alphanohtml') ?: dol_print_date(dol_now(), '%Y-%m-%d');
$filter_anomaly = GETPOST('filter_anomaly', 'int');
// 4.37.f — n'afficher que les lignes annulees : supprimees ou corrigees.
$filter_annule  = GETPOST('filter_annule', 'int');

// Portée de la liste : la journée seule ne permettait aucun recul. Le mois et
// l'année ouvrent la même liste sur une fenêtre plus large, à partir de la
// même date de référence.
$filter_scope = GETPOST('filter_scope', 'aZ09');
if (!in_array($filter_scope, ['jour', 'semaine', 'mois', 'annee'], true)) {
    $filter_scope = 'jour';
}

// LA SEMAINE VA DU LUNDI AU DIMANCHE — demande de la réunion du 11/09/2026.
// Même borne que les sous-totaux hebdomadaires du récapitulatif et du CSV
// (« monday this week ») : une semaine lue ici est la même que celle qu'on
// retrouve sur le document de paie, jour pour jour.
$ts_ref = strtotime($filter_date) ?: dol_now();
$ts_lundi = strtotime('monday this week', $ts_ref);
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
} elseif ($filter_scope === 'semaine') {
    $date_start    = date('Y-m-d', $ts_lundi);
    $date_end      = date('Y-m-d', strtotime('+6 days', $ts_lundi));
    $periode_label = 'Semaine ' . (int) date('W', $ts_lundi) . ' — du '
        . dol_print_date($ts_lundi, 'day') . ' au ' . dol_print_date(strtotime('+6 days', $ts_lundi), 'day');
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
     // 4.37.d — l'appareil qui a envoyé le pointage, enregistré depuis
     // l'origine et affiché nulle part. C'est la seule chose en base qui
     // distingue un badge présenté à la pointeuse d'un pointage fait depuis
     // un téléphone par le parcours QR — donc, le jour d'une panne, les
     // heures déclaratives des autres.
     . " e.ip_address, e.user_agent, e.date_creation,"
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
if ($filter_annule) {
    $sql .= " AND (e.deleted = 1 OR e.corrected = 1)";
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
/* Cellules d une ligne annulee. Le barre porte sur la CELLULE, pas sur la
   ligne : voir le commentaire du style de ligne.
   Et la seconde regle n est pas un doublon. Les pastilles Type et Section
   sont en display:inline-block, et le barre d un ancetre ne se propage PAS
   dans une boite inline-block — c est la meme regle CSS qui avait rendu le
   correctif du 4.37.f sans effet, vue de l autre cote. Il faut donc le poser
   sur la pastille elle-meme. */
td.dp-annule{opacity:.55;text-decoration:line-through}
td.dp-annule .badge{text-decoration:line-through}
td.dp-supprime{opacity:.45;text-decoration:line-through}
td.dp-supprime .badge{text-decoration:line-through}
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
foreach (['jour' => 'La journée', 'semaine' => 'La semaine', 'mois' => 'Le mois', 'annee' => 'L\'année'] as $sc => $lbl) {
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

// 4.37.f — retrouver une ligne supprimée ou corrigée.
//
// Cet écran est le seul qui les montre — la requête ne filtre jamais
// « deleted » — mais rien ne permettait de les isoler. Sur une vue annuelle,
// une ligne supprimée est une parmi des centaines, barrée et à demi effacée :
// pour la retrouver il fallait déjà savoir quel jour chercher, alors que
// c'est précisément ce qu'on cherche le jour d'une contestation.
print '<div style="display:flex;align-items:center;gap:6px;">';
print '<input type="checkbox" name="filter_annule" value="1" id="cb_annule"' . ($filter_annule ? ' checked' : '') . ' class="flat">';
print '<label for="cb_annule">Supprimés et corrigés uniquement</label>';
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
} elseif ($filter_scope === 'semaine') {
    // Le lundi comme point d'appui, et non la date saisie : sept jours avant
    // un mercredi retombe sur un mercredi, donc dans la bonne semaine, mais
    // le lien doit désigner la semaine, pas un jour de celle-ci.
    $date_prev = date('Y-m-d', strtotime('-7 days', $ts_lundi));
    $date_next = date('Y-m-d', strtotime('+7 days', $ts_lundi));
    $lbl_prev = '◀ Semaine préc.'; $lbl_next = 'Semaine suiv. ▶'; $lbl_now = 'Cette semaine';
} else {
    $date_prev = date('Y-m-d', $ts_ref - 86400);
    $date_next = date('Y-m-d', $ts_ref + 86400);
    $lbl_prev = '◀ Jour préc.'; $lbl_next = 'Jour suiv. ▶'; $lbl_now = 'Aujourd\'hui';
}
$nav = '&filter_user=' . (int) $filter_user . '&filter_scope=' . $filter_scope;
print '<div style="display:flex;gap:6px;margin-left:auto;">';
// B-17 — l'ajout manuel, pour qui peut corriger. Il vit ici et non sur une
// ligne : il sert justement quand la journée n'a AUCUNE ligne.
if ($user->hasRight('dolipointage', 'corriger')) {
    print '<a href="#" class="button small" onclick="openAjout(); return false;"'
        . ' title="Saisir une heure que la pointeuse n\'a pas enregistrée : panne, oubli">+ Ajouter un pointage</a>';
}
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

// ─────────────────────────────────────────────────────────────────────
// D-11 — LES JOURNÉES QUI NE COMPTENT AUCUNE HEURE
//
// Une entrée sans sortie DANS SA SECTION, et une sortie orpheline dans une
// autre : les pointages sont tous là, aucun ne s'apparie, et la journée vaut
// zéro. Le 07/09/2026, une correction de bonne foi a fait disparaître
// 5h 05min de paie sans qu'un seul écran le dise.
//
// CALCULÉ À L'AFFICHAGE, ET NON ANNONCÉ UNE FOIS APRÈS LA CORRECTION.
// Un message éclair disparaît au clic suivant et laisse la journée cassée
// sans témoin ; celui-ci reste tant que la journée l'est, et il apparaît
// aussi devant quelqu'un qui n'a rien corrigé du tout.
//
// Coût : un getJourneeCalcul() par (employé, journée) affichée, mis en cache
// dans l'objet — la même méthode sert déjà la colonne Écart, ligne à ligne.
// ─────────────────────────────────────────────────────────────────────
$detecteur    = new DolipointageEvent($db);
$jours_vides  = [];
$jours_cheval = [];
$vus_jv       = [];

foreach ($events as $ev_jv) {
    if (!empty($ev_jv->deleted) || !empty($ev_jv->corrected)) { continue; }
    $ymd_jv = substr((string) (!empty($ev_jv->pointage_dt) ? $ev_jv->pointage_dt : $ev_jv->date_creation), 0, 10);
    if ($ymd_jv === '') { continue; }
    $cle_jv = (int) $ev_jv->fk_user . '|' . $ymd_jv;
    if (isset($vus_jv[$cle_jv])) { continue; }
    $vus_jv[$cle_jv] = true;

    // LA SIGNATURE EST UNE SORTIE ORPHELINE, PAS UNE JOURNÉE À ZÉRO.
    //
    // Première version : « des pointages et aucune session close ». Elle a
    // parlé pour la première fois en production le 08/09, sur une journée
    // ENCORE EN COURS — Guillaume BRETIN entré à 05:58, sortie du matin
    // manquante, rentré à 14:01, toujours à l'atelier à 18h. Sa journée
    // n'était pas cassée, elle n'était pas finie.
    //
    // Et la même liste portait la preuve : Léo PAGE avait exactement la même
    // sortie du matin manquante et n'était PAS signalé — au seul motif qu'il
    // était ressorti à 14:12. La règle ne mesurait donc pas « journée cassée »
    // mais « aucune session close pour l'instant », ce qui sur une journée
    // vivante veut dire « il est encore là ». Même famille que R-13.
    //
    // Le défaut que ce bandeau existe pour attraper a une signature propre :
    // UNE SORTIE DONT LA SECTION N'A PAS D'ENTRÉE AVANT ELLE. C'est ce que
    // produit une correction qui met les sections en travers — le 02/09,
    // l'après-midi portait deux sorties et aucune entrée. Une entrée restée
    // ouverte, elle, est une journée en cours ou une sortie oubliée, et elle
    // est déjà signalée deux fois : « Sortie manquante » dans cette liste, et
    // le message du soir.
    //
    // L'appariement ne conserve pas les sorties rejetées, mais il n'en a pas
    // besoin : une section présente dans les paires dont l'entrée est nulle NE
    // PEUT venir que d'une sortie orpheline — la section n'est créée que par un
    // événement, et un événement d'entrée aurait rempli la case.
    //
    // Aucune règle de date : la signature vaut aujourd'hui comme hier.
    $calc_jv   = $detecteur->getJourneeCalcul((int) $ev_jv->fk_user, $ymd_jv);
    $orpheline = false;
    foreach ($calc_jv['paires'] as $paire_jv) {
        if ($paire_jv['IN'] === null) { $orpheline = true; break; }
    }
    // B-02 — la session qui enjambe la pause, relevée dans la même passe :
    // le calcul de la journée est déjà fait, elle ne coûte rien de plus.
    if (!empty($calc_jv['session_cheval'])) {
        $jours_cheval[] = [
            'nom'  => trim($ev_jv->firstname . ' ' . $ev_jv->lastname) ?: ('Employé #' . $ev_jv->fk_user),
            'ymd'  => $ymd_jv,
            'user' => (int) $ev_jv->fk_user,
        ];
    }

    if ($orpheline) {
        $jours_vides[] = [
            'nom'  => trim($ev_jv->firstname . ' ' . $ev_jv->lastname) ?: ('Employé #' . $ev_jv->fk_user),
            'ymd'  => $ymd_jv,
            'user' => (int) $ev_jv->fk_user,
        ];
    }
}

if (!empty($jours_vides)) {
    print '<div style="background:#fef2f2;border:1px solid #fecaca;border-left:4px solid #b91c1c;'
        . 'border-radius:8px;padding:12px 16px;margin-bottom:16px;">';
    // Le titre ne dit plus « zéro heure comptée » : une journée peut avoir une
    // session close le matin ET une sortie orpheline l'après-midi. Elle compte
    // alors des heures, et il en manque quand même.
    print '<div style="font-size:13px;font-weight:700;color:#b91c1c;margin-bottom:6px;">'
        . 'Sortie sans entrée — des heures ne sont pas comptées</div>';
    foreach ($jours_vides as $jv) {
        print '<div style="font-size:13px;color:#7f1d1d;line-height:1.7;">'
            . dol_escape_htmltag($jv['nom']) . ' — ' . dol_print_date(strtotime($jv['ymd']), 'day')
            . '</div>';
    }
    print '<div style="font-size:11px;color:#9b6a6a;margin-top:8px;">'
        . 'Une sortie porte une section où aucune entrée ne l\'a précédée. Les pointages '
        . 'sont enregistrés, mais cette session ne compte aucune heure — une entrée et sa '
        . 'sortie doivent porter la même section.</div>';
    print '</div>';
}

// ── B-02 — SESSION À CHEVAL SUR LA PAUSE ─────────────────────────────
//
// Ce bandeau EST le remplaçant du saut retiré du badgeage le 09/09/2026.
// Avant, un oubli de sortie à midi produisait une « sortie manquante » —
// voyante, listée, envoyée le soir. Le saut parti, la journée se referme sur
// une longue session d'allure normale : sans ce constat, l'oubli deviendrait
// muet, et une erreur muette sur des heures de paie est pire qu'une erreur
// voyante.
//
// IL N'ACCUSE PAS ET IL NE CORRIGE RIEN. Une session qui couvre la coupure du
// midi peut être une journée réellement travaillée sans interruption. Le
// module dit ce qu'il voit, le responsable tranche.
if (!empty($jours_cheval)) {
    print '<div style="background:#fffbeb;border:1px solid #fde68a;border-left:4px solid #b45309;'
        . 'border-radius:8px;padding:12px 16px;margin-bottom:16px;">';
    print '<div style="font-size:13px;font-weight:700;color:#b45309;margin-bottom:6px;">'
        . 'Session à cheval sur la pause</div>';
    foreach ($jours_cheval as $jc) {
        print '<div style="font-size:13px;color:#7c4a03;line-height:1.7;">'
            . dol_escape_htmltag($jc['nom']) . ' — ' . dol_print_date(strtotime($jc['ymd']), 'day')
            . '</div>';
    }
    print '<div style="font-size:11px;color:#9a7b4f;margin-top:8px;">'
        . 'Une entrée et sa sortie encadrent la coupure du midi. Soit la journée a été '
        . 'travaillée sans interruption, soit un badgeage de midi manque — les heures '
        . 'comptées vont d\'un bout à l\'autre.</div>';
    print '</div>';
}

// ── Tableau des pointages ─────────────────────────────────────────────
if (empty($events)) {
    // Le message suit la portée choisie. Il disait « pour ce jour » même sur
    // un mois ou une année vides ; le filtre « La semaine » (réunion du
    // 11/09/2026) a rendu le défaut visible. Relevé en recette le 21/09.
    $vide_lbl = [
        'jour'    => 'pour ce jour',
        'semaine' => 'pour cette semaine',
        'mois'    => 'pour ce mois',
        'annee'   => 'pour cette année',
    ];
    print '<div class="opacitymedium" style="text-align:center;padding:40px;">'
        . 'Aucun pointage enregistré ' . $vide_lbl[$filter_scope] . '.</div>';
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

        // La journée de CE pointage. Une sortie manquante n'a pas d'horodatage
        // et se rattache à sa journée par date_creation, comme dans le moteur.
        // Calculée ici parce que trois choses en dépendent plus bas : la
        // journée non prévue, la clôture du mois, et la fenêtre de correction.
        $ymd_ev = substr((string) (!empty($ev->pointage_dt) ? $ev->pointage_dt : $ev->date_creation), 0, 10);

        // LA JOURNÉE ÉTAIT-ELLE PRÉVUE POUR LUI ?
        //
        // Demande du client, 07/09/2026 : « accepter le pointage, mais qu'il
        // soit bien indiqué en rouge gras dans la liste des pointages que
        // celui-ci est en alerte ». La réponse sert deux fois — la teinte de la
        // ligne et le libellé de la colonne Statut — donc on la calcule une
        // fois. Elle ne coûte aucune requête de plus : getPlanningJour() est
        // déjà appelée pour la colonne Écart, et elle est en cache.
        //
        // Un pointage supprimé ou corrigé ne compte plus : il ne se signale pas
        // non plus.
        $non_prevu = null;
        if (!$ev->deleted && !$ev->corrected) {
            $non_prevu = $calculateur->journeeNonPrevue($ev->fk_user, $ymd_ev);
        }

        // Couleur de la ligne. La suppression prime sur tout le reste :
        // un pointage supprimé ne compte plus, son anomalie éventuelle non plus.
        //
        // LE BARRÉ N'EST PLUS SUR LA LIGNE, ET IL NE POUVAIT PAS Y RESTER.
        //
        // « text-decoration » posé sur un ancêtre est TRACÉ À TRAVERS ses
        // descendants : un « text-decoration:none » plus bas ne l'efface pas.
        // C'est une règle de CSS, pas un réglage. Le correctif du 4.37.f
        // écrivait pourtant « text-decoration:none;opacity:1 » sur le motif —
        // du code juste à lire, sans effet à l'écran, et le motif restait rayé.
        //
        // Le barré descend donc maintenant sur les SEULES cellules qui portent
        // une valeur annulée : l'heure, l'écart, le type et la section. Les
        // colonnes qui DOCUMENTENT la ligne — l'employé, la date, le statut,
        // l'origine et le motif — ne sont ni barrées ni atténuées. Le motif
        // n'est pas annulé : c'est la seule chose vraie de la ligne, il dit
        // pourquoi et par qui. Rayer l'explication d'une suppression, c'est
        // barrer le message avec le messager.
        $row_style   = '';
        $cell_annule = '';
        if ($ev->deleted) {
            $row_style   = 'style="background:#f2f2f2;"';
            $cell_annule = ' dp-supprime';
        } elseif ($ev->corrected) {
            $cell_annule = ' dp-annule';
        } elseif ($ev->is_anomaly || $non_prevu !== null) {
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
        print '<td class="center' . $cell_annule . '">';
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
        print '<td class="center' . $cell_annule . '">';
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
        print '<td class="center' . $cell_annule . '">' . dolipointage_type_label($ev->type_pointage) . '</td>';

        // Section
        print '<td class="center' . $cell_annule . '">' . dolipointage_section_label($ev->section) . '</td>';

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
        } else {
            // DEUX FAITS DIFFÉRENTS, DEUX PASTILLES — et non un « sinon ».
            // Un pointage peut être à la fois une double entrée et un badgeage
            // un jour de congé. Faire de la seconde une branche de la première
            // masquerait l'une des deux, et ce serait au hasard de l'ordre.
            $rien_a_signaler = true;

            if ($non_prevu !== null) {
                // Rouge PLEIN, et le libellé nomme le cas — « Arrêt maladie »
                // plutôt que la catégorie. Le mot doit dire ce qui s'est passé.
                //
                // Premier essai : texte rouge sur fond pâle. À l'écran, sur un
                // mois entier, il se lisait MOINS FORT que la pastille « OK »,
                // qui est verte pleine — l'alerte était plus discrète que
                // « tout va bien ». Toutes les pastilles de cette colonne sont
                // pleines ; celle-ci doit l'être aussi, sans quoi « en rouge
                // gras » est respecté à la lettre et manqué en pratique.
                print '<span class="badge" style="background:#b91c1c;color:#fff;font-weight:700;"'
                    . ' title="' . dol_escape_htmltag('Pointage un jour non prévu au planning — ' . $non_prevu['libelle']) . '">'
                    . dol_escape_htmltag($non_prevu['libelle']) . '</span>';
                $rien_a_signaler = false;
            }

            if ($ev->is_anomaly) {
                // Les six valeurs que le code peut écrire, et rien de plus :
                // DOUBLE_IN, NO_IN, HEURE_INCOHERENTE, RETARD,
                // SECTION_MANQUANTE, SORTIE_MANQUANTE.
                //
                // La dernière manquait, et le repli affichait la constante
                // brute : une pastille « SORTIE_MANQUANTE » en majuscules au
                // milieu de libellés français, sur l'anomalie la plus coûteuse
                // de toutes — une journée sans heure de fin. Le libellé repris
                // est celui que la classe envoie déjà dans le message au
                // responsable, pour qu'il lise le même mot aux deux endroits.
                $labels = [
                    'DOUBLE_IN'         => 'Double entrée',
                    'NO_IN'             => 'Sans entrée',
                    'HEURE_INCOHERENTE' => 'Heure incohérente',
                    'RETARD'            => 'Retard',
                    'SECTION_MANQUANTE' => 'Section manquante',
                    'SORTIE_MANQUANTE'  => 'Sortie manquante',
                ];
                $anom_label = $labels[$ev->anomaly_type] ?? $ev->anomaly_type;
                if (!$rien_a_signaler) { print ' '; }
                print '<span class="badge badge-danger" title="' . dol_escape_htmltag($anom_label) . '">' . $anom_label . '</span>';
                $rien_a_signaler = false;
            }

            if ($rien_a_signaler) {
                print '<span class="badge badge-success">OK</span>';
            }
        }
        print '</td>';

        // IP, et l'appareil sous elle.
        //
        // Aucune interprétation : on montre ce qui a été enregistré, tronqué
        // pour la mise en page et complet en infobulle. Décider à la place du
        // lecteur — « pointeuse », « téléphone » — reviendrait à déduire d'une
        // chaîne que n'importe qui peut écrire.
        // L'ORIGINE N'EST PAS ANNULÉE NON PLUS. « correction_manuelle » dit
        // d'où vient la ligne — un fait, pas une valeur qui aurait cessé
        // d'être vraie. Elle reste donc lisible, et l'underscore de la valeur
        // stockée ne se lit pas à l'écran : un espace suffit, la base ne
        // change pas.
        $origine_txt = $ev->ip_address ?: '—';
        if ($origine_txt === 'correction_manuelle') {
            $origine_txt = 'correction manuelle';
        }
        print '<td class="center"><small class="opacitymedium">' . dol_escape_htmltag($origine_txt) . '</small>';
        if (!empty($ev->user_agent)) {
            print '<br><small class="opacitymedium" style="font-size:10px"'
                . ' title="' . dol_escape_htmltag($ev->user_agent) . '">'
                . dol_escape_htmltag(dol_trunc($ev->user_agent, 22)) . '</small>';
        }
        print '</td>';

        // Le mois de CE pointage est-il clos ? Pure arithmétique de dates,
        // aucune requête : tenable même sur les 3 000 lignes du plafond.
        // $ymd_ev est calculée en tête de boucle.
        $ev_clos  = ($ymd_ev !== '' && !dolipointage_mois_ouvert($ymd_ev));
        $ev_ctx   = 'null';
        if ($ev_clos) {
            $mc = dp411_mois_clos_texte($ymd_ev);
            $ev_ctx = '{mois:\'' . dol_escape_js($mc['mois']) . '\',ferme:\'' . dol_escape_js($mc['ferme']) . '\'}';
        }

        // Actions
        print '<td class="center">';
        if ($ev->deleted && $user->hasRight('dolipointage', 'corriger')) {
            if ($ev_clos) {
                // Mois clos : la restauration passe par une fenêtre, parce
                // qu'elle exige un motif — c'est le seul des trois gestes qui
                // AJOUTE des heures, et il n'en demandait aucun.
                print '<a href="#" class="butAction" style="font-size:12px;padding:4px 8px;"'
                    . ' onclick="openRestauration(' . (int) $ev->rowid . ',\'' . dol_escape_js($nom) . '\','
                    . $ev_ctx . '); return false;">Restaurer</a>';
            } else {
                print '<a href="?action=restaurer&token=' . newToken() . '&eventid=' . (int) $ev->rowid
                    . '&filter_user=' . (int) $filter_user
                    . '&filter_scope=' . dol_escape_htmltag($filter_scope)
                    . '&filter_date=' . dol_escape_htmltag($filter_date) . '"'
                    . ' class="butAction" style="font-size:12px;padding:4px 8px;"'
                    . ' onclick="return confirm(\'Restaurer ce pointage ? Il comptera de nouveau dans les heures.\');">'
                    . 'Restaurer</a>';
            }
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
                . '\'' . dol_escape_js($nom) . '\',' . $ev_ctx . ','
                . '\'' . dol_escape_js($ev->section) . '\'); return false;">'
                . 'Corriger</a>';
            print '<a href="#" class="butActionDelete" style="font-size:12px;padding:4px 8px;margin-left:4px;"'
                . ' onclick="openSuppression(' . (int) $ev->rowid . ',\'' . dol_escape_js($nom) . '\','
                . '\'' . dol_escape_js(empty($ev->pointage_dt) ? '—' : dol_print_date($ts, 'hour')) . '\','
                . $ev_ctx . '); return false;">'
                . 'Supprimer</a>';
        }
        // La note s'affiche dès qu'elle existe, supprimée ou non : depuis le
        // 4.11, une restauration en dérogation y écrit son histoire, et la
        // ligne n'est alors plus supprimée.
        // LA NOTE COMPLÈTE EN INFOBULLE, et pas seulement ses 40 premiers
        // caractères. La trace d'une dérogation est ajoutée À LA FIN du
        // motif — « … — DÉROGATION MOIS CLOS (Juillet 2026) — Prénom Nom,
        // 03/09/2026 21:14 » — donc la troncature coupait exactement la
        // partie qui compte. Relevé à la recette du 4.11 : la trace était
        // écrite en base et illisible à l'écran, ce qui revient à ne pas
        // l'avoir. Le texte visible reste court pour la mise en page ; le
        // titre porte l'intégralité.
        // LA NOTE N'EST NI BARREE NI ATTENUEE — 4.37.f.
        //
        // Le style de la ligne (opacite 45 %, texte barre) descend sur tout
        // son contenu. Le pointage est annule, donc le barrer se justifie ;
        // mais la note, elle, n'est pas annulee : c'est la seule chose vraie
        // de la ligne, elle dit pourquoi et par qui. Rayer l'explication
        // d'une suppression, c'est barrer le message avec le messager. Et
        // l'illisibilite se cumulait : opacitymedium multipliait sa propre
        // transparence avec celle de la ligne, faisant de la note l'element
        // le moins lisible de tous, alors que c'est le seul qu'on vienne y
        // lire.
        //
        // Le « text-decoration:none » qui figurait ici n'a jamais rien pu
        // effacer — voir le commentaire du style de ligne. Ce qui rend le
        // motif lisible, c'est que la ligne ne porte plus le barré.
        if ($ev->deletion_note) {
            print '<span style="font-size:11px;display:block;margin-top:2px;color:#5a5a5a;"'
                . ' title="' . dol_escape_htmltag($ev->deletion_note) . '">'
                . dol_escape_htmltag(dol_trunc($ev->deletion_note, 40)) . '</span>';
        }
        if ($ev->corrected && $ev->correction_note) {
            print '<span style="font-size:11px;display:block;margin-top:2px;color:#5a5a5a;"'
                . ' title="' . dol_escape_htmltag($ev->correction_note) . '">'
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

// Section — D-11. Elle porte l'appariement des sessions : une sortie ne
// trouve son entrée que dans SA section. La laisser hors du formulaire
// rendait certaines journées irréparables autrement qu'en SQL.
print '<tr><td><b>Section</b></td><td>';
print '<select name="nouvelle_section" id="modal-section" class="flat minwidth150">';
print '<option value="UNIQUE">Journée</option>';
print '<option value="MATIN">Matin</option>';
print '<option value="APREM">Après-midi</option>';
print '</select>';
print '<div class="opacitymedium" style="font-size:11px;margin-top:4px;">'
    . 'Une entrée et sa sortie doivent porter la même section.</div>';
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

// Avertissement de mois clos — masqué tant que la ligne visée n'en relève pas
print '<div id="corr-clos" style="display:none;margin-top:14px;padding:12px 14px;border-radius:8px;'
    . 'background:#fdf3f2;border:1px solid #e6b3ad;font-size:13px;line-height:1.55;color:#7a2018;">';
print '<div id="corr-clos-txt"></div>';
print '<label style="display:block;margin-top:10px;font-weight:600;">'
    . '<input type="checkbox" name="deroger" value="1" id="corr-deroger"> Corriger quand même</label>';
print '<div style="margin-top:4px;font-size:12px;opacity:.85;">'
    . 'Votre nom et la date seront inscrits dans le motif, de façon définitive.</div>';
print '</div>';

print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeCorrection()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotif()">Enregistrer la correction</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

// ── Modal d'ajout manuel — B-17 ──────────────────────────────────────
if ($user->hasRight('dolipointage', 'corriger')) {
    $emp_ajout = dp17_liste_perimetre($db);

    print '<div id="modal-ajout" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
        . 'background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;">';
    print '<div style="background:#fff;border-radius:16px;padding:28px;max-width:480px;width:90%;margin:20px;">';
    print '<h3 style="margin-bottom:6px;color:#1B3A6B;">Ajouter un pointage</h3>';
    print '<div class="opacitymedium" style="font-size:12px;margin-bottom:14px;line-height:1.5;">'
        . 'Pour une heure que la pointeuse n\'a pas enregistrée : panne, oubli. Pour changer'
        . ' l\'heure d\'un pointage existant, utilisez « Corriger » sur sa ligne.</div>';

    print '<form id="formAjout" method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="ajouter">';
    print '<input type="hidden" name="filter_user" value="' . (int) $filter_user . '">';
    print '<input type="hidden" name="filter_date" value="' . dol_escape_htmltag($filter_date) . '">';
    print '<input type="hidden" name="filter_scope" value="' . dol_escape_htmltag($filter_scope) . '">';

    print '<table class="border centpercent">';

    print '<tr><td style="width:40%"><b>Salarié</b></td><td>';
    print '<select name="ajout_user" id="ajout-user" class="flat minwidth150">';
    print '<option value="0">— Choisir —</option>';
    foreach ($emp_ajout as $uid_a => $nom_a) {
        print '<option value="' . (int) $uid_a . '"' . ((int) $filter_user === (int) $uid_a ? ' selected' : '') . '>'
            . dol_escape_htmltag($nom_a) . '</option>';
    }
    print '</select>';
    print '</td></tr>';

    print '<tr><td><b>Type de pointage</b></td><td>';
    print '<select name="ajout_type" id="ajout-type" class="flat minwidth150">';
    print '<option value="IN">Entrée</option>';
    print '<option value="OUT">Sortie</option>';
    print '</select>';
    print '</td></tr>';

    print '<tr><td><b>Section</b></td><td>';
    print '<select name="ajout_section" id="ajout-section" class="flat minwidth150">';
    print '<option value="MATIN">Matin</option>';
    print '<option value="APREM">Après-midi</option>';
    print '<option value="UNIQUE">Journée</option>';
    print '</select>';
    print '<div class="opacitymedium" style="font-size:11px;margin-top:4px;">'
        . 'Une entrée et sa sortie doivent porter la même section.</div>';
    print '</td></tr>';

    // Aucune heure préremplie : une valeur par défaut serait enregistrée par
    // mégarde — le piège déjà corrigé dans la fenêtre de correction (24/08).
    print '<tr><td><b>Date et heure</b></td><td>';
    print '<input type="datetime-local" name="ajout_dt" id="ajout-dt" class="flat" style="width:200px"'
        . ' max="' . dol_print_date(dol_now(), '%Y-%m-%dT%H:%M') . '">';
    print '</td></tr>';

    print '<tr><td><b>Motif <span style="color:red">*</span></b></td><td>';
    print '<input type="text" name="motif" id="ajout-motif" class="flat minwidth200"'
        . ' placeholder="Ex : pointeuse en panne le matin" maxlength="500">';
    print '</td></tr>';

    print '</table>';

    // Aujourd'hui : l'ajout entre dans la séquence de la pointeuse.
    print '<div id="ajout-jour" style="display:none;margin-top:14px;padding:10px 14px;border-radius:8px;'
        . 'background:#eef3fb;border:1px solid #ccd9ee;font-size:12px;line-height:1.5;color:#1B3A6B;">'
        . 'Ce pointage est d\'aujourd\'hui : le prochain badge de ce salarié en tiendra compte.'
        . ' Une entrée ajoutée ce matin fera proposer une sortie au badge suivant.</div>';

    // Mois clos : le même avertissement et la même case que la correction.
    print '<div id="ajout-clos" style="display:none;margin-top:14px;padding:12px 14px;border-radius:8px;'
        . 'background:#fdf3f2;border:1px solid #e6b3ad;font-size:13px;line-height:1.55;color:#7a2018;">';
    print '<div id="ajout-clos-txt"></div>';
    print '<label style="display:block;margin-top:10px;font-weight:600;">'
        . '<input type="checkbox" name="deroger" value="1" id="ajout-deroger"> Ajouter quand même</label>';
    print '<div style="margin-top:4px;font-size:12px;opacity:.85;">'
        . 'Votre nom et la date seront inscrits dans le motif, de façon définitive.</div>';
    print '</div>';

    print '<br>';
    print '<div style="text-align:right;">';
    print '<button type="button" onclick="closeAjout()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
    print '<button type="submit" class="button button-save" onclick="return checkAjout()">Ajouter le pointage</button>';
    print '</div>';
    print '</form>';
    print '</div>';
    print '</div>';
}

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

print '<div id="suppr-clos" style="display:none;margin-top:14px;padding:12px 14px;border-radius:8px;'
    . 'background:#fdf3f2;border:1px solid #e6b3ad;font-size:13px;line-height:1.55;color:#7a2018;">';
print '<div id="suppr-clos-txt"></div>';
print '<label style="display:block;margin-top:10px;font-weight:600;">'
    . '<input type="checkbox" name="deroger" value="1" id="suppr-deroger"> Supprimer quand même</label>';
print '<div style="margin-top:4px;font-size:12px;opacity:.85;">'
    . 'Votre nom et la date seront inscrits dans le motif, de façon définitive.</div>';
print '</div>';

print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeSuppression()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotifSuppression()">Supprimer le pointage</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

// ── Modal de restauration — MOIS CLOS UNIQUEMENT ──────────────────────
// Sur un mois ouvert, restaurer reste un simple lien : c'est l'annulation
// d'une erreur. Sur un mois clos, c'est l'ajout d'heures à une période déjà
// arrêtée, et le motif devient obligatoire.
print '<div id="modal-restauration" style="display:none;position:fixed;top:0;left:0;width:100%;height:100%;'
    . 'background:rgba(0,0,0,.6);z-index:9999;align-items:center;justify-content:center;">';
print '<div style="background:#fff;border-radius:16px;padding:28px;max-width:460px;width:90%;margin:20px;">';
print '<h3 id="rest-title" style="margin-bottom:8px;color:#7a2018;">Restaurer un pointage</h3>';

print '<form id="formRestauration" method="POST" action="' . $_SERVER['PHP_SELF'] . '">';
print '<input type="hidden" name="token"        value="' . newToken() . '">';
print '<input type="hidden" name="action"       value="restaurer">';
print '<input type="hidden" name="eventid"      id="rest-eventid" value="">';
print '<input type="hidden" name="deroger"      value="1">';
print '<input type="hidden" name="filter_user"  value="' . (int) $filter_user . '">';
print '<input type="hidden" name="filter_date"  value="' . dol_escape_htmltag($filter_date) . '">';
print '<input type="hidden" name="filter_scope" value="' . dol_escape_htmltag($filter_scope) . '">';

print '<div style="margin-bottom:14px;padding:12px 14px;border-radius:8px;'
    . 'background:#fdf3f2;border:1px solid #e6b3ad;font-size:13px;line-height:1.55;color:#7a2018;">';
print '<div id="rest-clos-txt"></div>';
print '</div>';

print '<table class="border centpercent">';
print '<tr><td style="width:40%"><b>Motif <span style="color:red">*</span></b></td><td>';
print '<input type="text" name="motif_restauration" id="rest-motif" class="flat minwidth200"'
    . ' placeholder="Ex: supprimé par erreur, heures réellement travaillées…" maxlength="500">';
print '</td></tr>';
print '</table>';
print '<div style="margin-top:6px;font-size:12px;color:#666;">'
    . 'Ce motif, votre nom et la date resteront attachés à ce pointage.</div>';

print '<br>';
print '<div style="text-align:right;">';
print '<button type="button" onclick="closeRestauration()" class="button button-cancel" style="margin-right:8px;">Annuler</button>';
print '<button type="submit" class="button button-save" onclick="return checkMotifRestauration()">Restaurer quand même</button>';
print '</div>';
print '</form>';
print '</div>';
print '</div>';

llxFooter();
$db->close();
?>
<?php
// Premier jour encore ouvert à l'écriture : le 1er du mois précédent pendant
// le délai de grâce, sinon le 1er du mois en cours. Calculé par la même
// fonction que le serveur, pour que la fenêtre et le refus disent la même chose.
$dp17_mois_prec = date('Y-m-01', strtotime('first day of last month', dol_now()));
$dp17_premier   = dolipointage_mois_ouvert($dp17_mois_prec) ? $dp17_mois_prec : date('Y-m-01', dol_now());
?>
<script>
// Contexte « mois clos » de la ligne visée, ou null. Il vient du serveur,
// qui seul connaît la règle et le délai de grâce.
var dpClos = null;

// Le mois d'une date saisie dans le formulaire, pour dire à l'utilisateur
// qu'il déplace le pointage d'un mois vers un autre — la correction porte
// deux dates, et c'est le piège du 4.11.
var DP_MOIS = ['janvier','février','mars','avril','mai','juin','juillet',
               'août','septembre','octobre','novembre','décembre'];
function dpMoisDe(v) {
    if (!v || v.length < 7) return null;
    var a = parseInt(v.substr(0, 4), 10), m = parseInt(v.substr(5, 2), 10);
    if (!a || !m) return null;
    return DP_MOIS[m - 1] + ' ' + a;
}
function dpRafraichirCorr() {
    if (!dpClos) return;
    var t = dpClos.mois + ' est clos depuis le ' + dpClos.ferme + '. ';
    var actuel = dpClos.mois;
    var vise   = dpMoisDe(document.getElementById('modal-dt').value);
    // Comparaison insensible à la casse : le serveur écrit « Juillet 2026 »
    // — dol_print_date('%B') capitalise selon la locale — et ce script écrit
    // « juillet 2026 ». Comparées telles quelles, elles diffèrent toujours,
    // et la fenêtre annonçait un déplacement « de Juillet 2026 vers juillet
    // 2026 », donc deux récapitulatifs là où il n'y en a qu'un. Relevé à la
    // recette du 03/09/2026 : le serveur, lui, compare les dates ISO et
    // refusait avec le bon texte.
    if (vise && vise.toLowerCase() !== actuel.toLowerCase()) {
        t += 'Cette correction déplace le pointage de ' + actuel + ' vers ' + vise
           + ' : les deux récapitulatifs changeront.';
    } else {
        t += 'Le récapitulatif de ce mois changera immédiatement — s\'il a été imprimé '
           + 'ou signé, il cessera d\'être exact.';
    }
    document.getElementById('corr-clos-txt').textContent = t;
}

function openCorrection(id, date, type, nom, clos, section) {
    document.getElementById('modal-eventid').value = id;
    document.getElementById('modal-title').textContent = 'Corriger le pointage de ' + nom;
    document.getElementById('modal-type').value = type;
    // La section du pointage visé, transmise par le serveur. Préremplie et non
    // devinée : la déduire de l'heure rejouerait le défaut qu'on corrige.
    document.getElementById('modal-section').value = section;
    dpClos = clos || null;
    document.getElementById('corr-clos').style.display = dpClos ? 'block' : 'none';
    document.getElementById('corr-deroger').checked = false;
    // Horodatage du pointage corrigé, transmis complet par le serveur. Ne
    // JAMAIS y substituer l'heure du navigateur : corriger un motif se ferait
    // alors au prix d'un déplacement silencieux du pointage.
    document.getElementById('modal-dt').value = date;
    document.getElementById('modal-motif').value = '';
    dpRafraichirCorr();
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

function openSuppression(id, nom, heure, clos) {
    document.getElementById('suppr-eventid').value = id;
    document.getElementById('suppr-title').textContent = 'Supprimer le pointage de ' + nom + ' (' + heure + ')';
    document.getElementById('suppr-motif').value = '';
    document.getElementById('suppr-deroger').checked = false;
    document.getElementById('suppr-clos').style.display = clos ? 'block' : 'none';
    if (clos) {
        document.getElementById('suppr-clos-txt').textContent =
            clos.mois + ' est clos depuis le ' + clos.ferme + '. '
            + 'Supprimer ce pointage retirera des heures d\'un mois déjà arrêté, et le '
            + 'récapitulatif changera immédiatement — s\'il a été imprimé ou signé, il '
            + 'cessera d\'être exact.';
    }
    var modal = document.getElementById('modal-suppression');
    modal.style.display = 'flex';
    setTimeout(function(){ document.getElementById('suppr-motif').focus(); }, 100);
}

function openRestauration(id, nom, clos) {
    document.getElementById('rest-eventid').value = id;
    document.getElementById('rest-title').textContent = 'Restaurer le pointage de ' + nom;
    document.getElementById('rest-motif').value = '';
    document.getElementById('rest-clos-txt').textContent =
        clos.mois + ' est clos depuis le ' + clos.ferme + '. '
        + 'Restaurer ce pointage AJOUTERA des heures à un mois déjà arrêté.';
    var modal = document.getElementById('modal-restauration');
    modal.style.display = 'flex';
    setTimeout(function(){ document.getElementById('rest-motif').focus(); }, 100);
}
function closeRestauration() {
    document.getElementById('modal-restauration').style.display = 'none';
}
function checkMotifRestauration() {
    if (!document.getElementById('rest-motif').value.trim()) {
        alert('Le motif est obligatoire : ce pointage ajoutera des heures à un mois déjà arrêté.');
        return false;
    }
    return true;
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
document.getElementById('modal-restauration').addEventListener('click', function(e) {
    if (e.target === this) closeRestauration();
});
// L'avertissement suit la date saisie : changer le mois cible change ce que
// l'utilisateur lit, pendant qu'il le tape.
document.getElementById('modal-dt').addEventListener('input', dpRafraichirCorr);
document.getElementById('modal-dt').addEventListener('change', dpRafraichirCorr);

// ── B-17 — ajout manuel ────────────────────────────────────────────────
var DP17_PREMIER_OUVERT = '<?php print dol_escape_js($dp17_premier); ?>';
var DP17_AUJOURDHUI     = '<?php print dol_escape_js(dol_print_date(dol_now(), '%Y-%m-%d')); ?>';
function dpAjoutRafraichir() {
    var v = document.getElementById('ajout-dt').value;
    var jour = v ? v.substr(0, 10) : '';
    var clos = (jour !== '' && jour < DP17_PREMIER_OUVERT);
    document.getElementById('ajout-clos').style.display = clos ? 'block' : 'none';
    document.getElementById('ajout-jour').style.display = (jour === DP17_AUJOURDHUI) ? 'block' : 'none';
    if (clos) {
        document.getElementById('ajout-clos-txt').textContent = 'Ce pointage tombe en ' + dpMoisDe(v)
            + ', un mois clos. Le récapitulatif de ce mois changera immédiatement — s\'il a été'
            + ' imprimé ou signé, il cessera d\'être exact.';
    }
}
function openAjout() {
    document.getElementById('ajout-dt').value = '';
    document.getElementById('ajout-motif').value = '';
    document.getElementById('ajout-deroger').checked = false;
    dpAjoutRafraichir();
    document.getElementById('modal-ajout').style.display = 'flex';
}
function closeAjout() {
    document.getElementById('modal-ajout').style.display = 'none';
}
function checkAjout() {
    if (document.getElementById('ajout-user').value === '0') {
        alert('Choisissez le salarié.');
        return false;
    }
    if (!document.getElementById('ajout-dt').value) {
        alert('La date et l\'heure sont obligatoires.');
        return false;
    }
    if (!document.getElementById('ajout-motif').value.trim()) {
        alert('Le motif est obligatoire.');
        return false;
    }
    return true;
}
// La fenêtre n'existe que pour qui peut corriger : le script ne doit pas
// échouer pour les autres.
if (document.getElementById('modal-ajout')) {
    document.getElementById('ajout-dt').addEventListener('input', dpAjoutRafraichir);
    document.getElementById('ajout-dt').addEventListener('change', dpAjoutRafraichir);
    document.getElementById('modal-ajout').addEventListener('click', function(e) {
        if (e.target === this) closeAjout();
    });
}
</script>