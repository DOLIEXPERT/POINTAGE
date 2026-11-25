//
// DoliPointage — firmware 3.0 pour le matériel V2
//   ESP32-S3 N16R8 · écran 3,5" ILI9488 (paysage) · lecteur PN532 en SPI
//   PIR AM312 · buzzer actif · WiFi · API Dolibarr (module dolipointage)
//
// Portage du firmware 2.2 de production : même API Dolibarr, même protocole
// de configuration par USB, même logique de robustesse 24/7 (surveillance
// WiFi et lecteur, redémarrage nocturne, chien de garde). Seuls changent le
// lecteur (PN532 au lieu du RC522) et l'affichage (écran couleur).
//
#include <Arduino.h>
#include <SPI.h>
#include <Adafruit_PN532.h>
#include <WiFi.h>
#include <WiFiManager.h>
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <time.h>
#include <esp_task_wdt.h>
#include <esp_system.h>
#if __has_include(<esp_arduino_version.h>)
  #include <esp_arduino_version.h>
#endif

#include "board.h"
#include "config.h"
#include "serialcfg.h"
#include "ui.h"

// Pile de la tâche loop() : 32 Ko au lieu des 8 Ko par défaut.
// LovyanGFX dessine chaque caractère lissé dans un tampon réservé SUR LA PILE
// (alloca de largeur x hauteur) : le « 0 » de la grande horloge fait
// 85 x 100 = 8 500 octets, plus que la pile entière -> plantage en boucle dès
// l'affichage de l'heure (13/10/2026). La connexion HTTPS a aussi besoin de
// place : 32 Ko laisse une marge confortable (la RAM interne le permet).
SET_LOOP_TASK_STACK_SIZE(32 * 1024);

// ===== Constantes non configurables (comportement interne) =====
constexpr unsigned long WIFI_CONNECT_TIMEOUT_MS = 15000;
constexpr unsigned long WIFI_RETRY_MS           = 30000;
constexpr unsigned long BEEP_ON_MS              = 80;
constexpr unsigned long BEEP_OFF_MS             = 80;

// ===== Lecteur PN532 =====
// Le PN532 ne « met pas en sommeil » un badge comme le RC522 (HaltA) : tant
// que le badge reste posé, chaque interrogation le relit. On considère donc
// qu'il s'agit de la MÊME présentation tant qu'il a été vu il y a moins de
// NFC_HOLD_GAP_MS. Un badge laissé sur le lecteur ne pointe qu'une fois.
constexpr unsigned long NFC_POLL_MS         = 150;   // période d'interrogation
constexpr uint16_t      NFC_READ_TIMEOUT_MS = 100;   // attente max d'une réponse (0 = infinie : interdit)
constexpr unsigned long NFC_HOLD_GAP_MS     = 1000;  // absence minimale pour une nouvelle présentation
constexpr uint8_t       NFC_RETRIES         = 0x10;  // essais d'activation par interrogation
constexpr unsigned long NFC_CHECK_MS        = 30000; // vérification de santé au repos
constexpr unsigned long NFC_RETRY_MS        = 5000;  // nouvel essai quand le lecteur est en panne

// ===== V2.2 : robustesse en exploitation 24/7 =====
constexpr unsigned long WIFI_HEALTH_MS   = 5000;   // période de vérification du lien
constexpr int           NET_FAIL_MAX     = 3;      // échecs HTTP consécutifs avant reconnexion forcée
constexpr int           REBOOT_HOUR      = 3;      // redémarrage préventif, heure locale
constexpr unsigned long REBOOT_MIN_UPTIME_MS = 3600000UL;            // pas avant 1 h de fonctionnement
constexpr unsigned long REBOOT_NO_TIME_MS    = 7UL * 24 * 3600000UL; // sans heure NTP : au bout de 7 jours
constexpr uint32_t      WDT_TIMEOUT_S    = 60;     // chien de garde matériel

#define CFG cfgstore::get()

// WiFiManager : point d'accès ouvert si la pointeuse n'a pas de réseau
#define WM_AP_NAME           "DoliPointage-Setup"
#define WM_PORTAL_TIMEOUT_S  180   // 3 min de portail max avant abandon
#define WM_CONNECT_TIMEOUT_S 15    // 15 s pour se reconnecter aux identifiants sauvés
#define WM_RESET_WINDOW_MS   3000  // badge ADMINISTRATEUR posé au démarrage = effacer le WiFi

// ===== États NFC =====
enum class NfcState : uint8_t { IDLE, CARD_READ, COOLDOWN };
const char* nfcStateName(NfcState s) {
  switch (s) {
    case NfcState::IDLE:      return "IDLE";
    case NfcState::CARD_READ: return "CARD_READ";
    case NfcState::COOLDOWN:  return "COOLDOWN";
  }
  return "?";
}

// ===== États WiFi =====
enum class WifiState : uint8_t { DISCONNECTED, CONNECTING, CONNECTED, FAILED };
const char* wifiStateName(WifiState s) {
  switch (s) {
    case WifiState::DISCONNECTED: return "DISCONNECTED";
    case WifiState::CONNECTING:   return "CONNECTING";
    case WifiState::CONNECTED:    return "CONNECTED";
    case WifiState::FAILED:       return "FAILED";
  }
  return "?";
}

// ===== États buzzer =====
enum class BuzzerState : uint8_t { IDLE, BEEP_ON, BEEP_OFF };

// ===== Résultat d'un pointage (réponse du serveur Dolibarr) =====
struct PunchResult {
  bool   ok       = false;
  String status   = "";
  String user     = "";
  String type     = "";
  String section  = "";
  String heure    = "";
  int    httpCode = 0;
};

// ===== Variables globales =====
SPIClass       spiNfc(HSPI);                    // SPI3 sur l'ESP32-S3
Adafruit_PN532 nfc(pins::NFC_SS, &spiNfc);

NfcState      nfcState = NfcState::IDLE;
unsigned long nfcStateEnteredAt = 0;
unsigned long lastNfcPoll = 0;
String        pendingUid  = "";   // badge lu, en attente de traitement
String        heldUid     = "";   // badge actuellement posé (voir NFC_HOLD_GAP_MS)
unsigned long heldSeenAt  = 0;
String        lastUid     = "";   // dernier badge POINTÉ (anti-rebond)
unsigned long lastUidTime = 0;
bool          nfcOk       = false;
uint32_t      nfcFirmware = 0;

