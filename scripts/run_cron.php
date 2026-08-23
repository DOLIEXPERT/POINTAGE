<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — lanceur du contrôle de fin de journée, en ligne de commande.
 *
 * POURQUOI CE SCRIPT
 * Le lanceur natif de Dolibarr (scripts/cron/cron_run_jobs.php) impose une
 * arborescence figée : il cherche master.inc.php dans « ../../htdocs/ ».
 * Sur une installation où la racine web ne s'appelle pas « htdocs » — ici
 * « gestion » — il ne trouve rien. Ce lanceur-ci part du module lui-même et
 * remonte jusqu'à la racine Dolibarr, quel que soit son nom.
 *
 * UTILISATION (tâche cron cPanel, une fois par jour en fin de journée) :
 *   /usr/local/bin/php /home/xxx/public_html/gestion/custom/dolipointage/scripts/run_cron.php >/dev/null 2>&1
 *
 * La redirection vers /dev/null évite un courriel à chaque exécution ; le
 * compte rendu reste consultable dans la table des travaux planifiés et dans
 * le journal Dolibarr.
 *
 * Ce script REMPLACE le lanceur natif pour le seul contrôle du soir. Si la
 * tâche cron standard de Dolibarr est en place, il devient inutile : le
 * travail planifié déclaré par le module suffit.
 */

// Exécution en ligne de commande uniquement. Le fichier vit sous la racine
// web : sans ce garde-fou, n'importe qui pourrait le déclencher par HTTP.
if (substr(php_sapi_name(), 0, 3) !== 'cli') {
    http_response_code(403);
    die("Ce script s'exécute uniquement en ligne de commande.\n");
}

$path = __DIR__ . '/';
$res  = 0;
// custom/dolipointage/scripts/ → racine Dolibarr (trois niveaux au-dessus)
if (!$res && file_exists($path . '../../../master.inc.php'))    { $res = @include $path . '../../../master.inc.php'; }
if (!$res && file_exists($path . '../../../../master.inc.php')) { $res = @include $path . '../../../../master.inc.php'; }
if (!$res) {
    die("Erreur : master.inc.php introuvable depuis " . __DIR__ . "\n");
}

dol_include_once('/dolipointage/lib/dolipointage.lib.php');
dol_include_once('/dolipointage/class/dolipointageevent.class.php');

$moteur = new DolipointageEvent($db);
$code   = $moteur->cronControleSoir();

print dol_print_date(dol_now(), 'dayhour') . ' — ' . $moteur->output . "\n";

$db->close();

// 0 = succès pour le shell, comme attendu d'une tâche cron.
exit($code > 0 ? 1 : 0);
