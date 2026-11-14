<?php
/* Copyright (C) 2026 DOLIEXPERT
 *
 * Classe principale du module DOLIPOINTAGE
 * Gère les événements de pointage (création, validation, calculs, alertes)
 */

if (!defined('SYSPATH') && !defined('DOL_DOCUMENT_ROOT')) {
    exit('No direct script access allowed');
}

// Les helpers de planning et de scénario vivent dans la lib. public/api_pointer.php
// n'inclut que cette classe : c'est donc elle qui doit garantir leur présence.
dol_include_once('/dolipointage/lib/dolipointage.lib.php');

/**
 * Classe DolipointageEvent
 * Un objet = un événement de pointage (une ligne dans llx_dolipointage_events)
 */
class DolipointageEvent
{
    // ─────────────────────────────────────────────────────────────────
    // PROPRIÉTÉS — correspondent aux colonnes de llx_dolipointage_events
    // ─────────────────────────────────────────────────────────────────

    /** @var DoliDB Base de données */
    public $db;

    /** @var int ID de l'enregistrement (rowid) */
    public $id;

    /** @var int Entity Dolibarr (multi-société) */
    public $entity;

    /** @var int ID de l'utilisateur (fk_user → llx_user.rowid) */
    public $fk_user;

    /** @var string Date/heure du pointage (format BDD : 'Y-m-d H:i:s') */
    public $pointage_dt;

    /** @var string Type : 'IN' ou 'OUT' */
    public $type_pointage;

    /** @var string Section : 'UNIQUE', 'MATIN' ou 'APREM' */
    public $section;

    /** @var string Adresse IP du terminal */
    public $ip_address;

    /** @var string User agent du navigateur */
    public $user_agent;

    /** @var int 1 si anomalie détectée */
    public $is_anomaly;

    /** @var string Type d'anomalie : RETARD, SORTIE_MANQUANTE */
    public $anomaly_type;

    /** @var int 1 si corrigé manuellement */
    public $corrected;

    /** @var int ID du correcteur (fk_user) */
    public $fk_corrected_by;

    /** @var string Motif de correction (obligatoire) */
    public $correction_note;

    /** @var string Date/heure de correction */
    public $correction_dt;

    /** @var int 1 si le pointage a été supprimé (effacement logique) */
    public $deleted;

    /** @var string Date/heure de la suppression */
    public $deleted_dt;

    /** @var int Utilisateur ayant supprimé le pointage */
    public $fk_deleted_by;

    /** @var string Motif de la suppression */
    public $deletion_note;

    /** @var string Date de création */
    public $date_creation;

    /** @var string Dernier message d'erreur */
    public $error = '';

    /** @var array Tableau des erreurs */
    public $errors = [];

    /** @var string Retour du travail planifié, affiché sur sa fiche Dolibarr */
    public $output = '';

    /** @var array Cache des configurations individuelles : [fk_user] => config */
    private $cache_config = [];

    /** @var array Cache des congés validés : [fk_user] => liste de périodes */
    private $cache_conges = [];

    /** @var string|false|null Date du premier événement jamais enregistré. */
    private $cache_premier_evt = null;

    /** @var array Date du premier événement PAR EMPLOYÉ : [fk_user] => 'Y-m-d'|false */
    private $cache_premier_evt_user = [];

    /** @var array Cache des semaines types : [fk_user|scenario] => [jour => créneaux] */
    private $cache_planning = [];

    /** Dates de début des versions d'horaires, par employé — constat 5.0. */
    private $cache_versions = [];

    /** @var array Cache du planning résolu : [fk_user|date] => planning du jour */
    private $cache_planning_jour = [];

    // ─────────────────────────────────────────────────────────────────
    // CONSTRUCTEUR
    // ─────────────────────────────────────────────────────────────────

    /**
     * @param DoliDB $db Base de données Dolibarr
     */
    public function __construct($db)
    {
        $this->db     = $db;
        $this->entity = isset($GLOBALS['conf']) ? $GLOBALS['conf']->entity : 1;
    }

    // ─────────────────────────────────────────────────────────────────
    // CREATE — Enregistrer un pointage
    // ─────────────────────────────────────────────────────────────────

    /**
     * Crée un nouveau pointage en base après validation des règles de gestion.
     * C'est la méthode centrale appelée depuis la page publique de scan.
     *
     * @param  int    $fk_user      ID utilisateur Dolibarr
     * @param  string $type         'IN' ou 'OUT'
     * @param  string $section      'UNIQUE', 'MATIN' ou 'APREM'
     * @param  string $ip           Adresse IP
     * @param  string $user_agent   User agent navigateur
     * @return int                  ID créé si OK, -1 si erreur
     */
    public function create($fk_user, $type, $section, $ip = '', $user_agent = '')
    {
        global $conf;

        $now = dol_now();

        // ── Validation des paramètres ──────────────────────────────
        if (empty($fk_user) || !in_array($type, ['IN', 'OUT'])) {
            $this->error = 'Paramètres invalides (fk_user ou type)';
            return -1;
        }
        if (!in_array($section, ['UNIQUE', 'MATIN', 'APREM'])) {
            $this->error = 'Section invalide : ' . $section;
            return -1;
        }

        // ── B-03 — DÉLAI MINIMUM ENTRE DEUX BADGES ────────────────
        //
        // Il n'en existait aucun, sur aucun des deux chemins. Deux
        // présentations à une minute d'intervalle faisaient valoir UNE MINUTE
        // à la matinée — le second badge prenant le type suivant de la
        // séquence — et décalaient toute la journée. Sur un horaire continu,
        // elles fermaient la journée en une minute, définitivement.
        //
        // Le cas n'est pas théorique : quelqu'un qui n'est pas sûr d'avoir
        // badgé recommence, et un lecteur peut relire un badge.
        //
        // ICI ET NON DANS LES DEUX PAGES PUBLIQUES : c'est le seul endroit par
        // lequel les deux chemins passent. Le poser en amont l'aurait laissé à
        // écrire deux fois, et à oublier une fois.
        //
        // Le refus n'est pas muet — les deux appelants affichent $this->error —
        // et il laisse une trace, sans quoi on remplacerait un silence par un
        // autre (Q-07). Cette trace n'est PAS un pointage : le badge a été
        // refusé, il n'a pas eu lieu.
        $delai_min = getDolGlobalInt('DOLIPOINTAGE_DELAI_MIN_BADGE', 120);
        if ($delai_min > 0) {
            $sql_prec = "SELECT MAX(pointage_dt) AS dernier FROM " . MAIN_DB_PREFIX . "dolipointage_events"
                . " WHERE fk_user = " . (int) $fk_user
                . " AND entity = " . (int) $conf->entity
                . " AND pointage_dt IS NOT NULL"
                . " AND deleted = 0 AND corrected = 0";

            $res_prec = $this->db->query($sql_prec);
            if ($res_prec) {
                $o_prec = $this->db->fetch_object($res_prec);
                $this->db->free($res_prec);

                if (!empty($o_prec->dernier)) {
                    $ts_prec = $this->db->jdate($o_prec->dernier);
                    $ecart   = $now - $ts_prec;

                    if ($ts_prec && $ecart >= 0 && $ecart < $delai_min) {
                        dol_include_once('/dolipointage/lib/dolipointage.lib.php');
                        dolipointage_refus_delai_ecrire($this->db, $fk_user, $ecart);

                        $this->error = 'Badge déjà enregistré il y a ' . (int) $ecart . ' secondes.';

                        return -1;
                    }
                }
            }
        }

        // ── Vérification de la cohérence (règles métier) ──────────
        $coherence = $this->checkCoherence($fk_user, $type, $section, $now);
        $is_anomaly  = (int) $coherence['anomaly'];
        $anomaly_type = $coherence['anomaly_type'];

        // Blocage si anomalie critique (heure incohérente)
        if ($coherence['block']) {
            $this->error = $coherence['message'];
            return -1;
        }

        // ── Insertion en base ──────────────────────────────────────
        $this->db->begin();

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_events"
            . " (entity, fk_user, pointage_dt, type_pointage, section,"
            . "  ip_address, user_agent, is_anomaly, anomaly_type,"
            . "  corrected, date_creation)"
            . " VALUES ("
            . (int) $conf->entity . ","
            . (int) $fk_user . ","
            . "'" . $this->db->escape(dol_print_date($now, 'dayrfc') . ' ' . dol_print_date($now, '%H:%M:%S')) . "',"
            . "'" . $this->db->escape($type) . "',"
            . "'" . $this->db->escape($section) . "',"
            . "'" . $this->db->escape($ip) . "',"
            . "'" . $this->db->escape(substr($user_agent, 0, 255)) . "',"
            . (int) $is_anomaly . ","
            . ($anomaly_type ? "'" . $this->db->escape($anomaly_type) . "'" : "NULL") . ","
            . "0,"
            . "'" . $this->db->idate($now) . "'"
            . ")";

        $res = $this->db->query($sql);
        if (!$res) {
            $this->db->rollback();
            $this->error = $this->db->lasterror();
            return -1;
        }

        $this->id = $this->db->last_insert_id(MAIN_DB_PREFIX . 'dolipointage_events');

        $this->db->commit();

        // ── Actions post-création ──────────────────────────────────

        // Une sortie réelle rend caduque la sortie manquante éventuellement
        // constatée pour la même section : on la marque corrigée plutôt que de
        // laisser deux lignes contradictoires dans le relevé du salarié.
        if ($type === 'OUT') {
            $this->leverSortieManquante($fk_user, $section, dol_print_date($now, '%Y-%m-%d'));
        }

        // Vérification du retard (uniquement sur les entrées)
        if ($type === 'IN') {
            $this->checkRetard($fk_user, $section, $now);
        }

        // Alerte si anomalie détectée
        if ($is_anomaly) {
            $this->sendAnomalyAlert($fk_user, $type, $section, $anomaly_type, $now);
        }

        return $this->id;
    }

    // ─────────────────────────────────────────────────────────────────
    // RÈGLES DE COHÉRENCE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Vérifie la cohérence d'un pointage avant insertion.
     * Avec le QR code unique et getNextExpected(), les anomalies DOUBLE_IN,
     * NO_IN et HEURE_INCOHERENTE sont impossibles — seul le RETARD est détecté ici.
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $type     'IN' ou 'OUT'
     * @param  string $section  'UNIQUE', 'MATIN' ou 'APREM'
     * @param  int    $now      Timestamp courant
     * @return array            ['anomaly'=>bool, 'anomaly_type'=>string, 'block'=>bool, 'message'=>string]
     */
    public function checkCoherence($fk_user, $type, $section, $now)
    {
        // Avec le QR code unique, getNextExpected() gère automatiquement
        // l'alternance IN/OUT — aucune anomalie de cohérence possible
        return [
            'anomaly'      => false,
            'anomaly_type' => '',
            'block'        => false,
            'message'      => '',
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // DÉTERMINATION AUTOMATIQUE DU PROCHAIN POINTAGE ATTENDU
    // ─────────────────────────────────────────────────────────────────

    /**
     * Détermine automatiquement le type (IN/OUT) et la section (MATIN/APREM/UNIQUE)
     * attendus pour le prochain pointage d'un employé.
     * C'est cette méthode qui est appelée à l'affichage de la page de scan.
     *
     * @param  int $fk_user  ID utilisateur
     * @return array         ['type'=>'IN'|'OUT', 'section'=>'UNIQUE'|'MATIN'|'APREM', 'label'=>string]
     */
    public function getNextExpected($fk_user)
    {
        global $conf;

        $today = dol_print_date(dol_now(), '%Y-%m-%d');

        // Nombre de sections attendues CE JOUR pour CET employé — déduit de son
        // planning, et non plus d'un réglage d'atelier unique pour tout le monde.
        $cadence = $this->getCadenceJour($fk_user, $today);

        // Tous les événements non-corrigés du jour pour cet employé.
        // Les anomalies SORTIE_MANQUANTE en font partie : une sortie manquante
        // déjà constatée TIENT LIEU de sortie dans la séquence, sans quoi
        // l'employé se voit proposer une entrée d'après-midi à chaque badge et
        // ne peut plus jamais clore sa journée.
        $sql = "SELECT type_pointage, section, anomaly_type"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND " . $this->sqlFiltreJour($today)
            . " AND corrected = 0"
            . " AND deleted = 0"
            . " ORDER BY pointage_dt ASC";

        $res  = $this->db->query($sql);
        $done = [];
        // Sorties constatées mais jamais badgées. Elles font avancer la
        // séquence, mais ne valent pas une vraie sortie : si l'employé se
        // présente encore, c'est qu'il n'était pas parti.
        $fantomes = [];
        // Les sections dont une ENTRÉE a été badgée, dans l'ordre où elles
        // l'ont été. C'est ce qui permet de savoir laquelle est encore
        // ouverte, et donc de refermer avant de proposer autre chose.
        $entrees = [];
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $cle    = $obj->type_pointage . '_' . $obj->section;
                $done[] = $cle;
                if ($obj->type_pointage === 'IN') {
                    $entrees[] = $obj->section;
                }
                if ($obj->anomaly_type === 'SORTIE_MANQUANTE') {
                    $fantomes[] = $cle;
                }
            }
            $this->db->free($res);
        }

        if ($cadence['sections'] < 2) {
            // ── Journée continue : une seule session ─────────────────
            // Séquence : IN_UNIQUE → OUT_UNIQUE → journée terminée
            if (!in_array('IN_UNIQUE', $done)) {
                return ['type' => 'IN',  'section' => 'UNIQUE', 'label' => 'Entrée'];
            }
            if (!in_array('OUT_UNIQUE', $done)) {
                return ['type' => 'OUT', 'section' => 'UNIQUE', 'label' => 'Sortie'];
            }
            // La seule « sortie » du jour est une anomalie ? L'employé est
            // devant la pointeuse, donc il n'était pas parti : on lui rend sa
            // sortie réelle plutôt que de lui répondre « journée complète ».
            // L'anomalie sera levée à l'enregistrement.
            if (in_array('OUT_UNIQUE', $fantomes)) {
                return ['type' => 'OUT', 'section' => 'UNIQUE', 'label' => 'Sortie'];
            }

            // Journée complète
            return ['type' => 'DONE', 'section' => 'UNIQUE', 'label' => 'Journée terminée'];
} else {
            // ── Deux services : matin puis après-midi ────────────────

            // Aucun pointage aujourd'hui et l'heure du second créneau est
            // proche : l'employé prend son poste l'après-midi, on ne lui
            // réclame pas une entrée du matin qu'il ne fera jamais.
            if (empty($done)) {
                $ts_aprem     = strtotime($today . ' ' . $cadence['bascule']);
                $ts_tolerance = $ts_aprem - (30 * 60);
                $now_ts       = dol_now();

                if ($now_ts >= $ts_tolerance) {
                    return ['type' => 'IN', 'section' => 'APREM', 'label' => 'Entrée — Après-midi'];
                }
            }

            // ── ON REFERME CE QUI EST OUVERT AVANT DE PROPOSER UNE ENTRÉE ──
            //
            // Défaut relevé le 28/09/2026 par Christophe DUCROS, en testant la
            // pointeuse à 22:28 sur un salarié SANS PLANNING. La séquence
            // ci-dessous est POSITIONNELLE : elle demande « quelle case n'est
            // pas cochée ? » et non « quelle session est ouverte ? ». Après une
            // entrée d'après-midi posée sans entrée du matin — ce que produit
            // la règle d'arrivée tardive juste au-dessus —, la case du matin
            // restait vide, et le module proposait une SECONDE ENTRÉE :
            //     22:28 Entrée — Après-midi
            //     22:31 Entrée — Matin        ← deux entrées de suite
            //     22:55 Sortie — Matin
            // L'entrée de 22:28 ne pouvait plus être refermée par la pointeuse,
            // et le contrôle du soir, passé à 20:00, ne la voyait pas non plus.
            //
            // DEUX ENTRÉES DE SUITE NE SONT JAMAIS LÉGITIMES. La règle ne coûte
            // rien au cas normal — matin ouvert, on propose la sortie du matin,
            // ce que la séquence faisait déjà — et rend la journée refermable
            // quel que soit l'ordre dans lequel elle a commencé.
            //
            // Une sortie manquante compte comme une sortie : la section n'est
            // plus ouverte. Le cas « la seule sortie est une anomalie, et
            // l'employé est là » reste traité plus bas, inchangé.
            $ouvertes = [];
            foreach ($entrees as $sec_in) {
                if (!in_array('OUT_' . $sec_in, $done, true)) {
                    $ouvertes[] = $sec_in;
                }
            }
            if (!empty($ouvertes)) {
                // La dernière entrée badgée : c'est celle-là que l'employé
                // vient refermer, pas une session plus ancienne.
                $sec_ouverte = end($ouvertes);
                $lib_out     = ['MATIN' => 'Sortie — Matin', 'APREM' => 'Sortie — Après-midi'];

                return [
                    'type'    => 'OUT',
                    'section' => $sec_ouverte,
                    'label'   => $lib_out[$sec_ouverte] ?? 'Sortie',
                ];
            }

            // Séquence normale : IN_MATIN → OUT_MATIN → IN_APREM → OUT_APREM
            if (!in_array('IN_MATIN', $done)) {
                return ['type' => 'IN',  'section' => 'MATIN', 'label' => 'Entrée — Matin'];
            }
            // B-01 — L'ORDRE SEUL DÉCIDE. RETIRÉ LE 09/09/2026.
            //
            // Ici se trouvait un saut : si la sortie du matin manquait et que
            // l'heure avait dépassé le début du second créneau, le module
            // ÉCRIVAIT une sortie manquante et proposait une entrée
            // d'après-midi.
            //
            // Il protégeait une vraie chose — l'oubli de midi, qui sans lui
            // fait payer la pause. Mais il tranchait sur l'horloge, et
            // l'horloge est ambiguë : un départ tardif et un retour de pause
            // se présentent dans la même fenêtre. Le 08/09/2026, Léo PAGE a
            // badgé sa sortie de midi à 13:24, vingt-quatre minutes après sa
            // bascule ; le module l'a prise pour une arrivée, tout son
            // après-midi s'est inversé, et sa journée valait 48 minutes. Pire,
            // les quatre clés étant alors posées, la pointeuse lui répondait
            // « journée terminée » : il ne pouvait plus badger son départ.
            //
            // Le même jour, Guillaume BRETIN est parti à 14:01, une minute
            // après sa bascule, d'un poste du matin : même méprise. Ce sont les
            // DEUX SEULES fois où le saut a joué en septembre, et deux fois il
            // a pris un départ pour un retour. Aucune donnée de production ne
            // montre un oubli de midi qu'il aurait protégé (mesures du
            // 10/09/2026).
            //
            // CE QUE LE SAUT RENDAIT VISIBLE N'EST PAS PERDU : une session qui
            // enjambe la pause est désormais CONSTATÉE (voir session_cheval
            // dans getJourneeCalcul) au lieu d'être corrigée d'office. On
            // n'écrit pas d'événement, on constate.
            if (!in_array('OUT_MATIN', $done)) {
                return ['type' => 'OUT', 'section' => 'MATIN', 'label' => 'Sortie — Matin'];
            }
            if (!in_array('IN_APREM', $done)) {
                return ['type' => 'IN',  'section' => 'APREM', 'label' => 'Entrée — Après-midi'];
            }
            if (!in_array('OUT_APREM', $done)) {
                return ['type' => 'OUT', 'section' => 'APREM', 'label' => 'Sortie — Après-midi'];
            }
            // Même principe que pour la journée continue, sur la dernière
            // section : une sortie d'après-midi seulement constatée ne ferme
            // pas la journée à quelqu'un qui se présente pour la clore.
            if (in_array('OUT_APREM', $fantomes)) {
                return ['type' => 'OUT', 'section' => 'APREM', 'label' => 'Sortie — Après-midi'];
            }

            // Journée complète
            return ['type' => 'DONE', 'section' => 'APREM', 'label' => 'Journée terminée'];
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // SUPPRESSION LOGIQUE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Supprime un pointage — logiquement, jamais physiquement.
     *
     * La ligne reste en base avec l'auteur, la date et le motif de la
     * suppression, et continue d'apparaître barrée dans la liste. Un pointage
     * est une donnée à valeur probante : ce qui a été enregistré doit rester
     * consultable, y compris lorsqu'on décide qu'il ne compte pas.
     *
     * Toutes les lectures du moteur (séquence de badgeage, calcul des heures,
     * contrôle des sorties manquantes) ignorent les pointages supprimés.
     *
     * @param  int    $id_event ID du pointage
     * @param  string $motif    Motif, obligatoire
     * @param  int    $user_id  Auteur de la suppression
     * @return int              1 si OK, -1 sinon ($this->error renseigné)
     */
    public function supprimer($id_event, $motif, $user_id)
    {
        global $conf;

        $motif = trim((string) $motif);
        if ($motif === '') {
            $this->error = 'Le motif de suppression est obligatoire.';
            return -1;
        }
        if ((int) $id_event <= 0) {
            $this->error = 'Pointage introuvable.';
            return -1;
        }

        $res = $this->db->query("SELECT deleted FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE rowid = " . (int) $id_event
            . " AND entity = " . (int) $conf->entity . " LIMIT 1");
        if (!$res || $this->db->num_rows($res) === 0) {
            $this->error = 'Pointage introuvable.';
            return -1;
        }
        $obj = $this->db->fetch_object($res);
        $this->db->free($res);

        if ((int) $obj->deleted === 1) {
            $this->error = 'Ce pointage est déjà supprimé.';
            return -1;
        }

        $sql = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_events"
            . " SET deleted = 1,"
            . " deleted_dt = '" . $this->db->idate(dol_now()) . "',"
            . " fk_deleted_by = " . (int) $user_id . ","
            . " deletion_note = '" . $this->db->escape(dol_trunc($motif, 500, 'right', 'UTF-8', 1)) . "'"
            . " WHERE rowid = " . (int) $id_event
            . " AND entity = " . (int) $conf->entity;

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }

        return 1;
    }

    /**
     * Annule la suppression d'un pointage.
     *
     * Sur un mois ouvert, les traces de la suppression sont effacées : c'est
     * l'annulation d'une erreur, pas un événement à conserver.
     *
     * SUR UN MOIS CLOS, C'EST L'INVERSE — et $note porte alors l'histoire.
     *
     * Cette méthode remettait deleted_dt, fk_deleted_by ET deletion_note à
     * NULL sans condition : après restauration il ne restait RIEN, ni
     * l'auteur, ni la date, ni la raison, ni le souvenir de la suppression.
     * C'était le geste le moins tracé du module, alors que c'est le seul qui
     * AJOUTE des heures à un mois déjà arrêté, et le seul qui ne demandait
     * aucun motif.
     *
     * Quand une note est fournie — obligatoire en dérogation sur un mois
     * clos, voir list.php — elle est écrite dans deletion_note, qui devient
     * l'histoire de la ligne plutôt que le seul motif de sa suppression. La
     * liste l'affiche dès qu'elle n'est pas vide, que la ligne soit
     * supprimée ou non.
     *
     * @param  int         $id_event ID du pointage
     * @param  int         $user_id  Auteur de la restauration
     * @param  string|null $note     Histoire à conserver, ou null pour effacer
     * @return int                   1 si OK, -1 sinon ($this->error renseigné)
     */
    public function restaurer($id_event, $user_id = 0, $note = null)
    {
        global $conf;

        if ((int) $id_event <= 0) {
            $this->error = 'Pointage introuvable.';
            return -1;
        }

        $sql = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_events"
            . " SET deleted = 0, deleted_dt = NULL, fk_deleted_by = NULL,"
            . " deletion_note = " . ($note === null || $note === ''
                ? "NULL"
                : "'" . $this->db->escape(dol_trunc($note, 500, 'right', 'UTF-8', 1)) . "'")
            . " WHERE rowid = " . (int) $id_event
            . " AND entity = " . (int) $conf->entity
            . " AND deleted = 1";

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return -1;
        }

        return 1;
    }

    // ─────────────────────────────────────────────────────────────────
    // CONGÉS ET ABSENCES JUSTIFIÉES
    // ─────────────────────────────────────────────────────────────────

