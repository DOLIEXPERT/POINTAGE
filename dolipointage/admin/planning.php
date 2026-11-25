<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Planning prévisionnel par employé — DOLIPOINTAGE
 *
 * Deux modes sur la même page :
 *   - sans fk_user : liste des employés, synthèse hebdomadaire, accès à la saisie
 *   - avec fk_user : grille 7 jours x 2 créneaux, pour les deux scénarios
 *
 * Modèle : une ligne de llx_dolipointage_planning = un créneau.
 *          Un jour de repos n'a AUCUNE ligne.
 *
 * Droit requis : parametrer_employes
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

$action         = GETPOST('action', 'aZ09');
$fk_user_target = GETPOST('fk_user', 'int');

$SCENARIOS = [
    'NORMAL'  => 'Planning normal',
    'DEGRADE' => 'Conditions anormales',
];
$JOURS = dolipointage_jours_fr();

// ─────────────────────────────────────────────────────────────────────
// EMPLOYÉS — sert au contrôle des actions ET à l'affichage
// ─────────────────────────────────────────────────────────────────────
$list_users = [];
$sql_users = "SELECT u.rowid, u.firstname, u.lastname, u.login, c.concerne_pointage"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
    . " WHERE u.statut = 1 AND u.employee = 1"
    . " AND u.entity IN (0, " . (int) $conf->entity . ")"
    . " ORDER BY u.lastname ASC, u.firstname ASC";

$resql = $db->query($sql_users);
if ($resql) {
    while ($o = $db->fetch_object($resql)) {
        $list_users[(int) $o->rowid] = [
            'nom'      => trim($o->firstname . ' ' . $o->lastname) ?: $o->login,
            'login'    => $o->login,
            // Pas encore de ligne de configuration => concerné par défaut
            'concerne' => ($o->concerne_pointage === null) ? 1 : (int) $o->concerne_pointage,
        ];
    }
    $db->free($resql);
}

