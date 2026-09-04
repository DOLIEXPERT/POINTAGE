<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Page d'administration — Association badges NFC ↔ employés (DOLIPOINTAGE)
 *
 * Onglet "Badges" de l'espace de configuration du module.
 *
 * Deux zones :
 *   1) Badges en attente d'attribution : UID inconnus vus par la pointeuse,
 *      affichés en temps réel pour enrôlement en un clic.
 *   2) Tableau employé → UID : vue de référence et édition manuelle.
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

if (!$user->hasRight('dolipointage', 'gerer_acces')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled)) { accessforbidden('Module DOLIPOINTAGE non activé'); }

$action = GETPOST('action', 'aZ09');

// ─────────────────────────────────────────────────────────────────────
// LISTE DES EMPLOYÉS (avec repli sur les admins si vide)
// ─────────────────────────────────────────────────────────────────────
$list_users = [];
// Le périmètre est lu ici, mais il NE FILTRE PAS la liste : cet écran doit
// continuer de montrer le badge d'un employé sorti du périmètre — c'est
// justement celui dont on vient chercher la trace. Il sert seulement à dire
// si un refus enregistré est encore d'actualité, ou s'il appartient au passé.
$perimetre = [];
$sql_users = "SELECT u.rowid, u.firstname, u.lastname, c.concerne_pointage"
    . " FROM " . MAIN_DB_PREFIX . "user u"
    . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
    . "   ON c.fk_user = u.rowid AND c.entity = " . (int)$conf->entity
    . " WHERE u.statut = 1 AND u.entity IN (0, " . (int)$conf->entity . ")"
    . " AND u.employee = 1"
    . " ORDER BY u.lastname ASC";
