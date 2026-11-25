-- Index pour llx_dolipointage_justification
--
-- La clé unique uk_dolipointage_justification
-- (entity, fk_user, date_jour, type) sert toutes les lectures de l'espace
-- employé, qui filtrent toujours sur entity + fk_user en tête. Aucun index
-- supplémentaire n'est créé pour ce chemin : il ferait double emploi avec un
-- préfixe de cette clé.
--
-- Deux index seulement, pour deux accès que la clé unique ne couvre pas :
--
--   * fk_user seul — il n'est pas en tête de la clé, et les contrôles menés à
--     la suppression d'un utilisateur l'interrogent sans entity.
--
--   * (entity, date_jour) — l'écran du responsable liste TOUS les employés sur
--     une plage de dates. La clé unique commence par (entity, fk_user) et ne
--     peut donc pas servir un balayage par date à travers les employés.

ALTER TABLE llx_dolipointage_justification ADD INDEX idx_dolipointage_justif_user (fk_user);
ALTER TABLE llx_dolipointage_justification ADD INDEX idx_dolipointage_justif_jour (entity, date_jour);
