<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — le journal des passages des contrôles automatiques.
 * Lot B, 22/09/2026. Réécrit le 14/11/2026 : la base, et non le fichier.
 *
 * POURQUOI CETTE PAGE A CHANGÉ DE SOURCE.
 *
 * Elle lisait le fichier journal de la tâche cron de l'hébergeur, qui était la
 * source de vérité : les trois contrôles n'enregistraient en base que LEUR
 * DERNIER passage. Cette hypothèse était vraie chez LWS et elle est morte avec
 * la migration — sur IONOS, ISPConfig vide son journal chaque nuit à 01:03.
 * La page ne pouvait plus montrer plus d'une journée, là où nous avions un mois.
 *
 * DEPUIS LE 14/11/2026, chaque passage est conservé en base, quatre-vingt-dix
 * par contrôle, soit trois mois environ. Voir l'anneau dans la bibliothèque.
 *
 * CE QUE LA PAGE RÉPOND, ET QUI EST LE PLUS IMPORTANT : « ce contrôle
 * tourne-t-il encore ? ». Aucun fichier ne sait le dire — un fichier vide ne se
 * distingue pas d'un fichier absent, ni d'une tâche cron supprimée.
 *
 * LE FICHIER GARDE UN RÔLE, et un seul : ce qui se passe AVANT que PHP puisse
 * écrire en base — une erreur fatale dans le chargement du cœur, la ligne ÉCHEC
 * des lanceurs. La base dit « est-ce que ça a tourné », le fichier dit « est-ce
 * que ça a planté ». Il est donc FACULTATIF, et son absence n'est pas un défaut.
 *
 * GARDE-FOU DU FICHIER. Le chemin est réglable ; il ne doit pas devenir un
 * lecteur de fichiers quelconques. Seul un fichier .log du dossier de données
 * du module est lu.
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

$voir_fichier = (int) GETPOST('fichier', 'int');

// ─────────────────────────────────────────────────────────────────────
// LES PASSAGES, DEPUIS LA BASE
// ─────────────────────────────────────────────────────────────────────
$libelles = dolipointage_journal_libelles();

// L'état de chaque contrôle : quand est-il passé pour la dernière fois, et
// combien de passages connaît-on.
$etats = [];
foreach ($libelles as $cle => $lib) {
    $etats[$cle] = dolipointage_journal_silence($db, $cle);
}

// Tous les passages des trois contrôles, fusionnés et triés du plus récent au
// plus ancien. C'est ainsi qu'on lit une soirée : le contrôle du soir, puis le
// rattrapage du lendemain matin — dans l'ordre du temps, et non par dispositif.
$passages = [];
foreach ($libelles as $cle => $lib) {
    foreach (dolipointage_journal_lire($db, $cle) as $e) {
        if (empty($e['dt'])) { continue; }
        $passages[] = ['cle' => $cle, 'etat' => $e];
    }
}
usort($passages, function ($a, $b) {
    return strcmp((string) $b['etat']['dt'], (string) $a['etat']['dt']);
});
$passages = array_slice($passages, 0, $nb_lignes);

/**
 * Le détail d'un passage, en une phrase, sans connaître le contrôle.
 *
 * Les clés déjà affichées en colonnes sont écartées ; le reste est rendu tel
 * quel. Un contrôle qui ajouterait demain un compteur apparaîtrait ici sans
 * qu'on touche à cette page.
 */
function dpj_detail(array $etat)
{
    $hors = ['dt' => 1, 'jour' => 1, 'resultat' => 1];
    $out  = [];
    foreach ($etat as $k => $v) {
        if (isset($hors[$k])) { continue; }
        if ($v === true)  { $v = 'oui'; }
        if ($v === false) { $v = 'non'; }
        if (is_array($v)) { $v = implode(', ', $v); }
        $out[] = $k . ' : ' . (string) $v;
    }

    return implode(' · ', $out);
}

