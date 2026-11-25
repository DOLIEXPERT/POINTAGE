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
 *   0 20 * * *  /usr/local/bin/php
 *     /home/xxx/public_html/gestion/custom/dolipointage/scripts/run_cron.php
 *     >> /home/xxx/cron_dolipointage.log 2>&1
 *
 * ─────────────────────────────────────────────────────────────────────
 * OÙ VA LE COMPTE RENDU — corrigé le 02/09/2026
 *
 * DANS LE FICHIER DE LA LIGNE CRON, ET NULLE PART AILLEURS.
 *
 * Ce script écrit son résultat sur la sortie standard ; c'est la
 * redirection « >> » de la tâche cPanel qui le conserve. Sans elle, aucun
 * compte rendu n'existe.
 *
 * Cet en-tête affirmait que le compte rendu « reste consultable dans la
 * table des travaux planifiés et dans le journal Dolibarr ». LES DEUX
 * MOITIÉS SONT FAUSSES, et elles ont coûté une demi-journée d'analyse :
 *
 *   - la TABLE DES TRAVAUX PLANIFIÉS n'est alimentée que par le lanceur
 *     natif. Ce script appelle la méthode directement : les compteurs, la
 *     dernière exécution et le compte rendu de la fiche ne bougent jamais.
 *     Elle reste figée au jour de l'installation, et donne à croire que le
 *     contrôle est arrêté depuis. Constat 4.30 ;
 *
 *   - le JOURNAL DOLIBARR n'écrit rien sur cette instance, module de
 *     journalisation actif compris. Constat 4.29.
 *
 * NE PAS rediriger vers /dev/null. C'était le conseil d'origine ; il
 * détruirait la seule trace qui existe.
 * ─────────────────────────────────────────────────────────────────────
 *
 * Ce script REMPLACE le lanceur natif pour le seul contrôle du soir, et ce
 * n'est PAS un dépannage provisoire : ici le lanceur natif ne peut pas
 * fonctionner, pour la raison donnée plus haut — la racine web s'appelle
 * « gestion » et non « htdocs ».
 *
 * Le travail planifié déclaré par le module est donc inutilisable sur cette
 * instance. Il est déclaré DÉSACTIVÉ dans le descripteur depuis le
 * 02/09/2026, pour que son écran cesse d'affirmer un état qui n'est pas le
 * sien.
 */

// Exécution en ligne de commande uniquement. Le fichier vit sous la racine
// web : sans ce garde-fou, n'importe qui pourrait le déclencher par HTTP.
if (substr(php_sapi_name(), 0, 3) !== 'cli') {
    http_response_code(403);
    die("Ce script s'exécute uniquement en ligne de commande.\n");
}

/* ─────────────────────────────────────────────────────────────────────
 * UN PLANTAGE DOIT LAISSER UNE LIGNE — 24/09/2026
 *
 * Le 23/09 à 20:00, ce script est mort sur une erreur fatale. Le journal n'a
 * rien reçu : pas de ligne d'échec, pas de ligne du tout. Seul un trou entre
 * deux dates le disait, et il a fallu qu'un humain le remarque. En production,
 * Romain aurait cessé de recevoir ses messages du soir sans que personne ne
 * l'apprenne.
 *
 * ENREGISTRÉ AVANT MASTER.INC.PHP, ET SANS AUCUNE FONCTION DOLIBARR : une
 * erreur fatale peut survenir dans le chargement du cœur lui-même, avant que
 * dol_print_date() ou la base n'existent. La date est donc écrite par date()
 * de PHP, au même format que les lignes normales.
 *
 * MÊME CANAL que le compte rendu — la sortie standard, que la redirection
 * « >> » de la tâche cron conserve. Un trou dans le journal ne peut plus
 * passer pour un silence normal.
 *
 * Le mot ÉCHEC est en clair pour qu'un « grep ÉCHEC » sur le journal suffise.
 * ───────────────────────────────────────────────────────────────────── */
register_shutdown_function(function () {
    $e = error_get_last();
    if ($e === null) {
        return;
    }
    // Seulement ce qui ARRÊTE le script : un avertissement laisse le contrôle
    // aller jusqu'au bout et écrire sa ligne normale.
    $fatales = [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
    if (!in_array($e['type'], $fatales, true)) {
        return;   // un avertissement n'est pas un échec
    }

    // Le fuseau est affiché : avant master.inc.php, PHP applique celui de son
    // php.ini, qui n'est pas forcément celui de Dolibarr. Mieux vaut un écart
    // visible qu'une heure fausse et muette.
    $ligne = date('d/m/Y H:i T') . ' — ÉCHEC du contrôle du soir : '
        . str_replace(["\r", "\n"], ' ', (string) $e['message'])
        . ' — ' . $e['file'] . ':' . $e['line'] . "\n";

    // STDOUT n'est défini qu'en CLI ; php://output couvre le reste.
    if (defined('STDOUT')) {
        fwrite(STDOUT, $ligne);
    } else {
        file_put_contents('php://output', $ligne);
    }
});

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
