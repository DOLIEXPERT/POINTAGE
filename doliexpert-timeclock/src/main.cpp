#include <Arduino.h>
#include <SPI.h>
#include <MFRC522.h>
#include <WiFi.h>
#include <WiFiManager.h>
#include <Wire.h>
#include <time.h>
#include <hd44780.h>
#include <hd44780ioClass/hd44780_I2Cexp.h>
#include "config.h"
#include "serialcfg.h"
#include "blackbox.h"
#include "crca.h"
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>
#include <esp_task_wdt.h>
#include <esp_system.h>
#if __has_include(<esp_arduino_version.h>)
  #include <esp_arduino_version.h>
#endif

// ===== Configuration =====
constexpr uint8_t RST_PIN  = 4;
constexpr uint8_t SS_PIN   = 5;
constexpr uint8_t LED_PIN  = 2;
constexpr uint8_t LCD_ADDR = 0x27;
constexpr uint8_t LCD_COLS = 20;
constexpr uint8_t LCD_ROWS = 4;
constexpr uint8_t PIR_PIN    = 27;
constexpr uint8_t BUZZER_PIN = 25;

// Constantes non configurables (comportement interne)
constexpr unsigned long WIFI_CONNECT_TIMEOUT_MS = 15000;
constexpr unsigned long WIFI_RETRY_MS           = 30000;
constexpr unsigned long CLOCK_REFRESH_MS        = 1000;
constexpr unsigned long BEEP_ON_MS              = 80;
constexpr unsigned long BEEP_OFF_MS             = 80;

// ===== V2.2 : robustesse en exploitation 24/7 =====
// 1) WiFi "connecte mais mort" : la puce croit etre associee mais rien ne
//    passe (box redemarree, bail DHCP perdu). On surveille l'IP et les echecs
//    HTTP consecutifs, et on force une reconnexion complete.
constexpr unsigned long WIFI_HEALTH_MS   = 5000;   // periode de verification
constexpr int           NET_FAIL_MAX     = 3;      // echecs HTTP consecutifs avant reconnexion forcee
// 2) RC522 fige : les clones se bloquent parfois (antenne coupee, registre
//    illisible). On verifie le lecteur au repos et on le reinitialise.
constexpr unsigned long RC522_CHECK_MS   = 30000;
// 3) Redemarrage preventif nocturne, comme toute pointeuse commerciale.
constexpr int           REBOOT_HOUR      = 3;      // heure locale
constexpr unsigned long REBOOT_MIN_UPTIME_MS = 3600000UL;          // pas avant 1 h de fonctionnement
constexpr unsigned long REBOOT_NO_TIME_MS    = 7UL * 24 * 3600000UL; // sans heure NTP : au bout de 7 jours
// 4) Chien de garde materiel : si loop() se bloque (TLS qui ne rend jamais la
//    main, bus I2C coince), l'ESP32 redemarre seul.
constexpr uint32_t      WDT_TIMEOUT_S    = 60;

// ===== V2.3 : pointeuse muette le matin (CM Service) =====
// 5) Le lecteur peut se figer avec des registres parfaitement lisibles : la
//    surveillance de la V2.2 ne le voyait pas. On le remet donc a zero de
//    facon preventive, au repos, et surtout quand quelqu'un se presente apres
//    une longue inactivite (= le premier salarie du matin). ~110 ms, invisible.
constexpr unsigned long RC522_PREVENTIVE_MS  = 30UL * 60000;   // au plus tard toutes les 30 min
constexpr unsigned long PRESENCE_IDLE_MS     = 10UL * 60000;   // presence apres 10 min sans personne
// 6) Battement de coeur serveur ("action=ping", aucune ecriture en base).
//    Il ne sert qu'au moment ou quelqu'un va badger : il part a la premiere
//    presence apres 10 min d'inactivite (~1 s, le temps d'arriver au lecteur),
//    plus un filet toutes les 30 min. ~55 requetes/jour au lieu de 288.
constexpr unsigned long HEARTBEAT_MS         = 30UL * 60000;
constexpr unsigned long HEARTBEAT_RETRY_MS   = 30000;           // apres un echec
constexpr unsigned long HEARTBEAT_SLOW_MS    = 120000;          // serveur en panne durable : on ralentit
constexpr unsigned long HEARTBEAT_QUIET_MS   = 15000;           // pas de requete si quelqu'un est devant
constexpr uint16_t      HEARTBEAT_TIMEOUT_MS = 3000;   // court : la boucle ne lit pas les badges pendant la requete
// 7) TLS : la bibliotheque attend jusqu'a 120 s une poignee de main bloquee,
//    soit plus que le chien de garde (60 s) -> redemarrage force. On borne.
constexpr uint32_t      TLS_HANDSHAKE_S      = 10;
// 8) Boite noire : enregistrement en NVS au plus toutes les 10 min.
constexpr unsigned long BLACKBOX_SAVE_MS     = 10UL * 60000;
// 9) Serveur en panne alors que le WiFi va bien : inutile de couper la radio
//    en boucle. Apres une reconnexion qui n'a rien repare, on espace (10 min,
//    20, 40, 60 max) jusqu'au premier echange reussi.
constexpr unsigned long RECON_BACKOFF_MIN_MS = 10UL * 60000;
constexpr unsigned long RECON_BACKOFF_MAX_MS = 60UL * 60000;
constexpr int           SERVER_KO_DISPLAY    = 2;   // echecs consecutifs avant "Serveur injoignable"

// Raccourci vers la configuration persistante (NVS).
// Les anciens DEBOUNCE_SAME_UID_MS / COOLDOWN_MS / BACKLIGHT_TIMEOUT_MS
// sont devenus CFG.debounceMs / CFG.cooldownMs / CFG.backlightSec.
#define CFG cfgstore::get()

// WiFiManager : nom du point d'acces ouvert au premier demarrage
// (ou si la pointeuse n'arrive plus a se connecter)
#define WM_AP_NAME           "DoliPointage-Setup"
#define WM_PORTAL_TIMEOUT_S  180   // 3 min de portail max avant abandon
#define WM_CONNECT_TIMEOUT_S 15    // 15s pour tenter la reconnexion aux credentials sauves
#define WM_RESET_WINDOW_MS   3000  // poser un badge pendant 3s au boot = effacer le WiFi

// ===== Etats NFC =====
enum class NfcState : uint8_t { IDLE, CARD_READ, COOLDOWN };
const char* nfcStateName(NfcState s) {
  switch (s) {
    case NfcState::IDLE:      return "IDLE";
    case NfcState::CARD_READ: return "CARD_READ";
    case NfcState::COOLDOWN:  return "COOLDOWN";
  }
  return "?";
}

