<?php
/* Copyright (C) 2026 DOLIEXPERT
 *
 * Fonctions utilitaires du module DOLIPOINTAGE
 * Ce fichier est inclus par le descripteur modDolipointage.class.php
 */

if (!defined('SYSPATH') && !defined('DOL_DOCUMENT_ROOT')) {
    exit('No direct script access allowed');
}

/* ─────────────────────────────────────────────────────────────────────
 * LE MODULE CHARGE LUI-MÊME CE DONT IL A BESOIN — 24/09/2026
 *
 * dolipointage_mois_ouvert() appelle dol_time_plus_duree(), qui vit dans
 * core/lib/date.lib.php. Or :
 *
 *   - EN LIGNE DE COMMANDE, master.inc.php ne charge que functions.lib.php et
 *     security.lib.php. date.lib.php n'est PAS chargé ;
 *   - EN MODE WEB, main.inc.php ne le charge que dans un bloc conditionnel sur
 *     le changement d'heure. Ailleurs, il arrive par html.form.class.php ou
 *     commonobject.class.php, au hasard de ce que la page inclut.
 *
 * LES ÉCRANS MARCHAIENT DONC PAR EFFET DE BORD, pas par garantie. Le
 * 23/09/2026 à 20:00, le contrôle du soir du backup a planté sur
 * « Call to undefined function dol_time_plus_duree() » : le lot B est le
 * premier à appeler cette règle depuis le cron, et la faille dormait depuis
 * l'origine. Le vérificateur scratchpad/chk/verif_cli.py la trouve aussi dans
 * la version de production, où elle n'était jamais atteinte.
 *
 * Le require_once est idempotent et le fichier est déjà là dans la plupart des
 * pages web : le coût est nul, et le module ne dépend plus de son appelant.
 * ───────────────────────────────────────────────────────────────────── */
require_once DOL_DOCUMENT_ROOT . '/core/lib/date.lib.php';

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
 * Le même écart, pour une SORTIE — et il ne se dit pas avec les mêmes mots.
 *
 * Demande de CM Services du 01/09/2026. La symétrie mécanique aurait été
 * fausse : réemployer dolipointage_ecart_label() aurait écrit « 18 min de
 * retard », EN ROUGE, à un salarié resté dix-huit minutes de plus. Rester plus
 * longtemps n'est pas arriver en retard.
 *
 * Le signe change donc de sens, et pas seulement de calcul :
 *   négatif → parti AVANT la fin prévue
 *   positif → parti APRÈS
 *
 * Aucun rouge, dans aucun des deux cas. Un départ anticipé peut être un
 * rendez-vous, une fin de chantier, une autorisation ; l'accuser d'une couleur
 * avant qu'on sache pourquoi ferait de cette colonne un jugement au lieu d'un
 * constat. C'est au responsable d'en décider, pas à l'affichage.
 *
 * @param  int|null $minutes   Retour d'ecartSortie(), ou null
 * @param  bool     $avec_html Vrai pour l'affichage écran
 * @return string              Libellé prêt à afficher
 */
function dolipointage_ecart_sortie_label($minutes, $avec_html = true)
{
    if ($minutes === null) {
        return $avec_html ? '<span class="opacitymedium">&mdash;</span>' : '';
    }

    $minutes = (int) $minutes;
    $abs     = abs($minutes);
    $val     = ($abs >= 60) ? dolipointage_format_duration($abs) : $abs . ' min';

    if ($minutes < 0) {
        $txt = $val . ' avant la fin';
        $col = '#b45309';
    } elseif ($minutes > 0) {
        $txt = $val . ' après la fin';
        $col = '#2c6fa8';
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
 * Une durée en centièmes d'heure : 90 minutes → « 1,50 ».
 *
 * LA RÈGLE D'ARRONDI, ET ELLE N'EST PAS NÉGOCIABLE
 *
 * On additionne des MINUTES, et on ne convertit qu'UNE SEULE FOIS, à la fin.
 *
 * 1h20 vaut 1,3333 centième. Convertir chaque journée puis additionner les
 * arrondis fait dériver le total de plusieurs minutes sur un mois — sur un
 * document qui accompagne la paie. Cette fonction ne doit donc JAMAIS être
 * appelée sur une valeur destinée à être additionnée ensuite : elle s'applique
 * à un total déjà constitué.
 *
 * La virgule est le séparateur décimal français. Tout export qui l'utilise doit
 * séparer ses colonnes par autre chose qu'une virgule — le point-virgule.
 *
 * @param  int    $minutes Durée en minutes
 * @return string          Deux décimales, virgule décimale
 */
function dolipointage_format_centiemes($minutes)
{
    return number_format(((int) $minutes) / 60, 2, ',', '');
}

/**
 * Une durée dans le format demandé par l'utilisateur.
 *
 * @param  int    $minutes Durée en minutes
 * @param  string $format  'centiemes' ou n'importe quoi d'autre pour h/min
 * @return string
 */
function dolipointage_format_duree($minutes, $format = 'hm')
{
    return ($format === 'centiemes')
        ? dolipointage_format_centiemes($minutes)
        : dolipointage_format_duration($minutes);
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
/**
 * La version d'horaires en vigueur un jour donné, pour un employé.
 *
 * Constat 5.0. Une VERSION est l'ensemble des lignes de planning partageant
 * une même date_debut ; elle vaut jusqu'à ce qu'une suivante commence.
 *
 * Pendant du versionApplicable() de la classe, pour les écrans. Le moteur a
 * le sien, qui met la liste des versions en cache : il interroge le planning
 * trente et une fois par récapitulatif, alors qu'un écran le fait une fois.
 *
 * RETOURNE NULL AVANT LA PREMIÈRE VERSION — le module n'avait alors pas
 * d'horaire pour cet employé, et rien ne doit être inventé à sa place.
 *
 * @param  DoliDB   $db      Base
 * @param  int      $fk_user Employé
 * @param  string   $date    'Y-m-d'
 * @param  int|null $entity  Entité
 * @return string|null       Date de début de la version, ou null
 */
function dolipointage_planning_version_a_la_date($db, $fk_user, $date, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $res = $db->query("SELECT MAX(date_debut) AS version"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
        . " WHERE fk_user = " . (int) $fk_user
        . " AND entity = " . (int) $entity
        . " AND date_debut <= '" . $db->escape(substr((string) $date, 0, 10)) . "'");
    if (!$res) {
        return null;
    }
    $o = $db->fetch_object($res);
    $db->free($res);

    return (!empty($o->version)) ? substr($o->version, 0, 10) : null;
}

/**
 * Toutes les versions d'horaires d'un employé, de la plus récente à la plus
 * ancienne.
 *
 * Sert à l'écran de saisie : la version en tête est celle qu'on modifie, les
 * suivantes se consultent sans se toucher.
 *
 * @param  DoliDB   $db      Base
 * @param  int      $fk_user Employé
 * @param  int|null $entity  Entité
 * @return array             Dates 'Y-m-d', la plus récente en premier
 */
function dolipointage_planning_versions($db, $fk_user, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $out = [];
    $res = $db->query("SELECT DISTINCT date_debut"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
        . " WHERE fk_user = " . (int) $fk_user
        . " AND entity = " . (int) $entity
        . " ORDER BY date_debut DESC");
    if ($res) {
        while ($o = $db->fetch_object($res)) {
            $out[] = substr($o->date_debut, 0, 10);
        }
        $db->free($res);
    }

    return $out;
}

function dolipointage_planning_fetch($db, $fk_user, $entity = null, $version = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    // UNE SEULE VERSION À LA FOIS — constat 5.0.
    //
    // Sans ce filtre, l'écran de saisie afficherait les créneaux de toutes les
    // versions superposés : deux horaires du mardi matin dans la même case.
    // $version vaut null pour « celle en vigueur aujourd'hui », ce qui est le
    // besoin de l'écran ; une date pour consulter une version précédente.
    if ($version === null) {
        $version = dolipointage_planning_version_a_la_date($db, $fk_user, dol_print_date(dol_now(), '%Y-%m-%d'), $entity);
    }
    if ($version === null) {
        return [];   // aucun horaire saisi pour cet employé
    }

    $out = [];
    $sql = "SELECT scenario, jour_semaine, ordre, heure_debut, heure_fin"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning"
        . " WHERE fk_user = " . (int) $fk_user
        . " AND entity = " . (int) $entity
        . " AND date_debut = '" . $db->escape($version) . "'"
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

    // LA VERSION EN VIGUEUR AUJOURD'HUI, employé par employé — constat 5.0.
    //
    // Cette fonction agrège pour TOUS les employés à la fois : sans le
    // filtre, elle additionnerait les créneaux de toutes les versions et
    // annoncerait des semaines de quatre-vingts heures. La sous-requête
    // corrélée choisit, pour chaque employé, sa version applicable ce jour.
    $aujourdhui = dol_print_date(dol_now(), '%Y-%m-%d');

    $out = [];
    $sql = "SELECT p.fk_user, p.scenario, COUNT(DISTINCT p.jour_semaine) AS nb_jours,"
        . " SUM(TIME_TO_SEC(TIMEDIFF(p.heure_fin, p.heure_debut))) AS secondes,"
        . " MD5(GROUP_CONCAT(CONCAT_WS('|', p.jour_semaine, p.ordre, p.heure_debut, p.heure_fin)"
        . "     ORDER BY p.jour_semaine, p.ordre SEPARATOR ';')) AS signature"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_planning p"
        . " WHERE p.entity = " . (int) $entity
        . " AND p.date_debut = (SELECT MAX(v.date_debut)"
        . "                       FROM " . MAIN_DB_PREFIX . "dolipointage_planning v"
        . "                      WHERE v.fk_user = p.fk_user AND v.entity = p.entity"
        . "                        AND v.date_debut <= '" . $db->escape($aujourdhui) . "')"
        . " GROUP BY p.fk_user, p.scenario";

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

    // La période « courante » est celle qui COUVRE AUJOURD'HUI, et non plus
    // celle qui n'a pas de date de fin.
    //
    // Tant qu'une bascule ne pouvait qu'être ouverte puis close à la main, les
    // deux définitions se confondaient : une période sans fin était la seule
    // qui pût être en cours. Depuis qu'on peut lui donner une fin à l'avance —
    // demande du client du 26/08 — une période bornée peut très bien être en
    // cours aujourd'hui, et l'ancienne définition ne la voyait pas.
    $today = dol_print_date(dol_now(), '%Y-%m-%d');

    $sql = "SELECT rowid, scenario, date_debut, date_fin, motif, fk_user_maj"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE entity = " . (int) $entity
        . " AND fk_user IS NULL"
        . " AND date_debut <= '" . $db->escape($today) . "'"
        . " AND (date_fin IS NULL OR date_fin >= '" . $db->escape($today) . "')"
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
 * Les périodes de bascule générale qui ne sont pas encore terminées :
 * celle en cours, et celles annoncées pour plus tard.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité (null = entité courante)
 * @return array          Objets, de la plus proche à la plus lointaine
 */
function dolipointage_scenario_periodes_a_venir($db, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $today = dol_print_date(dol_now(), '%Y-%m-%d');

    $sql = "SELECT rowid, scenario, date_debut, date_fin, motif, fk_user_maj"
        . " FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE entity = " . (int) $entity
        . " AND fk_user IS NULL"
        . " AND (date_fin IS NULL OR date_fin >= '" . $db->escape($today) . "')"
        . " ORDER BY date_debut ASC, rowid ASC";

    $out = [];
    $res = $db->query($sql);
    if ($res) {
        while ($obj = $db->fetch_object($res)) { $out[] = $obj; }
        $db->free($res);
    }

    return $out;
}

/**
 * Ouvre une période de bascule générale, entre deux dates.
 *
 * Une seule ligne, à fk_user NULL : un salarié embauché pendant la période est
 * ainsi couvert automatiquement.
 *
 * DEUX RÈGLES, ET ELLES NE SE VALENT PAS
 *
 * Pas de rétroactivité. Une période déclarée sur des jours écoulés recalculerait
 * leur horaire théorique — et une justification déjà figée sur l'un d'eux
 * expliquerait alors un écart qui ne correspond plus au chiffre affiché. Le
 * figement ferait son travail, et le document deviendrait incompréhensible.
 * Décision du 26/08.
 *
 * Pas de chevauchement. Deux périodes couvrant le même jour donneraient deux
 * plannings applicables, et c'est la première rencontrée qui gagnerait — un
 * hasard d'ordre de tri décidant d'heures qui partent en paie. MariaDB
 * n'applique pas l'unicité sur les valeurs NULL : aucun index ne peut le
 * garantir à notre place, le contrôle est donc ici.
 *
 * fk_user_maj retient l'AUTEUR DE L'OUVERTURE et n'est pas réécrit à la
 * fermeture : c'est la décision de basculer qui a de la valeur dans la trace.
 *
 * @param  DoliDB $db          Base
 * @param  string $scenario    'DEGRADE' (ou 'NORMAL', pour une période explicite)
 * @param  string $motif       Motif obligatoire, 255 caractères max
 * @param  int    $fk_user_maj Auteur
 * @param  string $date_debut  'Y-m-d' ; vide = aujourd'hui
 * @param  string $date_fin    'Y-m-d' ; vide = sans fin annoncée
 * @param  int    $entity      Entité (null = entité courante)
 * @return true|string         true, ou le motif du refus, destiné à l'écran
 */
function dolipointage_scenario_ouvrir($db, $scenario, $motif, $fk_user_maj, $date_debut = '', $date_fin = '', $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $motif = trim((string) $motif);
    if (!in_array($scenario, ['NORMAL', 'DEGRADE'], true)) {
        return 'Scénario invalide.';
    }
    if ($motif === '') {
        return 'Le motif est obligatoire : c\'est lui qui rend l\'historique lisible dans six mois.';
    }

    $today      = dol_print_date(dol_now(), '%Y-%m-%d');
    $date_debut = trim((string) $date_debut);
    $date_fin   = trim((string) $date_fin);

    if ($date_debut === '') { $date_debut = $today; }

    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_debut)) {
        return 'Date de début invalide.';
    }
    if ($date_fin !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date_fin)) {
        return 'Date de fin invalide.';
    }
    if ($date_debut < $today) {
        return 'Une bascule ne se déclare pas sur des jours écoulés : elle réécrirait'
            . ' des heures déjà constatées, et parfois déjà justifiées.';
    }
    if ($date_fin !== '' && $date_fin < $date_debut) {
        return 'La date de fin précède la date de début.';
    }

    // Chevauchement : deux intervalles se recouvrent dès que chacun commence
    // avant la fin de l'autre. Une période sans fin est traitée comme allant
    // jusqu'à une date que personne n'atteindra.
    $fin_test = ($date_fin !== '') ? $date_fin : '9999-12-31';

    $sql_chev = "SELECT rowid, date_debut, date_fin FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE entity = " . (int) $entity
        . " AND fk_user IS NULL"
        . " AND date_debut <= '" . $db->escape($fin_test) . "'"
        . " AND COALESCE(date_fin, '9999-12-31') >= '" . $db->escape($date_debut) . "'"
        . " LIMIT 1";

    $res_chev = $db->query($sql_chev);
    if ($res_chev && $db->num_rows($res_chev) > 0) {
        $o = $db->fetch_object($res_chev);
        $db->free($res_chev);
        return 'Une période couvre déjà ces jours — du '
            . dol_print_date($db->jdate($o->date_debut), 'day')
            . ($o->date_fin ? ' au ' . dol_print_date($db->jdate($o->date_fin), 'day') : ', sans fin annoncée')
            . '. Close-la ou choisis d\'autres dates.';
    }
    if ($res_chev) { $db->free($res_chev); }

    $ok = $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " (entity, fk_user, scenario, date_debut, date_fin, motif, fk_user_maj, date_creation)"
        . " VALUES (" . (int) $entity . ", NULL, '" . $db->escape($scenario) . "',"
        . " '" . $db->escape($date_debut) . "',"
        . " " . ($date_fin !== '' ? "'" . $db->escape($date_fin) . "'" : "NULL") . ","
        . " '" . $db->escape(dol_trunc($motif, 255, 'right', 'UTF-8', 1)) . "',"
        . " " . (int) $fk_user_maj . ", '" . $db->idate(dol_now()) . "')");

    return $ok ? true : 'Enregistrement refusé par la base.';
}

