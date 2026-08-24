<?php
/* Copyright (C) 2026 DOLIEXPERT
 *
 * Fonctions utilitaires du module DOLIPOINTAGE
 * Ce fichier est inclus par le descripteur modDolipointage.class.php
 */

if (!defined('SYSPATH') && !defined('DOL_DOCUMENT_ROOT')) {
    exit('No direct script access allowed');
}

/**
 * Charge les fichiers JS/CSS spécifiques au module dans le header
 * Appelé depuis les pages du module : llxHeader() ou dol_get_fiche_head()
 *
 * @param  Translate $langs Objet langue Dolibarr
 * @return array            Tableau de fichiers CSS et JS à charger
 */
function dolipointage_load_css_js($langs)
{
    $langs->load('dolipointage@dolipointage');
    return [];
}

/**
 * Retourne le libellé HTML du type de pointage (IN/OUT) avec badge coloré
 *
 * @param  string $type  'IN' ou 'OUT'
 * @param  int    $mode  0=texte seul, 1=badge HTML
 * @return string
 */
function dolipointage_type_label($type, $mode = 1)
{
    global $langs;
    $langs->load('dolipointage@dolipointage');

    if ($type === 'IN') {
        $label = $langs->trans('TypeIN');
        $color = 'success';
    } else {
        $label = $langs->trans('TypeOUT');
        $color = 'danger';
    }

    if ($mode === 0) {
        return $label;
    }

    return '<span class="badge badge-' . $color . '">' . $label . '</span>';
}

/**
 * Retourne le libellé HTML de la section avec badge coloré
 *
 * @param  string $section 'UNIQUE', 'MATIN' ou 'APREM'
 * @param  int    $mode    0=texte seul, 1=badge HTML
 * @return string
 */
function dolipointage_section_label($section, $mode = 1)
{
    global $langs;
    $langs->load('dolipointage@dolipointage');

    $map = [
        'UNIQUE' => ['Section'  . $section, 'info'],
        'MATIN'  => ['SectionMATIN', 'primary'],
        'APREM'  => ['SectionAPREM', 'warning'],
    ];

    $key   = $map[$section][0] ?? ('Section' . $section);
    $color = $map[$section][1] ?? 'secondary';
    $label = $langs->trans($key);

    if ($mode === 0) {
        return $label;
    }

    return '<span class="badge badge-' . $color . '">' . $label . '</span>';
}

/**
 * Convertit une durée en minutes en format lisible "Xh Ymin"
 *
 * @param  int    $minutes Nombre de minutes
 * @return string          Ex: "7h 30min"
 */
function dolipointage_ecart_label($minutes, $avec_html = true)
{
    if ($minutes === null) {
        return $avec_html ? '<span class="opacitymedium">&mdash;</span>' : '';
    }

    $minutes = (int) $minutes;
    $abs     = abs($minutes);
    $val     = ($abs >= 60) ? dolipointage_format_duration($abs) : $abs . ' min';

    if ($minutes < 0) {
        // L'avance n'est pas une faute : couleur neutre, pas de rouge.
        $txt = $val . ' d\'avance';
        $col = '#2c6fa8';
    } elseif ($minutes > 0) {
        $txt = $val . ' de retard';
        $col = '#c0392b';
    } else {
        $txt = 'à l\'heure';
        $col = '#1E7A45';
    }

    return $avec_html
        ? '<span style="color:' . $col . ';font-size:12px;white-space:nowrap;">' . $txt . '</span>'
        : $txt;
}

/**
 * Durée en minutes formatée « 3h 05min ».
 *
 * @param  int    $minutes Minutes
 * @return string          Durée lisible
 */
function dolipointage_format_duration($minutes)
{
    if ($minutes <= 0) {
        return '0h 00min';
    }
    $h   = intdiv($minutes, 60);
    $min = $minutes % 60;
    return $h . 'h ' . str_pad($min, 2, '0', STR_PAD_LEFT) . 'min';
}

/**
 * Vérifie si le module DOLIPOINTAGE est activé
 *
 * @return bool
 */
function isModEnabled_dolipointage()
{
    global $conf;
    return !empty($conf->dolipointage->enabled);
}

/**
 * Prépare les onglets de navigation des pages admin du module.
 * Centralisé ici pour éviter toute double inclusion entre setup.php et about.php.
 *
 * @return array
 */
