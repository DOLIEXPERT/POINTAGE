#include "serialcfg.h"
#include "config.h"
#include <string.h>
#include <stdio.h>
#include <ArduinoJson.h>

#ifdef ARDUINO
#  include <Arduino.h>
#endif

namespace serialcfg {

const char* const REPLY_PREFIX = "#CFG#";

static Hooks g_hooks = {nullptr, nullptr, nullptr, nullptr};

// --- Helpers de reponse -----------------------------------------------------

// Reponse d'erreur : #CFG#{"cmd":"<cmd>","ok":false,"err":"<msg>"}
static size_t fail(char* out, size_t n, const char* cmd, const char* msg) {
  int w = snprintf(out, n, "%s{\"cmd\":\"%s\",\"ok\":false,\"err\":\"%s\"}",
                   REPLY_PREFIX, cmd ? cmd : "?", msg);
  if (w < 0 || (size_t)w >= n) { if (n) out[0] = '\0'; return 0; }
  return (size_t)w;
}

// Reponse a une ligne illisible (3.2, 28/10/2026) : renvoie aussi ce qui a
// ete reellement recu, pour diagnostiquer les commandes abimees en route
// (defaut intermittent vu le 28/09 sur V1 et le 28/10 sur V2). Les 60 premiers
// octets ; tout caractere non imprimable, guillemet ou antislash devient <XX>.
static size_t failUnreadable(char* out, size_t n, const char* line) {
  char snip[64 * 4 + 1];
  size_t j = 0, len = strlen(line);
  for (size_t i = 0; i < len && i < 60 && j + 5 <= sizeof(snip); i++) {
    unsigned char c = (unsigned char)line[i];
    if (c >= 0x20 && c < 0x7f && c != '"' && c != '\\') snip[j++] = (char)c;
    else j += (size_t)snprintf(snip + j, sizeof(snip) - j, "<%02X>", c);
  }
  snip[j] = '\0';
  int w = snprintf(out, n,
                   "%s{\"cmd\":\"?\",\"ok\":false,\"err\":\"JSON invalide\",\"rxlen\":%u,\"rx\":\"%s\"}",
                   REPLY_PREFIX, (unsigned)len, snip);
  if (w < 0 || (size_t)w >= n) { if (n) out[0] = '\0'; return 0; }
  return (size_t)w;
}

// Reponse d'une commande materielle : le hook produit un fragment "k":v,...
static size_t fromHook(char* out, size_t n, const char* cmd,
                       size_t (*hook)(char*, size_t)) {
  if (!hook) return fail(out, n, cmd, "commande non supportee par ce firmware");
  char frag[1400];
  size_t fn = hook(frag, sizeof(frag));
  if (fn == 0) return fail(out, n, cmd, "echec");
  int w = snprintf(out, n, "%s{\"cmd\":\"%s\",\"ok\":true,%s}", REPLY_PREFIX, cmd, frag);
  if (w < 0 || (size_t)w >= n) { if (n) out[0] = '\0'; return 0; }
  return (size_t)w;
}

static const char* typeName(CfgType t) { return t == CfgType::STR ? "str" : "u32"; }

// --- Assemblage des lignes recues -------------------------------------------

bool LineAssembler::feed(char c) {
  if (c != '\n' && c != '\r') {                 // caractere ordinaire
    if (len_ + 1 < RX_MAX) buf_[len_++] = c;
    else                   overflow_ = true;     // ligne trop longue
    return false;
  }
  // Fin de ligne. Avec CRLF, le second caractere produit une ligne vide,
  // qui est ignoree : pas de double traitement.
  buf_[len_] = '\0';
  if (len_ == 0 && !overflow_) return false;
  return true;
}

// --- Coeur du protocole -----------------------------------------------------

size_t processLine(const char* line, char* out, size_t outSize) {
  if (!out || outSize == 0) return 0;
  if (!line || !*line)      return fail(out, outSize, "?", "ligne vide");

  JsonDocument in;
  if (deserializeJson(in, line) != DeserializationError::Ok)
    return failUnreadable(out, outSize, line);

  const char* cmd = in["cmd"].as<const char*>();
  if (!cmd) return fail(out, outSize, "?", "champ cmd manquant");

  // ---- hello : a qui parle-t-on ? ----
  if (!strcmp(cmd, "hello")) {
    int w = snprintf(out, outSize,
      "%s{\"cmd\":\"hello\",\"ok\":true,\"product\":\"DoliExpert Timeclock\","
      "\"fw\":\"%s\",\"proto\":%d,\"provisioned\":%s}",
      REPLY_PREFIX, FW_VERSION, CFG_PROTO_VERSION,
      cfgstore::isProvisioned() ? "true" : "false");
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;
  }

  // ---- schema : la page web genere son formulaire a partir de ceci ----
  if (!strcmp(cmd, "schema")) {
    size_t p = 0;
    int w = snprintf(out, outSize, "%s{\"cmd\":\"schema\",\"ok\":true,\"fields\":[", REPLY_PREFIX);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    p = (size_t)w;
    for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
      const CfgField& f = CFG_FIELDS[i];
      w = snprintf(out + p, outSize - p,
                   "%s{\"k\":\"%s\",\"l\":\"%s\",\"t\":\"%s\",\"n\":%u,\"f\":%u}",
                   i ? "," : "", f.key, f.label, typeName(f.type),
                   (unsigned)(f.type == CfgType::STR ? f.size - 1 : 0),
                   (unsigned)f.flags);
      if (w < 0 || (size_t)w >= outSize - p) { out[0] = '\0'; return 0; }
      p += (size_t)w;
    }
    w = snprintf(out + p, outSize - p, "]}");
    if (w < 0 || (size_t)w >= outSize - p) { out[0] = '\0'; return 0; }
    return p + (size_t)w;
  }

