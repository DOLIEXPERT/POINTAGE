<?php
/* Copyright (C) 2026 DOLIEXPERT
 * DOLIPOINTAGE — Classeur Excel des heures mensuelles
 *
 * CE FICHIER NE CONNAÎT PAS DOLIBARR.
 *
 * Il reçoit des tableaux déjà calculés par getRecapMensuel() et rend un objet
 * Spreadsheet. Aucune requête, aucun droit, aucun calcul d'heures : le moteur
 * reste la seule source des chiffres, comme pour l'export CSV et le PDF. Ce
 * découpage permet aussi de tester la mise en page hors de Dolibarr.
 *
 * Contenu du classeur :
 *   onglet 1      Synthèse — une ligne par employé : prévu, réalisé, écart,
 *                 en heures:minutes ET en centièmes d'heure
 *   onglets 2..n  un par employé — le mois jour par jour, sous-totaux
 *                 hebdomadaires, total du mois
 *
 * RÈGLE DES COLONNES « PRÉVU » ET « ÉCART » DU DÉTAIL
 *   Le prévu d'une journée n'est porté que s'il compte dans le total du mois :
 *   ni les journées à venir, ni les congés pris (même règle que le moteur).
 *   L'écart d'une journée = réalisé − prévu compté, absences comprises. Ainsi
 *   la somme des jours fait la semaine, et la somme des semaines fait le mois.
 *
 * POURQUOI L'ÉCART EN HEURES:MINUTES EST UN TEXTE
 *   Excel n'affiche pas une durée négative (#####). L'écart h:mm est donc écrit
 *   « +1:30 » / « -0:45 ». L'écart en centièmes, lui, reste un nombre : c'est
 *   la colonne à utiliser pour calculer.
 *
 * Prérequis : PhpSpreadsheet chargé par l'appelant (celui livré avec Dolibarr).
 * Compatible PHP 7.2+.
 */

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;

// ─────────────────────────────────────────────────────────────────────
// CHARTE
// ─────────────────────────────────────────────────────────────────────
function dpx_couleurs()
{
    return [
        'marine'      => '1F3864',
        'bleu'        => '2F5597',
        'bleu_clair'  => 'DDEBF7',
        'bleu_pale'   => 'F3F8FC',
        'gris_fond'   => 'F5F5F5',
        'gris_texte'  => '8C8C8C',
        'gris_bord'   => 'BFBFBF',
        'rouge'       => 'C00000',
        'rouge_fond'  => 'FDECEA',
        'vert'        => '2E7D32',
        'orange'      => 'C55A11',
        'orange_fond' => 'FFF4E5',
        'violet'      => '7030A0',
        'violet_fond' => 'F3EBFA',
        'blanc'       => 'FFFFFF',
    ];
}

const DPX_FMT_HM      = '[h]:mm';
const DPX_FMT_C       = '0.00';
const DPX_FMT_C_SIGNE = '+0.00;-0.00;0.00';
const DPX_FMT_DATE    = 'dd/mm/yyyy';

// ─────────────────────────────────────────────────────────────────────
// CONVERSIONS — toujours depuis les minutes, jamais d'une valeur arrondie
// ─────────────────────────────────────────────────────────────────────

/** Minutes → fraction de jour (valeur de durée Excel). */
function dpx_duree($min)
{
    return ((int) $min) / 1440;
}

/** Minutes → centièmes d'heure, arrondis une seule fois. */
function dpx_centiemes($min)
{
    return round(((int) $min) / 60, 2);
}

/** Minutes signées → « +1:30 » / « -0:45 » / « 0:00 ». */
function dpx_ecart_hm($min)
{
    $min  = (int) $min;
    $abs  = abs($min);
    $txt  = sprintf('%d:%02d', intdiv($abs, 60), $abs % 60);
    if ($min > 0) { return '+' . $txt; }
    if ($min < 0) { return '-' . $txt; }
    return $txt;
}

/** AAAA-MM-JJ → numéro de série Excel (sans fuseau, donc sans décalage). */
function dpx_date_excel($ymd)
{
    list($y, $m, $d) = array_map('intval', explode('-', $ymd));
    return gmmktime(0, 0, 0, $m, $d, $y) / 86400 + 25569;
}

/** Nom d'onglet valide et unique (31 caractères, sans []:*?/\). */
function dpx_nom_onglet($nom, array &$deja)
{
    $nom = trim(preg_replace('/[\[\]\:\*\?\/\\\\]+/u', ' ', $nom));
    if ($nom === '') { $nom = 'Employé'; }
    $nom  = mb_substr($nom, 0, 31);
    $base = $nom;
    $n    = 2;
    while (in_array(mb_strtolower($nom), $deja, true)) {
        $suffixe = ' (' . $n++ . ')';
        $nom     = mb_substr($base, 0, 31 - mb_strlen($suffixe)) . $suffixe;
    }
    $deja[] = mb_strtolower($nom);
    return $nom;
}

/** Lien interne vers la cellule A1 d'un onglet. */
function dpx_lien_onglet($titre)
{
    return "sheet://'" . str_replace("'", "''", $titre) . "'!A1";
}

/** Raccourci de style. */
function dpx_style($ws, $plage, array $s)
{
    $ws->getStyle($plage)->applyFromArray($s);
}

