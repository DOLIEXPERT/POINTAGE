-- Copyright (C) 2026 DOLIEXPERT
--
-- Historisation du scénario de planning actif — DOLIPOINTAGE
--
-- Une ligne = une portée + un scénario + une période.
-- Le responsable bascule en « conditions anormales » (canicule…) : on ferme la
-- période courante et on en ouvre une nouvelle.
--
-- DEUX NIVEAUX DE PORTÉE — fk_user
--   NULL       : bascule générale, tout l'atelier. UNE SEULE ligne, jamais une
--                par employé — un salarié embauché pendant la période est ainsi
--                couvert automatiquement.
--   renseigné  : bascule individuelle, pour les exceptions.
--
--   Une ligne individuelle ÉCRASE la ligne générale, quelle que soit sa valeur.
--   C'est ce qui permet d'exempter un employé pendant une bascule globale :
--   l'absence de ligne signifie « hérite du niveau supérieur », il faut donc
--   une ligne individuelle portant explicitement 'NORMAL' pour l'exempter.
--
-- Pourquoi une table et non une simple constante :
--   sans historique, régénérer en septembre le récapitulatif de juillet
--   recalculerait les heures théoriques de la semaine de canicule avec le
--   scénario COURANT. Le récapitulatif mensuel étant un document signé par
--   l'employé et son responsable, il doit rester reproductible à l'identique.
--
-- Lecture du scénario applicable à une date D pour un employé U :
--   SELECT scenario FROM llx_dolipointage_scenario
--    WHERE entity = X
--      AND date_debut <= D AND (date_fin IS NULL OR date_fin >= D)
--      AND (fk_user IS NULL OR fk_user = U)
--    ORDER BY (fk_user IS NOT NULL) DESC, date_debut DESC, rowid DESC
--    LIMIT 1;
--   Le premier critère de tri fait gagner la portée individuelle ; les deux
--   suivants départagent deux périodes de même portée qui se chevaucheraient.
--   Aucune ligne trouvée => 'NORMAL' (comportement par défaut).
--
-- Règles non exprimables en SQL, à tenir côté applicatif :
--   - au plus UNE période ouverte (date_fin IS NULL) PAR PORTÉE : une générale,
--     plus une par employé. MariaDB n'appliquant pas l'unicité sur les valeurs
--     NULL, aucun index unique ne peut le garantir.
--   - pas de chevauchement entre deux périodes de même portée.
--   - à la fermeture d'une période générale, proposer la clôture en cascade des
--     bascules individuelles encore ouvertes : sans quoi un employé resterait
--     en dégradé après le retour à la normale, silencieusement, avec des heures
--     théoriques fausses sur son récapitulatif.
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_scenario (
    rowid           INT          NOT NULL AUTO_INCREMENT,
    entity          INT          NOT NULL DEFAULT 1,
    fk_user         INT          NULL,                                  -- portée : NULL = tout l'atelier, sinon l'employé visé
    scenario        VARCHAR(10)  NOT NULL,                              -- NORMAL | DEGRADE
    date_debut      DATE         NOT NULL,                              -- premier jour inclus
    date_fin        DATE         NULL,                                  -- dernier jour inclus, NULL = période en cours
    motif           VARCHAR(255) NULL,                                  -- « canicule », « intempéries »…
    fk_user_maj     INT          NOT NULL,                              -- AUTEUR de la bascule, à ne pas confondre avec fk_user
    date_creation   DATETIME     NOT NULL,
    tms             TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    CONSTRAINT ck_dolipointage_scenario_valeur CHECK (scenario IN ('NORMAL','DEGRADE')),
    CONSTRAINT ck_dolipointage_scenario_ordre  CHECK (date_fin IS NULL OR date_fin >= date_debut)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
