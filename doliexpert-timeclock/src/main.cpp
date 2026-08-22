#include <Arduino.h>
#include <SPI.h>
#include <MFRC522.h>
#include <WiFi.h>
#include <WiFiManager.h>
#include <Wire.h>
#include <time.h>
#include <hd44780.h>
#include <hd44780ioClass/hd44780_I2Cexp.h>
#include "secrets.h"
#include <HTTPClient.h>
#include <WiFiClientSecure.h>
#include <ArduinoJson.h>

// ===== Configuration =====
constexpr uint8_t RST_PIN  = 4;
constexpr uint8_t SS_PIN   = 5;
constexpr uint8_t LED_PIN  = 2;
constexpr uint8_t LCD_ADDR = 0x27;
constexpr uint8_t LCD_COLS = 20;
constexpr uint8_t LCD_ROWS = 4;
constexpr uint8_t PIR_PIN    = 27;
constexpr uint8_t BUZZER_PIN = 25;

constexpr unsigned long DEBOUNCE_SAME_UID_MS    = 3000;
constexpr unsigned long COOLDOWN_MS             = 2500;
constexpr unsigned long WIFI_CONNECT_TIMEOUT_MS = 15000;
constexpr unsigned long WIFI_RETRY_MS           = 30000;
constexpr unsigned long CLOCK_REFRESH_MS        = 1000;
constexpr unsigned long BACKLIGHT_TIMEOUT_MS    = 30000;
constexpr unsigned long BEEP_ON_MS              = 80;
constexpr unsigned long BEEP_OFF_MS             = 80;

// WiFiManager : nom du point d'acces ouvert au premier demarrage
// (ou si la pointeuse n'arrive plus a se connecter)
#define WM_AP_NAME           "DoliPointage-Setup"
#define WM_PORTAL_TIMEOUT_S  300   // 5 min de portail max avant abandon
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
MFRC522 mfrc522(SS_PIN, RST_PIN);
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

// ===== Gestion du temps (NTP) =====
void startNtpSync() {
  configTzTime(TIMEZONE, NTP_SERVER_1, NTP_SERVER_2);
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
    wakeScreen();
  }
  if (backlightOn && (millis() - lastPresenceTime > BACKLIGHT_TIMEOUT_MS)) {
    lcd.noBacklight();
    backlightOn = false;
    Serial.printf("[%s] LCD  Retroeclairage eteint (inactivite)\n", getTimeStr().c_str());
  }
}

// ===== Buzzer =====
void playBeeps(int count) {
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

// ===== Affichage LCD =====
void lcdPrintLine(uint8_t row, const String& text) {
  String t = text;
  if (t.length() > LCD_COLS) t = t.substring(0, LCD_COLS);
  while (t.length() < LCD_COLS) t += ' ';
  lcd.setCursor(0, row);
  lcd.print(t);
}

void lcdUpdateWifiLine() {
  lcdPrintLine(3, String("WiFi: ") + wifiStateLabel(wifiState));
}

void lcdShowIdle() {
  lcdPrintLine(0, "CM Services " + getTimeStr());
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, "Presentez un badge");
  lcdUpdateWifiLine();
}

void lcdShowDebounce() {
  lcdPrintLine(0, "Badge deja pointe");
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, "Patientez un instant");
  lcdPrintLine(3, "");
}

void lcdShowResult(const PunchResult& r) {
  if (r.status == "POINTED") {
    String action = (r.type == "IN") ? "Entree" : "Sortie";
    if      (r.section == "MATIN") action += " matin";
    else if (r.section == "APREM") action += " a-midi";
    lcdPrintLine(0, utf8ToAscii(r.user));
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, action + "  " + r.heure);
    lcdPrintLine(3, "Merci !");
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
    lcdPrintLine(0, "Hors ligne");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Reessayez");
    lcdPrintLine(3, "");
  } else {
    lcdPrintLine(0, "Erreur");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, r.status);
    lcdPrintLine(3, "");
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
  if (nfcState == NfcState::IDLE) lcdUpdateWifiLine();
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
      WiFi.begin();   // sans args : utilise les credentials saves par WiFiManager
      enterWifiState(WifiState::CONNECTING);
      break;
    case WifiState::CONNECTING:
      if (WiFi.status() == WL_CONNECTED) {
        Serial.printf("[%s] WIFI Connecte. IP: %s | RSSI: %d dBm\n",
                      getTimeStr().c_str(),
                      WiFi.localIP().toString().c_str(), WiFi.RSSI());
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
      }
      break;
    case WifiState::FAILED:
      if (now - wifiStateEnteredAt > WIFI_RETRY_MS) {
        enterWifiState(WifiState::DISCONNECTED);
      }
      break;
  }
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

  HTTPClient http;
  http.setConnectTimeout(8000);
  http.setTimeout(8000);
  http.begin(client, API_URL);
  http.addHeader("Content-Type", "application/x-www-form-urlencoded");

  String body = "key=" + String(API_KEY) + "&uid=" + uid;
  int code = http.POST(body);
  r.httpCode = code;

  if (code > 0) {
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
    r.status = "NETERR";
    Serial.printf("[%s] HTTP Echec: %s\n", getTimeStr().c_str(), http.errorToString(code).c_str());
  }

  http.end();
  return r;
}

