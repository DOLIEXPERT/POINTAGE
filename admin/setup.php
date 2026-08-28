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
        dolibarr_set_const($db, 'DOLIPOINTAGE_ALERTE_EMAIL',     GETPOST('DOLIPOINTAGE_ALERTE_EMAIL', 'alphanohtml'), 'chaine', 0, '', $conf->entity);

        setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
        header('Location: ' . $_SERVER['PHP_SELF']);
        exit;
    }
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
$telegram_token   = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_TOKEN',   '');
$telegram_chat_id = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_CHAT_ID', '');
$heure_cron       = getDolGlobalString('DOLIPOINTAGE_HEURE_CRON',        '20:00');
$alerte_email     = getDolGlobalString('DOLIPOINTAGE_ALERTE_EMAIL',      '');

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
print '<td class="opacitymedium">Le mois précédent reste justifiable jusqu\'à ce jour du mois courant. '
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
print '<tr class="oddeven">';
print '<td>E-mail des alertes</td>';
print '<td><input type="email" name="DOLIPOINTAGE_ALERTE_EMAIL" class="flat minwidth200"'
    . ' value="' . dol_escape_htmltag($alerte_email) . '" placeholder="atelier@exemple.fr" style="width:260px"></td>';
print '<td class="opacitymedium">Destinataire du contrôle du soir. Laissez vide pour utiliser l\'adresse '
    . 'du chef d\'atelier ci-dessus.</td>';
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
print '<td class="opacitymedium">'
    . 'Heure de première exécution du travail planifié « DoliPointage — contrôle des sorties '
    . 'manquantes », créé à l\'activation du module (défaut : 20:00). Pour modifier sa '
    . 'programmation ensuite, passez par '
    . '<a href="' . DOL_URL_ROOT . '/cron/list.php">Outils d\'administration → Travaux planifiés</a>. '
    . 'Le contrôle ne s\'exécute que si une tâche cron de l\'hébergeur appelle Dolibarr.'
    . '</td>';
print '</tr>';
print '</table>';



print '<br>';
print '<div class="center">';
print '<input type="submit" class="button button-save" value="' . $langs->trans('Save') . '">';
print '</div>';

print '</form>';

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