/**
 * Annule une période ANNONCÉE, qui n'a pas encore commencé.
 *
 * Restreint aux périodes dont le premier jour est postérieur à aujourd'hui.
 * Une période qui n'a jamais pris effet n'est la trace de rien : la supprimer
 * n'efface aucun fait. Une période commencée, elle, a modifié des horaires
 * théoriques et se clôt — elle ne s'efface pas.
 *
 * @param  DoliDB $db     Base
 * @param  int    $rowid  Période visée
 * @param  int    $entity Entité (null = entité courante)
 * @return bool           false si la période a commencé, ou n'existe pas
 */
function dolipointage_scenario_annuler($db, $rowid, $entity = null)
{
    global $conf;
    if ($entity === null) {
        $entity = $conf->entity;
    }

    $today = dol_print_date(dol_now(), '%Y-%m-%d');

    $res = $db->query("DELETE FROM " . MAIN_DB_PREFIX . "dolipointage_scenario"
        . " WHERE rowid = " . (int) $rowid
        . " AND entity = " . (int) $entity
        . " AND fk_user IS NULL"
        . " AND date_debut > '" . $db->escape($today) . "'");

    // Le succès se mesure aux lignes touchées, pas au succès de la requête.
    //
    // La condition de date vit dans le WHERE : elle protège bien la donnée, une
    // période commencée n'est jamais supprimée. Mais un DELETE qui ne trouve
    // rien reste une requête RÉUSSIE. Rendre le résultat de query() faisait donc
    // annoncer « Période annulée » sur une période commencée — ou inexistante —
    // alors que rien n'avait bougé. La garde tenait, l'écran mentait.
    return $res && $db->affected_rows($res) > 0;
}

/**
 * Ferme la période de bascule générale en cours — retour au planning normal.
 *
 * date_fin est posée à AUJOURD'HUI : le jour du retour reste compté en
 * conditions anormales, l'atelier ayant travaillé sous ce régime au moins une
 * partie de la journée.
 *
 * Vaut aussi pour une période à qui l'on avait donné une fin plus lointaine :
 * elle est alors RACCOURCIE à aujourd'hui. Le retour au normal se constate, il
 * ne se planifie pas — si la canicule s'arrête plus tôt que prévu, c'est le
 * jour où on le constate qui fait foi.
 *
 * @param  DoliDB $db     Base
 * @param  int    $entity Entité (null = entité courante)
 * @return bool           false si aucune période ne couvre aujourd'hui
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

    // LES SEUILS SONT ÉCRITS EXPLICITEMENT, et c'est le point de cette ligne.
    //
    // Sans eux, MySQL applique la valeur par défaut des colonnes — 10 — alors
    // que le moteur applique DOLIPOINTAGE_RETARD_DEFAUT à qui n'a pas de ligne.
    // Ces deux valeurs n'ont aucune raison d'être égales : elle vaut 15 chez
    // CM Services.
    //
    // Conséquence relevée le 01/09/2026 en production : créer un planning
    // appelle cette fonction, donc crée la ligne, donc faisait tomber la
    // tolérance de l'employé de 15 à 10 minutes sans que personne ne l'ait
    // demandé. Trois employés sur quatre y sont passés le premier jour, et
    // deux salariés arrivant à la même minute n'étaient plus jugés pareil —
    // sur un document qui accompagne la paie.
    //
    // Troisième occurrence du constat 4.24, par une troisième porte. Toute
    // nouvelle écriture dans cette table doit nommer ces deux colonnes.
    $seuil = getDolGlobalInt('DOLIPOINTAGE_RETARD_DEFAUT', 10);

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_user_config"
        . " (entity, fk_user, concerne_pointage,"
        . "  seuil_retard_matin, seuil_retard_aprem,"
        . "  date_creation, fk_user_maj)"
        . " VALUES (" . (int) $entity . ", " . $fk_user . ", " . $concerne . ","
        . " " . $seuil . ", " . $seuil . ","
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


/* ─────────────────────────────────────────────────────────────────────
 * ÉTAT DU CONTRÔLE DU SOIR — constats 4.23 et 4.30
 *
 * Deux questions que personne ne pouvait poser au module : « a-t-il
 * tourné ? » et « a-t-il pu prévenir ? »
 *
 * POURQUOI CETTE TABLE, NI COLONNE NI CONSTANTE.
 * dolipointage_config est un magasin clé-valeur livré avec le module depuis
 * l'origine, présent sur les trois instances, et resté inutilisé. Il évite un
 * changement de schéma — donc un cycle d'étalonnage — pour une donnée qui
 * n'est ni de la paie ni de la configuration : c'est un état d'exploitation.
 * Une constante aurait suffi techniquement, mais celles que le module déclare
 * sont supprimées à sa désactivation (constat 4.7) : l'état de santé
 * disparaîtrait au moment précis où on viendrait le consulter.
 *
 * POURQUOI LE DERNIER PASSAGE, ET NON LE DERNIER ENVOI.
 * Le contrôle n'envoie rien les soirs sans anomalie ; ses canaux ne sont donc
 * éprouvés que lorsqu'il y a quelque chose à dire — six soirs consécutifs sans
 * le moindre envoi, du 27/08 au 01/09. Un indicateur fondé sur le dernier
 * envoi resterait muet pendant que les deux canaux sont morts.
 * ───────────────────────────────────────────────────────────────────── */