function dpx_fond($hex)
{
    return ['fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => $hex]]];
}

function dpx_couleur_ecart($ws, $cellule, $min)
{
    $c = dpx_couleurs();
    if ((int) $min < 0) {
        dpx_style($ws, $cellule, ['font' => ['color' => ['rgb' => $c['rouge']]]]);
    } elseif ((int) $min > 0) {
        dpx_style($ws, $cellule, ['font' => ['color' => ['rgb' => $c['vert']]]]);
    }
}

/**
 * Libellé lisible d'un statut du moteur (mêmes mots que le récapitulatif PDF).
 *
 * $non_paye n'est renseigné que pour un férié chômé : le classeur dit alors
 * « (non payé) », comme le PDF. Paramètre optionnel, pour ne rien changer aux
 * appels existants.
 */
function dpx_libelle_statut($statut, $type_conge, $non_paye = false)
{
    switch ($statut) {
        case 'hors_suivi':    return 'Non suivi';
        case 'repos':         return 'Repos';
        case 'futur':         return 'À venir';
        case 'conge':         return 'Congé' . (($type_conge && $type_conge !== 'CP') ? ' (' . $type_conge . ')' : '');
        case 'absent':        return 'Absent';
        case 'ferie_chome':     return 'Férié chômé' . ($non_paye ? ' (non payé)' : '');
        case 'ferie_travaille': return 'Férié travaillé';
        case 'solidarite':      return 'Journée de solidarité';
        case 'retard':        return 'Retard';
        case 'present':       return 'Présent';
        case 'partiel':       return 'Partiel';
        case 'hors_planning': return 'Hors planning';
    }
    return (string) $statut;
}

// ─────────────────────────────────────────────────────────────────────
// CALCUL DES COLONNES D'UNE JOURNÉE
// ─────────────────────────────────────────────────────────────────────

/**
 * Prévu et réalisé COMPTÉS pour une journée, selon la règle exacte du moteur
 * (getRecapMensuel) : rien pour l'avenir ni avant la mise en service, pas de
 * prévu pour un congé non travaillé.
 */
function dpx_jour_compte(array $j)
{
    $futur      = !empty($j['futur']);
    $hors_suivi = ($j['statut'] === 'hors_suivi');
    $est_conge  = (!empty($j['conge']) && (int) $j['minutes'] === 0);
    // UN FÉRIÉ CHÔMÉ SORT DU COMPTE COMME UN CONGÉ, et pour la même raison :
    // ces heures restaient dues sans avoir à être faites.
    //
    // DÉFAUT MESURÉ À LA RECETTE DU 12/11/2026. Cette fonction reproduisait la
    // règle du moteur, mais ne connaissait que les congés : la ligne du 11/11
    // affichait « Férié chômé » suivi de « −7h50 », qui se lit comme un déficit
    // à rattraper — précisément ce que tout ce lot sert à supprimer. Et comme
    // le sous-total de la semaine passe par la même fonction, la semaine 46 ne
    // bougeait pas non plus.
    //
    // LE STATUT SUFFIT, et c'est voulu : un jour férié que le salarié a badgé
    // vaut « ferie_travaille », son prévu reste compté, et son écart garde un
    // sens puisque la journée a bien été travaillée.
    $est_ferie  = (($j['statut'] ?? '') === 'ferie_chome');

    $theo = (!$futur && !$hors_suivi && !empty($j['planifie']) && !$est_conge && !$est_ferie)
        ? (int) $j['theorique'] : 0;
    $reel = (!$futur && !$hors_suivi) ? (int) $j['minutes'] : 0;

    return ['theo' => $theo, 'reel' => $reel, 'ecart' => $reel - $theo];
}

// ─────────────────────────────────────────────────────────────────────
// CONSTRUCTION
// ─────────────────────────────────────────────────────────────────────

/**
 * @param array $d [
 *   'societe'    => string,
 *   'periode'    => 'Novembre 2026',
 *   'genere_le'  => '02/11/2026 23:50',
 *   'employes'   => [ [
 *        'nom'     => 'Léo PAGE',
 *        'login'   => 'lpage',
 *        'source'  => 'planning'|'défaut',
 *        'recap'   => (retour de getRecapMensuel),
 *        'statuts' => [ 'AAAA-MM-JJ' => statut final, hors_planning compris ],
 *   ], … ],
 * ]
 * @return Spreadsheet
 */
function dolipointage_xlsx_construire(array $d)
{
    $c  = dpx_couleurs();
    $wb = new Spreadsheet();

    $wb->getProperties()
        ->setCreator('DOLIEXPERT — DoliPointage')
        ->setTitle('Relevé des heures — ' . $d['periode'])
        ->setSubject('Heures mensuelles');

    $wb->getDefaultStyle()->getFont()->setName('Calibri')->setSize(10);

    // Les noms d'onglets sont arrêtés d'abord : la synthèse a besoin de les
    // connaître pour ses liens.
    $deja = ['synthèse'];
    foreach ($d['employes'] as $k => $e) {
        $d['employes'][$k]['onglet'] = dpx_nom_onglet($e['nom'], $deja);
    }

    $ws = $wb->getActiveSheet();
    $ws->setTitle('Synthèse');
    dpx_feuille_synthese($ws, $d, $c);

    foreach ($d['employes'] as $e) {
        $we = $wb->createSheet();
        $we->setTitle($e['onglet']);
        dpx_feuille_employe($we, $e, $d, $c);
    }

    $wb->setActiveSheetIndex(0);
    return $wb;
}

// ─────────────────────────────────────────────────────────────────────
// ONGLET 1 — SYNTHÈSE
// ─────────────────────────────────────────────────────────────────────
function dpx_feuille_synthese($ws, array $d, array $c)
{
    $ws->setShowGridlines(false);
    $ws->getTabColor()->setRGB($c['marine']);

    // Largeurs : A..M
    $larg = ['A' => 28, 'B' => 12, 'C' => 10, 'D' => 11, 'E' => 11, 'F' => 11,
             'G' => 11, 'H' => 11, 'I' => 11, 'J' => 10, 'K' => 10, 'L' => 10, 'M' => 14];
    foreach ($larg as $col => $w) { $ws->getColumnDimension($col)->setWidth($w); }

    // En-tête
    $ws->setCellValue('A1', 'Relevé des heures — ' . $d['periode']);
    $ws->mergeCells('A1:M1');
    dpx_style($ws, 'A1', ['font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => $c['marine']]]]);
    $ws->getRowDimension(1)->setRowHeight(26);

    $ws->setCellValue('A2', trim($d['societe'] . ' · Synthèse par employé · généré le ' . $d['genere_le'], ' ·'));
    $ws->mergeCells('A2:M2');
    dpx_style($ws, 'A2', ['font' => ['color' => ['rgb' => $c['gris_texte']]]]);

    $ws->setCellValue('A3', 'Écart = réalisé − prévu. Les congés pris et les journées à venir ne comptent pas dans le prévu. Cliquez sur un nom pour ouvrir son détail.');
    $ws->mergeCells('A3:M3');
    dpx_style($ws, 'A3', ['font' => ['italic' => true, 'size' => 9, 'color' => ['rgb' => $c['gris_texte']]]]);

    // Bandeau de groupes (ligne 5) et en-têtes (ligne 6)
    $ws->setCellValue('A5', '');
    $ws->setCellValue('D5', 'Heures et minutes');
    $ws->mergeCells('D5:F5');
    $ws->setCellValue('G5', 'Centièmes d\'heure');
    $ws->mergeCells('G5:I5');
    $ws->setCellValue('J5', 'Événements du mois');
    $ws->mergeCells('J5:M5');
    dpx_style($ws, 'D5:M5', [
        'font'      => ['bold' => true, 'color' => ['rgb' => $c['blanc']]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ] + dpx_fond($c['bleu']));
    dpx_style($ws, 'D5:F5', ['borders' => ['right' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $c['blanc']]]]]);
    dpx_style($ws, 'G5:I5', ['borders' => ['right' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $c['blanc']]]]]);

    $entetes = ['Employé', 'Source du prévu', 'Jours planifiés',
                'Prévu', 'Réalisé', 'Écart',
                'Prévu', 'Réalisé', 'Écart',
                'Absences', 'Jours de congé', 'Retards', 'Dépassements (h:mm)'];
    $ws->fromArray($entetes, null, 'A6');
    dpx_style($ws, 'A6:M6', [
        'font'      => ['bold' => true, 'color' => ['rgb' => $c['blanc']]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
    ] + dpx_fond($c['marine']));
    dpx_style($ws, 'A6', ['alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT]]);
    $ws->getRowDimension(6)->setRowHeight(30);

    // Données
    $r   = 7;
    $tot = ['jp' => 0, 'theo' => 0, 'reel' => 0, 'abs' => 0, 'cong' => 0, 'ret' => 0, 'sup' => 0,
            'fer_paye' => 0, 'fer_npaye' => 0, 'fer_trav' => 0,
            'tr_min' => 0, 'c25' => 0, 's25' => 0, 's50' => 0];
    $defaut_present = false;

    foreach ($d['employes'] as $i => $e) {
        $rc    = $e['recap'];
        $theo  = (int) $rc['total_theorique'];
        $reel  = (int) $rc['total_minutes'];
        $ecart = $reel - $theo;

        $ws->setCellValue('A' . $r, $e['nom']);
        $ws->getCell('A' . $r)->getHyperlink()->setUrl(dpx_lien_onglet($e['onglet']));
        $ws->getCell('A' . $r)->getHyperlink()->setTooltip('Voir le détail jour par jour');
        $ws->setCellValue('B' . $r, $e['source']);
        $ws->setCellValue('C' . $r, (int) $rc['nb_jours_planifies']);
        $ws->setCellValue('D' . $r, dpx_duree($theo));
        $ws->setCellValue('E' . $r, dpx_duree($reel));
        $ws->setCellValueExplicit('F' . $r, dpx_ecart_hm($ecart), DataType::TYPE_STRING);
        $ws->setCellValue('G' . $r, dpx_centiemes($theo));
        $ws->setCellValue('H' . $r, dpx_centiemes($reel));
        $ws->setCellValue('I' . $r, dpx_centiemes($ecart));
        $ws->setCellValue('J' . $r, (int) $rc['nb_absences']);
        $ws->setCellValue('K' . $r, (int) $rc['nb_conges']);
        $ws->setCellValue('L' . $r, (int) $rc['nb_retards']);
        $ws->setCellValue('M' . $r, dpx_duree((int) $rc['nb_heures_sup']));

        dpx_couleur_ecart($ws, 'F' . $r, $ecart);
        dpx_couleur_ecart($ws, 'I' . $r, $ecart);
        dpx_style($ws, 'A' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['bleu']], 'underline' => 'single']]);
        if ($e['source'] !== 'planning') {
            $defaut_present = true;
            dpx_style($ws, 'B' . $r, ['font' => ['italic' => true, 'color' => ['rgb' => $c['orange']]]]);
        }
        if ($i % 2 === 1) { dpx_style($ws, 'A' . $r . ':M' . $r, dpx_fond($c['bleu_pale'])); }
        if ((int) $rc['nb_absences'] > 0) { dpx_style($ws, 'J' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['rouge']]]]); }
        if ((int) $rc['nb_retards'] > 0)  { dpx_style($ws, 'L' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['orange']]]]); }

        $tot['jp']   += (int) $rc['nb_jours_planifies'];
        $tot['theo'] += $theo;
        $tot['reel'] += $reel;
        $tot['abs']  += (int) $rc['nb_absences'];
        $tot['cong'] += (int) $rc['nb_conges'];
        // Les tranches arrivent calculées par salarié, semaine par semaine.
        // Les refaire ici sur le total de la colonne donnerait un résultat sans
        // aucun sens : la semaine est l'unité légale, jamais le mois.
        $tr_e = $e['tranches']['mois'] ?? [];
        $tot['tr_min'] += (int) ($tr_e['minutes'] ?? 0);
        $tot['c25'] += (int) ($tr_e['c25'] ?? 0);
        $tot['s25'] += (int) ($tr_e['s25'] ?? 0);
        $tot['s50'] += (int) ($tr_e['s50'] ?? 0);
        $tot['fer_paye']  += (int) ($rc['minutes_feries_chomees_payees'] ?? 0);
        $tot['fer_npaye'] += (int) ($rc['minutes_feries_chomees_non_payees'] ?? 0);
        $tot['fer_trav']  += (int) ($rc['minutes_feries_travaillees'] ?? 0);
        $tot['ret']  += (int) $rc['nb_retards'];
        $tot['sup']  += (int) $rc['nb_heures_sup'];
        $r++;
    }
    $der = $r - 1;

    // Ligne TOTAL — calculée en minutes puis convertie une fois
    $ecart_t = $tot['reel'] - $tot['theo'];
    $ws->setCellValue('A' . $r, 'TOTAL');
    $ws->setCellValue('C' . $r, $tot['jp']);
    $ws->setCellValue('D' . $r, dpx_duree($tot['theo']));
    $ws->setCellValue('E' . $r, dpx_duree($tot['reel']));
    $ws->setCellValueExplicit('F' . $r, dpx_ecart_hm($ecart_t), DataType::TYPE_STRING);
    $ws->setCellValue('G' . $r, dpx_centiemes($tot['theo']));
    $ws->setCellValue('H' . $r, dpx_centiemes($tot['reel']));
    $ws->setCellValue('I' . $r, dpx_centiemes($ecart_t));
    $ws->setCellValue('J' . $r, $tot['abs']);
    $ws->setCellValue('K' . $r, $tot['cong']);
    $ws->setCellValue('L' . $r, $tot['ret']);
    $ws->setCellValue('M' . $r, dpx_duree($tot['sup']));
    dpx_style($ws, 'A' . $r . ':M' . $r, [
        'font'    => ['bold' => true, 'color' => ['rgb' => $c['blanc']]],
        'borders' => ['top' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $c['marine']]]],
    ] + dpx_fond($c['marine']));
    $ws->getRowDimension($r)->setRowHeight(20);

    // ── LES TROIS LIGNES DES JOURS FÉRIÉS ───────────────────────────────
    //
    // Sous le TOTAL, et non en colonnes : la grille A..M porte ses fusions et
    // ses séparateurs de groupes, et trois colonnes de plus décaleraient tout.
    // Les mêmes lignes, dans le même ordre que dans le CSV.
    //
    // Elles paraissent même à zéro. Le module ne majore rien et ne décide pas
    // de ce qui est payé : il note ce que l'atelier déclare et le rend visible.
    $rf     = $r + 1;
    $tr_lib = $d['tr_libelles'] ?? ['c25' => 'dont 35→39 h', 's25' => 'dont 39→43 h', 's50' => 'dont au-delà de 43 h'];
    foreach ([
        ['Heures fériées chômées PAYÉES',     (int) $tot['fer_paye']],
        ['Heures fériées chômées NON PAYÉES', (int) $tot['fer_npaye']],
        ['Heures fériées travaillées',        (int) $tot['fer_trav']],
        // Les trois tranches, SOUS les lignes des fériés : ne pas déplacer ce
        // qui a été recetté le 12/11 épargne une relecture complète. Précédées
        // de leur base, qui n'est PAS le réalisé du mois : elle ne compte que
        // les semaines rattachées, journées du mois voisin comprises.
        ['Heures des semaines rattachées à ce mois', (int) $tot['tr_min']],
        [$tr_lib['c25'], (int) $tot['c25']],
        [$tr_lib['s25'], (int) $tot['s25']],
        [$tr_lib['s50'], (int) $tot['s50']],
    ] as $lf) {
        $ws->setCellValue('A' . $rf, $lf[0]);
        $ws->mergeCells('A' . $rf . ':C' . $rf);
        $ws->setCellValue('D' . $rf, dpx_duree($lf[1]));
        $ws->setCellValue('G' . $rf, dpx_centiemes($lf[1]));
        $ws->getStyle('D' . $rf)->getNumberFormat()->setFormatCode(DPX_FMT_HM);
        $ws->getStyle('G' . $rf)->getNumberFormat()->setFormatCode(DPX_FMT_C);
        dpx_style($ws, 'A' . $rf . ':M' . $rf, ['font' => ['color' => ['rgb' => $c['bleu']]]]);
        dpx_style($ws, 'D' . $rf . ':I' . $rf, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT]]);
        $rf++;
    }

    // Formats et alignements du tableau
    if ($der >= 7) {
        dpx_style($ws, 'A7:M' . $der, ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => $c['gris_bord']]]]]);
    }
    $ws->getStyle('D7:E' . $r)->getNumberFormat()->setFormatCode(DPX_FMT_HM);
    $ws->getStyle('M7:M' . $r)->getNumberFormat()->setFormatCode(DPX_FMT_HM);
    $ws->getStyle('G7:H' . $r)->getNumberFormat()->setFormatCode(DPX_FMT_C);
    $ws->getStyle('I7:I' . $r)->getNumberFormat()->setFormatCode(DPX_FMT_C_SIGNE);
    dpx_style($ws, 'B7:M' . $r, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER]]);
    dpx_style($ws, 'D7:I' . $r, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT]]);
    // Séparateurs verticaux entre les groupes
    foreach (['C', 'F', 'I'] as $col) {
        dpx_style($ws, $col . '6:' . $col . $r, ['borders' => ['right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['gris_bord']]]]]);
    }

    // Notes de bas de tableau — après les deux lignes des jours fériés
    $n = $rf + 1;
    $notes = [];
    if ($defaut_present) {
        $notes[] = 'Source du prévu « défaut » : employé sans planning, son prévu est calculé sur une journée forfaitaire et non sur un horaire convenu.';
    }
    $notes[] = 'Centièmes d\'heure : 1,50 = 1h30. Chaque total est calculé en minutes puis converti une seule fois ; additionner soi-même les valeurs converties peut donner un écart de quelques centièmes.';
    $notes[] = 'L\'écart en heures:minutes est un texte (Excel n\'affiche pas les durées négatives). Pour calculer, utilisez les colonnes en centièmes.';
    foreach ($notes as $txt) {
        $ws->setCellValue('A' . $n, $txt);
        $ws->mergeCells('A' . $n . ':M' . $n);
        dpx_style($ws, 'A' . $n, ['font' => ['italic' => true, 'size' => 9, 'color' => ['rgb' => $c['gris_texte']]],
                                  'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP]]);
        $ws->getRowDimension($n)->setRowHeight(24);
        $n++;
    }

    $ws->freezePane('B7');
    dpx_mise_en_page($ws, 'A1:M' . ($n - 1), 6);
}

// ─────────────────────────────────────────────────────────────────────
// ONGLETS EMPLOYÉS — LE MOIS JOUR PAR JOUR
// ─────────────────────────────────────────────────────────────────────
function dpx_feuille_employe($ws, array $e, array $d, array $c)
{
    $jours_fr = [1 => 'Lun', 2 => 'Mar', 3 => 'Mer', 4 => 'Jeu', 5 => 'Ven', 6 => 'Sam', 7 => 'Dim'];
    $rc       = $e['recap'];

    $ws->setShowGridlines(false);
    $ws->getTabColor()->setRGB($c['bleu']);

    // Largeurs : A..K
    $larg = ['A' => 7, 'B' => 11, 'C' => 22, 'D' => 26, 'E' => 9, 'F' => 9, 'G' => 9,
             'H' => 9, 'I' => 9, 'J' => 9, 'K' => 21];
    foreach ($larg as $col => $w) { $ws->getColumnDimension($col)->setWidth($w); }

    // En-tête
    $ws->setCellValue('A1', $e['nom']);
    $ws->mergeCells('A1:H1');
    dpx_style($ws, 'A1', ['font' => ['bold' => true, 'size' => 16, 'color' => ['rgb' => $c['marine']]]]);
    $ws->getRowDimension(1)->setRowHeight(26);

    $ws->setCellValue('I1', '← Synthèse');
    $ws->mergeCells('I1:K1');
    $ws->getCell('I1')->getHyperlink()->setUrl(dpx_lien_onglet('Synthèse'));
    dpx_style($ws, 'I1', ['font' => ['color' => ['rgb' => $c['bleu']], 'underline' => 'single'],
                          'alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT, 'vertical' => Alignment::VERTICAL_CENTER]]);

    $sous_titre = 'Relevé des heures — ' . $d['periode'];
    if ($d['societe'] !== '') { $sous_titre .= ' · ' . $d['societe']; }
    if ($e['source'] !== 'planning') { $sous_titre .= ' · prévu forfaitaire (aucun planning)'; }
    $ws->setCellValue('A2', $sous_titre . ' · généré le ' . $d['genere_le']);
    $ws->mergeCells('A2:K2');
    dpx_style($ws, 'A2', ['font' => ['color' => ['rgb' => $c['gris_texte']]]]);

    // Bandeau d'indicateurs (lignes 4-5)
    $theo_m  = (int) $rc['total_theorique'];
    $reel_m  = (int) $rc['total_minutes'];
    $ecart_m = $reel_m - $theo_m;

    $kpi = [
        ['A4:B4', 'A5:B5', 'Prévu',          dpx_duree($theo_m),  DPX_FMT_HM, null],
        ['C4',    'C5',    'Réalisé',        dpx_duree($reel_m),  DPX_FMT_HM, null],
        ['D4',    'D5',    'Écart',          dpx_ecart_hm($ecart_m), null,    $ecart_m],
        ['E4:G4', 'E5:G5', 'Écart (centièmes)', dpx_centiemes($ecart_m), DPX_FMT_C_SIGNE, $ecart_m],
        ['H4:I4', 'H5:I5', 'Absences / retards', (int) $rc['nb_absences'] . ' / ' . (int) $rc['nb_retards'], null, null],
        ['J4:K4', 'J5:K5', 'Jours de congé', (int) $rc['nb_conges'], null, null],
    ];
    foreach ($kpi as $k) {
        list($pl_lib, $pl_val, $lib, $val, $fmt, $signe) = $k;
        $c_lib = explode(':', $pl_lib)[0];
        $c_val = explode(':', $pl_val)[0];
        $ws->setCellValue($c_lib, $lib);
        if (is_string($val)) {
            $ws->setCellValueExplicit($c_val, $val, DataType::TYPE_STRING);
        } else {
            $ws->setCellValue($c_val, $val);
        }
        if (strpos($pl_lib, ':') !== false) { $ws->mergeCells($pl_lib); }
        if (strpos($pl_val, ':') !== false) { $ws->mergeCells($pl_val); }
        if ($fmt) { $ws->getStyle($c_val)->getNumberFormat()->setFormatCode($fmt); }
        if ($signe !== null) { dpx_couleur_ecart($ws, $c_val, $signe); }
    }
    dpx_style($ws, 'A4:K4', [
        'font'      => ['size' => 8, 'bold' => true, 'color' => ['rgb' => $c['gris_texte']]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ] + dpx_fond($c['bleu_clair']));
    dpx_style($ws, 'A5:K5', [
        'font'      => ['size' => 14, 'bold' => true],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ] + dpx_fond($c['bleu_clair']));
    // Ré-appliquer les couleurs d'écart écrasées par le style de ligne
    dpx_couleur_ecart($ws, 'D5', $ecart_m);
    dpx_couleur_ecart($ws, 'E5', $ecart_m);
    dpx_style($ws, 'A4:K5', ['borders' => ['outline' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['bleu']]]]]);
    $ws->getRowDimension(5)->setRowHeight(24);

    // Bandeau de groupes (ligne 7) et en-têtes (ligne 8)
    $ws->setCellValue('E7', 'Heures et minutes');
    $ws->mergeCells('E7:G7');
    $ws->setCellValue('H7', 'Centièmes d\'heure');
    $ws->mergeCells('H7:J7');
    dpx_style($ws, 'E7:J7', [
        'font'      => ['bold' => true, 'color' => ['rgb' => $c['blanc']]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER],
    ] + dpx_fond($c['bleu']));
    dpx_style($ws, 'E7:G7', ['borders' => ['right' => ['borderStyle' => Border::BORDER_MEDIUM, 'color' => ['rgb' => $c['blanc']]]]]);

    $ws->fromArray(['Jour', 'Date', 'Horaire prévu', 'Pointages',
                    'Prévu', 'Réalisé', 'Écart', 'Prévu', 'Réalisé', 'Écart', 'Statut'], null, 'A8');
    dpx_style($ws, 'A8:K8', [
        'font'      => ['bold' => true, 'color' => ['rgb' => $c['blanc']]],
        'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER],
    ] + dpx_fond($c['marine']));
    $ws->getRowDimension(8)->setRowHeight(20);

    // Corps
    $r       = 9;
    $sem     = null;     // lundi de la semaine en cours
    $s_theo  = 0;
    $s_reel  = 0;
    $s_jours = 0;

    // Les tranches de chaque semaine, déjà calculées par l'appelant.
    $tr_sem_tout = $e['tranches']['semaines'] ?? [];

    $clore = function ($lundi, $theo, $reel, $jours) use ($ws, &$r, $c, $tr_sem_tout) {
        $dim   = date('Y-m-d', strtotime($lundi . ' +6 days'));
        $ecart = $reel - $theo;
        // La colonne Statut est libre sur une ligne de sous-total : elle porte
        // les tranches de CETTE semaine, à côté de ses propres heures.
        $tr_txt = $tr_sem_tout[$lundi]['court'] ?? '';
        if ($tr_txt !== '') {
            $ws->setCellValueExplicit('K' . $r, $tr_txt, DataType::TYPE_STRING);
        }
        $lib   = 'Semaine ' . (int) date('W', strtotime($lundi))
               . ' · du ' . date('d/m', strtotime($lundi)) . ' au ' . date('d/m', strtotime($dim))
               . ($jours < 7 ? '  (' . $jours . ' j. sur ce mois)' : '');
        $ws->setCellValue('A' . $r, $lib);
        $ws->mergeCells('A' . $r . ':D' . $r);
        $ws->setCellValue('E' . $r, dpx_duree($theo));
        $ws->setCellValue('F' . $r, dpx_duree($reel));
        $ws->setCellValueExplicit('G' . $r, dpx_ecart_hm($ecart), DataType::TYPE_STRING);
        $ws->setCellValue('H' . $r, dpx_centiemes($theo));
        $ws->setCellValue('I' . $r, dpx_centiemes($reel));
        $ws->setCellValue('J' . $r, dpx_centiemes($ecart));
        dpx_style($ws, 'A' . $r . ':K' . $r, [
            'font'    => ['bold' => true, 'color' => ['rgb' => $c['marine']]],
            'borders' => ['top'    => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['bleu']]],
                          'bottom' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['bleu']]]],
        ] + dpx_fond($c['bleu_clair']));
        dpx_couleur_ecart($ws, 'G' . $r, $ecart);
        dpx_couleur_ecart($ws, 'J' . $r, $ecart);
        $ws->getRowDimension($r)->setRowHeight(18);
        $r++;
    };

    foreach ($rc['days'] as $ymd => $j) {
        $lundi = date('Y-m-d', strtotime('monday this week', strtotime($ymd)));
        if ($sem !== null && $lundi !== $sem) {
            $clore($sem, $s_theo, $s_reel, $s_jours);
            $s_theo = 0; $s_reel = 0; $s_jours = 0;
        }
        $sem = $lundi;

        $cpt     = dpx_jour_compte($j);
        $s_theo += $cpt['theo'];
        $s_reel += $cpt['reel'];
        $s_jours++;

        $statut = isset($e['statuts'][$ymd]) ? $e['statuts'][$ymd] : $j['statut'];

        $prevu = [];
        foreach ($j['creneaux'] as $cr) { $prevu[] = $cr['debut'] . '-' . $cr['fin']; }

        $pointes = [];
        if (!empty($j['paires'])) {
            foreach ($j['paires'] as $p) {
                $pointes[] = (!empty($p['IN']) ? date('H:i', $p['IN']) : '?')
                           . '-' . (!empty($p['OUT']) ? date('H:i', $p['OUT']) : '?');
            }
        }

        $ws->setCellValue('A' . $r, $jours_fr[(int) $j['dow']]);
        $ws->setCellValue('B' . $r, dpx_date_excel($ymd));
        $ws->setCellValueExplicit('C' . $r, implode(' / ', $prevu), DataType::TYPE_STRING);
        $ws->setCellValueExplicit('D' . $r, implode(' / ', $pointes), DataType::TYPE_STRING);

        // Une journée sans rien à compter reste vide : un repos plein de 0:00
        // noie les journées qui comptent.
        $a_chiffrer = ($cpt['theo'] > 0 || $cpt['reel'] > 0 || $statut === 'absent');
        if ($a_chiffrer) {
            $ws->setCellValue('E' . $r, dpx_duree($cpt['theo']));
            $ws->setCellValue('F' . $r, dpx_duree($cpt['reel']));
            $ws->setCellValueExplicit('G' . $r, dpx_ecart_hm($cpt['ecart']), DataType::TYPE_STRING);
            $ws->setCellValue('H' . $r, dpx_centiemes($cpt['theo']));
            $ws->setCellValue('I' . $r, dpx_centiemes($cpt['reel']));
            $ws->setCellValue('J' . $r, dpx_centiemes($cpt['ecart']));
            dpx_couleur_ecart($ws, 'G' . $r, $cpt['ecart']);
            dpx_couleur_ecart($ws, 'J' . $r, $cpt['ecart']);
        }
        $ws->setCellValue('K' . $r, dpx_libelle_statut($statut, $j['conge'],
            $statut === 'ferie_chome' && empty($j['ferie_paye'])));

        // Habillage de la ligne selon le statut
        $ligne = 'A' . $r . ':K' . $r;
        dpx_style($ws, $ligne, ['borders' => ['bottom' => ['borderStyle' => Border::BORDER_HAIR, 'color' => ['rgb' => $c['gris_bord']]]]]);
        switch ($statut) {
            case 'repos':
            case 'hors_suivi':
                dpx_style($ws, $ligne, ['font' => ['color' => ['rgb' => $c['gris_texte']]]] + dpx_fond($c['gris_fond']));
                break;
            case 'futur':
                dpx_style($ws, $ligne, ['font' => ['italic' => true, 'color' => ['rgb' => $c['gris_texte']]]]);
                break;
            case 'absent':
                dpx_style($ws, $ligne, dpx_fond($c['rouge_fond']));
                dpx_style($ws, 'K' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['rouge']]]]);
                break;
            case 'ferie_chome':
                // Même famille visuelle que le congé — une journée non
                // travaillée et sans reproche —, jamais celle de l'absence.
                dpx_style($ws, $ligne, dpx_fond($c['violet_fond']));
                break;
            case 'conge':
                dpx_style($ws, $ligne, dpx_fond($c['violet_fond']));
                dpx_style($ws, 'K' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['violet']]]]);
                break;
            case 'retard':
                dpx_style($ws, 'K' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['orange']]]] + dpx_fond($c['orange_fond']));
                break;
            case 'partiel':
                dpx_style($ws, 'K' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['orange']]]]);
                break;
            case 'hors_planning':
                dpx_style($ws, 'K' . $r, ['font' => ['bold' => true, 'color' => ['rgb' => $c['bleu']]]]);
                break;
            case 'present':
                dpx_style($ws, 'K' . $r, ['font' => ['color' => ['rgb' => $c['vert']]]]);
                break;
        }
        $r++;
    }
    if ($sem !== null) { $clore($sem, $s_theo, $s_reel, $s_jours); }

    // TOTAL DU MOIS — les chiffres du moteur, pas une somme refaite ici
    $ws->setCellValue('A' . $r, 'TOTAL ' . mb_strtoupper($d['periode']));
    $ws->mergeCells('A' . $r . ':D' . $r);
    $ws->setCellValue('E' . $r, dpx_duree($theo_m));
    $ws->setCellValue('F' . $r, dpx_duree($reel_m));
    $ws->setCellValueExplicit('G' . $r, dpx_ecart_hm($ecart_m), DataType::TYPE_STRING);
    $ws->setCellValue('H' . $r, dpx_centiemes($theo_m));
    $ws->setCellValue('I' . $r, dpx_centiemes($reel_m));
    $ws->setCellValue('J' . $r, dpx_centiemes($ecart_m));
    $ws->setCellValue('K' . $r, (int) $rc['nb_absences'] . ' abs. / '
        . ((int) $rc['nb_conges'] ? (int) $rc['nb_conges'] . ' cong. / ' : '')
        . (int) $rc['nb_retards'] . ' ret.');
    dpx_style($ws, 'A' . $r . ':K' . $r, ['font' => ['bold' => true, 'size' => 11, 'color' => ['rgb' => $c['blanc']]]] + dpx_fond($c['marine']));
    $ws->getRowDimension($r)->setRowHeight(22);
    $der = $r;

    // ── OÙ SONT PASSÉES SES HEURES FÉRIÉES ──────────────────────────────
    //
    // Elles ont quitté le prévu du mois, comme les congés : sans ces lignes,
    // l'onglet du salarié montrerait un prévu diminué sans dire de combien ni
    // pourquoi, et la seule réponse serait sur un autre onglet, tous salariés
    // confondus. Un document doit se suffire à lui-même.
    //
    // Les trois paraissent même à zéro, et dans le même ordre que sur la
    // Synthèse, le CSV et le récapitulatif imprimé : une seule convention sur
    // les quatre documents.
    $rf      = $der + 1;
    $tr_mois = $e['tranches']['mois'] ?? ['c25' => 0, 's25' => 0, 's50' => 0];
    $tr_lib  = $d['tr_libelles'] ?? ['c25' => 'dont 35→39 h', 's25' => 'dont 39→43 h', 's50' => 'dont au-delà de 43 h'];
    foreach ([
        ['dont fériés chômés PAYÉS',     (int) ($rc['minutes_feries_chomees_payees'] ?? 0)],
        ['dont fériés chômés NON PAYÉS', (int) ($rc['minutes_feries_chomees_non_payees'] ?? 0)],
        ['dont fériés travaillés',       (int) ($rc['minutes_feries_travaillees'] ?? 0)],
        // Les tranches du mois, précédées de leur base. Cette base n'est PAS
        // le réalisé de la ligne TOTAL : elle ne compte que les semaines
        // rattachées à ce mois, et elle inclut leurs journées du mois voisin.
        // Elle peut donc dépasser le TOTAL, et c'est pour cela qu'elle porte
        // son propre nom — sinon les trois lignes « dont » se rapporteraient
        // au mauvais chiffre.
        ['Heures des semaines rattachées à ce mois', (int) $tr_mois['minutes']],
        [$tr_lib['c25'], (int) $tr_mois['c25']],
        [$tr_lib['s25'], (int) $tr_mois['s25']],
        [$tr_lib['s50'], (int) $tr_mois['s50']],
    ] as $lf) {
        $ws->setCellValue('A' . $rf, $lf[0]);
        $ws->mergeCells('A' . $rf . ':D' . $rf);
        $ws->setCellValue('E' . $rf, dpx_duree($lf[1]));
        $ws->setCellValue('H' . $rf, dpx_centiemes($lf[1]));
        $ws->getStyle('E' . $rf)->getNumberFormat()->setFormatCode(DPX_FMT_HM);
        $ws->getStyle('H' . $rf)->getNumberFormat()->setFormatCode(DPX_FMT_C);
        dpx_style($ws, 'A' . $rf . ':K' . $rf, ['font' => ['color' => ['rgb' => $c['bleu']]]]);
        dpx_style($ws, 'A' . $rf, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1]]);
        dpx_style($ws, 'E' . $rf . ':J' . $rf, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT]]);
        $rf++;
    }

    // Formats et alignements
    $ws->getStyle('B9:B' . $der)->getNumberFormat()->setFormatCode(DPX_FMT_DATE);
    $ws->getStyle('E9:F' . $der)->getNumberFormat()->setFormatCode(DPX_FMT_HM);
    $ws->getStyle('H9:I' . $der)->getNumberFormat()->setFormatCode(DPX_FMT_C);
    $ws->getStyle('J9:J' . $der)->getNumberFormat()->setFormatCode(DPX_FMT_C_SIGNE);
    dpx_style($ws, 'A9:B' . $der, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER]]);
    dpx_style($ws, 'E9:J' . $der, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_RIGHT]]);
    dpx_style($ws, 'K9:K' . $der, ['alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER]]);
    dpx_style($ws, 'C9:D' . $der, ['font' => ['size' => 9]]);
    // Les libellés de semaine et de total restent à gauche
    foreach ($ws->getMergeCells() as $plage) {
        if (preg_match('/^A(\d+):D\1$/', $plage, $m) && (int) $m[1] >= 9) {
            dpx_style($ws, 'A' . $m[1], ['alignment' => ['horizontal' => Alignment::HORIZONTAL_LEFT, 'indent' => 1]]);
        }
    }
    foreach (['D', 'G'] as $col) {
        dpx_style($ws, $col . '8:' . $col . $der, ['borders' => ['right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['gris_bord']]]]]);
    }
    dpx_style($ws, 'J8:J' . $der, ['borders' => ['right' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['rgb' => $c['gris_bord']]]]]);

    // Légende — sous les sept lignes qui suivent le TOTAL.
    $n = $der + 9;
    $ws->setCellValue('A' . $n, 'Prévu : n\'est compté que ce qui entre dans le total du mois (ni les congés pris, ni les jours fériés chômés, ni les journées à venir). '
        . 'Écart = réalisé − prévu, absences comprises : la somme des jours fait la semaine, celle des semaines fait le mois. '
        . 'Les tranches se calculent sur la semaine civile entière — journées du mois voisin comprises — sur les heures '
        . 'réellement travaillées, puis s\'additionnent ; le module ne calcule aucun montant.'
        . (($d['tr_mention'] ?? '') !== '' ? ' ' . $d['tr_mention'] : ''));
    $ws->mergeCells('A' . $n . ':K' . $n);
    dpx_style($ws, 'A' . $n, ['font' => ['italic' => true, 'size' => 9, 'color' => ['rgb' => $c['gris_texte']]],
                              'alignment' => ['wrapText' => true, 'vertical' => Alignment::VERTICAL_TOP]]);
    $ws->getRowDimension($n)->setRowHeight(26);

    $ws->freezePane('A9');
    dpx_mise_en_page($ws, 'A1:K' . $n, 8);
}

// ─────────────────────────────────────────────────────────────────────
// IMPRESSION — A4 paysage, une page en largeur, en-têtes répétés
// ─────────────────────────────────────────────────────────────────────
function dpx_mise_en_page($ws, $zone, $ligne_entete)
{
    $ps = $ws->getPageSetup();
    $ps->setOrientation(PageSetup::ORIENTATION_LANDSCAPE);
    $ps->setPaperSize(PageSetup::PAPERSIZE_A4);
    $ps->setFitToWidth(1);
    $ps->setFitToHeight(0);
    $ps->setPrintArea($zone);
    $ps->setRowsToRepeatAtTopByStartAndEnd($ligne_entete, $ligne_entete);
    $ws->getPageMargins()->setTop(0.5)->setBottom(0.6)->setLeft(0.4)->setRight(0.4);
    $ws->getHeaderFooter()->setOddFooter('&L&8DoliPointage — DOLIEXPERT&R&8Page &P / &N');
}