function dolipointage_admin_prepare_head()
{
    global $langs, $user;
    $langs->load('dolipointage@dolipointage');

    $h    = 0;
    $head = [];

    // Chaque onglet n'apparaît que si son écran est réellement accessible.
    // Sans ce filtre, un chef d'atelier détenant 'parametrer_employes' verrait
    // les onglets Paramètres généraux et Badges NFC pour se faire refouler
    // par accessforbidden() en cliquant dessus.
    if ($user->hasRight('dolipointage', 'administrer')) {
        $head[$h][0] = dol_buildpath('/dolipointage/admin/setup.php', 1);
        $head[$h][1] = 'Paramètres généraux';
        $head[$h][2] = 'setup';
        $h++;
    }

    if ($user->hasRight('dolipointage', 'parametrer_employes')) {
        $head[$h][0] = dol_buildpath('/dolipointage/admin/setup_employees.php', 1);
        $head[$h][1] = 'Paramètres employés';
        $head[$h][2] = 'employees';
        $h++;

        $head[$h][0] = dol_buildpath('/dolipointage/admin/planning.php', 1);
        $head[$h][1] = 'Plannings';
        $head[$h][2] = 'planning';
        $h++;
    }

    if ($user->hasRight('dolipointage', 'gerer_acces')) {
        $head[$h][0] = dol_buildpath('/dolipointage/admin/badges.php', 1);
        $head[$h][1] = 'Badges NFC';
        $head[$h][2] = 'badges';
        $h++;
    }

    if ($user->hasRight('dolipointage', 'consulter_tous')) {
        $head[$h][0] = dol_buildpath('/dolipointage/admin/about.php', 1);
        $head[$h][1] = $langs->trans('About');
        $head[$h][2] = 'about';
        $h++;
    }

    return $head;
}

// ─────────────────────────────────────────────────────────────────────
// PLANNING PRÉVISIONNEL
// Helpers partagés par l'écran de saisie et, à venir, par le moteur.
// ─────────────────────────────────────────────────────────────────────

/**
 * Libellés des jours, indexés comme date('N') : 1 = lundi … 7 = dimanche.
 *
 * @return array
 */
function dolipointage_jours_fr()
{
    return [
        1 => 'Lundi',   2 => 'Mardi',  3 => 'Mercredi', 4 => 'Jeudi',
        5 => 'Vendredi', 6 => 'Samedi', 7 => 'Dimanche',
    ];
}

/**
 * Charge le planning complet d'un employé, tous scénarios confondus.
 * Un jour de repos n'a simplement aucune entrée.
 *
 * @param  DoliDB $db      Base
 * @param  int    $fk_user Employé
 * @param  int    $entity  Entité (null = entité courante)
 * @return array           [scenario][jour_semaine][ordre] = ['debut'=>'HH:MM', 'fin'=>'HH:MM']
 */
function dolipointage_planning_fetch($db, $fk_user, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $out = [];
    $sql = "SELECT scenario, jour_semaine, ordre, heure_debut, heure_fin"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
        . " WHERE fk_user = " . (int) $fk_user
        . " AND entity = " . (int) $entity
        . " ORDER BY scenario ASC, jour_semaine ASC, ordre ASC";

    $res = $db->query($sql);
    if ($res) {
        while ($o = $db->fetch_object($res)) {
            $out[$o->scenario][(int) $o->jour_semaine][(int) $o->ordre] = [
                'debut' => substr($o->heure_debut, 0, 5),
                'fin'   => substr($o->heure_fin, 0, 5),
            ];
        }
        $db->free($res);
    }

    return $out;
}

/**
 * Durée d'un créneau en minutes à partir de deux heures 'HH:MM'.
 * Retourne 0 si l'un des deux est vide ou si la fin ne suit pas le début —
 * le franchissement de minuit n'est pas géré (contrainte ck_..._horaire).
 *
 * @param  string $debut 'HH:MM'
 * @param  string $fin   'HH:MM'
 * @return int           Minutes
 */
function dolipointage_creneau_minutes($debut, $fin)
{
    if (empty($debut) || empty($fin)) {
        return 0;
    }
    $d = explode(':', $debut);
    $f = explode(':', $fin);
    if (count($d) < 2 || count($f) < 2) {
        return 0;
    }
    $minutes = ((int) $f[0] * 60 + (int) $f[1]) - ((int) $d[0] * 60 + (int) $d[1]);

    return $minutes > 0 ? $minutes : 0;
}