// Alimentation du lecteur (voir pins::NFC_VSENSE)
enum class NfcPower : uint8_t { PWR_UNKNOWN, PWR_OK, PWR_WEAK, PWR_OFF };   // pas LOW : macro Arduino
uint16_t      nfcVccMv    = 0;                   // dernière mesure, mV
NfcPower      nfcPower    = NfcPower::PWR_UNKNOWN;   // UNKNOWN = pont non monté
int           nfcFaultKind = -1;                 // écran de panne affiché (-1 : aucun)

WifiState     wifiState = WifiState::DISCONNECTED;
unsigned long wifiStateEnteredAt = 0;

bool ntpConfigured = false;
bool timeSynced    = false;

unsigned long lastPresenceTime = 0;

BuzzerState   buzzerState = BuzzerState::IDLE;
unsigned long buzzerTimer = 0;
int           beepsRemaining = 0;

// Compteurs de robustesse, exposés par la commande "status"
int           netFailStreak  = 0;   // échecs HTTP consécutifs (réseau, pas les refus du serveur)
uint32_t      wifiReconnects = 0;   // reconnexions forcées par la surveillance
uint32_t      nfcResets      = 0;   // réinitialisations du lecteur
unsigned long lastWifiHealth = 0;
unsigned long lastNfcCheck   = 0;

static WiFiManager wm;
static bool portalActive = false;

// ===== Gestion du temps (NTP) =====
void startNtpSync() {
  configTzTime(CFG.timezone, CFG.ntp1, CFG.ntp2);
  ntpConfigured = true;
  Serial.println("NTP : synchronisation demandee...");
}

String getTimeStr() {
  if (!timeSynced) return "--:--:--";
  struct tm t;
  if (!getLocalTime(&t, 0)) return "--:--:--";
  char buf[9];
  snprintf(buf, sizeof(buf), "%02d:%02d:%02d", t.tm_hour, t.tm_min, t.tm_sec);
  return String(buf);
}

String getDateTimeStr() {
  if (!timeSynced) return "--/--/----  --:--:--";
  struct tm t;
  if (!getLocalTime(&t, 0)) return "--/--/----  --:--:--";
  char buf[64];   // 20 caracteres utiles ; marge exigee par -Wformat-truncation
  snprintf(buf, sizeof(buf), "%02d/%02d/%04d  %02d:%02d:%02d",
           t.tm_mday, t.tm_mon + 1, t.tm_year + 1900,
           t.tm_hour, t.tm_min, t.tm_sec);
  return String(buf);
}

void handleNtp() {
  if (!ntpConfigured || timeSynced) return;
  if (time(nullptr) > 1700000000) {
    timeSynced = true;
    ui::setTimeValid(true);
    Serial.printf("NTP : heure synchronisee -> %s\n", getDateTimeStr().c_str());
  }
}

// ===== Présence / rétroéclairage =====
// PIR sur une entrée SANS pull-down : la sortie du module HW-740 passe par une
// résistance série, et le pull-down interne (~45 kOhm) ramenait le niveau haut
// sur le seuil de lecture de l'ESP32 (centaines de basculements par seconde).
void wakeScreen() {
  lastPresenceTime = millis();
  if (!ui::backlightOn()) {
    ui::setBacklight(true);
    Serial.printf("[%s] ECR  Retroeclairage allume\n", getTimeStr().c_str());
  }
}

void handlePresence() {
  if (digitalRead(pins::PIR) == HIGH) wakeScreen();
  if (ui::backlightOn() && (millis() - lastPresenceTime > CFG.backlightSec * 1000UL)) {
    ui::setBacklight(false);
    Serial.printf("[%s] ECR  Retroeclairage eteint (inactivite)\n", getTimeStr().c_str());
  }
}

// ===== Buzzer =====
void playBeeps(int count) {
  if (!CFG.beepEnabled) return;   // mode silencieux
  beepsRemaining = count;
}

void handleBuzzer() {
  unsigned long now = millis();
  switch (buzzerState) {
    case BuzzerState::IDLE:
      if (beepsRemaining > 0) {
        digitalWrite(pins::BUZZER, HIGH);
        buzzerState = BuzzerState::BEEP_ON;
        buzzerTimer = now;
      }
      break;
    case BuzzerState::BEEP_ON:
      if (now - buzzerTimer >= BEEP_ON_MS) {
        digitalWrite(pins::BUZZER, LOW);
        beepsRemaining--;
        buzzerState = BuzzerState::BEEP_OFF;
        buzzerTimer = now;
      }
      break;
    case BuzzerState::BEEP_OFF:
      if (now - buzzerTimer >= BEEP_OFF_MS) buzzerState = BuzzerState::IDLE;
      break;
  }
}

// ===== Utilitaires =====
// Cause du dernier redémarrage, en clair (diagnostic à distance via "status")
const char* resetReasonName() {
  switch (esp_reset_reason()) {
    case ESP_RST_POWERON:   return "POWERON";     // mise sous tension
    case ESP_RST_SW:        return "SOFTWARE";    // ESP.restart() : reboot planifié ou commande
    case ESP_RST_PANIC:     return "PANIC";       // plantage du firmware
    case ESP_RST_INT_WDT:   return "INT_WDT";
    case ESP_RST_TASK_WDT:  return "TASK_WDT";    // loop() bloquée : chien de garde
    case ESP_RST_WDT:       return "WDT";
    case ESP_RST_BROWNOUT:  return "BROWNOUT";    // alimentation trop faible
    case ESP_RST_DEEPSLEEP: return "DEEPSLEEP";
    case ESP_RST_EXT:       return "EXT";
    default:                return "UNKNOWN";
  }
}

ui::Net netFromState() {
  if (portalActive) return ui::Net::PORTAL;
  switch (wifiState) {
    case WifiState::CONNECTED:    return ui::Net::ONLINE;
    case WifiState::FAILED:       return ui::Net::OFFLINE;
    case WifiState::CONNECTING:
    case WifiState::DISCONNECTED: return ui::Net::CONNECTING;
  }
  return ui::Net::OFFLINE;
}

// ===== Lecteur PN532 =====
// (Ré)initialise le lecteur. Retourne false s'il ne répond pas.
bool nfcInit() {
  nfc.begin();
  uint32_t v = nfc.getFirmwareVersion();
  if (!v) return false;
  nfcFirmware = v;
  nfc.SAMConfig();
  nfc.setPassiveActivationRetries(NFC_RETRIES);   // sans badge, la lecture rend vite la main
  return true;
}

// ===== Alimentation du lecteur =====
// Moyenne de 16 lectures calibrées (analogReadMilliVolts), ramenée à la
// tension réelle du VCC du PN532.
uint16_t readNfcVcc() {
  if (pins::NFC_VSENSE < 0) return 0;
  uint32_t sum = 0;
  for (int i = 0; i < 16; i++) sum += analogReadMilliVolts(pins::NFC_VSENSE);
  return (uint16_t)((sum / 16) * NFC_VSENSE_RATIO);
}