// ─────────────────────────────────────────────────────────────────────
// ENREGISTREMENT
//
// Les deux scénarios sont postés ensemble : ils forment UNE VERSION, c'est-
// à-dire les horaires de cet employé tels que décidés à une date.
//
// ⚠ UNE VERSION ENREGISTRÉE PAR CET ÉCRAN PORTE DONC TOUJOURS LES DEUX
// RÉGIMES — normal et conditions anormales. Seule une insertion faite à la
// main en base peut n'en porter qu'un.
//
// La conséquence se voit au comptage : une version créée ici compte autant
// de lignes que la grille en contient au total, pas seulement celles du
// régime qu'on croyait modifier. Relevé le 02/09 à la recette, en annonçant
// dix lignes à supprimer là où il y en avait dix-neuf.
//
// DEUX GESTES, ET ILS NE SE VALENT PAS — constat 5.0 :
//
//   « nouvelle »  les horaires changent à partir d'une date. L'ancienne
//                 version reste vraie pour sa période, et le passé ne
//                 bouge pas. C'est le cas normal.
//   « corriger »  la version en cours était fausse à sa saisie. On la
//                 réécrit — donc on réécrit la période qu'elle couvre,
//                 ce qui n'est permis que dans un mois ouvert.
//
// Avant le versionnement, « modifier » faisait les deux à la fois sans
// que rien ne les distingue : c'était le défaut.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'save' && $fk_user_target > 0) {
    if (!isset($list_users[$fk_user_target])) {
        setEventMessages('Employé introuvable ou inactif.', null, 'errors');
    } else {
        $error = 0;
        $rows  = [];

        // ── La version visée ─────────────────────────────────────────
        $version_mode    = (GETPOST('version_mode', 'aZ09') === 'corriger') ? 'corriger' : 'nouvelle';
        $version_courante = dolipointage_planning_version_a_la_date(
            $db, $fk_user_target, dol_print_date(dol_now(), '%Y-%m-%d')
        );

        if ($version_mode === 'corriger') {
            // On réécrit LA VERSION QUI ÉTAIT À L'ÉCRAN, et non « celle en
            // vigueur ». Les deux coïncident le plus souvent, mais pas quand
            // on modifie des horaires programmés pour plus tard : viser la
            // version en vigueur écraserait alors ceux d'aujourd'hui, en
            // enregistrant des horaires qu'on croyait futurs.
            $version_cible = trim((string) GETPOST('version_editee', 'alphanohtml'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $version_cible)) {
                $version_cible = $version_courante;
            }
            if ($version_cible === null) {
                $error++;
                setEventMessages('Aucun horaire à corriger : cet employé n\'en a pas encore.', null, 'errors');
            }
        } else {
            $version_cible = trim((string) GETPOST('version_date', 'alphanohtml'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $version_cible)
                || !dol_stringtotime($version_cible)) {
                $error++;
                setEventMessages('Date de prise d\'effet invalide.', null, 'errors');
            }
        }

        // ── Le mois clos, et la dérogation ───────────────────────────
        //
        // Même règle que pour la suppression d'un pointage et l'écriture
        // d'une justification : mois en cours ouvert, cinq jours de grâce,
        // mois passés fermés. Une seule règle, trois usages.
        //
        // Écrire dans un mois clos change des heures déjà arrêtées — d'où
        // la dérogation, réservée à l'administrateur, avertie et tracée.
        $deroge = ((int) GETPOST('deroger', 'int') === 1)
            && $user->hasRight('dolipointage', 'administrer');

        if (!$error && !dolipointage_mois_ouvert($version_cible) && !$deroge) {
            $error++;
            setEventMessages(
                ($version_mode === 'corriger')
                    ? 'Les horaires en vigueur ont pris effet le '
                        . dol_print_date(dol_stringtotime($version_cible), 'day')
                        . ', dans un mois désormais clos. Les corriger changerait des heures'
                        . ' déjà arrêtées. Créez plutôt une nouvelle version à partir d\'une'
                        . ' date du mois en cours.'
                    : 'Cette date appartient à un mois clos. Un horaire ne peut pas prendre'
                        . ' effet rétroactivement sur des heures déjà arrêtées.',
                null, 'errors'
            );
        }

        // Une version ne peut pas naître avant la précédente : ce serait
        // réécrire l'ordre du temps, et la lecture prend la plus récente
        // qui précède le jour — une version antérieure serait ignorée.
        if (!$error && $version_mode === 'nouvelle' && $version_courante !== null
            && $version_cible < $version_courante) {
            $error++;
            setEventMessages('Cette date précède les horaires en vigueur, qui ont pris effet le '
                . dol_print_date(dol_stringtotime($version_courante), 'day') . '.', null, 'errors');
        }

        foreach (array_keys($SCENARIOS) as $sc) {
            for ($j = 1; $j <= 7; $j++) {
                $creneaux = [];

                for ($o = 1; $o <= 2; $o++) {
                    $d = trim((string) GETPOST('deb_' . $sc . '_' . $j . '_' . $o, 'alphanohtml'));
                    $f = trim((string) GETPOST('fin_' . $sc . '_' . $j . '_' . $o, 'alphanohtml'));

                    // Les deux champs vides : créneau non saisi, aucune ligne créée
                    if ($d === '' && $f === '') { continue; }

                    if (!preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $d)
                     || !preg_match('/^([01][0-9]|2[0-3]):[0-5][0-9]$/', $f)) {
                        $error++;
                        setEventMessages($SCENARIOS[$sc] . ' — ' . $JOURS[$j]
                            . ' : créneau incomplet, le début et la fin sont tous deux requis.', null, 'errors');
                        continue;
                    }
                    if ($f <= $d) {
                        $error++;
                        setEventMessages($SCENARIOS[$sc] . ' — ' . $JOURS[$j]
                            . ' : la fin (' . $f . ') doit suivre le début (' . $d . ').'
                            . ' Un créneau ne peut pas franchir minuit.', null, 'errors');
                        continue;
                    }

                    $creneaux[] = ['debut' => $d, 'fin' => $f];
                }

                if (count($creneaux) === 2 && $creneaux[1]['debut'] < $creneaux[0]['fin']) {
                    $error++;
                    setEventMessages($SCENARIOS[$sc] . ' — ' . $JOURS[$j]
                        . ' : les deux créneaux se chevauchent.', null, 'errors');
                    continue;
                }

                // Renumérotation : si seul le second créneau est saisi, il devient le premier
                foreach ($creneaux as $i => $c) {
                    $rows[] = [
                        'scenario' => $sc,
                        'jour'     => $j,
                        'ordre'    => $i + 1,
                        'debut'    => $c['debut'],
                        'fin'      => $c['fin'],
                    ];
                }
            }
        }

        // ── UN FORMULAIRE VIDE N'EST PAS UN ENREGISTREMENT ───────────
        //
        // Sans ce contrôle, vider les champs puis enregistrer supprimait le
        // planning : le DELETE de la version partait, aucune ligne ne le
        // suivait, la transaction était validée, et l'écran annonçait
        // « Planning enregistré — 0 créneau ». Un message de succès, pour un
        // effacement.
        //
        // Ce qui disparaissait alors ne se voyait pas tout de suite : l'employé
        // retombait sur la durée forfaitaire — 480 minutes au lieu de ses
        // horaires réels — et PLUS AUCUN RETARD N'ÉTAIT DÉTECTÉ, puisque le
        // moteur ne juge personne contre une heure que personne n'a convenue
        // (SEC-20). Deux effets sur le chemin de la paie, sans un mot.
        //
        // Or vider un formulaire pour reprendre une saisie est le geste le plus
        // naturel qui soit, et quatre personnes chez le client ont le droit
        // d'ouvrir cet écran.
        //
        // Le refus est SANS DÉROGATION, volontairement. Supprimer les horaires
        // d'un employé est une décision qui pèse sur sa paie : elle mérite une
        // action qui le dise, pas un formulaire qu'on a vidé. Cette action
        // viendra avec le bouton de suppression du constat 4.34 — même écran,
        // même lot. D'ici là, la voie reste le SQL, et c'est assumé.
        // Le refus se répare de lui-même : l'affichage relit le planning en base
        // (dolipointage_planning_fetch, plus bas), donc les champs vidés
        // disparaissent et les horaires réels reviennent à l'écran. Le message
        // le dit, pour qu'on ne croie pas avoir perdu la saisie.
        if (!$error && empty($rows)) {
            $error++;
            setEventMessages(
                'Aucun horaire saisi. Enregistrer ainsi supprimerait les horaires de cet'
                . ' employé : il retomberait sur la durée forfaitaire et ne serait plus'
                . ' déclaré en retard. Rien n\'a été modifié — ses horaires actuels sont'
                . ' réaffichés ci-dessous. Si cet employé ne doit plus être suivi,'
                . ' décochez « concerné par le pointage » et laissez ses horaires en place.',
                null, 'errors'
            );
        }

        if (!$error) {
            $concerne = GETPOST('concerne_pointage', 'int') ? 1 : 0;
            $now_sql  = $db->idate(dol_now());

            $db->begin();

            // ⚠ LA LIGNE LA PLUS DANGEREUSE DE CET ÉCRAN.
            //
            // Sans « AND date_debut », ce DELETE efface TOUT L'HISTORIQUE de
            // l'employé à chaque enregistrement — toutes ses versions, y
            // compris celles qui décrivent des mois déjà payés. Le
            // versionnement serait alors pire que le défaut qu'il corrige :
            // il donnerait l'apparence d'un passé conservé, et l'effacerait
            // au premier clic sur Enregistrer.
            //
            // Et ça ne se verrait qu'après coup, sur un récapitulatif
            // régénéré des semaines plus tard.
            //
            // La restriction porte sur LA SEULE VERSION VISÉE : celle qu'on
            // corrige, ou celle qu'on crée — auquel cas le DELETE ne trouve
            // rien, ce qui est correct et voulu (il rend la réécriture
            // idempotente si l'enregistrement est rejoué).
            $ok = (bool) $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
                . " WHERE fk_user = " . (int) $fk_user_target
                . " AND entity = " . (int) $conf->entity
                . " AND date_debut = '" . $db->escape($version_cible) . "'");

            foreach ($rows as $r) {
                if (!$ok) { break; }
                $ok = (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_planning"
                    . " (entity, fk_user, scenario, jour_semaine, ordre,"
                    . "  heure_debut, heure_fin, date_debut, date_creation, fk_user_maj)"
                    . " VALUES ("
                    . (int) $conf->entity . ", " . (int) $fk_user_target . ","
                    . " '" . $db->escape($r['scenario']) . "', " . (int) $r['jour'] . ", " . (int) $r['ordre'] . ","
                    . " '" . $db->escape($r['debut']) . ":00', '" . $db->escape($r['fin']) . ":00',"
                    . " '" . $db->escape($version_cible) . "', '" . $now_sql . "', " . (int) $user->id . ")");
            }

            // Case « concerné par le pointage » — helper partagé avec la liste
            if ($ok) {
                $ok = dolipointage_user_config_set_perimetre($db, $fk_user_target, $concerne, $user->id);
            }

            if ($ok) {
                $db->commit();
                setEventMessages('Planning enregistré — ' . count($rows) . ' créneau'
                    . (count($rows) > 1 ? 'x' : '') . ' sur les deux scénarios.', null, 'mesgs');
                header('Location: ' . $_SERVER['PHP_SELF'] . '?fk_user=' . (int) $fk_user_target);
                exit;
            }

            $db->rollback();
            // L'erreur SQL part au journal, pas à l'écran.
            dol_syslog('dolipointage/admin/planning.php : echec enregistrement planning user '
                . (int) $fk_user_target . ' — ' . $db->lasterror(), LOG_ERR);
            setEventMessages('Erreur lors de l\'enregistrement. Aucune modification n\'a été appliquée.',
                null, 'errors');
        }
    }
}

