#pragma once
//
// DoliPointage V2 — interface écran (côté ESP32)
//
// Pilote l'écran ILI9488 et compose les écrans dans des sprites en PSRAM :
// chaque écran est dessiné hors champ puis envoyé d'un bloc, sans
// scintillement. Sur l'accueil, seules l'horloge, les secondes et le bandeau
// sont renvoyés quand ils changent.
//
// Le dessin lui-même est dans ui_draw.cpp (code portable, aperçu sur PC).
//
#include "ui_draw.h"

namespace ui {

using uidraw::Icon;
using uidraw::Net;
using uidraw::Tone;

// Initialise l'écran, les polices et les sprites.
// Retourne false si la PSRAM manque (sprites impossibles) : l'écran reste
// alors noir, mais la pointeuse continue de pointer.
bool begin();

// Rétroéclairage
void setBacklight(bool on);
bool backlightOn();

// Écran de message (démarrage, WiFi, vérification, maintenance...)
// progress : -1 sans barre, 0-100 avec barre.
void showMessage(Tone tone, Icon icon, const char* title, const char* line1,
                 const char* line2 = "", const char* footer = "", int progress = -1);
// Met à jour la seule barre de progression de l'écran de message affiché
void updateProgress(Tone tone, int pct);

// Résultat d'un pointage
void showResult(Tone tone, Icon icon, const char* title, const char* line1,
                const char* big, const char* line2);

// Écran d'accueil (redessin complet)
void showIdle();

// À appeler à chaque tour de loop() : avance l'horloge de l'accueil
void tick();

// Indicateur réseau du bandeau (redessiné seulement s'il change)
void setNet(Net n);

// L'heure NTP est reçue : l'horloge peut s'afficher
void setTimeValid(bool valid);

}  // namespace ui