// ===== Etats WiFi =====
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
const char* wifiStateLabel(WifiState s) {
  switch (s) {
    case WifiState::DISCONNECTED: return "deconnecte";
    case WifiState::CONNECTING:   return "connexion...";
    case WifiState::CONNECTED:    return "connecte";
    case WifiState::FAILED:       return "echec";
  }
  return "?";
}

// ===== Etats Buzzer =====
enum class BuzzerState : uint8_t { IDLE, BEEP_ON, BEEP_OFF };

// ===== Resultat d'un pointage (reponse du serveur Dolibarr) =====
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
// V2.3 : la bibliotheque ne touche plus a la broche RST (UNUSED_PIN). Sinon
// PCD_Init() la remet en entree flottante et ne fait une vraie remise a zero
// materielle que si elle la lit deja a LOW. C'est rc522HardReset() qui la pilote.
MFRC522 mfrc522(SS_PIN, MFRC522::UNUSED_PIN);
hd44780_I2Cexp lcd(LCD_ADDR);

NfcState nfcState = NfcState::IDLE;
unsigned long nfcStateEnteredAt = 0;
String lastUid = "";
unsigned long lastUidTime = 0;

WifiState wifiState = WifiState::DISCONNECTED;
unsigned long wifiStateEnteredAt = 0;

bool ntpConfigured = false;
bool timeSynced = false;
unsigned long lastClockRefresh = 0;

bool backlightOn = true;
unsigned long lastPresenceTime = 0;

BuzzerState buzzerState = BuzzerState::IDLE;
unsigned long buzzerTimer = 0;
int beepsRemaining = 0;

// Compteurs de robustesse (V2.2), exposes par la commande "status"
int           netFailStreak   = 0;   // echecs HTTP consecutifs (reseau, pas les refus du serveur)
uint32_t      wifiReconnects  = 0;   // reconnexions forcees par la surveillance
uint32_t      rc522Resets     = 0;   // reinitialisations du lecteur
unsigned long lastWifiHealth  = 0;
unsigned long lastRc522Check  = 0;

// Etat du lecteur et du serveur (V2.3)
bool          rc522Faulty         = false;  // defaut que la remise a zero n'a pas corrige
bool          rc522ResetRequested = false;  // presence apres inactivite
unsigned long lastRc522Reset      = 0;
uint32_t      rc522Preventive     = 0;
bool          serverOk            = true;   // dernier echange avec Dolibarr reussi
int           hbFailStreak        = 0;      // echecs consecutifs du battement de coeur
unsigned long nextHeartbeatAt     = 0;
bool          hbRequested         = false;  // verification demandee par une presence
unsigned long lastServerOkMs      = 0;
unsigned long lastBlackboxSave    = 0;
static bool   portalActive        = false;  // portail WiFiManager en cours
String        parkedUid           = "";     // badge laisse sur le lecteur, mis en sommeil
byte          rc522Snap[4]        = {0};    // registres releves juste apres PCD_Init
unsigned long lastForcedRecon     = 0;      // derniere reconnexion WiFi forcee
unsigned long reconBackoffMs      = 0;      // recul si les reconnexions ne reparent rien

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
  char buf[21];
  snprintf(buf, sizeof(buf), "%02d/%02d/%04d  %02d:%02d:%02d",
           t.tm_mday, t.tm_mon + 1, t.tm_year + 1900,
           t.tm_hour, t.tm_min, t.tm_sec);
  return String(buf);
}

// Heure Unix pour la boite noire (0 tant que l'heure n'est pas synchronisee)
uint32_t epochNow() {
  return timeSynced ? (uint32_t)time(nullptr) : 0;
}

void blackboxSave() {
  blackbox::save(epochNow(), (uint32_t)(millis() / 1000));
  lastBlackboxSave = millis();
}

void handleNtp() {
  if (!ntpConfigured || timeSynced) return;
  if (time(nullptr) > 1700000000) {
    timeSynced = true;
    Serial.printf("NTP : heure synchronisee -> %s\n", getDateTimeStr().c_str());
  }
}

// ===== Gestion presence / retroeclairage =====
void wakeScreen() {
  lastPresenceTime = millis();
  if (!backlightOn) {
    lcd.backlight();
    backlightOn = true;
    Serial.printf("[%s] LCD  Retroeclairage allume\n", getTimeStr().c_str());
  }
}

void handlePresence() {
  if (digitalRead(PIR_PIN) == HIGH) {
    // Premiere presence apres une longue inactivite : on remet le lecteur a
    // zero pendant que la personne sort son badge (V2.3).
    if (millis() - lastPresenceTime > PRESENCE_IDLE_MS) {
      rc522ResetRequested = true;
      hbRequested         = true;   // et on verifie le serveur avant le badge
    }
    blackbox::cur().lastPresence = epochNow();
    wakeScreen();
  }
  if (backlightOn && (millis() - lastPresenceTime > CFG.backlightSec * 1000UL)) {
    lcd.noBacklight();
    backlightOn = false;
    Serial.printf("[%s] LCD  Retroeclairage eteint (inactivite)\n", getTimeStr().c_str());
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
        digitalWrite(BUZZER_PIN, HIGH);
        buzzerState = BuzzerState::BEEP_ON;
        buzzerTimer = now;
      }
      break;
    case BuzzerState::BEEP_ON:
      if (now - buzzerTimer >= BEEP_ON_MS) {
        digitalWrite(BUZZER_PIN, LOW);
        beepsRemaining--;
        buzzerState = BuzzerState::BEEP_OFF;
        buzzerTimer = now;
      }
      break;
    case BuzzerState::BEEP_OFF:
      if (now - buzzerTimer >= BEEP_OFF_MS) {
        buzzerState = BuzzerState::IDLE;
      }
      break;
  }
}

// ===== Utilitaires =====
String readUidHex() {
  String uid = "";
  for (byte i = 0; i < mfrc522.uid.size; i++) {
    if (mfrc522.uid.uidByte[i] < 0x10) uid += "0";
    uid += String(mfrc522.uid.uidByte[i], HEX);
  }
  uid.toUpperCase();
  return uid;
}