    /**
     * Type de congé couvrant une date, ou null.
     *
     * Jusqu'ici seule la vue hebdomadaire consultait cette table : le
     * récapitulatif mensuel et le tableau de bord voyaient une journée
     * planifiée sans pointage et concluaient à une absence injustifiée. Une
     * semaine de congés payés apparaissait donc en six absences sur le document
     * que le salarié signe.
     *
     * Les congés d'un employé se comptent en dizaines de lignes au plus : on
     * les charge tous d'un coup, une seule fois, plutôt qu'une requête par jour
     * de calendrier.
     *
     * @param  int    $fk_user ID utilisateur
     * @param  string $date    Date 'Y-m-d'
     * @return string|null     'CP', 'RTT', 'MALADIE'… ou null
     */
    public function getCongeJour($fk_user, $date)
    {
        global $conf;

        $cle = (int) $fk_user;
        if (!isset($this->cache_conges[$cle])) {
            $this->cache_conges[$cle] = [];

            $sql = "SELECT date_debut, date_fin, type_conge"
                . " FROM " . MAIN_DB_PREFIX . "dolipointage_conges"
                . " WHERE fk_user = " . $cle
                . " AND entity = " . (int) $conf->entity
                . " AND statut = 'valide'"
                . " ORDER BY date_debut ASC";

            $res = $this->db->query($sql);
            if ($res) {
                while ($obj = $this->db->fetch_object($res)) {
                    $this->cache_conges[$cle][] = [
                        'debut' => substr((string) $obj->date_debut, 0, 10),
                        'fin'   => substr((string) $obj->date_fin, 0, 10),
                        'type'  => $obj->type_conge,
                    ];
                }
                $this->db->free($res);
            }
        }

        foreach ($this->cache_conges[$cle] as $c) {
            if ($date >= $c['debut'] && $date <= $c['fin']) {
                return $c['type'];
            }
        }

        return null;
    }

    // ─────────────────────────────────────────────────────────────────
    // CADENCE DE BADGEAGE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Combien de sessions l'employé doit-il pointer ce jour-là, et à quelle
     * heure bascule-t-on sur la seconde.
     *
     * Le nombre de badgeages n'est plus un réglage d'atelier appliqué à tout le
     * monde : il découle du planning de l'employé pour ce jour. Un salarié en
     * journée continue pointe deux fois, son collègue en deux services quatre
     * fois, sur la même instance et le même jour.
     *
     * Trois cas, dans cet ordre :
     *   - jour planifié      → la forme du jour fait foi (1 ou 2 créneaux) ;
     *   - jour non planifié  → forme habituelle de sa semaine (voir
     *                          getCadenceHabituelle) : un samedi de rattrapage
     *                          se pointe comme les autres jours de l'intéressé ;
     *   - aucun planning     → réglage global DOLIPOINTAGE_MODE_JOURNEE, qui
     *                          reste le défaut des employés non encore saisis.
     *
     * @param  int    $fk_user ID utilisateur
     * @param  string $date    Date 'Y-m-d'
     * @return array           ['sections' => 1|2, 'bascule' => 'HH:MM'|null,
     *                          'source' => 'planning'|'habitude'|'global']
     */
    public function getCadenceJour($fk_user, $date)
    {
        $planning = $this->getPlanningJour($fk_user, $date);

        // Aucun planning saisi pour cet employé : comportement d'origine, à
        // l'identique. C'est ce qui garantit que les employés non encore
        // paramétrés ne changent pas de comportement du jour au lendemain.
        if ($planning['source'] !== 'planning') {
            $conf_emp = $this->getUserConfig($fk_user);

            return [
                'sections' => max(1, min(2, getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1))),
                'bascule'  => $this->heureReprise($conf_emp),
                'source'   => 'global',
            ];
        }

        // Jour planifié : un créneau = journée continue, deux = deux services.
        if (!empty($planning['creneaux'])) {
            $nb = min(2, count($planning['creneaux']));

            return [
                'sections' => $nb,
                'bascule'  => ($nb === 2) ? $planning['creneaux'][1]['debut'] : null,
                'source'   => 'planning',
            ];
        }

