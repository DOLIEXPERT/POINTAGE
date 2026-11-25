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
        $this->version = '1.2.0';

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
        // TRAVAUX PLANIFIÉS
        //
        // Le contrôle du soir existait depuis l'origine dans la classe métier,
        // mais rien ne l'appelait : l'alerte reposait entièrement sur un
        // automate externe (n8n) qui se contentait de lire une API et de
        // recopier un message — au prix d'un jeton Telegram exposé dans la
        // réponse de cette API.
        //
        // Déclaré ici, le job est créé à l'activation du module, visible dans
        // Accueil → Outils d'administration → Travaux planifiés, avec sa date
        // de dernière exécution et son dernier retour.
        //
        // Prérequis : le module « Travaux planifiés » doit être activé ET une
        // tâche cron côté hébergeur doit appeler scripts/cron/cron_run_jobs.php.
        // Sans elle, Dolibarr n'exécute rien de lui-même.
        // ─────────────────────────────────────────────────────────────

        // Première exécution calée sur l'heure choisie dans les paramètres du
        // module. Elle reste modifiable ensuite sur la fiche du travail.
        $heure_cron = getDolGlobalString('DOLIPOINTAGE_HEURE_CRON', '20:00');
        $h_cron     = (int) substr($heure_cron, 0, 2);
        $m_cron     = (int) substr($heure_cron, 3, 2);
        $datestart  = dol_mktime($h_cron, $m_cron, 0, (int) date('m'), (int) date('d'), (int) date('Y'));

        $this->cronjobs = [
            0 => [
                'label'         => 'DoliPointage — contrôle des sorties manquantes',
                'jobtype'       => 'method',
                'class'         => '/dolipointage/class/dolipointageevent.class.php',
                'objectname'    => 'DolipointageEvent',
                'method'        => 'cronControleSoir',
                'parameters'    => '',
                'comment'       => 'Enregistre une anomalie pour chaque employé entré sans être sorti, '
                    . 'et prévient le chef d\'atelier sur Telegram. À exécuter une fois par jour, en fin de journée. '
                    . 'DÉSACTIVÉ sur les instances dont la racine web ne s\'appelle pas htdocs : '
                    . 'le contrôle y passe par scripts/run_cron.php, appelé par la cron de l\'hébergeur.',
                'frequency'     => 1,
                'unitfrequency' => 3600 * 24,
                'priority'      => 50,
                // DÉSACTIVÉ, et ce n'est pas une précaution : sur cette instance
                // ce travail ne peut PAS s'exécuter.
                //
                // Le lanceur natif de Dolibarr cherche master.inc.php dans
                // ../../htdocs/ ; la racine web s'appelle ici « gestion ». Le
                // contrôle du soir passe donc par scripts/run_cron.php, appelé
                // directement par la cron de l'hébergeur — et cet appel direct
                // n'alimente pas le registre des travaux planifiés.
                //
                // Laissé à 1, le travail apparaissait « Programmé » avec des
                // compteurs figés au jour de l'installation. Deux personnes ont
                // conclu, le 02/09/2026, que le contrôle était arrêté depuis dix
                // jours alors qu'il tournait tous les soirs. C'était le constat
                // 4.30 : l'écran mentait, pas le dispositif.
                //
                // Désactivé plutôt que supprimé : l'entrée documente l'intention,
                // et redevient utilisable telle quelle sur une installation à
                // l'arborescence standard — il suffira d'y remettre 1.
                'status'        => 0,
                'test'          => 'isModEnabled("dolipointage")',
                'datestart'     => $datestart,
            ],
        ];

        // ─────────────────────────────────────────────────────────────
        // DROITS D'ACCÈS
        // Format : [id, libellé, type, accordé_par_défaut (0/1), clé]
        //
        //   [0] L'id est dérivé de $this->numero (501000) → 501000xx.
        //       L'ancienne plage 50100-50105 appartenait au module TakePOS
        //       du cœur (numero 50100) : Dolibarr résolvant les libellés par
        //       la clé de langue Permission<id> avant le libellé stocké,
        //       le droit 50101 s'affichait « Utiliser le Point De Vente ».
        //
        //   [3] signifie « accordé par défaut à l'activation », et NON
        //       « réservé aux administrateurs » comme l'annonçait le
        //       commentaire d'origine.
        //       TOUS les droits sont à 0, y compris 'monespace' : les
        //       attributions passent exclusivement par les groupes Dolibarr
        //       (Mécaniciens et CHAUFFEURS pour 'monespace', « Pointage —
        //       responsable » pour les droits sensibles). Une réactivation du
        //       module — voie normale d'évolution du schéma sur ce projet —
        //       reste ainsi sans effet sur les droits déjà attribués.
        //
        // Testés via $user->hasRight('dolipointage', '<clé>')
        // ─────────────────────────────────────────────────────────────
        $this->rights_class = 'dolipointage';

        $r = 0;

        // 50100001 — attribué par les groupes métier, jamais par défaut
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Consulter son propre pointage et justifier ses heures supplémentaires';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'monespace';
        $r++;

        // 50100002 — consultation de TOUS les employés (ex-lire + ex-tableau_bord)
        //
        // ATTENTION — NE PAS RENOMMER CETTE CLÉ EN 'lire'. Voir SEC-19.
        //
        // User::addrights() du cœur ajoute automatiquement, en plus du droit
        // demandé, celui du même module dont la clé vaut littéralement 'lire'.
        // Mesuré le 20/08/2026 sur un compte vierge : accorder 'monespace'
        // seul depuis une fiche utilisateur allumait aussi ce droit-ci, qui
        // ouvre les pointages de TOUT LE MONDE — et six écrans acceptent
        // ?fk_user= sans contrôle d'appartenance. Un mécanicien lisait le
        // récapitulatif d'un collègue.
        //
        // Aucun droit du module ne portant plus la clé 'lire', le cœur ne
        // trouve rien à ajouter. UserGroup::addrights() n'a jamais eu ce
        // comportement : l'attribution par groupes était déjà sûre.
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Consulter les pointages de tous les employés';
        $this->rights[$r][2] = 'r';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'consulter_tous';
        $r++;

        // 50100003
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Corriger un pointage, saisir les congés, valider les justifications';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'corriger';
        $r++;

        // 50100004 — droit du chef d'atelier sur les plannings
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Gérer les plannings, les horaires et le périmètre des employés';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'parametrer_employes';
        $r++;

        // 50100005 — ex-gerer_tokens, élargi aux badges NFC
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Attribuer et révoquer les badges NFC et les liens de pointage';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'gerer_acces';
        $r++;

        // 50100006 — paramètres techniques uniquement (clé API, alertes, mode)
        $this->rights[$r][0] = $this->numero . sprintf('%02d', $r + 1);
        $this->rights[$r][1] = 'Administrer les paramètres techniques du module';
        $this->rights[$r][2] = 'w';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'administrer';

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
            // Deux populations entrent par ici : le responsable, qui consulte
            // tout le monde, et le salarié, qui ne consulte que lui-même. Sans
            // le second terme, un employé n'ayant que 'monespace' ne verrait
            // AUCUNE entrée Dolipointage et son espace serait inatteignable.
            //
            // L'url reste le tableau de bord : c'est index.php qui réoriente le
            // salarié vers son espace, plutôt qu'un fichier d'aiguillage de plus.
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous") || $user->hasRight("dolipointage", "monespace")',
            'target'   => '',
            'user'     => 0,
        ];

        // ── LEFT : enfants directs du top (fk_menu = 'fk_mainmenu=dolipointage') ─
        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageMonEspace',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_monespace',
            'url'      => '/dolipointage/pointage/monespace.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 5,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->hasRight("dolipointage", "monespace")',
            'target'   => '',
            'user'     => 0,
        ];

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
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous")',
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
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous")',
            'target'   => '',
            'user'     => 0,
        ];

        // Saisie des plannings prévisionnels et historique des bascules.
        // Entrée de menu propre, et non un onglet sous « Paramètres » : ce
        // dernier mène à setup.php, réservé à 'administrer'. Sans elle, un chef
        // d'atelier détenant 'parametrer_employes' n'atteindrait pas l'écran
        // que ce droit est justement censé lui ouvrir.
        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointagePlanningsPrev',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_plannings_prev',
            'url'      => '/dolipointage/admin/planning.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 22,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->hasRight("dolipointage", "parametrer_employes")',
            'target'   => '',
            'user'     => 0,
        ];

        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageConges',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_conges',
            'url'      => '/dolipointage/pointage/conges.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 25,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous")',
            'target'   => '',
            'user'     => 0,
        ];

        // Les depassements d'horaire, cote responsable. Sous 'consulter_tous'
        // et non 'corriger' : l'ecran se lit sans pouvoir y ecrire, et un chef
        // d'equipe qui consulte sans corriger doit pouvoir savoir ce qui a ete
        // explique.
        $this->menu[$r++] = [
            'fk_menu'  => 'fk_mainmenu=dolipointage',
            'type'     => 'left',
            'titre'    => 'MenuPointageJustifications',
            'mainmenu' => 'dolipointage',
            'leftmenu' => 'dolipointage_justifications',
            'url'      => '/dolipointage/pointage/justifications.php',
            'langs'    => 'dolipointage@dolipointage',
            'position' => 26,
            'enabled'  => 'isModEnabled("dolipointage")',
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous")',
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
            'perms'    => '$user->hasRight("dolipointage", "consulter_tous")',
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
            'perms'    => '$user->hasRight("dolipointage", "gerer_acces")',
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
            'perms'    => '$user->hasRight("dolipointage", "administrer")',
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
        . " VALUES ('DOLIPOINTAGE_API_KEY', '" . $this->db->escape($new_key) . "', 'chaine', 0, 'Cle API de la pointeuse NFC', " . (int)$conf->entity . ")");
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
