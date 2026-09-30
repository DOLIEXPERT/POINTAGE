<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — le journal du contrôle du soir, lu depuis le site. Lot B, 22/09/2026.
 *
 * POURQUOI. Le compte rendu de chaque passage de 20:00 n'existe que dans le
 * fichier journal de la tâche cron (voir scripts/run_cron.php), et l'état du
 * contrôle, en base, est écrasé chaque soir. Savoir si un message est bien parti
 * chez Romain un soir donné demandait un accès au terminal de l'hébergement.
 *
 * PAS DE TABLE : le fichier existe déjà, et il porte le sort de chaque envoi.
 *
 * GARDE-FOU. Le chemin est réglable ; il ne doit pas devenir un lecteur de
 * fichiers quelconques. Seul un fichier .log du dossier personnel de
 * l'hébergement est lu. Chemin vide, hors de ce dossier ou illisible : la page
 * le dit en une phrase et n'affiche rien d'autre.
 */

$res = 0;
if (!$res && file_exists('../main.inc.php'))          { $res = @include '../main.inc.php'; }
if (!$res && file_exists('../../main.inc.php'))        { $res = @include '../../main.inc.php'; }
if (!$res && file_exists('../../../main.inc.php'))     { $res = @include '../../../main.inc.php'; }
if (!$res && file_exists('../../../../main.inc.php'))  { $res = @include '../../../../main.inc.php'; }
if (!$res) { die('Impossible de trouver main.inc.php.'); }

dol_include_once('/dolipointage/lib/dolipointage.lib.php');

$langs->loadLangs(['dolipointage@dolipointage', 'admin']);

if (!$user->hasRight('dolipointage', 'administrer')) { accessforbidden(); }
if (empty($conf->dolipointage->enabled)) { accessforbidden('Module DOLIPOINTAGE non activé'); }

$nb_lignes = (int) GETPOST('n', 'int');
if ($nb_lignes <= 0) { $nb_lignes = 60; }
if ($nb_lignes > 500) { $nb_lignes = 500; }

$chemin  = trim(getDolGlobalString('DOLIPOINTAGE_JOURNAL_CONTROLE', dolipointage_journal_chemin_defaut()));
$dossier = dolipointage_dossier_personnel();

// ── Le fichier est-il lisible, et autorisé ? ──────────────────────────
$lignes  = null;
$refus   = '';
if ($chemin === '') {
    $refus = 'Aucun fichier journal n\'est indiqué dans la configuration du module.';
} else {
    $reel = @realpath($chemin);
    if ($reel === false || !is_file($reel)) {
        $ob    = (string) ini_get('open_basedir');
        $refus = 'Le fichier journal est introuvable ou inaccessible depuis le site : '
            . $chemin . '.'
            . ($ob !== '' ? ' Une restriction open_basedir s\'applique : ' . $ob . '.' : '');
    } elseif (strpos($reel, rtrim($dossier, '/') . '/') !== 0 || substr($reel, -4) !== '.log') {
        $refus = 'Ce chemin n\'est pas autorisé : seul un fichier .log du dossier personnel de'
            . ' l\'hébergement peut être lu ici.';
    } elseif (!is_readable($reel)) {
        $refus = 'Le fichier journal existe mais n\'est pas lisible par le site (droits) : ' . $reel . '.';
    } else {
        // Seule la fin du fichier est lue : un journal de plusieurs années ne
        // doit pas être chargé en entier pour en afficher soixante lignes.
        $taille = (int) filesize($reel);
        $lire   = min($taille, 256 * 1024);
        $f      = @fopen($reel, 'rb');
        if ($f === false) {
            $refus = 'Le fichier journal n\'a pas pu être ouvert : ' . $reel . '.';
        } else {
            if ($taille > $lire) { fseek($f, -$lire, SEEK_END); }
            $bloc = (string) fread($f, $lire);
            fclose($f);
            $tout = preg_split('/\r\n|\n|\r/', rtrim($bloc, "\r\n"));
            if ($taille > $lire) { array_shift($tout); }   // première ligne probablement coupée
            $tout   = array_values(array_filter($tout, function ($l) { return trim($l) !== ''; }));
            $lignes = array_reverse(array_slice($tout, -$nb_lignes));
        }
    }
}

// ── Affichage ──────────────────────────────────────────────────────────
$page_name = 'Journal du contrôle du soir';
llxHeader('', $page_name, '');
$linkback = '<a href="' . dol_buildpath('/dolipointage/admin/setup.php', 1) . '">Retour à la configuration</a>';
print load_fiche_titre($page_name, $linkback, 'dolipointage@dolipointage');

if ($refus !== '') {
    print '<div class="opacitymedium" style="padding:20px 4px;">' . dol_escape_htmltag($refus) . '</div>';
} else {
    print '<div class="opacitymedium" style="margin-bottom:10px;">'
        . dol_escape_htmltag($chemin) . ' — les ' . count($lignes) . ' dernières lignes, les plus récentes en haut.'
        . ' Une ligne par passage de 20:00, avec le sort de chaque envoi.</div>';
    if (empty($lignes)) {
        print '<div class="opacitymedium" style="padding:20px 4px;">Le fichier journal est vide.</div>';
    } else {
        print '<table class="noborder centpercent">';
        print '<tr class="liste_titre"><td>Passage</td></tr>';
        foreach ($lignes as $l) {
            print '<tr class="oddeven"><td style="font-family:monospace;font-size:12px;white-space:pre-wrap;">'
                . dol_escape_htmltag($l) . '</td></tr>';
        }
        print '</table>';
    }
}

llxFooter();
$db->close();
