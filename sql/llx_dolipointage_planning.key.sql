-- Index pour llx_dolipointage_planning
--
-- Volontairement minimal : la clé unique uk_dolipointage_planning
-- (entity, fk_user, scenario, jour_semaine, ordre) sert déjà toutes les
-- lectures du moteur, qui filtrent toujours sur entity + fk_user en tête.
-- Un index sur (entity) ou sur (entity, fk_user, scenario, jour_semaine)
-- ferait double emploi avec son préfixe et n'est donc pas créé.
--
-- Seul fk_user seul mérite son index : il n'est pas en tête de la clé unique,
-- et les écrans de suppression/contrôle d'un employé l'interrogent sans entity.

ALTER TABLE llx_dolipointage_planning ADD INDEX idx_dolipointage_planning_user (fk_user);
