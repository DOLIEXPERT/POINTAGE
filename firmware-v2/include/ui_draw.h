#pragma once
//
// DoliPointage V2 — dessin des écrans (code portable)
//
// Ce module ne connaît ni l'ESP32 ni l'heure ni la configuration : il dessine
// des « modèles » (structures de textes et d'états) dans une surface
// LovyanGFX. Le firmware lui passe un sprite en PSRAM ; l'outil d'aperçu
// (tools/preview) lui passe un sprite sur PC et enregistre des images.
//
// Écran : paysage 480 x 320.
//
#include <stdint.h>

#ifndef LGFX_USE_V1
#  define LGFX_USE_V1
#endif
#include <LovyanGFX.hpp>

namespace uidraw {

constexpr int W = 480;
constexpr int H = 320;

// État du réseau, affiché dans le bandeau de l'écran d'accueil
enum class Net : uint8_t { ONLINE, CONNECTING, OFFLINE, PORTAL };

// Teinte d'un écran de résultat ou de message
enum class Tone : uint8_t { OK, WARN, ERR, INFO };

// Pictogramme dessiné dans la pastille ronde
enum class Icon : uint8_t { CHECK, CROSS, ALERT, CLOCK, WIFI_OFF, DOTS, NFC, WIFI, REBOOT };

// Charge les polices lissées (une seule fois, au démarrage)
void initFonts();

// ---------------------------------------------------------------- accueil
struct Idle {
  const char* site;       // nom du site (bandeau)
  const char* prompt;     // "Présentez votre badge"
  Net         net;
  bool        timeValid;  // false tant que l'heure NTP n'est pas reçue
  int         hh, mm, ss;
  const char* date;       // "Lundi 12 octobre 2026"
};
void idle(lgfx::LovyanGFX& g, const Idle& m);

// Zones de l'accueil mises à jour isolément (sans redessiner tout l'écran).
// Chaque fonction dessine dans g en décalant de (-ox, -oy) : avec un sprite
// de la taille de la zone, passer l'origine de la zone ; avec un sprite
// plein écran, passer (0, 0).
struct Rect { int x, y, w, h; };
Rect clockRect();                 // HH:MM
Rect secondsRect();               // secondes
Rect headerRect();                // bandeau (nom du site + réseau)
void clock(lgfx::LovyanGFX& g, int ox, int oy, bool valid, int hh, int mm);
void seconds(lgfx::LovyanGFX& g, int ox, int oy, bool valid, int ss);
void header(lgfx::LovyanGFX& g, int ox, int oy, const char* site, Net net);

// ------------------------------------------------------ résultat de pointage
struct Result {
  Tone        tone;
  Icon        icon;
  const char* title;   // nom du salarié ou titre ("Badge inconnu")
  const char* line1;   // "Entrée · matin"
  const char* big;     // heure du pointage "08:02" (peut être vide)
  const char* line2;   // "Merci, bonne journée !"
};
void result(lgfx::LovyanGFX& g, const Result& m);

// -------------------------- messages : démarrage, WiFi, vérification, etc.
struct Message {
  Tone        tone;
  Icon        icon;
  const char* title;
  const char* line1;
  const char* line2;
  const char* footer;   // petite ligne en bas (version, adresse IP...)
  int         progress; // -1 : pas de barre ; 0-100 : barre de progression
};
void message(lgfx::LovyanGFX& g, const Message& m);
Rect progressRect();
void progress(lgfx::LovyanGFX& g, int ox, int oy, Tone tone, int pct);

}  // namespace uidraw