String utf8ToAscii(const String& in) {
  String out;
  out.reserve(in.length());
  for (size_t i = 0; i < in.length(); i++) {
    uint8_t c = (uint8_t)in[i];
    if (c < 0x80) {
      out += (char)c;
    } else if (c == 0xC3 && i + 1 < in.length()) {
      uint8_t n = (uint8_t)in[++i];
      switch (n) {
        case 0xA0: case 0xA2: case 0xA4: out += 'a'; break;
        case 0xA7:                       out += 'c'; break;
        case 0xA8: case 0xA9:
        case 0xAA: case 0xAB:            out += 'e'; break;
        case 0xAE: case 0xAF:            out += 'i'; break;
        case 0xB4: case 0xB6:            out += 'o'; break;
        case 0xB9: case 0xBB: case 0xBC: out += 'u'; break;
        case 0x80: case 0x82: case 0x84: out += 'A'; break;
        case 0x87:                       out += 'C'; break;
        case 0x88: case 0x89:
        case 0x8A: case 0x8B:            out += 'E'; break;
        default:                         out += '?'; break;
      }
    } else {
      out += '?';
      while (i + 1 < in.length() && ((uint8_t)in[i+1] & 0xC0) == 0x80) i++;
    }
  }
  return out;
}

// Cause du dernier redemarrage, en clair (diagnostic a distance via "status")
// (table unique dans blackbox.cpp, partagee avec la commande diag)
const char* resetReasonName() {
  return blackbox::reasonName((uint8_t)esp_reset_reason());
}

// ===== Affichage LCD =====
void lcdPrintLine(uint8_t row, const String& text) {
  String t = text;
  if (t.length() > LCD_COLS) t = t.substring(0, LCD_COLS);
  while (t.length() < LCD_COLS) t += ' ';
  lcd.setCursor(0, row);
  lcd.print(t);
}

// Lignes 2 et 3 de l'ecran de repos : ce que l'utilisateur doit savoir.
// V2.3 : un lecteur en defaut ou un serveur injoignable s'affichent, au lieu
// d'un ecran normal qui ne reagit pas aux badges.
void lcdStatusLines() {
  if (rc522Faulty) {
    lcdPrintLine(2, "Lecteur en defaut");
    lcdPrintLine(3, "Prevenir l'admin");
    return;
  }
  lcdPrintLine(2, CFG.msgPrompt);
  if (wifiState == WifiState::CONNECTED && !serverOk) lcdPrintLine(3, "Serveur injoignable");
  else                                                lcdPrintLine(3, String("WiFi: ") + wifiStateLabel(wifiState));
}

// Ligne 0 : nom du site (11 car. max) puis l'heure, cale a droite.
void lcdHeaderLine() {
  char buf[LCD_COLS + 1];
  snprintf(buf, sizeof(buf), "%-11.11s %s", CFG.siteName, getTimeStr().c_str());
  lcdPrintLine(0, String(buf));
}

void lcdShowIdle() {
  lcdHeaderLine();
  lcdPrintLine(1, "--------------------");
  lcdStatusLines();
}

void setServerOk(bool ok) {
  if (ok) {
    lastServerOkMs = millis();
    blackbox::cur().lastServerOk = epochNow();
  }
  if (ok == serverOk) return;
  serverOk = ok;
  Serial.printf("[%s] HTTP Serveur %s\n", getTimeStr().c_str(), ok ? "de nouveau joignable" : "INJOIGNABLE");
  if (nfcState == NfcState::IDLE) lcdStatusLines();
}

void setReaderFaulty(bool faulty) {
  if (faulty == rc522Faulty) return;
  rc522Faulty = faulty;
  if (nfcState == NfcState::IDLE) lcdStatusLines();
}

void lcdShowDebounce() {
  lcdPrintLine(0, "Badge deja pointe");
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, CFG.msgWait);
  lcdPrintLine(3, "");
}

// Cause probable d'un code HTTP, pour la ligne 4 du LCD : "HTTP 401 " fait
// 9 caracteres, il en reste 11. Sans accents (le HD44780 ne les a pas).
const char* httpHint(int code) {
  if (code == 200)               return "non JSON";     // texte avant le JSON (warning PHP)
  if (code == 401)               return "protege";      // dossier protege Apache / ISPConfig
  if (code == 403)               return "cle refusee";
  if (code == 404)               return "URL fausse";
  if (code >= 300 && code < 400) return "redirection";  // http->https, page de login
  if (code >= 500)               return "panne srv";
  return "";
}

void lcdShowResult(const PunchResult& r) {
  if (r.status == "POINTED") {
    String action = (r.type == "IN") ? "Entree" : "Sortie";
    if      (r.section == "MATIN") action += " matin";
    else if (r.section == "APREM") action += " a-midi";
    lcdPrintLine(0, utf8ToAscii(r.user));
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, action + "  " + r.heure);
    lcdPrintLine(3, CFG.msgThanks);
  } else if (r.status == "DONE") {
    lcdPrintLine(0, utf8ToAscii(r.user));
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Journee complete");
    lcdPrintLine(3, "");
  } else if (r.status == "UNKNOWN_BADGE") {
    lcdPrintLine(0, "Badge inconnu");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Voir administrateur");
    lcdPrintLine(3, "");
  } else if (r.status == "REVOKED") {
    lcdPrintLine(0, "Badge desactive");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Voir administrateur");
    lcdPrintLine(3, "");
  } else if (r.status == "INACTIVE") {
    lcdPrintLine(0, "Compte inactif");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Voir administrateur");
    lcdPrintLine(3, "");
  } else if (r.status == "OFFLINE" || r.status == "NETERR") {
    // Message distinct : l'admin sait ainsi si c'est le WiFi (OFFLINE) ou
    // le serveur qui ne repond pas alors que le WiFi semble present (NETERR).
    lcdPrintLine(0, "Hors ligne");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Reessayez");
    lcdPrintLine(3, r.status == "OFFLINE" ? "WiFi absent" : "Serveur injoignable");
  } else {
    // V2.4 : le code HTTP et sa cause probable s'affichent. Avant, un serveur
    // qui repondait autre chose que du JSON (page 401 d'un dossier protege,
    // 404, page d'erreur PHP) ne donnait qu'un "PARSEERR" muet.
    lcdPrintLine(0, "Erreur serveur");
    lcdPrintLine(1, "--------------------");
    // Pas d'operateur ternaire avec une concatenation : String + ... donne un
    // StringSumHelper, et le ?: entre les deux types est ambigu pour g++.
    String l2 = r.status;
    if (r.status == "PARSEERR") l2 = "Reponse illisible";
    String l3;
    if (r.httpCode > 0) {
      l3 = "HTTP ";
      l3 += String(r.httpCode);
      l3 += " ";
      l3 += httpHint(r.httpCode);
    }
    lcdPrintLine(2, l2);
    lcdPrintLine(3, l3);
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
  // Lien (re)etabli : on verifie le serveur dans la foulee (V2.3)
  if (s == WifiState::CONNECTED) nextHeartbeatAt = millis() + 5000;
  if (nfcState == NfcState::IDLE) lcdStatusLines();
}