// ===== Gestion NFC =====
void handleNfcIdle() {
  if (!mfrc522.PICC_IsNewCardPresent()) return;
  if (!mfrc522.PICC_ReadCardSerial())   return;
  enterNfcState(NfcState::CARD_READ);
}

void handleNfcCardRead() {
  wakeScreen();
  String uid = readUidHex();
  unsigned long now = millis();

  if (uid == lastUid && (now - lastUidTime) < DEBOUNCE_SAME_UID_MS) {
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
  enterNfcState(NfcState::COOLDOWN);
}

void handleNfcCooldown() {
  if (millis() - nfcStateEnteredAt >= 200) digitalWrite(LED_PIN, LOW);
  if (millis() - nfcStateEnteredAt >= COOLDOWN_MS) {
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

// ===== Reset Wifi par badge maintenu au demarrage =====
// Astuce de terrain : si l'admin tient un badge contre le lecteur dans les
// 3 premieres secondes du boot, on efface la configuration WiFi sauvee.
// La pointeuse repassera alors en mode portail pour saisir un nouveau reseau.
bool detectBadgeForReset() {
  unsigned long t0 = millis();
  while (millis() - t0 < WM_RESET_WINDOW_MS) {
    if (mfrc522.PICC_IsNewCardPresent() && mfrc522.PICC_ReadCardSerial()) {
      mfrc522.PICC_HaltA();
      return true;
    }
    delay(50);
  }
  return false;
}

// ===== Configuration WiFi au demarrage (WiFiManager) =====
void setupWifiPortal() {
  WiFiManager wm;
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

  bool ok = wm.autoConnect(WM_AP_NAME);

  if (ok) {
    Serial.printf("WIFI Connecte via WiFiManager. IP: %s | SSID: %s\n",
                  WiFi.localIP().toString().c_str(), WiFi.SSID().c_str());
    enterWifiState(WifiState::CONNECTED);
    startNtpSync();
  } else {
    Serial.println("WIFI Portail timeout sans configuration valide.");
    enterWifiState(WifiState::FAILED);
  }
}

// ===== Setup / Loop =====
void setup() {
  Serial.begin(115200);
  pinMode(LED_PIN, OUTPUT);
  digitalWrite(LED_PIN, LOW);
  delay(1000);

  Serial.println();
  Serial.println("=== DoliExpert Timeclock V1.8 ===");
  Serial.println("NFC + WiFiManager + LCD + NTP + Presence + Buzzer + HTTP Dolibarr");

  // ── Init SPI + RC522 ───────────────────────────────────────────────
  SPI.begin();
  mfrc522.PCD_Init();
  delay(50);
  byte v = mfrc522.PCD_ReadRegister(MFRC522::VersionReg);
  Serial.printf("Version firmware RC522: 0x%02X\n", v);
  Serial.println(v == 0x00 || v == 0xFF ? "ERREUR SPI" : "SPI OK.");

  // ── Init LCD ───────────────────────────────────────────────────────
  Wire.begin(21, 22);
  int lcdStatus = lcd.begin(LCD_COLS, LCD_ROWS);
  if (lcdStatus) Serial.printf("ERREUR init LCD (code %d)\n", lcdStatus);
  else           Serial.println("LCD 20x4 initialise.");

  // ── PIR + Buzzer ───────────────────────────────────────────────────
  pinMode(PIR_PIN, INPUT);
  lastPresenceTime = millis();
  pinMode(BUZZER_PIN, OUTPUT);
  digitalWrite(BUZZER_PIN, LOW);

  // ── Detection badge au boot = reset WiFi ───────────────────────────
  lcdPrintLine(0, "Demarrage...");
  lcdPrintLine(1, "--------------------");
  lcdPrintLine(2, "Badge = reset WiFi");
  lcdPrintLine(3, "3 sec restantes");

  if (detectBadgeForReset()) {
    Serial.println("WIFI Badge detecte au boot, reset de la configuration");
    lcdPrintLine(0, "Reset WiFi effectue");
    lcdPrintLine(1, "--------------------");
    lcdPrintLine(2, "Configuration");
    lcdPrintLine(3, "effacee, patientez");
    WiFiManager wmReset;
    wmReset.resetSettings();
    delay(2000);
  }

  // ── Configuration WiFi (portail si necessaire, sinon connexion) ────
  setupWifiPortal();

  // ── Pret a pointer ────────────────────────────────────────────────
  lcdShowIdle();

  Serial.println();
  Serial.println("Pret.");
  Serial.println();

  playBeeps(2);   // bip de demarrage : terminal pret
}

void loop() {
  handleNfc();
  handleWifi();
  handleNtp();
  handlePresence();
  handleBuzzer();

  if (nfcState == NfcState::IDLE && millis() - lastClockRefresh >= CLOCK_REFRESH_MS) {
    lastClockRefresh = millis();
    lcdPrintLine(0, "CM Services " + getTimeStr());
  }
}