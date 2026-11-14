<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Page d'administration et de configuration du module DOLIPOINTAGE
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

if (!$user->hasRight('dolipointage', 'administrer')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled)) { accessforbidden('Module DOLIPOINTAGE non activé'); }

// ─────────────────────────────────────────────────────────────────────
// TRAITEMENT DU FORMULAIRE (POST)
// ─────────────────────────────────────────────────────────────────────
$action = GETPOST('action', 'aZ09');

if ($action === 'update' && $user->hasRight('dolipointage', 'administrer')) {
    $error = 0;

    $mode_journee      = GETPOST('DOLIPOINTAGE_MODE_JOURNEE',      'int');
    // DOLIPOINTAGE_PAUSE_ACTIVE n'est PAS lue ici, et ce n'est pas un oubli.
    // Elle est rendue plus bas par ajax_constantonoff(), qui écrit la constante
    // directement au clic : ce n'est donc pas un champ du formulaire, et il ne
    // part pas au POST. La lire rendait toujours 0, et l'enregistrement
    // éteignait la déduction de pause à chaque passage sur cet écran — y
    // compris juste après que quelqu'un l'ait activée.
    $pause_duree       = GETPOST('DOLIPOINTAGE_PAUSE_DUREE',       'int');
    $pause_seuil       = GETPOST('DOLIPOINTAGE_PAUSE_SEUIL',       'int');
    $retard_defaut     = GETPOST('DOLIPOINTAGE_RETARD_DEFAUT',     'int');
    $responsable_id    = GETPOST('DOLIPOINTAGE_RESPONSABLE_ID',    'int');
    $seuil_hsup        = GETPOST('DOLIPOINTAGE_SEUIL_HSUP',        'int');
    $hsup_grace        = GETPOST('DOLIPOINTAGE_HSUP_JOURS_GRACE',  'int');
    $telegram_token   = GETPOST('DOLIPOINTAGE_TELEGRAM_TOKEN',   'alphanohtml');
    $telegram_chat_id = GETPOST('DOLIPOINTAGE_TELEGRAM_CHAT_ID', 'alphanohtml');
    // Le champ n'affiche plus le jeton, seulement ses quatre derniers
    // caracteres. Sans ce drapeau, l'enregistrement ecraserait le jeton par le
    // masque. Il ne passe a 1 que si l'utilisateur clique sur « Modifier ».
    $telegram_token_change = GETPOST('DOLIPOINTAGE_TELEGRAM_TOKEN_CHANGE', 'int');
    $heure_cron       = GETPOST('DOLIPOINTAGE_HEURE_CRON',        'alphanohtml');

    if (!in_array($mode_journee, [1, 2])) {
        $error++;
        setEventMessages('Mode journée invalide.', null, 'errors');
    }
    if ($pause_duree <= 0 || $pause_duree > 120) {
        $error++;
        setEventMessages('La durée de pause doit être entre 1 et 120 minutes.', null, 'errors');
    }
    if ($retard_defaut < 0 || $retard_defaut > 60) {
        $error++;
        setEventMessages('Le seuil de retard doit être entre 0 et 60 minutes.', null, 'errors');
    }

    if (!$error) {
        dolibarr_set_const($db, 'DOLIPOINTAGE_MODE_JOURNEE',    $mode_journee,    'chaine', 0, '', $conf->entity);
        // Pas d'écriture de PAUSE_ACTIVE : son interrupteur s'en charge seul.
        // Deux écritures concurrentes sur la même constante, dont une aveugle,
        // c'est la garantie que la plus bête gagne.
        dolibarr_set_const($db, 'DOLIPOINTAGE_PAUSE_DUREE',     $pause_duree,     'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_PAUSE_SEUIL',     $pause_seuil,     'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_RETARD_DEFAUT',   $retard_defaut,   'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_RESPONSABLE_ID',  $responsable_id,  'chaine', 0, '', $conf->entity);
        // Ces deux constantes sont volontairement ABSENTES du tableau
        // $this->const du descripteur. Une constante qui y figure est SUPPRIMÉE
        // à la désactivation du module et recréée à sa valeur par défaut : trois
        // constantes du module sont déjà dans ce cas, dont le secret HMAC. On
        // n'en ajoute pas deux de plus.
        dolibarr_set_const($db, 'DOLIPOINTAGE_SEUIL_HSUP',        $seuil_hsup, 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_HSUP_JOURS_GRACE',  $hsup_grace, 'chaine', 0, '', $conf->entity);
        // Jeton laisse intact tant qu'il n'a pas ete explicitement remplace.
        if ($telegram_token_change) {
            dolibarr_set_const($db, 'DOLIPOINTAGE_TELEGRAM_TOKEN', $telegram_token, 'chaine', 0, '', $conf->entity);
        }
        dolibarr_set_const($db, 'DOLIPOINTAGE_TELEGRAM_CHAT_ID', $telegram_chat_id, 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_HEURE_CRON',       $heure_cron,       'chaine', 0, '', $conf->entity);
        // Lot B — l'heure de l'alerte « pointeuse muette » et le chemin du journal.
        // L'interrupteur de l'alerte, lui, s'écrit seul (ajax_constantonoff) :
        // comme la pause, il n'est pas relu ici, pour ne pas être remis à zéro
        // par un enregistrement du formulaire (4.17).
        $muette_heure = trim((string) GETPOST('DOLIPOINTAGE_MUETTE_HEURE', 'alphanohtml'));
        if (preg_match('/^\d{2}:\d{2}$/', $muette_heure)) {
            dolibarr_set_const($db, 'DOLIPOINTAGE_MUETTE_HEURE', $muette_heure, 'chaine', 0, '', $conf->entity);
        }
        // Le samedi a sa propre heure : l'atelier ouvre plus tôt et ferme à
        // midi (décision du 24/09/2026).
        // ── Jours fériés chômés, et journée de solidarité ─────────────
        //
        // Le formulaire envoie une case par jour férié. Aucune case cochée est
        // une réponse légitime — « l'atelier travaille tous les jours fériés » —
        // et ne doit pas se confondre avec « réglage jamais ouvert », qui vaut
        // « tous chômés ». D'où le marqueur : sa présence dit que l'écran a été
        // soumis, et le sentinelle AUCUN enregistre le choix explicite.
        if (GETPOST('dp_feries_envoye', 'int')) {
            $coches = GETPOST('DOLIPOINTAGE_FERIE_CHOME', 'array');
            $coches = is_array($coches) ? array_filter(array_map('trim', $coches)) : [];
            dolibarr_set_const($db, 'DOLIPOINTAGE_FERIES_CHOMES',
                empty($coches) ? 'AUCUN' : implode(',', $coches), 'chaine', 0, '', $conf->entity);

            // La colonne « Payé », enregistrée sous le MÊME marqueur : les deux
            // colonnes partent dans la même soumission, et aucune ne doit se
            // retrouver remise à son défaut parce que l'autre a été touchée.
            $payes = GETPOST('DOLIPOINTAGE_FERIE_PAYE', 'array');
            $payes = is_array($payes) ? array_filter(array_map('trim', $payes)) : [];
            dolibarr_set_const($db, 'DOLIPOINTAGE_FERIES_PAYES',
                empty($payes) ? 'AUCUN' : implode(',', $payes), 'chaine', 0, '', $conf->entity);
        }
        dolibarr_set_const($db, 'DOLIPOINTAGE_SOLIDARITE_PENTECOTE',
            GETPOST('DOLIPOINTAGE_SOLIDARITE_PENTECOTE', 'int') ? 1 : 0, 'chaine', 0, '', $conf->entity);
        $solidarite_date = trim((string) GETPOST('DOLIPOINTAGE_SOLIDARITE_DATE', 'alphanohtml'));
        if ($solidarite_date === '' || preg_match('/^\d{4}-\d{2}-\d{2}$/', $solidarite_date)) {
            dolibarr_set_const($db, 'DOLIPOINTAGE_SOLIDARITE_DATE', $solidarite_date, 'chaine', 0, '', $conf->entity);
        }

        $muette_samedi = trim((string) GETPOST('DOLIPOINTAGE_MUETTE_HEURE_SAMEDI', 'alphanohtml'));
        if (preg_match('/^\d{2}:\d{2}$/', $muette_samedi)) {
            dolibarr_set_const($db, 'DOLIPOINTAGE_MUETTE_HEURE_SAMEDI', $muette_samedi, 'chaine', 0, '', $conf->entity);
        }

        // Le contrôle de rattrapage du matin : son heure, et sa borne haute.
        foreach (['DOLIPOINTAGE_RATTRAPAGE_HEURE', 'DOLIPOINTAGE_RATTRAPAGE_BORNE'] as $cle_r) {
            $val_r = trim((string) GETPOST($cle_r, 'alphanohtml'));
            if (preg_match('/^\d{2}:\d{2}$/', $val_r)) {
                dolibarr_set_const($db, $cle_r, $val_r, 'chaine', 0, '', $conf->entity);
            }
        }
        dolibarr_set_const($db, 'DOLIPOINTAGE_JOURNAL_CONTROLE',
            trim((string) GETPOST('DOLIPOINTAGE_JOURNAL_CONTROLE', 'alphanohtml')), 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_ALERTE_EMAIL',     GETPOST('DOLIPOINTAGE_ALERTE_EMAIL', 'alphanohtml'), 'chaine', 0, '', $conf->entity);
        dolibarr_set_const($db, 'DOLIPOINTAGE_SUPERVISION_EMAIL', GETPOST('DOLIPOINTAGE_SUPERVISION_EMAIL', 'alphanohtml'), 'chaine', 0, '', $conf->entity);

        setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
}

// ─────────────────────────────────────────────────────────────────────
// INTERRUPTEUR GLOBAL — obligation de justifier
//
// Retour client du 28/08, point 4. Ce réglage n'est PAS une constante : il vit
// employé par employé, dans dolipointage_user_config. L'interrupteur écrit
// donc dans toutes les lignes du périmètre — c'est un geste, pas un paramètre.
//
// D'où une action séparée, et non une case dans le formulaire principal : une
// case y serait réécrite à chaque « Enregistrer », et un administrateur venu
// changer l'heure du contrôle du soir remettrait à plat, sans le savoir, les
// réglages individuels de tout l'atelier.
//
// C'est aussi ce geste qui fait disparaître les NULL. Il est volontaire, et
// c'est précisément par lui que le client dit ce qu'il veut.
// ─────────────────────────────────────────────────────────────────────
if (($action === 'justif_globale_on' || $action === 'justif_globale_off')
    && $user->hasRight('dolipointage', 'administrer')) {

    $valeur = ($action === 'justif_globale_on') ? 1 : 0;
    $ent    = (int) $conf->entity;
    $erreur = '';

    $db->begin();

    // 1. Les employés du périmètre qui n'ont aucune ligne de configuration.
    //    Sans cette création, « décocher tous » les laisserait à NULL, donc à
    //    « obligation active » : l'écran aurait annoncé un geste qui ne les
    //    aurait pas touchés.
    //
    //    En deux temps — SELECT puis INSERT — plutôt qu'un INSERT ... SELECT
    //    qui lirait la table pendant qu'il l'écrit.
    $sql_manquants = "SELECT u.rowid FROM " . MAIN_DB_PREFIX . "user u"
        . " WHERE u.statut = 1 AND u.employee = 1"
        . " AND u.entity IN (0, " . $ent . ")"
        . " AND u.rowid NOT IN (SELECT c.fk_user FROM " . MAIN_DB_PREFIX . "dolipointage_user_config c"
        . "                      WHERE c.entity = " . $ent . ")";
    $res_m = $db->query($sql_manquants);
    if (!$res_m) {
        $erreur = $db->lasterror();
    } else {
        $manquants = [];
        while ($o = $db->fetch_object($res_m)) { $manquants[] = (int) $o->rowid; }
        $db->free($res_m);

        // Les seuils sont nommés, comme dans les deux autres écritures de cette
        // table. Sans eux, MySQL applique le défaut de colonne — 10 — quand le
        // moteur applique DOLIPOINTAGE_RETARD_DEFAUT à qui n'a pas de ligne :
        // cocher l'obligation pour tous aurait fait tomber la tolérance de tout
        // l'atelier, sans rapport avec ce qu'on demandait. Constat 4.24.
        $seuil_defaut = getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10);

        foreach ($manquants as $uid_m) {
            $sql_i = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_user_config"
                . " (entity, fk_user, seuil_retard_matin, seuil_retard_aprem,"
                . "  date_creation, fk_user_maj)"
                . " VALUES (" . $ent . ", " . $uid_m . ", " . $seuil_defaut . ", " . $seuil_defaut . ","
                . " '" . $db->idate(dol_now()) . "', " . (int) $user->id . ")";
            if (!$db->query($sql_i)) { $erreur = $db->lasterror(); break; }
        }
    }

    // 2. Puis la valeur, sur le périmètre du pointage — la même définition que
    //    partout ailleurs dans le module.
    if ($erreur === '') {
        $sql_maj = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_user_config"
            . " SET justification_obligatoire = " . $valeur
            . ", fk_user_maj = " . (int) $user->id
            . " WHERE entity = " . $ent
            . " AND concerne_pointage = 1";
        if (!$db->query($sql_maj)) { $erreur = $db->lasterror(); }
    }

    if ($erreur !== '') {
        $db->rollback();
        setEventMessages('Rien n\'a été modifié : ' . $erreur, null, 'errors');
    } else {
        $db->commit();
        // On annonce L'ÉTAT OBTENU, et non le nombre de lignes modifiées.
        // affected_rows ne compte que les lignes dont la valeur a réellement
        // changé : réactiver une obligation déjà active partout aurait affiché
        // « activée pour 0 employé », ce qui est faux pour qui lit l'écran.
        //
        // Le compte porte sur les EMPLOYÉS, comme celui affiché juste au-dessus
        // par l'écran. Compter les lignes de user_config donnerait un autre
        // chiffre — la table peut garder la configuration d'un compte désactivé
        // depuis — et le message contredirait l'état affiché deux secondes plus
        // tard.
        $res_c = $db->query("SELECT COUNT(*) AS n"
            . " FROM " . MAIN_DB_PREFIX . "user u"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
            . "   ON c.fk_user = u.rowid AND c.entity = " . $ent
            . " WHERE u.statut = 1 AND u.employee = 1"
            . " AND u.entity IN (0, " . $ent . ")"
            . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)");
        $n = ($res_c && ($o = $db->fetch_object($res_c))) ? (int) $o->n : 0;
        if ($res_c) { $db->free($res_c); }
        setEventMessages($valeur
            ? 'Obligation de justifier active pour les ' . $n . ' employés du périmètre.'
            : 'Obligation de justifier levée pour les ' . $n . ' employés du périmètre.',
            null, 'mesgs');
    }

    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// Régénération de la clé API de la pointeuse (re-chiffrée pour CETTE instance)
if ($action === 'regen_apikey' && $user->hasRight('dolipointage', 'administrer')) {
    $newkey = bin2hex(random_bytes(16));
    dolibarr_set_const($db, 'DOLIPOINTAGE_API_KEY', $newkey, 'chaine', 0, 'Cle API pointeuse', $conf->entity);
    setEventMessages('Nouvelle clé API générée.', null, 'mesgs');
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// RÉCUPÉRATION DES VALEURS ACTUELLES
// ─────────────────────────────────────────────────────────────────────
$mode_journee    = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE',    1);
$pause_active    = getDolGlobalInt('DOLIPOINTAGE_PAUSE_ACTIVE',    0);
$pause_duree     = getDolGlobalInt('DOLIPOINTAGE_PAUSE_DUREE',     45);
$pause_seuil     = getDolGlobalInt('DOLIPOINTAGE_PAUSE_SEUIL',     360);
$retard_defaut   = getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT',   10);
$responsable_id  = getDolGlobalInt('DOLIPOINTAGE_RESPONSABLE_ID',  1);
$seuil_hsup      = getDolGlobalInt('DOLIPOINTAGE_SEUIL_HSUP',        10);
$hsup_grace      = getDolGlobalInt('DOLIPOINTAGE_HSUP_JOURS_GRACE',   5);

// État de l'obligation de justifier — DEUX chiffres, et non un booléen.
//
// L'état peut être mixte : sept employés soumis, cinq dispensés. Une case à
// cocher unique devrait alors afficher quelque chose, et ce quelque chose
// serait faux pour une partie de l'atelier. Deux boutons et un compte disent
// la vérité dans les trois situations.
//
// Le comptage porte sur les EMPLOYÉS, pas sur les lignes de configuration :
// un employé sans ligne est soumis à l'obligation, exactement comme un
// employé dont la colonne est NULL. La jointure externe et le CASE
// reproduisent la règle « NULL ou 1 → obligation active ».
$oblig_total  = 0;
$oblig_actifs = 0;
$sql_oblig = "SELECT COUNT(*) AS total,"
    . " SUM(CASE WHEN c.justification_obligatoire = 0 THEN 0 ELSE 1 END) AS actifs"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
    . " WHERE u.statut = 1 AND u.employee = 1"
    . " AND u.entity IN (0, " . (int) $conf->entity . ")"
    . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage = 1)";
$res_oblig = $db->query($sql_oblig);
if ($res_oblig && ($o_ob = $db->fetch_object($res_oblig))) {
    $oblig_total  = (int) $o_ob->total;
    $oblig_actifs = (int) $o_ob->actifs;
}
if ($res_oblig) { $db->free($res_oblig); }
$telegram_token   = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_TOKEN',   '');
$telegram_chat_id = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_CHAT_ID', '');
$heure_cron       = getDolGlobalString('DOLIPOINTAGE_HEURE_CRON',        '20:00');
$alerte_email     = getDolGlobalString('DOLIPOINTAGE_ALERTE_EMAIL',      '');
// Vide par défaut, et volontairement : tant que personne ne la renseigne,
// aucun message ne part chez le prestataire. Constat 4.21.
$supervision_email = getDolGlobalString('DOLIPOINTAGE_SUPERVISION_EMAIL', '');

$sql_users = "SELECT u.rowid, u.firstname, u.lastname"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " WHERE u.statut = 1 AND u.entity IN (0, " . (int)$conf->entity . ")"
    . " AND u.employee = 1"
    . " ORDER BY u.lastname ASC";
$resql_users = $db->query($sql_users);
$list_users  = [];
if ($resql_users) {
    while ($obj = $db->fetch_object($resql_users)) {
        $list_users[$obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
    }
    $db->free($resql_users);
}
if (empty($list_users)) {
    $sql_users2 = "SELECT u.rowid, u.firstname, u.lastname"
        . " FROM " . MAIN_DB_PREFIX . "user u"
        . " WHERE u.statut = 1 AND u.entity IN (0, " . (int)$conf->entity . ")"
        . " AND u.admin = 1 ORDER BY u.lastname ASC";
    $resql2 = $db->query($sql_users2);
    if ($resql2) {
        while ($obj = $db->fetch_object($resql2)) {
            $list_users[$obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
        }
        $db->free($resql2);
    }
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
$page_name = $langs->trans('MenuPointageParametres');

llxHeader('', $page_name, '');

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">'
    . $langs->trans('BackToModuleList') . '</a>';

print load_fiche_titre($page_name, $linkback, 'dolipointage@dolipointage');

$head = dolipointage_admin_prepare_head();
print dol_get_fiche_head($head, 'setup', $langs->trans('ModuleDolipointageDescription'), -1, 'dolipointage@dolipointage');
print dol_get_fiche_end();

print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="update">';

// ── Mode journée ──────────────────────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>' . $langs->trans('ParamModeJournee') . '</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">' . $langs->trans('ParamModeJournee') . '</td>';
print '<td>';
print '<select name="DOLIPOINTAGE_MODE_JOURNEE" class="flat">';
print '<option value="1"' . ($mode_journee == 1 ? ' selected' : '') . '>' . $langs->trans('ParamModeJournee1') . '</option>';
print '<option value="2"' . ($mode_journee == 2 ? ' selected' : '') . '>' . $langs->trans('ParamModeJournee2') . '</option>';
print '</select>';
print '</td>';
print '<td class="opacitymedium">' . $langs->trans('ParamModeJourneeAide') . '</td>';
print '</tr>';
print '</table>';

print '<br>';

// ── Pause déjeuner ────────────────────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>' . $langs->trans('ParamPauseActive') . '</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">' . $langs->trans('ParamPauseActive') . '</td>';
print '<td>';
print ajax_constantonoff('DOLIPOINTAGE_PAUSE_ACTIVE', [], $conf->entity, 0, 0, 1, '', 0, 1);
print '</td>';
print '<td class="opacitymedium">Si activé, déduit la durée de pause automatiquement.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>' . $langs->trans('ParamPauseDuree') . '</td>';
print '<td><input type="number" name="DOLIPOINTAGE_PAUSE_DUREE" class="flat" value="' . $pause_duree . '" min="1" max="120" style="width:80px"> min</td>';
print '<td class="opacitymedium">Durée déduite si la déduction est activée (défaut : 45 min)</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>' . $langs->trans('ParamPauseSeuil') . '</td>';
print '<td><input type="number" name="DOLIPOINTAGE_PAUSE_SEUIL" class="flat" value="' . $pause_seuil . '" min="60" max="720" style="width:80px"> min</td>';
print '<td class="opacitymedium">La déduction ne s\'applique que si la durée travaillée dépasse ce seuil (défaut : 360 min = 6h)</td>';
print '</tr>';
print '</table>';

print '<br>';

// ── Lot B — alerte « pointeuse muette » et journal des envois ───────────
$muette_heure   = getDolGlobalString('DOLIPOINTAGE_MUETTE_HEURE', '10:00');
$muette_samedi  = getDolGlobalString('DOLIPOINTAGE_MUETTE_HEURE_SAMEDI', '09:00');
$rattrap_heure  = getDolGlobalString('DOLIPOINTAGE_RATTRAPAGE_HEURE', '06:00');
$rattrap_borne  = getDolGlobalString('DOLIPOINTAGE_RATTRAPAGE_BORNE', '05:00');
$journal_chemin = getDolGlobalString('DOLIPOINTAGE_JOURNAL_CONTROLE', dolipointage_journal_chemin_defaut());

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>Alerte « pointeuse muette » et journal des envois</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">Alerte « pointeuse muette »</td>';
print '<td>';
print ajax_constantonoff('DOLIPOINTAGE_MUETTE_ACTIVE', [], $conf->entity, 0, 0, 1, '', 0, 1);
print '</td>';
print '<td class="opacitymedium">Si aucun badge n\'est reçu à l\'heure ci-dessous, un jour où au moins'
    . ' un salarié est attendu, un e-mail et un Telegram partent. Une fois par jour au plus.'
    . '<br><b>Demande une seconde tâche cron</b> chez l\'hébergeur, toutes les 15 minutes de 06:00'
    . ' à 13:59, qui appelle <span style="font-family:monospace">custom/dolipointage/scripts/run_cron_matin.php</span>.'
    . ' Sans elle, activer ici ne déclenche rien.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Heure du contrôle de la pointeuse</td>';
print '<td><input type="time" name="DOLIPOINTAGE_MUETTE_HEURE" class="flat" value="'
    . dol_escape_htmltag($muette_heure) . '" style="width:120px"></td>';
print '<td class="opacitymedium">Heure à laquelle au moins un badge doit être arrivé (défaut : 10:00).'
    . ' <b>C\'est cette heure qui compte</b>, pas celle de la tâche cron : le script la respecte lui-même.'
    . ' Seuls sont attendus les salariés dont le premier créneau du jour commence avant elle.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Heure du contrôle, le samedi</td>';
print '<td><input type="time" name="DOLIPOINTAGE_MUETTE_HEURE_SAMEDI" class="flat" value="'
    . dol_escape_htmltag($muette_samedi) . '" style="width:120px"></td>';
print '<td class="opacitymedium">Le samedi, l\'atelier ouvre plus tôt et ferme à midi : l\'heure de la'
    . ' semaine alerterait trop tard (défaut : 09:00). Un samedi où personne n\'est planifié ne déclenche'
    . ' rien, quelle que soit cette heure.</td>';
print '</tr>';

// ── LE CONTRÔLE DE RATTRAPAGE — 14/11/2026 ──────────────────────────────
print '<tr class="oddeven">';
print '<td>Contrôle de rattrapage du matin</td>';
print '<td>';
print ajax_constantonoff('DOLIPOINTAGE_RATTRAPAGE_ACTIVE', [], $conf->entity, 0, 0, 1, '', 0, 1);
print '</td>';
print '<td class="opacitymedium">Le contrôle du soir passe à 20:00 et ne voit pas ce qui arrive après lui.'
    . ' Un badge posé à 21:01 n\'est donc vérifié par personne — ni le soir, ni le lendemain.'
    . ' Ce contrôle envoie le matin un <b>complément au rapport du soir</b> avec les badges arrivés'
    . ' depuis son passage. <b>S\'il n\'y a rien, il n\'envoie rien</b> : le silence est le cas normal.'
    . '<br>Il utilise <b>la même tâche cron que l\'alerte ci-dessus</b> : rien de plus à créer chez'
    . ' l\'hébergeur. Au premier passage, faute de repère, il se tait.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Heure du rattrapage</td>';
print '<td><input type="time" name="DOLIPOINTAGE_RATTRAPAGE_HEURE" class="flat" value="'
    . dol_escape_htmltag($rattrap_heure) . '" style="width:120px"></td>';
print '<td class="opacitymedium">Avant que la journée commence (défaut : 06:00). Comme pour l\'alerte,'
    . ' c\'est cette heure qui compte et non celle de la tâche cron.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Ne rapporter que les badges avant</td>';
print '<td><input type="time" name="DOLIPOINTAGE_RATTRAPAGE_BORNE" class="flat" value="'
    . dol_escape_htmltag($rattrap_borne) . '" style="width:120px"></td>';
print '<td class="opacitymedium"><b>C\'est ce réglage qui décide, pas l\'heure ci-dessus</b> (défaut : 05:00).'
    . ' Un badge postérieur appartient à la journée qui commence : le contrôle du soir le verra, et le'
    . ' rapporter ici présenterait une arrivée normale comme un rattrapage. Le plus matinal connu est'
    . ' 05:58 — une heure de marge. À déplacer seulement si l\'atelier ouvre plus tôt.</td>';
print '</tr>';

// ── LE CHAMP DU FICHIER, RÉTROGRADÉ LE 14/11/2026 ───────────────────────
//
// Il ne désigne plus le journal : l'histoire des passages est en base, quatre-
// vingt-dix par contrôle. Il ne reste que la sortie brute — ce que PHP ne peut
// pas enregistrer, une erreur fatale avant le chargement du cœur, la ligne
// ÉCHEC des lanceurs.
//
// GARDÉ PLUTÔT QUE RETIRÉ, et renommé : un champ qui mentait devait cesser de
// mentir, mais la sortie brute reste la seule trace d'un plantage. Le retirer
// aurait supprimé une capacité pour corriger un libellé.
print '<tr class="oddeven">';
print '<td>Sortie brute des tâches cron</td>';
print '<td><input type="text" name="DOLIPOINTAGE_JOURNAL_CONTROLE" class="flat" value="'
    . dol_escape_htmltag($journal_chemin) . '" style="width:320px"></td>';
print '<td class="opacitymedium"><b>Facultatif.</b> Le journal des passages est désormais en base,'
    . ' et la page ci-dessous le lit — y compris pour répondre à « ce contrôle tourne-t-il encore ? »,'
    . ' ce qu\'aucun fichier ne sait dire.'
    . '<br>Ce champ ne sert plus qu\'à la <b>sortie brute</b> des tâches cron : une erreur fatale avant'
    . ' le chargement de Dolibarr, ou la ligne <span style="font-family:monospace">ÉCHEC</span> des'
    . ' lanceurs. Elle suppose une redirection <span style="font-family:monospace">&gt;&gt;</span>'
    . ' dans la tâche de l\'hébergeur ; son absence n\'est pas un défaut.'
    . '<br>Un fichier <span style="font-family:monospace">.log</span> du dossier de données du module :'
    . ' <span style="font-family:monospace">' . dol_escape_htmltag(dolipointage_dossier_fichiers()) . '</span>'
    . ' — hors racine web, et identique sur n\'importe quel hébergeur.'
    . ' — <a href="' . dol_buildpath('/dolipointage/admin/journal_controle.php', 1) . '">Voir le journal</a></td>';
print '</tr>';
print '</table>';

print '<br>';

// ── Jours fériés pris en compte — lecture seule ───────────────────────
//
// Le module n'a pas sa propre liste : il applique le dictionnaire « Jours
// fériés » de Dolibarr (lignes communes + pays de la société). On affiche ici
// ce qu'il en retient, avec les dates réelles, par la MÊME fonction que celle
// qui décide : ce qu'on lit est donc ce qui s'applique. Pas d'édition ici.
$fer_annee  = (int) dol_print_date(dol_now(), '%Y');
$fer_pays   = dolipointage_pays_societe();
$fer_lignes = dolipointage_feries_lignes($db);
$fer_regles = dolipointage_feries_regles_connues();

print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="7"><b>Jours fériés pris en compte</b></td></tr>';
print '<tr class="oddeven"><td colspan="7" class="opacitymedium">'
    . 'La liste vient du dictionnaire « Jours fériés » de Dolibarr : jours communs et jours du pays de la'
    . ' société (' . dol_escape_htmltag($fer_pays['code'] !== '' ? $fer_pays['code'] : 'non renseigné') . ').'
    . ' <b>Un jour désactivé dans le dictionnaire n\'est plus un jour férié du tout.</b>'
    . '<br><b>CHÔMÉ : cochez les jours où l\'atelier est FERMÉ.</b> Un jour coché n\'attend aucun badge : ni absence,'
    . ' ni alerte « pointeuse muette », et les heures prévues sont comptées à part sur le récapitulatif.'
    . ' Un jour décoché est un jour ouvré ordinaire — la pointeuse doit y parler, et une absence y reste une absence.'
    . '<br><b>PAYÉ : cochez les jours que l\'entreprise RÉMUNÈRE.</b> Ce n\'est pas la même question :'
    . ' un jour peut être chômé sans être payé. Les heures chômées apparaissent alors sur deux lignes distinctes'
    . ' — payées et non payées — dans le récapitulatif, le CSV et le classeur Excel.'
    . '<br><span class="opacitymedium">Le module ne calcule aucune majoration, aucun montant et aucune condition'
    . ' d\'ancienneté : il note ce que vous déclarez et il l\'exporte. Le comptable tranche.</span>'
    . '</td></tr>';

if (empty($fer_lignes)) {
    print '<tr class="oddeven"><td colspan="7">Aucun jour férié actif pour ce pays : le pointage n\'en applique aucun.</td></tr>';
} else {
    print '<input type="hidden" name="dp_feries_envoye" value="1">';
    print '<tr class="liste_titre"><td>Chômé</td><td>Payé</td><td>Code</td><td>Pays</td><td>Règle</td>'
        . '<td>' . $fer_annee . '</td><td>' . ($fer_annee + 1) . '</td></tr>';
    $fer_vus = [$fer_annee => [], $fer_annee + 1 => []];
    foreach ($fer_lignes as $fl) {
        if ($fl['dayrule'] === '' || $fl['dayrule'] === 'date') {
            $fer_regle = 'date fixe' . ($fl['year'] ? ' (' . $fl['year'] . ' seulement)' : '');
        } elseif (isset($fer_regles[$fl['dayrule']])) {
            $fer_regle = $fer_regles[$fl['dayrule']]['libelle'];
        } else {
            $fer_regle = 'règle « ' . $fl['dayrule'] . ' » inconnue — ignorée, par Dolibarr aussi';
        }
        print '<tr class="oddeven">';
        print '<td><input type="checkbox" name="DOLIPOINTAGE_FERIE_CHOME[]" value="'
            . dol_escape_htmltag($fl['code']) . '"' . (dolipointage_ferie_code_chome($fl['code']) ? ' checked' : '') . '></td>';
        print '<td><input type="checkbox" name="DOLIPOINTAGE_FERIE_PAYE[]" value="'
            . dol_escape_htmltag($fl['code']) . '"' . (dolipointage_ferie_code_paye($fl['code']) ? ' checked' : '') . '></td>';
        print '<td>' . dol_escape_htmltag($fl['code']) . '</td>';
        print '<td>' . ($fl['pays'] !== '' ? dol_escape_htmltag($fl['pays']) : '<span class="opacitymedium">tous</span>') . '</td>';
        print '<td>' . dol_escape_htmltag($fer_regle) . '</td>';
        foreach ([$fer_annee, $fer_annee + 1] as $fa) {
            $fd = dolipointage_ferie_date($fl, $fa);
            if ($fd === null) {
                print '<td class="opacitymedium">—</td>';
                continue;
            }
            $fts   = dol_mktime(12, 0, 0, (int) substr($fd, 5, 2), (int) substr($fd, 8, 2), $fa);
            $ftxt  = dol_print_date($fts, '%A %d/%m/%Y');
            $fnote = '';
            if (isset($fer_vus[$fa][$fd])) {
                $fnote = ' <span class="opacitymedium">— même jour que ' . dol_escape_htmltag($fer_vus[$fa][$fd]) . ', compté une fois</span>';
            } else {
                $fer_vus[$fa][$fd] = $fl['code'];
            }
            print '<td>' . dol_escape_htmltag($ftxt) . $fnote . '</td>';
        }
        print '</tr>';
    }
}

// Le dictionnaire n'est ouvert qu'aux administrateurs Dolibarr (admin/dict.php :
// $allowed = $user->admin) : le bouton ne s'affiche qu'à eux. id=32 est
// DICT_HRM_PUBLIC_HOLIDAY dans Dolibarr 22.
// ── La journée de solidarité ───────────────────────────────────────────
//
// Elle n'est pas fériée : c'est un jour TRAVAILLÉ, souvent le lundi de
// Pentecôte, que le dictionnaire de Dolibarr ne connaît pas — il ne déclare
// que le dimanche. Rien n'est coché par défaut : un jour travaillé mal nommé
// vaut mieux qu'un jour inventé.
print '<tr class="oddeven"><td colspan="7">';
print '<input type="checkbox" name="DOLIPOINTAGE_SOLIDARITE_PENTECOTE" value="1"'
    . (getDolGlobalInt('DOLIPOINTAGE_SOLIDARITE_PENTECOTE', 0) ? ' checked' : '') . '> ';
print '<b>Le lundi de Pentecôte est notre journée de solidarité</b> — jour travaillé, nommé comme tel'
    . ' sur le récapitulatif. ';
print 'Autre date : <input type="text" name="DOLIPOINTAGE_SOLIDARITE_DATE" class="flat" style="width:120px"'
    . ' placeholder="AAAA-MM-JJ" value="' . dol_escape_htmltag(getDolGlobalString('DOLIPOINTAGE_SOLIDARITE_DATE', '')) . '">';
print ' <span class="opacitymedium">— si cette date est renseignée, elle l\'emporte sur la case.</span>';
print '</td></tr>';

print '<tr class="oddeven"><td colspan="7">';
if (!empty($user->admin)) {
    print '<a class="button smallpaddingimp" href="' . DOL_URL_ROOT . '/admin/dict.php?id=32">Modifier la liste</a>';
    print ' <span class="opacitymedium">— ouvre le dictionnaire « Jours fériés » de Dolibarr.</span>';
} else {
    print '<span class="opacitymedium">La liste se modifie dans le dictionnaire « Jours fériés » de Dolibarr,'
        . ' réservé aux administrateurs.</span>';
}
print '</td></tr>';
print '</table>';

print '<br>';

// ── Justification des dépassements ────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>Justification des dépassements</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">Seuil de justification</td>';
print '<td><input type="number" name="DOLIPOINTAGE_SEUIL_HSUP" class="flat" value="' . $seuil_hsup . '" min="0" max="480" style="width:80px"> min</td>';
print '<td class="opacitymedium">Au-delà de ce dépassement, une justification est demandée au salarié. '
    . 'Surchargeable employé par employé. '
    . '<b>Sans effet sur les employés sans planning</b> : leur horaire théorique est un forfait par défaut.</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Délai après la fin du mois</td>';
print '<td><input type="number" name="DOLIPOINTAGE_HSUP_JOURS_GRACE" class="flat" value="' . $hsup_grace . '" min="0" max="31" style="width:80px"> jours</td>';
// Ce réglage gouverne TROIS choses depuis le 4.11, et n'en nommait qu'une :
// justifier un dépassement, mais aussi supprimer, corriger ou restaurer un
// pointage. Une seule règle, trois usages — autant que la phrase le dise.
print '<td class="opacitymedium">Le mois précédent reste <b>ouvert</b> jusqu\'à ce jour du mois courant. '
    . 'Passé ce délai il est <b>clos</b> : on n\'y justifie plus un dépassement, et l\'on n\'y '
    . 'supprime, corrige ni restaure plus un pointage — sauf dérogation, qui laisse sa trace '
    . 'sur la ligne concernée. '
    . 'À zéro, un dépassement du 31 ne serait justifiable que le 31.</td>';
print '</tr>';

print '</table>';

print '<br>';

// ── Alertes et responsable ────────────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>Alertes et responsable</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">' . $langs->trans('ParamRetardDefaut') . '</td>';
print '<td><input type="number" name="DOLIPOINTAGE_RETARD_DEFAUT" class="flat" value="' . $retard_defaut . '" min="0" max="60" style="width:80px"> min</td>';
print '<td class="opacitymedium">Tolérance appliquée si aucun seuil individuel n\'est défini pour l\'employé</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>' . $langs->trans('ParamResponsable') . '</td>';
print '<td>';
print '<select name="DOLIPOINTAGE_RESPONSABLE_ID" class="flat minwidth200">';
foreach ($list_users as $uid => $uname) {
    print '<option value="' . $uid . '"' . ($responsable_id == $uid ? ' selected' : '') . '>'
        . dol_escape_htmltag($uname) . '</option>';
}
print '</select>';
print '</td>';
print '<td class="opacitymedium">Utilisateur Dolibarr qui recevra les alertes de retard et d\'anomalie</td>';
print '</tr>';

// Adresse libre, prioritaire sur celle du chef d'atelier : elle permet de
// viser une boîte partagée (rh@, atelier@) sans dépendre d'un compte
// nominatif, et de continuer à recevoir les alertes quand le responsable
// change.
// TYPE « text » ET NON « email », depuis le 29/09/2026.
//
// Le code accepte plusieurs destinataires séparés par une virgule ou un
// point-virgule — décision du client, Romain ET DOLIEXPERT. Le navigateur, lui,
// refusait « a@x.fr,b@y.fr » sur un champ de type email : le formulaire ne
// partait pas, et il a fallu écrire la seconde adresse directement en base.
// Pire, tant que le champ refusait la liste, ENREGISTRER L'ÉCRAN ÉCRASAIT LA
// SECONDE ADRESSE sans le dire — le canal se réduisait à un destinataire à la
// première visite venue.
print '<tr class="oddeven">';
print '<td>E-mail des alertes</td>';
print '<td><input type="text" name="DOLIPOINTAGE_ALERTE_EMAIL" class="flat minwidth200"'
    . ' value="' . dol_escape_htmltag($alerte_email) . '" placeholder="atelier@exemple.fr, prestataire@exemple.fr" style="width:260px"></td>';
print '<td class="opacitymedium">Destinataires du contrôle du soir et de l\'alerte « pointeuse muette ».'
    . ' <b>Plusieurs adresses possibles</b>, séparées par des virgules ou des points-virgules —'
    . ' le client en a demandé deux le 24/09/2026. Laissez vide pour utiliser l\'adresse '
    . 'du chef d\'atelier ci-dessus.</td>';
print '</tr>';

// L'adresse de supervision — constat 4.21.
//
// CE N'EST PAS UNE COPIE DU RAPPORT, et c'est tout le point. Une copie cachée
// aurait envoyé à un tiers les noms des salariés et leurs anomalies de
// présence, à l'insu de tous. Ce destinataire-ci ne reçoit que la panne, sans
// aucun nom, et uniquement quand un canal tombe.
print '<tr class="oddeven">';
print '<td>E-mail de supervision</td>';
print '<td><input type="email" name="DOLIPOINTAGE_SUPERVISION_EMAIL" class="flat minwidth200"'
    . ' value="' . dol_escape_htmltag($supervision_email) . '" placeholder="(vide)" style="width:260px"></td>';
print '<td class="opacitymedium"><b>Prévenu uniquement quand un canal d\'alerte échoue</b> — jamais '
    . 'sur un contrôle normal. Le message dit quel canal est tombé et combien de lignes attendaient ; '
    . '<b>il ne contient aucun nom de salarié</b>, et le rapport lui-même ne lui est pas envoyé.'
    . '<br>Destiné au prestataire, pour savoir que le mécanisme est vivant. Laissez vide pour n\'envoyer '
    . 'à personne.</td>';
print '</tr>';
print '</table>';

print '<br>';

// ── Alertes Telegram ──────────────────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>Alertes Telegram</b></td></tr>';

// Le jeton donne le droit d'emettre au nom du bot : il n'a pas a rester
// lisible a l'ecran, ni recopiable depuis le source de la page. On n'envoie au
// navigateur que ses quatre derniers caracteres, assez pour le reconnaitre.
$token_defini = ($telegram_token !== '');
$token_masque = $token_defini
    ? str_repeat('•', 12) . substr($telegram_token, -4)
    : '';

print '<tr class="oddeven">';
print '<td class="titlefield">Token Bot Telegram</td>';
print '<td>';
print '<input type="text" id="dp_tg_token" name="DOLIPOINTAGE_TELEGRAM_TOKEN" class="flat"'
    . ' value="' . dol_escape_htmltag($token_masque) . '"'
    . ' placeholder="123456789:ABCdef..." style="width:320px"'
    . ($token_defini ? ' readonly' : '') . '>';
// Vaut 1 d'emblee quand aucun jeton n'est enregistre : la premiere saisie doit
// pouvoir s'enregistrer sans passer par le bouton.
print '<input type="hidden" id="dp_tg_change" name="DOLIPOINTAGE_TELEGRAM_TOKEN_CHANGE" value="' . ($token_defini ? '0' : '1') . '">';
if ($token_defini) {
    print ' <button type="button" class="button smallpaddingimp" id="dp_tg_edit">Modifier</button>';
}
print '</td>';
print '<td class="opacitymedium">Token du bot Telegram — obtenu via @BotFather.'
    . ($token_defini ? ' Masqué : cliquez sur Modifier pour le remplacer.' : '')
    . '</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Chat ID Telegram</td>';
print '<td>';
print '<input type="text" name="DOLIPOINTAGE_TELEGRAM_CHAT_ID" class="flat" value="' . dol_escape_htmltag($telegram_chat_id) . '" placeholder="6552089458" style="width:200px">';
print '</td>';
print '<td class="opacitymedium">Chat ID du destinataire — obtenu via api.telegram.org/bot.../getUpdates</td>';
print '</tr>';


print '<tr class="oddeven">';
print '<td>Heure vérification sorties manquantes</td>';
print '<td><input type="time" name="DOLIPOINTAGE_HEURE_CRON" class="flat" value="' . dol_escape_htmltag($heure_cron) . '" style="width:120px"></td>';
// Une seule explication, dans la troisième colonne comme sur toutes les autres
// lignes de cet écran. Elle disait la même chose à deux endroits, la seconde
// fois en plus court.
//
// Ce réglage sert à créer le travail planifié à la bonne heure. Une fois
// celui-ci créé, c'est sa propre fiche qui commande : le dire évite de chercher
// pourquoi un changement ici reste sans effet.
// CE TEXTE ENVOYAIT AU MAUVAIS ENDROIT, et c'est ce qui le rendait dangereux.
//
// Il renvoyait à « Outils d'administration → Travaux planifiés » pour changer
// l'heure. Sur cette instance, l'heure réelle est celle de la tâche cron de
// l'hébergeur, qui appelle scripts/run_cron.php directement — le travail
// planifié de Dolibarr n'est jamais exécuté, et il est déclaré désactivé.
//
// Les deux valaient 20:00 par coïncidence : personne ne pouvait s'en
// apercevoir avant de changer l'un en croyant changer l'autre. Constat 4.30.
print '<td class="opacitymedium">'
    . 'Heure de référence, <b>indicative sur cette instance</b>.'
    . '<br><b>L\'heure réelle du contrôle est celle de la tâche cron de l\'hébergeur</b>'
    . ' — cPanel → Tâches cron —, qui appelle directement'
    . ' <span style="font-family:monospace">custom/dolipointage/scripts/run_cron.php</span>.'
    . ' Modifier le champ ci-contre ne la change pas.'
    . '<br>Le compte rendu de chaque passage est dans le fichier journal de cette'
    . ' tâche, et <b>nulle part ailleurs</b> : ni dans les Travaux planifiés, dont la'
    . ' fiche reste figée, ni dans le journal Dolibarr.'
    . '</td>';
print '</tr>';
print '</table>';



print '<br>';
print '<div class="center">';
print '<input type="submit" class="button button-save" value="' . $langs->trans('Save') . '">';
print '</div>';

print '</form>';

// ── Obligation de justifier ───────────────────────────────────────────
//
// HORS du formulaire principal, et volontairement. Ce réglage ne s'enregistre
// pas avec les autres : il ne vit pas dans une constante mais dans la ligne de
// chaque employé, et il n'a d'effet que lorsqu'on le déclenche exprès.
//
// Deux boutons plutôt qu'une case à cocher. L'état peut être mixte, et une
// case unique devrait alors afficher coché ou décoché — faux dans les deux
// sens pour une partie de l'atelier. Les deux boutons ne prétendent rien : ils
// proposent un geste, et la phrase au-dessus dit où en est l'atelier.
print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2"><b>Obligation de justifier</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">État actuel</td>';
print '<td>';
if ($oblig_total === 0) {
    print '<span class="opacitymedium">Aucun employé dans le périmètre du pointage.</span>';
} elseif ($oblig_total === 1) {
    // Un seul employé au périmètre : les phrases au pluriel deviendraient
    // fausses, et « 1 employé sur 1 » se lit mal.
    print ($oblig_actifs === 1)
        ? "<b>Le seul employé du périmètre</b> doit expliquer ses écarts."
        : "<b>Le seul employé du périmètre</b> n'est pas tenu d'expliquer ses écarts.";
} elseif ($oblig_actifs === $oblig_total) {
    print '<b>Les ' . $oblig_total . ' employés</b> doivent expliquer leurs écarts.';
} elseif ($oblig_actifs === 0) {
    print 'Aucun des <b>' . $oblig_total . ' employés</b> n\'est tenu d\'expliquer ses écarts.';
} else {
    $dispenses = $oblig_total - $oblig_actifs;
    print '<b>' . $oblig_actifs . ' employé' . ($oblig_actifs > 1 ? 's' : '')
        . ' sur ' . $oblig_total . '</b> doi' . ($oblig_actifs > 1 ? 'vent' : 't')
        . ' expliquer ' . ($oblig_actifs > 1 ? 'leurs écarts' : 'ses écarts') . '.';
    print ' <span class="opacitymedium">'
        . ($dispenses > 1
            ? 'Les ' . $dispenses . ' autres voient la fenêtre, mais peuvent la fermer.'
            : "L'autre voit la fenêtre, mais peut la fermer.")
        . '</span>';
}
print '</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Appliquer à tous</td>';
print '<td>';
foreach ([
    'justif_globale_on'  => ['Cocher tous les employés',   'Chaque employé devra expliquer ses écarts avant de fermer la fenêtre.'],
    'justif_globale_off' => ['Décocher tous les employés', 'La fenêtre s\'ouvrira toujours sur l\'écart, mais restera fermable.'],
] as $act => $b) {
    print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST" style="display:inline">';
    print '<input type="hidden" name="token" value="' . newToken() . '">';
    print '<input type="hidden" name="action" value="' . $act . '">';
    print '<input type="submit" class="button" value="' . dol_escape_htmltag($b[0]) . '"'
        . ' title="' . dol_escape_htmltag($b[1]) . '"'
        . ' style="margin-right:8px">';
    print '</form>';
}
print '<br><span class="opacitymedium" style="font-size:12px">'
    . 'Coche ou décoche tous les employés. Vous pouvez ensuite ajuster individuellement dans '
    . '<a href="setup_employees.php">Paramètres employés</a>.</span>';
print '</td>';
print '</tr>';

print '</table>';

// ── Pointeuse NFC — Clé API ───────────────────────────────────────────
$apikey = getDolGlobalString('DOLIPOINTAGE_API_KEY', '');
if (strpos($apikey, 'dolcrypt:') === 0 && function_exists('dolDecrypt')) {
    $apikey = dolDecrypt($apikey);
}

print '<br>';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="2"><b>Pointeuse NFC</b></td></tr>';

print '<tr class="oddeven">';
print '<td class="titlefield">Clé API de la pointeuse</td>';
print '<td>';
// La clé donne le droit d'envoyer des pointages au module. Elle restait lisible
// à l'écran, dans un champ de 340 pixels : projetée en réunion, elle est lue par
// toute la salle ; présente dans le source de la page, elle se recopie sans
// laisser de trace.
//
// Elle n'est plus envoyée au navigateur que si on la demande explicitement — et
// il FAUT pouvoir la demander : quelqu'un doit la lire une fois pour configurer
// le firmware de la pointeuse. C'est la lecture par inadvertance qu'on
// supprime, pas la lecture.
$apikey_visible = ((int) GETPOST('voir_apikey', 'int') === 1);

if ($apikey !== '' && $apikey_visible) {
    print '<input type="text" class="flat" readonly value="' . dol_escape_htmltag($apikey) . '" style="width:340px" onclick="this.select();">';
    print ' <a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '" class="button smallpaddingimp">Masquer</a>';
    print '<div style="font-size:11px;color:#b45309;margin-top:4px">Cette clé est affichée en clair.'
        . ' Ne projetez pas cet écran et ne le laissez pas ouvert.</div>';
} elseif ($apikey !== '') {
    print '<input type="text" class="flat" readonly style="width:340px"'
        . ' value="' . dol_escape_htmltag(str_repeat('•', 24) . substr($apikey, -4)) . '">';
    print ' <a href="' . dol_escape_htmltag($_SERVER['PHP_SELF']) . '?voir_apikey=1" class="button smallpaddingimp">Afficher</a>';
} else {
    print '<span class="error">Clé illisible sur cette instance — cliquez sur « Régénérer » ci-dessous.</span>';
}
print '</td></tr>';

print '<tr class="oddeven">';
print '<td>Endpoint</td>';
print '<td class="opacitymedium">' . dol_escape_htmltag(DOL_MAIN_URL_ROOT) . '/custom/dolipointage/public/api_pointer.php</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>Régénérer la clé</td>';
print '<td>';
print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST" onsubmit="return confirm(\'Régénérer la clé ? Toute pointeuse déjà configurée devra recevoir la nouvelle clé.\');">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="regen_apikey">';
print '<input type="submit" class="button" value="Régénérer la clé">';
print '</form>';
print '</td></tr>';
print '</table>';

// « Modifier » vide le champ masqué et arme le drapeau : sans clic, le POST
// laisse le jeton en base intact.
print '<script>';
print '(function(){';
print '  var b=document.getElementById("dp_tg_edit");';
print '  if(!b) return;';
print '  b.addEventListener("click",function(){';
print '    var i=document.getElementById("dp_tg_token");';
print '    i.readOnly=false; i.value=""; i.focus();';
print '    document.getElementById("dp_tg_change").value="1";';
print '    b.disabled=true;';
print '  });';
print '})();';
print '</script>';

llxFooter();
$db->close();