// Reconnexion complete : on coupe franchement la radio avant de relancer,
// c'est ce qui sort la puce d'une association fantome.
void forceWifiReconnect(const char* why) {
  Serial.printf("[%s] WIFI Reconnexion forcee : %s\n", getTimeStr().c_str(), why);
  wifiReconnects++;
  blackbox::cur().wifiRecon++;
  netFailStreak = 0;
  WiFi.disconnect(true);      // true : coupe aussi la radio
  delay(100);
  enterWifiState(WifiState::DISCONNECTED);
  blackboxSave();             // evenement rare et important : ecrit tout de suite
}

// ===== Gestion WiFi (reconnexions en cours d'execution) =====
// La connexion initiale est faite par WiFiManager dans setup().
// Ici on se contente de gerer les pertes/reprises avec les credentials
// deja sauves en flash par WiFiManager (WiFi.begin() sans argument).
void handleWifi() {
  unsigned long now = millis();
  switch (wifiState) {
    case WifiState::DISCONNECTED:
      Serial.printf("[%s] WIFI Tentative de reconnexion (credentials sauves)...\n",
                    getTimeStr().c_str());
      WiFi.mode(WIFI_STA);
      WiFi.setSleep(false);   // pas d'economie d'energie radio : pointeuse sur secteur, on veut la stabilite
      if (CFG.wifiSsid[0]) WiFi.begin(CFG.wifiSsid, CFG.wifiPass);  // config USB
      else                 WiFi.begin();                            // credentials WiFiManager
      enterWifiState(WifiState::CONNECTING);
      break;
    case WifiState::CONNECTING:
      if (WiFi.status() == WL_CONNECTED && (uint32_t)WiFi.localIP() != 0) {
        Serial.printf("[%s] WIFI Connecte. IP: %s | RSSI: %d dBm\n",
                      getTimeStr().c_str(),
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
      // Surveillance periodique de la sante reelle du lien (V2.2)
      if (now - lastWifiHealth >= WIFI_HEALTH_MS) {
        lastWifiHealth = now;
        if ((uint32_t)WiFi.localIP() == 0) {
          forceWifiReconnect("associe mais sans adresse IP");
        } else if (netFailStreak >= NET_FAIL_MAX &&
                   (lastForcedRecon == 0 || now - lastForcedRecon >= reconBackoffMs)) {
          // Premiere reconnexion : immediate. Si elle ne repare rien (aucun
          // echange reussi depuis), le probleme est sans doute cote serveur :
          // la suivante attend 10 min, puis 20, 40, 60 au plus.
          lastForcedRecon = now;
          reconBackoffMs  = reconBackoffMs ? min(reconBackoffMs * 2, RECON_BACKOFF_MAX_MS)
                                           : RECON_BACKOFF_MIN_MS;
          forceWifiReconnect("serveur injoignable a repetition");
        }
      }
      break;
    case WifiState::FAILED:
      if (now - wifiStateEnteredAt > WIFI_RETRY_MS) {
        enterWifiState(WifiState::DISCONNECTED);
      }
      break;
  }
}

// ===== Lecteur RC522 : remise a zero, controle, surveillance (V2.3) =====

// Vraie remise a zero materielle : NRSTPD (broche RST) a LOW coupe la puce
// (power-down), le front montant la redemarre a neuf. C'est l'equivalent,
// pour le lecteur, du debranchement que faisaient les salaries le matin.
// Le redemarrage logiciel (ESP.restart, reboot de 3 h) ne le faisait PAS :
// le RC522 restait alimente, dans son etat bloque.
void rc522HardReset() {
  pinMode(RST_PIN, OUTPUT);
  digitalWrite(RST_PIN, LOW);
  delay(5);                    // datasheet : > 100 ns ; on laisse la puce s'eteindre
  digitalWrite(RST_PIN, HIGH); // RST tenue haute en permanence : plus d'entree flottante
  delay(50);                   // demarrage de l'oscillateur (datasheet 8.8.2)
  mfrc522.PCD_Init();          // + soft reset, configuration, antenne
  lastRc522Reset = millis();
  // Photo des registres que PCD_Init vient d'ecrire : le controle compare a
  // cette photo et non a des constantes (un clone peut relire autrement).
  rc522Snap[0] = mfrc522.PCD_ReadRegister(MFRC522::TModeReg);
  rc522Snap[1] = mfrc522.PCD_ReadRegister(MFRC522::TPrescalerReg);
  rc522Snap[2] = mfrc522.PCD_ReadRegister(MFRC522::TxASKReg);
  rc522Snap[3] = mfrc522.PCD_ReadRegister(MFRC522::ModeReg);
}

// Remise a zero en service (preventive ou sur defaut).
// Piege : couper l'antenne re-alimente un badge laisse en permanence sur le
// lecteur ; il se presenterait ensuite comme un NOUVEAU badge -> pointage
// fantome toutes les 30 min. On le cherche juste apres la remise a zero (3
// essais) et on le met en sommeil (HaltA) sans pointer ; son UID est retenu.
// Retourne true si un badge NOUVEAU a ete vu (remise a zero sur presence :
// c'est le salarie qui badge), et le laisse alors selectionne pour CARD_READ.
bool rc522ResetInService(bool presenceTriggered) {
  rc522HardReset();
  for (int i = 0; i < 3; i++) {
    delay(5);                  // mise sous tension d'un badge (ISO 14443 : ~5 ms)
    if (!mfrc522.PICC_IsNewCardPresent() || !mfrc522.PICC_ReadCardSerial()) continue;
    String uid = readUidHex();
    if (presenceTriggered && uid != parkedUid) return true;   // vrai pointage
    parkedUid = uid;
    Serial.printf("[%s] NFC  Badge laisse sur le lecteur (UID %s) : mis en sommeil, pas de pointage\n",
                  getTimeStr().c_str(), uid.c_str());
    mfrc522.PICC_HaltA();
    return false;
  }
  return false;
}

// Controle complet du lecteur. Retourne blackbox::FAULT_NONE si tout va bien.
//  1. VersionReg lisible          -> la liaison SPI repond
//  2. antenne alimentee           -> TxControlReg bits 0-1
//  3. registres de PCD_Init()     -> compares a la photo prise apres la
//                                    remise a zero : s'ils ont change, la puce
//                                    a redemarre seule (micro-coupure)
//  4. calcul de CRC par la puce   -> le coeur fonctionne vraiment ; une puce
//                                    figee echoue ici avec des registres normaux
// Limite : le test CRC prouve que le coeur numerique fonctionne, pas la
// partie radio ; celle-ci est couverte par les remises a zero preventives.
// Duree : < 1 ms si OK, 90 ms au pire (timeout du CRC).
uint8_t rc522Check(byte* versionOut = nullptr) {
  byte v = mfrc522.PCD_ReadRegister(MFRC522::VersionReg);
  if (versionOut) *versionOut = v;
  if (v == 0x00 || v == 0xFF) return blackbox::FAULT_SPI;

  if ((mfrc522.PCD_ReadRegister(MFRC522::TxControlReg) & 0x03) != 0x03)
    return blackbox::FAULT_ANTENNA;

  // Surchauffe : la puce coupe elle-meme son antenne (ErrorReg.TempErr)
  if (mfrc522.PCD_ReadRegister(MFRC522::ErrorReg) & 0x40)
    return blackbox::FAULT_ANTENNA;

  if (mfrc522.PCD_ReadRegister(MFRC522::TModeReg)      != rc522Snap[0] ||
      mfrc522.PCD_ReadRegister(MFRC522::TPrescalerReg) != rc522Snap[1] ||
      mfrc522.PCD_ReadRegister(MFRC522::TxASKReg)      != rc522Snap[2] ||
      mfrc522.PCD_ReadRegister(MFRC522::ModeReg)       != rc522Snap[3])
    return blackbox::FAULT_REGS;

  static const byte probe[2] = {0x12, 0x34};
  byte res[2] = {0, 0};
  if (mfrc522.PCD_CalculateCRC((byte*)probe, 2, res) != MFRC522::STATUS_OK)
    return blackbox::FAULT_CRC;
  uint16_t expected = crcA(probe, 2);
  if (res[0] != (expected & 0xFF) || res[1] != (expected >> 8))
    return blackbox::FAULT_CRC;

  return blackbox::FAULT_NONE;
}

// Defaut constate : on le consigne, on remet a zero, on reverifie.
void rc522Recover(uint8_t kind, byte v) {
  rc522Resets++;
  blackbox::Session& bb = blackbox::cur();
  bb.readerFaults++;
  bb.lastReaderFault = epochNow();
  bb.lastFaultKind   = kind;
  Serial.printf("[%s] NFC  Lecteur en defaut (%s, version 0x%02X) -> remise a zero materielle #%u\n",
                getTimeStr().c_str(), blackbox::faultName(kind), v, (unsigned)rc522Resets);
  rc522ResetInService(false);
  uint8_t k2 = rc522Check(&v);
  Serial.printf("[%s] NFC  Apres remise a zero : %s (version 0x%02X)\n", getTimeStr().c_str(),
                k2 == blackbox::FAULT_NONE ? "OK" : blackbox::faultName(k2), v);
  setReaderFaulty(k2 != blackbox::FAULT_NONE);
  blackboxSave();
}

// Au repos uniquement : jamais pendant une lecture (PCD_Init reveillerait
// les cartes mises en sommeil et casserait l'echange en cours).
void handleRc522Health() {
  if (nfcState != NfcState::IDLE) return;
  unsigned long now = millis();
  byte v = 0;

  // 1) Remise a zero preventive : premiere presence du matin, ou 30 min ecoulees
  //    La periodique attend que personne ne soit devant (pas de badge avale).
  //    Au-dela de 60 min, on la fait quand meme (capteur bloque a l'etat haut).
  bool periodic = (now - lastRc522Reset >= RC522_PREVENTIVE_MS &&
                   now - lastPresenceTime >= HEARTBEAT_QUIET_MS) ||
                  (now - lastRc522Reset >= 2 * RC522_PREVENTIVE_MS);
  if (rc522ResetRequested || periodic) {
    bool onPresence = rc522ResetRequested;
    rc522ResetRequested = false;
    bool cardSeen = rc522ResetInService(onPresence);
    rc522Preventive++;
    blackbox::cur().readerPrev++;
    Serial.printf("[%s] NFC  Remise a zero preventive (%s)\n", getTimeStr().c_str(),
                  onPresence ? "presence apres inactivite" : "periodique");
    lastRc522Check = now;
    if (cardSeen) {                    // le salarie badgeait pendant la remise a zero
      enterNfcState(NfcState::CARD_READ);
      return;                          // controle au prochain passage au repos
    }
    uint8_t k = rc522Check(&v);
    if (k != blackbox::FAULT_NONE) rc522Recover(k, v);
    else                           setReaderFaulty(false);
    if (onPresence) blackboxSave();    // la fenetre critique du matin est consignee
    return;
  }

  // 2) Controle toutes les 30 s
  if (now - lastRc522Check < RC522_CHECK_MS) return;
  lastRc522Check = now;
  uint8_t k = rc522Check(&v);
  if (k == blackbox::FAULT_NONE) { setReaderFaulty(false); return; }
  rc522Recover(k, v);
}

// ===== Redemarrage preventif (V2.2) =====
// A REBOOT_HOUR heure locale, au repos, apres au moins 1 h de fonctionnement
// (sinon la pointeuse redemarrerait en boucle pendant toute l'heure).
// Sans heure NTP (pas de reseau depuis le boot), on redemarre au bout de 7 jours.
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
  lcdPrintLine(0, "Maintenance");
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, "Redemarrage...");
  lcdPrintLine(3, "");
  blackboxSave();             // la session close reste lisible par diag
  Serial.flush();
  delay(500);
  ESP.restart();
}