// ─────────────────────────────────────────────────────────────────────
// ENREGISTREMENT DU PÉRIMÈTRE DEPUIS LA LISTE
// Ne touche QUE concerne_pointage : un enregistrement du périmètre ne doit
// jamais modifier un planning. D'où une action distincte de 'save'.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'save_perimetre') {
    $poste = GETPOST('concerne', 'array');
    $nb    = 0;
    $ok    = true;

    $db->begin();
    foreach ($list_users as $uid => $u) {
        $val = !empty($poste[$uid]) ? 1 : 0;
        if ($val === (int) $u['concerne']) {
            continue;   // inchangé, pas d'écriture inutile
        }
        $ok = dolipointage_user_config_set_perimetre($db, $uid, $val, $user->id);
        if (!$ok) { break; }
        $nb++;
    }

    if ($ok) {
        $db->commit();
        setEventMessages($nb > 0
            ? $nb . ' employé' . ($nb > 1 ? 's' : '') . ' mis à jour.'
            : 'Aucun changement à enregistrer.', null, 'mesgs');
    } else {
        $db->rollback();
        dol_syslog('dolipointage/admin/planning.php : echec enregistrement perimetre — '
            . $db->lasterror(), LOG_ERR);
        setEventMessages('Erreur lors de l\'enregistrement du périmètre.'
            . ' Aucune modification n\'a été appliquée.', null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// SUPPRESSION D'UNE PÉRIODE DE BASCULE
//
// Sous le droit 'corriger', comme la bascule elle-même : supprimer une
// période, c'est défaire un geste d'exploitation, pas configurer le module.
//
// PROVISOIRE — la suppression est PHYSIQUE, la trace disparaît donc
// définitivement. Une bascule qui pèse sur des heures de paie ne devrait pas
// être effaçable : cette action doit être remplacée par un marquage
// « annulée », qui suppose une colonne supplémentaire et donc un cycle
// d'étalon complet. Voir CONSTATS_SECURITE.md, SEC-18.
// ─────────────────────────────────────────────────────────────────────
// SUPPRESSION D'UNE VERSION D'HORAIRES — CONSTAT 4.34
//
// L'ecran savait creer une version et en corriger une, pas en supprimer une.
// Tant qu'il n'y avait qu'un planning par employe la question ne se posait
// pas ; le versionnement du 5.0 l'a creee.
//
// La date de prise d'effet se saisit a la main. Une faute de frappe — 2027 au
// lieu de 2026, le 15 au lieu du 5 — produit une version parfaitement valide
// qui appliquera des horaires faux a partir de cette date. L'ecran l'affichait,
// permettait de la corriger, et ne permettait pas de l'annuler : la seule voie
// etait une requete en base, que personne chez le client ne sait ecrire et dont
// une clause WHERE fautive efface l'historique complet d'un employe.
//
// UNIQUEMENT SUR UNE VERSION A VENIR. Jamais celle en vigueur, jamais une
// version remplacee : leurs heures sont calculees, et le passe ne se reecrit
// pas. Le controle est refait ici et ne se fie pas au bouton — quatre
// personnes chez le client peuvent atteindre cet ecran, et toutes sont
// administratrices.
//
// AUCUNE TRACE, ET C'EST ASSUME. Les deux traces posees cette semaine ont
// trouve un support existant : le badge pour le 4.29, le motif obligatoire
// pour le 4.11. Ici il n'y en a aucun — la ligne est physiquement supprimee,
// aucune colonne ne l'attend. Un cycle d'etalon sur trois instances pour un
// evenement qui ne detruit AUCUNE heure calculee serait disproportionne.
// C'est donc la confirmation qui porte le poids, et elle le dit. Si l'on y
// revient, ce sera avec SEC-18, dans un cycle commun.
// ─────────────────────────────────────────────────────────────────────
if ($action === 'supprimer_version' && $user->hasRight('dolipointage', 'parametrer_employes')) {
    $version_a_supprimer = trim((string) GETPOST('version', 'alphanohtml'));

    if (!isset($list_users[$fk_user_target])) {
        setEventMessages('Employé introuvable ou inactif.', null, 'errors');
    } elseif (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $version_a_supprimer)) {
        setEventMessages('Version introuvable.', null, 'errors');
    } else {
        $v_courante_supp = dolipointage_planning_version_a_la_date(
            $db, $fk_user_target, dol_print_date(dol_now(), '%Y-%m-%d')
        );

        // « A venir » se juge sur la version EN VIGUEUR, pas sur la date du
        // jour : la version en vigueur est la plus recente qui precede
        // aujourd'hui, donc tout ce qui lui est posterieur commence apres
        // aujourd'hui et n'a servi a calculer aucune journee.
        if ($v_courante_supp !== null && $version_a_supprimer <= $v_courante_supp) {
            setEventMessages('Ces horaires sont en vigueur, ou l\'ont été : ils ont servi à'
                . ' calculer des journées et ne peuvent pas être supprimés.'
                . ' Créez une nouvelle version si les horaires doivent changer.', null, 'errors');
        } elseif ($v_courante_supp === null) {
            setEventMessages('Ce sont les seuls horaires de cet employé : les supprimer le'
                . ' ferait retomber sur la durée forfaitaire. Décochez plutôt « concerné par'
                . ' le pointage » si vous ne voulez plus le suivre.', null, 'errors');
        } else {
            $nb = 0;
            $rc = $db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
                . " WHERE fk_user = " . (int) $fk_user_target
                . " AND entity = " . (int) $conf->entity
                . " AND date_debut = '" . $db->escape($version_a_supprimer) . "'");
            if ($rc) { $oc = $db->fetch_object($rc); $nb = (int) $oc->nb; $db->free($rc); }

            // La meme clause restreinte que l'enregistrement : fk_user, entity
            // ET date_debut. Sans le troisieme terme, c'est tout l'historique
            // de l'employe qui part.
            $ok = (bool) $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
                . " WHERE fk_user = " . (int) $fk_user_target
                . " AND entity = " . (int) $conf->entity
                . " AND date_debut = '" . $db->escape($version_a_supprimer) . "'");

            if ($ok) {
                setEventMessages('Horaires programmés pour le '
                    . dol_print_date(dol_stringtotime($version_a_supprimer), 'day')
                    . ' supprimés — ' . $nb . ' créneau' . ($nb > 1 ? 'x' : '')
                    . '. Aucune journée déjà calculée n\'est concernée.', null, 'mesgs');
            } else {
                setEventMessages('Erreur lors de la suppression. Rien n\'a été modifié.', null, 'errors');
            }
        }
    }

    header('Location: ' . $_SERVER['PHP_SELF'] . '?fk_user=' . (int) $fk_user_target);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
if ($action === 'supprimer_periode' && $user->hasRight('dolipointage', 'corriger')) {
    $periodeid = GETPOST('periodeid', 'int');

    $periode = null;
    if ($periodeid > 0) {
        $rp = $db->query("SELECT rowid, date_debut, date_fin FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
            . " WHERE rowid = " . (int) $periodeid
            . " AND entity = " . (int) $conf->entity
            . " AND fk_user IS NULL LIMIT 1");
        if ($rp && $db->num_rows($rp) > 0) { $periode = $db->fetch_object($rp); }
        if ($rp) { $db->free($rp); }
    }

    if ($periode === null) {
        setEventMessages('Période introuvable.', null, 'errors');
    } elseif ($db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE rowid = " . (int) $periode->rowid
        . " AND entity = " . (int) $conf->entity)) {
        // Trace minimale, faute de journal d'audit dans le module.
        dol_syslog('dolipointage : suppression de la periode de bascule ' . (int) $periode->rowid
            . ' (' . $periode->date_debut . ' -> ' . ($periode->date_fin ?: 'en cours') . ')'
            . ' par l utilisateur ' . (int) $user->id, LOG_WARNING);
        setEventMessages('Période supprimée. Les journées concernées sont désormais'
            . ' recalculées sur le planning normal.', null, 'mesgs');
    } else {
        dol_syslog('dolipointage/admin/planning.php : echec suppression periode — '
            . $db->lasterror(), LOG_ERR);
        setEventMessages('Erreur lors de la suppression de la période.', null, 'errors');
    }

    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
