<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — alerte « pointeuse muette », en ligne de commande. Lot B, 22/09/2026.
 *
 * À APPELER PAR UNE SECONDE TÂCHE CRON, toutes les 15 minutes de 06:00 à 13:59,
 * sans toucher à celle de 20:00 :
 *
 *   0,15,30,45 6-13 * * *  php /home/xxx/public_html/gestion/custom/dolipointage/scripts/run_cron_matin.php
 *     >> /home/xxx/cron_dolipointage_matin.log 2>&1
 *
 * C'EST LE SCRIPT QUI RESPECTE L'HEURE RÉGLÉE dans la configuration du module,
 * pas la ligne cron : avant cette heure il ne fait rien ; après, il décide une
 * fois par jour — alerte ou non — puis se tait. Le journal reçoit au plus une
 * ligne par jour. Changer l'heure dans l'écran suffit.
 *
 * Il ne fait rien non plus si l'alerte est désactivée dans la configuration.
 */

// Exécution en ligne de commande uniquement. Le fichier vit sous la racine web :
// sans ce garde-fou, n'importe qui pourrait le déclencher par HTTP.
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
    $ligne = date('d/m/Y H:i T') . ' — ÉCHEC du contrôle de la pointeuse : '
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
$code   = $moteur->controlePointeuseMuette();

// Rien à écrire tant qu'il n'y a pas eu de décision : les passages de toutes les
// 15 minutes ne remplissent pas le journal.
if ($moteur->output !== '') {
    print dol_print_date(dol_now(), 'dayhour') . ' — ' . $moteur->output . "\n";
}

// ── LE CONTRÔLE DE RATTRAPAGE — 14/11/2026 ──────────────────────────────
//
// PAS DE TROISIÈME TÂCHE CRON : celle du matin tourne déjà toutes les quinze
// minutes de 06:00 à 13:59, et chaque contrôle respecte SON heure et décide
// une fois par jour. Une tâche de plus serait une ligne de plus à maintenir
// dans l'interface de l'hébergeur, pour le même résultat.
//
// SON CODE DE RETOUR NE DOIT PAS EFFACER CELUI DE L'ALERTE MUETTE : si l'une
// des deux n'a pu joindre personne, la tâche doit le dire. On garde donc le
// pire des deux.
$code_r = $moteur->controleRattrapage();
if ($moteur->output !== '') {
    print dol_print_date(dol_now(), 'dayhour') . ' — ' . $moteur->output . "\n";
}
$code = max($code, $code_r);

$db->close();

exit($code > 0 ? 1 : 0);