// ===== Chien de garde materiel (V2.2) =====
// Active en fin de setup() seulement : les attentes du demarrage (portail,
// detection du badge de reset) depassent le delai et ne doivent pas le declencher.
void watchdogStart() {
#if defined(ESP_ARDUINO_VERSION_MAJOR) && ESP_ARDUINO_VERSION_MAJOR >= 3
  esp_task_wdt_config_t cfg = {};
  cfg.timeout_ms     = WDT_TIMEOUT_S * 1000;
  cfg.idle_core_mask = 0;
  cfg.trigger_panic  = true;
  esp_task_wdt_deinit();            // le core peut l'avoir deja initialise
  esp_task_wdt_init(&cfg);
#else
  esp_task_wdt_init(WDT_TIMEOUT_S, true);
#endif
  esp_task_wdt_add(NULL);           // surveille la tache Arduino (loop)
  Serial.printf("SYS  Chien de garde arme (%u s)\n", (unsigned)WDT_TIMEOUT_S);
}

// ===== Communication HTTP =====
constexpr int API_BEGIN_FAILED = -1000;   // URL malformee (http.begin refuse)

// Unique point d'envoi vers l'API Dolibarr : pointage, battement de coeur et
// test de la page de parametrage passent tous par ici (V2.3).
int apiPost(const String& body, String* resp, uint16_t timeoutMs) {
  esp_task_wdt_reset();                   // deux echanges lents dans la meme boucle > 60 s
  WiFiClientSecure client;
  client.setInsecure();                   // TODO prod : valider le certificat du serveur
  client.setHandshakeTimeout(TLS_HANDSHAKE_S);   // V2.3 : 120 s par defaut > chien de garde

  HTTPClient http;
  http.setConnectTimeout(timeoutMs);
  http.setTimeout(timeoutMs);
  if (!http.begin(client, CFG.apiUrl)) return API_BEGIN_FAILED;
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  int code = http.POST(body);
  if (resp) *resp = (code > 0) ? http.getString() : String("");
  http.end();
  return code;
}