llxHeader('', 'Plannings — DOLIPOINTAGE', '');

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">'
    . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre('DOLIPOINTAGE — Plannings prévisionnels', $linkback, 'dolipointage@dolipointage');

$head = dolipointage_admin_prepare_head();
print dol_get_fiche_head($head, 'planning', 'Horaires prévisionnels par employé', -1, 'dolipointage@dolipointage');
print dol_get_fiche_end();

print <<<CSS
<style>
.dp-pl-flex{display:flex;gap:16px;flex-wrap:wrap;align-items:flex-start;margin-bottom:18px}
.dp-pl-card{flex:1;min-width:430px;border:1px solid #e5e7eb;border-radius:10px;overflow:hidden;background:#fff}
.dp-pl-card-head{display:flex;align-items:center;justify-content:space-between;gap:10px;
  padding:11px 16px;background:#f9fafb;border-bottom:1px solid #e5e7eb;
  font-size:13px;font-weight:600;color:#1B3A6B;text-transform:uppercase;letter-spacing:.5px}
.dp-pl-week{font-size:14px;font-weight:700;color:#166534;text-transform:none;letter-spacing:0}
.dp-pl-table{width:100%;border-collapse:collapse}
.dp-pl-table th{font-size:11px;font-weight:500;color:#aaa;text-transform:uppercase;letter-spacing:.5px;
  padding:7px 6px;border-bottom:1px solid #e5e7eb;text-align:center}
.dp-pl-table td{padding:4px 6px;border-bottom:1px solid #f3f4f6;text-align:center;vertical-align:middle}
.dp-pl-table tr:last-child td{border-bottom:none}
.dp-pl-jour{text-align:left !important;font-size:13px;font-weight:500;color:#111;white-space:nowrap}
.dp-pl-we td{background:#fafafa}
.dp-pl-time{width:88px;font-size:13px;padding:3px 5px;border:1px solid #d1d5db;border-radius:5px;background:#fff}
.dp-pl-tot{font-size:12px;color:#166534;font-weight:500;white-space:nowrap;min-width:64px}
.dp-pl-tot.dp-pl-repos{color:#bbb;font-weight:400;font-style:italic}
.dp-pl-clear{border:1px solid #e5e7eb;background:#fff;color:#bbb;border-radius:5px;cursor:pointer;
  width:22px;height:22px;line-height:1;font-size:14px;padding:0}
.dp-pl-clear:hover{background:#fef2f2;color:#b91c1c;border-color:#fecaca}
.dp-pl-bar{display:flex;gap:10px;align-items:center;flex-wrap:wrap;margin-bottom:16px}
.dp-pl-hint{font-size:12px;color:#888;margin:6px 0 16px}
.dp-pl-badge{display:inline-flex;align-items:center;gap:5px;font-size:12px;padding:3px 10px;border-radius:20px}
.dp-pl-ok{background:#f0fdf4;color:#166534;border:1px solid #bbf7d0}
.dp-pl-none{background:#fff7ed;color:#9a3412;border:1px solid #fed7aa}
.dp-pl-off{background:#f9fafb;color:#9ca3af;border:1px solid #e5e7eb}
.dp-pl-scenario{font-size:13px;padding:8px 14px;border-radius:8px;background:#f0f9ff;
  border:1px solid #bae6fd;color:#0369a1;margin-bottom:16px;display:inline-block}
/* Ligne d'un employe sorti du perimetre du pointage */
.dp-pl-hors td{opacity:.55}
.dp-pl-hors td:nth-child(2){opacity:1}
.dp-pl-section{font-size:15px;font-weight:500;color:#397f8c;text-transform:uppercase;
  letter-spacing:.8px;margin:0 0 14px}
</style>
CSS;

// ─────────────────────────────────────────────────────────────────────
// MODE SAISIE
// ─────────────────────────────────────────────────────────────────────
if ($fk_user_target > 0 && isset($list_users[$fk_user_target])) {

    $emp = $list_users[$fk_user_target];

    // ── Les versions d'horaires de cet employé — constat 5.0 ─────────
    //
    // On affiche celle en vigueur aujourd'hui, ou celle que l'on demande à
    // consulter. Les précédentes sont lisibles et NON MODIFIABLES : leurs
    // horaires décrivent des mois déjà arrêtés.
    $versions   = dolipointage_planning_versions($db, $fk_user_target);
    $v_courante = dolipointage_planning_version_a_la_date(
        $db, $fk_user_target, dol_print_date(dol_now(), '%Y-%m-%d')
    );
    $v_demandee = trim((string) GETPOST('voir_version', 'alphanohtml'));
    $v_affichee = (in_array($v_demandee, $versions, true)) ? $v_demandee : $v_courante;

    // LA LECTURE SEULE PORTE SUR LE PASSÉ, ET NON SUR « CE QUI N'EST PAS EN
    // VIGUEUR ».
    //
    // Une version À VENIR n'a encore servi à calculer aucune journée : rien
    // ne justifie de l'interdire. La verrouiller créait au contraire un piège
    // relevé à la recette du 02/09 — un changement programmé pour le mois
    // prochain, saisi de travers, devenait invisible ET immodifiable. Il
    // fallait le réécrire en aveugle, sans voir ce qu'on corrigeait.
    //
    // Trois états, donc, et un seul verrouillé :
    //   antérieure  ses heures sont arrêtées          → lecture seule
    //   en vigueur  modifiable, sous la règle du mois ouvert
    //   à venir     librement modifiable
    $v_future      = ($v_affichee !== null)
        && ($v_courante === null || $v_affichee > $v_courante);
    $lecture_seule = ($v_affichee !== null) && ($v_courante !== null)
        && ($v_affichee < $v_courante);

    $planning = dolipointage_planning_fetch($db, $fk_user_target, null, $v_affichee);

    print '<div class="dp-pl-bar">';
    print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '" class="butAction"'
        . ' style="font-size:12px;padding:4px 12px;">&#9664; Tous les employés</a>';
    print '<span style="font-size:16px;font-weight:600;color:#1B3A6B;">'
        . dol_escape_htmltag($emp['nom']) . '</span>';
    print '<span class="opacitymedium" style="font-size:12px;">' . dol_escape_htmltag($emp['login']) . '</span>';
    print '</div>';

    print '<form method="POST" action="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="save">';
    print '<input type="hidden" name="fk_user" value="' . (int) $fk_user_target . '">';
    // La version RÉELLEMENT à l'écran, et non « celle en vigueur » : c'est
    // elle que « corriger » doit réécrire, sans quoi modifier des horaires
    // programmés écraserait ceux d'aujourd'hui.
    print '<input type="hidden" name="version_editee" value="'
        . dol_escape_htmltag((string) $v_affichee) . '">';
    // Et la même valeur pour l'AFFICHAGE en cas de refus.
    //
    // Un enregistrement rejeté ne redirige pas : la page se réaffiche sur
    // place, et sans ce champ elle repartait sur la version en vigueur —
    // GETPOST('voir_version') ne trouvant rien dans un POST qui ne le portait
    // pas. Qui éditait des horaires programmés voyait donc réapparaître ceux
    // d'aujourd'hui après un refus, et pouvait croire sa version perdue.
    //
    // Vaut pour tous les refus de cet écran, mais c'est le garde-fou du
    // formulaire vide qui déclenchera ce cas en pratique. Les deux vont
    // ensemble.
    print '<input type="hidden" name="voir_version" value="'
        . dol_escape_htmltag((string) $v_affichee) . '">';

    // ── Bandeau des versions ─────────────────────────────────────────
    print '<div style="border:1px solid #e5e7eb;border-left:3px solid '
        . ($lecture_seule ? '#b45309' : '#2E6E7A') . ';border-radius:8px;'
        . 'padding:13px 17px;margin-bottom:16px;background:'
        . ($lecture_seule ? '#fffbeb' : '#fff') . '">';

    if ($v_affichee === null) {
        print '<b>Aucun horaire saisi.</b> <span class="opacitymedium">Les journées de cet'
            . ' employé sont calculées sur un forfait par défaut tant qu\'aucun horaire'
            . ' n\'est enregistré.</span>';
    } elseif ($lecture_seule) {
        print '<b style="color:#92400e">Version du '
            . dol_print_date(dol_stringtotime($v_affichee), 'day') . ' — consultation seule</b>';
        print '<div style="font-size:13px;color:#666;margin-top:4px">Ces horaires décrivent une'
            . ' période écoulée et ne se modifient pas : les heures qu\'ils ont servi à calculer'
            . ' sont arrêtées.</div>';
    } elseif ($v_future) {
        print '<b>Horaires programmés pour le '
            . dol_print_date(dol_stringtotime($v_affichee), 'day') . '</b>';
        print '<div style="font-size:13px;color:#666;margin-top:4px">Pas encore en vigueur : ils'
            . ' n\'ont servi à calculer aucune journée, et se modifient librement.'
            . ($v_courante !== null
                ? ' D\'ici là, ce sont les horaires du '
                    . dol_print_date(dol_stringtotime($v_courante), 'day') . ' qui s\'appliquent.'
                : '')
            . '</div>';
    } else {
        print '<b>Horaires en vigueur depuis le '
            . dol_print_date(dol_stringtotime($v_affichee), 'day') . '</b>';
    }

    // 4.37.b — QUI A SAISI CES HORAIRES, ET QUAND.
    //
    // fk_user_maj et date_creation sont ecrits a chaque enregistrement de
    // version depuis l'origine, et n'etaient relus nulle part. Sur un ecran
    // qui touche a la paie et que quatre personnes peuvent ouvrir, c'est la
    // trace qui manquerait le jour ou un horaire est conteste. L'historique
    // des bascules, lui, affiche son auteur depuis toujours ; le planning ne
    // l'avait jamais eu.
    if ($v_affichee !== null) {
        $res_maj = $db->query("SELECT p.date_creation, u.firstname, u.lastname, u.login"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning p"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = p.fk_user_maj"
            . " WHERE p.fk_user = " . (int) $fk_user_target
            . " AND p.entity = " . (int) $conf->entity
            . " AND p.date_debut = '" . $db->escape($v_affichee) . "'"
            . " ORDER BY p.date_creation DESC LIMIT 1");
        if ($res_maj && $db->num_rows($res_maj) > 0) {
            $o_maj  = $db->fetch_object($res_maj);
            $db->free($res_maj);
            $auteur = trim(($o_maj->firstname ?? '') . ' ' . ($o_maj->lastname ?? ''));
            if ($auteur === '') { $auteur = $o_maj->login ?? ''; }
            print '<div style="font-size:12px;color:#777;margin-top:6px">Saisis le '
                . dol_print_date($db->jdate($o_maj->date_creation), 'dayhour')
                . ($auteur !== '' ? ' par ' . dol_escape_htmltag($auteur) : '')
                . '.</div>';
        }
    }

    if (count($versions) > 1) {
        print '<div style="margin-top:9px;font-size:13px">';
        print '<span class="opacitymedium">Versions : </span>';
        foreach ($versions as $v) {
            $futur = ($v_courante === null || $v > $v_courante);
            $lib   = dol_print_date(dol_stringtotime($v), 'day') . ($futur ? ' →' : '');
            $titre = $futur ? ' title="Programmés, pas encore en vigueur"' : '';
            print ($v === $v_affichee)
                ? '<b style="margin-right:10px"' . $titre . '>' . $lib . '</b>'
                : '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?fk_user=' . (int) $fk_user_target
                    . '&voir_version=' . urlencode($v) . '" style="margin-right:10px"' . $titre . '>'
                    . $lib . '</a>';
        }
        print '</div>';
    }
    print '</div>';

    // ── Case « concerné par le pointage » (demande 2) ────────────────
    print '<table class="noborder centpercent" style="margin-bottom:18px;">';
    print '<tr class="liste_titre"><td colspan="2"><b>Périmètre</b></td></tr>';
    print '<tr class="oddeven">';
    print '<td class="titlefield">Concerné par le pointage</td>';
    print '<td><label style="cursor:pointer;">';
    print '<input type="checkbox" name="concerne_pointage" value="1"'
        . ($emp['concerne'] ? ' checked' : '') . ' style="width:18px;height:18px;vertical-align:middle;">';
    print ' <span class="opacitymedium" style="font-size:13px;">Décocher pour exclure ce compte du'
        . ' pointage : il disparaît du tableau de bord, des relevés et des alertes.'
        . ' Ses pointages déjà enregistrés sont conservés.</span>';
    print '</label></td>';
    print '</tr>';
    print '</table>';

    // ── Grilles ─────────────────────────────────────────────────────
    print '<div class="dp-pl-bar">';
    print '<button type="button" class="butAction" style="font-size:12px;padding:4px 12px;"'
        . ' onclick="dpCopy()">Copier le planning normal vers les conditions anormales</button>';
    print '<span class="opacitymedium" style="font-size:12px;">La copie se fait à l\'écran :'
        . ' ajustez avant d\'enregistrer.</span>';
    print '</div>';

    print '<div class="dp-pl-flex">';
    foreach ($SCENARIOS as $sc => $titre) {
        $slots = isset($planning[$sc]) ? $planning[$sc] : [];

        print '<div class="dp-pl-card">';
        print '<div class="dp-pl-card-head"><span>' . dol_escape_htmltag($titre) . '</span>';
        print '<span class="dp-pl-week" id="semaine_' . $sc . '">—</span></div>';
        print '<table class="dp-pl-table">';
        print '<thead><tr><th style="text-align:left;">Jour</th>'
            . '<th colspan="2">Créneau 1</th><th colspan="2">Créneau 2</th>'
            . '<th>Total</th><th></th></tr></thead><tbody>';

        foreach ($JOURS as $j => $lbl) {
            $c1 = isset($slots[$j][1]) ? $slots[$j][1] : ['debut' => '', 'fin' => ''];
            $c2 = isset($slots[$j][2]) ? $slots[$j][2] : ['debut' => '', 'fin' => ''];

            print '<tr' . ($j >= 6 ? ' class="dp-pl-we"' : '') . '>';
            print '<td class="dp-pl-jour">' . dol_escape_htmltag($lbl) . '</td>';

            foreach ([1 => $c1, 2 => $c2] as $o => $c) {
                foreach (['deb' => 'debut', 'fin' => 'fin'] as $prefix => $key) {
                    print '<td><input type="time" class="dp-pl-time"'
                        . ' name="' . $prefix . '_' . $sc . '_' . $j . '_' . $o . '"'
                        . ' value="' . dol_escape_htmltag($c[$key]) . '"'
                        . ' onchange="dpRecalc(\'' . $sc . '\')"></td>';
                }
            }

            print '<td class="dp-pl-tot" id="tot_' . $sc . '_' . $j . '">—</td>';
            print '<td><button type="button" class="dp-pl-clear" title="Marquer ce jour en repos"'
                . ' onclick="dpClear(\'' . $sc . '\', ' . $j . ')">&times;</button></td>';
            print '</tr>';
        }

        print '</tbody></table></div>';
    }
    print '</div>';

    print '<div class="dp-pl-hint">Un jour sans créneau est un jour de repos — laissez les champs vides,'
        . ' ou utilisez la croix en fin de ligne. Les créneaux ne peuvent pas franchir minuit.</div>';

    print '<div class="center" style="margin-top:6px">';

    if ($lecture_seule) {
        // Une version écoulée ne se modifie pas. Le bouton n'est pas masqué
        // mais absent : un bouton grisé laisse croire qu'un réglage le
        // rendrait cliquable.
        print '<div style="font-size:13px;color:#92400e;margin-bottom:10px">'
            . 'Cette version est en consultation. Pour changer les horaires, revenez à celle en'
            . ' vigueur et enregistrez à partir d\'une date.</div>';
        print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?fk_user=' . (int) $fk_user_target
            . '" class="button">Revenir aux horaires en vigueur</a>';
    } else {
        // ── Les deux gestes, nommés ──────────────────────────────────
        //
        // Par défaut, une NOUVELLE VERSION à partir de demain : c'est le
        // cas normal, et celui qui ne détruit rien. La correction sur
        // place est offerte à part, parce qu'elle réécrit une période
        // déjà calculée.
        $demain = dol_print_date(dol_time_plus_duree(dol_now(), 1, 'd'), '%Y-%m-%d');

        print '<div style="display:inline-flex;align-items:center;gap:10px;flex-wrap:wrap;'
            . 'justify-content:center;margin-bottom:14px">';
        print '<span style="font-size:13px">Nouveaux horaires à partir du</span>';
        print '<input type="date" name="version_date" value="' . dol_escape_htmltag($demain) . '"'
            . ' class="flat" style="height:32px">';
        print '<button type="submit" name="version_mode" value="nouvelle" class="button button-save">'
            . 'Enregistrer à partir de cette date</button>';
        print '</div>';

        if ($v_affichee !== null) {
            print '<div style="font-size:13px;color:#666;margin-bottom:10px">'
                . 'Les horaires actuels resteront ceux des journées antérieures : leurs heures'
                . ' sont déjà calculées et ne changeront pas.</div>';

            $corrigeable = dolipointage_mois_ouvert($v_affichee);
            print '<div style="border-top:1px dashed #e5e7eb;padding-top:12px;margin-top:4px">';
            if ($v_future) {
                // Rien n'a encore été calculé avec ces horaires : la
                // modification ne réécrit aucune heure et ne demande donc
                // aucun avertissement.
                print '<button type="submit" name="version_mode" value="corriger" class="button button-save">'
                    . 'Modifier ces horaires programmés</button>';
                print ' <span class="opacitymedium" style="font-size:12px">'
                    . 'ils ne prendront effet qu\'à leur date</span>';

                // 4.34 — SUPPRIMER, ET SEULEMENT ICI.
                //
                // Une version à venir n'a servi à calculer aucune journée :
                // c'est le seul cas où la supprimer ne touche rien de compté.
                // Le bouton n'existe donc que dans cette branche, et le
                // traitement refait le contrôle sans se fier à lui.
                //
                // La confirmation annonce le nombre de créneaux et dit que la
                // suppression ne laisse aucune trace : c'est le seul obstacle,
                // les quatre personnes qui atteignent cet écran étant toutes
                // administratrices. Voir SEC-18 pour le regroupement des
                // traces manquantes.
                $nb_creneaux = 0;
                $rq = $db->query("SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
                    . " WHERE fk_user = " . (int) $fk_user_target
                    . " AND entity = " . (int) $conf->entity
                    . " AND date_debut = '" . $db->escape($v_affichee) . "'");
                if ($rq) { $oq = $db->fetch_object($rq); $nb_creneaux = (int) $oq->nb; $db->free($rq); }

                $msg_conf = 'Supprimer les horaires programmés pour le '
                    . dol_print_date(dol_stringtotime($v_affichee), 'day') . ' ?'
                    . "\n\n" . $nb_creneaux . ' créneau' . ($nb_creneaux > 1 ? 'x' : '')
                    . ' sur les deux régimes. Ils n\'ont encore servi à calculer aucune'
                    . ' journée : rien de ce qui est déjà compté ne changera.'
                    . "\n\n" . 'Cette suppression est définitive et ne laisse aucune trace.';

                print ' <a href="' . dol_escape_htmltag($_SERVER['PHP_SELF'])
                    . '?action=supprimer_version&token=' . newToken()
                    . '&fk_user=' . (int) $fk_user_target
                    . '&version=' . urlencode($v_affichee) . '"'
                    . ' class="butActionDelete" style="font-size:12px;padding:3px 10px;margin-left:8px"'
                    . ' onclick="return confirm(\'' . dol_escape_js($msg_conf) . '\');">'
                    . 'Supprimer ces horaires</a>';
            } elseif ($corrigeable) {
                print '<button type="submit" name="version_mode" value="corriger" class="button"'
                    . ' onclick="return confirm(\'Corriger les horaires en vigueur réécrit les'
                    . ' journées déjà calculées depuis leur prise d\\\'effet. À n\\\'utiliser que si'
                    . ' ces horaires étaient faux à leur saisie.\');">'
                    . 'Corriger la version en vigueur</button>';
                print ' <span class="opacitymedium" style="font-size:12px">'
                    . 'si ces horaires étaient faux à leur saisie</span>';
            } else {
                print '<span class="opacitymedium" style="font-size:12px">'
                    . 'Les horaires en vigueur ont pris effet le '
                    . dol_print_date(dol_stringtotime($v_affichee), 'day')
                    . ', dans un mois clos : ils ne peuvent plus être corrigés sur place.';
                if ($user->hasRight('dolipointage', 'administrer')) {
                    print '<br><label style="color:#b91c1c"><input type="checkbox" name="deroger" value="1">'
                        . ' Forcer la correction — les heures de la période changeront.</label>';
                    print ' <button type="submit" name="version_mode" value="corriger" class="button"'
                        . ' style="font-size:12px;padding:3px 10px">Corriger quand même</button>';
                }
                print '</span>';
            }
            print '</div>';
        }

        print '<div style="margin-top:14px">';
        print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '" class="button button-cancel">Annuler</a>';
        print '</div>';
    }
    print '</div>';
    print '</form>';

// ─────────────────────────────────────────────────────────────────────
// MODE LISTE
// ─────────────────────────────────────────────────────────────────────
} else {

    // Synthèse et comparaison des deux scénarios — centralisées dans la lib,
    // le tableau de bord consomme exactement le même résultat pour décider si
    // la bascule générale a un effet.
    //
    // Trois états par employé :
    //   1. dégradé non saisi            → une bascule ne changerait rien
    //   2. dégradé saisi mais identique → une bascule ne changerait rien
    //   3. dégradé différent             → une bascule s'applique
    $synthese = dolipointage_planning_synthese($db);

    $etats            = [];
    $nb_bascule_utile = 0;
    foreach ($list_users as $uid => $u) {
        $etats[$uid] = [
            'saisi'     => !empty($synthese[$uid]['saisi']),
            'identique' => !empty($synthese[$uid]['identique']),
            'utile'     => !empty($synthese[$uid]['utile']),
        ];
        if ($etats[$uid]['utile'] && $u['concerne']) { $nb_bascule_utile++; }
    }

    $scenario_actif = dolipointage_scenario_actif($db);
    print '<div class="dp-pl-scenario">Scénario en vigueur aujourd\'hui : <b>'
        . dol_escape_htmltag($SCENARIOS[$scenario_actif]) . '</b>'
        . ($scenario_actif === 'NORMAL' ? ' — aucune période de conditions anormales enregistrée.' : '');
    if ($nb_bascule_utile === 0) {
        print '<br><span style="font-size:12px;">Aucun employé n\'a de planning'
            . ' « conditions anormales » distinct de son planning normal :'
            . ' <b>une bascule générale serait aujourd\'hui sans effet</b>.</span>';
    }
    print '</div>';

    // Employés concernés mais sans planning normal
    $manquants = 0;
    foreach ($list_users as $uid => $u) {
        if ($u['concerne'] && empty($synthese[$uid]['NORMAL'])) { $manquants++; }
    }
    if ($manquants > 0) {
        $pluriel = ($manquants > 1);
        print info_admin($manquants . ' employé' . ($pluriel ? 's' : '')
            . ' concerné' . ($pluriel ? 's' : '') . ' par le pointage '
            . ($pluriel ? 'n\'ont' : 'n\'a') . ' pas encore de planning normal saisi.'
            . ' Sans planning, ni les retards ni les heures théoriques ne peuvent être calculés.',
            0, 0, 'warning');
        print '<br>';
    }

    if (empty($list_users)) {
        print info_admin('Aucun employé trouvé. Vérifiez que vos utilisateurs ont le statut'
            . ' « Employé » dans leur fiche utilisateur.', 0, 0, 'warning');
    } else {
        print '<form method="POST" action="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="save_perimetre">';

        print '<table class="noborder centpercent">';
        print '<tr class="liste_titre">';
        print '<td>Employé</td>';
        print '<td class="center">Concerné<br><small>par le pointage</small></td>';
        print '<td class="center">Planning normal</td>';
        print '<td class="center">Conditions anormales</td>';
        print '<td class="center">Effet d\'une bascule</td>';
        print '<td class="center">Action</td>';
        print '</tr>';

        foreach ($list_users as $uid => $u) {
            $e = $etats[$uid];

            print '<tr class="oddeven' . ($u['concerne'] ? '' : ' dp-pl-hors') . '">';

            print '<td><b>' . dol_escape_htmltag($u['nom']) . '</b>';
            print '<br><small class="opacitymedium">' . dol_escape_htmltag($u['login']) . '</small></td>';

            // Périmètre — modifiable directement depuis la liste
            print '<td class="center">';
            print '<input type="checkbox" name="concerne[' . (int) $uid . ']" value="1"'
                . ($u['concerne'] ? ' checked' : '')
                . ' style="width:18px;height:18px;cursor:pointer;">';
            print '</td>';

            // Planning normal
            print '<td class="center">';
            if (!empty($synthese[$uid]['NORMAL'])) {
                $s = $synthese[$uid]['NORMAL'];
                print '<span class="dp-pl-badge dp-pl-ok">'
                    . dol_escape_htmltag(dolipointage_format_duration($s['minutes'])) . '</span>';
                print '<br><small class="opacitymedium">' . (int) $s['jours'] . ' jour'
                    . ($s['jours'] > 1 ? 's' : '') . ' travaillé' . ($s['jours'] > 1 ? 's' : '') . '</small>';
            } else {
                print '<span class="dp-pl-badge dp-pl-none">Non saisi</span>';
            }
            print '</td>';

            // Conditions anormales — trois états distincts
            print '<td class="center">';
            if (!$e['saisi']) {
                print '<span class="dp-pl-badge dp-pl-none">Non saisi</span>';
            } elseif ($e['identique']) {
                $s = $synthese[$uid]['DEGRADE'];
                print '<span class="dp-pl-badge dp-pl-off">Identique au normal</span>';
                print '<br><small class="opacitymedium">'
                    . dol_escape_htmltag(dolipointage_format_duration($s['minutes'])) . '</small>';
            } else {
                $s = $synthese[$uid]['DEGRADE'];
                print '<span class="dp-pl-badge dp-pl-ok">'
                    . dol_escape_htmltag(dolipointage_format_duration($s['minutes'])) . '</span>';
                print '<br><small class="opacitymedium">' . (int) $s['jours'] . ' jour'
                    . ($s['jours'] > 1 ? 's' : '') . ' travaillé' . ($s['jours'] > 1 ? 's' : '') . '</small>';
            }
            print '</td>';

            // Effet d'une bascule — indicateur, pas encore un interrupteur
            print '<td class="center">';
            if ($e['utile']) {
                print '<span class="dp-pl-badge dp-pl-ok">S\'applique</span>';
            } else {
                print '<span class="dp-pl-badge dp-pl-off">Sans effet</span>';
                print '<br><small class="opacitymedium">'
                    . ($e['saisi'] ? 'plannings identiques' : 'dégradé non saisi') . '</small>';
            }
            print '</td>';

            print '<td class="center">';
            print '<a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?fk_user=' . (int) $uid . '"'
                . ' class="butAction" style="font-size:12px;padding:4px 12px;">Modifier</a>';
            print '</td>';

            print '</tr>';
        }
        print '</table>';

        print '<br><div class="center">';
        print '<input type="submit" class="button button-save" value="Enregistrer le périmètre">';
        print '</div>';
        print '</form>';

        print '<div class="dp-pl-hint">Un employé sans planning « conditions anormales » conserve ses'
            . ' horaires normaux lorsque le responsable bascule : la bascule est alors sans effet pour lui.'
            . ' Elle l\'est également si son planning dégradé a été saisi mais reproduit exactement le'
            . ' normal — un signe qu\'il reste peut-être à ajuster.</div>';
    }

    // ─────────────────────────────────────────────────────────────────
    // HISTORIQUE DES BASCULES GÉNÉRALES
    // La bascule s'actionne depuis le tableau de bord ; l'archive se consulte
    // ici, où les deux scénarios sont définis.
    // ─────────────────────────────────────────────────────────────────
    print '<br><div class="dp-pl-section">Historique des bascules</div>';

    $historique = [];
    $sql_hist = "SELECT s.rowid, s.scenario, s.date_debut, s.date_fin, s.motif,"
        . " u.firstname, u.lastname, u.login"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_scenario s"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = s.fk_user_maj"
        . " WHERE s.entity = " . (int) $conf->entity
        . " AND s.fk_user IS NULL"
        . " ORDER BY s.date_debut DESC, s.rowid DESC"
        . " LIMIT 25";
    $res_hist = $db->query($sql_hist);
    if ($res_hist) {
        while ($o = $db->fetch_object($res_hist)) { $historique[] = $o; }
        $db->free($res_hist);
    }

    if (empty($historique)) {
        print '<div class="dp-pl-hint">Aucune bascule enregistrée. L\'atelier a toujours fonctionné'
            . ' en planning normal depuis la mise en service du module.</div>';
    } else {
        print '<table class="noborder centpercent">';
        print '<tr class="liste_titre">';
        print '<td>Période</td>';
        print '<td class="center">Durée</td>';
        print '<td>Motif</td>';
        print '<td class="center">Déclenchée par</td>';
        print '<td class="center">État</td>';
        if ($user->hasRight('dolipointage', 'corriger')) {
            print '<td class="center">Action</td>';
        }
        print '</tr>';

        foreach ($historique as $h) {
            $ts_debut = strtotime($h->date_debut . ' 00:00:00');
            $en_cours = empty($h->date_fin);
            $ts_fin   = $en_cours ? dol_now() : strtotime($h->date_fin . ' 00:00:00');
            $nb_jours = (int) floor(($ts_fin - $ts_debut) / 86400) + 1;
            $auteur   = trim($h->firstname . ' ' . $h->lastname);

            print '<tr class="oddeven">';

            print '<td>du <b>' . dol_print_date($ts_debut, 'day') . '</b>';
            print $en_cours ? ' <span class="opacitymedium">à aujourd\'hui</span>'
                            : ' au <b>' . dol_print_date($ts_fin, 'day') . '</b>';
            print '</td>';

            print '<td class="center">' . $nb_jours . ' jour' . ($nb_jours > 1 ? 's' : '') . '</td>';
            print '<td>' . dol_escape_htmltag($h->motif) . '</td>';
            print '<td class="center"><small>' . dol_escape_htmltag($auteur ?: $h->login) . '</small></td>';

            print '<td class="center">';
            print $en_cours
                ? '<span class="dp-pl-badge dp-pl-none">En cours</span>'
                : '<span class="dp-pl-badge dp-pl-off">Terminée</span>';
            print '</td>';

            if ($user->hasRight('dolipointage', 'corriger')) {
                // La confirmation nomme les dates et le volume recalculé : une
                // suppression à l'aveugle sur des heures de paie n'aurait rien
                // d'anodin, et elle est irréversible.
                $libelle_periode = 'du ' . dol_print_date($ts_debut, 'day')
                    . ($en_cours ? ' à aujourd\'hui' : ' au ' . dol_print_date($ts_fin, 'day'));
                $avertissement = 'Supprimer la période ' . $libelle_periode . ' ?\n\n'
                    . $nb_jours . ' journée' . ($nb_jours > 1 ? 's' : '')
                    . ' ser' . ($nb_jours > 1 ? 'ont' : 'a') . ' recalculée'
                    . ($nb_jours > 1 ? 's' : '') . ' sur le planning normal :'
                    . ' les heures théoriques et les absences de ce'
                    . ($nb_jours > 1 ? 's jours' : ' jour') . ' vont changer.\n\n'
                    . 'Cette suppression est définitive et ne laisse aucune trace.';

                print '<td class="center">';
                print '<form method="POST" action="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '"'
                    . ' style="display:inline-block;margin:0;"'
                    . ' onsubmit="return confirm(\'' . dol_escape_js($avertissement) . '\');">';
                print '<input type="hidden" name="token" value="' . newToken() . '">';
                print '<input type="hidden" name="action" value="supprimer_periode">';
                print '<input type="hidden" name="periodeid" value="' . (int) $h->rowid . '">';
                print '<input type="submit" class="butActionDelete"'
                    . ' style="font-size:11px;padding:3px 10px;" value="Supprimer">';
                print '</form>';
                print '</td>';
            }

            print '</tr>';
        }
        print '</table>';

        print '<div class="dp-pl-hint">Ces périodes servent à recalculer correctement un récapitulatif'
            . ' mensuel régénéré après coup : sans elles, une semaine de canicule serait recalculée'
            . ' avec le scénario du jour où l\'on rouvre le document. Le jour du retour au normal reste'
            . ' compté en conditions anormales.</div>';
    }
}

llxFooter();
$db->close();
?>
<script>
/* Durée d'un créneau, en minutes, à partir de deux champs 'HH:MM'. */
function dpMin(d, f) {
    if (!d || !f) return 0;
    var a = d.split(':'), b = f.split(':');
    var m = (parseInt(b[0], 10) * 60 + parseInt(b[1], 10))
          - (parseInt(a[0], 10) * 60 + parseInt(a[1], 10));
    return m > 0 ? m : 0;
}

function dpFmt(m) {
    var h = Math.floor(m / 60), r = m % 60;
    return h + 'h ' + (r < 10 ? '0' + r : r) + 'min';
}

function dpVal(prefix, sc, j, o) {
    var el = document.getElementsByName(prefix + '_' + sc + '_' + j + '_' + o)[0];
    return el ? el.value : '';
}

/* Recalcule les totaux d'un scénario : par jour, puis pour la semaine. */
function dpRecalc(sc) {
    var semaine = 0;
    for (var j = 1; j <= 7; j++) {
        var mj = dpMin(dpVal('deb', sc, j, 1), dpVal('fin', sc, j, 1))
               + dpMin(dpVal('deb', sc, j, 2), dpVal('fin', sc, j, 2));
        var cell = document.getElementById('tot_' + sc + '_' + j);
        if (cell) {
            cell.textContent = mj > 0 ? dpFmt(mj) : 'Repos';
            cell.className = mj > 0 ? 'dp-pl-tot' : 'dp-pl-tot dp-pl-repos';
        }
        semaine += mj;
    }
    var w = document.getElementById('semaine_' + sc);
    if (w) w.textContent = semaine > 0 ? dpFmt(semaine) + ' / semaine' : 'aucun créneau';
}

/* Vide une journée : elle devient un jour de repos. */
function dpClear(sc, j) {
    ['deb', 'fin'].forEach(function (p) {
        [1, 2].forEach(function (o) {
            var el = document.getElementsByName(p + '_' + sc + '_' + j + '_' + o)[0];
            if (el) el.value = '';
        });
    });
    dpRecalc(sc);
}

/* Recopie le planning normal dans le planning dégradé, sans enregistrer. */
function dpCopy() {
    if (!confirm('Remplacer le planning « conditions anormales » par une copie du planning normal ?\nRien n\'est enregistré tant que vous ne cliquez pas sur Enregistrer.')) return;
    for (var j = 1; j <= 7; j++) {
        ['deb', 'fin'].forEach(function (p) {
            [1, 2].forEach(function (o) {
                var src = document.getElementsByName(p + '_NORMAL_' + j + '_' + o)[0];
                var dst = document.getElementsByName(p + '_DEGRADE_' + j + '_' + o)[0];
                if (src && dst) dst.value = src.value;
            });
        });
    }
    dpRecalc('DEGRADE');
}

document.addEventListener('DOMContentLoaded', function () {
    if (document.getElementById('semaine_NORMAL'))  dpRecalc('NORMAL');
    if (document.getElementById('semaine_DEGRADE')) dpRecalc('DEGRADE');
});
</script>
