-- Table de configuration individuelle par employé — DOLIPOINTAGE
--
-- ÉTAT PHASE A (schéma 1.1.0) — évolution ADDITIVE UNIQUEMENT.
--
-- Les horaires théoriques quittent cette table : ils sont désormais portés par
-- llx_dolipointage_planning, un créneau par ligne, sur 7 jours et 2 scénarios.
-- Ne restent ici que les réglages qui ne dépendent NI du jour NI du scénario.
--
-- Les cinq colonnes marquées OBSOLÈTE ci-dessous sont conservées tant que le
-- moteur (getUserConfig, checkRetard, calcDureeJournee, getNextExpected) et les
-- écrans consommateurs (index.php, recap.php, planning.php, api_manquants.php)
-- les lisent encore. Elles seront supprimées en PHASE B, après la reprise du
-- moteur — voir migration/1.2.0_user_config_drop_obsolete.sql.
-- Les supprimer avant cette reprise casserait le tableau de bord, le
-- récapitulatif mensuel, le planning et l'API n8n.
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_user_config (
    rowid               INT          NOT NULL AUTO_INCREMENT,
    entity              INT          NOT NULL DEFAULT 1,
    fk_user             INT          NOT NULL,                          -- FK applicative vers llx_user.rowid

    -- ── Réglages en vigueur ──────────────────────────────────────────
    concerne_pointage   TINYINT(1)   NOT NULL DEFAULT 1,                -- 0 = hors périmètre du pointage (comptes de service…)
    seuil_retard        SMALLINT     NOT NULL DEFAULT 10,               -- tolérance en minutes, appliquée à TOUS les créneaux
    alerte_retard       TINYINT(1)   NOT NULL DEFAULT 1,                -- 1 = alertes retard actives pour cet employé
    seuil_hsup          SMALLINT     NULL,                              -- surcharge du seuil global d'heures sup (NULL = valeur globale)

    -- NULL, et non NOT NULL DEFAULT 1 comme alerte_retard deux lignes plus
    -- haut. Une colonne créée avec une valeur par défaut inscrit cette valeur
    -- dans toutes les lignes existantes au moment de l'ALTER : on ne peut plus
    -- distinguer « le client a coché » de « la migration a coché ». C'est le
    -- constat 4.19, et c'est la raison de ce NULL.
    -- Lecture : NULL ou 1 → obligation active. Le comportement d'aujourd'hui
    -- est donc conservé sans que la migration écrive dans une seule ligne.
    justification_obligatoire TINYINT(1) NULL DEFAULT NULL,             -- 0 = la fenêtre garde son bouton Fermer

    -- ── OBSOLÈTE — supprimé en phase B, ne plus alimenter ────────────
    heure_entree_matin  TIME         NULL DEFAULT '08:00:00',           -- OBSOLÈTE → planning.heure_debut du 1er créneau
    heure_entree_aprem  TIME         NULL DEFAULT '13:30:00',           -- OBSOLÈTE → planning.heure_debut du 2e créneau
    -- ⚠ TOUTE ÉCRITURE DANS CETTE TABLE DOIT NOMMER CES DEUX COLONNES.
    --
    -- Leur défaut de colonne est 10. Le moteur, lui, applique
    -- DOLIPOINTAGE_RETARD_DEFAUT à un employé qui n'a PAS de ligne — 15 chez
    -- CM Services. Les deux valeurs n'ont aucune raison d'être égales.
    --
    -- Un INSERT qui les omet fait donc tomber la tolérance de l'employé sans
    -- que personne ne l'ait demandé, et deux salariés arrivant à la même minute
    -- cessent d'être jugés pareil — sur un document qui accompagne la paie.
    --
    -- C'est arrivé trois fois : l'écran Paramètres employés (corrigé le 28/08),
    -- deux lignes du 26/08 restées à 10 (constat 4.24), et la création d'un
    -- planning, qui a fait basculer trois employés sur quatre le 01/09, premier
    -- jour d'usage réel.
    --
    -- Ces colonnes sont marquées OBSOLÈTE depuis la phase A, mais ce sont
    -- toujours ELLES que checkRetard() et getJourneeCalcul() lisent. Tant que
    -- c'est le cas, l'avertissement tient.
    seuil_retard_matin  SMALLINT     NOT NULL DEFAULT 10,               -- OBSOLÈTE → seuil_retard
    seuil_retard_aprem  SMALLINT     NOT NULL DEFAULT 10,               -- OBSOLÈTE → seuil_retard
    duree_journee       SMALLINT     NOT NULL DEFAULT 480,              -- OBSOLÈTE → somme des créneaux du jour

    date_creation       DATETIME     NOT NULL,
    fk_user_maj         INT          NULL,                              -- dernier modificateur
    tms                 TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_user_config (entity, fk_user)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
