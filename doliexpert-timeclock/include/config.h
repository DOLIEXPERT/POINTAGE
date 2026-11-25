#pragma once
//
// DoliExpert Timeclock - stockage de configuration (NVS)
//
// Toute la configuration modifiable vit ici, decrite UNE SEULE FOIS dans
// la table CFG_FIELDS. Le stockage NVS, l'export JSON et l'import JSON
// sont generiques : ajouter un parametre = ajouter une ligne a la table
// dans config.cpp, rien d'autre.
//
// Pas de String Arduino dans ce module : uniquement des buffers fixes,
// pour eviter toute fragmentation du tas sur un appareil qui tourne 24/7.
//
#include <stdint.h>
#include <stddef.h>

// Version du firmware : SEULE definition, reprise par main.cpp et par le
// protocole de configuration.
//   2.2 (29/09/2026) : robustesse 24/7 - reconnexion WiFi forcee sur lien
//   mort, surveillance du RC522, redemarrage preventif nocturne, chien de
//   garde materiel, compteurs de diagnostic dans "status".
//   2.3 (19/10/2026) : pointeuse muette le matin (CM Service) - vraie remise
//   a zero materielle du RC522 par sa broche RST, test fonctionnel du lecteur
//   (registres + calcul CRC par la puce), reinitialisation preventive au repos
//   et a la premiere presence apres inactivite, battement de coeur serveur
//   (action=ping) a la premiere presence et toutes les 30 min, boite noire en NVS (commande diag), etat du lecteur et
//   du serveur affiche a l'ecran.
//   2.4 (25/11/2026) : erreur serveur affichee avec son code HTTP et sa cause
//   probable ("HTTP 401 protege") au lieu d'un "PARSEERR" muet.
#define FW_VERSION "2.4"

// Version du protocole de configuration sur port USB. A incrementer si le
// format des echanges change de facon incompatible avec la page web.
#define CFG_PROTO_VERSION 1

// Portee / nature d'un parametre
enum : uint8_t {
  CFG_LOCAL  = 1 << 0,  // reglable en local uniquement (USB), jamais par le serveur
  CFG_SERVER = 1 << 1,  // pilotable par Dolibarr
  CFG_SECRET = 1 << 2,  // valeur jamais exportee en clair
};

enum class CfgType : uint8_t { STR, U32 };

// ---------------------------------------------------------------------------
// Configuration complete de la pointeuse
// ---------------------------------------------------------------------------
struct Config {
  // --- Niveau 1 : bootstrap, regle par USB uniquement -----------------
  char     wifiSsid[33];
  char     wifiPass[65];
  char     apiUrl[161];
  char     apiKey[65];

  // --- Niveau 2 : metier, pilotable depuis Dolibarr -------------------
  char     siteName[21];    // ligne 0 du LCD, tronquee a 11 car (heure a droite)
  char     msgPrompt[21];   // "Presentez un badge"
  char     msgThanks[21];   // "Merci !"
  char     msgWait[21];     // "Patientez un instant"
  char     timezone[48];    // chaine TZ POSIX
  char     ntp1[48];
  char     ntp2[48];
  uint32_t backlightSec;    // extinction retroeclairage (s)
  uint32_t cooldownMs;      // duree d'affichage du resultat
  uint32_t debounceMs;      // anti-rebond meme badge
  uint32_t beepEnabled;     // 0 = silencieux
  uint32_t cfgPeriodMin;    // rafraichissement config serveur (min), 0 = jamais
};

// Descripteur d'un champ configurable
struct CfgField {
  const char* key;      // cle NVS ET cle JSON (<= 15 caracteres : limite NVS)
  const char* label;    // libelle affiche dans la page de parametrage
  CfgType     type;
  uint16_t    offset;   // position dans struct Config
  uint16_t    size;     // taille du buffer (STR) ou 4 (U32)
  uint8_t     flags;
};

extern const CfgField CFG_FIELDS[];
extern const size_t   CFG_FIELD_COUNT;

// ---------------------------------------------------------------------------
// API
// ---------------------------------------------------------------------------
namespace cfgstore {

// Charge la config depuis la NVS. Les champs absents prennent leur valeur
// d'usine. Retourne false si la NVS n'a pas pu etre ouverte (config = defauts).
bool begin();

// Config courante (lecture) / modifiable (a faire suivre d'un save()).
const Config& get();
Config&       mutable_();

// Ecrit toute la config en NVS.
bool save();

// Remet les valeurs d'usine (efface la NVS).
bool factoryReset();

// Serialise vers JSON. Sans includeSecrets, un champ CFG_SECRET renvoie
// "***" s'il est renseigne, "" sinon.
// Retourne le nombre d'octets ecrits (hors NUL), ou 0 si le buffer est trop petit.
size_t toJson(char* out, size_t outSize, bool includeSecrets = false);

// Applique un JSON de configuration.
//   scopeMask : seuls les champs dont flags & scopeMask sont acceptes.
//               CFG_LOCAL|CFG_SERVER depuis l'USB, CFG_SERVER depuis Dolibarr.
//   Un champ secret recu avec la valeur "***" est ignore (non modifie).
//   Les cles inconnues sont ignorees silencieusement.
// Retourne le nombre de champs reellement modifies, ou -1 si JSON invalide.
int applyJson(const char* json, uint8_t scopeMask);

// true si la config minimale pour fonctionner est presente.
bool isProvisioned();

} // namespace cfgstore
