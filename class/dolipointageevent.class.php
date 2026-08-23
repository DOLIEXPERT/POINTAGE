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

    /** @var string Date de création */
    public $date_creation;

    /** @var string Dernier message d'erreur */
    public $error = '';

    /** @var array Tableau des erreurs */
    public $errors = [];

    /** @var array Cache des semaines types : [fk_user|scenario] => [jour => créneaux] */
    private $cache_planning = [];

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

        // Mode journée configuré (1 ou 2 sections)
        $mode = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);

        $today = dol_print_date(dol_now(), '%Y-%m-%d');

        // Tous les pointages non-corrigés du jour pour cet employé
        $sql = "SELECT type_pointage, section"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND DATE(pointage_dt) = '" . $this->db->escape($today) . "'"
            . " AND corrected = 0"
            . " ORDER BY pointage_dt ASC";

        $res  = $this->db->query($sql);
        $done = [];
        if ($res) {
            while ($obj = $this->db->fetch_object($res)) {
                $done[] = $obj->type_pointage . '_' . $obj->section;
            }
            $this->db->free($res);
        }

        if ($mode == 1) {
            // ── Mode 1 section ───────────────────────────────────────
            // Séquence : IN_UNIQUE → OUT_UNIQUE → journée terminée
            if (!in_array('IN_UNIQUE', $done)) {
                return ['type' => 'IN',  'section' => 'UNIQUE', 'label' => 'Entrée'];
            }
            if (!in_array('OUT_UNIQUE', $done)) {
                return ['type' => 'OUT', 'section' => 'UNIQUE', 'label' => 'Sortie'];
            }
            // Journée complète
            return ['type' => 'DONE', 'section' => 'UNIQUE', 'label' => 'Journée terminée'];
} else {
            // ── Mode 2 sections ──────────────────────────────────────

            // Détection intelligente si aucun pointage aujourd'hui :
            // Si heure >= heure_entree_aprem - 30min → IN Après-midi directement
            if (empty($done)) {
                $userConf     = $this->getUserConfig($fk_user);
                $heure_aprem  = $userConf['heure_entree_aprem'] ?? '13:30:00';
                $ts_aprem     = strtotime($today . ' ' . $heure_aprem);
                $ts_tolerance = $ts_aprem - (30 * 60);
                $now_ts       = dol_now();

                if ($now_ts >= $ts_tolerance) {
                    return ['type' => 'IN', 'section' => 'APREM', 'label' => 'Entrée — Après-midi'];
                }
            }

            // Séquence normale : IN_MATIN → OUT_MATIN → IN_APREM → OUT_APREM
// Séquence normale : IN_MATIN → OUT_MATIN → IN_APREM → OUT_APREM
            if (!in_array('IN_MATIN', $done)) {
                return ['type' => 'IN',  'section' => 'MATIN', 'label' => 'Entrée — Matin'];
            }
            // MODIFICATION 2 — Si OUT_MATIN manquant ET heure >= heure_entree_aprem
            // → enregistre anomalie SORTIE_MANQUANTE et saute à IN_APREM
            if (!in_array('OUT_MATIN', $done)) {
                $userConf    = $this->getUserConfig($fk_user);
                $heure_aprem = $userConf['heure_entree_aprem'] ?? '13:30:00';
                $ts_aprem    = strtotime($today . ' ' . $heure_aprem);
                $now_ts      = dol_now();

                if ($now_ts >= $ts_aprem) {
                    // Enregistre l'anomalie SORTIE_MANQUANTE pour OUT_MATIN
                    $this->createSortieManquante($fk_user, 'MATIN', $today);
                    return ['type' => 'IN', 'section' => 'APREM', 'label' => 'Entrée — Après-midi'];
                }
                return ['type' => 'OUT', 'section' => 'MATIN', 'label' => 'Sortie — Matin'];
            }
            if (!in_array('IN_APREM', $done)) {
                return ['type' => 'IN',  'section' => 'APREM', 'label' => 'Entrée — Après-midi'];
            }
            if (!in_array('OUT_APREM', $done)) {
                return ['type' => 'OUT', 'section' => 'APREM', 'label' => 'Sortie — Après-midi'];
            }
            // Journée complète
            return ['type' => 'DONE', 'section' => 'APREM', 'label' => 'Journée terminée'];
        }
    }

    // ─────────────────────────────────────────────────────────────────
    // VÉRIFICATION DU RETARD
    // ─────────────────────────────────────────────────────────────────

    /**
     * Vérifie si un pointage ENTRÉE est en retard et envoie une alerte si besoin.
     * Compare l'heure réelle à l'horaire théorique de l'employé pour la section.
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

        // Heure théorique et seuil selon la section
        if ($section === 'MATIN' || $section === 'UNIQUE') {
            $heure_theorique = $userConf['heure_entree_matin'] ?? '08:00:00';
            $seuil_minutes   = (int) ($userConf['seuil_retard_matin'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10));
        } else {
            $heure_theorique = $userConf['heure_entree_aprem'] ?? '13:30:00';
            $seuil_minutes   = (int) ($userConf['seuil_retard_aprem'] ?? getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10));
        }

        // Timestamp de l'heure théorique aujourd'hui
        $today         = dol_print_date($now, '%Y-%m-%d');
        $ts_theorique  = strtotime($today . ' ' . $heure_theorique);
        $ts_limite     = $ts_theorique + ($seuil_minutes * 60);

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
            . " corrected, fk_corrected_by, correction_note, correction_dt, date_creation"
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
    public function corriger($id_event, $nouveau_type, $nouvelle_dt, $motif, $user_id)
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
            . "'" . $this->db->escape($this->section) . "',"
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
        if ($nouveau_type === 'IN') {
            $ts_nouvelle = strtotime($nouvelle_dt);
            if ($ts_nouvelle) {
                $old_id   = $this->id;
                $this->id = $new_id;
                $this->checkRetard($this->fk_user, $this->section, $ts_nouvelle);
                $this->id = $old_id;
            }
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
            $statut = 'repos';
            if ($futur) {
                $statut = $calc['planifie'] ? 'futur' : 'repos';
            } elseif ($calc['travaille'] > 0) {
                $statut = $calc['retard'] ? 'retard' : ($calc['complet'] ? 'present' : 'partiel');
            } elseif ($calc['absence']) {
                $statut = 'absent';
            } elseif ($calc['planifie']) {
                $statut = 'partiel';   // pointages présents mais aucune session close
            }

            if (!$futur) {
                if ($calc['planifie']) {
                    $nb_jours_planifies++;
                    $total_theorique += $calc['theorique'];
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
                'planifie'   => $calc['planifie'],
                'creneaux'   => $calc['creneaux'],
                'theorique'  => $calc['theorique'],
                'minutes'    => $calc['travaille'],
                'sections'   => $calc['sections'],
                'paires'     => $calc['paires'],
                'complet'    => $calc['complet'],
                'retard'     => $calc['retard'],
                'heures_sup' => $calc['heures_sup'],
                'scenario'   => $calc['scenario'],
                'source'     => $calc['source'],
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
        ];
    }

    // ─────────────────────────────────────────────────────────────────
    // PLANNING PRÉVISIONNEL — nouvel entonnoir du moteur
    //
    // getPlanningJour() remplace getUserConfig() comme source des horaires
    // théoriques. getUserConfig() n'est plus qu'un repli, pour les employés
    // dont le planning n'a pas encore été saisi.
    // ─────────────────────────────────────────────────────────────────

    /**
     * Semaine type d'un employé pour un scénario, avec cache.
     *
     * getRecapMensuel() appelle getPlanningJour() jusqu'à 31 fois par employé :
     * sans ce cache, un seul récapitulatif déclencherait des dizaines de
     * requêtes identiques.
     *
     * @param  int    $fk_user  Employé
     * @param  string $scenario 'NORMAL' ou 'DEGRADE'
     * @return array            [jour_semaine => [['debut'=>'HH:MM','fin'=>'HH:MM'], …]]
     */
    private function getPlanningSemaine($fk_user, $scenario)
    {
        global $conf;

        $cle = (int) $fk_user . '|' . $scenario;
        if (isset($this->cache_planning[$cle])) {
            return $this->cache_planning[$cle];
        }

        $sem = [];
        $sql = "SELECT jour_semaine, ordre, heure_debut, heure_fin"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND scenario = '" . $this->db->escape($scenario) . "'"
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
        $scenario = function_exists('dolipointage_scenario_actif')
            ? dolipointage_scenario_actif($this->db, $fk_user, $date)
            : 'NORMAL';

        $sem     = $this->getPlanningSemaine($fk_user, $scenario);
        $replie  = false;

        // Un employé sans planning « conditions anormales » conserve ses
        // horaires normaux pendant une bascule.
        if ($scenario !== 'NORMAL' && empty($sem)) {
            $sem    = $this->getPlanningSemaine($fk_user, 'NORMAL');
            $replie = true;
        }

        // Aucun planning du tout : ancien comportement, le temps que tous les
        // employés soient saisis. Sans ce repli, ils deviendraient tous absents.
        if (empty($sem)) {
            return $this->getPlanningJourRepli($fk_user, $date);
        }

        $jour     = (int) date('N', strtotime($date));
        $creneaux = isset($sem[$jour]) ? $sem[$jour] : [];

        $minutes = 0;
        foreach ($creneaux as $c) {
            $minutes += dolipointage_creneau_minutes($c['debut'], $c['fin']);
        }

        return [
            'planifie'    => !empty($creneaux),
            'scenario'    => $replie ? 'NORMAL' : $scenario,
            'creneaux'    => $creneaux,
            'minutes'     => $minutes,
            'heure_debut' => !empty($creneaux) ? $creneaux[0]['debut'] : null,
            'source'      => 'planning',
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
        ];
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

        $travaille = 0;
        $sections  = [];
        $ouvertes  = 0;
        foreach ($paires as $sec => $p) {
            if ($p['IN'] !== null && $p['OUT'] !== null) {
                $minutes         = (int) round(($p['OUT'] - $p['IN']) / 60);
                $sections[$sec]  = $minutes;
                $travaille      += $minutes;
            } elseif ($p['IN'] !== null) {
                $sections[$sec] = null;   // session ouverte
                $ouvertes++;
            }
        }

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

        return [
            'planifie'   => $planning['planifie'],
            'scenario'   => $planning['scenario'],
            'source'     => $planning['source'],
            'theorique'  => (int) $planning['minutes'],
            'creneaux'   => $planning['creneaux'],
            'travaille'  => $travaille,
            'sections'   => $sections,
            // Horodatages des sessions, triés chronologiquement, pour les
            // écrans qui affichent les heures d'entrée et de sortie.
            'paires'     => $paires,
            // Une absence est une journée PLANIFIÉE sans aucun pointage.
            // Un jour non planifié n'est ni travaillé ni absent.
            'absence'    => ($planning['planifie'] && empty($events_jour)),
            'complet'    => ($travaille > 0 && $ouvertes === 0),
            'heures_sup' => max(0, $travaille - (int) $planning['minutes']),
            'retard'     => $retard,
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

        $sql = "SELECT heure_entree_matin, heure_entree_aprem,"
            . " seuil_retard_matin, seuil_retard_aprem,"
            . " duree_journee, alerte_retard"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_user_config"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " LIMIT 1";

        $res = $this->db->query($sql);
        if ($res && $this->db->num_rows($res) > 0) {
            $obj = $this->db->fetch_object($res);
            $this->db->free($res);
            return [
                'heure_entree_matin' => $obj->heure_entree_matin,
                'heure_entree_aprem' => $obj->heure_entree_aprem,
                'seuil_retard_matin' => (int) $obj->seuil_retard_matin,
                'seuil_retard_aprem' => (int) $obj->seuil_retard_aprem,
                'duree_journee'      => (int) $obj->duree_journee,
                'alerte_retard'      => (int) $obj->alerte_retard,
            ];
        }
        if ($res) {
            $this->db->free($res);
        }

        // Valeurs par défaut globales
        return [
            'heure_entree_matin' => '08:00:00',
            'heure_entree_aprem' => '13:30:00',
            'seuil_retard_matin' => getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10),
            'seuil_retard_aprem' => getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10),
            'duree_journee'      => 480,
            'alerte_retard'      => 1,
        ];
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
     * Crée une anomalie SORTIE_MANQUANTE en base pour une section donnée.
     * Appelée quand getNextExpected() saute une section dont la sortie manque.
     *
     * @param  int    $fk_user  ID utilisateur
     * @param  string $section  Section concernée ('MATIN' ou 'UNIQUE')
     * @param  string $date     Date 'Y-m-d'
     * @return void
     */
    public function createSortieManquante($fk_user, $section, $date)
    {
        global $conf;

        // Vérifier qu'une anomalie SORTIE_MANQUANTE n'existe pas déjà pour ce jour/section
        $sql_check = "SELECT COUNT(*) as nb FROM " . MAIN_DB_PREFIX . "dolipointage_events"
            . " WHERE fk_user = " . (int) $fk_user
            . " AND entity = " . (int) $conf->entity
            . " AND section = '" . $this->db->escape($section) . "'"
            . " AND DATE(pointage_dt) = '" . $this->db->escape($date) . "'"
            . " AND anomaly_type = 'SORTIE_MANQUANTE'"
            . " AND corrected = 0";

        $res = $this->db->query($sql_check);
        if ($res) {
            $obj = $this->db->fetch_object($res);
            $this->db->free($res);
            if ((int) $obj->nb > 0) return; // Déjà enregistrée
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

        $this->db->query($sql);

        // Alerte interne Dolibarr
        $this->sendAnomalyAlert($fk_user, 'OUT', $section, 'SORTIE_MANQUANTE', $now);
    }

    /**
     * Crée un message interne Dolibarr (actioncomm de type note).
     *
     * @param  int    $to_user_id  Destinataire
     * @param  string $message     Texte du message
     * @param  int    $fk_user_src Employé concerné
     * @return void
     */
    private function createInternalMessage($to_user_id, $message, $fk_user_src)
    {
        global $conf;

        // Utilise la table llx_actioncomm (agenda Dolibarr) pour les notifications internes
        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "actioncomm"
            . " (datec, datep, datep2, durationp, durationp_sec,"
            . "  fk_action, fk_soc, note, label, percent,"
            . "  fk_user_author, fk_user_action, fk_user_done,"
            . "  priority, fulldayevent, location, entity, extraparams)"
            . " VALUES ("
            . "'" . $this->db->idate(dol_now()) . "',"
            . "'" . $this->db->idate(dol_now()) . "',"
            . "NULL, 0, 0,"
            . "(SELECT id FROM " . MAIN_DB_PREFIX . "c_actioncomm WHERE code = 'AC_OTH_AUTO' LIMIT 1),"
            . "NULL,"
            . "'" . $this->db->escape($message) . "',"
            . "'" . $this->db->escape($message) . "',"
            . "100,"
            . (int) $fk_user_src . ","
            . (int) $to_user_id . ","
            . (int) $to_user_id . ","
            . "0, 0, '',"
            . (int) $conf->entity . ","
            . "'')"
        ;

        $this->db->query($sql);
        // On ne bloque pas si l'alerte échoue — le pointage est déjà enregistré
    }

    // ─────────────────────────────────────────────────────────────────
    // VÉRIFICATION AUTOMATIQUE DES SORTIES MANQUANTES (CRON)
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
        $mode  = getDolGlobalInt('DOLIPOINTAGE_MODE_JOURNEE', 1);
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
                . " AND anomaly_type != 'SORTIE_MANQUANTE'"
                . " ORDER BY pointage_dt ASC";

            $res_ev = $this->db->query($sql_ev);
            $done   = [];
            if ($res_ev) {
                while ($obj = $this->db->fetch_object($res_ev)) {
                    $done[$obj->section][$obj->type_pointage] = true;
                }
                $this->db->free($res_ev);
            }

            if ($mode == 1) {
                // Mode 1 section — IN sans OUT
                if (!empty($done['UNIQUE']['IN']) && empty($done['UNIQUE']['OUT'])) {
                    $this->createSortieManquante($uid, 'UNIQUE', $today);
                    $nb++;
                }
            } else {
                // Mode 2 sections
                // Matin : IN sans OUT
                if (!empty($done['MATIN']['IN']) && empty($done['MATIN']['OUT'])) {
                    $this->createSortieManquante($uid, 'MATIN', $today);
                    $nb++;
                }
                // Après-midi : IN sans OUT
                if (!empty($done['APREM']['IN']) && empty($done['APREM']['OUT'])) {
                    $this->createSortieManquante($uid, 'APREM', $today);
                    $nb++;
                }
            }
        }

        $this->db->free($res_emp);
        return $nb;
    }
}