$resql_users = $db->query($sql_users);
if ($resql_users) {
    while ($obj = $db->fetch_object($resql_users)) {
        $list_users[$obj->rowid] = trim($obj->firstname . ' ' . $obj->lastname);
        // NULL ou 1 le laisse dedans, seul un 0 explicite l'en sort — la même
        // règle que partout ailleurs dans le module.
        $perimetre[$obj->rowid] = ($obj->concerne_pointage === null)
            || ((int) $obj->concerne_pointage === 1);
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
// TRAITEMENTS POST
// ─────────────────────────────────────────────────────────────────────

// ── Enregistrement de la grille employé → UID (édition manuelle) ────
if ($action === 'save' && $user->hasRight('dolipointage', 'gerer_acces')) {
    $error = 0;
    $now = dol_now();

    $submitted = [];
    foreach (array_keys($list_users) as $uid_user) {
        $raw = (string) GETPOST('uid_' . $uid_user, 'alphanohtml');
        $submitted[$uid_user] = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', $raw));
    }

    $seen = [];
    foreach ($submitted as $uid_user => $hex) {
        if ($hex === '') { continue; }
        if (isset($seen[$hex])) {
            $error++;
            setEventMessages('UID en double : ' . $hex . ' est attribué à plusieurs employés.', null, 'errors');
        }
        $seen[$hex] = $uid_user;
    }

    // Le libelle suit le badge : il n'a de sens que s'il y en a un.
    $submitted_lbl = [];
    foreach ($list_users as $uid_user => $uname) {
        $submitted_lbl[$uid_user] = trim((string) GETPOST('label_' . (int) $uid_user, 'alphanohtml'));
    }

    if (!$error) {
        $current = [];
        $sqlc = "SELECT rowid, fk_user, uid_hex, label FROM " . MAIN_DB_PREFIX . "dolipointage_badges"
            . " WHERE entity = " . (int)$conf->entity;
        $resc = $db->query($sqlc);
        if ($resc) {
            while ($o = $db->fetch_object($resc)) {
                $current[$o->fk_user] = ['rowid' => $o->rowid, 'uid' => $o->uid_hex,
                                         'label' => (string) $o->label];
            }
            $db->free($resc);
        }

        $db->begin();
        $ok = true;
        foreach ($submitted as $uid_user => $hex) {
            $has = isset($current[$uid_user]);

            if ($hex === '') {
                if ($has) {
                    $r = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_badges"
                        . " WHERE rowid = " . (int)$current[$uid_user]['rowid']);
                    if (!$r) { $ok = false; break; }
                }
            } elseif ($has) {
                $lbl_new = isset($submitted_lbl[$uid_user]) ? $submitted_lbl[$uid_user] : '';
                if ($current[$uid_user]['uid'] !== $hex
                    || $current[$uid_user]['label'] !== $lbl_new) {
                    $r = $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_badges"
                        . " SET uid_hex = '" . $db->escape($hex) . "',"
                        . " label = " . ($lbl_new === '' ? "NULL" : "'" . $db->escape($lbl_new) . "'")
                        . " WHERE rowid = " . (int)$current[$uid_user]['rowid']);
                    if (!$r) { $ok = false; break; }
                }
            } else {
                $lbl_new = isset($submitted_lbl[$uid_user]) ? $submitted_lbl[$uid_user] : '';
                $r = $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_badges"
                    . " (entity, fk_user, uid_hex, uid_type, label, revoked, date_creation)"
                    . " VALUES (" . (int)$conf->entity . ", " . (int)$uid_user . ", '"
                    . $db->escape($hex) . "', 'MIFARE', "
                    . ($lbl_new === '' ? "NULL" : "'" . $db->escape($lbl_new) . "'")
                    . ", 0, '" . $db->idate($now) . "')");
                if (!$r) { $ok = false; break; }
            }
        }

        if ($ok) {
            $db->commit();
            // Au passage, nettoie les pending qui viennent d'être attribués
            $db->query("DELETE p FROM " . MAIN_DB_PREFIX . "dolipointage_pending_badges p"
                . " INNER JOIN " . MAIN_DB_PREFIX . "dolipointage_badges b"
                . " ON b.uid_hex = p.uid_hex AND b.entity = p.entity"
                . " WHERE p.entity = " . (int)$conf->entity);
            setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
            header('Location: ' . $_SERVER['PHP_SELF']);
            exit;
        } else {
            $db->rollback();
            setEventMessages('Erreur d\'enregistrement : ' . $db->lasterror()
                . ' (un UID est peut-être déjà attribué à un employé non listé)', null, 'errors');
        }
    }
}

// ── Attribution d'un badge en attente à un employé (1 clic) ─────────
if ($action === 'associate' && $user->hasRight('dolipointage', 'gerer_acces')) {
    $uid     = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) GETPOST('uid', 'alphanohtml')));
    $fk_user = (int) GETPOST('fk_user', 'int');

    if ($uid === '' || $fk_user <= 0) {
        setEventMessages('UID ou employé invalide.', null, 'errors');
    } elseif (!isset($list_users[$fk_user])) {
        setEventMessages('Employé introuvable ou inactif.', null, 'errors');
    } else {
        $db->begin();
        $ok = true;
        $now_sql = $db->idate(dol_now());

        // Si cet employé a déjà un badge → on REMPLACE (mode 1 badge/employé)
        $rex = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_badges"
            . " WHERE fk_user = " . $fk_user . " AND entity = " . (int)$conf->entity . " LIMIT 1");
        if ($rex && $db->num_rows($rex) > 0) {
            $existing = $db->fetch_object($rex);
            $r1 = $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_badges"
                . " SET uid_hex = '" . $db->escape($uid) . "'"
                . " WHERE rowid = " . (int)$existing->rowid);
            if (!$r1) { $ok = false; }
        } else {
            $r1 = $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_badges"
                . " (entity, fk_user, uid_hex, uid_type, revoked, date_creation)"
                . " VALUES (" . (int)$conf->entity . ", " . $fk_user . ", '"
                . $db->escape($uid) . "', 'MIFARE', 0, '" . $now_sql . "')");
            if (!$r1) { $ok = false; }
        }
        if ($rex) { $db->free($rex); }

        if ($ok) {
            $r2 = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_pending_badges"
                . " WHERE uid_hex = '" . $db->escape($uid) . "'"
                . " AND entity = " . (int)$conf->entity);
            if (!$r2) { $ok = false; }
        }

        if ($ok) {
            $db->commit();
            setEventMessages('Badge ' . $uid . ' attribué à ' . $list_users[$fk_user] . '.', null, 'mesgs');
        } else {
            $db->rollback();
            setEventMessages('Erreur : ' . $db->lasterror()
                . ' (cet UID est peut-être déjà attribué à un autre employé)', null, 'errors');
        }
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ── Retirer un badge en attente sans l'attribuer ────────────────────
if ($action === 'ignore' && $user->hasRight('dolipointage', 'gerer_acces')) {
    $uid = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string) GETPOST('uid', 'alphanohtml')));
    if ($uid !== '') {
        $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_pending_badges"
            . " WHERE uid_hex = '" . $db->escape($uid) . "'"
            . " AND entity = " . (int)$conf->entity);
        setEventMessages('Badge ' . $uid . ' retiré de la liste d\'attente.', null, 'mesgs');
    }
    header('Location: ' . $_SERVER['PHP_SELF']);
    exit;
}