NfcPower classifyVcc(uint16_t mv) {
  if (pins::NFC_VSENSE < 0) return NfcPower::PWR_UNKNOWN;
  if (mv < NFC_VCC_OFF_MV)  return NfcPower::PWR_OFF;
  if (mv < NFC_VCC_LOW_MV)  return NfcPower::PWR_WEAK;
  return NfcPower::PWR_OK;
}

// "3,28 V" : virgule française, pour l'écran
void fmtVolts(char* out, size_t n, uint16_t mv) {
  snprintf(out, n, "%u,%02u V", (unsigned)(mv / 1000), (unsigned)((mv % 1000) / 10));
}

// Mesure, classe et journalise la tension (une ligne à chaque changement d'état)
void updateNfcPower() {
  if (pins::NFC_VSENSE < 0) return;
  nfcVccMv = readNfcVcc();
  NfcPower p = classifyVcc(nfcVccMv);
  if (p == nfcPower) return;
  nfcPower = p;
  const char* lib = (p == NfcPower::PWR_OK) ? "OK" : (p == NfcPower::PWR_WEAK) ? "FAIBLE" : "ABSENTE";
  Serial.printf("[%s] NFC  Alimentation lecteur %s : %u mV\n",
                getTimeStr().c_str(), lib, (unsigned)nfcVccMv);
}

// Écran de panne du lecteur, avec la cause probable :
//   - tension absente ou trop basse  -> fil VCC, borne 3V3, mauvais contact
//   - tension correcte (ou non mesurée) -> micro-interrupteurs, puis câblage SPI
// Le PN532 ne relit ses interrupteurs qu'à la mise sous tension : d'où la
// consigne de couper le courant après les avoir corrigés (piège du 17/10/2026).
void showNfcFault() {
  char volts[16];
  fmtVolts(volts, sizeof(volts), nfcVccMv);
  char l1[64], foot[72];
  if (nfcPower == NfcPower::PWR_OFF) {
    nfcFaultKind = 0;
    snprintf(l1, sizeof(l1), "Tension lecteur : %s (3,3 V attendus)", volts);
    ui::showMessage(ui::Tone::ERR, ui::Icon::ALERT, "Lecteur non alimenté", l1,
                    "Vérifier le fil VCC et la borne 3V3",
                    "Puis couper l’alimentation 10 s");
    return;
  }
  nfcFaultKind = 1;
  if (nfcPower == NfcPower::PWR_UNKNOWN)
    snprintf(foot, sizeof(foot), "Sinon : câblage SPI (GPIO 4, 5, 6, 7)");
  else
    snprintf(foot, sizeof(foot), "Alimentation lecteur %s · sinon câblage SPI", volts);
  ui::showMessage(ui::Tone::ERR, ui::Icon::NFC, "Lecteur de badges muet",
                  "Interrupteurs : 1 sur OFF, 2 sur ON",
                  "puis couper l’alimentation 10 s", foot);
}

// Écran de repos : l'accueil si le lecteur fonctionne, sinon l'écran de panne.
// Une pointeuse qui ne lit pas ne doit pas afficher « Présentez votre badge ».
void showHome() {
  if (nfcOk) { nfcFaultKind = -1; ui::showIdle(); }
  else       showNfcFault();
}

// Interroge le lecteur une fois. true + UID (hexadécimal majuscules, sans
// séparateur : même format que la V1 et que la table des badges Dolibarr).
bool nfcPoll(String& uidOut) {
  uint8_t uid[10] = {0};
  uint8_t len = 0;
  if (!nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uid, &len, NFC_READ_TIMEOUT_MS)) return false;
  if (len == 0 || len > sizeof(uid)) return false;
  char hex[2 * sizeof(uid) + 1];
  for (uint8_t i = 0; i < len; i++) snprintf(hex + 2 * i, 3, "%02X", uid[i]);
  uidOut = String(hex);
  return true;
}

// Au repos, toutes les 30 s : on mesure l'alimentation du lecteur et il doit
// répondre à GetFirmwareVersion. Sinon on le réinitialise (même logique que la
// surveillance du RC522 en 2.2). En panne, on réessaie toutes les 5 s et
// l'écran de panne reste affiché jusqu'au retour du lecteur.
void handleNfcHealth() {
  if (nfcState != NfcState::IDLE) return;
  unsigned long now = millis();
  if (now - lastNfcCheck < (nfcOk ? NFC_CHECK_MS : NFC_RETRY_MS)) return;
  lastNfcCheck = now;

  updateNfcPower();
  bool wasOk = nfcOk;
  if (wasOk && nfc.getFirmwareVersion() != 0) return;   // cas normal

  if (wasOk) {
    nfcResets++;
    Serial.printf("[%s] NFC  Lecteur muet -> reinitialisation #%u\n",
                  getTimeStr().c_str(), (unsigned)nfcResets);
  }
  nfcOk = nfcInit();

  if (wasOk) {
    Serial.printf("[%s] NFC  Apres reinitialisation : %s\n",
                  getTimeStr().c_str(), nfcOk ? "OK" : "TOUJOURS EN ERREUR");
    if (!nfcOk) { wakeScreen(); showNfcFault(); playBeeps(4); }
  } else if (nfcOk) {
    Serial.printf("[%s] NFC  Lecteur de nouveau operationnel\n", getTimeStr().c_str());
    showHome();
  } else {
    // Toujours en panne : on ne redessine que si la cause affichée change
    int kind = (nfcPower == NfcPower::PWR_OFF) ? 0 : 1;
    if (kind != nfcFaultKind) showNfcFault();
  }
}

// ===== Transitions =====
void enterNfcState(NfcState s) {
  Serial.printf("[%s] NFC  %s -> %s\n", getTimeStr().c_str(),
                nfcStateName(nfcState), nfcStateName(s));
  nfcState = s;
  nfcStateEnteredAt = millis();
}

void enterWifiState(WifiState s) {
  Serial.printf("[%s] WIFI %s -> %s\n", getTimeStr().c_str(),
                wifiStateName(wifiState), wifiStateName(s));
  wifiState = s;
  wifiStateEnteredAt = millis();
  ui::setNet(netFromState());
}