  // ---- get : valeurs courantes, secrets masques ----
  if (!strcmp(cmd, "get")) {
    char cfg[1024];
    if (cfgstore::toJson(cfg, sizeof(cfg), false) == 0)
      return fail(out, outSize, "get", "serialisation impossible");
    int w = snprintf(out, outSize, "%s{\"cmd\":\"get\",\"ok\":true,\"cfg\":%s}", REPLY_PREFIX, cfg);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;
  }

  // ---- set : applique en memoire, sans ecrire en NVS ----
  if (!strcmp(cmd, "set")) {
    JsonVariant cfgv = in["cfg"];
    if (cfgv.isNull() || !cfgv.is<JsonObject>())
      return fail(out, outSize, "set", "objet cfg manquant");
    char sub[1024];
    size_t sn = serializeJson(cfgv, sub, sizeof(sub));
    if (sn == 0 || sn >= sizeof(sub))
      return fail(out, outSize, "set", "objet cfg trop volumineux");
    // Par USB, l'operateur est physiquement devant la pointeuse : portee complete.
    int changed = cfgstore::applyJson(sub, CFG_LOCAL | CFG_SERVER);
    if (changed < 0) return fail(out, outSize, "set", "contenu invalide");
    int w = snprintf(out, outSize, "%s{\"cmd\":\"set\",\"ok\":true,\"changed\":%d}",
                     REPLY_PREFIX, changed);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;
  }

  // ---- save / factory ----
  if (!strcmp(cmd, "save")) {
    bool ok = cfgstore::save();
    if (!ok) return fail(out, outSize, "save", "ecriture NVS impossible");
    int w = snprintf(out, outSize, "%s{\"cmd\":\"save\",\"ok\":true}", REPLY_PREFIX);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;
  }
  if (!strcmp(cmd, "factory")) {
    bool ok = cfgstore::factoryReset();
    if (!ok) return fail(out, outSize, "factory", "effacement NVS impossible");
    int w = snprintf(out, outSize, "%s{\"cmd\":\"factory\",\"ok\":true}", REPLY_PREFIX);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;
  }

