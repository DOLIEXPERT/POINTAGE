#include "../include/serialcfg.h"
#include "../include/config.h"
#include "Preferences.h"
#include <ArduinoJson.h>
#include <cstdio>
#include <cstring>

static int fails = 0, total = 0;
static void check(bool ok, const char* what) {
  total++;
  if (!ok) { fails++; printf("  \033[31mFAIL\033[0m %s\n", what); }
  else     { printf("  ok   %s\n", what); }
}

// Toute reponse doit commencer par #CFG# et le reste doit etre du JSON valide.
static bool wellFormed(const char* r, JsonDocument& doc) {
  size_t pl = strlen(serialcfg::REPLY_PREFIX);
  if (strncmp(r, serialcfg::REPLY_PREFIX, pl) != 0) return false;
  return deserializeJson(doc, r + pl) == DeserializationError::Ok;
}

// Faux hooks, pour tester sans ESP32
static size_t fakeScan(char* o, size_t n)   { return (size_t)snprintf(o, n, "\"nets\":[{\"ssid\":\"ClanCampbell\",\"rssi\":-52,\"enc\":1}]"); }
static size_t fakeStatus(char* o, size_t n) { return (size_t)snprintf(o, n, "\"wifi\":\"CONNECTED\",\"ip\":\"192.168.1.42\",\"rssi\":-52"); }
static size_t failingTest(char* o, size_t n){ (void)o; (void)n; return 0; }
static size_t fakeDiag(char* o, size_t n)   { return (size_t)snprintf(o, n, "\"boots\":7,\"prev\":{\"reason\":\"POWERON\"}"); }
static bool   g_cleared = false;
static void   fakeDiagClear() { g_cleared = true; }
static bool   g_rebooted = false;
static void   fakeReboot() { g_rebooted = true; }