// Reconnexion complète : on coupe franchement la radio avant de relancer,
// c'est ce qui sort la puce d'une association fantôme.
void forceWifiReconnect(const char* why) {
  Serial.printf("[%s] WIFI Reconnexion forcee : %s\n", getTimeStr().c_str(), why);
  wifiReconnects++;
  netFailStreak = 0;
  WiFi.disconnect(true);      // true : coupe aussi la radio
  delay(100);
  enterWifiState(WifiState::DISCONNECTED);
}

// ===== Gestion WiFi (reconnexions en cours d'exécution) =====
void handleWifi() {
  unsigned long now = millis();
  switch (wifiState) {
    case WifiState::DISCONNECTED:
      Serial.printf("[%s] WIFI Tentative de reconnexion (identifiants sauves)...\n",
                    getTimeStr().c_str());
      WiFi.mode(WIFI_STA);
      WiFi.setSleep(false);   // pas d'économie d'énergie radio : pointeuse sur secteur
      if (CFG.wifiSsid[0]) WiFi.begin(CFG.wifiSsid, CFG.wifiPass);  // configuration USB
      else                 WiFi.begin();                            // identifiants WiFiManager
      enterWifiState(WifiState::CONNECTING);
      break;
    case WifiState::CONNECTING:
      if (WiFi.status() == WL_CONNECTED && (uint32_t)WiFi.localIP() != 0) {
        Serial.printf("[%s] WIFI Connecte. IP: %s | RSSI: %d dBm\n", getTimeStr().c_str(),
                      WiFi.localIP().toString().c_str(), WiFi.RSSI());
        netFailStreak = 0;
        enterWifiState(WifiState::CONNECTED);
        if (!ntpConfigured) startNtpSync();
      } else if (now - wifiStateEnteredAt > WIFI_CONNECT_TIMEOUT_MS) {
        Serial.printf("[%s] WIFI Timeout.\n", getTimeStr().c_str());
        WiFi.disconnect();
        enterWifiState(WifiState::FAILED);
      }
      break;
    case WifiState::CONNECTED:
      if (WiFi.status() != WL_CONNECTED) {
        Serial.printf("[%s] WIFI Perte de connexion.\n", getTimeStr().c_str());
        enterWifiState(WifiState::DISCONNECTED);
        break;
      }
      if (now - lastWifiHealth >= WIFI_HEALTH_MS) {
        lastWifiHealth = now;
        if ((uint32_t)WiFi.localIP() == 0)       forceWifiReconnect("associe mais sans adresse IP");
        else if (netFailStreak >= NET_FAIL_MAX)  forceWifiReconnect("serveur injoignable a repetition");
      }
      break;
    case WifiState::FAILED:
      if (now - wifiStateEnteredAt > WIFI_RETRY_MS) enterWifiState(WifiState::DISCONNECTED);
      break;
  }
}

// ===== Redémarrage préventif =====
// À REBOOT_HOUR heure locale, au repos, après au moins 1 h de fonctionnement.
// Sans heure NTP (pas de réseau depuis le démarrage), au bout de 7 jours.
void handleScheduledReboot() {
  if (nfcState != NfcState::IDLE) return;
  unsigned long up = millis();
  if (up < REBOOT_MIN_UPTIME_MS) return;

  bool doReboot = false;
  if (timeSynced) {
    struct tm t;
    if (getLocalTime(&t, 0) && t.tm_hour == REBOOT_HOUR) doReboot = true;
  } else if (up > REBOOT_NO_TIME_MS) {
    doReboot = true;
  }
  if (!doReboot) return;

  Serial.printf("[%s] SYS  Redemarrage preventif planifie (uptime %lu s)\n",
                getTimeStr().c_str(), up / 1000);
  ui::showMessage(ui::Tone::WARN, ui::Icon::REBOOT, "Maintenance", "Redémarrage programmé…");
  Serial.flush();
  delay(500);
  ESP.restart();
}

// ===== Chien de garde matériel =====
// Armé en fin de setup() seulement : les attentes du démarrage (portail,
// détection du badge de reset) dépassent le délai.
void watchdogStart() {
#if defined(ESP_ARDUINO_VERSION_MAJOR) && ESP_ARDUINO_VERSION_MAJOR >= 3
  esp_task_wdt_config_t cfg = {};
  cfg.timeout_ms     = WDT_TIMEOUT_S * 1000;
  cfg.idle_core_mask = 0;
  cfg.trigger_panic  = true;
  esp_task_wdt_deinit();
  esp_task_wdt_init(&cfg);
#else
  esp_task_wdt_init(WDT_TIMEOUT_S, true);
#endif
  esp_task_wdt_add(NULL);   // surveille la tâche Arduino (loop)
  Serial.printf("SYS  Chien de garde arme (%u s)\n", (unsigned)WDT_TIMEOUT_S);
}

// ===== Chronométrage d'un pointage (diagnostic 28/10/2026) =====
// Repères en millisecondes, imprimés sur une ligne « CHRONO » à chaque badge.
unsigned long chronoBadgeAt = 0;   // badge détecté (fin de nfcPoll)
unsigned long chronoPollMs  = 0;   // durée de l'interrogation PN532 qui l'a détecté

// Hôte et port extraits de l'URL de l'API (pour ouvrir la connexion à part)
static String urlHost(const char* url, uint16_t& port, bool& https) {
  String u(url);
  https = !u.startsWith("http://");
  port  = https ? 443 : 80;
  int s = u.indexOf("://");
  if (s >= 0) u = u.substring(s + 3);
  int slash = u.indexOf('/');
  if (slash >= 0) u = u.substring(0, slash);
  int colon = u.indexOf(':');
  if (colon >= 0) { port = (uint16_t)u.substring(colon + 1).toInt(); u = u.substring(0, colon); }
  return u;
}

