<?php
/* Copyright (C) 2026 DOLIEXPERT
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
 * GNU General Public License for more details.
 */

/**
 * \defgroup   dolipointage    Module DOLIPOINTAGE
 * \brief      Module de pointage QR Code pour ateliers
 * \file       core/modules/modDolipointage.class.php
 * \ingroup    dolipointage
 */

// Protection anti-accès direct
if (!defined('SYSPATH') && !defined('DOL_DOCUMENT_ROOT')) {
    exit('No direct script access allowed');
}

// Chargement de la classe parente Dolibarr
dol_include_once('/dolipointage/lib/dolipointage.lib.php');

/**
 * Descripteur du module DOLIPOINTAGE
 * Nom de la classe = "mod" + nom du module (première lettre majuscule)
 * Ce fichier doit impérativement se trouver dans core/modules/
 */
class modDolipointage extends DolibarrModules
{
    /**
     * Constructeur. Définit tous les paramètres du module.
     *
     * @param DoliDB $db Base de données
     */
    public function __construct($db)
    {
        global $langs, $conf;

        $this->db = $db;

        // ─────────────────────────────────────────────────────────────
        // IDENTITÉ DU MODULE
        // ─────────────────────────────────────────────────────────────

        // Numéro unique du module (plage 500000-599999 réservée aux modules custom)
        $this->numero = 501000;

        // Famille du module (affichage dans la liste des modules)
        $this->family = 'hr';

        // Position dans la famille
        $this->module_position = 500;

        // Nom interne (minuscules, sans espace, sans accent)
        $this->name = preg_replace('/^mod/i', '', get_class($this));
        // → 'Dolipointage'

        // Description courte (visible dans la liste des modules)
        $this->description = 'Système de pointage QR Code pour ateliers (entrée/sortie des employés)';

        // Description longue (visible sur la fiche du module)
        $this->descriptionlong = 'Module de pointage du personnel par QR Code. Chaque employé dispose d\'un QR Code personnel. Gestion des entrées/sorties, modes journée (1 ou 2 sections), alertes retard, tableau de bord RH et récapitulatifs mensuels PDF.';

        // Version du module (format X.Y.Z)
        $this->version = '1.0.0';

        // Clé unique (pour l'update check — laisser vide pour un module custom)
        $this->const_name = 'MAIN_MODULE_' . strtoupper($this->name);

        // Picto du module (dans img/ du module)
        $this->picto = 'dolipointage@dolipointage';

        // ─────────────────────────────────────────────────────────────
        // ÉDITEUR / AUTEUR
        // ─────────────────────────────────────────────────────────────
        $this->editor_name  = 'DOLIEXPERT';
        $this->editor_url   = 'https://www.doliexpert.com';
        $this->editor_squareLogo = dol_buildpath('/dolipointage/img/dolipointage_logo.png', 1);

        // ─────────────────────────────────────────────────────────────
        // DÉPENDANCES (modules Dolibarr requis)
        // ─────────────────────────────────────────────────────────────
        // On a besoin du module Utilisateurs (toujours actif) et Agenda (notifications)
        $this->depends      = ['modAgenda'];
        $this->requiredby   = [];
        $this->conflictwith = [];
        $this->langfiles    = ['dolipointage'];   // → langs/fr_FR/dolipointage.lang
        $this->phpmin       = [7, 4];             // PHP 7.4 minimum
        $this->need_dolibarr_version = [16, 0];   // Dolibarr 16+ minimum

        // ─────────────────────────────────────────────────────────────
        // CONSTANTES DU MODULE
        // Stockées dans llx_const, accessibles via $conf->global->
        // ─────────────────────────────────────────────────────────────
        $this->const = [
            // [nom, type, valeur_defaut, description, visible_dans_admin, entity]
            0 => ['DOLIPOINTAGE_MODE_JOURNEE',      'chaine',  '1',     'Nombre de sections par journée (1 ou 2)',              0, 'current'],
            1 => ['DOLIPOINTAGE_PAUSE_ACTIVE',      'yesno',   '0',     'Déduction pause déjeuner activée',                     0, 'current'],
            2 => ['DOLIPOINTAGE_PAUSE_DUREE',       'chaine',  '45',    'Durée pause déjeuner en minutes',                      0, 'current'],
            3 => ['DOLIPOINTAGE_PAUSE_SEUIL',       'chaine',  '360',   'Seuil déclenchement pause en minutes (360 = 6h)',      0, 'current'],
            4 => ['DOLIPOINTAGE_RETARD_DEFAUT',     'chaine',  '10',    'Seuil retard par défaut en minutes',                   0, 'current'],
            5 => ['DOLIPOINTAGE_RESPONSABLE_ID',    'chaine',  '1',     'ID utilisateur Dolibarr destinataire des alertes',     0, 'current'],
            6 => ['DOLIPOINTAGE_HMAC_SECRET',       'chaine',  '',      'Clé secrète HMAC pour les tokens QR (auto-générée)',   0, 'current'],
        ];

        // ─────────────────────────────────────────────────────────────
        // TABLES SQL
        // Déclarées ici pour le système de mise à jour Dolibarr
        // (la création réelle est faite par _load_tables dans init())
        // ─────────────────────────────────────────────────────────────
        $this->module_parts = [
            'triggers'  => 0,   // pas de trigger pour l'instant
            'login'     => 0,
            'substitutions' => 0,
            'menus'     => 0,
            'tpl'       => 0,
            'barcode'   => 0,
            'models'    => 0,
            'hooks'     => ['data' => [], 'entity' => '0'],
            'css'       => [],
            'js'        => [],
            'tabs'      => [],
            'cronjobs'  => [],
        ];

        // ─────────────────────────────────────────────────────────────
        // DROITS D'ACCÈS
        // Format : [id_droit, libellé, '', 0/1=admin_only, droit_parent]
        // Accessibles via $user->rights->dolipointage->...
        // ─────────────────────────────────────────────────────────────
        $this->rights_class = 'dolipointage';

        // Compteur d'ID de droits (doit être unique dans tout Dolibarr)
        // Préfixe basé sur le numéro de module : 5010xx
        $r = 0;

        $this->rights[$r][0] = 50100; // ID unique
        $this->rights[$r][1] = 'Lire les pointages';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 0;     // non réservé admin
        $this->rights[$r][4] = 'lire';
        $r++;

        $this->rights[$r][0] = 50101;
        $this->rights[$r][1] = 'Créer / modifier des pointages';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'ecrire';
        $r++;

        $this->rights[$r][0] = 50102;
        $this->rights[$r][1] = 'Corriger un pointage manuellement';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'corriger';
        $r++;

        $this->rights[$r][0] = 50103;
        $this->rights[$r][1] = 'Accéder au tableau de bord RH';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'tableau_bord';
        $r++;

        $this->rights[$r][0] = 50104;
        $this->rights[$r][1] = 'Administrer les paramètres du module';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 1;    // réservé admin
        $this->rights[$r][4] = 'administrer';
        $r++;

        $this->rights[$r][0] = 50105;
        $this->rights[$r][1] = 'Générer et révoquer les QR Codes des employés';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 1;
        $this->rights[$r][4] = 'gerer_tokens';

        // ─────────────────────────────────────────────────────────────
        // MENUS
        // Règles Dolibarr :
        //   type='top'  → fk_menu = 0 (entier), leftmenu = 'dolipointage'
        //   type='left' enfants directs → fk_menu = 'fk_mainmenu=dolipointage'
        //   type='left' sous-enfants   → fk_menu = 'fk_mainmenu=xxx,leftmenu=yyy'
        // ─────────────────────────────────────────────────────────────
        $this->menu = [];
        $r = 0;

        // ── TOP : entrée dans la barre de navigation horizontale ─────
        $this->menu[$r++] = [
            'fk_menu'  => 0,                  // entier 0 obligatoire pour type=top
            'type'     => 'top',
            'titre'    => 'Dolipointage',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage',     // identifie le groupe sidebar — DOIT être renseigné
            'url'      => '/dolipointage/pointage/index.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 310,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->lire',
            'target'   => '',
            'user'     => 0,
        ];

        // ── LEFT : enfants directs du top (fk_menu = 'fk_mainmenu=dolipointage') ─
        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageTableauBord',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_bord',
            'url'      => '/dolipointage/pointage/index.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 10,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->tableau_bord',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointagePlanning',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_planning',
            'url'      => '/dolipointage/pointage/planning.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 20,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->tableau_bord',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => '
	Congés & Absences justifiées',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_conges',
            'url'      => '/dolipointage/pointage/conges.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 25,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->tableau_bord',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageListe',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_liste',
            'url'      => '/dolipointage/pointage/list.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 30,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->lire',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageQRCodes',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_qrcodes',
            'url'      => '/dolipointage/pointage/qrcodes.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 40,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->gerer_tokens',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageParametres',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_params',
            'url'      => '/dolipointage/admin/setup.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 50,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->rights->dolipointage->administrer',
            'target'   => '',
            'user'     => 0,
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // INIT — appelé au clic "Activer" dans Configuration > Modules
    // ─────────────────────────────────────────────────────────────────
    /**
     * Fonction d'activation du module.
     * Crée les tables SQL et enregistre menus/droits/constantes.
     *
     * @param  string $options Options
     * @return int             1 si OK, -1 si erreur
     */
public function init($options = '')
{
    global $conf;
    require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

    // Génération de la clé HMAC si elle n'existe pas encore
    if (empty($conf->global->DOLIPOINTAGE_HMAC_SECRET)) {
        dolibarr_set_const(
            $this->db,
            'DOLIPOINTAGE_HMAC_SECRET',
            bin2hex(random_bytes(32)),
            'chaine',
            0,
            '',
            $conf->entity
        );
    }

    // Création des tables SQL
    $result = $this->_load_tables('/dolipointage/sql/');
    if ($result < 0) return -1;

    // Enregistrement des menus, droits et constantes
    $result = $this->_init([], $options);

    // ← AJOUTER ICI
    // Génération clé API — INSERT uniquement si elle n'existe pas ou est vide
// Vérifier si la clé API existe déjà avec une valeur non vide
$sql_check = "SELECT value FROM " . MAIN_DB_PREFIX . "const"
    . " WHERE name = 'DOLIPOINTAGE_API_KEY'"
    . " AND entity = " . (int)$conf->entity
    . " LIMIT 1";
$res_check = $this->db->query($sql_check);
$existing  = ($res_check && $this->db->num_rows($res_check) > 0)
    ? $this->db->fetch_object($res_check)
    : null;

$new_key = bin2hex(random_bytes(16));

if (!$existing) {
    // N'existe pas → INSERT
    $this->db->query("INSERT INTO " . MAIN_DB_PREFIX . "const"
        . " (name, value, type, visible, note, entity)"
        . " VALUES ('DOLIPOINTAGE_API_KEY', '" . $this->db->escape($new_key) . "', 'chaine', 0, 'Clé API n8n', " . (int)$conf->entity . ")");
} elseif (empty($existing->value)) {
    // Existe mais vide → UPDATE
    $this->db->query("UPDATE " . MAIN_DB_PREFIX . "const"
        . " SET value = '" . $this->db->escape($new_key) . "'"
        . " WHERE name = 'DOLIPOINTAGE_API_KEY'"
        . " AND entity = " . (int)$conf->entity);
}
// Si existe et non vide → on ne touche pas

    return $result;

}

    // ─────────────────────────────────────────────────────────────────
    // REMOVE — appelé au clic "Désactiver"
    // Par convention Dolibarr : on ne supprime JAMAIS les tables
    // ─────────────────────────────────────────────────────────────────
    /**
     * Fonction de désactivation du module.
     * Supprime menus/droits/constantes mais conserve les données en base.
     *
     * @param  string $options Options
     * @return int             1 si OK, -1 si erreur
     */
    public function remove($options = '')
    {
        // Les tables et leurs données sont CONSERVÉES en base
        return $this->_remove([], $options);
    }
}