// Bilan reseau d'un echange : alimente la surveillance WiFi, l'ecran et la
// boite noire. Seuls les echecs de transport comptent (un refus du serveur
// prouve au contraire que le reseau fonctionne).
void noteNetResult(int code) {
  if (code == API_BEGIN_FAILED) return;   // URL malformee : configuration, pas reseau
  if (code > 0) {
    netFailStreak  = 0;
    reconBackoffMs = 0;                   // le lien fonctionne : recul remis a zero
    lastForcedRecon = 0;
    nextHeartbeatAt = millis() + HEARTBEAT_MS;   // un pointage reussi vaut battement
    hbRequested     = false;
    setServerOk(true);
  } else {
    netFailStreak++;
    blackbox::cur().netFails++;
    blackbox::cur().lastNetFail = epochNow();
    if (netFailStreak >= SERVER_KO_DISPLAY) setServerOk(false);   // pas d'alarme sur un echec isole
  }
}

PunchResult sendPunch(const String& uid) {
  PunchResult r;

  if (wifiState != WifiState::CONNECTED) {
    r.status = "OFFLINE";
    Serial.printf("[%s] HTTP Pas de WiFi, envoi impossible\n", getTimeStr().c_str());
    return r;
  }

  String resp;
  int code = apiPost("key=" + String(CFG.apiKey) + "&uid=" + uid, &resp, 8000);
  r.httpCode = code;
  noteNetResult(code);

  if (code > 0) {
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
    r.status = "NETERR";
    Serial.printf("[%s] HTTP Echec: %s (echec consecutif n°%d)\n", getTimeStr().c_str(),
                  HTTPClient::errorToString(code).c_str(), netFailStreak);
  }
  return r;
}

// ===== Battement de coeur serveur (V2.3) =====
// Requete "UID vide" : le module repond 400 / NO_UID sans rien ecrire en base.
// Toute reponse HTTP prouve que WiFi + DNS + TLS + serveur fonctionnent.
// Au bout de NET_FAIL_MAX echecs, handleWifi() force la reconnexion complete.
void handleHeartbeat() {
  if (wifiState != WifiState::CONNECTED || portalActive) return;
  if (nfcState != NfcState::IDLE || !CFG.apiUrl[0]) return;
  unsigned long now = millis();
  bool onPresence = hbRequested;
  if (!onPresence && (long)(now - nextHeartbeatAt) < 0) return;

  // Battement periodique alors que quelqu'un est devant : on ne bloque pas la
  // boucle pour une requete de fond (sauf capteur bloque a l'etat haut).
  // Celui de la presence, lui, part tout de suite : c'est son role.
  bool someoneThere = (now - lastPresenceTime) < HEARTBEAT_QUIET_MS;
  if (!onPresence && someoneThere && (now - nextHeartbeatAt) < HEARTBEAT_MS) return;
  hbRequested = false;

  // action=ping : le module (>= 19/10/2026) repond 200 PONG sans rien ecrire.
  // Un module plus ancien l'ignore et repond 400 NO_UID : ca reste une
  // reponse HTTP, donc la preuve que le lien fonctionne.
  int code = apiPost("key=" + String(CFG.apiKey) + "&action=ping", nullptr, HEARTBEAT_TIMEOUT_MS);
  noteNetResult(code);
  if (code > 0) {
    hbFailStreak = 0;                     // nextHeartbeatAt repousse par noteNetResult
  } else {
    hbFailStreak++;
    Serial.printf("[%s] HTTP Battement de coeur en echec : %s (n°%d)\n", getTimeStr().c_str(),
                  HTTPClient::errorToString(code).c_str(), hbFailStreak);
    nextHeartbeatAt = millis() + (hbFailStreak < NET_FAIL_MAX ? HEARTBEAT_RETRY_MS : HEARTBEAT_SLOW_MS);
  }
}

// ===== Configuration par USB : commandes materielles =====
// Le protocole (serialcfg.cpp) ne connait pas le materiel. Il appelle ces
// quatre fonctions, qui produisent un fragment JSON "cle":valeur,...

// Serialise un document en fragment, sans les accolades englobantes.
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

// Reseaux WiFi visibles. Bloque 2 a 3 secondes : acceptable, la pointeuse
// est en cours de configuration, pas en service.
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

// Etat courant, pour la console de diagnostic de la page web.
static size_t hookStatus(char* out, size_t outSize) {
  JsonDocument doc;
  doc["fw"]   = FW_VERSION;
  doc["wifi"] = wifiStateName(wifiState);
  if (wifiState == WifiState::CONNECTED) {
    doc["ssid"] = WiFi.SSID();
    doc["ip"]   = WiFi.localIP().toString();
    doc["rssi"] = WiFi.RSSI();
  }
  doc["time"]     = getDateTimeStr();
  doc["synced"]   = timeSynced;
  doc["uptime_s"] = (uint32_t)(millis() / 1000);
  doc["heap"]     = (uint32_t)ESP.getFreeHeap();
  doc["last_uid"] = lastUid;
  // Compteurs de robustesse (V2.2)
  doc["reset_reason"] = resetReasonName();
  doc["net_fail"]     = netFailStreak;
  doc["wifi_recon"]   = wifiReconnects;
  doc["rc522_resets"] = rc522Resets;
  doc["rc522_ver"]    = mfrc522.PCD_ReadRegister(MFRC522::VersionReg);
  // V2.3
  doc["rc522_fault"]  = rc522Faulty;
  doc["rc522_prev"]   = rc522Preventive;
  doc["server_ok"]    = serverOk;
  if (lastServerOkMs) doc["server_ok_age_s"] = (uint32_t)((millis() - lastServerOkMs) / 1000);
  else                doc["server_ok_age_s"] = -1;      // jamais joint depuis le demarrage
  return jsonToFragment(doc, out, outSize);
}

// Teste l'API Dolibarr SANS rien ecrire en base : on envoie la vraie cle et
// un UID vide. Le module repond alors 400 / NO_UID, ce qui prouve que l'URL
// et la cle sont bonnes. Chaque code d'erreur designe une cause precise.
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

  String resp;
  int code = apiPost("key=" + String(CFG.apiKey) + "&uid=", &resp, 8000);   // UID vide : aucun pointage cree
  if (code == API_BEGIN_FAILED) {
    doc["verdict"] = "bad_url";
    doc["message"] = "URL malformee";
    return jsonToFragment(doc, out, outSize);
  }
  noteNetResult(code);
  doc["http"] = code;

  // Le module renvoie du JSON ; une page d'erreur serveur n'en est pas.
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