// ===== Communication HTTP =====
PunchResult sendPunch(const String& uid) {
  PunchResult r;

  if (wifiState != WifiState::CONNECTED) {
    r.status = "OFFLINE";
    Serial.printf("[%s] HTTP Pas de WiFi, envoi impossible\n", getTimeStr().c_str());
    return r;
  }

  WiFiClientSecure client;
  client.setInsecure();                 // TODO prod : valider le certificat du serveur

  // Chrono : DNS et connexion TLS ouverts à part, pour les mesurer.
  // HTTPClient réutilise ensuite la connexion déjà ouverte.
  unsigned long c0 = millis();
  uint16_t port; bool https;
  String host = urlHost(CFG.apiUrl, port, https);
  IPAddress ip;
  bool dnsOk = WiFi.hostByName(host.c_str(), ip);
  unsigned long c1 = millis();
  bool tlsOk = dnsOk && https && client.connect(host.c_str(), port);
  unsigned long c2 = millis();

  HTTPClient http;
  http.setConnectTimeout(8000);
  http.setTimeout(8000);
  http.begin(client, CFG.apiUrl);
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  String body = "key=" + String(CFG.apiKey) + "&uid=" + uid;
  int code = http.POST(body);
  unsigned long c3 = millis();
  r.httpCode = code;
  Serial.printf("CHRONO dns %lu ms (%s) | connexion TLS %lu ms (%s) | requete -> reponse %lu ms\n",
                c1 - c0, dnsOk ? "ok" : "ECHEC", c2 - c1, tlsOk ? "ok" : "non",
                c3 - c2);

  if (code > 0) {
    netFailStreak = 0;                  // le serveur a répondu : le réseau fonctionne
    String resp = http.getString();
    Serial.printf("[%s] HTTP %d : %s\n", getTimeStr().c_str(), code, resp.c_str());

    JsonDocument doc;
    DeserializationError err = deserializeJson(doc, resp);
    if (!err) {
      r.ok      = doc["ok"] | false;
      r.status  = String((const char*)(doc["status"]  | ""));
      r.user    = String((const char*)(doc["user"]    | ""));
      r.type    = String((const char*)(doc["type"]    | ""));
      r.section = String((const char*)(doc["section"] | ""));
      r.heure   = String((const char*)(doc["heure"]   | ""));
    } else {
      r.status = "PARSEERR";
      Serial.printf("[%s] HTTP Erreur JSON: %s\n", getTimeStr().c_str(), err.c_str());
    }
  } else {
    netFailStreak++;                    // réseau / DNS / TLS : compte pour la surveillance WiFi
    r.status = "NETERR";
    Serial.printf("[%s] HTTP Echec: %s (echec consecutif n.%d)\n", getTimeStr().c_str(),
                  http.errorToString(code).c_str(), netFailStreak);
  }

  http.end();
  return r;
}

// Affiche la réponse du serveur. Le nom du salarié arrive en UTF-8 depuis
// Dolibarr : l'écran l'affiche tel quel, accents compris.
// Cause probable d'un code HTTP renvoyé par l'API (même table que la V1).
const char* httpHint(int code) {
  if (code == 200)               return "non JSON";           // texte avant le JSON (warning PHP)
  if (code == 401)               return "accès protégé";      // dossier protégé Apache / ISPConfig
  if (code == 403)               return "clé refusée";
  if (code == 404)               return "URL fausse";
  if (code >= 300 && code < 400) return "redirection";
  if (code >= 500)               return "panne serveur";
  return "";
}

void showPunchResult(const PunchResult& r, const String& uid) {
  using ui::Icon;
  using ui::Tone;
  if (r.status == "POINTED") {
    String action = (r.type == "IN") ? "Entrée" : "Sortie";
    if      (r.section == "MATIN") action += " · matin";
    else if (r.section == "APREM") action += " · après-midi";
    ui::showResult(Tone::OK, Icon::CHECK, r.user.c_str(), action.c_str(), r.heure.c_str(), CFG.msgThanks);
  } else if (r.status == "DONE") {
    ui::showResult(Tone::WARN, Icon::CLOCK, r.user.c_str(), "Journée complète", "", "");
  } else if (r.status == "UNKNOWN_BADGE") {
    String l2 = "Badge " + uid;
    ui::showResult(Tone::ERR, Icon::CROSS, "Badge inconnu", "Voir l’administrateur", "", l2.c_str());
  } else if (r.status == "REVOKED") {
    ui::showResult(Tone::ERR, Icon::CROSS, "Badge désactivé", "Voir l’administrateur", "", "");
  } else if (r.status == "INACTIVE") {
    ui::showResult(Tone::ERR, Icon::CROSS, "Compte inactif", "Voir l’administrateur", "", "");
  } else if (r.status == "OFFLINE" || r.status == "NETERR") {
    // Message distinct : l'admin sait si c'est le WiFi (OFFLINE) ou le
    // serveur qui ne répond pas alors que le WiFi est présent (NETERR).
    ui::showResult(Tone::WARN, Icon::WIFI_OFF, "Hors ligne",
                   r.status == "OFFLINE" ? "WiFi absent" : "Serveur injoignable", "",
                   "Réessayez dans un instant");
  } else {
    // 3.3 : même lecture que la V1 2.4 — libellé lisible et cause probable
    // du code HTTP, au lieu d'un "PARSEERR" brut.
    String l1 = (r.status == "PARSEERR") ? String("Réponse illisible") : r.status;
    String l2;
    if (r.httpCode > 0) {
      l2 = String("HTTP ") + String(r.httpCode);
      const char* h = httpHint(r.httpCode);
      if (*h) l2 += String(" · ") + h;
    }
    ui::showResult(Tone::ERR, Icon::ALERT, "Erreur serveur", l1.c_str(), "", l2.c_str());
  }
}

// ===== Configuration par USB : commandes matérielles =====
// Le protocole (serialcfg.cpp) ne connaît pas le matériel. Il appelle ces
// quatre fonctions, qui produisent un fragment JSON "clé":valeur,...

// Sérialise un document en fragment, sans les accolades englobantes.
static size_t jsonToFragment(JsonDocument& doc, char* out, size_t outSize) {
  static char tmp[1500];
  size_t n = serializeJson(doc, tmp, sizeof(tmp));
  if (n < 2 || n >= sizeof(tmp)) return 0;
  size_t inner = n - 2;                      // retire { et }
  if (inner + 1 > outSize) return 0;
  memcpy(out, tmp + 1, inner);
  out[inner] = '\0';
  return inner;
}

// Réseaux WiFi visibles. Bloque 2 à 3 secondes : acceptable en configuration.
static size_t hookWifiScan(char* out, size_t outSize) {
  int n = WiFi.scanNetworks();
  JsonDocument doc;
  JsonArray nets = doc["nets"].to<JsonArray>();
  int limit = (n > 15) ? 15 : (n < 0 ? 0 : n);
  for (int i = 0; i < limit; i++) {
    JsonObject o = nets.add<JsonObject>();
    o["ssid"] = WiFi.SSID(i);
    o["rssi"] = WiFi.RSSI(i);
    o["enc"]  = (WiFi.encryptionType(i) != WIFI_AUTH_OPEN) ? 1 : 0;
  }
  doc["total"] = (n < 0) ? 0 : n;
  WiFi.scanDelete();
  return jsonToFragment(doc, out, outSize);
}