/**
 * Synthèse des plannings de tous les employés, et comparaison des deux scénarios.
 *
 * La signature est une empreinte EXACTE des créneaux. Comparer les volumes
 * hebdomadaires ne suffirait pas : lundi 8h / mardi 0h et lundi 4h / mardi 4h
 * totalisent la même durée pour des plannings différents, et les déclarer
 * identiques désactiverait la bascule à tort.
 *
 * Centralisé ici : le tableau de bord n'a besoin que du décompte des bascules
 * utiles, l'écran Plannings de tout le détail, mais les deux doivent répondre
 * la même chose.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité (null = entité courante)
 * @return array          [fk_user => ['NORMAL'=>[...], 'DEGRADE'=>[...],
 *                         'saisi'=>bool, 'identique'=>bool, 'utile'=>bool]]
 */
function dolipointage_planning_synthese($db, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $out = [];
    $sql = "SELECT fk_user, scenario, COUNT(DISTINCT jour_semaine) AS nb_jours,"
        . " SUM(TIME_TO_SEC(TIMEDIFF(heure_fin, heure_debut))) AS secondes,"
        . " MD5(GROUP_CONCAT(CONCAT_WS('|', jour_semaine, ordre, heure_debut, heure_fin)"
        . "     ORDER BY jour_semaine, ordre SEPARATOR ';')) AS signature"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
        . " WHERE entity = " . (int) $entity
        . " GROUP BY fk_user, scenario";

    $res = $db->query($sql);
    if ($res) {
        while ($o = $db->fetch_object($res)) {
            $out[(int) $o->fk_user][$o->scenario] = [
                'jours'     => (int) $o->nb_jours,
                'minutes'   => (int) round(((float) $o->secondes) / 60),
                'signature' => $o->signature,
            ];
        }
        $db->free($res);
    }

    foreach ($out as $uid => $sc) {
        $n = isset($sc['NORMAL'])  ? $sc['NORMAL']  : null;
        $d = isset($sc['DEGRADE']) ? $sc['DEGRADE'] : null;

        $saisi     = ($d !== null);
        $identique = ($saisi && $n !== null && $d['signature'] === $n['signature']);

        $out[$uid]['saisi']     = $saisi;
        $out[$uid]['identique'] = $identique;
        $out[$uid]['utile']     = ($saisi && !$identique);
    }

    return $out;
}

/**
 * Période de bascule générale en cours, ou null s'il n'y en a pas.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité (null = entité courante)
 * @return object|null    Ligne de llx_dolipointage_scenario, ou null
 */
function dolipointage_scenario_periode_courante($db, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $sql = "SELECT rowid, scenario, date_debut, date_fin, motif, fk_user_maj"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE entity = " . (int) $entity
        . " AND fk_user IS NULL AND date_fin IS NULL"
        . " ORDER BY date_debut DESC, rowid DESC LIMIT 1";

    $res = $db->query($sql);
    if ($res) {
        if ($db->num_rows($res) > 0) {
            $obj = $db->fetch_object($res);
            $db->free($res);
            return $obj;
        }
        $db->free($res);
    }

    return null;
}

/**
 * Ouvre une période de bascule générale, à compter d'aujourd'hui.
 *
 * Une seule ligne, à fk_user NULL : un salarié embauché pendant la période est
 * ainsi couvert automatiquement.
 *
 * L'invariant « au plus une période ouverte » est vérifié ici, MariaDB
 * n'appliquant pas l'unicité sur les valeurs NULL : aucun index ne peut le
 * garantir à notre place.
 *
 * fk_user_maj retient l'AUTEUR DE L'OUVERTURE et n'est pas réécrit à la
 * fermeture : c'est la décision de basculer qui a de la valeur dans la trace.
 *
 * @param  DoliDB $db          Base
 * @param  string $scenario    'DEGRADE' (ou 'NORMAL', pour une période explicite)
 * @param  string $motif       Motif obligatoire, 255 caractères max
 * @param  int    $fk_user_maj Auteur
 * @param  int    $entity      Entité (null = entité courante)
 * @return bool                false si le scénario est invalide, le motif vide,
 *                             ou si une période est déjà ouverte
 */
function dolipointage_scenario_ouvrir($db, $scenario, $motif, $fk_user_maj, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $motif = trim((string) $motif);
    if (!in_array($scenario, ['NORMAL', 'DEGRADE'], true) || $motif === '') {
        return false;
    }
    if (dolipointage_scenario_periode_courante($db, $entity) !== null) {
        return false;
    }

    $today = dol_print_date(dol_now(), '%Y-%m-%d');

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " (entity, fk_user, scenario, date_debut, date_fin, motif, fk_user_maj, date_creation)"
        . " VALUES (" . (int) $entity . ", NULL, '" . $db->escape($scenario) . "',"
        . " '" . $db->escape($today) . "', NULL,"
        . " '" . $db->escape(dol_trunc($motif, 255, 'right', 'UTF-8', 1)) . "',"
        . " " . (int) $fk_user_maj . ", '" . $db->idate(dol_now()) . "')");
}

