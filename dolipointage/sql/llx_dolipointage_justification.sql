-- Copyright (C) 2026 DOLIEXPERT
--
-- Justification d'un écart constaté — DOLIPOINTAGE
--
-- Une ligne = un écart d'une journée, pour un employé et un type donnés.
-- Le fil de discussion qui l'accompagne vit dans la table
-- llx_dolipointage_justification_msg : cette table-ci porte le CONSTAT,
-- celle-là porte les ÉCHANGES.
--
-- Règles portées par ce schéma :
--
--   * type vaut HSUP (heures supplémentaires) ou RETARD. Les deux sont prévus
--     dès l'origine : ajouter les retards plus tard aurait imposé un second
--     cycle d'étalon pour une seule colonne.
--
--   * minutes_constatees FIGE l'écart au moment où la justification est ouverte.
--     C'est le point le plus important de cette table. heures_sup et le retard
--     sont recalculés à chaque affichage depuis le planning courant : modifier
--     un planning, ou supprimer une période de scénario, réécrit les écarts d'un
--     jour passé. Sans ce figement, une justification écrite en août
--     expliquerait en septembre un dépassement qui n'existe plus.
--
--   * seuil_applique fige de même le seuil en vigueur ce jour-là. Si le seuil
--     global passe de 10 à 20 minutes, on doit pouvoir expliquer pourquoi une
--     justification de 15 minutes existe alors qu'elle ne serait plus demandée.
--
--   * UNIQUE sur (entity, fk_user, date_jour, type) : une journée, un type,
--     un seul fil. Aucune des quatre colonnes n'est NULL, la contrainte est
--     donc réellement appliquée par MariaDB.
--
--   * Aucune colonne de validation. Le chef d'atelier n'a rien à approuver :
--     l'employé a travaillé. Il répond dans le fil, il ne valide pas.
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_justification (
    rowid              INT          NOT NULL AUTO_INCREMENT,
    entity             INT          NOT NULL DEFAULT 1,                 -- multi-société Dolibarr
    fk_user            INT          NOT NULL,                           -- FK applicative vers llx_user.rowid
    date_jour          DATE         NOT NULL,                           -- journée concernée
    type               VARCHAR(10)  NOT NULL DEFAULT 'HSUP',            -- HSUP | RETARD
    minutes_constatees INT          NOT NULL,                           -- écart FIGÉ à l'ouverture, en minutes
    seuil_applique     SMALLINT     NOT NULL,                           -- seuil en vigueur ce jour-là, en minutes
    date_creation      DATETIME     NOT NULL,
    tms                TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    UNIQUE KEY uk_dolipointage_justification (entity, fk_user, date_jour, type),
    CONSTRAINT ck_dolipointage_justif_type    CHECK (type IN ('HSUP','RETARD')),
    CONSTRAINT ck_dolipointage_justif_minutes CHECK (minutes_constatees >= 0),
    CONSTRAINT ck_dolipointage_justif_seuil   CHECK (seuil_applique >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