// État courant, pour la console de diagnostic de la page web.
static size_t hookStatus(char* out, size_t outSize) {
  JsonDocument doc;
  doc["fw"]   = FW_VERSION;
  doc["hw"]   = "V2 ESP32-S3";
  doc["wifi"] = wifiStateName(wifiState);
  if (wifiState == WifiState::CONNECTED) {
    doc["ssid"] = WiFi.SSID();
    doc["ip"]   = WiFi.localIP().toString();
    doc["rssi"] = WiFi.RSSI();
  }
  doc["time"]         = getDateTimeStr();
  doc["synced"]       = timeSynced;
  doc["uptime_s"]     = (uint32_t)(millis() / 1000);
  doc["heap"]         = (uint32_t)ESP.getFreeHeap();
  doc["psram_free"]   = (uint32_t)ESP.getFreePsram();
  doc["stack_free"]   = (uint32_t)uxTaskGetStackHighWaterMark(NULL);   // octets jamais utilisés de la pile de loop()
  doc["last_uid"]     = lastUid;
  doc["reset_reason"] = resetReasonName();
  doc["net_fail"]     = netFailStreak;
  doc["wifi_recon"]   = wifiReconnects;
  doc["nfc_ok"]       = nfcOk;
  doc["nfc_resets"]   = nfcResets;
  char fw[12];
  snprintf(fw, sizeof(fw), "%u.%u", (unsigned)((nfcFirmware >> 16) & 0xFF),
           (unsigned)((nfcFirmware >> 8) & 0xFF));
  doc["nfc_fw"] = fw;
  if (pins::NFC_VSENSE >= 0) doc["nfc_vcc_mv"] = readNfcVcc();   // mesure fraîche
  else                       doc["nfc_vcc_mv"] = nullptr;        // pont non monté
  return jsonToFragment(doc, out, outSize);
}

// Teste l'API Dolibarr SANS rien écrire en base : on envoie la vraie clé et
// un UID vide. Le module répond alors 400 / NO_UID, ce qui prouve que l'URL
// et la clé sont bonnes. Chaque code d'erreur désigne une cause précise.
static size_t hookApiTest(char* out, size_t outSize) {
  JsonDocument doc;

  if (wifiState != WifiState::CONNECTED) {
    doc["verdict"] = "no_wifi";
    doc["message"] = "Pas de connexion WiFi";
    return jsonToFragment(doc, out, outSize);
  }
  if (!CFG.apiUrl[0]) {
    doc["verdict"] = "no_url";
    doc["message"] = "Aucune URL d'API renseignee";
    return jsonToFragment(doc, out, outSize);
  }

  WiFiClientSecure client;
  client.setInsecure();
  HTTPClient http;
  http.setConnectTimeout(8000);
  http.setTimeout(8000);

  if (!http.begin(client, CFG.apiUrl)) {
    doc["verdict"] = "bad_url";
    doc["message"] = "URL malformee";
    return jsonToFragment(doc, out, outSize);
  }
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  String body = "key=" + String(CFG.apiKey) + "&uid=";   // UID vide : aucun pointage créé
  int code = http.POST(body);
  doc["http"] = code;

  String resp = (code > 0) ? http.getString() : String("");
  http.end();

  JsonDocument rd;
  bool isJson = (deserializeJson(rd, resp) == DeserializationError::Ok);
  const char* apiStatus = isJson ? (rd["status"] | "") : "";
  if (apiStatus[0]) doc["status"] = apiStatus;

  if (code <= 0) {
    doc["verdict"] = "unreachable";
    doc["message"] = "Serveur injoignable : DNS, TLS ou reseau";
  } else if (code == 404) {
    doc["verdict"] = "bad_url";
    doc["message"] = "404 : ce chemin n'existe pas sur le serveur";
  } else if (code == 403) {
    doc["verdict"] = "bad_key";
    doc["message"] = "403 : cle API refusee par le module";
  } else if (code == 405) {
    doc["verdict"] = "bad_url";
    doc["message"] = "405 : l'URL ne pointe pas sur l'API de pointage";
  } else if (code == 400 && !strcmp(apiStatus, "NO_UID")) {
    doc["verdict"] = "ok";
    doc["message"] = "URL et cle API valides";
  } else if (!isJson) {
    doc["verdict"] = "not_api";
    doc["message"] = "Le serveur ne repond pas du JSON : mauvaise URL";
  } else {
    doc["verdict"] = "unexpected";
    doc["message"] = "Reponse inattendue du module";
  }
  return jsonToFragment(doc, out, outSize);
}

static void hookReboot() { ESP.restart(); }

static const serialcfg::Hooks CFG_HOOKS = { hookWifiScan, hookStatus, hookApiTest, hookReboot };

// ===== Gestion NFC =====
void handleNfcIdle() {
  unsigned long now = millis();
  if (now - lastNfcPoll < NFC_POLL_MS) return;
  lastNfcPoll = now;

  String uid;
  unsigned long tp0 = millis();
  if (!nfcPoll(uid)) return;
  chronoBadgeAt = millis();
  chronoPollMs  = chronoBadgeAt - tp0;
  bool sameHold = (uid == heldUid) && (millis() - heldSeenAt < NFC_HOLD_GAP_MS);
  heldUid    = uid;
  heldSeenAt = millis();
  if (sameHold) return;   // badge resté posé : déjà traité

  pendingUid = uid;
  enterNfcState(NfcState::CARD_READ);
}

void handleNfcCardRead() {
  wakeScreen();
  String uid = pendingUid;
  unsigned long now = millis();

  if (uid == lastUid && (now - lastUidTime) < CFG.debounceMs) {
    Serial.printf("[%s] NFC  IGNORE %s (anti-rebond)\n", getTimeStr().c_str(), uid.c_str());
    ui::showResult(ui::Tone::WARN, ui::Icon::CLOCK, "Badge déjà pointé", CFG.msgWait, "", "");
    playBeeps(2);
  } else {
    Serial.printf("[%s] NFC  >>> POINTAGE | UID: %s (%u octets) | WiFi: %s\n",
                  getDateTimeStr().c_str(), uid.c_str(), (unsigned)(uid.length() / 2),
                  wifiStateName(wifiState));
    lastUid     = uid;
    lastUidTime = now;

    unsigned long k0 = millis();
    ui::showMessage(ui::Tone::INFO, ui::Icon::DOTS, "Vérification…", "", uid.c_str());
    unsigned long k1 = millis();
    PunchResult r = sendPunch(uid);
    unsigned long k2 = millis();
    showPunchResult(r, uid);
    unsigned long k3 = millis();
    playBeeps(r.ok ? 1 : 2);
    Serial.printf("CHRONO lecture PN532 %lu ms | attente avant traitement %lu ms | ecran Verification %lu ms | "
                  "reseau+serveur %lu ms | ecran resultat %lu ms | TOTAL badge -> resultat %lu ms\n",
                  chronoPollMs, k0 - chronoBadgeAt, k1 - k0, k2 - k1, k3 - k2, k3 - chronoBadgeAt);
  }
  enterNfcState(NfcState::COOLDOWN);
}

