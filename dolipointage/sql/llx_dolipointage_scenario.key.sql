-- Index pour llx_dolipointage_scenario
--
-- Inchangé malgré l'ajout de fk_user à la clause de lecture : la table
-- contiendra quelques lignes par an — une par bascule. Sur ce volume, MariaDB
-- parcourt la table plus vite qu'il ne consulte un index, et un index
-- (entity, fk_user, date_debut, date_fin) ne serait que du bruit.
-- À reconsidérer si le nombre de bascules individuelles devenait important.

ALTER TABLE llx_dolipointage_scenario ADD INDEX idx_dolipointage_scenario_periode (entity, date_debut, date_fin);
