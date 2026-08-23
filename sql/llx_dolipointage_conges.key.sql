ALTER TABLE llx_dolipointage_conges ADD INDEX idx_dolipointage_conges_user    (fk_user);
ALTER TABLE llx_dolipointage_conges ADD INDEX idx_dolipointage_conges_entity  (entity);
ALTER TABLE llx_dolipointage_conges ADD INDEX idx_dolipointage_conges_dates   (date_debut, date_fin);
ALTER TABLE llx_dolipointage_conges ADD INDEX idx_dolipointage_conges_statut  (statut);