/** Clé unique de l'état du contrôle du soir dans dolipointage_config. */
define('DOLIPOINTAGE_CLE_ETAT_CONTROLE', 'CONTROLE_SOIR_ETAT');

/**
 * Clé de l'état des badges refusés pour double présentation — B-03.
 *
 * MÊME EMPLACEMENT QUE L'ÉTAT DU CONTRÔLE DU SOIR, et pour la même raison :
 * c'est un état de diagnostic, pas une donnée de paie. Il n'a pas sa place dans
 * la table des pointages — y écrire une ligne serait exactement ce qu'on vient
 * de retirer du badgeage : inventer un événement qui n'a pas eu lieu.
 *
 * Pas de migration : la table de configuration existe et porte déjà l'état du
 * contrôle du soir sous la même forme.
 */
define('DOLIPOINTAGE_CLE_REFUS_DELAI', 'REFUS_DELAI_ETAT');

/**
 * État du contrôle de rattrapage du matin — décision de Christophe DUCROS du
 * 14/11/2026.
 *
 * Même forme que les deux autres : un passage par jour, le dernier conservé.
 */
define('DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE', 'RATTRAPAGE_ETAT');

// ─────────────────────────────────────────────────────────────────────
// L'ANNEAU DES PASSAGES — 14/11/2026
// ─────────────────────────────────────────────────────────────────────
//
// CE QU'IL REMPLACE, ET POURQUOI. Les trois contrôles n'enregistraient que
// LEUR DERNIER passage : « on garde le dernier passage, pas leur histoire. La
// suite des passages vit dans le fichier journal de la tâche cron de
// l'hébergeur, qui reste la source de vérité sur cette instance. »
//
// Cette hypothèse était vraie chez LWS et elle est morte avec la migration :
// sur IONOS, ISPConfig vide son journal chaque nuit à 01:03 — mesuré, 200
// octets à 20:00, zéro le lendemain matin. La page « Voir le journal » ne
// pouvait donc plus montrer plus d'une journée, là où nous avions un mois.
//
// TROIS RAISONS DE METTRE L'HISTOIRE EN BASE PLUTÔT QUE DE RÉPARER LE FICHIER.
//
//   1. Ça ne dépend de personne. Une redirection « >> » dans l'interface de
//      l'hébergeur, n'importe qui peut l'effacer en éditant la tâche pour une
//      autre raison — et le journal s'arrêterait EN SILENCE. C'est la famille
//      de panne du 23/08 : un dispositif qui échoue sans le dire.
//   2. Ça survit au prochain hébergeur. On vient de perdre un mois
//      d'historique en changeant de serveur ; la base, elle, a été migrée.
//   3. ET SURTOUT, ÇA REND DÉTECTABLE CE QUI COMPTE : « le contrôle n'a pas
//      tourné depuis N jours ». Aucun fichier ne sait le dire, puisqu'un
//      fichier vide ne se distingue pas d'un fichier absent. Le contrôle du
//      soir sait déjà annoncer « Reprise après 3 jours sans passage » — il
//      l'a fait le 14/11 au matin sur le staging —, mais seulement depuis son
//      dernier passage connu. L'anneau le généralise aux trois contrôles.
//
// LE FICHIER GARDE UN RÔLE, et un seul : ce qui se passe AVANT que PHP puisse
// écrire — une erreur fatale dans le chargement du cœur, la ligne ÉCHEC des
// lanceurs. La base répond « est-ce que ça a tourné », le fichier répond
// « est-ce que ça a planté ». Ce n'est plus le socle, c'est le complément.

/**
 * Nombre de passages conservés par contrôle.
 *
 * Trois mois environ — la même durée que les sauvegardes du serveur. Au-delà,
 * les plus anciens sortent.
 */
define('DOLIPOINTAGE_JOURNAL_MAX', 90);

/**
 * Plafond en octets, en second rideau.
 *
 * param_value est en TEXT, soit 65 535 octets, et 90 passages pèsent environ
 * 22 Ko — large. Mais un état qui grossirait un jour (une liste de salariés,
 * un message) ferait silencieusement tronquer la colonne par MySQL, et c'est
 * TOUT l'anneau qui deviendrait illisible. On préfère perdre les passages les
 * plus anciens que la valeur entière.
 */
define('DOLIPOINTAGE_JOURNAL_OCTETS_MAX', 48 * 1024);

/**
 * La clé de journal correspondant à une clé d'état, ou null.
 *
 * LISTE EXPLICITE, et non « toute clé qui passe ». La fonction d'écriture
 * générique pourrait servir demain à autre chose qu'un passage de contrôle —
 * les refus de délai, eux, ont déjà leurs propres fonctions. Seules ces trois
 * clés sont des PASSAGES, et seules elles alimentent un anneau.
 *
 * @param  string      $cle_etat
 * @return string|null
 */
function dolipointage_journal_cle($cle_etat)
{
    $map = [
        DOLIPOINTAGE_CLE_ETAT_CONTROLE   => 'JOURNAL_SOIR',
        DOLIPOINTAGE_CLE_ETAT_MUETTE     => 'JOURNAL_MUETTE',
        DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE => 'JOURNAL_RATTRAPAGE',
    ];

    return $map[(string) $cle_etat] ?? null;
}

/**
 * Les libellés des trois contrôles, écrits une seule fois.
 *
 * @return array clé d'état => libellé
 */
function dolipointage_journal_libelles()
{
    return [
        DOLIPOINTAGE_CLE_ETAT_CONTROLE   => 'Contrôle du soir',
        DOLIPOINTAGE_CLE_ETAT_MUETTE     => 'Alerte pointeuse muette',
        DOLIPOINTAGE_CLE_ETAT_RATTRAPAGE => 'Rattrapage du matin',
    ];
}

/**
 * Ajoute un passage à l'anneau de son contrôle.
 *
 * APPELÉE PAR LES DEUX FONCTIONS D'ÉCRITURE DE L'ÉTAT, et pas par les onze
 * endroits qui les appellent. Les trois contrôles enregistrent leur passage à
 * onze endroits selon ce qu'ils trouvent ; ajouter l'anneau chez chacun serait
 * onze occasions d'en oublier un, et un passage absent de l'anneau se lirait
 * comme un contrôle qui n'a pas tourné. La semaine du 12 au 14/11 a produit
 * cinq défauts de cette exacte famille.
 *
 * @param  DoliDB   $db
 * @param  string   $cle_etat Clé de l'état du contrôle
 * @param  array    $etat     L'état qui vient d'être écrit
 * @param  int|null $entity
 * @return bool               Vrai si écrit, faux si cette clé n'a pas d'anneau
 */
function dolipointage_journal_ajouter($db, $cle_etat, array $etat, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $cle_j = dolipointage_journal_cle($cle_etat);
    if ($cle_j === null) {
        return false;
    }

    $liste = dolipointage_journal_lire($db, $cle_etat, $entity);

    // Le plus récent en tête : c'est l'ordre de lecture, et il évite de
    // renverser la liste à chaque affichage.
    array_unshift($liste, $etat);
    $liste = array_slice($liste, 0, DOLIPOINTAGE_JOURNAL_MAX);

    // Le plafond d'octets : on retire par la fin — les plus anciens — tant que
    // la valeur ne tient pas.
    $valeur = json_encode($liste, JSON_UNESCAPED_UNICODE);
    while (strlen($valeur) > DOLIPOINTAGE_JOURNAL_OCTETS_MAX && count($liste) > 1) {
        array_pop($liste);
        $valeur = json_encode($liste, JSON_UNESCAPED_UNICODE);
    }

    $cle_sql = $db->escape($cle_j);
    $res     = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $cle_sql . "' AND entity = " . (int) $entity . " LIMIT 1");
    $existe  = ($res && $db->num_rows($res) > 0);
    if ($res) { $db->free($res); }

    if ($existe) {
        return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_config"
            . " SET param_value = '" . $db->escape($valeur) . "'"
            . " WHERE param_key = '" . $cle_sql . "' AND entity = " . (int) $entity);
    }

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_config"
        . " (entity, param_key, param_value, date_creation) VALUES ("
        . (int) $entity . ", '" . $cle_sql . "', '" . $db->escape($valeur) . "', '"
        . $db->idate(dol_now()) . "')");
}

/**
 * Les passages d'un contrôle, du plus récent au plus ancien.
 *
 * Une valeur illisible est traitée comme une absence d'historique, ce qu'elle
 * est en pratique : un écran ne doit pas casser sur un JSON abîmé.
 *
 * @param  DoliDB   $db
 * @param  string   $cle_etat
 * @param  int|null $entity
 * @return array
 */
