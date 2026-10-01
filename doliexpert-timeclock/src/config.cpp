#include "config.h"
#include <string.h>
#include <stdio.h>
#include <Preferences.h>
#include <ArduinoJson.h>

// secrets.h sert de graine au tout premier demarrage (retro-compatibilite
// avec les pointeuses deja deployees). Une fois la NVS ecrite, il n'est
// plus consulte. Le fichier est optionnel.
#if defined(__has_include)
#  if __has_include("secrets.h")
#    include "secrets.h"
#    define HAS_SECRETS_H 1
#  endif
#endif

// GARDE-FOU : les valeurs de secrets.h doivent etre des #define.
// Un "constexpr const char* X" est invisible pour le preprocesseur : la graine
// serait silencieusement ignoree et remplacee par la valeur d'usine.
// Mieux vaut casser la compilation que livrer une pointeuse mal reglee.
#ifdef HAS_SECRETS_H
#  if !defined(API_URL) || !defined(API_KEY)
#    error "secrets.h : API_URL et API_KEY doivent etre declares avec #define (pas constexpr). Voir include/secrets.h.example."
#  endif
#  if !defined(TIMEZONE) || !defined(NTP_SERVER_1) || !defined(NTP_SERVER_2)
#    error "secrets.h : TIMEZONE, NTP_SERVER_1 et NTP_SERVER_2 doivent etre declares avec #define (pas constexpr). Voir include/secrets.h.example."
#  endif
#endif

#ifndef API_URL
#  define API_URL ""
#endif
#ifndef API_KEY
#  define API_KEY ""
#endif
#ifndef TIMEZONE
#  define TIMEZONE "CET-1CEST,M3.5.0,M10.5.0/3"
#endif
#ifndef NTP_SERVER_1
#  define NTP_SERVER_1 "fr.pool.ntp.org"
#endif
#ifndef NTP_SERVER_2
#  define NTP_SERVER_2 "pool.ntp.org"
#endif
// Identifiants WiFi : optionnels. Renseignes dans secrets.h, ils servent de
// graine au premier demarrage (pratique en atelier). Sur une pointeuse
// destinee au client, les laisser vides et configurer par USB ou par portail.
#ifndef WIFI_SSID
#  define WIFI_SSID ""
#endif
#ifndef WIFI_PASS
#  define WIFI_PASS ""
#endif

// Namespace NVS (15 caracteres maximum)
static const char* NVS_NS = "dolipointage";

// ---------------------------------------------------------------------------
// Table des champs : LA source de verite. Ajouter un parametre = 1 ligne ici.
// Rappel : la cle NVS est limitee a 15 caracteres.
// ---------------------------------------------------------------------------
#define F_STR(field, key, label, flags) \
  { key, label, CfgType::STR, (uint16_t)offsetof(Config, field), (uint16_t)sizeof(Config::field), (uint8_t)(flags) }
#define F_U32(field, key, label, flags) \
  { key, label, CfgType::U32, (uint16_t)offsetof(Config, field), 4, (uint8_t)(flags) }

const CfgField CFG_FIELDS[] = {
  // --- Niveau 1 : bootstrap local (USB) ---
  F_STR(wifiSsid,  "wifi_ssid",    "Reseau WiFi (SSID)",            CFG_LOCAL),
  F_STR(wifiPass,  "wifi_pass",    "Mot de passe WiFi",             CFG_LOCAL | CFG_SECRET),
  F_STR(apiUrl,    "api_url",      "URL de l'API Dolibarr",         CFG_LOCAL),
  F_STR(apiKey,    "api_key",      "Cle API",                       CFG_LOCAL | CFG_SECRET),
  // --- Niveau 2 : metier, pilotable depuis Dolibarr ---
  F_STR(siteName,  "site_name",    "Nom du site (11 car. max)",     CFG_LOCAL | CFG_SERVER),
  F_STR(msgPrompt, "msg_prompt",   "Message d'accueil",             CFG_LOCAL | CFG_SERVER),
  F_STR(msgThanks, "msg_thanks",   "Message de confirmation",       CFG_LOCAL | CFG_SERVER),
  F_STR(msgWait,   "msg_wait",     "Message d'attente",             CFG_LOCAL | CFG_SERVER),
  F_STR(timezone,  "tz",           "Fuseau horaire (TZ POSIX)",     CFG_LOCAL | CFG_SERVER),
  F_STR(ntp1,      "ntp1",         "Serveur NTP principal",         CFG_LOCAL | CFG_SERVER),
  F_STR(ntp2,      "ntp2",         "Serveur NTP secondaire",        CFG_LOCAL | CFG_SERVER),
  F_U32(backlightSec, "backlight_s","Extinction ecran (s)",         CFG_LOCAL | CFG_SERVER),
  F_U32(cooldownMs,   "cooldown_ms","Duree d'affichage resultat (ms)", CFG_LOCAL | CFG_SERVER),
  F_U32(debounceMs,   "debounce_ms","Anti-rebond meme badge (ms)",  CFG_LOCAL | CFG_SERVER),
  F_U32(beepEnabled,  "beep_on",    "Bips sonores (0/1)",           CFG_LOCAL | CFG_SERVER),
  F_U32(cfgPeriodMin, "cfg_period_m","Relecture config serveur (min)", CFG_LOCAL | CFG_SERVER),
};
const size_t CFG_FIELD_COUNT = sizeof(CFG_FIELDS) / sizeof(CFG_FIELDS[0]);

#undef F_STR
#undef F_U32