static void hookReboot() { blackboxSave(); ESP.restart(); }

// Boite noire (V2.3) : survit au debranchement
static size_t hookDiag(char* out, size_t outSize) {
  return blackbox::toJsonFragment(out, outSize, epochNow(), (uint32_t)(millis() / 1000));
}
static void hookDiagClear() {
  blackbox::clear();
  Serial.printf("[%s] SYS  Boite noire effacee\n", getTimeStr().c_str());
}

static const serialcfg::Hooks CFG_HOOKS = { hookWifiScan, hookStatus, hookApiTest, hookReboot,
                                            hookDiag, hookDiagClear };

// ===== Gestion NFC =====
void handleNfcIdle() {
  if (!mfrc522.PICC_IsNewCardPresent()) return;
  if (!mfrc522.PICC_ReadCardSerial())   return;
  // Filet : le badge laisse sur le lecteur, rate par les essais de
  // rc522ResetInService, ne doit pas pointer juste apres une remise a zero.
  if (parkedUid.length() && millis() - lastRc522Reset < 3000 && readUidHex() == parkedUid) {
    mfrc522.PICC_HaltA();
    return;
  }
  enterNfcState(NfcState::CARD_READ);
}

void handleNfcCardRead() {
  wakeScreen();
  String uid = readUidHex();
  unsigned long now = millis();
  blackbox::cur().badges++;               // le lecteur fonctionne : preuve pour diag
  blackbox::cur().lastBadge = epochNow();

  if (uid == lastUid && (now - lastUidTime) < CFG.debounceMs) {
    Serial.printf("[%s] NFC  IGNORE %s (debounce)\n", getTimeStr().c_str(), uid.c_str());
    lcdShowDebounce();
    playBeeps(2);
  } else {
    MFRC522::PICC_Type piccType = mfrc522.PICC_GetType(mfrc522.uid.sak);
    String typeStr = mfrc522.PICC_GetTypeName(piccType);
    String dt = getDateTimeStr();
    Serial.printf("[%s] NFC  >>> POINTAGE | UID: %s | Type: %s | WiFi: %s\n",
                  dt.c_str(), uid.c_str(), typeStr.c_str(), wifiStateName(wifiState));
    lastUid = uid;
    lastUidTime = now;

    lcdPrintLine(0, "Verification...");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "UID: " + uid);
    lcdPrintLine(3, "");

    PunchResult r = sendPunch(uid);
    lcdShowResult(r);

    if (r.ok) { digitalWrite(LED_PIN, HIGH); playBeeps(1); }
    else      {                              playBeeps(2); }
  }

  mfrc522.PICC_HaltA();
  blackboxSave();                         // ~40 ecritures/jour : sans consequence
  enterNfcState(NfcState::COOLDOWN);
}

void handleNfcCooldown() {
  if (millis() - nfcStateEnteredAt >= 200) digitalWrite(LED_PIN, LOW);
  if (millis() - nfcStateEnteredAt >= CFG.cooldownMs) {
    enterNfcState(NfcState::IDLE);
    lcdShowIdle();
  }
}

void handleNfc() {
  switch (nfcState) {
    case NfcState::IDLE:      handleNfcIdle();     break;
    case NfcState::CARD_READ: handleNfcCardRead(); break;
    case NfcState::COOLDOWN:  handleNfcCooldown(); break;
  }
}

// ===== Portail de configuration WiFi =====
// L'objet est global : le portail tourne en mode NON BLOQUANT, avance par
// wm.process() depuis loop(), et laisse donc la configuration par USB
// disponible pendant toute sa duree.
static WiFiManager wm;
// portalActive : declare avec les variables globales (utilise par le battement de coeur)

// ===== Reset Wifi par badge maintenu au demarrage =====
// Astuce de terrain : si l'admin tient un badge contre le lecteur dans les
// 3 premieres secondes du boot, on efface la configuration WiFi sauvee.
// La pointeuse repassera alors en mode portail pour saisir un nouveau reseau.
bool detectBadgeForReset() {
  // V2.3 : le badge doit etre vu, PUIS encore present 3 s plus tard. Un badge
  // effleure en rebranchant n'efface plus la configuration WiFi.
  unsigned long t0 = millis();
  String uid = "";
  unsigned long seenAt = 0;
  while (millis() - t0 < WM_RESET_WINDOW_MS) {
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
      uid = readUidHex();
      seenAt = millis();
      mfrc522.PICC_HaltA();
      break;
    }
    serialcfg::handle();   // la configuration USB reste disponible
    delay(20);
  }
  if (!seenAt) return false;

  lcdPrintLine(2, "Gardez le badge 3 s");
  lcdPrintLine(3, "= reset WiFi");
  while (millis() - seenAt < 3000) { serialcfg::handle(); delay(20); }

  // WUPA reveille le badge mis en sommeil : il repond s'il est toujours la
  byte atqa[2]; byte atqaSize = sizeof(atqa);
  bool still = (mfrc522.PICC_WakeupA(atqa, &atqaSize) == MFRC522::STATUS_OK) &&
               mfrc522.PICC_ReadCardSerial() && readUidHex() == uid;
  mfrc522.PICC_HaltA();
  if (!still) {
    Serial.println("WIFI Badge retire avant 3 s : configuration WiFi conservee");
    lcdPrintLine(2, "Reset WiFi annule");
    lcdPrintLine(3, "");
    delay(1000);
  }
  return still;
}

// ===== Configuration WiFi au demarrage (WiFiManager) =====
void setupWifiPortal() {
  wm.setConfigPortalTimeout(WM_PORTAL_TIMEOUT_S);
  wm.setConnectTimeout(WM_CONNECT_TIMEOUT_S);
  wm.setClass("invert");   // theme sombre du portail

  // Callback : appele quand le portail est lance (pas de credentials valides)
  wm.setAPCallback([](WiFiManager* m){
    Serial.println("WIFI Mode portail demarre");
    Serial.println("     SSID : " + m->getConfigPortalSSID());
    Serial.println("     IP   : " + WiFi.softAPIP().toString());
    lcdPrintLine(0, "Config WiFi requise");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "WiFi: DoliPointage");
    lcdPrintLine(3, "192.168.4.1");
  });

  lcdPrintLine(0, "Connexion WiFi...");
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, "Patientez");
  lcdPrintLine(3, "");

  // 1) Identifiants saisis par USB : on les tente en priorite.
  bool ok = false;
  if (CFG.wifiSsid[0]) {
    Serial.printf("WIFI Tentative avec les identifiants configures (SSID: %s)\n", CFG.wifiSsid);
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
  }

  // 2) Filet de securite : portail WiFiManager (smartphone, sans PC ni cable).
  //    En mode NON BLOQUANT : autoConnect rend la main tout de suite, le
  //    portail est ensuite anime par wm.process() dans loop(). Sans cela la
  //    pointeuse restait sourde aux commandes USB pendant toute la duree du
  //    portail - exactement quand on a besoin de la configurer.
  if (!ok) {
    wm.setConfigPortalBlocking(false);
    ok = wm.autoConnect(WM_AP_NAME);
    portalActive = !ok;
    if (portalActive)
      Serial.println("WIFI Portail actif en arriere-plan. Configuration USB disponible.");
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
  }
}