function dolipointage_journal_lire($db, $cle_etat, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $cle_j = dolipointage_journal_cle($cle_etat);
    if ($cle_j === null) {
        return [];
    }

    $res = $db->query("SELECT param_value FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $db->escape($cle_j) . "' AND entity = " . (int) $entity . " LIMIT 1");
    if (!$res || !$db->num_rows($res)) {
        if ($res) { $db->free($res); }
        return [];
    }
    $obj = $db->fetch_object($res);
    $db->free($res);

    $liste = json_decode((string) $obj->param_value, true);

    return is_array($liste) ? $liste : [];
}

/**
 * Depuis combien de jours ce contrôle n'a-t-il pas tourné ?
 *
 * C'EST LA RAISON D'ÊTRE DE TOUT CE DISPOSITIF. Un fichier journal ne peut pas
 * répondre à cette question : un fichier vide ne se distingue pas d'un fichier
 * absent, ni d'une tâche cron supprimée. Une liste de passages datés, si.
 *
 * Le calcul se fait en JOURS CIVILS et non en heures : un contrôle du soir qui
 * passe à 20:00 et qu'on regarde le lendemain à 09:00 a treize heures, mais il
 * a bien tourné « hier ». C'est la question que se pose un humain.
 *
 * @param  DoliDB   $db
 * @param  string   $cle_etat
 * @param  int|null $entity
 * @return array    ['dernier' => 'Y-m-d H:i:s'|null, 'jours' => int|null, 'nb' => int]
 */
function dolipointage_journal_silence($db, $cle_etat, $entity = null)
{
    $liste = dolipointage_journal_lire($db, $cle_etat, $entity);

    $out = ['dernier' => null, 'jours' => null, 'nb' => count($liste)];
    foreach ($liste as $e) {
        if (!empty($e['dt'])) {
            $out['dernier'] = (string) $e['dt'];
            break;
        }
    }
    if ($out['dernier'] === null) {
        return $out;
    }

    $j_dernier = substr($out['dernier'], 0, 10);
    $j_today   = dol_print_date(dol_now(), '%Y-%m-%d');
    $out['jours'] = (int) round((strtotime($j_today) - strtotime($j_dernier)) / 86400);

    return $out;
}

/**
 * Nombre de refus conservés. Au-delà, les plus anciens sortent.
 *
 * C'est une trace de diagnostic — « est-ce que ça arrive souvent, et à qui » —
 * et non un journal. Vingt lignes suffisent à répondre ; mille rendraient la
 * valeur illisible et la ligne de configuration énorme.
 */
define('DOLIPOINTAGE_REFUS_DELAI_MAX', 20);

/**
 * Lit l'état du dernier passage du contrôle du soir.
 *
 * @param  DoliDB   $db     Base
 * @param  int|null $entity Entité, celle du contexte par défaut
 * @return array|null       L'état, ou null si le contrôle n'a jamais tourné
 */
/**
 * Les derniers badges refusés faute de délai — B-03.
 *
 * @param  DoliDB   $db
 * @param  int|null $entity
 * @return array            Liste de ['dt','fk_user','secondes'], la plus récente d'abord
 */
function dolipointage_refus_delai_lire($db, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $sql = "SELECT param_value FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $db->escape(DOLIPOINTAGE_CLE_REFUS_DELAI) . "'"
        . " AND entity = " . (int) $entity . " LIMIT 1";

    $res = $db->query($sql);
    if (!$res || $db->num_rows($res) === 0) {
        if ($res) { $db->free($res); }
        return [];
    }
    $obj = $db->fetch_object($res);
    $db->free($res);

    $liste = json_decode((string) $obj->param_value, true);

    return is_array($liste) ? $liste : [];
}

/**
 * Consigne un badge refusé faute de délai — B-03.
 *
 * Le plus récent en tête, la liste plafonnée. Le refus n'est PAS un événement de
 * pointage : il n'a pas eu lieu, et rien ne doit laisser croire le contraire.
 *
 * @param  DoliDB   $db
 * @param  int      $fk_user
 * @param  int      $secondes  Écart avec le badge précédent
 * @param  int|null $entity
 * @return bool
 */
function dolipointage_refus_delai_ecrire($db, $fk_user, $secondes, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $liste = dolipointage_refus_delai_lire($db, $entity);
    array_unshift($liste, [
        'dt'       => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S'),
        'fk_user'  => (int) $fk_user,
        'secondes' => (int) $secondes,
    ]);
    $liste = array_slice($liste, 0, DOLIPOINTAGE_REFUS_DELAI_MAX);

    $valeur = json_encode($liste, JSON_UNESCAPED_UNICODE);
    $cle    = $db->escape(DOLIPOINTAGE_CLE_REFUS_DELAI);

    $res    = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $cle . "' AND entity = " . (int) $entity . " LIMIT 1");
    $existe = ($res && $db->num_rows($res) > 0);
    if ($res) { $db->free($res); }

    if ($existe) {
        return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_config"
            . " SET param_value = '" . $db->escape($valeur) . "'"
            . " WHERE param_key = '" . $cle . "' AND entity = " . (int) $entity);
    }

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_config"
        . " (entity, param_key, param_value, date_creation) VALUES ("
        . (int) $entity . ", '" . $cle . "', '" . $db->escape($valeur) . "', '"
        . $db->idate(dol_now()) . "')");
}

function dolipointage_etat_controle_lire($db, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $res = $db->query("SELECT param_value FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $db->escape(DOLIPOINTAGE_CLE_ETAT_CONTROLE) . "'"
        . " AND entity = " . (int) $entity . " LIMIT 1");
    if (!$res || $db->num_rows($res) === 0) {
        if ($res) { $db->free($res); }
        return null;
    }
    $obj = $db->fetch_object($res);
    $db->free($res);

    // Une valeur illisible ne doit pas casser l'écran qui l'affiche : on la
    // traite comme une absence d'état, ce qu'elle est en pratique.
    $etat = json_decode((string) $obj->param_value, true);

    return (is_array($etat) && !empty($etat['dt'])) ? $etat : null;
}

/**
 * Enregistre le passage qui vient d'avoir lieu.
 *
 * Écrase : on garde le dernier passage, pas leur histoire. La suite des
 * passages vit dans le fichier journal de la tâche cron de l'hébergeur, qui
 * reste la source de vérité sur cette instance.
 *
 * @param  DoliDB   $db     Base
 * @param  array    $etat   État à conserver
 * @param  int|null $entity Entité
 * @return bool             Vrai si écrit
 */
function dolipointage_etat_controle_ecrire($db, array $etat, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    // ── LE REPÈRE DU RATTRAPAGE — 14/11/2026 ────────────────────────────
    //
    // POURQUOI ICI, ET NON CHEZ LES APPELANTS. Le contrôle du soir enregistre
    // son passage à TROIS endroits, selon ce qu'il a trouvé. Poser le repère
    // chez chacun, c'est trois occasions d'en oublier un — et un passage sans
    // repère ferait rapporter deux fois les mêmes badges le lendemain matin.
    // Cette semaine a produit cinq défauts de cette exacte famille. Il n'y a
    // donc qu'un endroit, et c'est celui par lequel tout le monde passe.
    //
    // POURQUOI UN rowid, ET NON UNE HEURE. La question à laquelle le contrôle
    // de 6h doit répondre est « cette ligne existait-elle quand le contrôle du
    // soir est passé ? ». Un identifiant auto-incrémenté y répond exactement,
    // sans fuseau horaire et sans arithmétique de dates. Et il répond juste
    // dans un cas qu'aucune colonne de date ne couvre : une pointeuse qui a
    // bufferisé pendant une coupure réseau et poste à 21h des badges
    // horodatés 18h — le contrôle du soir ne les a pas vus, le rowid le dit.
    //
    // ÉCRIT APRÈS LE TRAVAIL DU SOIR, donc les lignes que le contrôle vient de
    // poser lui-même — les sorties manquantes — sont en deçà du repère et ne
    // seront pas rapportées comme des nouveautés.
    if (!isset($etat['dernier_rowid'])) {
        $etat['dernier_rowid'] = 0;
        $res_r = $db->query("SELECT MAX(rowid) AS m FROM " . MAIN_DB_PREFIX
            . "dolipointage_events WHERE entity = " . (int) $entity);
        if ($res_r) {
            $o_r = $db->fetch_object($res_r);
            $etat['dernier_rowid'] = (int) $o_r->m;
            $db->free($res_r);
        }
    }

    // L'ANNEAU, ALIMENTÉ ICI ET NULLE PART AILLEURS — voir
    // dolipointage_journal_ajouter(). Trois endroits appellent cette fonction
    // selon ce que le contrôle du soir a trouvé ; un seul écrit l'anneau.
    dolipointage_journal_ajouter($db, DOLIPOINTAGE_CLE_ETAT_CONTROLE, $etat, $entity);

    $valeur = json_encode($etat, JSON_UNESCAPED_UNICODE);
    $cle    = $db->escape(DOLIPOINTAGE_CLE_ETAT_CONTROLE);

    $res    = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $cle . "' AND entity = " . (int) $entity . " LIMIT 1");
    $existe = ($res && $db->num_rows($res) > 0);
    if ($res) { $db->free($res); }

    if ($existe) {
        return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_config"
            . " SET param_value = '" . $db->escape($valeur) . "'"
            . " WHERE param_key = '" . $cle . "' AND entity = " . (int) $entity);
    }

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_config"
        . " (entity, param_key, param_value, date_creation) VALUES ("
        . (int) $entity . ", '" . $cle . "', '" . $db->escape($valeur) . "', '"
        . $db->idate(dol_now()) . "')");
}

/**
 * Ce que le tableau de bord doit dire du contrôle du soir — ou rien.
 *
 * MUET QUAND TOUT VA BIEN, et c'est la règle qui décide de son utilité. Un
 * bandeau permanent annonçant que tout est normal cesse d'être lu en trois
 * jours, et c'est le premier jour anormal qu'on rate.
 *
 * @param  DoliDB $db Base
 * @return array|null ['ton','titre','detail'], ou null s'il n'y a rien à dire
 */
