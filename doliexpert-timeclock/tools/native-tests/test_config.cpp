#include "../include/config.h"
// Les tests doivent connaitre la graine de secrets.h pour verifier le
// comportement de premier demarrage.
#if defined(__has_include)
#  if __has_include("secrets.h")
#    include "secrets.h"
#  endif
#endif
#ifndef WIFI_SSID
#  define WIFI_SSID ""
#endif
#ifndef WIFI_PASS
#  define WIFI_PASS ""
#endif
#include "Preferences.h"
#include <cstdio>
#include <cstring>
#include <string>

static int fails = 0, total = 0;
static void check(bool ok, const char* what) {
  total++;
  if (!ok) { fails++; printf("  \033[31mFAIL\033[0m %s\n", what); }
  else     { printf("  ok   %s\n", what); }
}

int main() {
  char buf[2048];

  printf("\n[1] Coherence de la table des champs\n");
  {
    bool lenOk = true, dupOk = true;
    for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
      if (strlen(CFG_FIELDS[i].key) > 15) { lenOk = false; printf("     cle trop longue: %s\n", CFG_FIELDS[i].key); }
      for (size_t j = i + 1; j < CFG_FIELD_COUNT; j++)
        if (!strcmp(CFG_FIELDS[i].key, CFG_FIELDS[j].key)) { dupOk = false; printf("     doublon: %s\n", CFG_FIELDS[i].key); }
    }
    check(lenOk, "toutes les cles NVS font <= 15 caracteres");
    check(dupOk, "aucune cle en double");
    check(CFG_FIELD_COUNT == 16, "16 champs declares");
  }

  printf("\n[2] Premier demarrage : NVS vide -> valeurs d'usine\n");
  Preferences::wipe();
  cfgstore::begin();
  {
    const Config& c = cfgstore::get();
    check(!strcmp(c.siteName, "CM Services"),         "site_name = CM Services");
    check(!strcmp(c.msgPrompt, "Presentez un badge"), "msg_prompt par defaut");
    check(c.backlightSec == 30 && c.cooldownMs == 2500 && c.debounceMs == 3000, "timeouts = valeurs du firmware V1.8");
    check(c.beepEnabled == 1, "bips actifs");
    check(!strcmp(c.wifiSsid, WIFI_SSID), "SSID initialise depuis la graine secrets.h");
    check(cfgstore::isProvisioned() == (WIFI_SSID[0] != '\0'), "isProvisioned coherent avec la graine");
  }

  printf("\n[3] Export JSON : les secrets sont masques\n");
  {
    strcpy(cfgstore::mutable_().apiKey, "SUPER_SECRET_123");
    size_t n = cfgstore::toJson(buf, sizeof(buf), false);
    check(n > 0, "serialisation reussie");
    check(strstr(buf, "SUPER_SECRET_123") == nullptr, "la cle API n'apparait PAS en clair");
    check(strstr(buf, "\"api_key\":\"***\"") != nullptr, "cle API renseignee -> \"***\"");
    char savedPass[65]; strcpy(savedPass, cfgstore::get().wifiPass);
    cfgstore::mutable_().wifiPass[0] = '\0';
    cfgstore::toJson(buf, sizeof(buf), false);
    check(strstr(buf, "\"wifi_pass\":\"\"") != nullptr, "champ secret vide -> \"\" (et non ***)");
    strcpy(cfgstore::mutable_().wifiPass, savedPass);
    n = cfgstore::toJson(buf, sizeof(buf), true);
    check(strstr(buf, "SUPER_SECRET_123") != nullptr, "includeSecrets=true -> valeur reelle");
  }

  printf("\n[4] SECURITE : Dolibarr ne doit PAS pouvoir toucher au reseau\n");
  {
    const char* hostile = "{\"wifi_ssid\":\"PIRATE\",\"api_url\":\"http://evil.tld\",\"api_key\":\"X\",\"site_name\":\"Atelier\"}";
    int ch = cfgstore::applyJson(hostile, CFG_SERVER);
    const Config& c = cfgstore::get();
    check(ch == 1, "1 seul champ applique (site_name)");
    check(strcmp(c.wifiSsid, "PIRATE") != 0, "wifi_ssid REFUSE en scope serveur");
    check(strcmp(c.apiUrl, "http://evil.tld") != 0, "api_url REFUSE en scope serveur");
    check(!strcmp(c.apiKey, "SUPER_SECRET_123"), "api_key REFUSEE en scope serveur");
    check(!strcmp(c.siteName, "Atelier"), "site_name accepte");
  }

  printf("\n[5] Scope USB : tout est modifiable\n");
  {
    int ch = cfgstore::applyJson("{\"wifi_ssid\":\"BOX-CMS\",\"wifi_pass\":\"motdepasse\","
                                 "\"api_url\":\"https://erp.test/api.php\",\"beep_on\":0}", CFG_LOCAL | CFG_SERVER);
    const Config& c = cfgstore::get();
    check(ch == 4, "4 champs modifies");
    check(!strcmp(c.wifiSsid, "BOX-CMS"), "SSID applique");
    check(c.beepEnabled == 0, "beep_on=0 applique (entier)");
    check(cfgstore::isProvisioned(), "pointeuse desormais provisionnee");
  }

  printf("\n[6] Renvoi d'un secret masque -> valeur conservee\n");
  {
    cfgstore::applyJson("{\"api_key\":\"***\",\"wifi_pass\":\"***\"}", CFG_LOCAL | CFG_SERVER);
    const Config& c = cfgstore::get();
    check(!strcmp(c.apiKey, "SUPER_SECRET_123"), "api_key inchangee");
    check(!strcmp(c.wifiPass, "motdepasse"), "wifi_pass inchange");
  }

  printf("\n[7] Persistance : save() puis rechargement\n");
  {
    cfgstore::save();
    memset(&cfgstore::mutable_(), 0xAA, sizeof(Config));   // on salit la RAM
    cfgstore::begin();
    const Config& c = cfgstore::get();
    check(!strcmp(c.wifiSsid, "BOX-CMS"), "SSID relu depuis la NVS");
    check(!strcmp(c.apiKey, "SUPER_SECRET_123"), "cle API relue");
    check(c.beepEnabled == 0, "beep_on relu");
    check(!strcmp(c.siteName, "Atelier"), "site_name relu");
  }

  printf("\n[8] Robustesse\n");
  {
    check(cfgstore::applyJson("ceci n'est pas du json", CFG_LOCAL) == -1, "JSON invalide -> -1");
    check(cfgstore::applyJson("[1,2,3]", CFG_LOCAL) == -1, "tableau JSON -> -1");
    check(cfgstore::applyJson("{\"inconnu\":\"x\"}", CFG_LOCAL) == 0, "cle inconnue ignoree");
    check(cfgstore::applyJson("{\"site_name\":\"Atelier\"}", CFG_LOCAL) == 0, "valeur identique -> 0 modification");
    check(cfgstore::toJson(buf, 20, false) == 0, "buffer trop petit -> 0, pas de debordement");
    char big[300]; memset(big, 'X', sizeof(big)); big[sizeof(big)-1] = '\0';
    std::string j = std::string("{\"site_name\":\"") + big + "\"}";
    cfgstore::applyJson(j.c_str(), CFG_LOCAL);
    check(strlen(cfgstore::get().siteName) == 20, "chaine trop longue tronquee a 20 (buffer 21)");
  }

  printf("\n[9] Retour usine\n");
  {
    cfgstore::factoryReset();
    const Config& c = cfgstore::get();
    check(!strcmp(c.siteName, "CM Services"), "valeurs d'usine restaurees");
    check(!strcmp(c.wifiSsid, WIFI_SSID), "SSID revenu a la graine secrets.h");
    cfgstore::begin();
    check(!strcmp(cfgstore::get().siteName, "CM Services"), "NVS bien effacee (rechargement)");
  }

  printf("\n[10] La NVS a priorite sur la graine secrets.h\n");
  {
    Preferences::wipe();
    cfgstore::begin();
    check(!strcmp(cfgstore::get().wifiSsid, WIFI_SSID), "NVS vierge -> graine appliquee");
    strcpy(cfgstore::mutable_().wifiSsid, "RESEAU-CLIENT");
    cfgstore::save();
    cfgstore::begin();
    check(!strcmp(cfgstore::get().wifiSsid, "RESEAU-CLIENT"), "valeur NVS conservee, graine ignoree");
    // Cas critique : un SSID volontairement efface ne doit PAS revenir
    cfgstore::mutable_().wifiSsid[0] = '\0';
    cfgstore::save();
    cfgstore::begin();
    check(cfgstore::get().wifiSsid[0] == '\0', "SSID efface volontairement ne repasse pas a la graine");
  }

  printf("\n%s  %d/%d assertions\n\n", fails ? "\033[31mECHEC\033[0m" : "\033[32mTOUT PASSE\033[0m", total - fails, total);
  return fails ? 1 : 0;
}
