-- Copyright (C) 2026 DOLIEXPERT
--
-- Planning prévisionnel par employé — DOLIPOINTAGE
--
-- Une ligne = un créneau de travail d'un employé, pour un jour de semaine
-- et un scénario donnés.
--
-- Règles portées par ce schéma :
--   * jour_semaine suit la numérotation ISO de date('N') : 1 = lundi … 7 = dimanche.
--     Les 7 jours sont ouverts : samedi et dimanche sont des jours planifiables
--     comme les autres (décision client du 19/08/2026).
--   * Un jour de repos n'a AUCUNE ligne. Il n'existe pas de ligne « repos ».
--   * Deux créneaux par jour au maximum (ordre = 1 ou 2), aligné sur la colonne
--     events.section qui ne connaît que UNIQUE / MATIN / APREM.
--   * Un créneau ne franchit pas minuit : heure_fin > heure_debut.
--   * La durée théorique d'une journée n'est PAS stockée : elle se calcule en
--     sommant (heure_fin - heure_debut) des créneaux du jour.
--
-- ─────────────────────────────────────────────────────────────────────
-- VERSIONS — schéma 1.5.0, constat 5.0
--
-- Une VERSION est l'ensemble des lignes d'un employé partageant une même
-- date_debut. Elle vaut jusqu'à ce qu'une suivante commence.
--
-- Avant cette évolution, un employé n'avait qu'un seul horaire, appliqué à
-- toutes les dates. Modifier un créneau recalculait donc tout son passé —
-- retards, heures théoriques, dépassements — sans un mot. Un récapitulatif
-- imprimé en septembre cessait de correspondre au module en octobre.
--
-- PAS DE date_fin, ET C'EST DÉLIBÉRÉ.
-- Avec un intervalle fermé, créer une version obligerait à CLORE la
-- précédente, donc à écrire dans des lignes existantes. Une conception dont
-- le but est que le passé ne bouge pas, et qui pour l'atteindre modifie le
-- passé, se contredit. Et une écriture ratée sur deux laisserait un jour sans
-- horaire, qui retombe SILENCIEUSEMENT sur le forfait.
-- Avec date_debut seule, aucune ligne déjà écrite n'est jamais touchée : ni
-- trou ni chevauchement possibles par construction.
--
-- UNE VERSION COUVRE LES DEUX SCÉNARIOS.
-- L'écran édite NORMAL et DEGRADE ensemble et les enregistre ensemble : une
-- version est « les horaires de cet employé, tels que décidés ce jour-là ».
-- Les versionner séparément obligerait à deux recherches pour savoir ce qui
-- s'appliquait un jour donné — deux occasions de se tromper au lieu d'une.
--
-- LE DEGRADE SOUFFRAIT DU MÊME MAL. Les PÉRIODES de scénario étaient déjà
-- datées et conservées ; leur CONTENU ne l'était pas. Un jour de canicule de
-- juin savait qu'il était en conditions anormales, mais relisait les horaires
-- dégradés d'aujourd'hui. Les deux régimes vivant dans cette table, cette
-- évolution les couvre ensemble.
--
-- AVANT LA PREMIÈRE VERSION, il n'y a pas de planning : le moteur retombe sur
-- le forfait, comme il le faisait avant qu'un planning existe. C'est le
-- comportement historiquement exact, et il est déjà écrit.
-- ─────────────────────────────────────────────────────────────────────
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_planning (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,                    -- multi-société Dolibarr
    fk_user         INT          NOT NULL,                              -- FK applicative vers llx_user.rowid
    scenario        VARCHAR(10)  NOT NULL DEFAULT 'NORMAL',             -- NORMAL | DEGRADE (canicule…)
    jour_semaine    TINYINT      NOT NULL,                              -- 1 = lundi … 7 = dimanche
    ordre           TINYINT      NOT NULL DEFAULT 1,                    -- 1 = premier créneau, 2 = second
    heure_debut     TIME         NOT NULL,                              -- ex. 09:00:00
    heure_fin       TIME         NOT NULL,                              -- ex. 12:00:00

    -- Premier jour où cette version s'applique. NOT NULL sans valeur par
    -- défaut : une version sans date de début ne veut rien dire, et aucune
    -- valeur ne peut être devinée à la place de celui qui la saisit.
    date_debut      DATE         NOT NULL,                              -- vaut jusqu'à la version suivante

    date_creation   DATETIME     NOT NULL,
    fk_user_maj     INT          NULL,                                  -- dernier modificateur
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    -- date_debut EN TROISIÈME POSITION, et non à la fin.
    --
    -- L'unicité serait la même dans n'importe quel ordre — c'est l'ensemble
    -- des colonnes qui la définit. Mais la lecture dominante est « la version
    -- en vigueur le jour D pour l'employé U », soit un filtre sur
    -- (entity, fk_user, date_debut <= D). En troisième position, la clé la
    -- sert entièrement ; à la fin, elle ne servirait que de garde-fou.
    UNIQUE KEY uk_dolipointage_planning (entity, fk_user, date_debut, scenario, jour_semaine, ordre),
    CONSTRAINT ck_dolipointage_planning_scenario CHECK (scenario IN ('NORMAL','DEGRADE')),
    CONSTRAINT ck_dolipointage_planning_jour     CHECK (jour_semaine BETWEEN 1 AND 7),
    CONSTRAINT ck_dolipointage_planning_ordre    CHECK (ordre IN (1,2)),
    CONSTRAINT ck_dolipointage_planning_horaire  CHECK (heure_fin > heure_debut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
