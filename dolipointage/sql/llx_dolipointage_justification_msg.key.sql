-- Index pour llx_dolipointage_justification_msg
--
-- Un seul index, et il porte le seul accès qui existe : afficher le fil d'une
-- justification donnée, dans l'ordre. (fk_justification, rowid) sert la
-- jointure et le tri en une passe.
--
-- Aucun index sur entity seul ni sur fk_cree_par : le fil n'est jamais lu par
-- entité globale ni par auteur. Le jour où l'on voudra « toutes les entrées
-- écrites par X », il sera temps d'en ajouter un — pas avant.

ALTER TABLE llx_dolipointage_justification_msg ADD INDEX idx_dolipointage_justifmsg_fil (fk_justification, rowid);