        // Jour de repos, mais l'employé badge quand même. La forme habituelle
        // de sa semaine se lit dans LA VERSION de ce jour-là, pas dans la
        // dernière saisie — sinon un employé passé de deux services à un seul
        // verrait ses badgeages d'un dimanche de mai jugés sur ses horaires
        // d'aujourd'hui.
        return $this->getCadenceHabituelle(
            $fk_user,
            $planning['scenario'],
            $this->versionApplicable($fk_user, $date)
        );
    }

    /**
     * Heure de reprise de l'après-midi issue de la configuration individuelle.
     *
     * Colonne OBSOLÈTE et nullable : sans ce garde-fou, une valeur NULL
     * donnerait une bascule à minuit, et tout badge de la journée serait pris
     * pour une entrée d'après-midi.
     *
     * @param  array  $conf_emp Retour de getUserConfig()
     * @return string           'HH:MM'
     */
    private function heureReprise($conf_emp)
    {
        $h = substr((string) ($conf_emp['heure_entree_aprem'] ?? ''), 0, 5);

        return ($h === '') ? '13:30' : $h;
    }

    /**
     * Forme habituelle de la semaine d'un employé, pour un jour que son
     * planning ne prévoit pas.
     *
     * En cas d'égalité entre journées continues et journées en deux services,
     * on retient DEUX sections : ce choix n'est jamais bloquant. L'inverse le
     * serait — un employé habitué à deux services verrait son troisième badge
     * refusé d'un « journée terminée ». Retenir deux sections pour quelqu'un
     * qui n'en pointe qu'une ne coûte qu'un libellé « Matin » sur son écran ;
     * ses heures, elles, restent justes, getJourneeCalcul() sommant les
     * sessions réellement enregistrées quelle que soit leur section.
     *
     * @param  int         $fk_user  ID utilisateur
     * @param  string      $scenario Scénario applicable ('NORMAL' | 'DEGRADE')
     * @param  string|null $version  Version d'horaires du jour concerné
     * @return array                 Même structure que getCadenceJour()
     */
    private function getCadenceHabituelle($fk_user, $scenario, $version = null)
    {
        $sem    = $this->getPlanningSemaine($fk_user, $scenario, $version);
        $freq   = [1 => 0, 2 => 0];
        $debuts = [];

        foreach ($sem as $creneaux) {
            if (empty($creneaux)) {
                continue;
            }
            $nb = min(2, count($creneaux));
            $freq[$nb]++;
            if ($nb === 2) {
                $h = $creneaux[1]['debut'];
                $debuts[$h] = isset($debuts[$h]) ? $debuts[$h] + 1 : 1;
            }
        }

        $sections = ($freq[2] > 0 && $freq[2] >= $freq[1]) ? 2 : 1;
        $bascule  = null;

        if ($sections === 2) {
            if (!empty($debuts)) {
                arsort($debuts);          // heure de reprise la plus fréquente
                $bascule = key($debuts);
            } else {
                $bascule = $this->heureReprise($this->getUserConfig($fk_user));
            }
        }

        return ['sections' => $sections, 'bascule' => $bascule, 'source' => 'habitude'];
    }

    // ─────────────────────────────────────────────────────────────────
    // VÉRIFICATION DU RETARD
    // ─────────────────────────────────────────────────────────────────

    /**
     * Heure à laquelle l'employé était attendu ce jour-là, pour cette section.
     *
     * Le planning fait seul foi. L'ancienne configuration individuelle
     * (heure_entree_matin / _aprem) ne détermine plus aucun retard.
     *
     * Retourne null dans les deux cas où rien n'était attendu : le jour n'est
     * pas planifié — un samedi de rattrapage ne déclenche donc aucune alerte,
     * quelle que soit l'heure d'arrivée — ou l'employé n'a pas de planning du
     * tout, auquel cas on ignore simplement à quelle heure il devait venir.
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $section  'UNIQUE', 'MATIN' ou 'APREM'
     * @param  string $date     Date 'Y-m-d'
     * @param  array  $conf_emp Retour de getUserConfig()
     * @return string|null      'HH:MM', ou null si rien n'était attendu
     */
    private function heureAttendue($fk_user, $section, $date, $conf_emp)
    {
        $planning = $this->getPlanningJour($fk_user, $date);

        if ($planning['source'] === 'planning') {
            if (empty($planning['creneaux'])) {
                return null;
            }
            // L'après-midi vise le second créneau quand il existe ; toute autre
            // section vise le premier. Une section APREM sur une journée à un
            // seul créneau retombe ainsi sur ce créneau plutôt que sur 13h30.
            $index = ($section === 'APREM' && isset($planning['creneaux'][1])) ? 1 : 0;

            return $planning['creneaux'][$index]['debut'];
        }

        // ── Aucun planning saisi pour cet employé ────────────────────────
        //
        // On ignore à quelle heure il est attendu, donc on ne juge pas.
        //
        // Cette branche retournait auparavant heure_entree_matin, c'est-à-dire
        // 08:00 par défaut, SANS jamais consulter $planning['planifie'] : tout
        // badgeage produisait un retard, y compris le samedi et le dimanche.
        // Relevé le 24/08/2026 en production — une entrée du dimanche 23/08 à
        // 17:28 portait « 9h 28min de retard », et neuf employés sur dix
        // n'avaient aucun planning.
        //
        // Le drapeau RETARD est écrit en base et alimente un document de paie :
        // il ne doit pas reposer sur un horaire que personne n'a convenu.
        // C'est la règle déjà retenue pour la justification des heures
        // supplémentaires, désactivée sur le repli pour la même raison.
        //
        // Conséquence assumée : les champs « Heure arrivée » de l'écran
        // Paramètres employés ne déterminent plus aucun retard. Le bandeau de
        // cet écran le dit.
        return null;
    }

    /**
     * Écart entre l'heure d'une ENTRÉE et l'heure attendue au planning.
     *
     * Sert à l'affichage : le calcul des heures, lui, part de l'heure réelle du
     * badge. Un salarié qui arrive vingt minutes en avance voit ces vingt
     * minutes comptées comme travaillées — l'écart les rend visibles, il ne les
     * retire pas.
     *
     * @param  int    $fk_user      ID utilisateur
     * @param  string $section      'UNIQUE', 'MATIN' ou 'APREM'
     * @param  int    $ts_pointage  Timestamp du pointage
     * @return int|null             Minutes : négatif = en avance, positif = en
     *                              retard, 0 = à l'heure. null si rien n'était
     *                              attendu (jour non planifié, ou pas d'heure).
     */
    public function ecartEntree($fk_user, $section, $ts_pointage)
    {
        if (empty($ts_pointage)) {
            return null;
        }

        $date    = dol_print_date($ts_pointage, '%Y-%m-%d');
        $attendu = $this->heureAttendue($fk_user, $section, $date, $this->getUserConfig($fk_user));
        if ($attendu === null) {
            return null;
        }

        $ts_attendu = strtotime($date . ' ' . $attendu);
        if (!$ts_attendu) {
            return null;
        }

        return (int) round(($ts_pointage - $ts_attendu) / 60);
    }

    /**
     * Heure à laquelle la journée devait finir, pour cette section.
     *
     * Miroir de heureAttendue(), à deux différences près.
     *
     * LA SECTION MATIN vise la fin de SON créneau : une sortie de la pause
     * déjeuner se compare à midi, pas au soir.
     *
     * TOUTE AUTRE SECTION vise le DERNIER créneau du jour. Une sortie
     * s'apprécie à l'heure où la journée devait finir — et sur une journée à
     * deux créneaux badgée en UNIQUE, comparer au premier créneau ferait
     * apparaître trois heures de dépassement à qui est simplement resté
     * l'après-midi.
     *
     * Même règle qu'à l'entrée en l'absence de planning : on rend null. On ne
     * juge pas une sortie contre un horaire que personne n'a convenu (SEC-20).
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $section  'UNIQUE', 'MATIN' ou 'APREM'
     * @param  string $date     Date 'Y-m-d'
     * @return string|null      'HH:MM', ou null si rien n'était prévu
     */
    private function heureFinAttendue($fk_user, $section, $date)
    {
        $planning = $this->getPlanningJour($fk_user, $date);

        if ($planning['source'] !== 'planning' || empty($planning['creneaux'])) {
            return null;
        }

        $index = ($section === 'MATIN' && isset($planning['creneaux'][1]))
            ? 0
            : count($planning['creneaux']) - 1;

        return isset($planning['creneaux'][$index]['fin'])
            ? $planning['creneaux'][$index]['fin']
            : null;
    }

    /**
     * Écart entre l'heure d'une SORTIE et la fin prévue au planning.
     *
     * Demande de CM Services du 01/09/2026 : la colonne Écart de la liste des
     * pointages ne montrait rien sur les sorties.
     *
     * CE N'EST PAS LE DÉPASSEMENT DU RÉCAPITULATIF, et les deux chiffres
     * peuvent diverger complètement. Le récapitulatif compare le travaillé au
     * théorique SUR LA JOURNÉE ; celui-ci compare une heure de sortie à une
     * heure de fin. Qui arrive vingt minutes en retard et repart vingt minutes
     * après la fin a un écart de journée nul et une sortie à +20.
     *
     * Le signe se lit à l'envers de l'entrée : positif = parti APRÈS la fin,
     * c'est-à-dire resté plus longtemps. C'est pourquoi l'affichage n'emploie
     * ni « retard » ni rouge — voir dolipointage_ecart_sortie_label().
     *
     * @param  int    $fk_user      ID utilisateur
     * @param  string $section      'UNIQUE', 'MATIN' ou 'APREM'
     * @param  int    $ts_pointage  Timestamp du pointage
     * @return int|null             Minutes : négatif = parti avant la fin,
     *                              positif = après, 0 = à l'heure. null si
     *                              rien n'était prévu.
     */
    public function ecartSortie($fk_user, $section, $ts_pointage)
    {
        if (empty($ts_pointage)) {
            return null;
        }

        $date = dol_print_date($ts_pointage, '%Y-%m-%d');
        $fin  = $this->heureFinAttendue($fk_user, $section, $date);
        if ($fin === null) {
            return null;
        }

        $ts_fin = strtotime($date . ' ' . $fin);
        if (!$ts_fin) {
            return null;
        }

        return (int) round(($ts_pointage - $ts_fin) / 60);
    }

    /**
     * Vérifie si un pointage ENTRÉE est en retard et envoie une alerte si besoin.
     * Compare l'heure réelle au créneau du planning de l'employé pour ce jour.
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $section  'UNIQUE', 'MATIN' ou 'APREM'
     * @param  int    $now      Timestamp du pointage
     * @return bool             true si retard détecté
     */
    public function checkRetard($fk_user, $section, $now)
    {
        global $conf;

        // Récupération des paramètres individuels de l'employé
        $userConf = $this->getUserConfig($fk_user);

        // Si alertes désactivées pour cet employé → on sort
        if (empty($userConf['alerte_retard'])) {
            return false;
        }

        // Heure attendue ce jour-là, lue sur le planning de l'employé.
        // Auparavant cette comparaison se faisait contre heure_entree_matin,
        // c'est-à-dire 08:00 par défaut : un salarié attendu à 12:00 était
        // déclaré en retard de trois heures en arrivant à 11:14, en avance.
        $today   = dol_print_date($now, '%Y-%m-%d');
        $attendu = $this->heureAttendue($fk_user, $section, $today, $userConf);

        if ($attendu === null) {
            return false;
        }

        // Le seuil reste celui de la configuration individuelle : c'est la
        // valeur que l'écran « Paramètres employés » écrit réellement
        // (seuil_retard_matin / seuil_retard_aprem). La colonne seuil_retard,
        // prévue pour les remplacer, n'est alimentée par aucun écran à ce jour.
        $seuil_minutes = ($section === 'APREM')
            ? (int) ($userConf['seuil_retard_aprem'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10))
            : (int) ($userConf['seuil_retard_matin'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10));

        $ts_theorique = strtotime($today . ' ' . $attendu);
        $ts_limite    = $ts_theorique + ($seuil_minutes * 60);

        if ($now > $ts_limite) {
            // Calcul du retard en minutes
            $retard_minutes = (int) round(($now - $ts_theorique) / 60);

            // Marque l'événement comme anomalie de type RETARD
            $this->db->query(
                "UPDATE " . MAIN_DB_PREFIX . "dolipointage_events"
                . " SET is_anomaly = 1, anomaly_type = 'RETARD'"
                . " WHERE rowid = " . (int) $this->id
            );

            // Envoi de l'alerte au chef d'atelier
            $this->sendRetardAlert($fk_user, $section, $retard_minutes, $now);

            return true;
        }

        return false;
    }

    // ─────────────────────────────────────────────────────────────────
    // CALCUL DES HEURES TRAVAILLÉES
    // ─────────────────────────────────────────────────────────────────

    /**
     * Durée travaillée d'une journée, en minutes.
     *
     * Conservée pour compatibilité. Le calcul réel vit désormais dans
     * getJourneeCalcul(), qui somme les sessions RÉELLEMENT enregistrées au
     * lieu de filtrer sur DOLIPOINTAGE_MODE_JOURNEE : une journée pointée en
     * section UNIQUE n'est plus invisible sur une instance en mode 2.
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $date     Date au format 'Y-m-d'
     * @return array            ['total_minutes'=>int, 'sections'=>array, 'complet'=>bool]
     */
    public function calcDureeJournee($fk_user, $date)
    {
        $calc = $this->getJourneeCalcul($fk_user, $date);

        return [
            'total_minutes' => $calc['travaille'],
            'sections'      => $calc['sections'],
            'complet'       => $calc['complet'],
        ];
    }

    /**
     * Date du PREMIER ÉVÉNEMENT jamais enregistré sur cette entité.
     *
     * Avant elle, le module ne mesurait rien : lui faire calculer un théorique
     * et compter des absences revient à réclamer des heures pour une période
     * où personne ne pouvait badger. Trois mois antérieurs à la mise en
     * service affichaient ainsi 2 096 heures de déficit et 264 jours
     * d'absence — sur un document que le salarié atteint en deux clics depuis
     * son propre espace.
     *
     * La date est TIRÉE DES DONNÉES, pas d'un réglage : rien à saisir, rien à
     * maintenir, et la règle reste vraie si l'historique est rejoué un jour.
     *
     * Les lignes supprimées comptent : le module était en service quand elles
     * ont été créées. Les lignes sans horodatage (sortie manquante) sont
     * ignorées — elles n'existent qu'après un vrai badgeage.
     *
     * D-06 — LA BORNE EST CELLE DU SALARIÉ, PAS CELLE DE L'ENTITÉ.
     *
     * La première version prenait le MIN sur toute l'entité. Tant que tout le
     * monde a commencé le même jour c'est sans effet ; dès qu'un salarié arrive
     * après, ses mois d'avant l'embauche réclament des heures qu'il n'avait
     * aucun moyen de faire. Même défaut, autre borne.
     *
     * ET LE REPLI SUR L'ENTITÉ N'EST PAS UNE COMMODITÉ, C'EST LA RÈGLE.
     * Un salarié qui n'a JAMAIS badgé n'a pas de borne à lui. Lui en inventer
     * une — « aucun événement, donc rien n'est suivi » — effacerait toutes ses
     * absences depuis la mise en service. Or celui-là est précisément celui
     * dont l'absence est la question. Il garde donc la borne de l'entité, et
     * son mois se lit comme aujourd'hui.
     *
     * LIMITE CONNUE : le module n'a pas de date d'embauche. Un salarié arrivé
     * après la mise en service et qui n'a jamais badgé affichera toujours des
     * absences depuis la borne de l'entité. `llx_user.datestartvalidity`
     * serait la bonne source le jour où elle est renseignée ; elle ne l'est
     * pas ici, et deviner à sa place serait pire que de ne rien faire.
     *
     * @param  int $fk_user Employé, ou 0 pour la borne de l'entité
     * @return string|false 'Y-m-d' du premier événement, false s'il n'y en a aucun
     */
    private function premierEvenement($fk_user = 0)
    {
        global $conf;

        $fk_user = (int) $fk_user;

        if ($fk_user > 0) {
            if (!isset($this->cache_premier_evt_user[$fk_user])) {
                $this->cache_premier_evt_user[$fk_user] = $this->minPointage($fk_user);
            }
            // Jamais badgé : la borne de l'entité, et non « rien n'est suivi ».
            return ($this->cache_premier_evt_user[$fk_user] !== false)
                ? $this->cache_premier_evt_user[$fk_user]
                : $this->premierEvenement(0);
        }

        if ($this->cache_premier_evt === null) {
            $this->cache_premier_evt = $this->minPointage(0);
        }

        return $this->cache_premier_evt;
    }

    /**
     * MIN(pointage_dt) sur l'entité, ou sur un employé.
     *
     * @param  int $fk_user Employé, ou 0 pour toute l'entité
     * @return string|false 'Y-m-d', ou false si aucune ligne
     */
    private function minPointage($fk_user)
    {
        global $conf;

        $sql = "SELECT MIN(pointage_dt) AS premier FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE entity = " . (int) $conf->entity
            . " AND pointage_dt IS NOT NULL"
            . ((int) $fk_user > 0 ? " AND fk_user = " . (int) $fk_user : "");

        $res = $this->db->query($sql);
        if (!$res) {
            return false;
        }
        $obj = $this->db->fetch_object($res);
        $this->db->free($res);

        return empty($obj->premier) ? false : substr($obj->premier, 0, 10);
    }

    /**
     * Applique la déduction de pause déjeuner si configurée et si la durée dépasse le seuil.
     *
     * @param  int $minutes Durée brute en minutes
     * @return int          Durée nette en minutes
     */
    private function applyPauseDeduction($minutes)
    {
        $pause_active = getDolGlobalInt('DOLIPOINTAGE_PAUSE_ACTIVE', 0);
        if (!$pause_active) {
            return $minutes;
        }
        $seuil = getDolGlobalInt('DOLIPOINTAGE_PAUSE_SEUIL', 360);  // 6h par défaut
        $duree = getDolGlobalInt('DOLIPOINTAGE_PAUSE_DUREE', 45);   // 45 min par défaut
        if ($minutes > $seuil) {
            $minutes -= $duree;
        }
        return max(0, $minutes);
    }

    // ─────────────────────────────────────────────────────────────────
    // LECTURE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Charge un événement depuis la base de données.
     *
     * @param  int $id  rowid de l'événement
     * @return int      1 si OK, -1 si non trouvé
     */
    public function fetch($id)
    {
        global $conf;

        $sql = "SELECT rowid, entity, fk_user, pointage_dt, type_pointage, section,"
            . " ip_address, user_agent, is_anomaly, anomaly_type,"
            . " corrected, fk_corrected_by, correction_note, correction_dt,"
            . " deleted, deleted_dt, fk_deleted_by, deletion_note, date_creation"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE rowid = " . (int) $id
            . " AND entity = " . (int) $conf->entity;

        $res = $this->db->query($sql);
        if (!$res) {
            $this->error = $this->db->lasterror();
            return -1;
        }
        if ($this->db->num_rows($res) === 0) {
            $this->db->free($res);
            return -1;
        }

        $obj = $this->db->fetch_object($res);
        $this->db->free($res);

        $this->id              = (int) $obj->rowid;
        $this->entity          = (int) $obj->entity;
        $this->fk_user         = (int) $obj->fk_user;
        $this->pointage_dt     = $obj->pointage_dt;
        $this->type_pointage   = $obj->type_pointage;
        $this->section         = $obj->section;
        $this->ip_address      = $obj->ip_address;
        $this->user_agent      = $obj->user_agent;
        $this->is_anomaly      = (int) $obj->is_anomaly;
        $this->anomaly_type    = $obj->anomaly_type;
        $this->corrected       = (int) $obj->corrected;
        $this->fk_corrected_by = (int) $obj->fk_corrected_by;
        $this->correction_note = $obj->correction_note;
        $this->correction_dt   = $obj->correction_dt;
        $this->deleted         = (int) $obj->deleted;
        $this->deleted_dt      = $obj->deleted_dt;
        $this->fk_deleted_by   = (int) $obj->fk_deleted_by;
        $this->deletion_note   = $obj->deletion_note;
        $this->date_creation   = $obj->date_creation;

        return 1;
    }

    // ─────────────────────────────────────────────────────────────────
    // CORRECTION MANUELLE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Corrige manuellement un pointage (ne supprime pas, marque comme corrigé).
     * Le motif est obligatoire. L'event original est conservé pour traçabilité.
     *
     * @param  int    $id_event     ID de l'événement à corriger
     * @param  string $nouveau_type 'IN' ou 'OUT'
     * @param  string $nouvelle_dt  Nouvelle date/heure ('Y-m-d H:i:s')
     * @param  string $motif        Motif de correction (obligatoire)
     * @param  int    $user_id      ID du correcteur
     * @return int                  Nouvel ID créé si OK, -1 si erreur
     */
    public function corriger($id_event, $nouveau_type, $nouvelle_dt, $motif, $user_id, $nouvelle_section = null)
    {
        global $conf;

        if (empty($motif)) {
            $this->error = 'Le motif de correction est obligatoire.';
            return -1;
        }

        // Chargement de l'événement original
        if ($this->fetch($id_event) < 0) {
            return -1;
        }

        // Un pointage supprimé n'est plus corrigeable : il faut d'abord le
        // restaurer. Sans ce garde-fou, la correction créerait un nouvel
        // événement bien vivant à partir d'une ligne que l'écran affiche
        // comme effacée.
        if (!empty($this->deleted)) {
            $this->error = 'Ce pointage est supprimé. Restaurez-le avant de le corriger.';
            return -1;
        }

        // D-11 — LA SECTION EST CORRIGEABLE, ET ELLE DOIT L'ÊTRE.
        //
        // Elle était recopiée de la ligne d'origine, sans moyen d'y toucher.
        // Or l'appariement des sessions se fait PAR SECTION : une entrée ne
        // trouve sa sortie que dans la sienne. Corriger une inversion
        // entrée/sortie laissait donc les sections en travers des heures, et
        // la journée tombait à zéro sans un mot.
        //
        // Relevé le 07/09/2026 sur une correction réelle : quatre pointages
        // justes, 5h 05min disparues, et deux UPDATE SQL pour réparer parce
        // qu'aucun écran ne le permettait.
        //
        // NULL veut dire « ne pas y toucher » : les appels existants gardent
        // exactement leur comportement.
        $section_finale = $this->section;
        if ($nouvelle_section !== null) {
            if (!in_array($nouvelle_section, ['UNIQUE', 'MATIN', 'APREM'], true)) {
                $this->error = 'Section invalide.';
                return -1;
            }
            $section_finale = $nouvelle_section;
        }

        $this->db->begin();

        // 1. Marque l'événement original comme corrigé (traçabilité conservée)
        $sql_mark = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_events"
            . " SET corrected = 1,"
            . " fk_corrected_by = " . (int) $user_id . ","
            . " correction_note = '" . $this->db->escape($motif) . "',"
            . " correction_dt = '" . $this->db->idate(dol_now()) . "'"
            . " WHERE rowid = " . (int) $id_event;

        if (!$this->db->query($sql_mark)) {
            $this->db->rollback();
            $this->error = $this->db->lasterror();
            return -1;
        }

        // 2. Crée un nouvel événement avec les valeurs corrigées
        $sql_new = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_events"
            . " (entity, fk_user, pointage_dt, type_pointage, section,"
            . "  ip_address, is_anomaly, corrected, fk_corrected_by, correction_note, date_creation)"
            . " VALUES ("
            . (int) $conf->entity . ","
            . (int) $this->fk_user . ","
            . "'" . $this->db->escape($nouvelle_dt) . "',"
            . "'" . $this->db->escape($nouveau_type) . "',"
            . "'" . $this->db->escape($section_finale) . "',"
            . "'correction_manuelle',"
            . "0,"       // pas d'anomalie sur la correction
            . "0,"       // corrected=0 car c'est le bon event
            . (int) $user_id . ","
            . "'" . $this->db->escape('Correction de l\'événement #' . $id_event . ' — ' . $motif) . "',"
            . "'" . $this->db->idate(dol_now()) . "'"
            . ")";

        if (!$this->db->query($sql_new)) {
            $this->db->rollback();
            $this->error = $this->db->lasterror();
            return -1;
        }

        $new_id = $this->db->last_insert_id(MAIN_DB_PREFIX . 'dolipointage_events');
        $this->db->commit();

        // Vérification du retard sur le nouvel événement corrigé
        // On sauvegarde l'ID courant, on pointe sur le nouvel event, on vérifie, on restaure
        //
        // SUR LA SECTION CORRIGÉE, et non sur celle d'origine. Depuis D-11, une
        // correction peut changer la section ; le contrôle jugeait pourtant
        // l'entrée contre le créneau de l'ANCIENNE section — une entrée
        // d'après-midi corrigée depuis le matin était mesurée contre 08:30.
        // Relevé à l'audit B-17 du 21/09/2026.
        if ($nouveau_type === 'IN') {
            $ts_nouvelle = strtotime($nouvelle_dt);
            if ($ts_nouvelle) {
                $old_id   = $this->id;
                $this->id = $new_id;
                $this->checkRetard($this->fk_user, $section_finale, $ts_nouvelle);
                $this->id = $old_id;
            }
        }

        // UNE CORRECTION VERS UNE SORTIE LÈVE LA SORTIE MANQUANTE de sa section,
        // comme le fait un badge (create()). Sans elle, la journée réparée
        // gardait son anomalie : c'est ce qui laissait Guillaume BRETIN, le
        // 08/09, avec deux « sorties manquantes » après une correction juste
        // (B-08). La ligne corrigée elle-même, si c'était l'anomalie, est déjà
        // marquée « corrigée » ci-dessus.
        if ($nouveau_type === 'OUT') {
            $this->leverSortieManquante($this->fk_user, $section_finale, substr((string) $nouvelle_dt, 0, 10),
                'Sortie saisie par correction (événement #' . (int) $new_id . ')');
        }

        return $new_id;
    }

    /**
     * Ajoute un pointage à la main — B-17, décidé le 21/09/2026.
     *
     * LA SEULE FAÇON DE RENDRE LES HEURES D'UN JOUR SANS BADGE. Le 14/09/2026,
     * la pointeuse est restée muette : deux salariés n'avaient aucune ligne, et
     * l'écran ne savait que corriger, supprimer ou restaurer.
     *
     * C'EST UNE CORRECTION SANS LIGNE D'ORIGINE, et elle en garde tout : même
     * INSERT que corriger() — ip_address « correction_manuelle », auteur,
     * motif —, même contrôle de retard sur une entrée, même levée de la sortie
     * manquante sur une sortie.
     *
     * CE QU'ELLE NE FAIT PAS, et c'est voulu : passer par create(). create()
     * écrit l'heure du moment, impose le délai de 120 s et prend le type que la
     * séquence attend. Un ajout porte une heure passée, choisie par le
     * responsable, et un type qu'il décide.
     *
     * Les règles d'écran — périmètre, doublon, mois clos, date future — vivent
     * dans list.php, comme celles de la correction (voir l'en-tête de list.php).
     *
     * @param  int    $fk_user  Salarié
     * @param  string $type     'IN' ou 'OUT'
     * @param  string $dt       'Y-m-d H:i:s'
     * @param  string $section  'UNIQUE', 'MATIN' ou 'APREM'
     * @param  string $motif    Motif obligatoire
     * @param  int    $user_id  Auteur
     * @return int              ID de la ligne créée, -1 si erreur
     */
    public function ajouter($fk_user, $type, $dt, $section, $motif, $user_id)
    {
        global $conf;

        $motif = trim((string) $motif);
        if ($motif === '') {
            $this->error = 'Le motif est obligatoire.';
            return -1;
        }
        if ((int) $fk_user <= 0) {
            $this->error = 'Salarié invalide.';
            return -1;
        }
        if (!in_array($type, ['IN', 'OUT'], true)) {
            $this->error = 'Type de pointage invalide.';
            return -1;
        }
        if (!in_array($section, ['UNIQUE', 'MATIN', 'APREM'], true)) {
            $this->error = 'Section invalide.';
            return -1;
        }
        $ts = strtotime((string) $dt);
        if (!$ts) {
            $this->error = 'Date invalide.';
            return -1;
        }

        $this->db->begin();

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_events"
            . " (entity, fk_user, pointage_dt, type_pointage, section,"
            . "  ip_address, is_anomaly, corrected, fk_corrected_by, correction_note, date_creation)"
            . " VALUES ("
            . (int) $conf->entity . ","
            . (int) $fk_user . ","
            . "'" . $this->db->escape($dt) . "',"
            . "'" . $this->db->escape($type) . "',"
            . "'" . $this->db->escape($section) . "',"
            . "'correction_manuelle',"
            . "0,"
            . "0,"
            . (int) $user_id . ","
            . "'" . $this->db->escape('Ajout manuel — ' . $motif) . "',"
            . "'" . $this->db->idate(dol_now()) . "'"
            . ")";

        if (!$this->db->query($sql)) {
            $this->db->rollback();
            $this->error = $this->db->lasterror();
            return -1;
        }

        $new_id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'dolipointage_events');
        $this->db->commit();

        $jour = substr((string) $dt, 0, 10);

        if ($type === 'OUT') {
            $this->leverSortieManquante($fk_user, $section, $jour,
                'Sortie ajoutée à la main (événement #' . $new_id . ')');
        }

        // Le retard se juge comme sur un badge ou une correction. Sans cela, une
        // arrivée reconstituée à 09:10 pour 08:30 ne serait jamais « Retard », et
        // l'ajout deviendrait une façon d'effacer un retard.
        if ($type === 'IN') {
            $old_id   = $this->id;
            $this->id = $new_id;
            $this->checkRetard($fk_user, $section, $ts);
            $this->id = $old_id;
        }

        return $new_id;
    }

    // ─────────────────────────────────────────────────────────────────
    // RÉCAPITULATIF MENSUEL
    // ─────────────────────────────────────────────────────────────────

    /**
     * Calcule le récapitulatif mensuel pour un employé.
     * Retourne un tableau indexé par jour avec les heures de chaque journée.
     *
     * @param  int $fk_user ID utilisateur
     * @param  int $month   Mois (1-12)
     * @param  int $year    Année
     * @return array        ['days'=>array, 'total_minutes'=>int, 'nb_retards'=>int, 'nb_absences'=>int]
     */
    public function getRecapMensuel($fk_user, $month, $year, $events_by_day = null)
    {
        $nb_jours  = (int) date('t', mktime(0, 0, 0, $month, 1, $year));
        $today_ymd = dol_print_date(dol_now(), '%Y-%m-%d');

        $days              = [];
        $total_minutes     = 0;
        $total_theorique   = 0;
        $nb_retards        = 0;
        $nb_absences       = 0;
        $nb_heures_sup     = 0;
        $nb_jours_planifies = 0;
        $nb_conges         = 0;
        $minutes_conges    = 0;
        // Jours fériés : QUATRE compteurs, parce que les heures chômées se
        // ventilent selon que l'atelier paie le jour ou non — un jour chômé
        // n'est pas forcément payé. Les heures travaillées un jour de
        // fermeture sont celles que le comptable aura à traiter.
        //
        // Les deux totaux historiques sont conservés dans le retour, comme
        // somme des deux lignes : tout ce qui les lisait déjà continue de
        // fonctionner, et le total ne dépend pas du réglage « payé ».
        $nb_feries_chomes_payes      = 0;
        $nb_feries_chomes_non_payes  = 0;
        $min_feries_chomees_payees     = 0;
        $min_feries_chomees_non_payees = 0;
        $minutes_feries_travaillees = 0;

        for ($d = 1; $d <= $nb_jours; $d++) {
            $date  = sprintf('%04d-%02d-%02d', $year, $month, $d);
            $dow   = (int) date('N', strtotime($date));
            $futur = ($date > $today_ymd);

            // Les événements sont fournis par l'appelant quand il les a déjà
            // chargés en une requête pour tout le mois — sinon on interroge.
            $evs = ($events_by_day === null)
                ? null
                : (isset($events_by_day[$date]) ? $events_by_day[$date] : []);

            $calc = $this->getJourneeCalcul($fk_user, $date, $evs);

            // Le week-end n'est plus une exception câblée : samedi et dimanche
            // se comportent comme les autres jours, planifiés ou non.
            // AVANT LA MISE EN SERVICE, LE MODULE NE MESURAIT RIEN.
            //
            // Sans cette borne, un mois antérieur au premier badgeage affiche
            // un théorique complet, autant de journées « Absent » et un solde
            // égal au mois entier — juin, juillet et août 2026 annonçaient
            // 2 096 heures de déficit et 264 jours d'absence pour quatre
            // salariés, sur un écran que chacun atteint en deux clics depuis
            // son propre espace.
            //
            // La borne est LUE DANS LES DONNÉES, pas réglée : la date du
            // premier événement jamais enregistré. Rien à saisir, rien à
            // maintenir.
            //
            // Elle ne traite QUE l'avant. Un mois sans badgeage POSTÉRIEUR à
            // la mise en service reste un vrai mois d'absences — c'est une
            // question à poser, pas un artefact à taire.
            $premier_evt   = $this->premierEvenement($fk_user);
            $avant_service = ($premier_evt === false) || ($date < $premier_evt);

            // UN CONGÉ VALIDÉ N'EST PAS UNE DÉDUCTION, C'EST UN FAIT SAISI.
            //
            // Léo PAGE était en formation la semaine précédant son premier
            // badgeage. Sans cette exception, ses quatre journées de formation
            // — déclarées, validées, connues du module — s'affichaient « Non
            // suivi » sur son propre espace. Le module effaçait de l'écran une
            // information qu'il détenait.
            //
            // La borne existe pour empêcher d'AFFIRMER une absence et un
            // théorique là où personne ne pouvait badger. Un congé n'est ni
            // l'un ni l'autre : il ne produit pas d'absence par construction,
            // et ses heures vont dans minutes_conges, jamais dans le théorique.
            // AUCUNE LIGNE DE PAIE NE BOUGE — vérifié avant d'écrire ceci.
            $hors_suivi = $avant_service && empty($calc['conge']);

            // ── L'ORDRE DES STATUTS, ET IL EST JURIDIQUE ─────────────────
            //
            //   maladie en cours        → MALADIE : le contrat est déjà
            //                             suspendu, les régimes ne se cumulent
            //                             pas (Cass. soc. 19/03/1986) ;
            //   aucune heure planifiée  → REPOS : un férié tombant un jour de
            //                             repos n'ouvre aucun droit ;
            //   journée de solidarité   → SOLIDARITE : jour travaillé, que le
            //                             dictionnaire ne connaît pas ;
            //   badges présents         → FERIE_TRAVAILLE : les heures comptent
            //                             UNE SEULE FOIS en réalisé, et une
            //                             seconde fois dans leur compteur — les
            //                             doubler fausserait les cumuls ;
            //   congés payés en cours   → FERIE_CHOME, et AUCUN jour de congé
            //                             décompté (Cass. soc. 13/02/1991) ;
            //   aucun badge             → FERIE_CHOME.
            //
            // Le badgeage passe avant les congés payés : ce qui s'est
            // réellement produit prime sur ce qui était prévu.
            $ferie_chome = !empty($calc['ferie_chome']) && !empty($calc['planifie']);
            $est_maladie = (!empty($calc['conge']) && $calc['conge'] !== 'CP');

            $statut = 'repos';
            if ($hors_suivi) {
                $statut = 'hors_suivi';
            } elseif ($futur) {
                $statut = $calc['planifie'] ? 'futur' : 'repos';
            } elseif ($ferie_chome && $est_maladie && $calc['travaille'] == 0) {
                $statut = 'conge';          // arrêt maladie : inchangé
            } elseif ($ferie_chome && !empty($calc['solidarite'])) {
                $statut = 'solidarite';
            } elseif ($ferie_chome && $calc['travaille'] > 0) {
                $statut = 'ferie_travaille';
            } elseif ($ferie_chome) {
                $statut = 'ferie_chome';    // y compris pendant des congés payés
            } elseif (!empty($calc['solidarite']) && $calc['planifie']) {
                $statut = 'solidarite';
            } elseif ($calc['travaille'] > 0) {
                $statut = $calc['retard'] ? 'retard' : ($calc['complet'] ? 'present' : 'partiel');
            } elseif (!empty($calc['conge']) && $calc['planifie']) {
                // Un jour de repos couvert par la période de congés reste un
                // jour de repos : poser « Congé » sur un samedi non travaillé
                // laisserait croire qu'un jour de solde a été consommé.
                $statut = 'conge';
            } elseif ($calc['absence']) {
                $statut = 'absent';
            } elseif ($calc['planifie']) {
                $statut = 'partiel';   // pointages présents mais aucune session close
            }

            if (!$futur && !$hors_suivi) {
                // Un jour de congé effectivement pris sort du théorique : le
                // salarié n'avait pas à faire ces heures, les lui compter en
                // déficit rendrait le solde du mois illisible. S'il a pointé
                // malgré tout, la journée redevient une journée travaillée.
                $est_conge = (!empty($calc['conge']) && $calc['travaille'] == 0);

                if ($calc['planifie']) {
                    if ($statut === 'ferie_chome') {
                        // MÊME TRAITEMENT QUE LE CONGÉ, et pour la même raison :
                        // ces heures sont dues sans être faites (L. 3133-3). Les
                        // laisser dans le théorique du mois afficherait un
                        // déficit que le salarié ne doit pas. Elles ont leur
                        // compteur, visible sur les documents.
                        if (!empty($calc['ferie_paye'])) {
                            $nb_feries_chomes_payes++;
                            $min_feries_chomees_payees += $calc['theorique'];
                        } else {
                            $nb_feries_chomes_non_payes++;
                            $min_feries_chomees_non_payees += $calc['theorique'];
                        }
                    } elseif ($est_conge) {
                        $nb_conges++;
                        $minutes_conges += $calc['theorique'];
                    } else {
                        $nb_jours_planifies++;
                        $total_theorique += $calc['theorique'];
                    }
                }
                // Heures réellement badgées un jour férié chômé. Elles sont
                // DÉJÀ dans le réalisé : ce compteur les montre à part, il ne
                // les ajoute pas. Le module ne majore rien — il rend visible
                // ce que le comptable aura à traiter.
                if ($statut === 'ferie_travaille') {
                    $minutes_feries_travaillees += $calc['travaille'];
                }
                if ($statut === 'absent')  { $nb_absences++; }
                if ($calc['retard'])       { $nb_retards++; }
                $total_minutes += $calc['travaille'];
                $nb_heures_sup += $calc['heures_sup'];
            }

            $days[$date] = [
                'date'       => $date,
                'dow'        => $dow,
                'futur'      => $futur,
                'statut'     => $statut,
                // Ni théorique ni planning sur une journée hors suivi : sinon
                // la colonne afficherait des minutes que le total exclut, et
                // l'écran se contredirait ligne à ligne.
                'planifie'   => $hors_suivi ? false : $calc['planifie'],
                'creneaux'   => $hors_suivi ? []    : $calc['creneaux'],
                'theorique'  => $hors_suivi ? 0     : (int) $calc['theorique'],
                'minutes'    => $calc['travaille'],
                'session_cheval' => !empty($calc['session_cheval']),
                'sections'   => $calc['sections'],
                'paires'     => $calc['paires'],
                'complet'    => $calc['complet'],
                'retard'     => $calc['retard'],
                'heures_sup' => $calc['heures_sup'],
                'hsup_justifiable'   => $calc['hsup_justifiable'],
                'retard_justifiable' => $calc['retard_justifiable'],
                'retard_minutes'     => $calc['retard_minutes'],
                'retard_seuil'       => $calc['retard_seuil'],
                'ecart_jour' => $calc['ecart_jour'],
                'scenario'   => $calc['scenario'],
                'source'     => $calc['source'],
                'conge'      => $calc['conge'],
                'ferie'       => !empty($calc['ferie']),
                'ferie_chome' => !empty($calc['ferie_chome']),
                'ferie_paye'  => !empty($calc['ferie_paye']),
                'solidarite'  => !empty($calc['solidarite']),
            ];
        }

        return [
            'days'               => $days,
            'total_minutes'      => $total_minutes,
            'total_theorique'    => $total_theorique,
            'nb_jours_planifies' => $nb_jours_planifies,
            'nb_retards'         => $nb_retards,
            'nb_absences'        => $nb_absences,
            'nb_heures_sup'      => $nb_heures_sup,
            'nb_conges'          => $nb_conges,
            'minutes_conges'     => $minutes_conges,
            // Les lignes que les documents doivent porter. Celles qui valent
            // zéro restent affichées : une ligne absente ne se remarque pas,
            // et ce sont elles qui appelleront un traitement de paie le jour
            // où elles seront remplies.
            //
            // Les deux premières clés sont les totaux, somme des payées et des
            // non payées : elles ne bougent pas quand le réglage « payé »
            // change, et tout ce qui les lisait déjà continue de les lire.
            'nb_feries_chomes'           => $nb_feries_chomes_payes + $nb_feries_chomes_non_payes,
            'minutes_feries_chomees'     => $min_feries_chomees_payees + $min_feries_chomees_non_payees,
            'nb_feries_chomes_payes'           => $nb_feries_chomes_payes,
            'nb_feries_chomes_non_payes'       => $nb_feries_chomes_non_payes,
            'minutes_feries_chomees_payees'    => $min_feries_chomees_payees,
            'minutes_feries_chomees_non_payees' => $min_feries_chomees_non_payees,
            'minutes_feries_travaillees' => $minutes_feries_travaillees,
        ];
    }

    /**
     * Les heures travaillées des journées du MOIS VOISIN qui appartiennent aux
     * semaines à cheval de ce mois-ci.
     *
     * POURQUOI CETTE MÉTHODE EXISTE. Les tranches hebdomadaires se calculent
     * sur la semaine civile ENTIÈRE. Un total d'heures reste juste quand on le
     * coupe en deux mois ; une tranche, non : novembre 2026 finit un lundi, et
     * les tranches de la semaine du 30/11 au 06/12 calculées sur ce seul lundi
     * valent zéro — tandis que décembre les calculerait sur cinq jours. Des
     * heures supplémentaires disparaîtraient des deux documents.
     *
     * Au plus douze journées : six avant le premier du mois, six après le
     * dernier. Les événements sont fournis par l'appelant, qui a élargi sa
     * requête de sept jours de chaque côté — sinon chaque journée interroge.
     *
     * @param  int   $fk_user
     * @param  int   $year
     * @param  int   $month
     * @param  array $events_by_day Par date 'Y-m-d', ou null
     * @return array                [ 'Y-m-d' => minutes travaillées ]
     */
    public function minutesSemainesACheval($fk_user, $year, $month, $events_by_day = null)
    {
        $premier = sprintf('%04d-%02d-01', $year, $month);
        $dernier = date('Y-m-t', strtotime($premier));

        $lundi_av = date('Y-m-d', strtotime('monday this week', strtotime($premier)));
        $dim_ap   = date('Y-m-d', strtotime('sunday this week', strtotime($dernier)));

        $dates = [];
        for ($d = $lundi_av; $d < $premier; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $dates[] = $d;
        }
        for ($d = date('Y-m-d', strtotime($dernier . ' +1 day')); $d <= $dim_ap; $d = date('Y-m-d', strtotime($d . ' +1 day'))) {
            $dates[] = $d;
        }

        $out = [];
        foreach ($dates as $d) {
            $evs = ($events_by_day === null)
                ? null
                : (isset($events_by_day[$d]) ? $events_by_day[$d] : []);
            $calc    = $this->getJourneeCalcul($fk_user, $d, $evs);
            $out[$d] = (int) $calc['travaille'];
        }

        return $out;
    }

    // ─────────────────────────────────────────────────────────────────
    // PLANNING PRÉVISIONNEL — nouvel entonnoir du moteur
    //
    // getPlanningJour() remplace getUserConfig() comme source des horaires
    // théoriques. getUserConfig() n'est plus qu'un repli, pour les employés
    // dont le planning n'a pas encore été saisi.
    // ─────────────────────────────────────────────────────────────────

    /**
     * Les dates de début des versions d'horaires d'un employé, triées.
     *
     * Une VERSION est l'ensemble des lignes partageant une date_debut. Elle
     * vaut jusqu'à ce qu'une suivante commence — constat 5.0.
     *
     * UNE SEULE REQUÊTE PAR EMPLOYÉ, et non une par jour. Un récapitulatif
     * mensuel demande le planning trente et une fois ; chercher la version
     * applicable en base à chaque appel rendrait le versionnement plus cher
     * que ce qu'il corrige. La liste est courte — quelques dates par employé
     * et par an — et le choix se fait ensuite en mémoire.
     *
     * @param  int $fk_user Employé
     * @return array        Dates 'Y-m-d', de la plus ancienne à la plus récente
     */
    private function getVersionsPlanning($fk_user)
    {
        global $conf;

        $cle = (int) $fk_user;
        if (isset($this->cache_versions[$cle])) {
            return $this->cache_versions[$cle];
        }

        $versions = [];
        $res = $this->db->query("SELECT DISTINCT date_debut"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " ORDER BY date_debut ASC");
        if ($res) {
            while ($o = $this->db->fetch_object($res)) {
                $versions[] = substr($o->date_debut, 0, 10);
            }
            $this->db->free($res);
        }

        return $this->cache_versions[$cle] = $versions;
    }

    /**
     * La version d'horaires en vigueur un jour donné.
     *
     * La plus grande date de début inférieure ou égale à ce jour.
     *
     * RETOURNE NULL AVANT LA PREMIÈRE VERSION, et c'est voulu : le module
     * n'avait alors pas d'horaire pour cet employé, et le moteur retombe sur
     * le forfait — exactement ce qu'il faisait à l'époque. Inventer une
     * version rétroactive reviendrait à réécrire le passé, ce que ce
     * mécanisme existe pour empêcher.
     *
     * @param  int    $fk_user Employé
     * @param  string $date    'Y-m-d'
     * @return string|null     Date de début de la version, ou null
     */
    private function versionApplicable($fk_user, $date)
    {
        $jour     = substr((string) $date, 0, 10);
        $trouvee  = null;

        foreach ($this->getVersionsPlanning($fk_user) as $debut) {
            if ($debut <= $jour) {
                $trouvee = $debut;   // la liste est triée : la dernière retenue est la bonne
                continue;
            }
            break;
        }

        return $trouvee;
    }

    /**
     * Semaine type d'un employé pour un scénario ET UNE VERSION, avec cache.
     *
     * getRecapMensuel() appelle getPlanningJour() jusqu'à 31 fois par employé :
     * sans ce cache, un seul récapitulatif déclencherait des dizaines de
     * requêtes identiques.
     *
     * ⚠ LA VERSION FAIT PARTIE DE LA CLÉ DE CACHE, et c'est le piège de ce
     * lot. Avant le constat 5.0 la clé était (employé, scénario) : conservée
     * telle quelle, le premier jour calculé aurait figé l'horaire de tous les
     * suivants, et le défaut ne se serait vu qu'au premier récapitulatif à
     * cheval sur deux versions — c'est-à-dire à une fin de mois, sur un
     * document de paie.
     *
     * @param  int         $fk_user  Employé
     * @param  string      $scenario 'NORMAL' ou 'DEGRADE'
     * @param  string|null $version  Date de début de la version, ou null
     * @return array                 [jour_semaine => [['debut'=>…,'fin'=>…], …]]
     */
    private function getPlanningSemaine($fk_user, $scenario, $version = null)
    {
        global $conf;

        // Avant la première version, il n'y a pas d'horaire : le repli du
        // demandeur s'en chargera.
        if ($version === null) {
            return [];
        }

        $cle = (int) $fk_user . '|' . $scenario . '|' . $version;
        if (isset($this->cache_planning[$cle])) {
            return $this->cache_planning[$cle];
        }

        $sem = [];
        $sql = "SELECT jour_semaine, ordre, heure_debut, heure_fin"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND scenario = '" . $this->db->escape($scenario) . "'"
            . " AND date_debut = '" . $this->db->escape($version) . "'"
            . " ORDER BY jour_semaine ASC, ordre ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $sem[(int) $obj->jour_semaine][] = [
                    'debut' => substr($obj->heure_debut, 0, 5),
                    'fin'   => substr($obj->heure_fin, 0, 5),
                ];
            }
            $this->db->free($res);
        }

        $this->cache_planning[$cle] = $sem;

        return $sem;
    }

    /**
     * Horaires théoriques d'un employé pour une date donnée.
     *
     * Le scénario applicable à cette date est lu dans l'historique des
     * bascules : un récapitulatif régénéré des mois plus tard retrouve donc
     * les horaires réellement en vigueur ce jour-là.
     *
     * @param  int    $fk_user Employé
     * @param  string $date    'Y-m-d'
     * @return array           ['planifie'=>bool, 'scenario'=>string, 'creneaux'=>array,
     *                          'minutes'=>int, 'heure_debut'=>string|null, 'source'=>string]
     */
    public function getPlanningJour($fk_user, $date)
    {
        // Cache par employé et par date : la liste des pointages sur un mois ou
        // une année appelle cette méthode une fois par ligne affichée, et
        // chaque appel interroge la table des scénarios.
        $cle_jour = (int) $fk_user . '|' . $date;
        if (isset($this->cache_planning_jour[$cle_jour])) {
            return $this->cache_planning_jour[$cle_jour];
        }

        // ── CE QU'EST LE JOUR — jours fériés, 11/11/2026 ─────────────────
        //
        // Jusqu'ici, les jours fériés n'étaient connus que du message du soir
        // et de l'alerte « pointeuse muette » (lot B, 24/09). Le reste du
        // module les ignorait : le 11/11/2026, garage fermé par la loi et aucun
        // badge, le tableau de bord comptait TROIS ABSENCES. Une absence se lit
        // comme un manquement du salarié, sur un document qui accompagne une
        // paie.
        //
        // LES HEURES PRÉVUES RESTENT DUES, ET NE SONT PAS MISES À ZÉRO.
        // Article L. 3133-3 : le chômage d'un jour férié ne peut entraîner
        // aucune perte de salaire. La journée garde donc ses créneaux et son
        // théorique ; ce sont les SUITES qui changent — pas d'absence, et les
        // heures vont dans leur propre compteur, hors écart du mois, comme le
        // module le fait déjà pour les congés.
        //
        // TROIS DRAPEAUX, PARCE QUE CE SONT TROIS QUESTIONS DISTINCTES :
        //   ferie       — le droit français le dit, via le dictionnaire ;
        //   ferie_chome — l'atelier ferme-t-il ce jour-là ? Lui seul décide s'il
        //                 faut attendre des badges ;
        //   solidarite  — un jour TRAVAILLÉ que le dictionnaire ne connaît pas.
        //
        // LE MODULE NE CALCULE AUCUNE PAIE. Pas de majoration, pas de décision
        // « payé ou non », pas de condition d'ancienneté. Il constate et il
        // exporte ; le comptable tranche.
        dol_include_once('/dolipointage/lib/dolipointage.lib.php');
        $ferie = function_exists('dolipointage_jour_ferie')
            ? dolipointage_jour_ferie($date)
            : false;
        $ferie_chome = ($ferie && function_exists('dolipointage_ferie_chome'))
            ? dolipointage_ferie_chome($date)
            : false;
        // QUATRIÈME DRAPEAU, QUATRIÈME QUESTION : ce jour est-il payé ? Elle ne
        // se déduit pas des trois autres — un jour chômé peut ne pas être payé.
        // Le module la NOTE et l'exporte ; il n'en calcule rien.
        $ferie_paye = ($ferie && function_exists('dolipointage_ferie_paye'))
            ? dolipointage_ferie_paye($date)
            : false;
        $solidarite = function_exists('dolipointage_jour_solidarite')
            ? dolipointage_jour_solidarite($date)
            : false;

        $scenario = function_exists('dolipointage_scenario_actif')
            ? dolipointage_scenario_actif($this->db, $fk_user, $date)
            : 'NORMAL';

        // La version d'horaires en vigueur CE JOUR-LÀ, et non la dernière
        // saisie. C'est tout l'objet du constat 5.0 : corriger un horaire pour
        // l'avenir ne doit plus remplacer des calculs justes par des faux.
        $version = $this->versionApplicable($fk_user, $date);

        $sem     = $this->getPlanningSemaine($fk_user, $scenario, $version);
        $replie  = false;

        // Un employé sans planning « conditions anormales » conserve ses
        // horaires normaux pendant une bascule — dans LA MÊME version : le
        // repli change de régime, pas d'époque.
        if ($scenario !== 'NORMAL' && empty($sem)) {
            $sem    = $this->getPlanningSemaine($fk_user, 'NORMAL', $version);
            $replie = true;
        }

        // Aucun planning du tout : ancien comportement, le temps que tous les
        // employés soient saisis. Sans ce repli, ils deviendraient tous absents.
        if (empty($sem)) {
            $repli = $this->getPlanningJourRepli($fk_user, $date);
            $repli['ferie']       = $ferie;
            $repli['ferie_chome'] = $ferie_chome;
            $repli['ferie_paye']  = $ferie_paye;
            $repli['solidarite']  = $solidarite;

            return $this->cache_planning_jour[$cle_jour] = $repli;
        }

        $jour     = (int) date('N', strtotime($date));
        $creneaux = isset($sem[$jour]) ? $sem[$jour] : [];

        $minutes = 0;
        foreach ($creneaux as $c) {
            $minutes += dolipointage_creneau_minutes($c['debut'], $c['fin']);
        }

        return $this->cache_planning_jour[$cle_jour] = [
            'planifie'    => !empty($creneaux),
            'scenario'    => $replie ? 'NORMAL' : $scenario,
            'creneaux'    => $creneaux,
            'minutes'     => $minutes,
            'heure_debut' => !empty($creneaux) ? $creneaux[0]['debut'] : null,
            'source'      => 'planning',
            'ferie'       => $ferie,
            'ferie_chome' => $ferie_chome,
            'ferie_paye'  => $ferie_paye,
            'solidarite'  => $solidarite,
        ];
    }

    /**
     * Repli pour un employé sans aucun planning saisi.
     *
     * Reproduit le comportement d'avant la reprise — journée type unique du
     * lundi au vendredi, durée issue de user_config — pour qu'aucun employé
     * ne devienne incalculable pendant la transition.
     *
     * @param  int    $fk_user Employé
     * @param  string $date    'Y-m-d'
     * @return array
     */
    private function getPlanningJourRepli($fk_user, $date)
    {
        $conf_emp = $this->getUserConfig($fk_user);
        $jour     = (int) date('N', strtotime($date));
        $ouvre    = ($jour <= 5);

        return [
            'planifie'    => $ouvre,
            'scenario'    => 'NORMAL',
            'creneaux'    => [],
            'minutes'     => $ouvre ? (int) $conf_emp['duree_journee'] : 0,
            'heure_debut' => $ouvre ? substr($conf_emp['heure_entree_matin'], 0, 5) : null,
            'source'      => 'repli',
            // Les trois drapeaux sont posés par l'appelant, qui les a déjà
            // calculés : un jour férié reste planifié, ce sont ses suites qui
            // changent.
            'ferie'       => false,
            'ferie_chome' => false,
            'ferie_paye'  => false,
            'solidarite'  => false,
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // JOURNÉE NON PRÉVUE AU PLANNING
    // ─────────────────────────────────────────────────────────────────

    /**
     * On nomme le cas, pas la catégorie — décision du client le 07/09/2026.
     *
     * « Hors planning » est notre vocabulaire, pas celui de l'atelier. Le chef
     * lit « Maxime · 09:08 · Arrêt maladie » et il comprend en une seconde ;
     * « HORS_PLANNING » l'obligerait à traduire.
     *
     * @var array
     */
    private static $libelles_non_prevu = [
        // 'lbl'   — la pastille de la liste, deux mots au plus
        // 'compl' — la même chose dans une phrase : « un jour DE CONGÉ »,
        //           « un jour D'ARRÊT MALADIE ». L'élision interdit de la
        //           fabriquer à partir du libellé, et les deux écrans qui
        //           parlent en phrases — tableau de bord et Mon espace — en
        //           ont besoin de la même.
        'REPOS'     => ['lbl' => 'Repos',         'compl' => 'sans horaire prévu'],
        'CP'        => ['lbl' => 'Congé',         'compl' => 'de congé'],
        'RTT'       => ['lbl' => 'RTT',           'compl' => 'de RTT'],
        'MALADIE'   => ['lbl' => 'Arrêt maladie', 'compl' => 'd\'arrêt maladie'],
        'FORMATION' => ['lbl' => 'Formation',     'compl' => 'de formation'],
        'AUTRE'     => ['lbl' => 'Congé (autre)', 'compl' => 'de congé'],
    ];

    /**
     * La journée était-elle prévue pour cet employé ?
     *
     * Question posée par le client le 04/09/2026 : « à quoi sert un planning si
     * on peut pointer en dehors sans que rien ne le dise ? ». Le module SAIT
     * déjà que la personne badge hors planning — getCadenceJour() s'en sert
     * pour deviner combien de badgeages attendre — et il n'en disait rien. Le
     * point de détection existait ; c'est le signalement qui manquait.
     *
     * ELLE NE REGARDE PAS SI LA PERSONNE A POINTÉ, et c'est délibéré. C'est
     * l'appelant qui tient le pointage : la liste affiche une ligne qui existe,
     * le tableau de bord regarde la journée en cours. Aller rechercher ici des
     * événements que l'appelant a déjà sous la main coûterait une requête par
     * ligne pour une information déjà connue.
     *
     * DEUX EXCLUSIONS, ET ELLES SONT LA CONDITION DU DISPOSITIF.
     *
     *   - un compte hors périmètre — compte de service, direction — n'est pas
     *     suivi du tout ;
     *   - un employé sans aucun planning saisi tombe sur le forfait par défaut :
     *     « hors planning » n'y a pas de sens, puisqu'il n'y a pas de planning.
     *
     * Trois des sept comptes de l'instance de recette sont dans l'un de ces
     * deux cas. Sans ces exclusions, chacun de leurs badgeages déclencherait
     * une alerte et le canal serait inutilisable en trois jours.
     *
     * RIEN N'EST ÉCRIT EN BASE. La réponse se déduit du planning et des congés
     * à chaque lecture. Une journée cesse donc d'être signalée dès que le
     * responsable agit — il supprime le pointage, ou il étend le planning à
     * partir de cette date — sans qu'aucun écran n'ait à « fermer » quoi que ce
     * soit, et sans qu'une étiquette puisse déplacer un nombre en silence.
     *
     * COÛT : AUCUNE REQUÊTE SUPPLÉMENTAIRE dans la liste des pointages.
     * getPlanningJour() y est déjà appelée une fois par ligne par ecartEntree(),
     * et elle est en cache par employé et par date ; getCongeJour() et
     * getUserConfig() sont en cache par employé.
     *
     * @param  int    $fk_user Employé
     * @param  string $date    Date 'Y-m-d'
     * @return array|null      ['motif' => 'REPOS'|'CONGE_CP'…, 'libelle' => …]
     *                         ou null si la journée était prévue
     */
    public function journeeNonPrevue($fk_user, $date)
    {
        if (empty($fk_user) || empty($date)) {
            return null;
        }

        $conf_emp = $this->getUserConfig($fk_user);
        if (empty($conf_emp['concerne_pointage'])) {
            return null;
        }

        $planning = $this->getPlanningJour($fk_user, $date);
        if ($planning['source'] !== 'planning') {
            return null;
        }

        // LE CONGÉ PASSE AVANT LE REPOS, et l'ordre n'est pas indifférent :
        // quelqu'un peut être en arrêt maladie un jour par ailleurs travaillé
        // au planning. C'est l'arrêt qu'il faut nommer, pas le créneau.
        $type_conge = $this->getCongeJour($fk_user, $date);
        if ($type_conge !== null) {
            $m = isset(self::$libelles_non_prevu[$type_conge])
                ? self::$libelles_non_prevu[$type_conge]
                : self::$libelles_non_prevu['AUTRE'];

            return [
                'motif'      => 'CONGE_' . $type_conge,
                'libelle'    => $m['lbl'],
                'complement' => $m['compl'],
            ];
        }

        if (empty($planning['planifie'])) {
            $m = self::$libelles_non_prevu['REPOS'];

            return [
                'motif'      => 'REPOS',
                'libelle'    => $m['lbl'],
                'complement' => $m['compl'],
            ];
        }

        return null;
    }

    /**
     * Les journées non prévues où quelqu'un a effectivement pointé, sur une
     * fenêtre glissante.
     *
     * LA FENÊTRE EST LA RÉPONSE À UNE ALERTE QU'ON NE PEUT PAS FERMER.
     * Décision du client le 07/09/2026 : la ligne rouge de la liste reste pour
     * toujours — c'est un fait, et un récapitulatif imprimé dans six mois doit
     * encore le montrer — mais l'alerte, elle, se borne à trente jours. Une
     * alerte qui ne s'éteint jamais cesse d'être lue.
     *
     * UNE SEULE REQUÊTE, et le reste en mémoire : les journées candidates sont
     * celles où il existe un pointage, et journeeNonPrevue() ne consulte que
     * des caches déjà chargés — le scénario est mis en cache une fois par
     * requête HTTP pour toute l'entité, la semaine type et les congés une fois
     * par employé.
     *
     * Un pointage supprimé ou corrigé ne compte pas, et ne signale rien : même
     * lecture que la couleur des lignes de la liste.
     *
     * DEUX FACONS D'APPELER, ET ELLES NE DISENT PAS LA MEME CHOSE.
     * Une liste d'identifiants restreint aux employés de cette liste : c'est ce
     * que fait le tableau de bord, qui a déjà écarté les comptes hors
     * périmètre. NULL ne restreint pas : le contrôle du soir veut savoir qui a
     * badgé hors planning, quel que soit l'écran où cette personne apparaît.
     * Les deux exclusions de journeeNonPrevue() s'appliquent dans les deux cas.
     *
     * @param  array|null $fk_users Employés à considérer, ou NULL pour tous
     * @param  int        $jours    Largeur de la fenêtre, aujourd'hui compris
     * @return array                Lignes ['fk_user','nom','date','motif',
     *                              'libelle','complement'], la plus récente d'abord
     */
    public function journeesNonPrevuesRecentes($fk_users, $jours = 30)
    {
        global $conf;

        $ids = null;
        if ($fk_users !== null) {
            $ids = [];
            foreach ((array) $fk_users as $u) {
                $u = (int) $u;
                if ($u > 0) { $ids[$u] = $u; }
            }
            if (empty($ids)) {
                return [];
            }
        }

        $fin    = dol_print_date(dol_now(), '%Y-%m-%d');
        $debut  = date('Y-m-d', strtotime($fin . ' -' . max(0, (int) $jours - 1) . ' day'));
        $trouve = [];

        $sql = "SELECT DISTINCT e.fk_user, DATE(e.pointage_dt) AS jour,"
            . " u.firstname, u.lastname"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = e.fk_user"
            . " WHERE e.entity = " . (int) $conf->entity
            . " AND e.pointage_dt IS NOT NULL"
            . " AND DATE(e.pointage_dt) BETWEEN '" . $this->db->escape($debut) . "'"
            . " AND '" . $this->db->escape($fin) . "'"
            . " AND e.deleted = 0 AND e.corrected = 0"
            . ($ids !== null ? " AND e.fk_user IN (" . implode(',', $ids) . ")" : "")
            . " ORDER BY jour DESC, e.fk_user ASC";

        $res = $this->db->query($sql);
        if (!$res) {
            return [];
        }
        while ($obj = $this->db->fetch_object($res)) {
            $np = $this->journeeNonPrevue((int) $obj->fk_user, $obj->jour);
            if ($np !== null) {
                $nom = trim($obj->firstname . ' ' . $obj->lastname);
                $trouve[] = [
                    'fk_user'    => (int) $obj->fk_user,
                    'nom'        => ($nom !== '') ? $nom : ('Employé #' . (int) $obj->fk_user),
                    'date'       => $obj->jour,
                    'motif'      => $np['motif'],
                    'libelle'    => $np['libelle'],
                    'complement' => $np['complement'],
                ];
            }
        }
        $this->db->free($res);

        return $trouve;
    }

    /**
     * Les sessions qui enjambent la pause, sur une fenêtre glissante — B-02.
     *
     * Même forme que journeesNonPrevuesRecentes(), et pour la même raison :
     * les journées candidates sont celles où quelqu'un a pointé, et le calcul
     * de la journée est déjà en cache.
     *
     * @param  array|null $fk_users Employés à considérer, ou NULL pour tous
     * @param  int        $jours    Largeur de la fenêtre, aujourd'hui compris
     * @return array                Lignes ['fk_user','nom','date']
     */
    public function sessionsAChevalRecentes($fk_users = null, $jours = 1)
    {
        global $conf;

        $ids = null;
        if ($fk_users !== null) {
            $ids = [];
            foreach ((array) $fk_users as $u) {
                $u = (int) $u;
                if ($u > 0) { $ids[$u] = $u; }
            }
            if (empty($ids)) {
                return [];
            }
        }

        $fin    = dol_print_date(dol_now(), '%Y-%m-%d');
        $debut  = date('Y-m-d', strtotime($fin . ' -' . max(0, (int) $jours - 1) . ' day'));
        $trouve = [];

        $sql = "SELECT DISTINCT e.fk_user, DATE(e.pointage_dt) AS jour,"
            . " u.firstname, u.lastname"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = e.fk_user"
            . " WHERE e.entity = " . (int) $conf->entity
            . " AND e.pointage_dt IS NOT NULL"
            . " AND DATE(e.pointage_dt) BETWEEN '" . $this->db->escape($debut) . "'"
            . " AND '" . $this->db->escape($fin) . "'"
            . " AND e.deleted = 0 AND e.corrected = 0"
            . ($ids !== null ? " AND e.fk_user IN (" . implode(',', $ids) . ")" : "")
            . " ORDER BY jour DESC, e.fk_user ASC";

        $res = $this->db->query($sql);
        if (!$res) {
            return [];
        }
        while ($obj = $this->db->fetch_object($res)) {
            $calc = $this->getJourneeCalcul((int) $obj->fk_user, $obj->jour);
            if (!empty($calc['session_cheval'])) {
                $nom = trim($obj->firstname . ' ' . $obj->lastname);
                $trouve[] = [
                    'fk_user' => (int) $obj->fk_user,
                    'nom'     => ($nom !== '') ? $nom : ('Employé #' . (int) $obj->fk_user),
                    'date'    => $obj->jour,
                ];
            }
        }
        $this->db->free($res);

        return $trouve;
    }

    /**
     * Événements non corrigés d'un employé pour une journée.
     *
     * @param  int    $fk_user Employé
     * @param  string $date    'Y-m-d'
     * @return array           Objets bruts, triés chronologiquement
     */
    public function getEventsJour($fk_user, $date)
    {
        global $conf;

        $out = [];
        $sql = "SELECT type_pointage, section, pointage_dt, is_anomaly, anomaly_type"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND DATE(pointage_dt) = '" . $this->db->escape($date) . "'"
            . " AND corrected = 0"
            . " AND deleted = 0"
            . " ORDER BY pointage_dt ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $out[] = $obj;
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Tout ce qu'un écran doit savoir d'une journée.
     *
     * Méthode unique appelée par le tableau de bord ET le récapitulatif
     * mensuel, qui portaient jusqu'ici deux boucles quasi identiques — et deux
     * occasions de diverger. Elles divergeaient d'ailleurs déjà sur le choix
     * du pointage de sortie retenu.
     *
     * @param  int    $fk_user     Employé
     * @param  string $date        'Y-m-d'
     * @param  array  $events_jour Événements déjà chargés par l'appelant (null = requête)
     * @return array
     */
    public function getJourneeCalcul($fk_user, $date, $events_jour = null)
    {
        $planning = $this->getPlanningJour($fk_user, $date);
        $conge    = $this->getCongeJour($fk_user, $date);

        if ($events_jour === null) {
            $events_jour = $this->getEventsJour($fk_user, $date);
        }

        // Durée travaillée : somme des sessions RÉELLEMENT présentes, quelle que
        // soit leur section. Filtrer sur DOLIPOINTAGE_MODE_JOURNEE rendait
        // invisibles les journées enregistrées sous l'autre mode — 40 heures
        // pointées en UNIQUE disparaissaient dès que l'instance passait en mode 2.
        $paires = [];
        foreach ($events_jour as $ev) {
            if (empty($ev->pointage_dt)) {
                continue;   // anomalie SORTIE_MANQUANTE : pas d'horodatage
            }
            $sec = $ev->section;
            $ts  = $this->db->jdate($ev->pointage_dt);
            if (!isset($paires[$sec])) {
                $paires[$sec] = ['IN' => null, 'OUT' => null];
            }
            if ($ev->type_pointage === 'IN' && $paires[$sec]['IN'] === null) {
                $paires[$sec]['IN'] = $ts;
            }
            // Premier OUT postérieur à l'entrée : immunise contre une sortie
            // isolée en fin de journée laissée par une correction.
            if ($ev->type_pointage === 'OUT' && $paires[$sec]['OUT'] === null
                && $paires[$sec]['IN'] !== null && $ts > $paires[$sec]['IN']) {
                $paires[$sec]['OUT'] = $ts;
            }
        }

        // Tri chronologique : les écrans affichent les sessions dans l'ordre où
        // elles se sont produites, sans présumer du nom de leur section. C'est
        // ce qui permet d'afficher de la même façon une journée continue et une
        // journée en deux services.
        uasort($paires, function ($a, $b) {
            $ta = ($a['IN'] === null) ? PHP_INT_MAX : $a['IN'];
            $tb = ($b['IN'] === null) ? PHP_INT_MAX : $b['IN'];
            return ($ta < $tb) ? -1 : (($ta > $tb) ? 1 : 0);
        });

        // Chaque session porte son écart à l'horaire prévu et son propre verdict
        // de retard. Sans cela, l'écran ne peut que colorer la journée entière
        // en rouge, sans dire laquelle des deux sessions est en cause : une
        // entrée à l'heure le matin passait pour fautive à cause d'une reprise
        // tardive l'après-midi.
        $conf_emp = $this->getUserConfig($fk_user);
        foreach ($paires as $sec => $infos) {
            $ecart = ($infos['IN'] !== null) ? $this->ecartEntree($fk_user, $sec, $infos['IN']) : null;
            $seuil = ($sec === 'APREM')
                ? (int) ($conf_emp['seuil_retard_aprem'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10))
                : (int) ($conf_emp['seuil_retard_matin'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10));

            $paires[$sec]['ECART_IN'] = $ecart;
            $paires[$sec]['RETARD']   = ($ecart !== null && $ecart > $seuil);
            // La tolérance est propre à la section : sur une journée à deux
            // services, matin et après-midi n'ont pas forcément la même. La
            // conserver ici évite de la recalculer pour figer la justification.
            $paires[$sec]['SEUIL_IN'] = $seuil;
        }

        // ── R-01 : le temps travaillé est l'UNION des sessions, pas leur somme
        //
        // Additionner les durées section par section compte deux fois les
        // minutes couvertes par deux sessions à la fois. Une journée dont tous
        // les pointages tenaient entre 08:00 et 16:30 — 8h30 d'amplitude — était
        // comptée 14h 53min, et l'export CSV la transmettait telle quelle.
        //
        // Le cas se produit dès qu'une journée porte du UNIQUE et du
        // MATIN/APREM ensemble : changement de DOLIPOINTAGE_MODE_JOURNEE, ou
        // employé sans planning qui en reçoit un. Le filtre par mode a été
        // retiré volontairement pour ne plus masquer les journées de l'autre
        // mode ; c'est ce correctif-là qui a ouvert celui-ci.
        //
        // PROPRIÉTÉ QUI REND LA NON-RÉGRESSION VÉRIFIABLE : sur une journée
        // SANS recouvrement, la fusion rend les intervalles inchangés et le
        // total est identique à la minute près. Seules bougent les journées
        // qui étaient fausses.
        $travaille   = 0;
        $sections    = [];
        $ouvertes    = 0;
        $intervalles = [];
        foreach ($paires as $sec => $p) {
            if ($p['IN'] !== null && $p['OUT'] !== null) {
                // La durée PROPRE de la section est conservée : elle décrit une
                // session réelle, et la fusion ne doit pas la réécrire.
                $sections[$sec] = (int) round(($p['OUT'] - $p['IN']) / 60);
                $intervalles[]  = [$p['IN'], $p['OUT']];
            } elseif ($p['IN'] !== null) {
                $sections[$sec] = null;   // session ouverte
                $ouvertes++;
            }
        }

        usort($intervalles, function ($a, $b) {
            return ($a[0] < $b[0]) ? -1 : (($a[0] > $b[0]) ? 1 : 0);
        });

        $fusion = [];
        foreach ($intervalles as $iv) {
            $n = count($fusion);
            // « <= » et non « < » : deux sessions qui se touchent bout à bout
            // n'ont aucune minute commune, mais les fusionner donne le même
            // total et évite un intervalle de longueur nulle entre les deux.
            if ($n > 0 && $iv[0] <= $fusion[$n - 1][1]) {
                if ($iv[1] > $fusion[$n - 1][1]) { $fusion[$n - 1][1] = $iv[1]; }
            } else {
                $fusion[] = $iv;
            }
        }
        foreach ($fusion as $f) {
            $travaille += (int) round(($f[1] - $f[0]) / 60);
        }

        // Minutes que la somme comptait deux fois. Vaut 0 sur toute journée
        // saine. AUCUN ÉCRAN NE LIT ENCORE CE DRAPEAU : il est posé pour que
        // le jour où l'on veut signaler ces journées, l'information soit là et
        // n'ait pas à être recalculée dans l'écran.
        $recouvrement = array_sum($sections) - $travaille;
        $recouvrement = ($recouvrement > 0) ? $recouvrement : 0;

        // La déduction de pause forfaitaire n'a de sens que sur une journée
        // continue : sur deux sessions, la pause est déjà exclue par
        // construction. Elle ne s'applique donc que s'il n'y a qu'une session.
        if (count($sections) === 1 && $travaille > 0) {
            $travaille = $this->applyPauseDeduction($travaille);
            $sections  = array_map(function ($m) use ($travaille) {
                return $m === null ? null : $travaille;
            }, $sections);
        }

        $retard = false;
        foreach ($events_jour as $ev) {
            if ($ev->anomaly_type === 'RETARD') { $retard = true; break; }
        }

        // ── De quoi justifier un retard ───────────────────────────────────
        //
        // Le drapeau déclenche, le recalcul chiffre. Ce n'est pas un compromis
        // mais une nécessité : checkRetard() calcule bien un nombre de minutes,
        // l'envoie dans l'alerte, et ne l'écrit nulle part. Contrairement aux
        // heures supplémentaires, qui se recalculent exactement depuis les
        // horodatages, la magnitude d'un retard n'est reconstituable que par
        // recalcul.
        //
        // Conséquence : pas d'écart recalculable, pas de justification. C'est
        // la même règle que pour les heures supplémentaires, mais elle est ici
        // plus qu'une précaution — les drapeaux ecrits avant la correction de
        // SEC-20 comparaient à 08:00 en l'absence de planning. Un pointage du
        // dimanche 23/08 à 17:28 porte en production un drapeau « 9h28 de
        // retard ». Sans cette condition, on demanderait à ce salarié
        // d'expliquer un retard qui n'a jamais eu lieu.
        //
        // La section retenue est celle dont l'écart est le plus grand : si les
        // deux services sont fautifs, c'est celui-là qui porte l'explication,
        // avec SA tolérance. Ni une somme ni une moyenne — la justification
        // doit désigner une arrivée précise.
        $retard_minutes = null;
        $retard_seuil   = null;
        foreach ($paires as $sec => $p) {
            if (empty($p['RETARD']) || !isset($p['ECART_IN']) || $p['ECART_IN'] === null) {
                continue;
            }
            if ($retard_minutes === null || (int) $p['ECART_IN'] > $retard_minutes) {
                $retard_minutes = (int) $p['ECART_IN'];
                $retard_seuil   = (int) $p['SEUIL_IN'];
            }
        }

        // ── B-02 — UNE SESSION QUI ENJAMBE LA PAUSE ──────────────────────
        //
        // C'est la moitié utile du saut retiré en B-01, rendue sous la forme
        // d'un CONSTAT. Le saut rendait l'oubli de midi visible en fabriquant
        // une sortie ; sans lui, une matinée de 8h 03min aurait l'air normale
        // et plus rien ne la signalerait. On échangerait une erreur voyante
        // contre une erreur muette, ce qui est pire.
        //
        // La règle : sur une journée à deux créneaux, une session qui commence
        // avant la fin du premier ET se termine après le début du second
        // couvre la coupure. Soit la personne a réellement travaillé sans
        // s'arrêter, soit elle a oublié de badger à midi — dans les deux cas
        // le responsable doit regarder, et dans aucun le module ne doit
        // trancher à sa place.
        $session_cheval = false;
        if ($planning['source'] === 'planning' && count($planning['creneaux']) >= 2) {
            $fin_c1   = strtotime($date . ' ' . $planning['creneaux'][0]['fin']);
            $debut_c2 = strtotime($date . ' ' . $planning['creneaux'][1]['debut']);

            if ($fin_c1 && $debut_c2) {
                foreach ($paires as $p_ch) {
                    if ($p_ch['IN'] !== null && $p_ch['OUT'] !== null
                        && $p_ch['IN'] < $fin_c1 && $p_ch['OUT'] > $debut_c2) {
                        $session_cheval = true;
                        break;
                    }
                }
            }
        }

        return [
            'session_cheval' => $session_cheval,
            'planifie'   => $planning['planifie'],
            'scenario'   => $planning['scenario'],
            'source'     => $planning['source'],
            // Les trois drapeaux du jour, repris tels quels : les écrans et les
            // exports y lisent de quoi NOMMER la journée, et le récapitulatif
            // de quoi la compter à part.
            'ferie'       => !empty($planning['ferie']),
            'ferie_chome' => !empty($planning['ferie_chome']),
            'ferie_paye'  => !empty($planning['ferie_paye']),
            'solidarite'  => !empty($planning['solidarite']),
            'theorique'  => (int) $planning['minutes'],
            'creneaux'   => $planning['creneaux'],
            'travaille'  => $travaille,
            'sections'   => $sections,
            'recouvrement' => $recouvrement,
            // Horodatages des sessions, triés chronologiquement, pour les
            // écrans qui affichent les heures d'entrée et de sortie.
            'paires'     => $paires,
            // Une absence est une journée PLANIFIÉE sans aucun pointage.
            // Un jour non planifié n'est ni travaillé ni absent.
            // Un jour couvert par un congé validé n'est PAS une absence : le
            // salarié était autorisé à ne pas venir.
            'conge'      => $conge,
            // Un jour férié CHÔMÉ n'est pas une absence : l'atelier était
            // fermé, personne n'avait à venir. Un férié que l'atelier TRAVAILLE
            // reste un jour ouvré ordinaire, et l'absence y garde tout son
            // sens — c'est toute la raison d'être du réglage des jours chômés.
            'absence'    => ($planning['planifie'] && empty($events_jour) && $conge === null
                             && empty($planning['ferie_chome'])),
            'complet'    => ($travaille > 0 && $ouvertes === 0),
            'heures_sup' => max(0, $travaille - (int) $planning['minutes']),
            // Cette journée appelle-t-elle une justification du salarié ?
            //
            // Notion DISTINCTE de heures_sup, qui reste le dépassement réel et
            // continue d'alimenter le récapitulatif au chiffre près. Appliquer
            // le seuil à heures_sup ferait disparaître des écarts de cinq
            // minutes de documents déjà validés.
            //
            // Désactivée sur le repli, sans condition : pour un employé sans
            // planning, le théorique est un forfait par défaut. Lui demander de
            // s'expliquer sur un écart mesuré contre un horaire que personne n'a
            // convenu avec lui n'aurait aucun sens — c'est la règle déjà retenue
            // pour les retards (SEC-20).
            //
            // R-04 (a) — ET SUR UNE JOURNÉE SANS CRÉNEAU, PAS DAVANTAGE.
            // Le théorique y vaut zéro, donc le dépassement valait la journée
            // entière : le salarié venu dépanner un samedi était sommé de
            // justifier huit heures. Depuis que ces journées se signalent au
            // responsable, les réclamer AUSSI au salarié ferait travailler deux
            // mécanismes sur la même journée — et c'est le mauvais des deux,
            // celui qui bloque l'intéressé, qui l'emporterait.
            //
            // Le dépassement lui-même (heures_sup) n'est pas touché : il reste
            // le chiffre réel et continue d'alimenter le récapitulatif.
            'hsup_justifiable' => (
                $planning['source'] !== 'repli'
                && $planning['planifie']
                && max(0, $travaille - (int) $planning['minutes']) > $this->seuilHsup($fk_user)
            ),
            // Écart SIGNÉ à l'horaire prévu : positif au-delà, négatif en deçà.
            // heures_sup ne retient que les dépassements ; un document qui ne
            // montre que ce que le salarié a donné, jamais ce qui manque,
            // n'est pas un décompte, c'est un argumentaire.
            'ecart_jour' => ($planning['planifie'] && $travaille > 0)
                ? $travaille - (int) $planning['minutes']
                : 0,
            'retard'     => $retard,
            // Le drapeau seul ne suffit pas : il faut aussi que l'écart soit
            // recalculable et la journée planifiée. Voir le bloc ci-dessus.
            'retard_justifiable' => (
                $retard
                && $planning['source'] !== 'repli'
                && $retard_minutes !== null
            ),
            'retard_minutes' => $retard_minutes,
            'retard_seuil'   => $retard_seuil,
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // CONFIGURATION PAR EMPLOYÉ
    // ─────────────────────────────────────────────────────────────────

    /**
     * Récupère la configuration individuelle d'un employé.
     * Retourne les valeurs par défaut globales si aucune config individuelle.
     *
     * @param  int   $fk_user ID utilisateur
     * @return array          Tableau de configuration
     */
    public function getUserConfig($fk_user)
    {
        global $conf;

        // Mise en cache : l'écran de liste demande la configuration une fois par
        // ligne affichée. Sans cache, vingt pointages = vingt requêtes pour la
        // même réponse.
        $cle = (int) $fk_user;
        if (isset($this->cache_config[$cle])) {
            return $this->cache_config[$cle];
        }

        $sql = "SELECT heure_entree_matin, heure_entree_aprem,"
            . " seuil_retard_matin, seuil_retard_aprem,"
            . " duree_journee, alerte_retard, seuil_hsup,"
            . " justification_obligatoire, concerne_pointage"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_user_config"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " LIMIT 1";

        $res = $this->db->query($sql);
        if ($res && $this->db->num_rows($res) > 0) {
            $obj = $this->db->fetch_object($res);
            $this->db->free($res);
            return $this->cache_config[$cle] = [
                'heure_entree_matin' => $obj->heure_entree_matin,
                'heure_entree_aprem' => $obj->heure_entree_aprem,
                'seuil_retard_matin' => (int) $obj->seuil_retard_matin,
                'seuil_retard_aprem' => (int) $obj->seuil_retard_aprem,
                'duree_journee'      => (int) $obj->duree_journee,
                'alerte_retard'      => (int) $obj->alerte_retard,
                // NULL est une valeur porteuse de sens ici — « pas de surcharge,
                // prendre le seuil global » — et se distingue de 0, qui voudrait
                // dire « tout dépassement doit être justifié ». Pas de cast.
                'seuil_hsup'         => ($obj->seuil_hsup === null || $obj->seuil_hsup === '')
                    ? null
                    : (int) $obj->seuil_hsup,
                // NULL est porteur de sens, comme au-dessus : « personne ne
                // s'est prononcé ». La colonne a été ajoutée sans valeur par
                // défaut pour que la migration ne se prononce pas à la place
                // du client. Pas de cast — c'est justificationObligatoire()
                // qui applique la règle « NULL ou 1 → obligation active ».
                'justification_obligatoire' =>
                    ($obj->justification_obligatoire === null || $obj->justification_obligatoire === '')
                        ? null
                        : (int) $obj->justification_obligatoire,
                // MÊME LECTURE QUE LES ÉCRANS : tous filtrent
                // « IS NULL OR = 1 ». NULL veut dire « dans le périmètre »,
                // pas « on ne sait pas » — la colonne a été ajoutée sans
                // valeur pour les lignes existantes, qui sont toutes des
                // salariés suivis.
                'concerne_pointage'  =>
                    ($obj->concerne_pointage === null || $obj->concerne_pointage === '')
                        ? 1
                        : (int) $obj->concerne_pointage,
            ];
        }
        if ($res) {
            $this->db->free($res);
        }

        // Valeurs par défaut globales
        return $this->cache_config[$cle] = [
            'heure_entree_matin' => '08:00:00',
            'heure_entree_aprem' => '13:30:00',
            'seuil_retard_matin' => getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10),
            'seuil_retard_aprem' => getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10),
            'duree_journee'      => 480,
            'alerte_retard'      => 1,
            'seuil_hsup'         => null,
            // Aucune ligne de configuration : personne ne s'est prononcé non
            // plus. Même valeur, même lecture — un employé sans ligne se
            // comporte exactement comme un employé dont la colonne est NULL.
            'justification_obligatoire' => null,
            // Aucune ligne : l'employé est suivi. C'est la lecture des écrans
            // depuis l'origine, et l'inverse ferait disparaître du pointage
            // quiconque n'a pas encore de configuration.
            'concerne_pointage'         => 1,
        ];
    }

    /**
     * L'obligation d'expliquer un écart s'applique-t-elle à cet employé ?
     *
     * Retour client du 28/08/2026, point 4. Quand elle ne s'applique pas, la
     * fenêtre s'ouvre quand même — le salarié doit voir son écart — mais elle
     * garde son bouton Fermer.
     *
     * LA RÈGLE EST ICI, ET NULLE PART AILLEURS : NULL ou 1 → obligation
     * active. Trois états en base, deux comportements :
     *
     *   NULL — personne ne s'est prononcé. C'est l'état de tous les employés
     *          au lendemain de la migration, celle-ci n'ayant rien écrit.
     *      1 — quelqu'un a coché la case.
     *      0 — quelqu'un l'a décochée. Seul cas où l'obligation tombe.
     *
     * Distinguer NULL de 1 ne change rien au comportement d'aujourd'hui ; cela
     * garde la possibilité de changer un jour la valeur par défaut sans avoir
     * à deviner qui avait vraiment choisi.
     *
     * @param  int  $fk_user  Identifiant de l'employé
     * @return bool           true si un écart non expliqué doit bloquer
     */
    public function justificationObligatoire($fk_user)
    {
        $conf_u = $this->getUserConfig($fk_user);
        return ((int) ($conf_u['justification_obligatoire'] ?? 1)) === 1;
    }

    /**
     * Seuil de dépassement au-delà duquel une justification est demandée, en
     * minutes, pour cet employé.
     *
     * La surcharge individuelle `seuil_hsup` l'emporte quand elle est
     * renseignée ; à défaut, le seuil global. Une surcharge à 0 est valide et
     * signifie « tout dépassement, si petit soit-il ».
     *
     * @param  int $fk_user ID utilisateur
     * @return int          Seuil en minutes
     */
    public function seuilHsup($fk_user)
    {
        $conf_emp = $this->getUserConfig($fk_user);

        return ($conf_emp['seuil_hsup'] !== null)
            ? (int) $conf_emp['seuil_hsup']
            : getDolGlobalInt('DOLIPOINTAGE_SEUIL_HSUP', 10);
    }

    // ─────────────────────────────────────────────────────────────────
    // ALERTES INTERNES DOLIBARR
    // ─────────────────────────────────────────────────────────────────

    /**
     * Envoie une alerte interne Dolibarr pour un retard.
     *
     * @param  int    $fk_user        ID de l'employé en retard
     * @param  string $section        Section concernée
     * @param  int    $retard_minutes Nombre de minutes de retard
     * @param  int    $now            Timestamp du pointage
     * @return void
     */
    private function sendRetardAlert($fk_user, $section, $retard_minutes, $now)
    {
        global $conf, $langs;

        $responsable_id = getDolGlobalInt('DOLIPOINTAGE_RESPONSABLE_ID', 1);
        if (!$responsable_id) {
            return;
        }

        // Récupération du nom de l'employé
        $sql = "SELECT firstname, lastname FROM " . MAIN_DB_PREFIX . "user WHERE rowid = " . (int) $fk_user;
        $res = $this->db->query($sql);
        $nom = 'Employé #' . $fk_user;
        if ($res && $this->db->num_rows($res) > 0) {
            $obj = $this->db->fetch_object($res);
            $nom = trim($obj->firstname . ' ' . $obj->lastname);
            $this->db->free($res);
        }

        $section_label = ($section === 'MATIN' || $section === 'UNIQUE') ? 'Matin' : 'Après-midi';
        $message = '[DOLIPOINTAGE] Retard — ' . $nom
            . ' — ' . $section_label
            . ' — ' . $retard_minutes . ' min de retard'
            . ' (' . dol_print_date($now, 'dayhour') . ')';

        // Message interne Dolibarr (table llx_notify ou llx_actioncomm selon version)
        $this->createInternalMessage($responsable_id, $message, $fk_user);
    }

    /**
     * Envoie une alerte interne pour une anomalie de pointage.
     * Seule SORTIE_MANQUANTE est gérée ici (RETARD est géré par sendRetardAlert).
     *
     * @param  int    $fk_user      ID utilisateur
     * @param  string $type         Type de pointage
     * @param  string $section      Section
     * @param  string $anomaly_type Type d'anomalie
     * @param  int    $now          Timestamp
     * @return void
     */
    private function sendAnomalyAlert($fk_user, $type, $section, $anomaly_type, $now)
    {
        global $conf;

        $responsable_id = getDolGlobalInt('DOLIPOINTAGE_RESPONSABLE_ID', 1);
        if (!$responsable_id || $anomaly_type === 'RETARD') {
            return;
        }

        $sql = "SELECT firstname, lastname FROM " . MAIN_DB_PREFIX . "user WHERE rowid = " . (int) $fk_user;
        $res = $this->db->query($sql);
        $nom = 'Employé #' . $fk_user;
        if ($res && $this->db->num_rows($res) > 0) {
            $obj = $this->db->fetch_object($res);
            $nom = trim($obj->firstname . ' ' . $obj->lastname);
            $this->db->free($res);
        }

        $labels = [
            'SORTIE_MANQUANTE' => 'Sortie manquante',
        ];
        $label   = $labels[$anomaly_type] ?? $anomaly_type;
        $message = '[DOLIPOINTAGE] Anomalie — ' . $nom . ' — ' . $label
            . ' (' . dol_print_date($now, 'dayhour') . ')';

        $this->createInternalMessage($responsable_id, $message, $fk_user);
    }

    /**
     * Fragment SQL « événements rattachés à la journée $date ».
     *
     * Les anomalies SORTIE_MANQUANTE sont enregistrées SANS horodatage
     * (pointage_dt = NULL) : il n'y a pas d'heure de sortie à inventer, et une
     * heure inventée serait appariée à l'entrée par getJourneeCalcul(), donc
     * comptée en heures travaillées.
     *
     * Or DATE(NULL) vaut NULL, et « NULL = '2026-08-23' » n'est pas vrai : un
     * filtre portant sur le seul pointage_dt rend ces lignes invisibles à la
     * requête chargée de les retrouver. C'est ce qui faisait recréer
     * l'anomalie — et repartir une alerte — à CHAQUE badge, et bloquait
     * getNextExpected() sur « Entrée — Après-midi » jusqu'à la fin du jour.
     *
     * Le rattachement de secours passe par date_creation. Il tient tant que
     * l'anomalie est créée le jour même : c'est le cas des deux appelants
     * (getNextExpected et le contrôle du soir). Le jour où il faudra créer une
     * anomalie pour une date passée, ajouter une colonne `jour DATE NOT NULL`
     * alimentée à l'insertion — elle réglerait au passage le parcours complet
     * de table imposé par DATE(pointage_dt), qui rend l'index inutilisable.
     *
     * @param  string $date   Date 'Y-m-d'
     * @param  string $prefix Alias de table suivi du point ('e.'), ou ''
     * @return string         Fragment SQL, déjà parenthésé
     */
    private function sqlFiltreJour($date, $prefix = '')
    {
        $d = $this->db->escape($date);

        return "(DATE(" . $prefix . "pointage_dt) = '" . $d . "'"
            . " OR (" . $prefix . "pointage_dt IS NULL"
            . " AND DATE(" . $prefix . "date_creation) = '" . $d . "'))";
    }

    /**
     * Crée une anomalie SORTIE_MANQUANTE en base pour une section donnée.
     * Appelée quand getNextExpected() saute une section dont la sortie manque,
     * et par le contrôle du soir checkAllSortiesManquantes().
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $section  Section concernée ('MATIN', 'APREM' ou 'UNIQUE')
     * @param  string $date     Date 'Y-m-d'
     * @return bool             true si l'anomalie vient d'être créée,
     *                          false si elle existait déjà
     */
    public function createSortieManquante($fk_user, $section, $date)
    {
        global $conf;

        // Vérifier qu'une anomalie SORTIE_MANQUANTE n'existe pas déjà pour ce
        // jour/section. Le filtre passe par sqlFiltreJour() : la ligne
        // recherchée n'a JAMAIS d'horodatage, un test sur le seul pointage_dt
        // ne la trouverait donc jamais et l'anomalie serait recréée à chaque
        // appel, avec une alerte au responsable à chaque fois.
        $sql_check = "SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND section = '" . $this->db->escape($section) . "'"
            . " AND " . $this->sqlFiltreJour($date)
            . " AND anomaly_type = 'SORTIE_MANQUANTE'"
            . " AND corrected = 0"
            . " AND deleted = 0";

        $res = $this->db->query($sql_check);
        if ($res) {
            $obj = $this->db->fetch_object($res);
            $this->db->free($res);
            if ((int) $obj->nb > 0) return false; // Déjà enregistrée
        }

        // Enregistrement de l'anomalie
        $now = dol_now();
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_events"
            . " (entity, fk_user, pointage_dt, type_pointage, section,"
            . "  ip_address, is_anomaly, anomaly_type, corrected, date_creation)"
            . " VALUES ("
            . (int) $conf->entity . ","
            . (int) $fk_user . ","
            . "NULL,"
            . "'OUT',"
            . "'" . $this->db->escape($section) . "',"
            . "'system_auto',"
            . "1,"
            . "'SORTIE_MANQUANTE',"
            . "0,"
            . "'" . $this->db->idate($now) . "'"
            . ")";

        if (!$this->db->query($sql)) {
            $this->error = $this->db->lasterror();
            return false;
        }

        // Alerte interne Dolibarr — uniquement sur une anomalie réellement
        // créée, jamais sur une anomalie déjà connue.
        $this->sendAnomalyAlert($fk_user, 'OUT', $section, 'SORTIE_MANQUANTE', $now);

        return true;
    }

    /**
     * Crée l'événement d'agenda qui accompagne une alerte (retard, sortie
     * manquante).
     *
     * RÉÉCRIT LE 22/10/2026, APRÈS LA MONTÉE EN DOLIBARR 24.0.2.
     *
     * Cette méthode écrivait dans `llx_actioncomm` par un INSERT littéral, avec
     * dix-huit noms de colonnes figés dans le module. Elle date du tout premier
     * commit — c'est un héritage, jamais retouché depuis. Le 22/10, la montée en
     * 24.0.2 l'a cassée :
     *
     *     DB_ERROR_NOSUCHFIELD Unknown column 'durationp_sec' in 'INSERT INTO'
     *
     * Et le relevé du schéma 24 montre que **trois** colonnes ont disparu, pas
     * une : `durationp_sec`, `fk_user_done` et `note`. Retirer la première
     * aurait fait échouer la requête sur la deuxième, puis sur la troisième.
     *
     * ON PASSE DONC PAR L'OBJET DU CŒUR, qui connaît son propre schéma. Le
     * module cesse de nommer des colonnes qu'il ne maîtrise pas, et la prochaine
     * montée de version ne le concernera plus.
     *
     * SÉMANTIQUE CONSERVÉE À L'IDENTIQUE :
     *   - auteur de l'événement  = le salarié concerné (comme `fk_user_author`) ;
     *   - propriétaire           = le responsable désigné (comme `fk_user_action`) ;
     *   - libellé et note        = le message d'alerte ;
     *   - avancement             = 100 %, type AC_OTH_AUTO.
     * `fk_user_done` n'est pas remplacé : la colonne n'existe plus, et elle
     * valait déjà le propriétaire.
     *
     * NON BLOQUANT, ET C'EST LA RÈGLE DEPUIS L'ORIGINE : si l'agenda refuse,
     * on le journalise et on continue. Le pointage est déjà enregistré, et
     * l'e-mail comme le Telegram partent par un autre chemin. C'est ce qui a
     * fait qu'entre le 22/10 et ce correctif, aucune heure n'a été perdue —
     * seule la trace d'agenda manquait.
     *
     * @param  int    $to_user_id  Destinataire : le responsable désigné
     * @param  string $message     Texte de l'alerte
     * @param  int    $fk_user_src Salarié concerné
     * @return void
     */
    private function createInternalMessage($to_user_id, $message, $fk_user_src)
    {
        global $conf, $user;

        $to_user_id = (int) $to_user_id;
        if ($to_user_id <= 0) {
            return;
        }

        require_once DOL_DOCUMENT_ROOT . '/comm/action/class/actioncomm.class.php';
        require_once DOL_DOCUMENT_ROOT . '/user/class/user.class.php';

        // L'AUTEUR, dans l'ordre de préférence : le salarié concerné — c'est ce
        // que faisait l'ancien INSERT —, puis l'utilisateur connecté, puis le
        // responsable. Ni le cron ni l'API de la pointeuse n'ont d'utilisateur
        // connecté : sans ce repli, create() n'aurait personne à qui attribuer
        // l'événement.
        $auteur = null;
        foreach ([(int) $fk_user_src, $to_user_id] as $candidat) {
            if ($candidat > 0) {
                $u = new User($this->db);
                if ($u->fetch($candidat) > 0) {
                    $auteur = $u;
                    break;
                }
            }
        }
        if ($auteur === null && is_object($user) && !empty($user->id)) {
            $auteur = $user;
        }
        if ($auteur === null) {
            dol_syslog('DoliPointage : aucun auteur utilisable pour l\'événement d\'agenda'
                . ' (salarié=' . (int) $fk_user_src . ', responsable=' . $to_user_id . ')', LOG_WARNING);
            return;
        }

        $evt = new ActionComm($this->db);
        $evt->type_code    = 'AC_OTH_AUTO';
        // Le libellé est borné : la colonne ne tient pas un message entier, et
        // le texte complet reste dans la note.
        $evt->label        = dol_trunc($message, 250);
        $evt->note_private = $message;
        $evt->datep        = dol_now();
        $evt->datef        = dol_now();
        $evt->percentage   = 100;
        $evt->userownerid  = $to_user_id;
        $evt->entity       = $conf->entity;

        $res = $evt->create($auteur);
        if ($res <= 0) {
            // On ne bloque pas : le pointage est déjà enregistré, et l'alerte
            // part par e-mail et par Telegram.
            dol_syslog('DoliPointage : événement d\'agenda non créé — '
                . ($evt->error ?: implode(', ', (array) $evt->errors)), LOG_WARNING);
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // TRAVAIL PLANIFIÉ — CONTRÔLE DE FIN DE JOURNÉE
    // ─────────────────────────────────────────────────────────────────

    /**
     * Point d'entrée du travail planifié Dolibarr.
     *
     * Enchaîne le contrôle des sorties manquantes et l'envoi de l'alerte au
     * chef d'atelier. Remplace l'automate externe qui interrogeait
     * api_manquants.php : le calcul, l'enregistrement des anomalies et
     * l'expédition du message vivent désormais au même endroit, et le jeton
     * Telegram ne sort plus du serveur.
     *
     * Convention Dolibarr pour les crons : retourne 0 si tout va bien, un
     * entier positif sinon, et renseigne $this->output (colonne « Dernier
     * retour » de la fiche du travail) ainsi que $this->error.
     *
     * @return int 0 si OK, >0 si erreur
     */
    public function cronControleSoir()
    {
        global $conf;

        $this->output = '';
        $this->error  = '';

        // Le passage précédent, lu AVANT d'écrire celui-ci : c'est la seule
        // occasion de constater notre propre trou. Si la tâche est restée
        // muette une semaine, personne ne l'apprendra jamais autrement — le
        // registre des travaux planifiés ne voit pas ces passages (4.30).
        dol_include_once('/dolipointage/lib/dolipointage.lib.php');
        $precedent = dolipointage_etat_controle_lire($this->db);
        $trou      = '';
        if (!empty($precedent['dt'])) {
            $ts_prec = strtotime($precedent['dt']);
            $jours   = $ts_prec ? (int) floor((dol_now() - $ts_prec) / 86400) : 0;
            if ($jours >= 2) {
                $trou = ' Reprise après ' . $jours . ' jours sans passage.';
            }
        }

        // B-03 — OÙ REPREND LE COMPTE DES REFUS : au dernier refus déjà signalé,
        // retenu dans l'état ; à défaut, à l'heure du passage précédent. Lu ici,
        // avant le retour anticipé, parce qu'un passage en échec n'a rien signalé
        // et doit recopier ce repère tel quel.
        $refus_deja = '';
        if (!empty($precedent['refus_jusqua'])) {
            $refus_deja = (string) $precedent['refus_jusqua'];
        } elseif (!empty($precedent['dt'])) {
            $refus_deja = (string) $precedent['dt'];
        }

        $jour = date('Y-m-d');
        $nb   = $this->checkAllSortiesManquantes();

        if ($nb < 0) {
            $this->error  = 'Contrôle des sorties manquantes en échec : ' . $this->error;
            $this->output = $this->error . $trou;
            dolipointage_etat_controle_ecrire($this->db, [
                'dt'        => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'),
                'resultat'  => 'echec',
                'envoi'     => false,
                'manquants' => 0,
                'message'   => $this->error,
                'refus_jusqua' => $refus_deja,
            ]);
            return 1;
        }

        // Toutes les anomalies du jour, y compris celles déjà constatées par la
        // pointeuse en cours de journée : l'alerte doit refléter l'état réel du
        // soir, pas les seules lignes créées à l'instant.
        $manquants = $this->listerSortiesManquantes($jour);

        // LES JOURNÉES NON PRÉVUES DU JOUR — seconde raison de parler.
        //
        // Le signalement existe déjà sur deux écrans : la ligne rouge de la
        // liste, et le bandeau du tableau de bord. Les deux supposent que
        // quelqu'un ouvre un écran. Un samedi matin, personne n'en ouvre — et
        // c'est justement le jour où quelqu'un badge hors planning.
        //
        // NULL et non la liste des employés : ce message doit nommer quiconque
        // a badgé hors planning, même une personne que tel ou tel écran
        // n'affiche pas. Les exclusions (hors périmètre, sans planning) sont
        // dans journeeNonPrevue() et s'appliquent quand même.
        //
        // Fenêtre d'un jour : le message du soir parle du soir. Le rattrapage
        // sur plusieurs jours est un autre sujet — voir D-10.
        $hors_planning = $this->journeesNonPrevuesRecentes(null, 1);

        // B-02 — les sessions qui enjambent la pause. C'est ce qui remplace le
        // saut retiré du badgeage : l'oubli de midi ne fabrique plus une sortie,
        // il se signale ici, le soir, quand la journée est finie et qu'il n'y a
        // plus rien à deviner.
        $cheval = $this->sessionsAChevalRecentes(null, 1);

        // B-03 — les badges refusés faute de délai DEPUIS LE PASSAGE PRÉCÉDENT.
        //
        // Pas « aujourd'hui » : un refus fait après le passage de 20:00
        // appartient à sa journée, mais le contrôle du lendemain filtrait sur
        // le lendemain — il n'était signalé nulle part. Décision du 10/09/2026.
        //
        // Le repère est le dernier refus déjà signalé et non l'heure du passage
        // précédent : un refus tombé pendant les quelques secondes de ce
        // passage, ou avant un passage en échec, tomberait sinon entre deux
        // comptes. Les dates sont écrites au même format, '%Y-%m-%d %H:%M:%S',
        // donc l'ordre des chaînes est celui du temps.
        //
        // La trace existe pour répondre à « est-ce que ça arrive, et à qui » ;
        // sans ce rappel elle ne serait lue par personne, et un état que
        // personne ne lit ne vaut pas mieux que pas d'état — c'est D-04.
        dol_include_once('/dolipointage/lib/dolipointage.lib.php');
        $liste_refus = dolipointage_refus_delai_lire($this->db);
        $refus_jour  = [];
        foreach ($liste_refus as $r_del) {
            if ($refus_deja === '' || strcmp((string) $r_del['dt'], $refus_deja) > 0) {
                $refus_jour[] = $r_del;
            }
        }

        // LA LISTE NE GARDE QUE LES DERNIERS. Pleine, et sans une seule entrée
        // déjà signalée, elle a pu perdre par le bas des refus jamais comptés :
        // le nombre est alors un minimum, et le message doit le dire.
        $refus_sature = (count($liste_refus) >= DOLIPOINTAGE_REFUS_DELAI_MAX
            && count($refus_jour) === count($liste_refus));
        $refus_nb_txt = count($refus_jour) . ($refus_sature ? ' ou plus' : '');

        // Le repère du prochain passage : le plus récent des refus signalés ce
        // soir — la liste est tenue du plus récent au plus ancien — sinon
        // l'ancien, recopié.
        $refus_jusqua = !empty($refus_jour) ? (string) $refus_jour[0]['dt'] : $refus_deja;

        // LOT B — LES JOURNÉES DU MOIS ENCORE À RÉGULARISER (décision du
        // 21/09/2026). Répétées chaque soir tant qu'elles ne sont pas corrigées :
        // c'est ce qui manquait pour que rien ne parte en paie sans avoir été vu.
        //
        // Du 1er du mois précédent tant qu'il est encore ouvert (jusqu'au 5),
        // sinon du 1er du mois en cours, et JUSQU'À HIER : le jour même relève
        // déjà de la rubrique « Sorties manquantes » ci-dessus.
        $ar_prec  = date('Y-m-01', strtotime('first day of last month', dol_now()));
        $ar_debut = dolipointage_mois_ouvert($ar_prec) ? $ar_prec : date('Y-m-01', dol_now());
        $ar_fin   = date('Y-m-d', strtotime($jour . ' -1 day'));
        $a_regul  = $this->journeesARegulariser($ar_debut, $ar_fin);

        if (empty($manquants) && empty($hors_planning) && empty($cheval) && empty($refus_jour)
            && empty($a_regul['journees'])) {
            $this->output = 'Rien à signaler le ' . dol_print_date(dol_now(), 'day')
                . ' — ni sortie manquante, ni pointage hors planning, ni session'
                . ' à cheval sur la pause, ni journée du mois à régulariser.'
                . ' Aucune alerte envoyée.' . $trou;
            // ON ENREGISTRE MÊME QUAND IL N'Y A RIEN À DIRE. C'est le passage
            // qui compte, pas l'envoi : sans cette ligne, six soirs calmes
            // laisseraient croire que le contrôle est arrêté depuis six jours.
            dolipointage_etat_controle_ecrire($this->db, [
                'dt'        => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'),
                'resultat'  => 'rien',
                'envoi'     => false,
                'manquants' => 0,
                'hors_plan' => 0,
                'cheval'    => 0,
                'refus'     => 0,
                'refus_jusqua' => $refus_jusqua,
                'a_regulariser' => 0,
            ]);
            return 0;
        }

        $libelles = ['UNIQUE' => 'journée', 'MATIN' => 'matin', 'APREM' => 'après-midi'];
        $societe  = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Atelier');

        $lignes = [];
        foreach ($manquants as $m) {
            $nom = trim($m['nom']) ?: ('Employé #' . $m['fk_user']);
            $lignes[] = '• ' . $nom . ' — ' . ($libelles[$m['section']] ?? $m['section']);
        }

        $lignes_hp = [];
        foreach ($hors_planning as $hp) {
            $lignes_hp[] = '• ' . $hp['nom'] . ' — journée ' . $hp['complement'];
        }

        // DEUX SECTIONS, ET LE SUJET DIT CE QU'IL Y A DEDANS.
        //
        // Quand seules les sorties manquantes sont là, le sujet ne bouge pas
        // d'un caractère : le client a six mois de messages sous ce libellé, et
        // peut-être une règle de tri dessus. On ne le change que lorsque le
        // contenu change vraiment.
        $jour_txt = dol_print_date(dol_now(), 'day');
        $blocs    = [];

        if (!empty($lignes)) {
            $blocs[] = 'Sorties manquantes :' . "\n" . implode("\n", $lignes) . "\n"
                . count($lignes) . ' pointage' . (count($lignes) > 1 ? 's' : '') . ' à régulariser.';
        }
        if (!empty($lignes_hp)) {
            // La dernière phrase est la règle du client, pas une politesse :
            // on accepte le pointage. Sans elle, une liste de noms sous un
            // titre d'alerte se lit comme une liste de fautes.
            $blocs[] = 'Pointages un jour non prévu :' . "\n" . implode("\n", $lignes_hp) . "\n"
                . 'Les heures sont comptées normalement. À vous de dire si la journée était justifiée.';
        }

        $lignes_ch = [];
        foreach ($cheval as $ch) {
            $lignes_ch[] = '• ' . $ch['nom'];
        }
        if (!empty($lignes_ch)) {
            $blocs[] = 'Sessions à cheval sur la pause :' . "\n" . implode("\n", $lignes_ch) . "\n"
                . 'Une entrée et sa sortie encadrent la coupure du midi. Soit la journée a été '
                . 'travaillée sans interruption, soit un badgeage de midi manque.';
        }

        if (!empty($refus_jour)) {
            $blocs[] = 'Badges refusés depuis le contrôle précédent : ' . $refus_nb_txt
                . ' — deuxième présentation trop rapprochée.' . "\n"
                . 'Aucune heure perdue : le premier badge avait été enregistré.'
                . ($refus_sature
                    ? "\n" . 'La trace ne conserve que les ' . DOLIPOINTAGE_REFUS_DELAI_MAX
                        . ' derniers : il y en a peut-être eu davantage.'
                    : '');
        }

        // LOT B — la rubrique des journées à régulariser, RÉÉCRITE le
        // 24/09/2026 après le test de volume.
        //
        // CE QUI NE MARCHAIT PAS. Une ligne par journée plafonnée à 40, plus un
        // bloc collectif SANS PLAFOND : sur une instance où personne ne badge,
        // le message a fait 63 lignes, dont 17 collectives. Il n'était pas
        // tronqué par Telegram — il était simplement illisible, et un message
        // qu'on ne lit pas ne vaut pas mieux qu'une absence de message.
        //
        // LA RÈGLE. Le message tient en au plus ~17 lignes, quel que soit le
        // nombre d'anomalies :
        //   - jusqu'à 12 journées, le détail, une ligne chacune ;
        //   - au-delà, un RÉSUMÉ PAR SALARIÉ : son compte, sa journée la PLUS
        //     ANCIENNE — c'est l'urgence avant la clôture du mois, pas l'ordre
        //     du tri — et ses comptes PAR NATURE, parce que saisir une heure et
        //     supprimer une ligne ne sont pas le même geste ;
        //   - le collectif : au plus 3 jours nommés, sinon une seule phrase.
        //
        // POURQUOI 12. Ce n'est pas qu'une affaire de lisibilité : en
        // production, 12 journées à régulariser, c'est DÉJÀ anormal — septembre
        // entier en comptait 4 ou 5. La bascule en résumé est donc elle-même un
        // signal, et le lecteur qui la voit sait qu'il se passe autre chose.
        $lignes_ar = [];
        if (!empty($a_regul['journees'])) {
            $ar_nb    = count($a_regul['journees']);
            $ar_seuil = 12;

            // Le collectif d'abord : même rendu dans les deux modes, borné.
            $ar_jours_col = [];
            foreach ($a_regul['collectif'] as $ar_jour => $ar_c) {
                if (($ar_c['sans'] ?? 0) >= 2) {
                    $ar_jours_col[$ar_jour] = ['sans' => (int) $ar_c['sans'], 'pl' => (int) ($ar_c['planifies'] ?? 0)];
                }
            }
            $collectif = [];
            if (count($ar_jours_col) > 0 && count($ar_jours_col) <= 3) {
                foreach ($ar_jours_col as $ar_jour => $ar_c) {   // déjà triés par date
                    $collectif[] = 'Le ' . dolipointage_jour_court($ar_jour)
                        . ' ' . dol_print_date(strtotime($ar_jour), 'day') . ' : '
                        . $ar_c['sans'] . ' salariés planifiés sur ' . $ar_c['pl'] . ' sans aucun badge.';
                }
            } elseif (count($ar_jours_col) > 3) {
                // Au-delà de trois jours, ce n'est plus un incident, c'est un
                // état : une phrase le dit mieux qu'une liste. Les trois plus
                // touchés suffisent à savoir où regarder.
                $ar_tri = $ar_jours_col;
                uasort($ar_tri, function ($a, $b) { return $b['sans'] - $a['sans']; });
                $ar_top = [];
                foreach (array_slice($ar_tri, 0, 3, true) as $ar_jour => $ar_c) {
                    $ar_top[] = dol_print_date(strtotime($ar_jour), '%d/%m') . ' (' . $ar_c['sans'] . ' sur ' . $ar_c['pl'] . ')';
                }
                $collectif[] = 'Plusieurs salariés sans aucun badge le même jour : '
                    . count($ar_jours_col) . ' jours, les plus touchés étant les ' . implode(', ', $ar_top) . '.';
            }

            if ($ar_nb <= $ar_seuil) {
                foreach ($a_regul['journees'] as $ar) {
                    $lignes_ar[] = '• ' . $ar['nom'] . ' — ' . dolipointage_jour_court($ar['date'])
                        . ' ' . dol_print_date(strtotime($ar['date']), 'day')
                        . ' — ' . implode(', ', $ar['natures']);
                }
                $ar_entete = 'Anomalies du mois encore à régulariser :';
            } else {
                // Regroupement par salarié : compte, date la plus ancienne (les
                // journées sont déjà triées par date), comptes par nature.
                $ar_par_sal = [];
                foreach ($a_regul['journees'] as $ar) {
                    $k = (int) $ar['fk_user'];
                    if (!isset($ar_par_sal[$k])) {
                        $ar_par_sal[$k] = ['nom' => $ar['nom'], 'nb' => 0, 'plus_ancienne' => $ar['date'], 'types' => []];
                    }
                    $ar_par_sal[$k]['nb']++;
                    foreach ($ar['types'] as $t) {
                        $ar_par_sal[$k]['types'][$t] = ($ar_par_sal[$k]['types'][$t] ?? 0) + 1;
                    }
                }
                $ar_lib = [
                    'sortie_manquante' => ['sortie manquante', 'sorties manquantes'],
                    'session_ouverte'  => ['session sans sortie', 'sessions sans sortie'],
                    'sortie_orpheline' => ['sortie sans entrée', 'sorties sans entrée'],
                    'sans_badge'       => ['sans badge', 'sans badge'],
                ];
                foreach ($ar_par_sal as $ar_s) {
                    $det = [];
                    foreach ($ar_lib as $t => $mots) {
                        if (!empty($ar_s['types'][$t])) {
                            $n = (int) $ar_s['types'][$t];
                            $det[] = $n . ' ' . ($n > 1 ? $mots[1] : $mots[0]);
                        }
                    }
                    $lignes_ar[] = '• ' . $ar_s['nom'] . ' — ' . $ar_s['nb'] . ' journée' . ($ar_s['nb'] > 1 ? 's' : '')
                        . ', la plus ancienne le ' . dol_print_date(strtotime($ar_s['plus_ancienne']), '%d/%m')
                        . (!empty($det) ? ' : ' . implode(', ', $det) . '.' : '.');
                }
                $ar_entete = 'Anomalies du mois encore à régulariser — ' . $ar_nb . ' journées, '
                    . count($ar_par_sal) . ' salarié' . (count($ar_par_sal) > 1 ? 's' : '') . ', du '
                    . dol_print_date(strtotime($ar_debut), '%d/%m') . ' au '
                    . dol_print_date(strtotime($ar_fin), '%d/%m') . '.';
            }

            // LE RENVOI EST VÉRIFIÉ, et c'est la condition pour l'écrire : le
            // récapitulatif mensuel affiche un statut PAR JOUR — « Absent »,
            // « Congé », « Repos » — et non un simple total. Il est par
            // salarié, ce que la phrase dit, sinon on enverrait chercher une
            // vue d'ensemble qui n'existe pas.
            $blocs[] = $ar_entete . "\n" . implode("\n", $lignes_ar)
                . (!empty($collectif) ? "\n" . implode("\n", $collectif) : '') . "\n"
                . $ar_nb . ' journée' . ($ar_nb > 1 ? 's' : '')
                . ' à régulariser : « Corriger » dans la liste des pointages, ou « + Ajouter un'
                . ' pointage » pour une journée sans badge.'
                . ($ar_nb > $ar_seuil ? ' Détail jour par jour : Dolipointage → Récapitulatif mensuel, salarié par salarié.' : '');
        }

        // LE SUJET NOMME LE CONTENU QUAND IL N'Y EN A QU'UN, et reste
        // « Contrôle du soir » dès qu'il y en a plusieurs. Un soir de sorties
        // manquantes seules garde son libellé au caractère près — le client a
        // des mois de messages sous celui-là, et peut-être une règle de tri.
        $sortes = 0;
        if (!empty($lignes))    { $sortes++; }
        if (!empty($lignes_hp)) { $sortes++; }
        if (!empty($lignes_ch)) { $sortes++; }
        if (!empty($refus_jour)) { $sortes++; }
        if (!empty($lignes_ar)) { $sortes++; }

        if ($sortes === 1 && !empty($lignes)) {
            $titre = 'Sorties manquantes du ' . $jour_txt;
        } elseif ($sortes === 1 && !empty($lignes_hp)) {
            $titre = 'Pointages hors planning du ' . $jour_txt;
        } elseif ($sortes === 1 && !empty($lignes_ch)) {
            $titre = 'Sessions à cheval sur la pause du ' . $jour_txt;
        } elseif ($sortes === 1 && !empty($refus_jour)) {
            $titre = 'Badges refusés du ' . $jour_txt;
        } elseif ($sortes === 1) {
            $titre = 'Anomalies à régulariser au ' . $jour_txt;
        } else {
            $titre = 'Contrôle du soir du ' . $jour_txt;
        }

        $message = '[' . $societe . '] ' . $titre . "\n\n" . implode("\n\n", $blocs);

        // Deux canaux, dans cet ordre de priorité : l'e-mail, qui ne demande
        // aucune configuration supplémentaire puisque Dolibarr sait déjà
        // envoyer, et Telegram, qui apporte la notification immédiate sur le
        // téléphone quand il est configuré. Le contrôle ne dépend plus d'un
        // canal unique : si l'un tombe, l'autre passe.
        $sujet = '[' . $societe . '] ' . $titre;
        $mail  = $this->envoyerEmail($sujet, $message);
        $tg    = $this->envoyerTelegram($message);

        // Le résumé est ce qu'on lit dans le journal des travaux planifiés :
        // il ne doit pas annoncer « 0 sortie manquante » un soir où le message
        // est parti pour une tout autre raison.
        $resume = '';
        if (!empty($lignes)) {
            $resume .= count($lignes) . ' sortie(s) manquante(s), dont ' . (int) $nb
                . ' constatée(s) par ce contrôle. ';
        }
        if (!empty($lignes_hp)) {
            $resume .= count($lignes_hp) . ' pointage(s) hors planning. ';
        }
        if (!empty($lignes_ch)) {
            $resume .= count($lignes_ch) . ' session(s) à cheval sur la pause. ';
        }
        if (!empty($refus_jour)) {
            $resume .= $refus_nb_txt . ' badge(s) refusé(s) pour délai. ';
        }
        if (!empty($a_regul['journees'])) {
            $resume .= count($a_regul['journees']) . ' journée(s) du mois à régulariser. ';
        }
        $canaux  = [];
        $canaux[] = ($mail === true)
            ? 'e-mail envoyé à ' . ($this->adresseAlerte() ?: '?')
            : ('e-mail NON envoyé (' . $mail . ')');
        $canaux[] = ($tg   === true) ? 'Telegram envoyé' : ('Telegram non envoyé (' . $tg . ')');

        $this->output = $resume . implode(' — ', $canaux) . '.' . $trou;

        // L'état du passage, avec le sort de CHAQUE canal. C'est lui que le
        // tableau de bord lit pour dire « n'a pas pu envoyer sur Telegram » :
        // le travail se déclare réussi dès qu'un canal passe, et sans cette
        // ligne l'échec de l'autre ne se voit nulle part (4.23). Le 23/08,
        // Telegram a répondu « chat not found » et personne ne l'a su pendant
        // dix jours.
        dolipointage_etat_controle_ecrire($this->db, [
            'dt'        => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'),
            'resultat'  => ($mail === true || $tg === true) ? 'envoye' : 'aucun_canal',
            'envoi'     => true,
            'manquants' => count($lignes),
            'hors_plan' => count($lignes_hp),
            'cheval'    => count($lignes_ch),
            'refus'     => count($refus_jour),
            'refus_sature' => $refus_sature,
            'a_regulariser' => count($a_regul['journees']),
            'refus_jusqua' => $refus_jusqua,
            'mail'      => ($mail === true) ? true : (string) $mail,
            'tg'        => ($tg   === true) ? true : (string) $tg,
        ]);

        // Un canal en échec ne fait pas échouer le travail, mais il ne doit
        // plus passer inaperçu : la supervision est prévenue, si une adresse
        // est renseignée. Elle ne reçoit QUE les incidents, et son message ne
        // porte aucun nom de salarié — voir avertirSupervision().
        if ($mail !== true || $tg !== true) {
            $this->avertirSupervision($mail, $tg,
                count($lignes) + count($lignes_hp) + count($lignes_ch) + count($refus_jour)
                + count($a_regul['journees']));
        }

        // Tant qu'un canal a fonctionné, la mission est remplie : inutile
        // d'afficher le travail en erreur tous les soirs parce que Telegram
        // n'est pas encore configuré.
        if ($mail === true || $tg === true) {
            return 0;
        }

        $this->error = $this->output;

        return 1;
    }

    /**
     * Salariés actifs du périmètre du pointage — lot B.
     *
     * Même définition que la pointeuse NFC et que l'ajout manuel : NULL ou 1 le
     * laisse dedans, seul un 0 explicite l'en sort.
     *
     * @return array [rowid => 'Prénom Nom']
     */
    private function salariesPerimetre()
    {
        global $conf;

        $out = [];
        $res = $this->db->query("SELECT u.rowid, u.firstname, u.lastname FROM " . MAIN_DB_PREFIX . "user u"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_user_config c"
            . "   ON c.fk_user = u.rowid AND c.entity = " . (int) $conf->entity
            . " WHERE u.statut = 1 AND u.employee = 1"
            . " AND u.entity IN (0, " . (int) $conf->entity . ")"
            . " AND (c.concerne_pointage IS NULL OR c.concerne_pointage <> 0)"
            . " ORDER BY u.lastname ASC, u.firstname ASC");
        if ($res) {
            while ($o = $this->db->fetch_object($res)) {
                $nom = trim($o->firstname . ' ' . $o->lastname);
                $out[(int) $o->rowid] = ($nom !== '') ? $nom : ('Employé #' . (int) $o->rowid);
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Les journées encore à régulariser sur une période — lot B, décidé le
     * 21/09/2026.
     *
     * POURQUOI. Le message du soir ne parlait que du soir. Une sortie oubliée
     * restait dans le mois sans que personne ne la rappelle, et un jour SANS
     * AUCUN BADGE — la pointeuse muette du 14/09 — n'était signalé nulle part :
     * aucune ligne, donc aucune anomalie. Le récapitulatif signé le compte comme
     * une absence, sans rien dire.
     *
     * CE QUI EN FAIT UNE JOURNÉE À RÉGULARISER, et rien d'autre :
     *   - une sortie manquante encore active ;
     *   - une session sans sortie ;
     *   - une sortie sans entrée ;
     *   - aucun badge un jour planifié : seulement pour un salarié qui a un VRAI
     *     planning (sinon les comptes au planning de repli sortiraient absents
     *     tous les jours ouvrés), hors congé enregistré, hors jour férié.
     *
     * Chaque salarié à partir de son premier pointage, comme le moteur ; un
     * salarié qui n'a jamais badgé part du premier pointage de l'entreprise
     * (premierEvenement() fait ce repli) : avant, le module ne mesurait rien.
     *
     * S'appuie sur les SESSIONS (getJourneeCalcul), pas seulement sur les
     * sorties manquantes : une journée corrigée à moitié peut garder une
     * session ouverte sans anomalie, ou l'inverse.
     *
     * @param  string $debut 'Y-m-d'
     * @param  string $fin   'Y-m-d', inclus
     * @return array         ['journees' => [['fk_user','nom','date','natures'[]]],
     *                        'collectif' => ['Y-m-d' => ['planifies' => n, 'sans' => n]]]
     */
    public function journeesARegulariser($debut, $fin)
    {
        global $conf;

        dol_include_once('/dolipointage/lib/dolipointage.lib.php');

        $out = ['journees' => [], 'collectif' => []];
        if ($debut === '' || $fin === '' || $fin < $debut) {
            return $out;
        }

        $lib_sec = ['UNIQUE' => 'journée', 'MATIN' => 'matin', 'APREM' => 'après-midi'];

        // Les sorties manquantes actives de la période, en une requête. Elles
        // n'ont pas d'horodatage : leur date de création les situe.
        $fantomes = [];
        $res = $this->db->query("SELECT fk_user, DATE(date_creation) AS jour, section"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE entity = " . (int) $conf->entity
            . " AND anomaly_type = 'SORTIE_MANQUANTE' AND corrected = 0 AND deleted = 0"
            . " AND pointage_dt IS NULL"
            . " AND DATE(date_creation) BETWEEN '" . $this->db->escape($debut) . "'"
            . " AND '" . $this->db->escape($fin) . "'");
        if ($res) {
            while ($o = $this->db->fetch_object($res)) {
                $fantomes[(int) $o->fk_user][$o->jour][] = $o->section;
            }
            $this->db->free($res);
        }

        foreach ($this->salariesPerimetre() as $uid => $nom) {
            $premier = $this->premierEvenement($uid);
            if ($premier === false) {
                continue;   // aucun pointage dans la base : rien n'est mesuré
            }

            $jour = ($premier > $debut) ? $premier : $debut;
            while ($jour <= $fin) {
                $calc    = $this->getJourneeCalcul($uid, $jour);
                $natures = [];
                // Le libellé est pour l'œil, le type est pour le compte : le
                // résumé par salarié doit dire « 2 sorties manquantes », ce que
                // des phrases françaises ne permettent pas d'additionner.
                $types   = [];

                if (!empty($fantomes[$uid][$jour])) {
                    foreach (array_unique($fantomes[$uid][$jour]) as $sec) {
                        $natures[] = 'sortie manquante (' . ($lib_sec[$sec] ?? $sec) . ')';
                        $types[]   = 'sortie_manquante';
                    }
                }
                foreach ($calc['paires'] as $sec => $p) {
                    // Une session ouverte qui porte déjà sa sortie manquante n'est
                    // qu'une seule anomalie : ne pas la dire deux fois.
                    if ($p['IN'] !== null && $p['OUT'] === null
                        && !in_array($sec, $fantomes[$uid][$jour] ?? [], true)) {
                        $natures[] = 'session sans sortie (' . ($lib_sec[$sec] ?? $sec) . ')';
                        $types[]   = 'session_ouverte';
                    } elseif ($p['IN'] === null) {
                        $natures[] = 'sortie sans entrée (' . ($lib_sec[$sec] ?? $sec) . ')';
                        $types[]   = 'sortie_orpheline';
                    }
                }

                // LE JOUR CHÔMÉ, ET NON LE JOUR FÉRIÉ. Un 14 juillet que
                // l'atelier travaille est un jour ouvré : l'absence y garde
                // son sens, et le rappel doit la dire.
                $ferie   = dolipointage_ferie_chome($jour);
                $vrai_pl = ($calc['source'] === 'planning' && !empty($calc['planifie']));

                if ($vrai_pl && $calc['conge'] === null && !$ferie) {
                    $out['collectif'][$jour]['planifies'] = ($out['collectif'][$jour]['planifies'] ?? 0) + 1;
                }
                if (!empty($calc['absence']) && $vrai_pl && !$ferie) {
                    $natures[] = 'aucun badge un jour planifié';
                    $types[]   = 'sans_badge';
                    $out['collectif'][$jour]['sans'] = ($out['collectif'][$jour]['sans'] ?? 0) + 1;
                }

                if (!empty($natures)) {
                    $out['journees'][] = [
                        'fk_user' => (int) $uid,
                        'nom'     => $nom,
                        'date'    => $jour,
                        'natures' => array_values(array_unique($natures)),
                        'types'   => $types,
                    ];
                }

                $jour = date('Y-m-d', strtotime($jour . ' +1 day'));
            }
        }

        usort($out['journees'], function ($a, $b) {
            if ($a['date'] !== $b['date']) { return strcmp($a['date'], $b['date']); }
            return strcmp($a['nom'], $b['nom']);
        });

        // LE TRI DU COLLECTIF EST UNE PROPRIÉTÉ DE CETTE MÉTHODE, pas une
        // précaution de l'appelant. Les dates y sont insérées dans l'ordre où
        // CHAQUE SALARIÉ rencontre ses journées : le deuxième salarié ajoute
        // les siennes à la suite, pas à leur place. Le message du 24/09/2026
        // annonçait ainsi « le 22/09 », puis « le 16/09 », puis « le 23/09 ».
        ksort($out['collectif']);

        return $out;
    }

    /**
     * Alerte « pointeuse muette » — lot B, décidé le 21/09/2026.
     *
     * Le 14/09/2026, la pointeuse n'a appelé le serveur de la journée : aucun
     * badge, et personne ne l'a su avant midi. Le serveur, lui, répondait.
     *
     * LA RÈGLE. Un jour où au moins un salarié du périmètre est attendu — un vrai
     * planning, dans le SCÉNARIO APPLIQUÉ ce jour-là, un premier créneau qui
     * commence avant l'heure de l'alerte, pas de congé, pas de jour férié — et
     * qu'AUCUN badge n'est arrivé à cette heure-là (corrections et lignes
     * automatiques exclues) : un e-mail et un Telegram.
     *
     * UNE DÉCISION PAR JOUR. La tâche cron passe toutes les 15 minutes ; avant
     * l'heure réglée elle ne fait rien, après elle décide une fois — alerte ou
     * non — et l'écrit. Les passages suivants sortent sans rien faire ni rien
     * écrire : le journal reçoit au plus une ligne par jour.
     *
     * C'EST LE SCRIPT QUI RESPECTE L'HEURE, PAS LA LIGNE CRON. Changer l'heure
     * dans la configuration suffit — la leçon de DOLIPOINTAGE_HEURE_CRON, un
     * réglage qui ne changeait pas la tâche de l'hébergeur (constat 4.30).
     *
     * @return int 0 si rien à faire ou alerte partie par au moins un canal,
     *             1 si l'alerte n'a pu partir par aucun canal
     */
    /**
     * CONTRÔLE DE RATTRAPAGE DU MATIN — décision de Christophe DUCROS,
     * 14/11/2026.
     *
     * LE TROU QU'IL BOUCHE. Le contrôle du soir passe à 20:00 et ne regarde que
     * la journée du jour. Un badge arrivé après lui n'est donc vérifié par
     * personne : ni ce soir-là, puisqu'il est passé, ni le lendemain, puisque le
     * contrôle ne regarde pas la veille. Le 23/10/2026, Guillaume BRETIN a fini
     * à 21:01 — et cette journée, celle-là même qui porte les 55 minutes
     * au-delà de 43 h, n'a été contrôlée par aucun des deux dispositifs.
     *
     * C'EST UN RATTRAPAGE, PAS UN SECOND RAPPORT QUOTIDIEN. Le silence est le
     * cas normal : s'il n'y a rien à dire, il n'envoie rien et n'écrit rien.
     *
     * LE CRITÈRE EST LE rowid, et non une heure — voir
     * dolipointage_etat_controle_ecrire(), qui pose le repère.
     *
     * LA BORNE HAUTE EST CE QUI COMPTE, et non l'heure de lancement. Sans elle,
     * un salarié arrivé à 05:58 — Guillaume, le 08/08/2026, planning dégradé à
     * 06:00 — verrait son badge d'arrivée présenté comme un rattrapage, tous
     * les matins. Ne sont donc rapportés que les badges antérieurs à la borne
     * du jour, 05:00 par défaut : une heure de marge sur le plus matinal connu.
     * Un badge postérieur appartient à la journée qui commence, et c'est le
     * contrôle du soir qui le verra.
     *
     * CE QUE LA BORNE AUTORISE AU PASSAGE : une sortie à 00:10 sur une entrée
     * de la veille à 23:50 entre dans le rapport, sans cas particulier. Le
     * critère étant temporel et non calendaire, minuit n'est pas une frontière
     * — ce qui est heureux, le module n'en ayant aucune notion.
     *
     * @return int 0 si rien à faire ou complément parti par au moins un canal,
     *             1 si le complément n'a pu partir par aucun canal
     */
    public function controleRattrapage()
    {
        global $conf;

        $this->output = '';
        $this->error  = '';

        dol_include_once('/dolipointage/lib/dolipointage.lib.php');

        // Inactif par défaut : comme l'alerte muette, il ne sert que si la
        // tâche cron du matin existe, et l'interrupteur de l'écran doit dire
        // la même chose qu'une constante absente.
        if (!getDolGlobalInt('DOLIPOINTAGE_RATTRAPAGE_ACTIVE', 0)) {
            return 0;
        }

        $jour = dol_print_date(dol_now(), '%Y-%m-%d');
        $etat = dolipointage_etat_cle_lire($this->db, DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE);
        if (!empty($etat['jour']) && $etat['jour'] === $jour) {
            return 0;   // la décision du jour est déjà prise
        }

        $heure = substr(getDolGlobalString('DOLIPOINTAGE_RATTRAPAGE_HEURE', '06:00'), 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $heure)) { $heure = '06:00'; }
        if (dol_print_date(dol_now(), '%H:%M') < $heure) {
            return 0;   // trop tôt, et rien n'est écrit : on repassera
        }

        $dt_txt = dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S');

        // LE PREMIER MATIN, LE REPÈRE N'EXISTE PAS, et le contrôle SE TAIT.
        // Sans repère, « tout ce qui est arrivé depuis » voudrait dire « tout »,
        // et le premier complément rapporterait des mois de badges. La décision
        // est écrite quand même : ce silence est un passage, pas une panne.
        $soir = dolipointage_etat_controle_lire($this->db);
        if (empty($soir['dernier_rowid'])) {
            dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE,
                ['jour' => $jour, 'dt' => $dt_txt, 'resultat' => 'sans_repere']);
            $this->output = 'Aucun repère du contrôle du soir : rattrapage sans objet'
                . ' (normal au premier passage).';
            return 0;
        }

        $borne = substr(getDolGlobalString('DOLIPOINTAGE_RATTRAPAGE_BORNE', '05:00'), 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $borne)) { $borne = '05:00'; }

        // Les badges apparus depuis le passage du soir. Sont écartés : les
        // corrections à la main et les lignes posées par le contrôle lui-même
        // — un humain qui corrige une journée le sait déjà, et une sortie
        // manquante constatée n'est pas un badge reçu.
        $lignes = [];
        $sql = "SELECT e.rowid, e.fk_user, e.pointage_dt, e.type_pointage, e.section"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
            . " WHERE e.entity = " . (int) $conf->entity
            . " AND e.rowid > " . (int) $soir['dernier_rowid']
            . " AND e.pointage_dt IS NOT NULL"
            . " AND e.pointage_dt < '" . $this->db->escape($jour . ' ' . $borne . ':00') . "'"
            . " AND e.deleted = 0"
            . " AND COALESCE(e.ip_address, '') NOT IN ('correction_manuelle', 'system_auto')"
            . " ORDER BY e.pointage_dt ASC, e.rowid ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($o = $this->db->fetch_object($res)) {
                $lignes[] = [
                    'uid'     => (int) $o->fk_user,
                    'dt'      => (string) $o->pointage_dt,
                    'type'    => (string) $o->type_pointage,
                    'section' => (string) $o->section,
                ];
            }
            $this->db->free($res);
        }

        if (empty($lignes)) {
            dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE,
                ['jour' => $jour, 'dt' => $dt_txt, 'resultat' => 'rien',
                 'repere' => (int) $soir['dernier_rowid']]);
            $this->output = 'Rien n\'est arrivé après le contrôle du soir : aucun complément.';
            return 0;
        }

        // Regroupement par salarié puis par journée : c'est ainsi qu'on lit un
        // rapport, et c'est la journée qui est l'unité à régulariser.
        $noms = $this->salariesPerimetre();
        $par  = [];
        foreach ($lignes as $l) {
            $j = substr($l['dt'], 0, 10);
            $par[$l['uid']][$j][] = $l;
        }

        $lib_sec = ['UNIQUE' => 'journée', 'MATIN' => 'matin', 'APREM' => 'après-midi'];
        $blocs   = [];
        $nb_ouvertes = 0;
        foreach ($par as $uid => $jours) {
            foreach ($jours as $j => $evs) {
                $txt = [];
                foreach ($evs as $e) {
                    $txt[] = substr($e['dt'], 11, 5) . ' '
                        . ($e['type'] === 'IN' ? 'entrée' : 'sortie')
                        . ' ' . ($lib_sec[$e['section']] ?? $e['section']);
                }

                // L'ÉTAT DE LA JOURNÉE APRÈS CES BADGES, et non les badges
                // seuls : ce qui appelle une action, c'est une session restée
                // ouverte. Le moteur est la seule source de ce verdict.
                $calc   = $this->getJourneeCalcul($uid, $j);
                $ouvert = false;
                foreach ($calc['paires'] as $p) {
                    if ($p['IN'] !== null && $p['OUT'] === null) { $ouvert = true; }
                }
                if ($ouvert) { $nb_ouvertes++; }

                $blocs[] = '• ' . ($noms[$uid] ?? ('employé ' . $uid))
                    . ' — ' . dolipointage_jour_court($j) . ' ' . substr($j, 8, 2) . '/' . substr($j, 5, 2)
                    . ' : ' . implode(', ', $txt)
                    . ' — ' . dolipointage_format_duration((int) $calc['travaille']) . ' au total'
                    . ($ouvert ? ' — SESSION ENCORE OUVERTE' : '');
            }
        }

        $societe = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Atelier');
        $sujet   = '[' . $societe . '] Complément au rapport du soir — '
            . count($lignes) . ' badge' . (count($lignes) > 1 ? 's' : '')
            . ' arrivé' . (count($lignes) > 1 ? 's' : '') . ' après le contrôle';
        $message = $sujet . "\n\n"
            . 'Ces badges sont arrivés après le passage du contrôle du soir : il ne'
            . ' les a pas vus, et le rapport d\'hier ne les contenait pas.' . "\n\n"
            . implode("\n", $blocs) . "\n\n"
            . ($nb_ouvertes > 0
                ? 'Une session au moins est restée ouverte : elle se referme dans la liste'
                  . ' des pointages, avec « + Ajouter un pointage ».' . "\n"
                : 'Aucune session n\'est restée ouverte : ces journées sont complètes.' . "\n");

        $mail = $this->envoyerEmail($sujet, $message);
        $tg   = $this->envoyerTelegram($message);

        dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE, [
            'jour'     => $jour,
            'dt'       => $dt_txt,
            'resultat' => ($mail === true || $tg === true) ? 'complement' : 'complement_non_envoye',
            'repere'   => (int) $soir['dernier_rowid'],
            'badges'   => count($lignes),
            'journees' => count($blocs),
            'ouvertes' => $nb_ouvertes,
            'mail'     => ($mail === true) ? true : (string) $mail,
            'tg'       => ($tg   === true) ? true : (string) $tg,
        ]);

        $this->output = 'COMPLÉMENT : ' . count($lignes) . ' badge(s) sur '
            . count($blocs) . ' journée(s) arrivés après le contrôle du soir, '
            . $nb_ouvertes . ' session(s) encore ouverte(s) — '
            . (($mail === true) ? 'e-mail envoyé' : ('e-mail NON envoyé (' . $mail . ')')) . ' — '
            . (($tg === true) ? 'Telegram envoyé' : ('Telegram non envoyé (' . $tg . ')')) . '.';

        if ($mail !== true && $tg !== true) {
            $this->error = $this->output;
            return 1;
        }

        return 0;
    }

    public function controlePointeuseMuette()
    {
        global $conf;

        $this->output = '';
        $this->error  = '';

        dol_include_once('/dolipointage/lib/dolipointage.lib.php');

        // Inactive par défaut : elle ne sert que si la tâche cron existe, et
        // l'interrupteur de l'écran de configuration affiche « éteint » pour
        // une constante absente — les deux doivent dire la même chose.
        if (!getDolGlobalInt('DOLIPOINTAGE_MUETTE_ACTIVE', 0)) {
            return 0;
        }

        $jour  = dol_print_date(dol_now(), '%Y-%m-%d');
        $etat  = dolipointage_etat_cle_lire($this->db, DOLIPOINTAGE_CLE_ETAT_MUETTE);
        if (!empty($etat['jour']) && $etat['jour'] === $jour) {
            return 0;   // la décision du jour est déjà prise
        }

        // L'HEURE DÉPEND DU JOUR (décision de Christophe DUCROS, 24/09/2026) :
        // 10:00 en semaine, 09:00 le samedi, où l'atelier ouvre plus tôt et
        // ferme à midi. Une heure unique aurait alerté trop tard le samedi —
        // la moitié de la journée serait passée.
        $samedi = ((int) dol_print_date(dol_now(), '%w') === 6);
        $heure  = $samedi
            ? substr(getDolGlobalString('DOLIPOINTAGE_MUETTE_HEURE_SAMEDI', '09:00'), 0, 5)
            : substr(getDolGlobalString('DOLIPOINTAGE_MUETTE_HEURE', '10:00'), 0, 5);
        if (!preg_match('/^\d{2}:\d{2}$/', $heure)) {
            $heure = $samedi ? '09:00' : '10:00';
        }
        if (dol_print_date(dol_now(), '%H:%M') < $heure) {
            return 0;   // trop tôt
        }

        $dt_txt = dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S');

        // UN FÉRIÉ CHÔMÉ SEULEMENT. Si l'atelier travaille ce jour-là, le
        // silence de la pointeuse mérite la même alerte que n'importe quel
        // autre jour ouvré — c'est la raison d'être du réglage des jours
        // chômés, bien plus que l'affichage.
        if (dolipointage_ferie_chome($jour)) {
            dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_MUETTE,
                ['jour' => $jour, 'dt' => $dt_txt, 'resultat' => 'ferie']);
            $this->output = 'Jour férié chômé : pas de contrôle de la pointeuse.';
            return 0;
        }

        // Les salariés attendus avant l'heure de l'alerte, d'après le planning
        // APPLIQUÉ ce jour-là : getPlanningJour() choisit le scénario (individuel
        // avant global) et la version du planning en vigueur.
        $attendus = [];
        foreach ($this->salariesPerimetre() as $uid => $nom) {
            $pj = $this->getPlanningJour($uid, $jour);
            if ($pj['source'] !== 'planning' || empty($pj['creneaux'])) {
                continue;
            }
            if ($this->getCongeJour($uid, $jour) !== null) {
                continue;
            }
            if ((string) $pj['creneaux'][0]['debut'] >= $heure) {
                continue;   // attendu seulement plus tard dans la journée
            }
            $attendus[] = $nom . ' (' . $pj['creneaux'][0]['debut'] . ')';
        }

        if (empty($attendus)) {
            dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_MUETTE,
                ['jour' => $jour, 'dt' => $dt_txt, 'resultat' => 'personne_attendu']);
            $this->output = 'Personne n\'est attendu avant ' . $heure . ' : pas de contrôle de la pointeuse.';
            return 0;
        }

        // Les vrais badges du jour : ni les corrections, ni les ajouts à la main,
        // ni les lignes posées par le contrôle du soir.
        $nb  = 0;
        $res = $this->db->query("SELECT COUNT(*) AS nb FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE entity = " . (int) $conf->entity
            . " AND pointage_dt IS NOT NULL"
            . " AND DATE(pointage_dt) = '" . $this->db->escape($jour) . "'"
            . " AND deleted = 0"
            . " AND COALESCE(ip_address, '') NOT IN ('correction_manuelle', 'system_auto')");
        if ($res) {
            $o  = $this->db->fetch_object($res);
            $nb = (int) $o->nb;
            $this->db->free($res);
        }

        if ($nb > 0) {
            dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_MUETTE,
                ['jour' => $jour, 'dt' => $dt_txt, 'resultat' => 'ok', 'badges' => $nb]);
            // « aujourd'hui », et non « avant telle heure » : la requête ne
            // borne pas l'heure. Lancé à l'heure réglée cela revient au même,
            // lancé plus tard la phrase mentait (relevé en recette le 24/09).
            $this->output = $nb . ' badge(s) reçu(s) aujourd\'hui : la pointeuse répond.';
            return 0;
        }

        $societe  = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'Atelier');
        $jour_txt = dol_print_date(dol_now(), 'day');
        $sujet    = '[' . $societe . '] Pointeuse muette — aucun badge le ' . $jour_txt . ' à ' . $heure;
        $message  = $sujet . "\n\n"
            . 'Aucun badge n\'a été reçu aujourd\'hui à ' . $heure . ', alors que '
            . count($attendus) . ' salarié' . (count($attendus) > 1 ? 's étaient attendus' : ' était attendu')
            . ' :' . "\n• " . implode("\n• ", $attendus) . "\n\n"
            . 'Vérifiez la pointeuse (alimentation, réseau). Les heures non badgées se'
            . ' saisissent ensuite dans la liste des pointages, avec « + Ajouter un pointage ».';

        $mail = $this->envoyerEmail($sujet, $message);
        $tg   = $this->envoyerTelegram($message);

        dolipointage_etat_cle_ecrire($this->db, DOLIPOINTAGE_CLE_ETAT_MUETTE, [
            'jour'     => $jour,
            'dt'       => $dt_txt,
            'resultat' => ($mail === true || $tg === true) ? 'alerte' : 'alerte_non_envoyee',
            'attendus' => count($attendus),
            'mail'     => ($mail === true) ? true : (string) $mail,
            'tg'       => ($tg   === true) ? true : (string) $tg,
        ]);

        $this->output = 'ALERTE pointeuse muette : aucun badge à ' . $heure . ', '
            . count($attendus) . ' salarié(s) attendu(s) — '
            . (($mail === true) ? 'e-mail envoyé' : ('e-mail NON envoyé (' . $mail . ')')) . ' — '
            . (($tg === true) ? 'Telegram envoyé' : ('Telegram non envoyé (' . $tg . ')')) . '.';

        if ($mail !== true && $tg !== true) {
            $this->error = $this->output;
            return 1;
        }

        return 0;
    }

    /**
     * Prévient la supervision qu'un canal d'alerte a échoué.
     *
     * Constat 4.21. Depuis le 26/08/2026 les alertes partent chez le client, ce
     * qui est le bon destinataire — mais plus personne côté prestataire ne sait
     * si le mécanisme fonctionne encore. On l'apprendrait par un appel.
     *
     * CE N'EST PAS UNE COPIE DU RAPPORT, et c'était le point de conception.
     * Une copie cachée aurait envoyé à un tiers les noms des salariés et leurs
     * anomalies de présence, à l'insu de tous. Ce message-ci ne porte AUCUN
     * NOM : il dit qu'un canal est tombé, et combien de lignes attendaient. Le
     * rapport, lui, reste chez le client, seul.
     *
     * Et il ne part QUE sur incident. Un avis quotidien « tout va bien » ne
     * serait plus lu au bout d'une semaine.
     *
     * @param  mixed $mail Retour d'envoyerEmail : true, ou la raison de l'échec
     * @param  mixed $tg   Retour d'envoyerTelegram, même convention
     * @param  int   $nb   Nombre de sorties manquantes à signaler
     * @return void
     */
    private function avertirSupervision($mail, $tg, $nb)
    {
        $adresse = trim(getDolGlobalString('DOLIPOINTAGE_SUPERVISION_EMAIL', ''));
        if ($adresse === '') {
            return;
        }

        $rates = [];
        if ($mail !== true) { $rates[] = 'e-mail (' . $mail . ')'; }
        if ($tg   !== true) { $rates[] = 'Telegram (' . $tg . ')'; }

        $societe = getDolGlobalString('MAIN_INFO_SOCIETE_NOM', 'instance');
        $sujet   = '[DoliPointage] ' . $societe . ' — canal d\'alerte en échec';
        $corps   = 'Le contrôle du soir du ' . dol_print_date(dol_now(), 'dayhour')
            . ' avait ' . (int) $nb . ' sortie(s) manquante(s) à signaler.' . "\n\n"
            . 'Canal en échec : ' . implode(' — ', $rates) . "\n\n"
            . (($mail === true || $tg === true)
                ? 'L\'autre canal est passé : le destinataire a été prévenu.'
                : 'AUCUN CANAL N\'EST PASSÉ : personne n\'a été prévenu.')
            . "\n\n"
            . 'Ce message ne contient aucune donnée nominative, et ne part que '
            . 'sur incident.';

        // Envoi direct plutôt que par envoyerEmail(), qui vise l'adresse
        // d'alerte du client : ce message-ci ne doit jamais partir chez lui.
        $from = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
        if ($from === '') { return; }

        require_once DOL_DOCUMENT_ROOT . '/core/class/CMailFile.class.php';

        $envoi = new CMailFile($sujet, $adresse, $from, $corps);
        // L'échec de CET envoi n'est pas remonté, et c'est délibéré : il ne
        // doit pas faire échouer un contrôle qui a par ailleurs fait son
        // travail. S'il ne part pas, le bandeau du tableau de bord reste, lui,
        // la trace qui compte.
        $envoi->sendfile();
    }

    /**
     * Lève l'anomalie de sortie manquante d'une section, la vraie sortie ayant
     * fini par être badgée.
     *
     * L'anomalie n'est pas supprimée mais marquée corrigée : elle cesse de
     * compter dans les alertes et les compteurs, tout en gardant la trace de ce
     * qui s'est passé ce jour-là.
     *
     * @param  int    $fk_user ID utilisateur
     * @param  string $section Section concernée
     * @param  string $jour    Date 'Y-m-d'
     * @param  string|null $note Texte inscrit sur l'anomalie levée. NULL =
     *                           « Sortie finalement badgée », le cas du badge.
     *                           Un ajout ou une correction n'est pas un badge,
     *                           et ne doit pas se présenter comme tel (B-17).
     * @return int             Nombre d'anomalies levées
     */
    public function leverSortieManquante($fk_user, $section, $jour, $note = null)
    {
        global $conf;

        $sql = "UPDATE " . MAIN_DB_PREFIX . "dolipointage_events"
            . " SET corrected = 1,"
            . " correction_note = '" . $this->db->escape($note !== null ? $note : ('Sortie finalement badgée le ' . $jour)) . "',"
            . " correction_dt = '" . $this->db->idate(dol_now()) . "'"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND section = '" . $this->db->escape($section) . "'"
            . " AND anomaly_type = 'SORTIE_MANQUANTE'"
            . " AND corrected = 0"
            . " AND deleted = 0"
            . " AND " . $this->sqlFiltreJour($jour);

        $resql = $this->db->query($sql);
        if (!$resql) {
            return 0;
        }

        return (int) $this->db->affected_rows($resql);
    }

    /**
     * Employés en sortie manquante pour une journée donnée.
     *
     * @param  string $jour Date 'Y-m-d'
     * @return array        [['fk_user'=>int, 'nom'=>string, 'section'=>string], …]
     */
    public function listerSortiesManquantes($jour)
    {
        global $conf;

        $out = [];
        $sql = "SELECT e.fk_user, e.section, u.firstname, u.lastname"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events e"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = e.fk_user"
            . " WHERE e.entity = " . (int) $conf->entity
            . " AND e.anomaly_type = 'SORTIE_MANQUANTE'"
            . " AND e.corrected = 0"
            . " AND e.deleted = 0"
            // Ces lignes n'ont pas d'horodatage : c'est date_creation qui les situe.
            . " AND DATE(e.date_creation) = '" . $this->db->escape($jour) . "'"
            . " ORDER BY u.lastname ASC, e.section ASC";

        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $out[] = [
                    'fk_user' => (int) $obj->fk_user,
                    'nom'     => trim($obj->firstname . ' ' . $obj->lastname),
                    'section' => $obj->section,
                ];
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Adresse à laquelle part l'alerte du soir.
     *
     * L'adresse libre saisie dans les paramètres l'emporte ; à défaut, celle
     * du chef d'atelier désigné. Exposée publiquement pour que le compte rendu
     * du travail planifié puisse la citer : « e-mail envoyé » sans dire à qui
     * ne permet pas de comprendre pourquoi personne ne reçoit rien.
     *
     * @return string Adresse, ou chaîne vide si aucune n'est déterminable
     */
    public function adresseAlerte()
    {
        $destinataire = trim(getDolGlobalString('DOLIPOINTAGE_ALERTE_EMAIL', ''));
        if ($destinataire !== '') {
            return $destinataire;
        }

        // À défaut d'adresse libre, celle de la fiche utilisateur du chef
        // d'atelier désigné dans les paramètres du module.
        $id_resp = getDolGlobalInt('DOLIPOINTAGE_RESPONSABLE_ID', 0);
        if ($id_resp > 0) {
            $res = $this->db->query("SELECT email FROM " . MAIN_DB_PREFIX . "user"
                . " WHERE rowid = " . (int) $id_resp . " LIMIT 1");
            if ($res && $this->db->num_rows($res) > 0) {
                $obj          = $this->db->fetch_object($res);
                $destinataire = trim((string) $obj->email);
            }
            if ($res) { $this->db->free($res); }
        }

        return $destinataire;
    }

    /**
     * Envoie l'alerte par e-mail au destinataire retourné par adresseAlerte().
     *
     * @param  string      $sujet   Objet du message
     * @param  string      $message Corps, en texte brut
     * @return bool|string          true si envoyé, sinon le motif de l'échec
     */
    private function envoyerEmail($sujet, $message)
    {
        global $conf;

        // PLUSIEURS DESTINATAIRES, séparés par des virgules ou des
        // points-virgules (décision de Christophe DUCROS, 24/09/2026 : Romain
        // ET DOLIEXPERT). CMailFile attend des virgules ; on normalise ici
        // plutôt que d'exiger du lecteur qu'il connaisse la syntaxe.
        //
        // Un seul réglage, et non un second champ : deux champs auraient deux
        // états possibles pour la même question, et l'un des deux finirait par
        // être oublié.
        $destinataire = implode(', ', array_filter(array_map(
            'trim',
            preg_split('/[;,]/', $this->adresseAlerte())
        ), function ($a) { return $a !== ''; }));

        if ($destinataire === '') {
            return 'aucune adresse : renseignez « E-mail des alertes » dans les paramètres, '
                . 'ou une adresse sur la fiche du chef d\'atelier';
        }

        $expediteur = getDolGlobalString('MAIN_MAIL_EMAIL_FROM', '');
        if ($expediteur === '') {
            return 'expéditeur non configuré dans Dolibarr (Configuration → E-mails)';
        }

        require_once DOL_DOCUMENT_ROOT . '/core/class/CMailFile.class.php';

        $envoi = new CMailFile($sujet, $destinataire, $expediteur, $message);
        if (!$envoi->sendfile()) {
            return $envoi->error ?: 'échec d\'envoi';
        }

        return true;
    }

    /**
     * Envoie un message au chef d'atelier via le bot Telegram du module.
     *
     * Le jeton est lu ici, côté serveur, et n'apparaît dans aucune réponse
     * d'API. Il est déchiffré au besoin : Dolibarr 22 chiffre au repos les
     * constantes dont le nom contient « TOKEN ».
     *
     * @param  string    $message Texte à envoyer
     * @return bool|string        true si envoyé, sinon le motif de l'échec
     */
    private function envoyerTelegram($message)
    {
        $token = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_TOKEN', '');
        $chat  = getDolGlobalString('DOLIPOINTAGE_TELEGRAM_CHAT_ID', '');

        if (strpos($token, 'dolcrypt:') === 0 && function_exists('dolDecrypt')) {
            $token = dolDecrypt($token);
        }
        if (empty($token) || empty($chat)) {
            return 'non configuré';
        }

        // geturl.lib.php n'est PAS chargé d'office par Dolibarr : sans ce
        // require, getURLContent() n'existe pas et l'envoi échoue sans que la
        // cause soit visible. Erreur relevée au premier lancement réel.
        require_once DOL_DOCUMENT_ROOT . '/core/lib/geturl.lib.php';
        if (!function_exists('getURLContent')) {
            return 'fonction getURLContent introuvable dans core/lib/geturl.lib.php';
        }

        $url    = 'https://api.telegram.org/bot' . $token . '/sendMessage';
        $params = http_build_query([
            'chat_id'                  => $chat,
            'text'                     => $message,
            'disable_web_page_preview' => 'true',
        ]);

        // getURLContent applique les garde-fous de Dolibarr (schémas autorisés,
        // interdiction des adresses internes) : plus sûr qu'un curl artisanal.
        $res = getURLContent($url, 'POST', $params, 1, [], ['https'], 0);

        if (!empty($res['curl_error_no'])) {
            return 'erreur réseau ' . $res['curl_error_no'];
        }
        if (isset($res['http_code']) && (int) $res['http_code'] !== 200) {
            // Telegram explique toujours son refus dans « description » :
            // « chat not found », « bot was blocked by the user »… Sans ce
            // détail, un code 400 ne dit pas quoi corriger.
            $detail = '';
            if (!empty($res['content'])) {
                $corps = json_decode($res['content'], true);
                if (is_array($corps) && !empty($corps['description'])) {
                    $detail = ' — ' . $corps['description'];
                }
            }

            return 'Telegram a répondu ' . (int) $res['http_code'] . $detail;
        }

        return true;
    }

    // ─────────────────────────────────────────────────────────────────
    // VÉRIFICATION AUTOMATIQUE DES SORTIES MANQUANTES
    // ─────────────────────────────────────────────────────────────────

    /**
     * Vérifie tous les employés actifs et enregistre les anomalies SORTIE_MANQUANTE.
     * Appelée automatiquement par le cron Dolibarr chaque soir.
     * L'heure d'exécution est configurable dans les paramètres du module.
     *
     * @return int  Nombre d'anomalies créées, -1 si erreur
     */
    public function checkAllSortiesManquantes()
    {
        global $conf;

        $today = date('Y-m-d');
        $nb    = 0;

        // Récupération de tous les employés actifs
        $sql_emp = "SELECT u.rowid, u.firstname, u.lastname"
            . " FROM " . MAIN_DB_PREFIX . "user u"
            . " WHERE u.statut = 1 AND u.employee = 1"
            . " AND u.entity IN (0, " . (int)$conf->entity . ")"
            . " ORDER BY u.rowid ASC";

        $res_emp = $this->db->query($sql_emp);
        if (!$res_emp) return -1;

        while ($emp = $this->db->fetch_object($res_emp)) {
            $uid = (int) $emp->rowid;

            // Récupération des pointages du jour pour cet employé
            $sql_ev = "SELECT type_pointage, section"
                . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
                . " WHERE fk_user = " . $uid
                . " AND entity = " . (int)$conf->entity
                . " AND DATE(pointage_dt) = '" . $this->db->escape($today) . "'"
                . " AND corrected = 0"
                // Les anomalies SORTIE_MANQUANTE sont écartées : ce sont elles
                // que la méthode s'apprête éventuellement à créer.
                // Le test doit rattraper explicitement les lignes à
                // anomaly_type NULL — c'est-à-dire TOUS les pointages normaux :
                // « NULL <> 'SORTIE_MANQUANTE' » vaut NULL, donc pas vrai, et
                // la requête ne retournait quasiment jamais rien.
                . " AND (anomaly_type IS NULL OR anomaly_type <> 'SORTIE_MANQUANTE')"
                . " AND deleted = 0"
                . " ORDER BY pointage_dt ASC";

            $res_ev = $this->db->query($sql_ev);
            $done   = [];
            if ($res_ev) {
                while ($obj = $this->db->fetch_object($res_ev)) {
                    $done[$obj->section][$obj->type_pointage] = true;
                }
                $this->db->free($res_ev);
            }

            // Toute section ENTRÉE sans SORTIE, quelle que soit la forme de la
            // journée : inutile de savoir si l'employé travaille en continu ou
            // en deux services, ce sont ses pointages qui le disent. Le
            // contrôle suit ainsi les plannings individuels sans les relire.
            foreach ($done as $section => $types) {
                if (!empty($types['IN']) && empty($types['OUT'])) {
                    if ($this->createSortieManquante($uid, $section, $today)) { $nb++; }
                }
            }
        }

        $this->db->free($res_emp);
        return $nb;
    }

    // ─────────────────────────────────────────────────────────────────
    // JUSTIFICATION DES ÉCARTS
    // ─────────────────────────────────────────────────────────────────

    /**
     * La justification d'une journée, si elle existe.
     *
     * @param  int    $fk_user ID utilisateur
     * @param  string $date    'Y-m-d'
     * @param  string $type    'HSUP' ou 'RETARD'
     * @return array|null      Ligne, ou null
     */
    public function getJustification($fk_user, $date, $type = 'HSUP')
    {
        global $conf;

        $sql = "SELECT rowid, minutes_constatees, seuil_applique, date_creation"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_justification"
            . " WHERE entity = " . (int) $conf->entity
            . " AND fk_user = " . (int) $fk_user
            . " AND date_jour = '" . $this->db->escape($date) . "'"
            . " AND type = '" . $this->db->escape($type) . "'"
            . " LIMIT 1";

        $res = $this->db->query($sql);
        if (!$res || $this->db->num_rows($res) === 0) {
            if ($res) { $this->db->free($res); }
            return null;
        }
        $obj = $this->db->fetch_object($res);
        $this->db->free($res);

        return [
            'rowid'              => (int) $obj->rowid,
            'minutes_constatees' => (int) $obj->minutes_constatees,
            'seuil_applique'     => (int) $obj->seuil_applique,
            'date_creation'      => $obj->date_creation,
        ];
    }

    /**
     * Les justifications d'un mois, indexées par date puis par type, avec le
     * nombre d'entrées de leur fil.
     *
     * Une seule requête pour tout le mois : l'écran affiche une ligne par jour
     * et interrogerait sinon la base trente fois.
     *
     * @param  int $fk_user ID utilisateur
     * @param  int $month   1-12
     * @param  int $year    Année
     * @return array        [ 'Y-m-d' => [ 'HSUP' => [...] ] ]
     */
    public function getJustificationsMois($fk_user, $month, $year)
    {
        global $conf;

        $debut = sprintf('%04d-%02d-01', $year, $month);
        $fin   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

        $sql = "SELECT j.rowid, j.date_jour, j.type, j.minutes_constatees,"
            . " j.seuil_applique, COUNT(m.rowid) AS nb_msg"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_justification j"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_justification_msg m"
            . "   ON m.fk_justification = j.rowid"
            . " WHERE j.entity = " . (int) $conf->entity
            . " AND j.fk_user = " . (int) $fk_user
            . " AND j.date_jour BETWEEN '" . $this->db->escape($debut) . "'"
            . "   AND '" . $this->db->escape($fin) . "'"
            . " GROUP BY j.rowid, j.date_jour, j.type, j.minutes_constatees, j.seuil_applique"
            . " ORDER BY j.date_jour ASC";

        $out = [];
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $out[substr($obj->date_jour, 0, 10)][$obj->type] = [
                    'rowid'   => (int) $obj->rowid,
                    'minutes' => (int) $obj->minutes_constatees,
                    'seuil'   => (int) $obj->seuil_applique,
                    'nb_msg'  => (int) $obj->nb_msg,
                ];
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Les justifications d'un mois pour TOUS les employés, en une requête.
     *
     * Le tableau de bord et l'écran du responsable balaient une dizaine
     * d'employés : une requête par personne ferait dix allers-retours pour une
     * information qui tient dans un seul balayage d'index.
     *
     * @param  int $month 1-12
     * @param  int $year  Année
     * @return array      [ fk_user => [ 'Y-m-d' => [ 'HSUP' => [...] ] ] ]
     */
    public function getJustificationsMoisTous($month, $year)
    {
        global $conf;

        $debut = sprintf('%04d-%02d-01', $year, $month);
        $fin   = date('Y-m-t', mktime(0, 0, 0, $month, 1, $year));

        $sql = "SELECT j.rowid, j.fk_user, j.date_jour, j.type, j.minutes_constatees,"
            . " j.seuil_applique, COUNT(m.rowid) AS nb_msg,"
            . " SUM(CASE WHEN m.origine = 'EMPLOYE' THEN 1 ELSE 0 END) AS nb_employe"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_justification j"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "dolipointage_justification_msg m"
            . "   ON m.fk_justification = j.rowid"
            . " WHERE j.entity = " . (int) $conf->entity
            . " AND j.date_jour BETWEEN '" . $this->db->escape($debut) . "'"
            . "   AND '" . $this->db->escape($fin) . "'"
            . " GROUP BY j.rowid, j.fk_user, j.date_jour, j.type, j.minutes_constatees, j.seuil_applique"
            . " ORDER BY j.fk_user, j.date_jour ASC";

        $out = [];
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $out[(int) $obj->fk_user][substr($obj->date_jour, 0, 10)][$obj->type] = [
                    'rowid'      => (int) $obj->rowid,
                    'minutes'    => (int) $obj->minutes_constatees,
                    'seuil'      => (int) $obj->seuil_applique,
                    'nb_msg'     => (int) $obj->nb_msg,
                    // Distingue « expliqué par l'intéressé » de « rapporté par
                    // le responsable » : les deux ne valent pas la même chose
                    // devant une contestation de paie.
                    'par_employe' => ((int) $obj->nb_employe > 0),
                ];
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Le fil d'une justification, dans l'ordre.
     *
     * Ordonné par rowid : c'est lui qui porte l'ordre, il n'y a pas de colonne
     * dédiée et il n'en faut pas.
     *
     * @param  int $fk_justification ID de la justification
     * @return array                 Entrées du fil
     */
    public function getFil($fk_justification)
    {
        global $conf;

        $sql = "SELECT m.rowid, m.texte, m.origine, m.fk_cree_par,"
            . " m.date_creation, m.tms, u.firstname, u.lastname, u.login"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_justification_msg m"
            . " LEFT JOIN " . MAIN_DB_PREFIX . "user u ON u.rowid = m.fk_cree_par"
            . " WHERE m.entity = " . (int) $conf->entity
            . " AND m.fk_justification = " . (int) $fk_justification
            . " ORDER BY m.rowid ASC";

        $out = [];
        $res = $this->db->query($sql);
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $nom = trim($obj->firstname . ' ' . $obj->lastname);
                $out[] = [
                    'rowid'         => (int) $obj->rowid,
                    'texte'         => $obj->texte,
                    'origine'       => $obj->origine,
                    'auteur'        => ($nom !== '') ? $nom : (string) $obj->login,
                    'date_creation' => $obj->date_creation,
                    // tms différent de date_creation = ligne retouchée en base.
                    // L'application n'offre aucune modification : c'est la seule
                    // chose qui révélerait une intervention par une autre voie.
                    'retouche'      => ($obj->tms !== null && $obj->date_creation !== null
                        && substr((string) $obj->tms, 0, 19) !== substr((string) $obj->date_creation, 0, 19)),
                ];
            }
            $this->db->free($res);
        }

        return $out;
    }

    /**
     * Ouvre une justification si elle n'existe pas, et lui ajoute une entrée.
     *
     * L'écart et le seuil sont FIGÉS à l'ouverture et ne sont jamais remis à
     * jour : c'est tout l'intérêt de cette table. Une justification relue des
     * mois plus tard doit continuer d'expliquer le chiffre qu'elle expliquait,
     * même si le planning a changé depuis.
     *
     * @param  int    $fk_user Employé concerné
     * @param  string $date    'Y-m-d'
     * @param  string $type    'HSUP' ou 'RETARD'
     * @param  int    $minutes Écart constaté, en minutes
     * @param  int    $seuil   Seuil en vigueur, en minutes
     * @param  string $texte   L'explication
     * @param  string $origine 'EMPLOYE' ou 'RESPONSABLE'
     * @param  int    $auteur  ID de qui écrit
     * @return int             rowid de la justification, ou -1
     */
    public function justifier($fk_user, $date, $type, $minutes, $seuil, $texte, $origine, $auteur)
    {
        global $conf;

        $texte = trim((string) $texte);
        if ($texte === '') {
            $this->error = 'Le motif est obligatoire.';
            return -1;
        }
        if (!in_array($type, ['HSUP', 'RETARD'], true)
            || !in_array($origine, ['EMPLOYE', 'RESPONSABLE'], true)) {
            $this->error = 'Type ou origine invalide.';
            return -1;
        }

        $this->db->begin();

        $existante = $this->getJustification($fk_user, $date, $type);

        if ($existante === null) {
            $sql = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_justification"
                . " (entity, fk_user, date_jour, type, minutes_constatees,"
                . "  seuil_applique, date_creation)"
                . " VALUES (" . (int) $conf->entity . ", " . (int) $fk_user . ","
                . " '" . $this->db->escape($date) . "', '" . $this->db->escape($type) . "',"
                . " " . (int) $minutes . ", " . (int) $seuil . ","
                . " '" . $this->db->idate(dol_now()) . "')";

            if (!$this->db->query($sql)) {
                $this->error = $this->db->lasterror();
                $this->db->rollback();
                return -1;
            }
            $id = (int) $this->db->last_insert_id(MAIN_DB_PREFIX . 'dolipointage_justification');
        } else {
            $id = $existante['rowid'];
        }

        $sql_msg = "INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_justification_msg"
            . " (entity, fk_justification, texte, origine, fk_cree_par, date_creation)"
            . " VALUES (" . (int) $conf->entity . ", " . $id . ","
            . " '" . $this->db->escape($texte) . "', '" . $this->db->escape($origine) . "',"
            . " " . (int) $auteur . ", '" . $this->db->idate(dol_now()) . "')";

        if (!$this->db->query($sql_msg)) {
            $this->error = $this->db->lasterror();
            $this->db->rollback();
            return -1;
        }

        $this->db->commit();

        return $id;
    }
}