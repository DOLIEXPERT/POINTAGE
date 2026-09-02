<?php
/* Copyright (C) 2026 DOLIEXPERT
 * Page À propos du module DOLIPOINTAGE
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

// La fonction dolipointage_admin_prepare_head() est dans la lib — pas dans setup.php
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
dol_include_once('/dolipointage/lib/dolipointage.lib.php');
$langs->loadLangs(['dolipointage@dolipointage', 'admin']);

if (!$user->hasRight('dolipointage', 'consulter_tous')) { accessforbidden(); }

llxHeader('', 'À propos — DOLIPOINTAGE', '');

$linkback = '<a href="' . DOL_URL_ROOT . '/admin/modules.php?restore_lastsearch_values=1">'
    . $langs->trans('BackToModuleList') . '</a>';

print load_fiche_titre('DOLIPOINTAGE', $linkback, 'dolipointage@dolipointage');

$head = dolipointage_admin_prepare_head();
print dol_get_fiche_head($head, 'about', $langs->trans('ModuleDolipointageDescription'), -1, 'dolipointage@dolipointage');
print dol_get_fiche_end();

print '<table class="noborder centpercent">';
print '<tr class="oddeven"><td class="titlefield" style="width:30%">Module</td><td><b>DOLIPOINTAGE</b></td></tr>';
print '<tr class="oddeven"><td>Version</td><td>1.2.0</td></tr>';
print '<tr class="oddeven"><td>Éditeur</td><td>DOLIEXPERT</td></tr>';
print '<tr class="oddeven"><td>Description</td><td>' . $langs->trans('ModuleDolipointageDescription') . '</td></tr>';
print '<tr class="oddeven"><td>Compatibilité</td><td>Dolibarr 16+ — PHP 7.4+</td></tr>';
print '<tr class="oddeven"><td>Tables SQL créées</td><td>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_events</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_badges</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_pending_badges</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_tokens</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_conges</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_planning</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_scenario</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_user_config</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_justification</code><br>';
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_justification_msg</code><br>';
// Elle ne l'est plus depuis le 02/09/2026 : elle porte l'état du dernier
// passage du contrôle du soir, que le tableau de bord lit pour signaler une
// panne sans qu'il ait fallu ajouter une colonne. Constats 4.23 et 4.30.
print '<code>' . MAIN_DB_PREFIX . 'dolipointage_config</code> '
    . '<span class="opacitymedium">(état du contrôle du soir)</span>';
print '</td></tr>';
print '</table>';

llxFooter();
$db->close();