function dolipointage_controle_soir_alerte($db)
{
    $etat = dolipointage_etat_controle_lire($db);

    // Jamais tourné : on ne crie pas au loup sur une instance qu'on vient
    // d'installer. L'écran Paramètres explique où se règle la tâche.
    if ($etat === null) { return null; }

    $ts = strtotime($etat['dt']);
    if (!$ts) { return null; }

    // 36 heures : plus d'un jour, moins de deux. Un contrôle quotidien qui a
    // sauté un soir se voit dès le lendemain matin, sans qu'un décalage
    // d'horaire ou un changement d'heure ne déclenche une fausse alerte.
    $heures = (dol_now() - $ts) / 3600;
    if ($heures > 36) {
        $jours = max(1, (int) round($heures / 24));
        return [
            'ton'    => 'grave',
            'titre'  => 'Le contrôle du soir n\'a pas tourné depuis ' . $jours
                . ' jour' . ($jours > 1 ? 's' : ''),
            'detail' => 'Dernier passage le ' . dol_print_date($ts, 'dayhour')
                . '. Les sorties manquantes ne sont plus détectées et personne n\'est'
                . ' prévenu. La tâche est celle de l\'hébergeur, pas celle de Dolibarr'
                . ' — voyez les Paramètres du module.',
        ];
    }

    // Un canal en échec. Le travail s'est déclaré réussi parce que l'autre est
    // passé — c'est le bon choix, mais l'échec doit se voir quelque part.
    $rates = [];
    if (isset($etat['mail']) && $etat['mail'] !== true) { $rates[] = 'e-mail'; }
    if (isset($etat['tg'])   && $etat['tg']   !== true) { $rates[] = 'Telegram'; }

    if (!empty($rates) && !empty($etat['envoi'])) {
        $deux   = (count($rates) === 2);
        $raison = '';
        if (!$deux) {
            $r = ($rates[0] === 'Telegram') ? ($etat['tg'] ?? '') : ($etat['mail'] ?? '');
            if (is_string($r) && $r !== '') { $raison = ' (' . $r . ')'; }
        }
        return [
            'ton'   => $deux ? 'grave' : 'attention',
            'titre' => $deux
                ? 'Le contrôle du soir n\'a pu prévenir par aucun canal'
                : 'Le contrôle du soir n\'a pas pu envoyer sur ' . $rates[0],
            'detail' => 'Passage du ' . dol_print_date($ts, 'dayhour') . ' : '
                . (int) ($etat['manquants'] ?? 0) . ' sortie(s) manquante(s) à signaler, '
                . implode(' et ', $rates) . ' en échec' . $raison . '.'
                . ($deux ? ' Personne n\'a été prévenu.' : ''),
        ];
    }

    return null;
}

// ─────────────────────────────────────────────────────────────────────
// LOT B — 22/09/2026
// ─────────────────────────────────────────────────────────────────────

/**
 * Clé de l'état de l'alerte « pointeuse muette » — une décision par jour.
 */
define('DOLIPOINTAGE_CLE_ETAT_MUETTE', 'POINTEUSE_MUETTE_ETAT');

/**
 * Lit un état JSON rangé dans la table de configuration du module.
 *
 * Même emplacement et même forme que l'état du contrôle du soir : un état de
 * diagnostic, pas une donnée de paie.
 *
 * @param  DoliDB   $db
 * @param  string   $cle
 * @param  int|null $entity
 * @return array|null       L'état, ou null s'il n'existe pas ou est illisible
 */
function dolipointage_etat_cle_lire($db, $cle, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    $res = $db->query("SELECT param_value FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $db->escape($cle) . "'"
        . " AND entity = " . (int) $entity . " LIMIT 1");
    if (!$res || $db->num_rows($res) === 0) {
        if ($res) { $db->free($res); }
        return null;
    }
    $obj = $db->fetch_object($res);
    $db->free($res);

    $etat = json_decode((string) $obj->param_value, true);

    return is_array($etat) ? $etat : null;
}

/**
 * Écrit un état JSON dans la table de configuration du module. Écrase.
 *
 * @param  DoliDB   $db
 * @param  string   $cle
 * @param  array    $etat
 * @param  int|null $entity
 * @return bool
 */
function dolipointage_etat_cle_ecrire($db, $cle, array $etat, $entity = null)
{
    global $conf;
    if ($entity === null) { $entity = $conf->entity; }

    // L'anneau du contrôle concerné, s'il en a un : l'alerte muette et le
    // rattrapage passent par ici, à huit endroits au total. Un seul écrit
    // l'anneau. Une clé qui n'est pas un passage n'en reçoit pas.
    dolipointage_journal_ajouter($db, $cle, $etat, $entity);

    $valeur = json_encode($etat, JSON_UNESCAPED_UNICODE);
    $c      = $db->escape($cle);

    $res    = $db->query("SELECT rowid FROM " . MAIN_DB_PREFIX . "dolipointage_config"
        . " WHERE param_key = '" . $c . "' AND entity = " . (int) $entity . " LIMIT 1");
    $existe = ($res && $db->num_rows($res) > 0);
    if ($res) { $db->free($res); }

    if ($existe) {
        return (bool) $db->query("UPDATE " . MAIN_DB_PREFIX . "dolipointage_config"
            . " SET param_value = '" . $db->escape($valeur) . "'"
            . " WHERE param_key = '" . $c . "' AND entity = " . (int) $entity);
    }

    return (bool) $db->query("INSERT INTO " . MAIN_DB_PREFIX . "dolipointage_config"
        . " (entity, param_key, param_value, date_creation) VALUES ("
        . (int) $entity . ", '" . $c . "', '" . $db->escape($valeur) . "', '"
        . $db->idate(dol_now()) . "')");
}

/**
 * Le jour de la semaine, abrégé et en français : 'lun.', 'mar.', …
 *
 * PAS dol_print_date('%a'), ET C'EST LE POINT DE CETTE FONCTION. Le cœur y
 * remplace %a par les trois premières lettres de $langs->trans('Day'.$w). En
 * ligne de commande, master.inc.php crée $langs mais NE CHARGE AUCUN FICHIER DE
 * LANGUE : trans() rend sa propre clé, et le message du soir du 29/09/2026
 * annonçait « Karine VIAL — Day 01/09/2026 » sur ses huit lignes.
 *
 * Même famille que le require_once de date.lib.php : ce qui marche dans les
 * écrans ne marche pas dans le cron. Le message étant écrit en français en dur,
 * faire dépendre un seul mot d'une traduction n'avait rien à protéger.
 *
 * @param  string $date 'Y-m-d'
 * @return string       'lun.' … 'dim.', ou '' si la date est illisible
 */
function dolipointage_jour_court($date)
{
    static $jours = ['lun.', 'mar.', 'mer.', 'jeu.', 'ven.', 'sam.', 'dim.'];

    $ts = strtotime(substr((string) $date, 0, 10));

    return $ts ? $jours[(int) date('N', $ts) - 1] : '';
}

/**
 * Le pays de la société, tel que Dolibarr le range : '1:FR:France'.
 *
 * Lu dans la constante et non dans $mysoc : le contrôle du soir tourne en ligne
 * de commande, et la constante est la source des deux.
 *
 * @return array ['id' => int, 'code' => string] — id 0 si non renseigné
 */
function dolipointage_pays_societe()
{
    $v = explode(':', getDolGlobalString('MAIN_INFO_SOCIETE_COUNTRY', ''));

    return ['id' => (int) ($v[0] ?? 0), 'code' => (string) ($v[1] ?? '')];
}

/**
 * Le dimanche de Pâques, minuit GMT.
 *
 * Même valeur que getGMTEasterDatetime() de Dolibarr, qui appelle easter_days()
 * de l'extension PHP « calendar ». Si l'extension manque, la fonction de
 * Dolibarr s'arrête sur une erreur fatale ; ici on calcule sans elle
 * (algorithme grégorien anonyme, dit de Meeus).
 *
 * @param  int $annee
 * @return int
 */
function dolipointage_paques_gmt($annee)
{
    $annee = (int) $annee;
    if (function_exists('easter_days')) {
        return gmmktime(0, 0, 0, 3, 21, $annee) + easter_days($annee) * 86400;
    }
    $a = $annee % 19;
    $b = intdiv($annee, 100);
    $c = $annee % 100;
    $d = intdiv($b, 4);
    $e = $b % 4;
    $f = intdiv($b + 8, 25);
    $g = intdiv($b - $f + 1, 3);
    $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4);
    $k = $c % 4;
    $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
    $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $mois = intdiv($h + $l - 7 * $m + 114, 31);
    $jour = (($h + $l - 7 * $m + 114) % 31) + 1;

    return gmmktime(0, 0, 0, $mois, $jour, $annee);
}

/**
 * Les règles calculées que Dolibarr 22 reconnaît, et leur écart à Pâques en
 * jours. 'genevafast' est à part : il ne dépend pas de Pâques.
 *
 * @return array
 */
function dolipointage_feries_regles_connues()
{
    return [
        'easter'          => ['ecart' => 0,    'libelle' => 'dimanche de Pâques'],
        'eastermonday'    => ['ecart' => 1,    'libelle' => 'lundi de Pâques'],
        'goodfriday'      => ['ecart' => -2,   'libelle' => 'vendredi saint'],
        'viernessanto'    => ['ecart' => -2,   'libelle' => 'vendredi saint'],
        'ascension'       => ['ecart' => 39,   'libelle' => 'Ascension (Pâques + 39 j)'],
        'pentecost'       => ['ecart' => 49,   'libelle' => 'DIMANCHE de Pentecôte (Pâques + 49 j)'],
        'pentecotemonday' => ['ecart' => 50,   'libelle' => 'lundi de Pentecôte (Pâques + 50 j)'],
        'fronleichnam'    => ['ecart' => 60,   'libelle' => 'Fête-Dieu (Pâques + 60 j)'],
        'genevafast'      => ['ecart' => null, 'libelle' => 'Jeûne genevois'],
    ];
}

/**
 * Les lignes actives du dictionnaire « Jours fériés » que le pointage applique :
 * communes (sans pays) et celles du pays de la société.
 *
 * MÊME FILTRE QUE num_public_holiday() de Dolibarr 22 (core/lib/date.lib.php) :
 * active = 1, fk_country IN (0, pays), entity IN (0, entités 'holiday').
 *
 * @param  DoliDB $db
 * @return array  [['id','code','pays','dayrule','year','month','day'], …]
 */
function dolipointage_feries_lignes($db)
{
    static $cache = null;
    if ($cache !== null) {
        return $cache;
    }

    $pays  = dolipointage_pays_societe();
    $cache = [];
    $res   = $db->query("SELECT h.id, h.code, h.fk_country, c.code AS pays, h.dayrule, h.year, h.month, h.day"
        . " FROM " . MAIN_DB_PREFIX . "c_hrm_public_holiday h"
        . " LEFT JOIN " . MAIN_DB_PREFIX . "c_country c ON c.rowid = h.fk_country"
        . " WHERE h.active = 1"
        . " AND h.fk_country IN (0" . ($pays['id'] > 0 ? ", " . (int) $pays['id'] : "") . ")"
        . " AND h.entity IN (0, " . getEntity('holiday') . ")"
        . " ORDER BY h.fk_country ASC, h.month ASC, h.day ASC, h.code ASC");
    if ($res) {
        while ($o = $db->fetch_object($res)) {
            $cache[] = [
                'id'      => (int) $o->id,
                'code'    => (string) $o->code,
                'pays'    => ((int) $o->fk_country > 0) ? (string) $o->pays : '',
                'dayrule' => (string) $o->dayrule,
                'year'    => (int) $o->year,
                'month'   => (int) $o->month,
                'day'     => (int) $o->day,
            ];
        }
        $db->free($res);
    }

    return $cache;
}