void handleNfcCooldown() {
  // On continue d'interroger le lecteur pendant l'affichage du résultat :
  // un badge laissé posé reste ainsi reconnu comme « la même présentation »
  // et ne repointe pas au retour à l'accueil.
  unsigned long now = millis();
  if (now - lastNfcPoll >= NFC_POLL_MS) {
    lastNfcPoll = now;
    String uid;
    if (nfcPoll(uid)) { heldUid = uid; heldSeenAt = millis(); }
  }
  if (millis() - nfcStateEnteredAt >= CFG.cooldownMs) {
    enterNfcState(NfcState::IDLE);
    showHome();
  }
}

void handleNfc() {
  switch (nfcState) {
    case NfcState::IDLE:      handleNfcIdle();     break;
    case NfcState::CARD_READ: handleNfcCardRead(); break;
    case NfcState::COOLDOWN:  handleNfcCooldown(); break;
  }
}

// ===== Badge administrateur au démarrage = effacer le WiFi =====
// Un badge déclaré dans admin_uids, posé pendant les 3 premières secondes,
// efface la configuration WiFi ; la pointeuse ouvre alors le portail.
// GARDE-FOU : tout autre badge est ignoré. Sans cela, n'importe qui pouvait
// couper le courant, poser son badge et mettre la pointeuse hors service.
bool detectBadgeForReset() {
  unsigned long t0 = millis();
  int lastPct = -1;
  String refused = "";
  while (millis() - t0 < WM_RESET_WINDOW_MS) {
    String uid;
    if (nfcOk && nfcPoll(uid)) {
      if (cfgstore::isAdminUid(uid.c_str())) return true;
      if (uid != refused) {   // une trace par badge, pas une par interrogation
        refused = uid;
        Serial.printf("WIFI Badge %s non administrateur : effacement du WiFi refuse\n", uid.c_str());
      }
    }
    int pct = (int)((millis() - t0) * 100 / WM_RESET_WINDOW_MS);
    if (pct / 10 != lastPct / 10) { ui::updateProgress(ui::Tone::INFO, pct); lastPct = pct; }
    serialcfg::handle();   // la configuration USB reste disponible
    delay(20);
  }
  ui::updateProgress(ui::Tone::INFO, 100);
  return false;
}

// ===== Configuration WiFi au démarrage =====
void setupWifiPortal() {
  wm.setConfigPortalTimeout(WM_PORTAL_TIMEOUT_S);
  wm.setConnectTimeout(WM_CONNECT_TIMEOUT_S);
  wm.setClass("invert");   // thème sombre du portail

  // Appelé quand le portail démarre (pas d'identifiants valides)
  wm.setAPCallback([](WiFiManager* m) {
    Serial.println("WIFI Mode portail demarre");
    Serial.println("     SSID : " + m->getConfigPortalSSID());
    Serial.println("     IP   : " + WiFi.softAPIP().toString());
    ui::showMessage(ui::Tone::INFO, ui::Icon::WIFI, "Configuration WiFi",
                    "Réseau « " WM_AP_NAME " »", "puis ouvrez 192.168.4.1",
                    "Portail ouvert 3 minutes");
  });

  // 1) Identifiants saisis par USB : on les tente en priorité.
  bool ok = false;
  if (CFG.wifiSsid[0]) {
    Serial.printf("WIFI Tentative avec les identifiants configures (SSID: %s)\n", CFG.wifiSsid);
    ui::showMessage(ui::Tone::INFO, ui::Icon::WIFI, "Connexion WiFi…", CFG.wifiSsid);
    WiFi.mode(WIFI_STA);
    WiFi.setSleep(false);
    WiFi.begin(CFG.wifiSsid, CFG.wifiPass);
    unsigned long t0 = millis();
    while (WiFi.status() != WL_CONNECTED && millis() - t0 < WM_CONNECT_TIMEOUT_S * 1000UL) {
      serialcfg::handle();   // la configuration USB reste disponible pendant l'attente
      delay(20);
    }
    ok = (WiFi.status() == WL_CONNECTED);
    if (!ok) Serial.println("WIFI Echec avec les identifiants configures, passage au portail.");
  } else {
    ui::showMessage(ui::Tone::INFO, ui::Icon::WIFI, "Connexion WiFi…", "Réseau enregistré");
  }

  // 2) Filet de sécurité : portail WiFiManager (smartphone, sans PC ni câble),
  //    en mode NON BLOQUANT, animé par wm.process() dans loop() : la
  //    configuration USB reste disponible pendant toute sa durée.
  if (!ok) {
    wm.setConfigPortalBlocking(false);
    ok = wm.autoConnect(WM_AP_NAME);
    portalActive = !ok;
    if (portalActive) Serial.println("WIFI Portail actif en arriere-plan. Configuration USB disponible.");
  }

  if (ok) {
    Serial.printf("WIFI Connecte. IP: %s | SSID: %s | RSSI: %d dBm\n",
                  WiFi.localIP().toString().c_str(), WiFi.SSID().c_str(), WiFi.RSSI());
    WiFi.setSleep(false);
    enterWifiState(WifiState::CONNECTED);
    startNtpSync();
  } else if (!portalActive) {
    Serial.println("WIFI Aucune connexion etablie.");
    enterWifiState(WifiState::FAILED);
  } else {
    ui::setNet(netFromState());
  }
}

// Fait avancer le portail sans bloquer la boucle principale.
void handlePortal() {
  if (!portalActive) return;
  if (wm.process()) {                         // connexion établie via le portail
    portalActive = false;
    Serial.printf("WIFI Configure par le portail. IP: %s | SSID: %s\n",
                  WiFi.localIP().toString().c_str(), WiFi.SSID().c_str());
    WiFi.setSleep(false);
    enterWifiState(WifiState::CONNECTED);
    if (!ntpConfigured) startNtpSync();
    showHome();
  } else if (!wm.getConfigPortalActive()) {   // portail expiré sans configuration
    portalActive = false;
    Serial.println("WIFI Portail termine sans configuration.");
    enterWifiState(WifiState::FAILED);
    showHome();
  }
}