// ─────────────────────────────────────────────────────────────────────
// LECTURE POUR AFFICHAGE
// ─────────────────────────────────────────────────────────────────────

// Badges actuels : fk_user => uid_hex
$badges = [];
// Et, à part, les présentations refusées faute de périmètre. Dans un tableau
// séparé et non dans $badges, qui est une simple chaîne consommée à trois
// endroits — en changer la forme casserait le reste de l'écran.
$refus  = [];
// 4.37.e — label et uid_type existent en colonnes : le premier n'etait NI
// ecrit NI lu, le second ecrit a l'enrolement puis jamais affiche. Le jour ou
// un employe a deux badges ou en perd un, la liste ne montrait que des
// identifiants hexadecimaux.
$libelles = [];
$sqlb = "SELECT fk_user, uid_hex, uid_type, label, refus_perimetre_dt, refus_perimetre_nb"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_badges"
    . " WHERE entity = " . (int)$conf->entity . " AND revoked = 0";
$resb = $db->query($sqlb);
if ($resb) {
    while ($o = $db->fetch_object($resb)) {
        $badges[$o->fk_user]   = $o->uid_hex;
        $libelles[$o->fk_user] = ['label' => (string) $o->label, 'type' => (string) $o->uid_type];
        // NULL = jamais refusé. Un compteur à zéro ne peut pas exister : la
        // colonne n'est écrite qu'au premier refus, et elle vaut 1 dès lors.
        if ($o->refus_perimetre_nb !== null && (int) $o->refus_perimetre_nb > 0) {
            $refus[$o->fk_user] = [
                'nb' => (int) $o->refus_perimetre_nb,
                'dt' => $o->refus_perimetre_dt,
            ];
        }
    }
    $db->free($resb);
}

// Badges en attente : on filtre ceux déjà attribués entre temps
$pending = [];
$sqlp = "SELECT p.uid_hex, p.first_seen, p.last_seen, p.scan_count"
    . " FROM " . MAIN_DB_PREFIX . "dolipointage_pending_badges p"
    . " WHERE p.entity = " . (int)$conf->entity
    . " AND NOT EXISTS ("
    . "   SELECT 1 FROM " . MAIN_DB_PREFIX . "dolipointage_badges b"
    . "   WHERE b.uid_hex = p.uid_hex AND b.entity = p.entity)"
    . " ORDER BY p.last_seen DESC";
