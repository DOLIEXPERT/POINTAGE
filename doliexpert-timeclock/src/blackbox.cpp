#include "blackbox.h"
#include <string.h>
#include <stdio.h>
#include <time.h>
#include <Preferences.h>
#include <ArduinoJson.h>

namespace blackbox {

// Namespace NVS distinct de la configuration : un retour usine de la
// configuration ("factory") n'efface pas l'historique, et inversement.
static const char*    NVS_NS  = "doliblackbox";
static const char*    NVS_KEY = "bb";
static const uint32_t MAGIC   = 0xB1AC0B23;   // change si la structure change

static Data        g_data;
static Data        g_saved;     // copie de ce qui est en NVS : evite les ecritures inutiles
static Preferences g_prefs;
static bool        g_ok = false;

static void writeNvs() {
  if (!g_ok) return;
  // Copie de reference mise a jour seulement si l'ecriture a reussi :
  // sinon elle sera retentee au prochain save().
  if (g_prefs.putBytes(NVS_KEY, &g_data, sizeof(g_data)) == sizeof(g_data)) g_saved = g_data;
}

void begin(uint8_t resetReason) {
  memset(&g_data, 0, sizeof(g_data));
  g_ok = g_prefs.begin(NVS_NS, false);
  if (g_ok && g_prefs.getBytesLength(NVS_KEY) == sizeof(Data)) {
    g_prefs.getBytes(NVS_KEY, &g_data, sizeof(g_data));
    if (g_data.magic != MAGIC) memset(&g_data, 0, sizeof(g_data));
  }
  g_data.magic = MAGIC;
  g_data.boots++;

  // La session qui vient de se terminer devient "prev"
  g_data.prev = g_data.cur;

  // Historique des redemarrages (anneau, le plus recent a la fin)
  ResetEntry e;
  memset(&e, 0, sizeof(e));
  e.reason   = resetReason;
  e.approxAt = g_data.prev.savedAt;
  if (g_data.ringCount < RING) {
    g_data.ring[g_data.ringCount++] = e;
  } else {
    memmove(&g_data.ring[0], &g_data.ring[1], sizeof(ResetEntry) * (RING - 1));
    g_data.ring[RING - 1] = e;
  }

  memset(&g_data.cur, 0, sizeof(g_data.cur));
  g_data.cur.resetReason = resetReason;
  writeNvs();                    // une ecriture par demarrage
}

Session&    cur()  { return g_data.cur; }
const Data& data() { return g_data; }

void save(uint32_t nowEpoch, uint32_t uptimeS) {
  // Seuls les evenements comptent : on ne reecrit pas la flash juste parce
  // que l'heure ou l'uptime ont avance.
  Session probe = g_data.cur;
  probe.savedAt = g_saved.cur.savedAt;
  probe.uptimeS = g_saved.cur.uptimeS;
  if (memcmp(&probe, &g_saved.cur, sizeof(Session)) == 0 &&
      memcmp(&g_data.prev, &g_saved.prev, sizeof(Session)) == 0) return;
  if (nowEpoch) g_data.cur.savedAt = nowEpoch;
  g_data.cur.uptimeS = uptimeS;
  writeNvs();
}

void clear() {
  uint8_t reason = g_data.cur.resetReason;
  memset(&g_data, 0, sizeof(g_data));
  g_data.magic = MAGIC;
  g_data.boots = 1;
  g_data.cur.resetReason = reason;
  writeNvs();
}

const char* reasonName(uint8_t r) {
  // Valeurs de esp_reset_reason_t (ESP-IDF 4.4, coeur Arduino 2.0.x)
  switch (r) {
    case 1:  return "POWERON";    // mise sous tension / debranche-rebranche
    case 2:  return "EXT";
    case 3:  return "SOFTWARE";   // reboot planifie ou commande
    case 4:  return "PANIC";      // plantage du firmware
    case 5:  return "INT_WDT";
    case 6:  return "TASK_WDT";   // loop() bloquee : chien de garde
    case 7:  return "WDT";
    case 8:  return "DEEPSLEEP";
    case 9:  return "BROWNOUT";   // alimentation trop faible
    case 10: return "SDIO";
    default: return "UNKNOWN";
  }
}

const char* faultName(uint8_t k) {
  switch (k) {
    case FAULT_NONE:    return "-";
    case FAULT_SPI:     return "SPI";
    case FAULT_ANTENNA: return "ANTENNE";
    case FAULT_REGS:    return "REGISTRES";
    case FAULT_CRC:     return "CRC";
    default:            return "?";
  }
}

// "19/10 07:52:10", ou "-" si la date est inconnue
// Retourne char* (non const) : ArduinoJson copie toujours la chaine, quelle que
// soit sa version (en 7.0-7.2, un const char* etait stocke par pointeur).
static char* fmt(uint32_t epoch, char* buf, size_t n) {
  if (!epoch) { snprintf(buf, n, "-"); return buf; }
  time_t t = (time_t)epoch;
  struct tm tm;
  localtime_r(&t, &tm);
  strftime(buf, n, "%d/%m %H:%M:%S", &tm);
  return buf;
}

static void sessionToJson(JsonObject o, const Session& s, uint32_t savedAt, uint32_t uptimeS) {
  char b[24];
  o["reason"]        = reasonName(s.resetReason);
  o["saved"]         = fmt(savedAt, b, sizeof(b));
  o["up_s"]          = uptimeS;
  o["badge"]         = fmt(s.lastBadge, b, sizeof(b));
  o["presence"]      = fmt(s.lastPresence, b, sizeof(b));
  o["server_ok"]     = fmt(s.lastServerOk, b, sizeof(b));
  o["net_fail"]      = fmt(s.lastNetFail, b, sizeof(b));
  o["reader_fault"]  = fmt(s.lastReaderFault, b, sizeof(b));
  o["fault_kind"]    = faultName(s.lastFaultKind);
  o["badges"]        = s.badges;
  o["net_fails"]     = s.netFails;
  o["wifi_recon"]    = s.wifiRecon;
  o["reader_faults"] = s.readerFaults;
  o["reader_prev"]   = s.readerPrev;
}

size_t toJsonFragment(char* out, size_t outSize, uint32_t nowEpoch, uint32_t uptimeS) {
  if (!out || outSize < 3) return 0;
  JsonDocument doc;
  doc["boots"] = g_data.boots;
  sessionToJson(doc["cur"].to<JsonObject>(),  g_data.cur,  nowEpoch, uptimeS);
  sessionToJson(doc["prev"].to<JsonObject>(), g_data.prev, g_data.prev.savedAt, g_data.prev.uptimeS);
  JsonArray r = doc["resets"].to<JsonArray>();
  char line[40], b[24];
  for (int i = 0; i < g_data.ringCount; i++) {
    snprintf(line, sizeof(line), "%s %s", reasonName(g_data.ring[i].reason),
             fmt(g_data.ring[i].approxAt, b, sizeof(b)));
    r.add(line);   // copie : ArduinoJson duplique les char* non constants
  }

  static char tmp[1800];
  size_t n = serializeJson(doc, tmp, sizeof(tmp));
  if (n < 2 || n >= sizeof(tmp)) return 0;
  size_t inner = n - 2;                      // retire { et }
  if (inner + 1 > outSize) return 0;
  memcpy(out, tmp + 1, inner);
  out[inner] = '\0';
  return inner;
}

} // namespace blackbox
