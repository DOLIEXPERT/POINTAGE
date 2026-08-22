<?php
/* Copyright (C) 2026 DOLIEXPERT
 *
 * Fonctions utilitaires du module DOLIPOINTAGE
 * Ce fichier est inclus par le descripteur modDolipointage.class.php
 */

if (!defined('SYSPATH') && !defined('DOL_DOCUMENT_ROOT')) {
    exit('No direct script access allowed');
}

/**
 * Charge les fichiers JS/CSS spécifiques au module dans le header
 * Appelé depuis les pages du module : llxHeader() ou dol_get_fiche_head()
 *
 * @param  Translate $langs Objet langue Dolibarr
 * @return array            Tableau de fichiers CSS et JS à charger
 */
function dolipointage_load_css_js($langs)
{
    $langs->load('dolipointage@dolipointage');
    return [];
}

/**
 * Retourne le libellé HTML du type de pointage (IN/OUT) avec badge coloré
 *
 * @param  string $type  'IN' ou 'OUT'
 * @param  int    $mode  0=texte seul, 1=badge HTML
 * @return string
 */
function dolipointage_type_label($type, $mode = 1)
{
    global $langs;
    $langs->load('dolipointage@dolipointage');

    if ($type === 'IN') {
        $label = $langs->trans('TypeIN');
        $color = 'success';
    } else {
        $label = $langs->trans('TypeOUT');
        $color = 'danger';
    }

    if ($mode === 0) {
        return $label;
    }

    return '<span class="badge badge-' . $color . '">' . $label . '</span>';
}

/**
 * Retourne le libellé HTML de la section avec badge coloré
 *
 * @param  string $section 'UNIQUE', 'MATIN' ou 'APREM'
 * @param  int    $mode    0=texte seul, 1=badge HTML
 * @return string
 */
function dolipointage_section_label($section, $mode = 1)
{
    global $langs;
    $langs->load('dolipointage@dolipointage');

    $map = [
        'UNIQUE' => ['Section'  . $section, 'info'],
        'MATIN'  => ['SectionMATIN', 'primary'],
        'APREM'  => ['SectionAPREM', 'warning'],
    ];

    $key   = $map[$section][0] ?? ('Section' . $section);
    $color = $map[$section][1] ?? 'secondary';
    $label = $langs->trans($key);

    if ($mode === 0) {
        return $label;
    }

    return '<span class="badge badge-' . $color . '">' . $label . '</span>';
}

/**
 * Convertit une durée en minutes en format lisible "Xh Ymin"
 *
 * @param  int    $minutes Nombre de minutes
 * @return string          Ex: "7h 30min"
 */
function dolipointage_format_duration($minutes)
{
    if ($minutes <= 0) {
        return '0h 00min';
    }
    $h   = intdiv($minutes, 60);
    $min = $minutes % 60;
    return $h . 'h ' . str_pad($min, 2, '0', STR_PAD_LEFT) . 'min';
}

/**
 * Vérifie si le module DOLIPOINTAGE est activé
 *
 * @return bool
 */
function isModEnabled_dolipointage()
{
    global $conf;
    return !empty($conf->dolipointage->enabled);
}

/**
 * Prépare les onglets de navigation des pages admin du module.
 * Centralisé ici pour éviter toute double inclusion entre setup.php et about.php.
 *
 * @return array
 */
function dolipointage_admin_prepare_head()
{
    global $langs;
    $langs->load('dolipointage@dolipointage');

    $h    = 0;
    $head = [];

    $head[$h][0] = dol_buildpath('/dolipointage/admin/setup.php', 1);
    $head[$h][1] = 'Paramètres généraux';
    $head[$h][2] = 'setup';
    $h++;

    $head[$h][0] = dol_buildpath('/dolipointage/admin/setup_employees.php', 1);
    $head[$h][1] = 'Paramètres employés';
    $head[$h][2] = 'employees';
    $h++;

    $head[$h][0] = dol_buildpath('/dolipointage/admin/badges.php', 1);
    $head[$h][1] = 'Badges NFC';
    $head[$h][2] = 'badges';
    $h++;

    $head[$h][0] = dol_buildpath('/dolipointage/admin/about.php', 1);
    $head[$h][1] = $langs->trans('About');
    $head[$h][2] = 'about';
    $h++;

    return $head;
}