int main() {
  char r[2560];
  JsonDocument d;

  Preferences::wipe();
  cfgstore::begin();
  serialcfg::Hooks h = { fakeScan, fakeStatus, failingTest, fakeReboot, fakeDiag, fakeDiagClear };
  serialcfg::begin(h);

  printf("\n[1] hello : identification du boitier\n");
  {
    size_t n = serialcfg::processLine("{\"cmd\":\"hello\"}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d), "reponse prefixee #CFG# et JSON valide");
    check(d["ok"] == true && !strcmp(d["product"] | "", "DoliExpert Timeclock"), "produit identifie");
    check(!strcmp(d["fw"] | "", FW_VERSION), "version firmware annoncee");
    check((d["proto"] | 0) == CFG_PROTO_VERSION, "version de protocole annoncee");
  }

  printf("\n[2] schema : la page web genere son formulaire\n");
  {
    size_t n = serialcfg::processLine("{\"cmd\":\"schema\"}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d), "reponse bien formee");
    JsonArray f = d["fields"].as<JsonArray>();
    check(f.size() == CFG_FIELD_COUNT, "tous les champs decrits");
    bool foundSsid = false, labelOk = false, flagsOk = false;
    for (JsonObject o : f) {
      if (!strcmp(o["k"] | "", "wifi_ssid")) {
        foundSsid = true;
        labelOk = (strlen(o["l"] | "") > 0);
        flagsOk = ((o["f"] | 0) & CFG_LOCAL) && !((o["f"] | 0) & CFG_SERVER);
        check((o["n"] | 0) == 32, "taille utile du SSID annoncee (32)");
      }
      if (!strcmp(o["k"] | "", "api_key"))
        check(((o["f"] | 0) & CFG_SECRET) != 0, "api_key marquee secrete");
    }
    check(foundSsid, "wifi_ssid present");
    check(labelOk, "libelle non vide");
    check(flagsOk, "wifi_ssid : local, non pilotable par le serveur");
  }

  printf("\n[3] get : les secrets ne sortent jamais en clair\n");
  {
    strcpy(cfgstore::mutable_().apiKey, "CLE_REELLE_32_CARACTERES_XXXXXXX");
    size_t n = serialcfg::processLine("{\"cmd\":\"get\"}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d), "reponse bien formee");
    check(strstr(r, "CLE_REELLE") == nullptr, "cle API absente de la trame");
    check(!strcmp(d["cfg"]["api_key"] | "", "***"), "cle API masquee");
  }

  printf("\n[4] set puis save\n");
  {
    size_t n = serialcfg::processLine(
      "{\"cmd\":\"set\",\"cfg\":{\"site_name\":\"Atelier PL\",\"beep_on\":0}}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d) && d["ok"] == true, "set accepte");
    check((d["changed"] | -1) == 2, "2 champs modifies");
    check(!strcmp(cfgstore::get().siteName, "Atelier PL"), "valeur appliquee en memoire");
    serialcfg::processLine("{\"cmd\":\"save\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == true, "save accepte");
    cfgstore::begin();
    check(!strcmp(cfgstore::get().siteName, "Atelier PL"), "valeur relue depuis la NVS");
  }

  printf("\n[5] set : un secret masque ne doit pas ecraser la vraie valeur\n");
  {
    serialcfg::processLine("{\"cmd\":\"set\",\"cfg\":{\"api_key\":\"***\"}}", r, sizeof(r));
    check(wellFormed(r, d) && (d["changed"] | -1) == 0, "aucun changement sur \"***\"");
  }

  printf("\n[6] Robustesse du protocole\n");
  {
    serialcfg::processLine("pas du json", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "ligne non JSON -> erreur propre");
    serialcfg::processLine("{\"foo\":1}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "cmd manquant -> erreur propre");
    serialcfg::processLine("{\"cmd\":\"nawak\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "commande inconnue -> erreur propre");
    serialcfg::processLine("{\"cmd\":\"set\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "set sans cfg -> erreur propre");
    check(serialcfg::processLine("{\"cmd\":\"schema\"}", r, 40) == 0, "buffer trop petit -> 0, pas de debordement");
    check(serialcfg::processLine("", r, sizeof(r)) > 0 && d["ok"] == false, "ligne vide -> erreur propre");
  }

  printf("\n[7] Caracteres speciaux : la trame doit rester du JSON valide\n");
  {
    serialcfg::processLine("{\"cmd\":\"set\",\"cfg\":{\"wifi_ssid\":\"Box \\\"Chez Nous\\\"\"}}", r, sizeof(r));
    size_t n = serialcfg::processLine("{\"cmd\":\"get\"}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d), "SSID contenant des guillemets -> trame valide");
    check(!strcmp(d["cfg"]["wifi_ssid"] | "", "Box \"Chez Nous\""), "valeur restituee intacte");
  }

  printf("\n[8] Commandes materielles : hooks\n");
  {
    size_t n = serialcfg::processLine("{\"cmd\":\"scan\"}", r, sizeof(r));
    check(n > 0 && wellFormed(r, d) && d["ok"] == true, "scan : fragment du hook integre");
    check(!strcmp(d["nets"][0]["ssid"] | "", "ClanCampbell"), "contenu du scan lisible");
    serialcfg::processLine("{\"cmd\":\"status\"}", r, sizeof(r));
    check(wellFormed(r, d) && !strcmp(d["ip"] | "", "192.168.1.42"), "status : fragment integre");
    serialcfg::processLine("{\"cmd\":\"test\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "hook en echec -> erreur propre (pas de trame cassee)");
    serialcfg::processLine("{\"cmd\":\"diag\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == true && (d["boots"] | 0) == 7, "diag (V2.3) : boite noire integree");
    serialcfg::processLine("{\"cmd\":\"diagclear\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == true && g_cleared, "diagclear (V2.3) : effacement demande");
  }

  printf("\n[9] Hooks absents : degradation propre\n");
  {
    serialcfg::Hooks none = {nullptr, nullptr, nullptr, nullptr, nullptr, nullptr};
    serialcfg::begin(none);
    serialcfg::processLine("{\"cmd\":\"diag\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "diag sans hook -> non supportee (firmware < 2.3)");
    serialcfg::processLine("{\"cmd\":\"scan\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "scan sans hook -> non supportee");
    serialcfg::processLine("{\"cmd\":\"reboot\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == false, "reboot sans hook -> non supportee");
    serialcfg::begin(h);
    serialcfg::processLine("{\"cmd\":\"reboot\"}", r, sizeof(r));
    check(wellFormed(r, d) && d["ok"] == true, "reboot avec hook -> accuse de reception");
  }

  printf("\n[10] Fins de ligne : CR, LF et CRLF (bug rencontre au moniteur serie)\n");
  {
    auto lines = [](const char* input, char collected[8][128]) {
      serialcfg::LineAssembler la;
      int k = 0;
      for (const char* p = input; *p; p++)
        if (la.feed(*p) && k < 8) { strncpy(collected[k], la.line(), 127); collected[k][127]='\0'; k++; la.reset(); }
      return k;
    };
    char c[8][128];
    check(lines("{\"cmd\":\"hello\"}\n", c) == 1 && !strcmp(c[0], "{\"cmd\":\"hello\"}"), "LF seul (Linux, page web)");
    check(lines("{\"cmd\":\"hello\"}\r", c) == 1 && !strcmp(c[0], "{\"cmd\":\"hello\"}"), "CR seul (moniteur PlatformIO)");
    check(lines("{\"cmd\":\"hello\"}\r\n", c) == 1 && !strcmp(c[0], "{\"cmd\":\"hello\"}"), "CRLF -> une seule ligne, pas deux");
    check(lines("\r\n\r\n\n\r", c) == 0, "lignes vides ignorees");
    check(lines("{\"a\":1}\r\n{\"b\":2}\r\n", c) == 2, "deux commandes enchainees");
    // ligne trop longue : signalee, et la suivante reste lisible
    {
      serialcfg::LineAssembler la;
      for (size_t i = 0; i < serialcfg::RX_MAX + 50; i++) la.feed('x');
      bool got = la.feed('\n');
      check(got && la.overflowed(), "ligne trop longue -> signalee, pas de debordement");
      la.reset();
      bool ok2 = false;
      for (const char* p = "{\"cmd\":\"get\"}\n"; *p; p++) if (la.feed(*p)) ok2 = !strcmp(la.line(), "{\"cmd\":\"get\"}");
      check(ok2, "la commande suivante est correctement lue");
    }
  }

  printf("\n%s  %d/%d assertions\n\n", fails ? "\033[31mECHEC\033[0m" : "\033[32mTOUT PASSE\033[0m", total - fails, total);
  return fails ? 1 : 0;
}
