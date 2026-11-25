-- ─────────────────────────────────────────────────────────────────────────
-- DOLIPOINTAGE — suppression logique des pointages
-- Ajout des quatre colonnes à llx_dolipointage_events sur une instance
-- DÉJÀ installée. Une installation neuve les obtient directement par
-- sql/llx_dolipointage_events.sql — l'ordre des colonnes est identique dans
-- les deux cas (clauses AFTER), les deux chemins produisent donc la même
-- structure.
--
-- ⚠ ADAPTER LE PRÉFIXE : llx_ ici, llx_ sur une instance standard.
-- ─────────────────────────────────────────────────────────────────────────

ALTER TABLE llx_dolipointage_events
    ADD COLUMN deleted       TINYINT(1)   NOT NULL DEFAULT 0 AFTER correction_dt,
    ADD COLUMN deleted_dt    DATETIME     NULL               AFTER deleted,
    ADD COLUMN fk_deleted_by INT          NULL               AFTER deleted_dt,
    ADD COLUMN deletion_note VARCHAR(500) NULL               AFTER fk_deleted_by;

-- Contrôle : doit afficher 20 colonnes, deleted en 16e position
SELECT ordinal_position, column_name, column_type
  FROM information_schema.columns
 WHERE table_schema = DATABASE()
   AND table_name = 'llx_dolipointage_events'
 ORDER BY ordinal_position;