$resp = $db->query($sqlp);
if ($resp) {
    while ($o = $db->fetch_object($resp)) {
        $pending[] = $o;
    }
    $db->free($resp);
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
$page_name = 'Badges NFC';
llxHeader('', $page_name, '');

// Rafraichissement auto tant qu'il y a des pending (pour voir arriver les
// badges en temps reel pendant que l'admin scanne a la pointeuse).
if (!empty($pending)) {
    print '<meta http-equiv="refresh" content="8">';
}

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">'
    . $langs->trans('BackToModuleList') . '</a>';
print load_fiche_titre($page_name, $linkback, 'dolipointage@dolipointage');

$head = dolipointage_admin_prepare_head();
print dol_get_fiche_head($head, 'badges', $langs->trans('ModuleDolipointageDescription'), -1, 'dolipointage@dolipointage');

// ── Encart "Badges en attente" ──────────────────────────────────────
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td colspan="3"><b>Badges en attente d\'attribution</b>';
if (!empty($pending)) {
    print ' <span class="badge badge-warning">' . count($pending) . '</span>';
}
print ' &nbsp;&nbsp;<a href="' . $_SERVER['PHP_SELF'] . '" class="button button-save" style="padding:2px 8px;font-size:0.85em;">Actualiser</a>';
print '</td></tr>';

if (empty($pending)) {
    print '<tr class="oddeven"><td colspan="3" class="opacitymedium">';
    print 'Aucun badge en attente. Présente un badge non attribué à la pointeuse, il apparaîtra ici dans les secondes qui suivent.';
    print '</td></tr>';
} else {
    foreach ($pending as $p) {
        print '<tr class="oddeven">';

        // Colonne 1 : UID + métadonnées
        print '<td class="titlefield"><code style="font-size:1.1em;">' . dol_escape_htmltag($p->uid_hex) . '</code><br>';
        print '<span class="opacitymedium small">';
        print 'vu ' . dol_print_date($db->jdate($p->last_seen), 'dayhour');
        if ($p->scan_count > 1) { print ' &middot; ' . (int)$p->scan_count . ' scans'; }
        print '</span></td>';

        // Colonne 2 : formulaire d'attribution
        print '<td>';
        print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST" style="display:inline-block;margin:0;">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="associate">';
        print '<input type="hidden" name="uid" value="' . dol_escape_htmltag($p->uid_hex) . '">';
        print '<select name="fk_user" class="flat minwidth200" required>';
        print '<option value="">— Attribuer à… —</option>';
        foreach ($list_users as $uid_user => $uname) {
            $suffix = '';
            if (isset($badges[$uid_user]) && $badges[$uid_user] !== '') {
                $suffix = ' (remplacera ' . substr($badges[$uid_user], 0, 8) . '…)';
            }
            print '<option value="' . (int)$uid_user . '">' . dol_escape_htmltag($uname . $suffix) . '</option>';
        }
        print '</select> ';
        print '<input type="submit" class="button button-save" value="Associer">';
        print '</form>';
        print '</td>';

        // Colonne 3 : ignorer
        print '<td style="text-align:right;">';
        print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST" style="display:inline-block;margin:0;" onsubmit="return confirm(\'Retirer cet UID de la liste d\\\'attente ?\');">';
        print '<input type="hidden" name="token" value="' . newToken() . '">';
        print '<input type="hidden" name="action" value="ignore">';
        print '<input type="hidden" name="uid" value="' . dol_escape_htmltag($p->uid_hex) . '">';
        print '<input type="submit" class="button" value="Ignorer">';
        print '</form>';
        print '</td>';

        print '</tr>';
    }
}
print '</table>';
print '<br>';

// ── Tableau employé → UID (édition manuelle) ────────────────────────
print '<span class="opacitymedium">Édition manuelle. Saisis ou modifie directement l\'UID d\'un employé ; '
    . 'laisse le champ vide pour retirer son badge. L\'UID s\'écrit en hexadécimal, par ex. <b>04A3B2C1</b>.</span>';
print '<br><br>';

print '<form action="' . $_SERVER['PHP_SELF'] . '" method="POST">';
print '<input type="hidden" name="token" value="' . newToken() . '">';
print '<input type="hidden" name="action" value="save">';

print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>Employé</td>';
print '<td>UID du badge NFC</td>';
print '<td>Libellé</td>';
print '<td>État</td>';
print '</tr>';

if (empty($list_users)) {
    print '<tr class="oddeven"><td colspan="4">Aucun employé actif trouvé.</td></tr>';
} else {
    foreach ($list_users as $uid_user => $uname) {
        $val = isset($badges[$uid_user]) ? $badges[$uid_user] : '';
        print '<tr class="oddeven">';
        print '<td class="titlefield">' . dol_escape_htmltag($uname) . '</td>';
        print '<td><input type="text" name="uid_' . (int)$uid_user . '" class="flat" value="'
            . dol_escape_htmltag($val) . '" placeholder="04A3B2C1" maxlength="32"'
            . ' style="width:220px; font-family:monospace; text-transform:uppercase;"></td>';
        $lib_cur = isset($libelles[$uid_user]) ? $libelles[$uid_user]['label'] : '';
        $typ_cur = isset($libelles[$uid_user]) ? $libelles[$uid_user]['type']  : '';
        print '<td><input type="text" name="label_' . (int)$uid_user . '" class="flat" value="'
            . dol_escape_htmltag($lib_cur) . '" placeholder="porte-clés, carte bleue…" maxlength="64"'
            . ' style="width:170px;"' . ($val === '' ? ' disabled' : '') . '>';
        if ($typ_cur !== '') {
            print '<br><small class="opacitymedium">' . dol_escape_htmltag($typ_cur) . '</small>';
        }
        print '</td>';

        print '<td>' . ($val !== ''
            ? '<span class="badge badge-success">Badge attribué</span>'
            : '<span class="opacitymedium">— aucun —</span>');

        // La trace des présentations refusées. C'est la réponse à « j'ai badgé,
        // pourtant » : le passage n'a produit aucun pointage, mais il a laissé
        // sa marque ici.
        if (isset($refus[$uid_user])) {
            $r  = $refus[$uid_user];
            $ts = $db->jdate($r['dt']);
            // Le temps du verbe suit l'état du jour. Sans cette distinction,
            // l'écran alarmerait sur une situation déjà réglée : un employé
            // réintégré depuis continuerait d'afficher un avertissement au
            // présent, et personne ne saurait si le problème dure encore.
            $encore = empty($perimetre[$uid_user]);
            print '<br><span style="display:inline-block;margin-top:5px;font-size:11px;'
                . 'font-weight:700;color:#92400e;background:#fffbeb;border:1px solid #fde68a;'
                . 'border-radius:9px;padding:2px 9px" title="'
                . dol_escape_htmltag($encore
                    ? 'Ce badge a été présenté à la pointeuse alors que son porteur est hors du'
                      . ' périmètre du pointage. Aucune heure n\'a été enregistrée, et aucune ne'
                      . ' le sera tant qu\'il en restera exclu.'
                    : 'Ce badge a été refusé quand son porteur était hors du périmètre. Il y est'
                      . ' revenu depuis : ses présentations sont de nouveau enregistrées.')
                . '">'
                . ($r['nb'] > 1 ? $r['nb'] . ' présentations refusées' : '1 présentation refusée')
                . ($ts ? ' · dernière le ' . dol_print_date($ts, 'dayhour') : '')
                . '</span>';
            if (!$encore) {
                print ' <span class="opacitymedium" style="font-size:11px">'
                    . 'de nouveau dans le périmètre</span>';
            }
        }
        print '</td>';
        print '</tr>';
    }
}
print '</table>';

print '<br><div class="center">';
print '<input type="submit" class="button button-save" value="' . $langs->trans('Save') . '">';
print '</div>';

print '</form>';

llxFooter();