  // ---- commandes materielles ----
  if (!strcmp(cmd, "scan"))   return fromHook(out, outSize, "scan",   g_hooks.wifiScan);
  if (!strcmp(cmd, "status")) return fromHook(out, outSize, "status", g_hooks.status);
  if (!strcmp(cmd, "test"))   return fromHook(out, outSize, "test",   g_hooks.apiTest);

  if (!strcmp(cmd, "reboot")) {
    if (!g_hooks.reboot) return fail(out, outSize, "reboot", "commande non supportee par ce firmware");
    int w = snprintf(out, outSize, "%s{\"cmd\":\"reboot\",\"ok\":true}", REPLY_PREFIX);
    if (w < 0 || (size_t)w >= outSize) { out[0] = '\0'; return 0; }
    return (size_t)w;   // le redemarrage est declenche par handle(), apres emission
  }

  return fail(out, outSize, cmd, "commande inconnue");
}

// --- Boucle serie (materiel uniquement) -------------------------------------

#ifdef ARDUINO

static LineAssembler g_rx;
static bool g_rebootPending = false;

// Aide en clair, pour piloter la pointeuse depuis un simple moniteur serie.
static void printHelp() {
  Serial.println();
  Serial.println("--- Configuration DoliExpert Timeclock (port USB) ---");
  Serial.println("Taper une commande puis Entree :");
  Serial.println("  {\"cmd\":\"hello\"}    identite du boitier");
  Serial.println("  {\"cmd\":\"status\"}   etat : WiFi, IP, heure, memoire");
  Serial.println("  {\"cmd\":\"test\"}     teste l'API Dolibarr (n'ecrit rien)");
  Serial.println("  {\"cmd\":\"scan\"}     reseaux WiFi visibles");
  Serial.println("  {\"cmd\":\"get\"}      configuration courante");
  Serial.println("  {\"cmd\":\"schema\"}   description des parametres");
  Serial.println("  {\"cmd\":\"set\",\"cfg\":{\"site_name\":\"Atelier PL\"}}");
  Serial.println("  {\"cmd\":\"save\"}     enregistre en memoire permanente");
  Serial.println("  {\"cmd\":\"reboot\"}   redemarre");
  Serial.println("Les reponses commencent par #CFG#");
  Serial.println("-----------------------------------------------------");
  Serial.println();
}

void begin(const Hooks& h) { g_hooks = h; g_rx.reset(); }

void handle() {
  if (g_rebootPending) {
    Serial.flush();
    delay(150);                 // laisse la reponse partir avant le reset
    if (g_hooks.reboot) g_hooks.reboot();
    g_rebootPending = false;
    return;
  }

  while (Serial.available() > 0) {
    if (!g_rx.feed((char)Serial.read())) continue;

    bool tooLong = g_rx.overflowed();
    // Copie locale : la reponse est construite pendant que le tampon est reinitialise
    static char line[RX_MAX];
    strncpy(line, g_rx.line(), sizeof(line) - 1);
    line[sizeof(line) - 1] = '\0';
    g_rx.reset();

    // Tolerance : espaces ou caracteres parasites en debut de ligne
    char* p = line;
    while (*p == ' ' || *p == '\t') p++;

    if (*p != '{') {
      if (!strcmp(p, "help") || !strcmp(p, "?") || !strcmp(p, "aide")) printHelp();
      continue;                              // sinon : echo ou trace, on ignore
    }

    static char out[2048];
    size_t n = tooLong
      ? fail(out, sizeof(out), "?", "ligne trop longue")
      : processLine(p, out, sizeof(out));

    if (n == 0) n = fail(out, sizeof(out), "?", "reponse trop volumineuse");
    Serial.println(out);

    if (strstr(out, "\"cmd\":\"reboot\",\"ok\":true")) g_rebootPending = true;
  }
}

#else   // build natif : seul processLine est compile

void begin(const Hooks& h) { g_hooks = h; }
void handle() {}

#endif

} // namespace serialcfg
