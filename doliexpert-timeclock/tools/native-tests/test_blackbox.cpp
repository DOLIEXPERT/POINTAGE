// Tests natifs V2.3 : boite noire (persistance a travers les redemarrages)
// et CRC_A de reference du test fonctionnel RC522.
#include "../../include/blackbox.h"
#include "../../include/crca.h"
#include "Preferences.h"
#include <ArduinoJson.h>
#include <cstdio>
#include <cstring>
#include <cstdlib>
#include <ctime>

static int fails = 0, total = 0;
static void check(bool ok, const char* what) {
  total++;
  if (!ok) { fails++; printf("  \033[31mFAIL\033[0m %s\n", what); }
  else     { printf("  ok   %s\n", what); }
}

// Relit le fragment produit par diag comme un objet JSON complet
static bool diag(JsonDocument& d, uint32_t now, uint32_t up) {
  char frag[1800], full[1900];
  size_t n = blackbox::toJsonFragment(frag, sizeof(frag), now, up);
  if (n == 0) return false;
  snprintf(full, sizeof(full), "{%s}", frag);
  return deserializeJson(d, full) == DeserializationError::Ok;
}

int main() {
  setenv("TZ", "CET-1CEST,M3.5.0,M10.5.0/3", 1);
  tzset();
  JsonDocument d;

  printf("\n[1] CRC_A de reference (ISO 14443-3 annexe B)\n");
  {
    const uint8_t a[] = {0x00, 0x00};
    const uint8_t b[] = {0x12, 0x34};
    uint16_t ca = crcA(a, 2), cb = crcA(b, 2);
    check((ca & 0xFF) == 0xA0 && (ca >> 8) == 0x1E, "00 00 -> A0 1E");
    check((cb & 0xFF) == 0x26 && (cb >> 8) == 0xCF, "12 34 -> 26 CF");
  }

  printf("\n[2] Premier demarrage : boite noire vierge\n");
  Preferences::wipe();
  {
    blackbox::begin(1 /*POWERON*/);
    check(blackbox::data().boots == 1, "1 demarrage compte");
    check(blackbox::data().ringCount == 1, "historique : 1 entree");
    check(diag(d, 0, 5), "diag : JSON valide meme sans heure");
    check(!strcmp(d["cur"]["reason"] | "", "POWERON"), "cause du demarrage restituee");
    check(!strcmp(d["cur"]["badge"] | "", "-"), "date inconnue -> \"-\"");
  }

  printf("\n[3] Une journee de fonctionnement puis redemarrage nocturne\n");
  const uint32_t T0 = 1792303200;            // 18/10/2026 08:00 heure de Paris
  {
    blackbox::Session& s = blackbox::cur();
    s.badges = 42;
    s.lastBadge = T0 + 9 * 3600;             // 17:00
    s.lastPresence = T0 + 9 * 3600 + 60;
    s.lastServerOk = T0 + 9 * 3600 + 300;
    blackbox::save(T0 + 10 * 3600, 36000);
    blackbox::begin(3 /*SOFTWARE*/);         // simulation du reboot de 3 h
    check(blackbox::data().boots == 2, "2 demarrages");
    check(blackbox::data().prev.badges == 42, "session precedente conservee");
    check(blackbox::cur().badges == 0, "nouvelle session remise a zero");
    check(diag(d, T0 + 86400, 60), "diag valide");
    check(!strcmp(d["prev"]["badge"] | "", "18/10 17:00:00"), "dernier badge de la veille, en heure locale");
    check(strcmp(d["prev"]["badge"] | "", d["prev"]["presence"] | "") != 0,
          "chaque date est distincte (pas de tampon partage)");
    check(!strcmp(d["cur"]["reason"] | "", "SOFTWARE"), "cause du reboot planifie");
  }

  printf("\n[4] Le scenario CM Service : lecteur muet puis debranchement\n");
  {
    blackbox::Session& s = blackbox::cur();
    s.lastPresence = T0 + 86400 + 3000;      // quelqu'un devant la pointeuse...
    s.readerFaults = 1;
    s.lastFaultKind = blackbox::FAULT_CRC;
    blackbox::save(T0 + 86400 + 3100, 3100);
    blackbox::begin(1 /*POWERON : debranche*/);
    check(diag(d, 0, 10), "diag valide");
    check(!strcmp(d["prev"]["fault_kind"] | "", "CRC"), "nature du defaut lisible apres debranchement");
    check((d["prev"]["reader_faults"] | 0) == 1, "compteur de defauts conserve");
    check(!strcmp(d["prev"]["badge"] | "x", "-"), "aucun badge lu ce matin-la : visible");
    JsonArray r = d["resets"].as<JsonArray>();
    check(r.size() == 3, "historique : 3 redemarrages");
    check(!strncmp(r[2] | "", "POWERON", 7), "le plus recent en dernier");
  }

  printf("\n[5] Economie de la flash\n");
  {
    blackbox::save(T0 + 90000, 100);
    uint32_t savedAt = blackbox::data().cur.savedAt;
    blackbox::save(T0 + 95000, 5100);        // rien n'a change
    check(blackbox::data().cur.savedAt == savedAt, "pas d'ecriture si aucun evenement");
    blackbox::cur().badges++;
    blackbox::save(T0 + 96000, 6100);
    check(blackbox::data().cur.savedAt == T0 + 96000, "ecriture des qu'un evenement survient");
  }

  printf("\n[6] Anneau des redemarrages et effacement\n");
  {
    for (int i = 0; i < 10; i++) blackbox::begin(6 /*TASK_WDT*/);
    check(blackbox::data().ringCount == blackbox::RING, "anneau borne a RING entrees");
    check(diag(d, 0, 1) && d["resets"].as<JsonArray>().size() == (size_t)blackbox::RING, "diag : anneau complet");
    blackbox::clear();
    check(blackbox::data().boots == 1 && blackbox::data().ringCount == 0, "clear : historique efface");
    // persistance du clear
    blackbox::begin(1);
    check(blackbox::data().boots == 2 && blackbox::data().prev.badges == 0, "clear persiste en NVS");
  }

  printf("\n[7] Donnees corrompues en NVS\n");
  {
    Preferences p; p.begin("doliblackbox");
    char junk[16] = "pas une bb";
    p.putBytes("bb", junk, sizeof(junk));     // mauvaise taille
    blackbox::begin(1);
    check(blackbox::data().boots == 1, "taille inattendue -> repart de zero, sans planter");
  }

  printf("\n%s  %d/%d assertions\n\n", fails ? "\033[31mECHEC\033[0m" : "\033[32mTOUT PASSE\033[0m", total - fails, total);
  return fails ? 1 : 0;
}