// ===== Setup / Loop =====
void setup() {
  // 3.2 (28/10/2026) : tampon de réception USB porté de 256 o (défaut HWCDC) à
  // 4 Ko. Une commande « set » de la page fait ~600 o ; si la boucle est
  // occupée (dessin de l'écran, WiFi) quand elle arrive, les octets au-delà de
  // 256 étaient perdus, fin de ligne comprise : pas de réponse (« pas de
  // reponse apres 8 s »), puis la commande suivante collée aux restes
  // (« JSON invalide »). Doit précéder Serial.begin().
  Serial.setRxBufferSize(4096);
  Serial.begin(115200);
  // USB natif : la liaison se recrée à chaque redémarrage. On laisse 1,5 s au
  // moniteur pour se reconnecter (sans PC branché, on n'attend pas plus).
  unsigned long t0 = millis();
  while (!Serial && millis() - t0 < 1500) delay(10);

  pinMode(pins::BUZZER, OUTPUT);
  digitalWrite(pins::BUZZER, LOW);
  pinMode(pins::PIR, INPUT);   // SANS pull-down : voir handlePresence()

  // ── Configuration persistante (NVS) : AVANT tout le reste ──────────
  if (!cfgstore::begin()) Serial.println("CFG  ERREUR : NVS indisponible, valeurs d'usine utilisees");
  serialcfg::begin(CFG_HOOKS);   // configuration par USB, disponible dès le démarrage

  Serial.println();
  Serial.println("=== DoliPointage V2 - firmware " FW_VERSION " ===");
  Serial.println("ESP32-S3 + ecran 3,5\" + PN532 + WiFi + NTP + PIR + buzzer + API Dolibarr");
  Serial.printf("Site: %s | API: %s | provisionnee: %s\n",
                CFG.siteName, CFG.apiUrl[0] ? CFG.apiUrl : "(non definie)",
                cfgstore::isProvisioned() ? "oui" : "non");
  Serial.printf("SYS  Cause du redemarrage : %s | PSRAM : %u Ko\n", resetReasonName(),
                (unsigned)(ESP.getPsramSize() / 1024));

  // Effacement du WiFi par badge : seulement après une mise sous tension ou
  // un appui sur RST, et seulement si des badges administrateur sont déclarés
  // (voir plus bas)
  esp_reset_reason_t rr = esp_reset_reason();
  bool badgeReset = (rr == ESP_RST_POWERON || rr == ESP_RST_EXT) && cfgstore::hasAdminUids();

  // ── Écran ──────────────────────────────────────────────────────────
  ui::begin();
  ui::showMessage(ui::Tone::INFO, ui::Icon::NFC, "DoliPointage", "Démarrage…",
                  badgeReset ? "Badge administrateur : effacer le WiFi" : "",
                  "Firmware " FW_VERSION " · ESP32-S3", badgeReset ? 0 : -1);

  // ── Lecteur PN532 (bus SPI3 dédié) ─────────────────────────────────
  if (pins::NFC_VSENSE >= 0) {
    analogSetPinAttenuation(pins::NFC_VSENSE, ADC_11db);   // pleine échelle ~3,1 V
    updateNfcPower();                                       // journalise la tension
  } else {
    Serial.println("NFC  Mesure d'alimentation du lecteur non montee (NFC_VSENSE = -1)");
  }
  spiNfc.begin(pins::NFC_SCK, pins::NFC_MISO, pins::NFC_MOSI, pins::NFC_SS);
  nfcOk = nfcInit();
  if (nfcOk) Serial.printf("NFC  PN532 v%u.%u OK\n", (unsigned)((nfcFirmware >> 16) & 0xFF),
                           (unsigned)((nfcFirmware >> 8) & 0xFF));
  else if (nfcPower == NfcPower::PWR_OFF)
    Serial.printf("NFC  ERREUR : lecteur NON ALIMENTE (%u mV) - fil VCC / borne 3V3\n",
                  (unsigned)nfcVccMv);
  else
    Serial.println("NFC  ERREUR : le PN532 ne repond pas - interrupteurs 1 OFF / 2 ON "
                   "puis couper l'alimentation ; sinon cablage SPI 4-5-6-7");

  // ── Badge administrateur au démarrage = effacer le WiFi ────────────
  // Uniquement après une mise sous tension ou un appui sur RST : lors du
  // redémarrage préventif de 3 h, un badge oublié sur le lecteur effacerait
  // sinon le WiFi en pleine nuit. Uniquement avec un badge déclaré dans
  // admin_uids : liste vide = fonction désactivée. Comme en 2.2, les
  // identifiants saisis par USB ne sont pas touchés (ils restent prioritaires).
  lastPresenceTime = millis();
  if (!cfgstore::hasAdminUids())
    Serial.println("WIFI Aucun badge administrateur declare : effacement du WiFi par badge desactive");
  if (badgeReset && detectBadgeForReset()) {
    Serial.println("WIFI Badge detecte au demarrage, effacement de la configuration WiFi");
    ui::showMessage(ui::Tone::WARN, ui::Icon::WIFI_OFF, "WiFi effacé",
                    "Configuration réinitialisée", "Ouverture du portail…");
    wm.resetSettings();
    delay(2000);
  }

  // ── WiFi (portail si nécessaire, sinon connexion) ──────────────────
  setupWifiPortal();

  // ── Prêt à pointer ────────────────────────────────────────────────
  // Portail ouvert : on laisse les instructions à l'écran (réseau à
  // rejoindre, adresse). L'accueil reviendra à la fin du portail.
  if (!portalActive) showHome();
  lastNfcCheck   = millis();
  lastWifiHealth = millis();

  Serial.println();
  Serial.printf("Pret. (pile libre au plus bas : %u octets)\n",
                (unsigned)uxTaskGetStackHighWaterMark(NULL));
  Serial.println("Configuration par USB : envoyer {\"cmd\":\"hello\"} ou utiliser la page web");
  Serial.println();

  playBeeps(nfcOk ? 2 : 4);   // 2 bips : prêt ; 4 bips : lecteur en panne

  // ── Chien de garde : en dernier, une fois les attentes du démarrage passées ──
  watchdogStart();
}

void loop() {
  esp_task_wdt_reset();   // la boucle tourne : on rassure le chien de garde
  serialcfg::handle();    // commandes de configuration reçues sur le port USB
  handlePortal();         // portail WiFi en arrière-plan, s'il est actif
  handleNfc();
  if (!portalActive) handleWifi();   // ne pas concurrencer le portail
  handleNtp();
  handlePresence();
  handleBuzzer();
  handleNfcHealth();       // lecteur muet -> réinitialisation
  handleScheduledReboot(); // redémarrage préventif nocturne
  if (nfcState == NfcState::IDLE) ui::tick();   // horloge de l'accueil
}