/**
 * Ferme la période de bascule générale en cours — retour au planning normal.
 *
 * date_fin est posée à AUJOURD'HUI : le jour du retour reste compté en
 * conditions anormales, l'atelier ayant travaillé sous ce régime au moins une
 * partie de la journée.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité (null = entité courante)
 * @return bool           false si aucune période n'est ouverte
 */
function dolipointage_scenario_clore($db, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $periode = dolipointage_scenario_periode_courante($db, $entity);
    if ($periode === null) {
        return false;
    }

    $today = dol_print_date(dol_now(), '%Y-%m-%d');

    return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " SET date_fin = '" . $db->escape($today) . "'"
        . " WHERE rowid = " . (int) $periode->rowid
        . " AND entity = " . (int) $entity);
}

/**
 * Pose la case « concerné par le pointage » d'un employé, en créant sa ligne de
 * configuration si elle n'existe pas encore.
 *
 * Centralisé ici parce que deux écrans écrivent cette valeur — la fiche employé
 * et la liste des plannings. Ce module a déjà payé le prix de deux copies d'un
 * même traitement qui ont fini par diverger.
 *
 * L'appelant reste responsable de la transaction.
 *
 * @param  DoliDB $db          Base
 * @param  int    $fk_user     Employé concerné
 * @param  int    $concerne    1 = dans le périmètre du pointage, 0 = hors périmètre
 * @param  int    $fk_user_maj Auteur de la modification
 * @param  int    $entity      Entité (null = entité courante)
 * @return bool                true si la ligne a bien été écrite
 */
function dolipointage_user_config_set_perimetre($db, $fk_user, $concerne, $fk_user_maj, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $fk_user  = (int) $fk_user;
    $concerne = $concerne ? 1 : 0;
    if ($fk_user <= 0) {
        return false;
    }

    $res    = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_user_config"
        . " WHERE fk_user = " . $fk_user
        . " AND entity = " . (int) $entity . " LIMIT 1");
    $exists = ($res && $db->num_rows($res) > 0);
    if ($res) {
        $db->free($res);
    }

    if ($exists) {
        return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_user_config"
            . " SET concerne_pointage = " . $concerne . ", fk_user_maj = " . (int) $fk_user_maj
            . " WHERE fk_user = " . $fk_user
            . " AND entity = " . (int) $entity);
    }

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_user_config"
        . " (entity, fk_user, concerne_pointage, date_creation, fk_user_maj)"
        . " VALUES (" . (int) $entity . ", " . $fk_user . ", " . $concerne . ","
        . " '" . $db->idate(dol_now()) . "', " . (int) $fk_user_maj . ")");
}

/**
 * Scénario applicable à une date donnée, pour l'atelier ou pour un employé.
 *
 * Deux niveaux de portée : une ligne à fk_user NULL vaut pour tout l'atelier,
 * une ligne nominative l'emporte sur elle — c'est ce qui permet d'exempter un
 * employé pendant une bascule générale. 'NORMAL' si aucune période ne couvre
 * la date.
 *
 * @param  DoliDB $db      Base
 * @param  int    $fk_user Employé visé (0 = ne consulter que la portée générale)
 * @param  string $date    'Y-m-d' (null = aujourd'hui)
 * @param  int    $entity  Entité (null = entité courante)
 * @return string          'NORMAL' ou 'DEGRADE'
 */
