// Aperçu des écrans sur PC : dessine chaque écran avec le même code que le
// firmware (src/ui_draw.cpp) dans un sprite LovyanGFX, puis l'enregistre en
// image PPM. Voir build.sh.
#include "ui_draw.h"
#include <cstdio>

using namespace uidraw;

static void save(lgfx::LGFX_Sprite& s, const char* name) {
  char path[128];
  snprintf(path, sizeof(path), "out/%s.ppm", name);
  FILE* f = fopen(path, "wb");
  fprintf(f, "P6\n%d %d\n255\n", (int)s.width(), (int)s.height());
  for (int y = 0; y < s.height(); y++)
    for (int x = 0; x < s.width(); x++) {
      auto c = s.readPixelRGB(x, y);
      fputc(c.R8(), f); fputc(c.G8(), f); fputc(c.B8(), f);
    }
  fclose(f);
  printf("%s\n", path);
}

int main() {
  initFonts();
  lgfx::LGFX_Sprite s;
  s.setColorDepth(16);
  s.createSprite(W, H);

  idle(s, {"CM Services", "Présentez votre badge", Net::ONLINE, true, 8, 42, 17, "Lundi 12 octobre 2026"});
  save(s, "01_accueil");
  // Mise à jour partielle : heure et secondes redessinées seules
  clock(s, 0, 0, true, 23, 59); seconds(s, 0, 0, true, 59);
  header(s, 0, 0, "Garage CM Services — Nevers", Net::CONNECTING);
  save(s, "02_accueil_maj_partielle");
  idle(s, {"DoliPointage", "Présentez votre badge", Net::OFFLINE, false, 0, 0, 0, ""});
  save(s, "03_accueil_sans_heure");

  result(s, {Tone::OK, Icon::CHECK, "Christophe DUCROS", "Entrée · matin", "08:02", "Merci, bonne journée !"});
  save(s, "10_pointage_ok");
  result(s, {Tone::OK, Icon::CHECK, "Maxime NEDELLEC-BRETIN de la Fontaine", "Sortie · après-midi", "17:31", "Merci, bonne journée !"});
  save(s, "11_pointage_nom_long");
  result(s, {Tone::WARN, Icon::CLOCK, "Léo PAGE", "Journée complète", "", ""});
  save(s, "12_journee_complete");
  result(s, {Tone::WARN, Icon::CLOCK, "Badge déjà pointé", "Patientez un instant", "", ""});
  save(s, "13_anti_rebond");
  result(s, {Tone::ERR, Icon::CROSS, "Badge inconnu", "Voir l’administrateur", "", "Badge 041C6F0BCB2A81"});
  save(s, "14_badge_inconnu");
  result(s, {Tone::WARN, Icon::WIFI_OFF, "Hors ligne", "Serveur injoignable", "", "Réessayez dans un instant"});
  save(s, "15_hors_ligne");

  message(s, {Tone::INFO, Icon::NFC, "DoliPointage", "Démarrage…", "Posez un badge pour effacer le WiFi", "Firmware 3.0 · ESP32-S3", 40});
  save(s, "20_demarrage");
  message(s, {Tone::INFO, Icon::WIFI, "Connexion WiFi…", "Box-CMS", "", "", -1});
  save(s, "21_connexion");
  message(s, {Tone::INFO, Icon::WIFI, "Configuration WiFi", "Réseau « DoliPointage-Setup »", "puis ouvrez 192.168.4.1", "Portail ouvert 3 minutes", -1});
  save(s, "22_portail");
  message(s, {Tone::INFO, Icon::DOTS, "Vérification…", "", "041C6F0BCB2A81", "", -1});
  save(s, "23_verification");
  message(s, {Tone::WARN, Icon::REBOOT, "Maintenance", "Redémarrage programmé…", "", "", -1});
  save(s, "24_maintenance");
  return 0;
}