// ─────────────────────────────────────────────────────────────────────
// LE FICHIER, FACULTATIF ET SECONDAIRE
// ─────────────────────────────────────────────────────────────────────
$chemin  = trim(getDolGlobalString('DOLIPOINTAGE_JOURNAL_CONTROLE', dolipointage_journal_chemin_defaut()));
$dossier = dolipointage_dossier_fichiers();
$lignes  = null;
$refus   = '';

if ($voir_fichier) {
    if ($chemin === '') {
        $refus = 'Aucun fichier de sortie brute n\'est indiqué dans la configuration.';
    } else {
        $reel = @realpath($chemin);
        if ($reel === false || !is_file($reel)) {
            $ob    = (string) ini_get('open_basedir');
            $refus = 'Ce fichier n\'existe pas, ou n\'est pas accessible depuis le site : ' . $chemin . '.'
                . ' Ce n\'est pas un défaut : la sortie brute est facultative, et dépend d\'une redirection'
                . ' dans la tâche cron de l\'hébergeur.'
                . ($ob !== '' ? ' Une restriction open_basedir s\'applique : ' . $ob . '.' : '');
        } elseif (strpos($reel, rtrim($dossier, '/') . '/') !== 0 || substr($reel, -4) !== '.log') {
            $refus = 'Ce chemin n\'est pas autorisé : seul un fichier .log du dossier de données du'
                . ' module peut être lu ici (' . $dossier . ').';
        } elseif (!is_readable($reel)) {
            $refus = 'Le fichier existe mais n\'est pas lisible par le site (droits) : ' . $reel . '.';
        } else {
            // Seule la fin du fichier est lue : un journal de plusieurs années
            // ne doit pas être chargé en entier pour afficher soixante lignes.
            $taille = (int) filesize($reel);
            $lire   = min($taille, 256 * 1024);
            $f      = @fopen($reel, 'rb');
            if ($f === false) {
                $refus = 'Le fichier n\'a pas pu être ouvert : ' . $reel . '.';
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
}

// ─────────────────────────────────────────────────────────────────────
// AFFICHAGE
// ─────────────────────────────────────────────────────────────────────
$page_name = 'Journal des contrôles automatiques';
llxHeader('', $page_name, '');
$linkback = '<a href="' . dol_buildpath('/dolipointage/admin/setup.php', 1) . '">Retour à la configuration</a>';
print load_fiche_titre($page_name, $linkback, 'dolipointage@dolipointage');

// ── Est-ce que ça tourne encore ? La question qui passe avant les autres ──
print '<table class="noborder centpercent">';
print '<tr class="liste_titre"><td colspan="3"><b>Est-ce que ça tourne encore ?</b></td></tr>';
foreach ($libelles as $cle => $lib) {
    $e = $etats[$cle];

    if ($e['dernier'] === null) {
        $verdict = '<span class="opacitymedium">aucun passage enregistré</span>';
        $note    = 'Normal si ce contrôle n\'a jamais été activé, ou s\'il n\'a pas encore tourné'
            . ' depuis le déploiement du 14/11/2026.';
    } elseif ($e['jours'] <= 0) {
        $verdict = '<b style="color:#1E7A45">aujourd\'hui</b>';
        $note    = 'Dernier passage : ' . dol_escape_htmltag($e['dernier']) . '.';
    } elseif ($e['jours'] === 1) {
        $verdict = '<b style="color:#1E7A45">hier</b>';
        $note    = 'Dernier passage : ' . dol_escape_htmltag($e['dernier']) . '.';
    } else {
        // LE CAS QUI JUSTIFIE TOUTE LA PAGE. Un contrôle arrêté ne dit rien de
        // lui-même : c'est ici, et nulle part ailleurs, que son silence se voit.
        $verdict = '<b style="color:#b91c1c">n\'a pas tourné depuis ' . (int) $e['jours'] . ' jours</b>';
        $note    = 'Dernier passage : ' . dol_escape_htmltag($e['dernier'])
            . '. Vérifier la tâche cron de l\'hébergeur et l\'interrupteur de la configuration.';
    }

    print '<tr class="oddeven">';
    print '<td class="titlefield">' . dol_escape_htmltag($lib) . '</td>';
    print '<td>' . $verdict . '</td>';
    print '<td class="opacitymedium">' . $note
        . ' ' . (int) $e['nb'] . ' passage' . ($e['nb'] > 1 ? 's' : '') . ' conservé'
        . ($e['nb'] > 1 ? 's' : '') . ' sur ' . DOLIPOINTAGE_JOURNAL_MAX . '.</td>';
    print '</tr>';
}
print '</table>';

print '<br>';

// ── Les passages, du plus récent au plus ancien ──
print '<div class="opacitymedium" style="margin-bottom:10px;">'
    . 'Les ' . count($passages) . ' derniers passages des trois contrôles, les plus récents en haut,'
    . ' dans l\'ordre du temps et non par dispositif. Conservés en base :'
    . ' ' . DOLIPOINTAGE_JOURNAL_MAX . ' par contrôle, soit trois mois environ.'
    . ' <a href="?n=200">voir 200</a> · <a href="?n=500">voir 500</a>'
    . ' · <a href="?n=' . $nb_lignes . '&fichier=1">voir aussi la sortie brute des tâches cron</a>'
    . '</div>';

if (empty($passages)) {
    print '<div class="opacitymedium" style="padding:20px 4px;">Aucun passage enregistré pour le moment.'
        . ' Les passages antérieurs au 14/11/2026 ne sont pas repris : ils n\'existaient que dans le'
        . ' fichier de l\'hébergeur, que celui-ci vide chaque nuit.</div>';
} else {
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre"><td>Quand</td><td>Contrôle</td><td>Résultat</td><td>Détail</td></tr>';
    foreach ($passages as $p) {
        $e = $p['etat'];
        $r = (string) ($e['resultat'] ?? '');
        // Les résultats qui appellent un regard : un envoi qui n'est parti par
        // aucun canal, et une alerte restée en route.
        $rouge = (strpos($r, 'non_envoye') !== false || $r === 'aucun_canal'
            || $r === 'alerte_non_envoyee');

        print '<tr class="oddeven">';
        print '<td style="white-space:nowrap">' . dol_escape_htmltag((string) ($e['dt'] ?? '')) . '</td>';
        print '<td>' . dol_escape_htmltag($libelles[$p['cle']]) . '</td>';
        print '<td' . ($rouge ? ' style="color:#b91c1c;font-weight:700"' : '') . '>'
            . dol_escape_htmltag($r) . '</td>';
        print '<td style="font-size:12px">' . dol_escape_htmltag(dpj_detail($e)) . '</td>';
        print '</tr>';
    }
    print '</table>';
}

// ── La sortie brute, sur demande seulement ──
if ($voir_fichier) {
    print '<br>';
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre"><td><b>Sortie brute des tâches cron — facultative</b></td></tr>';
    print '<tr class="oddeven"><td class="opacitymedium">'
        . 'Ce fichier ne porte plus l\'histoire des passages, qui est en base ci-dessus. Il ne sert'
        . ' qu\'à ce que PHP ne peut pas enregistrer : une erreur fatale dans le chargement de'
        . ' Dolibarr, ou la ligne <span style="font-family:monospace">ÉCHEC</span> des lanceurs.'
        . ' Il dépend d\'une redirection dans la tâche cron de l\'hébergeur ; son absence n\'est pas'
        . ' un défaut.<br>' . dol_escape_htmltag($chemin)
        . '</td></tr>';
    print '</table>';

    if ($refus !== '') {
        print '<div class="opacitymedium" style="padding:20px 4px;">' . dol_escape_htmltag($refus) . '</div>';
    } elseif (empty($lignes)) {
        print '<div class="opacitymedium" style="padding:20px 4px;">Le fichier est vide.</div>';
    } else {
        print '<table class="noborder centpercent">';
        print '<tr class="liste_titre"><td>Sortie brute</td></tr>';
        foreach ($lignes as $l) {
            print '<tr class="oddeven"><td style="font-family:monospace;font-size:12px;white-space:pre-wrap;">'
                . dol_escape_htmltag($l) . '</td></tr>';
        }
        print '</table>';
    }
}

llxFooter();
$db->close();