/**
 * La date qu'une ligne du dictionnaire donne pour une année.
 *
 * Mêmes règles que num_public_holiday() : une date fixe (dayrule vide ou
 * 'date') vaut pour toutes les années si year = 0, sinon pour la sienne ; une
 * règle calculée vaut chaque année, et Dolibarr ignore alors la colonne year.
 *
 * @param  array  $ligne Une ligne de dolipointage_feries_lignes()
 * @param  int    $annee
 * @return string|null   'Y-m-d', ou null si pas cette année-là ou règle inconnue
 */
function dolipointage_ferie_date(array $ligne, $annee)
{
    $annee = (int) $annee;
    $regle = $ligne['dayrule'];

    if ($regle === '' || $regle === 'date') {
        if ($ligne['year'] !== 0 && $ligne['year'] !== $annee) {
            return null;
        }
        return checkdate($ligne['month'], $ligne['day'], $annee)
            ? sprintf('%04d-%02d-%02d', $annee, $ligne['month'], $ligne['day'])
            : null;
    }

    $connues = dolipointage_feries_regles_connues();
    if (!isset($connues[$regle])) {
        return null;   // Dolibarr l'ignore aussi
    }
    if ($regle === 'genevafast') {
        // Recopie de Dolibarr : le jeudi qui suit le premier dimanche de septembre.
        return date('Y-m-d', strtotime('next thursday', strtotime('next sunday', mktime(0, 0, 0, 9, 1, $annee))));
    }

    return gmdate('Y-m-d', dolipointage_paques_gmt($annee) + $connues[$regle]['ecart'] * 86400);
}

/**
 * Les jours fériés appliqués sur une année : ['Y-m-d' => [codes…]].
 * Une date portée par deux lignes (15/08 commun et FR) reste UN jour.
 *
 * @param  DoliDB $db
 * @param  int    $annee
 * @return array
 */
function dolipointage_feries_annee($db, $annee)
{
    static $cache = [];
    $annee = (int) $annee;
    if (isset($cache[$annee])) {
        return $cache[$annee];
    }

    $out = [];
    foreach (dolipointage_feries_lignes($db) as $l) {
        $d = dolipointage_ferie_date($l, $annee);
        if ($d !== null) {
            $out[$d][] = $l['code'];
        }
    }
    ksort($out);

    return $cache[$annee] = $out;
}

/**
 * Cette date est-elle un jour férié pour le pointage ?
 *
 * LE MODULE NE CONNAISSAIT PAS LES JOURS FÉRIÉS (audit du 22/09/2026). Le rappel
 * du soir aurait signalé « aucun badge » pour tout le monde le 11/11, et
 * l'alerte « pointeuse muette » serait partie à 10:00.
 *
 * LA LISTE EST CELLE DU DICTIONNAIRE « Jours fériés » DE DOLIBARR, pas celle du
 * module. On n'appelle pas num_public_holiday(), pour deux raisons :
 *   - elle calcule Pâques par easter_days(), de l'extension PHP « calendar » :
 *     sans elle, erreur fatale en plein contrôle du soir ;
 *   - l'écran de configuration affiche la liste appliquée ; avec une seule
 *     fonction pour les deux, ce qu'on y lit est exactement ce qui s'applique.
 * Filtre et règles sont recopiés de Dolibarr 22 (core/lib/date.lib.php).
 *
 * Samedi et dimanche ne sont PAS comptés ici : c'est le planning qui dit ce
 * qui est travaillé.
 *
 * @param  string $date 'Y-m-d'
 * @return bool
 */