function dolipointage_scenario_actif($db, $fk_user = 0, $date = null, $entity = null)
{
    global $conf;

    // Les périodes sont chargées UNE fois par requête HTTP puis évaluées en
    // mémoire. Sans ce cache, le récapitulatif mensuel déclenchait une requête
    // par employé et par jour — plus de deux cents sur un tableau de bord à
    // sept employés, pour une table qui compte quelques lignes par an.
    //
    // Conséquence à connaître : une bascule enregistrée pendant la même requête
    // ne serait pas vue. Les actions d'ouverture et de fermeture redirigent
    // immédiatement, le cas ne se présente pas.
    static $cache = [];

    if ($entity === null) {
        $entity = $conf->entity;
    }
    if ($date === null) {
        $date = dol_print_date(dol_now(), '%Y-%m-%d');
    }

    if (!isset($cache[$entity])) {
        $cache[$entity] = [];
        $sql = "SELECT fk_user, scenario, date_debut, date_fin"
            . " FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
            . " WHERE entity = " . (int) $entity
            . " ORDER BY date_debut DESC, rowid DESC";

        $res = $db->query($sql);
        if ($res) {
            while ($obj = $db->fetch_object($res)) {
                $cache[$entity][] = [
                    'fk_user'    => ($obj->fk_user === null) ? null : (int) $obj->fk_user,
                    'scenario'   => $obj->scenario,
                    'date_debut' => $obj->date_debut,
                    'date_fin'   => $obj->date_fin,
                ];
            }
            $db->free($res);
        }
    }

    // Les lignes sont déjà triées de la plus récente à la plus ancienne : la
    // première qui couvre la date est la bonne. La portée individuelle l'emporte
    // sur la portée générale, quelle que soit son ancienneté.
    $indiv  = null;
    $global = null;
    foreach ($cache[$entity] as $p) {
        if ($p['date_debut'] > $date) { continue; }
        if ($p['date_fin'] !== null && $p['date_fin'] < $date) { continue; }

        if ($p['fk_user'] === null) {
            if ($global === null) { $global = $p; }
        } elseif ((int) $fk_user > 0 && $p['fk_user'] === (int) $fk_user) {
            if ($indiv === null) { $indiv = $p; }
        }
    }

    $retenu = ($indiv !== null) ? $indiv : $global;

    return ($retenu !== null) ? $retenu['scenario'] : 'NORMAL';
}

/**
 * Le mois de cette date est-il encore ouvert à l'écriture pour un salarié ?
 *
 * Règle arrêtée le 20/08/2026 : le mois en cours est ouvert, les mois passés
 * sont figés. Sans marqueur, sans case à cocher, sans action à déclencher —
 * le 1er du mois, le mois précédent se ferme de lui-même.
 *
 * Avec un délai de grâce, sans lequel la règle serait inapplicable : un
 * dépassement du 31 ne serait justifiable que si le salarié ouvrait son espace
 * le 31 même. La paie, elle, se clôture quelques jours après la fin du mois.
 *
 * Cette fonction est volontairement partagée : la même règle s'appliquera à la
 * suppression d'un pointage (§4.11 du reste-à-faire), et deux implémentations
 * de la même règle finiraient par diverger.
 *
 * Le gel ne concerne QUE le salarié. Le responsable écrit sur n'importe quel
 * mois : lui interdire d'expliquer alors qu'il peut modifier le pointage
 * lui-même serait incohérent.
 *
 * @param  string $date Date 'Y-m-d' de la journée concernée
 * @return bool         true si un salarié peut encore y écrire
 */
function dolipointage_mois_ouvert($date)
{
    $jour = substr((string) $date, 0, 10);
    if ($jour === '') {
        return false;
    }

    $mois_du_jour = substr($jour, 0, 7);
    $mois_courant = dol_print_date(dol_now(), '%Y-%m');

    // Mois en cours, ou postérieur : ouvert.
    if ($mois_du_jour >= $mois_courant) {
        return true;
    }

    // Mois précédent : ouvert tant qu'on est dans le délai de grâce.
    $mois_precedent = dol_print_date(dol_time_plus_duree(dol_now(), -1, 'm'), '%Y-%m');
    if ($mois_du_jour === $mois_precedent) {
        $grace = getDolGlobalInt('DOLIPOINTAGE_HSUP_JOURS_GRACE', 5);

        return ((int) dol_print_date(dol_now(), '%d')) <= $grace;
    }

    return false;
}

/**
 * Libellé expliquant pourquoi une journée n'est plus justifiable.
 *
 * Un bouton désactivé sans raison affichée est une impasse : le salarié ne sait
 * pas s'il s'agit d'un défaut ou d'une règle.
 *
 * @param  string $date Date 'Y-m-d'
 * @return string       Phrase courte, vide si le mois est ouvert
 */
function dolipointage_motif_mois_ferme($date)
{
    if (dolipointage_mois_ouvert($date)) {
        return '';
    }

    $grace = getDolGlobalInt('DOLIPOINTAGE_HSUP_JOURS_GRACE', 5);

    return 'Ce mois est clos. Les justifications se saisissent jusqu\'au '
        . $grace . ' du mois suivant. Voyez votre responsable, qui peut encore '
        . 'saisir pour vous.';
}
