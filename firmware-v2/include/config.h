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
//   2.x = materiel V1 (ESP32 DevKit, RC522, LCD 2004) - projet doliexpert-timeclock
//   3.x = materiel V2 (ESP32-S3 N16R8, ecran 3,5" ILI9488, PN532) - ce projet
//   3.0 (13/10/2026) : portage de la 2.2 sur le materiel V2, meme protocole
//   de configuration USB, meme API Dolibarr, interface graphique couleur.
//   3.1 (17/10/2026) : lecteur muet signale a l'ecran avec la cause probable
//   (interrupteurs ou alimentation) ; mesure de la tension du PN532.
//   3.3 (25/11/2026) : erreur serveur avec la cause probable du code HTTP.
#define FW_VERSION "3.3"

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
  // Badges administrateur : seuls ces badges, presentes au demarrage, peuvent
  // effacer le WiFi. UID hexadecimaux separes par des virgules. Vide = fonction
  // desactivee. Reglable par USB uniquement (jamais par le serveur).
  char     adminUids[129];

  // --- Niveau 2 : metier, pilotable depuis Dolibarr -------------------
  // Textes affiches : UTF-8 (accents acceptes). Taille en OCTETS, un
  // caractere accentue en occupe deux.
  char     siteName[33];    // bandeau du haut de l'ecran
  char     msgPrompt[49];   // "Presentez votre badge"
  char     msgThanks[49];   // "Merci !"
  char     msgWait[49];     // "Patientez un instant"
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

// Badges administrateur (champ admin_uids).
// La comparaison ignore la casse et les separateurs internes (":" "-") :
// "04:1c:6f:0b" et "041C6F0B" designent le meme badge.
bool hasAdminUids();
bool isAdminUid(const char* uid);

} // namespace cfgstore