function dolipointage_jour_ferie($date)
{
    global $db;

    $date = substr((string) $date, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    return isset(dolipointage_feries_annee($db, (int) substr($date, 0, 4))[$date]);
}

// ─────────────────────────────────────────────────────────────────────
// LES TRANCHES HEBDOMADAIRES — RÉUNION DU 11/09/2026
// ─────────────────────────────────────────────────────────────────────
//
// LA RÈGLE, telle qu'écrite au compte rendu de la réunion entre Romain SAGNE
// et Christophe DUCROS : « 35h, au dessus jusqu'à 39h = heures contractuelles
// (+25%), de 39 à 43 heures supp (+25%) et au dessus de 43 heures supp
// majorées (+50%) ».
//
// LA BASE EST 35 H POUR TOUT LE MONDE, quel que soit le planning. Un salarié
// dont la semaine prévue fait 21 h n'atteint jamais la première tranche : ce
// n'est pas un oubli, c'est la règle.
//
// LA PÉRIODE EST LA SEMAINE CIVILE, du lundi au dimanche — réponse de
// Christophe du 22/09/2026. Les tranches se calculent SEMAINE PAR SEMAINE,
// puis s'additionnent. Les calculer sur le total du mois donnerait n'importe
// quoi : 150 h sur un mois ne sont pas 115 h au-delà de 35.
//
// CE QUE LE MODULE NE FAIT PAS. Il ne connaît aucun salaire et ne calcule
// aucun montant. Il compte les heures, les range par tranche, et affiche le
// taux à côté. Le comptable applique. Même ligne que pour les jours fériés.
//
// LA BASE DE COMPTAGE EST LE TRAVAIL RÉEL. Un congé, une maladie, un férié
// chômé ne remplissent pas ces tranches : c'est la règle légale, et c'est
// cohérent avec le correctif des fériés du 12/11/2026, où ces heures ont leur
// propre compteur, hors du réalisé.

if (!defined('DOLIPOINTAGE_HEBDO_BASE')) {
    define('DOLIPOINTAGE_HEBDO_BASE', 35 * 60);   // 35 h — fin des heures normales
    define('DOLIPOINTAGE_HEBDO_C25',  39 * 60);   // 39 h — fin des contractuelles
    define('DOLIPOINTAGE_HEBDO_S25',  43 * 60);   // 43 h — fin des sup. à +25 %
}

/**
 * Les quatre tranches d'UNE semaine, en minutes.
 *
 * @param  int $minutes Heures réellement travaillées dans la semaine civile
 * @return array        base, c25, s25, s50 — leur somme vaut toujours $minutes
 */
function dolipointage_tranches_hebdo($minutes)
{
    $m = max(0, (int) $minutes);

    $base = min($m, DOLIPOINTAGE_HEBDO_BASE);
    $c25  = min(max(0, $m - DOLIPOINTAGE_HEBDO_BASE), DOLIPOINTAGE_HEBDO_C25 - DOLIPOINTAGE_HEBDO_BASE);
    $s25  = min(max(0, $m - DOLIPOINTAGE_HEBDO_C25),  DOLIPOINTAGE_HEBDO_S25 - DOLIPOINTAGE_HEBDO_C25);
    $s50  = max(0, $m - DOLIPOINTAGE_HEBDO_S25);

    // L'INVARIANT EST DANS LE CODE, et pas seulement dans la recette : les
    // quatre tranches découpent la semaine sans en perdre ni en inventer une
    // minute. Si cette somme cessait d'être vraie, tous les totaux mentiraient.
    return [
        'minutes' => $m,
        'base'    => $base,
        'c25'     => $c25,
        's25'     => $s25,
        's50'     => $s50,
    ];
}

/**
 * Les tranches de chaque semaine civile d'un mois, et leur cumul.
 *
 * UNE SEULE SOURCE POUR LES QUATRE DOCUMENTS. Le récapitulatif imprimé, le
 * CSV, le classeur et le calendrier groupaient déjà les journées par semaine,
 * chacun à sa façon. Trois copies d'une même règle, c'est exactement ce qui a
 * produit le défaut du 12/11/2026 sur les jours fériés.
 *
 * CE QUI N'ENTRE PAS DANS LE COMPTE : les journées à venir et les journées
 * hors suivi — les mêmes que getRecapMensuel() exclut de son réalisé. Les
 * tranches découpent donc exactement le réalisé affiché à côté d'elles.
 *
 * SEMAINE À CHEVAL SUR DEUX MOIS — LE POINT DÉLICAT DE TOUT LE LOT.
 *
 * Un total d'heures reste juste quand on le coupe en deux mois ; une tranche,
 * non. Novembre 2026 finit un lundi : les tranches de la semaine du 30/11 au
 * 06/12 calculées sur ce seul lundi valent zéro, et décembre les calculerait
 * sur ses cinq jours. Des heures supplémentaires disparaîtraient des DEUX
 * documents — pas mal affichées : absentes d'un document qui sert à payer.
 *
 * DONC : la tranche est calculée sur la semaine ENTIÈRE, les journées du mois
 * voisin comprises ($complement), et la semaine est RATTACHÉE AU MOIS QUI
 * CONTIENT SON JEUDI. Ses tranches ne figurent que sur ce mois.
 *
 * POURQUOI LE JEUDI, et non une note « ne payez qu'une fois ». D'abord parce
 * qu'une mention qui demande au comptable de se souvenir, sur deux documents
 * générés à un mois d'intervalle, ne protège personne. Ensuite parce que le
 * jeudi est le jour de la majorité : il est toujours dans le mois qui porte au
 * moins quatre des sept jours. Enfin parce que c'est DÉJÀ la convention du
 * module — la norme ISO 8601 numérote les semaines par leur jeudi, et ces
 * documents affichent « Semaine 46 ».
 *
 * LES HEURES, ELLES, NE CHANGENT PAS DE MOIS : chaque document compte les
 * siennes. Seule la TRANCHE est rattachée.
 *
 * @param  array  $days       Le tableau 'days' de getRecapMensuel()
 * @param  array  $complement ['Y-m-d' => minutes] des journées du mois voisin,
 *                            par DolipointageEvent::minutesSemainesACheval()
 * @param  string $periode    'Y-m' du mois traité ; déduit des journées sinon
 * @return array              ['semaines' => [...], 'mois' => tranches, 'cheval' => [...]]
 */
function dolipointage_tranches(array $days, array $complement = [], $periode = null)
{
    if ($periode === null) {
        foreach ($days as $ymd => $j) { $periode = substr($ymd, 0, 7); break; }
    }

    $par_semaine = [];

    $ajouter = function (&$tab, $ymd, $minutes, $du_mois) {
        $lundi = date('Y-m-d', strtotime('monday this week', strtotime($ymd)));
        if (!isset($tab[$lundi])) {
            $tab[$lundi] = ['minutes' => 0, 'jours' => 0, 'minutes_mois' => 0];
        }
        $tab[$lundi]['minutes'] += (int) $minutes;
        if ($du_mois) {
            $tab[$lundi]['minutes_mois'] += (int) $minutes;
            $tab[$lundi]['jours']++;
        }
    };

    foreach ($days as $ymd => $j) {
        if (!empty($j['futur']) || (isset($j['statut']) && $j['statut'] === 'hors_suivi')) {
            continue;
        }
        $ajouter($par_semaine, $ymd, $j['minutes'], true);
    }

    // Les journées du mois voisin. Elles ne créent pas de semaine à elles
    // seules : une semaine entièrement hors du mois n'a rien à faire ici, et
    // c'est le mois voisin qui la portera.
    foreach ($complement as $ymd => $min) {
        $lundi = date('Y-m-d', strtotime('monday this week', strtotime($ymd)));
        if (isset($par_semaine[$lundi])) {
            $ajouter($par_semaine, $ymd, $min, false);
        }
    }

    // Les semaines dans l'ordre : un tableau construit au fil des journées
    // suit l'ordre des journées, mais un appelant qui filtrerait autrement
    // n'aurait aucune raison de le garantir.
    ksort($par_semaine);

    $semaines = [];
    $cheval   = [];
    $mois     = ['minutes' => 0, 'base' => 0, 'c25' => 0, 's25' => 0, 's50' => 0];

    foreach ($par_semaine as $lundi => $sem) {
        $dimanche = date('Y-m-d', strtotime($lundi . ' +6 days'));
        $jeudi    = date('Y-m-d', strtotime($lundi . ' +3 days'));

        $a_cheval = (substr($lundi, 0, 7) !== $periode) || (substr($dimanche, 0, 7) !== $periode);
        $porte_par = substr($jeudi, 0, 7);
        $a_moi     = ($porte_par === $periode);

        $t = dolipointage_tranches_hebdo($sem['minutes']);
        $t['jours']        = $sem['jours'];
        $t['minutes_mois'] = $sem['minutes_mois'];
        $t['a_cheval']     = $a_cheval;
        $t['a_moi']        = $a_moi;
        $t['porte_par']    = $porte_par;
        $t['debut']        = $lundi;
        $t['fin']          = $dimanche;

        // LE TEXTE DE LA LIGNE DE SEMAINE, écrit ici et nulle part ailleurs :
        // c'est lui qui empêche le double paiement, et quatre formulations
        // différentes dans quatre documents seraient quatre occasions de se
        // tromper.
        // CE QUI DÉCIDE DE LA MENTION : CE QUE *CE* MOIS APPORTE À LA SEMAINE,
        // et non les heures de la semaine entière.
        //
        // DÉFAUT MESURÉ À LA RECETTE DU 12/11/2026, et c'est exactement celui
        // que ce test devait empêcher. Novembre 2026 commence un dimanche : la
        // semaine du 26/10 au 01/11 n'apporte à novembre que ce dimanche, zéro
        // heure. Mais la semaine ENTIÈRE en a — celles d'octobre —, donc le
        // premier critère ne déclenchait pas, et le document annonçait
        // « tranches portées sur octobre 2026 » sur une ligne à 0h 00min. La
        // mention était vraie et illisible : elle se lit comme une erreur.
        //
        // LE RAISONNEMENT JUSTE PART DU LECTEUR. La mention ne sert qu'à une
        // chose : prévenir celui qui paie CE mois que des heures DE CE MOIS
        // sont comptées dans la tranche d'un autre. Si ce mois n'apporte
        // aucune heure à la semaine, rien n'est en jeu pour lui, et il n'y a
        // rien à dire. Le mois voisin, lui, portera la semaine et le dira.
        if ($a_cheval && !$a_moi) {
            $t['court'] = ($sem['minutes_mois'] > 0)
                ? 'tranches portées sur ' . dolipointage_mois_libelle($porte_par)
                : '';
        } elseif ($a_cheval) {
            // Le mois porte la semaine : il annonce les heures entières, pour
            // qu'on ne cherche pas à retrouver la tranche depuis la seule
            // partie visible. Rien à dire si la semaine est vide partout.
            //
            // ET SEULEMENT SI CE NOMBRE APPREND QUELQUE CHOSE. Quand la part du
            // mois fait déjà toute la semaine — le salarié n'a pas travaillé les
            // journées du mois voisin —, « semaine entière : 40h 12min » répète
            // le nombre que la ligne affiche à côté. Une mention redondante
            // apprend au lecteur à ne plus lire les mentions.
            if ($t['minutes'] == 0) {
                $t['court'] = '';
            } else {
                $tr = dolipointage_tranches_court($t);
                if ($t['minutes'] == $sem['minutes_mois']) {
                    $t['court'] = $tr;
                } else {
                    $bouts = 'semaine entière : ' . dolipointage_format_duration($t['minutes']);
                    $t['court'] = $tr === '' ? $bouts : $bouts . ' · ' . $tr;
                }
            }
        } else {
            $t['court'] = dolipointage_tranches_court($t);
        }

        // L'ENCADRÉ NOMME EXACTEMENT LES SEMAINES QUI PORTENT UNE MENTION SUR
        // LEUR LIGNE. Lier les deux à la même condition est ce qui garantit
        // qu'ils ne se contrediront pas : c'est leur désaccord qui a produit
        // le défaut du 12/11, l'encadré nommant une semaine que sa ligne
        // n'annonçait pas.
        if ($a_cheval && $t['court'] !== '') {
            $cheval[$lundi] = $t;
        }

        $semaines[$lundi] = $t;

        // SEULES LES SEMAINES RATTACHÉES À CE MOIS entrent dans son cumul.
        // C'est tout le mécanisme : les tranches d'une semaine à cheval sont
        // comptées une fois, sur un seul des deux documents.
        if ($a_moi) {
            foreach (['minutes', 'base', 'c25', 's25', 's50'] as $cle) {
                $mois[$cle] += $t[$cle];
            }
        }
    }

    return ['semaines' => $semaines, 'mois' => $mois, 'cheval' => $cheval, 'periode' => $periode];
}

/**
 * La phrase du bloc de synthèse, quand le mois porte une semaine à cheval.
 *
 * C'EST LA MENTION QUI EMPÊCHE LE DOUBLE PAIEMENT. Elle nomme la règle, elle
 * nomme la semaine, et elle dit où ses tranches figurent. Vide s'il n'y a
 * aucune semaine à cheval : une mise en garde affichée tous les mois cesse
 * d'être lue le troisième mois.
 *
 * @param  array $tranches Retour de dolipointage_tranches()
 * @return string          Phrase, ou chaîne vide
 */
function dolipointage_tranches_mention($tranches)
{
    if (empty($tranches['cheval'])) {
        return '';
    }

    $phrases = [];
    foreach ($tranches['cheval'] as $t) {
        $phrases[] = 'Semaine du ' . date('d/m', strtotime($t['debut']))
            . ' au ' . date('d/m', strtotime($t['fin']))
            . ' → rattachée à ' . dolipointage_mois_libelle($t['porte_par'])
            . ($t['a_moi'] ? ', ce mois-ci' : '');
    }

    return 'Une semaine à cheval sur deux mois est rattachée au mois qui contient'
        . ' son jeudi, et ses tranches ne figurent que sur le récapitulatif de ce'
        . ' mois : elles ne doivent être payées qu\'une fois. '
        . implode('. ', $phrases) . '.';
}

/**
 * « décembre 2026 » depuis « 2026-12 ».
 *
 * Chaque page du module portait sa propre liste de mois. Celle-ci sert aux
 * mentions des tranches, qui doivent être identiques sur les quatre documents.
 *
 * @param  string $ym 'Y-m'
 * @return string
 */
function dolipointage_mois_libelle($ym)
{
    $noms = ['', 'janvier', 'février', 'mars', 'avril', 'mai', 'juin',
             'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
    $m = (int) substr((string) $ym, 5, 2);

    return ($m >= 1 && $m <= 12) ? $noms[$m] . ' ' . substr((string) $ym, 0, 4) : (string) $ym;
}

/**
 * Les libellés des trois tranches, écrits une seule fois.
 *
 * Quatre documents qui diraient la même chose avec quatre formulations
 * différentes obligeraient le lecteur à vérifier qu'il s'agit bien de la même
 * tranche. Les mots du compte rendu de réunion, et rien d'autre.
 *
 * @return array c25, s25, s50
 */
function dolipointage_tranches_libelles()
{
    return [
        'c25' => 'dont contractuelles 35→39 h (+25 %)',
        's25' => 'dont supplémentaires 39→43 h (+25 %)',
        's50' => 'dont supplémentaires au-delà de 43 h (+50 %)',
    ];
}

/**
 * Les tranches d'une semaine en une ligne courte, pour une cellule étroite.
 *
 * Vide quand la semaine ne dépasse pas 35 h : une mention « 0 · 0 · 0 » sur
 * toutes les semaines ordinaires ferait disparaître celles qui comptent.
 *
 * @param  array $t Retour de dolipointage_tranches_hebdo()
 * @return string
 */
function dolipointage_tranches_court(array $t)
{
    $bouts = [];
    if (!empty($t['c25'])) { $bouts[] = '35→39 : ' . dolipointage_format_duration($t['c25']); }
    if (!empty($t['s25'])) { $bouts[] = '39→43 : ' . dolipointage_format_duration($t['s25']); }
    if (!empty($t['s50'])) { $bouts[] = '> 43 : '  . dolipointage_format_duration($t['s50']); }

    return implode(' · ', $bouts);
}

/**
 * Le dossier où le module peut lire et écrire ses fichiers.
 *
 * REMPLACE dolipointage_dossier_personnel(), RETIRÉE LE 14/11/2026. Celle-ci
 * déduisait le dossier personnel du compte d'hébergement de la racine
 * Dolibarr — `dirname(dirname(DOL_DOCUMENT_ROOT))`, soit
 * …/public_html/gestion → /home/garagecmservices. Cette forme est celle de
 * cPanel, et elle nous y liait sans qu'on s'en aperçoive : sur ISPConfig la
 * racine web s'appelle autrement, la déduction tombe à côté, et le chemin par
 * défaut du journal était faux DEPUIS LA MIGRATION sans que rien ne le dise.
 *
 * DOL_DATA_ROOT ne se déduit de rien : c'est Dolibarr qui le connaît. Il est
 * hors de la racine web, accessible à PHP, et dans open_basedir par
 * construction — les trois propriétés qu'on cherchait, sur n'importe quel
 * hébergeur.
 *
 * @return string
 */
function dolipointage_dossier_fichiers()
{
    return rtrim(DOL_DATA_ROOT, '/') . '/dolipointage';
}

/**
 * Le chemin par défaut de la sortie brute des tâches cron.
 *
 * CE N'EST PLUS LE JOURNAL. Depuis le 14/11/2026, l'histoire des passages vit
 * dans la base — voir l'anneau plus haut. Ce fichier ne porte plus que ce que
 * PHP ne peut pas écrire en base : une erreur fatale dans le chargement du
 * cœur, la ligne ÉCHEC des lanceurs. Il est facultatif.
 *
 * @return string
 */
function dolipointage_journal_chemin_defaut()
{
    return dolipointage_dossier_fichiers() . '/cron_dolipointage.log';
}

/**
 * Ce jour férié est-il CHÔMÉ dans cet atelier ?
 *
 * DEUX QUESTIONS DIFFÉRENTES, ET C'EST TOUT L'OBJET DE CETTE FONCTION.
 * « Est-ce un jour férié ? » relève du droit français et se lit dans le
 * dictionnaire de Dolibarr. « Le garage ferme-t-il ce jour-là ? » relève de
 * l'entreprise : seul le 1er mai est chômé pour tous par la loi, les dix autres
 * dépendent de la convention et des usages.
 *
 * CE QUE LE MODULE EN FAIT, ET CE QU'IL N'EN FAIT PAS. Il n'est pas un logiciel
 * de paie : il ne majore rien, ne décide pas si un jour est payé, et ne connaît
 * aucune condition d'ancienneté. Il dit ce qu'est le jour et compte les heures ;
 * le comptable tranche.
 *
 * LA RAISON TECHNIQUE D'EXISTER : savoir s'il faut ATTENDRE DES BADGES. Un
 * férié chômé ne produit ni absence ni alerte « pointeuse muette » ; un férié
 * travaillé est un jour ouvré comme un autre, et le silence de la pointeuse y
 * mérite une alerte.
 *
 * Le réglage est une liste de codes du dictionnaire, séparés par des virgules.
 * ABSENT = TOUS CHÔMÉS : c'est le cas le plus fréquent, et un réglage jamais
 * ouvert ne doit pas faire disparaître un jour de fermeture.
 *
 * @param  string $date 'Y-m-d'
 * @return bool         false si la date n'est pas fériée, ou si l'atelier la travaille
 */
function dolipointage_ferie_chome($date)
{
    global $db;

    $date = substr((string) $date, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    $codes = dolipointage_feries_annee($db, (int) substr($date, 0, 4))[$date] ?? null;
    if ($codes === null) {
        return false;   // pas un jour férié
    }

    $reglage = trim(getDolGlobalString('DOLIPOINTAGE_FERIES_CHOMES', ''));
    if ($reglage === '') {
        return true;    // réglage jamais ouvert : tous chômés
    }
    if ($reglage === 'AUCUN') {
        return false;   // choix explicite : l'atelier travaille tous les fériés
    }

    $chomes = array_filter(array_map('trim', explode(',', $reglage)));

    // Une date peut porter deux codes — le 15/08 est à la fois commun et FR.
    // Il suffit qu'un seul soit coché pour que le jour soit chômé.
    foreach ((array) $codes as $code) {
        if (in_array($code, $chomes, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Ce CODE du dictionnaire est-il coché comme chômé ?
 *
 * Sert à l'écran de configuration, qui raisonne par code et non par date — une
 * règle mobile comme l'Ascension n'a pas de date fixe à présenter.
 *
 * Mêmes conventions que dolipointage_ferie_chome() : réglage vide = tous
 * chômés, sentinelle AUCUN = aucun.
 *
 * @param  string $code Code du dictionnaire, par exemple 'FR-ARMISTICE'
 * @return bool
 */
function dolipointage_ferie_code_chome($code)
{
    $reglage = trim(getDolGlobalString('DOLIPOINTAGE_FERIES_CHOMES', ''));
    if ($reglage === '') {
        return true;
    }
    if ($reglage === 'AUCUN') {
        return false;
    }

    return in_array(trim((string) $code), array_map('trim', explode(',', $reglage)), true);
}

/**
 * Ce jour férié est-il PAYÉ dans cet atelier ?
 *
 * TROISIÈME QUESTION, ENCORE DIFFÉRENTE DES DEUX AUTRES. « Est-ce férié ? »
 * relève du droit. « Le garage ferme-t-il ? » relève de l'organisation. « Est-ce
 * rémunéré ? » relève de la paie — et un jour peut parfaitement être chômé sans
 * être payé : un salarié de moins de trois mois d'ancienneté, par exemple, n'a
 * pas droit au maintien de salaire pour les fériés autres que le 1er mai.
 *
 * CE QUE LE MODULE EN FAIT : IL LE NOTE. Il n'en déduit aucun montant, aucune
 * majoration, aucune condition d'ancienneté. Il déclare ce que l'atelier
 * déclare, et il l'écrit dans les exports pour que le comptable le voie. Si ce
 * réglage disparaissait, les heures chômées resteraient comptées — c'est leur
 * ventilation en deux lignes qui serait perdue, pas le total.
 *
 * Mêmes conventions que dolipointage_ferie_chome() : réglage vide = tous payés
 * — c'est le cas courant —, sentinelle AUCUN = aucun.
 *
 * @param  string $date 'Y-m-d'
 * @return bool         false si la date n'est pas fériée, ou si l'atelier ne la paie pas
 */
function dolipointage_ferie_paye($date)
{
    global $db;

    $date = substr((string) $date, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    $codes = dolipointage_feries_annee($db, (int) substr($date, 0, 4))[$date] ?? null;
    if ($codes === null) {
        return false;   // pas un jour férié
    }

    $reglage = trim(getDolGlobalString('DOLIPOINTAGE_FERIES_PAYES', ''));
    if ($reglage === '') {
        return true;    // réglage jamais ouvert : tous payés
    }
    if ($reglage === 'AUCUN') {
        return false;
    }

    $payes = array_filter(array_map('trim', explode(',', $reglage)));

    // Comme pour le chômage : une date à deux codes — le 15/08 est commun ET
    // français — est payée dès qu'un seul de ses codes l'est.
    foreach ((array) $codes as $code) {
        if (in_array($code, $payes, true)) {
            return true;
        }
    }

    return false;
}

/**
 * Ce CODE du dictionnaire est-il coché comme payé ?
 *
 * Pour l'écran de configuration, qui raisonne par code. Réglage vide = tous
 * payés, sentinelle AUCUN = aucun.
 *
 * @param  string $code Code du dictionnaire, par exemple 'FR-ARMISTICE'
 * @return bool
 */
function dolipointage_ferie_code_paye($code)
{
    $reglage = trim(getDolGlobalString('DOLIPOINTAGE_FERIES_PAYES', ''));
    if ($reglage === '') {
        return true;
    }
    if ($reglage === 'AUCUN') {
        return false;
    }

    return in_array(trim((string) $code), array_map('trim', explode(',', $reglage)), true);
}

/**
 * La mention « hors X de congés et Y de fériés chômés », ou rien.
 *
 * Deux natures d'heures sortent du théorique du mois sans être dues par le
 * salarié. Les taire laisse un théorique diminué sans explication ; les écrire
 * deux fois, dans deux styles différents, est pire. D'où une seule phrase.
 *
 * @param  int $conge_min Minutes de congés pris
 * @param  int $ferie_min Minutes de fériés chômés
 * @return string         Prête à concaténer, vide si les deux sont à zéro
 */
function dolipointage_hors_theorique_txt($conge_min, $ferie_min)
{
    $bouts = [];
    if ((int) $conge_min > 0) {
        $bouts[] = dolipointage_format_duration((int) $conge_min) . ' de congés';
    }
    if ((int) $ferie_min > 0) {
        $bouts[] = dolipointage_format_duration((int) $ferie_min) . ' de fériés chômés';
    }
    if (empty($bouts)) {
        return '';
    }

    return ' (hors ' . implode(' et ', $bouts) . ')';
}

/**
 * Ce jour est-il la journée de solidarité de l'atelier ?
 *
 * Elle n'est PAS un jour férié : c'est un jour TRAVAILLÉ, souvent le lundi de
 * Pentecôte, que Dolibarr ne déclare pas — son dictionnaire ne connaît que le
 * dimanche. Le module ne lui applique aucune règle de paie ; il la nomme, pour
 * qu'un récapitulatif ne présente pas comme un lundi ordinaire un jour qui ne
 * l'est pas.
 *
 * Deux réglages, dans cet ordre : une date précise si elle est renseignée,
 * sinon le lundi de Pentecôte si la case est cochée. Rien par défaut — un jour
 * travaillé mal nommé vaut mieux qu'un jour inventé.
 *
 * @param  string $date 'Y-m-d'
 * @return bool
 */
function dolipointage_jour_solidarite($date)
{
    $date = substr((string) $date, 0, 10);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return false;
    }

    $fixe = trim(getDolGlobalString('DOLIPOINTAGE_SOLIDARITE_DATE', ''));
    if ($fixe !== '') {
        return substr($fixe, 0, 10) === $date;
    }

    if (!getDolGlobalInt('DOLIPOINTAGE_SOLIDARITE_PENTECOTE', 0)) {
        return false;
    }

    // Lundi de Pentecôte : Pâques + 50 jours. Même calcul que les fêtes mobiles
    // du dictionnaire, et sans l'extension PHP « calendar ».
    $lundi = gmdate('Y-m-d', dolipointage_paques_gmt((int) substr($date, 0, 4)) + 50 * 86400);

    return $lundi === $date;
}
