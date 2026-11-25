-- Copyright (C) 2026 DOLIEXPERT
--
-- Fil de discussion d'une justification — DOLIPOINTAGE
--
-- Une ligne = une entrée du fil rattachée à un écart de
-- llx_dolipointage_justification. La première est l'explication, les suivantes
-- sont les réponses.
--
-- Règles portées par ce schéma :
--
--   * Pas de colonne « ordre ». Le rowid est AUTO_INCREMENT, il porte déjà un
--     ordre total. Une colonne calculée en MAX+1 exigerait un verrou pour
--     éviter deux entrées de même rang si l'employé et le responsable écrivent
--     en même temps : on supprime le problème au lieu de le gérer.
--
--   * origine et fk_cree_par ne font pas double emploi. fk_cree_par dit QUI a
--     écrit, origine dit À QUEL TITRE. Une explication donnée par le salarié
--     lui-même et une explication rapportée par son chef n'ont pas le même
--     poids devant une contestation de paie ; un chef d'atelier qui justifie
--     ses propres heures écrit en EMPLOYE.
--
--   * Une entrée est écrite UNE FOIS. L'application n'offre aucune
--     modification : on ajoute au fil, on ne réécrit pas.
--
--   * tms est conservé précisément parce que l'application interdit la
--     modification. Un administrateur peut toujours intervenir en base ; tms
--     est alors la SEULE chose qui le révélerait. Une entrée dont tms diffère
--     de date_creation est une entrée retouchée, et cela se voit.
--
--   * Pas de contrainte de clé étrangère vers justification : aucune table du
--     module n'en déclare, et en introduire une seule ici créerait une
--     incohérence de traitement. L'intégrité référentielle est un chantier
--     d'ensemble, pas une exception locale.
--
-- Le préfixe llx_ est remplacé automatiquement par Dolibarr (_load_tables)

CREATE TABLE IF NOT EXISTS llx_dolipointage_justification_msg (
    rowid             INT          NOT NULL AUTO_INCREMENT,
    entity            INT          NOT NULL DEFAULT 1,                  -- multi-société Dolibarr
    fk_justification  INT          NOT NULL,                            -- FK applicative vers justification.rowid
    texte             VARCHAR(500) NOT NULL,                            -- l'explication ou la réponse
    origine           VARCHAR(12)  NOT NULL,                            -- EMPLOYE | RESPONSABLE
    fk_cree_par       INT          NOT NULL,                            -- FK applicative vers llx_user.rowid
    date_creation     DATETIME     NOT NULL,
    tms               TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (rowid),
    CONSTRAINT ck_dolipointage_justifmsg_origine CHECK (origine IN ('EMPLOYE','RESPONSABLE')),
    CONSTRAINT ck_dolipointage_justifmsg_texte   CHECK (texte <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
