#pragma once
//
// DoliExpert Timeclock - protocole de configuration sur le port USB
//
// Dialogue texte, une commande par ligne, sur le meme port serie que les
// traces de fonctionnement.
//
//   PC  -> pointeuse : une ligne JSON      {"cmd":"get"}
//   pointeuse -> PC  : une ligne prefixee  #CFG#{"cmd":"get","ok":true,...}
//
// Le prefixe #CFG# permet a la page web d'isoler les reponses au milieu des
// traces de fonctionnement, qui restent affichees (console de diagnostic).
//
// Commandes :
//   hello    identite du boitier (modele, version, puce, etat)
//   schema   description des parametres : la page web genere son formulaire
//   get      valeurs courantes (secrets masques par "***")
//   set      applique un JSON partiel en memoire, sans ecrire en NVS
//   save     ecrit la configuration en NVS
//   factory  retour aux valeurs d'usine
//   scan     reseaux WiFi visibles                   (materiel)
//   status   etat courant : WiFi, IP, RSSI, heure    (materiel)
//   test     teste l'API Dolibarr sans rien ecrire   (materiel)
//   reboot   redemarre la pointeuse                  (materiel)
//   diag     boite noire : historique qui survit au debranchement (V2.3)
//   diagclear  efface la boite noire (avant livraison)          (V2.3)
//
#include <stddef.h>
#include <stdint.h>

namespace serialcfg {

// Marqueur de debut des reponses de configuration.
extern const char* const REPLY_PREFIX;   // "#CFG#"

// Les commandes qui touchent au materiel sont fournies par main.cpp, pour que
// le coeur du protocole reste testable sans ESP32. Un pointeur nul = commande
// declaree non supportee proprement.
struct Hooks {
  // Ecrivent un fragment JSON (sans accolades englobantes) dans out.
  // Retournent le nombre d'octets ecrits, 0 si echec.
  size_t (*wifiScan)(char* out, size_t outSize);
  size_t (*status)(char* out, size_t outSize);
  size_t (*apiTest)(char* out, size_t outSize);
  void   (*reboot)();
  // V2.3 : boite noire. Ajoutes en fin de structure : un initialiseur a
  // quatre elements (ancien code, tests) laisse ces deux hooks a nullptr.
  size_t (*diag)(char* out, size_t outSize);
  void   (*diagClear)();
};

void begin(const Hooks& h);

// A appeler dans loop() : consomme les octets recus, traite les lignes completes.
void handle();

// Coeur du protocole, sans aucune dependance materielle.
// Ecrit la reponse complete (prefixe compris, sans le saut de ligne final)
// dans out. Retourne le nombre d'octets ecrits, 0 si le buffer est trop petit.
size_t processLine(const char* line, char* out, size_t outSize);

// Taille maximale d'une ligne recue (une commande "set" complete tient large).
constexpr size_t RX_MAX = 1024;

// Assemble les octets recus en lignes.
// Accepte indifferemment CR, LF ou CRLF comme fin de ligne : les terminaux
// serie n'envoient pas tous la meme chose (le moniteur PlatformIO envoie CR).
class LineAssembler {
public:
  // Retourne true quand une ligne complete et non vide est disponible.
  bool feed(char c);
  const char* line() const   { return buf_; }
  bool overflowed() const    { return overflow_; }
  void reset()               { len_ = 0; overflow_ = false; buf_[0] = '\0'; }
private:
  char   buf_[RX_MAX] = {0};
  size_t len_ = 0;
  bool   overflow_ = false;
};

} // namespace serialcfg
