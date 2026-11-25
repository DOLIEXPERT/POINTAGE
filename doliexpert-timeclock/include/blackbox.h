#pragma once
//
// DoliExpert Timeclock - boite noire (V2.3)
//
// Journal de fonctionnement conserve en NVS : il SURVIT au debranchement.
// C'est tout son interet : quand le client debranche/rebranche la pointeuse
// le matin, la session precedente (celle qui a "plante") reste lisible par la
// commande {"cmd":"diag"} : dernier badge lu, derniere presence detectee,
// dernier contact serveur reussi, defauts du lecteur, reconnexions WiFi...
//
// Ecriture en NVS au plus toutes les 10 minutes (et seulement si quelque chose
// a change), plus a chaque evenement grave et avant un redemarrage logiciel.
// Soit au pire ~150 ecritures par jour : sans consequence pour la flash.
//
// Pas de String Arduino : buffers fixes, comme config.cpp.
//
#include <stdint.h>
#include <stddef.h>

namespace blackbox {

// Une session = la periode entre deux demarrages.
// Les dates sont des epoch Unix (0 = heure inconnue / jamais).
struct Session {
  uint32_t savedAt;        // dernier enregistrement en NVS
  uint32_t uptimeS;        // duree de fonctionnement au dernier enregistrement
  uint32_t lastBadge;      // dernier badge lu par le lecteur
  uint32_t lastPresence;   // derniere detection du capteur de presence
  uint32_t lastServerOk;   // dernier echange reussi avec Dolibarr
  uint32_t lastNetFail;    // dernier echec reseau (DNS / TLS / timeout)
  uint32_t lastReaderFault;// dernier defaut detecte sur le RC522
  uint32_t badges;         // badges lus
  uint32_t netFails;       // echecs reseau (pointages + battements de coeur)
  uint32_t wifiRecon;      // reconnexions WiFi forcees
  uint32_t readerFaults;   // defauts du lecteur detectes
  uint32_t readerPrev;     // reinitialisations preventives du lecteur
  uint8_t  resetReason;    // cause du demarrage qui a ouvert la session
  uint8_t  lastFaultKind;  // nature du dernier defaut lecteur (voir faultName)
  uint8_t  pad[2];
};

struct ResetEntry {
  uint8_t  reason;         // cause du redemarrage (code esp_reset_reason_t)
  uint8_t  pad[3];
  uint32_t approxAt;       // date approximative : dernier enregistrement de la session close
};

constexpr int RING = 6;    // historique des derniers redemarrages

struct Data {
  uint32_t   magic;
  uint32_t   boots;        // nombre total de demarrages
  Session    cur;          // session en cours
  Session    prev;         // session precedente, figee au demarrage
  ResetEntry ring[RING];   // derniers redemarrages, du plus ancien au plus recent
  uint8_t    ringCount;
  uint8_t    pad[3];
};

// Codes de defaut du lecteur
enum : uint8_t {
  FAULT_NONE = 0,
  FAULT_SPI,        // VersionReg illisible (0x00 / 0xFF)
  FAULT_ANTENNA,    // antenne coupee
  FAULT_REGS,       // registres revenus a leurs valeurs d'usine : reset interne
  FAULT_CRC,        // coprocesseur muet ou faux : puce figee
};

// Charge la boite noire, fige la session precedente, ouvre la nouvelle.
// resetReason : valeur de esp_reset_reason().
void begin(uint8_t resetReason);

// Session en cours, modifiable directement par main.cpp.
Session& cur();
const Data& data();

// Ecrit en NVS si quelque chose a change depuis la derniere ecriture.
// nowEpoch : heure courante (0 si inconnue), uptimeS : duree de fonctionnement.
void save(uint32_t nowEpoch, uint32_t uptimeS);

// Efface tout l'historique (avant livraison d'une pointeuse au client).
void clear();

const char* reasonName(uint8_t reason);
const char* faultName(uint8_t kind);

// Fragment JSON "cle":valeur,... (sans accolades) pour la commande diag.
// Retourne le nombre d'octets ecrits, 0 si le buffer est trop petit.
size_t toJsonFragment(char* out, size_t outSize, uint32_t nowEpoch, uint32_t uptimeS);

} // namespace blackbox