// Fait avancer le portail sans bloquer la boucle principale.
void handlePortal() {
  if (!portalActive) return;
  if (wm.process()) {                       // connexion etablie via le portail
    portalActive = false;
    Serial.printf("WIFI Configure par le portail. IP: %s | SSID: %s\n",
                  WiFi.localIP().toString().c_str(), WiFi.SSID().c_str());
    WiFi.setSleep(false);
    enterWifiState(WifiState::CONNECTED);
    if (!ntpConfigured) startNtpSync();
    lcdShowIdle();
  } else if (!wm.getConfigPortalActive()) { // portail expire sans configuration
    portalActive = false;
    Serial.println("WIFI Portail termine sans configuration.");
    enterWifiState(WifiState::FAILED);
    lcdShowIdle();
  }
}

// ===== Setup / Loop =====
void setup() {
  Serial.begin(115200);
  pinMode(LED_PIN, OUTPUT);
  digitalWrite(LED_PIN, LOW);
  delay(1000);

  // ── Configuration persistante (NVS) : AVANT tout le reste ──────────
  if (!cfgstore::begin()) Serial.println("CFG  ERREUR : NVS indisponible, valeurs d'usine utilisees");
  serialcfg::begin(CFG_HOOKS);   // configuration par USB, disponible des le demarrage
  blackbox::begin((uint8_t)esp_reset_reason());   // fige la session precedente (V2.3)
  setenv("TZ", CFG.timezone, 1);  // dates de la boite noire en heure locale, avant meme le NTP
  tzset();

  Serial.println();
  Serial.println("=== DoliExpert Timeclock V" FW_VERSION " ===");
  Serial.println("NFC + WiFiManager + LCD + NTP + Presence + Buzzer + HTTP Dolibarr");
  Serial.printf("Site: %s | API: %s | provisionnee: %s\n",
                CFG.siteName, CFG.apiUrl[0] ? CFG.apiUrl : "(non definie)",
                cfgstore::isProvisioned() ? "oui" : "non");
  Serial.printf("SYS  Cause du redemarrage : %s\n", resetReasonName());

  // ── Init LCD ───────────────────────────────────────────────────────
  Wire.begin(21, 22);
  int lcdStatus = lcd.begin(LCD_COLS, LCD_ROWS);
  if (lcdStatus) Serial.printf("ERREUR init LCD (code %d)\n", lcdStatus);
  else           Serial.println("LCD 20x4 initialise.");


  // ── Init SPI + RC522 ───────────────────────────────────────────────
  // V2.3 : remise a zero MATERIELLE a chaque demarrage, y compris apres le
  // reboot de 3 h ou un chien de garde (le lecteur restait alors dans son etat).
  SPI.begin();
  rc522HardReset();
  byte v = 0;
  uint8_t k = rc522Check(&v);
  Serial.printf("Version firmware RC522: 0x%02X\n", v);
  Serial.printf("Controle lecteur : %s\n", k == blackbox::FAULT_NONE ? "OK (SPI, antenne, registres, CRC)"
                                                                     : blackbox::faultName(k));
  if (k != blackbox::FAULT_NONE) rc522Recover(k, v);

  // ── PIR + Buzzer ───────────────────────────────────────────────────
  pinMode(PIR_PIN, INPUT);
  lastPresenceTime = millis();
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);

  // ── Detection badge au boot = reset WiFi ───────────────────────────
  // V2.3 : uniquement a la mise sous tension (geste volontaire de l'admin).
  // Avant, un badge laisse sur le lecteur pendant le reboot de 3 h ou un
  // redemarrage par chien de garde effacait la configuration WiFi.
  esp_reset_reason_t rr = esp_reset_reason();
  bool resetWindow = (rr == ESP_RST_POWERON || rr == ESP_RST_EXT || rr == ESP_RST_UNKNOWN);
  if (resetWindow) {
    lcdPrintLine(0, "Demarrage...");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Badge = reset WiFi");
    lcdPrintLine(3, "3 sec restantes");
  }

  if (resetWindow && detectBadgeForReset()) {
    Serial.println("WIFI Badge detecte au boot, reset de la configuration");
    lcdPrintLine(0, "Reset WiFi effectue");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Configuration");
    lcdPrintLine(3, "effacee, patientez");
    wm.resetSettings();
    delay(2000);
  }

  // ── Configuration WiFi (portail si necessaire, sinon connexion) ────
  setupWifiPortal();

  // ── Pret a pointer ────────────────────────────────────────────────
  if (!portalActive) lcdShowIdle();   // sinon on effacerait les consignes du portail
  lastRc522Check   = millis();
  lastWifiHealth   = millis();
  lastBlackboxSave = millis();

  Serial.println();
  Serial.println("Pret.");
  Serial.println("Configuration par USB : taper  help  puis Entree");
  Serial.println();

  playBeeps(2);   // bip de demarrage : terminal pret

  // ── Chien de garde : en dernier, une fois les attentes du boot passees ──
  watchdogStart();
}

void loop() {
  esp_task_wdt_reset();  // la boucle tourne : on rassure le chien de garde
  serialcfg::handle();   // commandes de configuration recues sur le port USB
  handlePortal();        // portail WiFi en arriere-plan, s'il est actif
  handleNfc();
  if (!portalActive) handleWifi();   // ne pas concurrencer le portail
  handleNtp();
  handlePresence();
  handleBuzzer();
  handleRc522Health();      // V2.3 : controle complet + remise a zero preventive
  handleHeartbeat();        // V2.3 : lien serveur verifie a la presence + toutes les 30 min
  handleScheduledReboot();  // V2.2 : redemarrage preventif nocturne

  if (millis() - lastBlackboxSave >= BLACKBOX_SAVE_MS) blackboxSave();   // n'ecrit que si changement

  if (nfcState == NfcState::IDLE && millis() - lastClockRefresh >= CLOCK_REFRESH_MS) {
    lastClockRefresh = millis();
    lcdHeaderLine();
  }
}