// ---------------------------------------------------------------------------
static Config g_cfg;
static Preferences g_prefs;
static bool g_nvsOk = false;

static inline char*     strPtr(Config& c, const CfgField& f) { return (char*)((uint8_t*)&c + f.offset); }
static inline uint32_t* u32Ptr(Config& c, const CfgField& f) { return (uint32_t*)((uint8_t*)&c + f.offset); }

// Copie bornee, toujours terminee par NUL.
static void setStr(char* dst, size_t cap, const char* src) {
  if (cap == 0) return;
  size_t n = 0;
  if (src) { while (n + 1 < cap && src[n]) { dst[n] = src[n]; n++; } }
  dst[n] = '\0';
}

static void loadDefaults(Config& c) {
  memset(&c, 0, sizeof(c));
  setStr(c.wifiSsid,  sizeof(c.wifiSsid),  WIFI_SSID);
  setStr(c.wifiPass,  sizeof(c.wifiPass),  WIFI_PASS);
  setStr(c.apiUrl,    sizeof(c.apiUrl),    API_URL);
  setStr(c.apiKey,    sizeof(c.apiKey),    API_KEY);
  setStr(c.siteName,  sizeof(c.siteName),  "CM Services");
  setStr(c.msgPrompt, sizeof(c.msgPrompt), "Presentez un badge");
  setStr(c.msgThanks, sizeof(c.msgThanks), "Merci !");
  setStr(c.msgWait,   sizeof(c.msgWait),   "Patientez un instant");
  setStr(c.timezone,  sizeof(c.timezone),  TIMEZONE);
  setStr(c.ntp1,      sizeof(c.ntp1),      NTP_SERVER_1);
  setStr(c.ntp2,      sizeof(c.ntp2),      NTP_SERVER_2);
  c.backlightSec = 30;
  c.cooldownMs   = 2500;
  c.debounceMs   = 3000;
  c.beepEnabled  = 1;
  c.cfgPeriodMin = 60;
}

namespace cfgstore {

bool begin() {
  loadDefaults(g_cfg);
  g_nvsOk = g_prefs.begin(NVS_NS, false);
  if (!g_nvsOk) return false;

  for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
    const CfgField& f = CFG_FIELDS[i];
    if (!g_prefs.isKey(f.key)) continue;          // jamais ecrit : on garde le defaut
    if (f.type == CfgType::STR) {
      char* dst = strPtr(g_cfg, f);
      g_prefs.getString(f.key, dst, f.size);
      dst[f.size - 1] = '\0';
    } else {
      *u32Ptr(g_cfg, f) = g_prefs.getUInt(f.key, *u32Ptr(g_cfg, f));
    }
  }
  return true;
}

const Config& get()      { return g_cfg; }
Config&       mutable_() { return g_cfg; }

bool save() {
  if (!g_nvsOk) return false;
  for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
    const CfgField& f = CFG_FIELDS[i];
    if (f.type == CfgType::STR) g_prefs.putString(f.key, strPtr(g_cfg, f));
    else                        g_prefs.putUInt(f.key, *u32Ptr(g_cfg, f));
  }
  return true;
}

bool factoryReset() {
  if (!g_nvsOk) return false;
  bool ok = g_prefs.clear();
  loadDefaults(g_cfg);
  return ok;
}

size_t toJson(char* out, size_t outSize, bool includeSecrets) {
  if (!out || outSize == 0) return 0;
  JsonDocument doc;
  for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
    const CfgField& f = CFG_FIELDS[i];
    if (f.type == CfgType::STR) {
      const char* v = strPtr(g_cfg, f);
      if ((f.flags & CFG_SECRET) && !includeSecrets) doc[f.key] = (v[0] ? "***" : "");
      else                                           doc[f.key] = v;
    } else {
      doc[f.key] = *u32Ptr(g_cfg, f);
    }
  }
  size_t n = serializeJson(doc, out, outSize);
  if (n == 0 || n >= outSize) { out[0] = '\0'; return 0; }   // buffer trop petit
  return n;
}

int applyJson(const char* json, uint8_t scopeMask) {
  JsonDocument doc;
  if (deserializeJson(doc, json) != DeserializationError::Ok) return -1;
  if (!doc.is<JsonObject>()) return -1;

  int changed = 0;
  for (size_t i = 0; i < CFG_FIELD_COUNT; i++) {
    const CfgField& f = CFG_FIELDS[i];
    if (!(f.flags & scopeMask)) continue;          // hors perimetre : ignore
    JsonVariant v = doc[f.key];
    if (v.isNull()) continue;                      // absent : inchange

    if (f.type == CfgType::STR) {
      const char* s = v.as<const char*>();
      if (!s) continue;
      // Un secret renvoye masque signifie "ne touche pas a cette valeur"
      if ((f.flags & CFG_SECRET) && strcmp(s, "***") == 0) continue;
      char* dst = strPtr(g_cfg, f);
      if (strcmp(dst, s) != 0) { setStr(dst, f.size, s); changed++; }
    } else {
      if (!v.is<uint32_t>() && !v.is<int>()) continue;
      uint32_t nv = v.as<uint32_t>();
      uint32_t* dst = u32Ptr(g_cfg, f);
      if (*dst != nv) { *dst = nv; changed++; }
    }
  }
  return changed;
}

bool isProvisioned() {
  return g_cfg.wifiSsid[0] && g_cfg.apiUrl[0] && g_cfg.apiKey[0];
}

} // namespace cfgstore
