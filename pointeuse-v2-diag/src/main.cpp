/*
 * Pointeuse V2 — étape 0 : diagnostic matériel (12/10/2026)
 *
 * Vérifie, dans l'ordre : puce + flash + PSRAM, écran ILI9488, tactile XPT2046,
 * lecteur PN532 sur bus SPI dédié, PIR, buzzer.
 * Aucun réseau, aucune configuration : uniquement le matériel.
 *
 * Tout ce qui s'affiche à l'écran part aussi sur le moniteur série (115200).
 */
#include <Arduino.h>
#include <SPI.h>
#include <Adafruit_PN532.h>
#include "esp_flash.h"

#define LGFX_USE_V1
#include <LovyanGFX.hpp>

// ---------------------------------------------------------------------------
// Brochage V2 — proposition du 12/10/2026, à figer après ce diagnostic
// ---------------------------------------------------------------------------
// Écran + tactile : bus FSPI (SPI2), broches IOMUX -> 40 MHz possibles
#define PIN_TFT_SCK    12
#define PIN_TFT_MOSI   11
#define PIN_TFT_MISO   13   // relié au T_OUT (= T_DO) du tactile SEULEMENT (SDO écran NON câblé)
#define PIN_TFT_CS     10
#define PIN_TFT_DC      9
#define PIN_TFT_RST    14
#define PIN_TFT_LED    21   // rétroéclairage, PWM
#define PIN_TOUCH_CS   15
#define PIN_TOUCH_IRQ  16
// Lecteur PN532 : bus SPI3 dédié, rien d'autre dessus
#define PIN_NFC_SCK     4
#define PIN_NFC_MISO    5
#define PIN_NFC_MOSI    6
#define PIN_NFC_SS      7
// Divers
#define PIN_PIR        18
#define PIN_BUZZER     47

// Couleurs RGB565
static constexpr uint16_t C_NOIR  = 0x0000;
static constexpr uint16_t C_BLANC = 0xFFFF;
static constexpr uint16_t C_ROUGE = 0xF800;
static constexpr uint16_t C_VERT  = 0x07E0;
static constexpr uint16_t C_BLEU  = 0x001F;
static constexpr uint16_t C_JAUNE = 0xFFE0;
static constexpr uint16_t C_CYAN  = 0x07FF;
static constexpr uint16_t C_GRIS  = 0x7BEF;

// ---------------------------------------------------------------------------
// Configuration LovyanGFX : ILI9488 + XPT2046 sur le même bus FSPI
// ---------------------------------------------------------------------------
class LGFX : public lgfx::LGFX_Device {
  lgfx::Panel_ILI9488  _panel;
  lgfx::Bus_SPI        _bus;
  lgfx::Light_PWM      _light;
  lgfx::Touch_XPT2046  _touch;

public:
  LGFX() {
    {
      auto cfg = _bus.config();
      cfg.spi_host    = SPI2_HOST;
      cfg.spi_mode    = 0;
      cfg.freq_write  = 10000000;   // 10 MHz : prudent avec des fils dupont (40 MHz une fois en boîtier)
      cfg.freq_read   = 16000000;
      cfg.spi_3wire   = false;
      cfg.use_lock    = true;
      cfg.dma_channel = SPI_DMA_CH_AUTO;
      cfg.pin_sclk    = PIN_TFT_SCK;
      cfg.pin_mosi    = PIN_TFT_MOSI;
      cfg.pin_miso    = PIN_TFT_MISO;
      cfg.pin_dc      = PIN_TFT_DC;
      _bus.config(cfg);
      _panel.setBus(&_bus);
    }
    {
      auto cfg = _panel.config();
      cfg.pin_cs           = PIN_TFT_CS;
      cfg.pin_rst          = PIN_TFT_RST;
      cfg.pin_busy         = -1;
      cfg.panel_width      = 320;
      cfg.panel_height     = 480;
      cfg.offset_x         = 0;
      cfg.offset_y         = 0;
      cfg.offset_rotation  = 0;
      cfg.dummy_read_pixel = 8;
      cfg.dummy_read_bits  = 1;
      cfg.readable         = false;  // SDO de l'ILI9488 volontairement non câblé
      cfg.invert           = false;
      cfg.rgb_order        = false;  // si le rouge s'affiche bleu : passer à true
      cfg.dlen_16bit       = false;
      cfg.bus_shared       = true;   // partagé avec le tactile
      _panel.config(cfg);
    }
    {
      auto cfg = _light.config();
      cfg.pin_bl      = PIN_TFT_LED;
      cfg.invert      = false;
      cfg.freq        = 44100;
      cfg.pwm_channel = 7;
      _light.config(cfg);
      _panel.setLight(&_light);
    }
    {
      auto cfg = _touch.config();
      // Plage brute typique d'un XPT2046 ; affinée après lecture des valeurs brutes
      cfg.x_min           = 300;
      cfg.x_max           = 3900;
      cfg.y_min           = 300;
      cfg.y_max           = 3900;
      cfg.pin_int         = PIN_TOUCH_IRQ;
      cfg.bus_shared      = true;
      cfg.offset_rotation = 0;
      cfg.spi_host        = SPI2_HOST;
      cfg.freq            = 1000000;
      cfg.pin_sclk        = PIN_TFT_SCK;
      cfg.pin_mosi        = PIN_TFT_MOSI;
      cfg.pin_miso        = PIN_TFT_MISO;
      cfg.pin_cs          = PIN_TOUCH_CS;
      _touch.config(cfg);
      _panel.setTouch(&_touch);
    }
    setPanel(&_panel);
  }
};

static LGFX lcd;
static SPIClass spiNfc(HSPI);                       // SPI3 sur ESP32-S3
static Adafruit_PN532 nfc(PIN_NFC_SS, &spiNfc);

// ---------------------------------------------------------------------------
// État
// ---------------------------------------------------------------------------
static bool     nfcOk         = false;
static uint32_t nfcVersion    = 0;
static uint32_t nbLectures    = 0;
static uint32_t nbEchecsNfc   = 0;
static uint32_t nbReinitNfc   = 0;
static uint8_t  dernierUid[7] = {0};
static uint8_t  dernierLen    = 0;
static uint32_t dernierBadge  = 0;
static int      dernierPir    = -1;

static const int Y_TOUCH = 300;   // zone de dessin tactile, en bas de l'écran

// ---------------------------------------------------------------------------
// Affichage
// ---------------------------------------------------------------------------
static void ligne(int row, const char *texte, uint16_t couleur = C_BLANC) {
  int y = 50 + row * 28;
  lcd.fillRect(0, y, lcd.width(), 26, C_NOIR);
  lcd.setTextColor(couleur, C_NOIR);
  lcd.setCursor(8, y + 5);
  lcd.print(texte);
  Serial.printf("[DIAG] %s\n", texte);
}

static void dessinerZoneTactile() {
  lcd.fillRect(0, Y_TOUCH, lcd.width(), lcd.height() - Y_TOUCH, C_NOIR);
  lcd.drawRect(4, Y_TOUCH, lcd.width() - 8, lcd.height() - Y_TOUCH - 4, C_GRIS);
  lcd.setTextColor(C_GRIS, C_NOIR);
  lcd.setCursor(12, Y_TOUCH + 8);
  lcd.print("Zone tactile");
}

static void titre() {
  lcd.fillRect(0, 0, lcd.width(), 40, C_BLEU);
  lcd.setTextColor(C_BLANC, C_BLEU);
  lcd.setCursor(8, 12);
  lcd.print("POINTEUSE V2 - DIAG");
}

static void beep(int ms) {
  digitalWrite(PIN_BUZZER, HIGH);
  delay(ms);
  digitalWrite(PIN_BUZZER, LOW);
}

static void afficherCompteurs() {
  char buf[64];
  snprintf(buf, sizeof buf, "Lus:%lu Ech:%lu Reinit:%lu",
           (unsigned long)nbLectures, (unsigned long)nbEchecsNfc,
           (unsigned long)nbReinitNfc);
  ligne(6, buf, C_CYAN);
}

// ---------------------------------------------------------------------------
// PN532
// ---------------------------------------------------------------------------
static bool nfcInit() {
  nfc.begin();
  uint32_t v = nfc.getFirmwareVersion();
  if (!v) return false;
  nfcVersion = v;
  nfc.SAMConfig();
  // Nombre d'essais limité : sans badge, la lecture rend la main rapidement
  nfc.setPassiveActivationRetries(0x10);
  return true;
}

static void afficherEtatNfc() {
  char buf[64];
  if (nfcOk) {
    snprintf(buf, sizeof buf, "PN532: puce %02X v%u.%u OK",
             (unsigned)((nfcVersion >> 24) & 0xFF),
             (unsigned)((nfcVersion >> 16) & 0xFF),
             (unsigned)((nfcVersion >> 8) & 0xFF));
    ligne(3, buf, C_VERT);
  } else {
    ligne(3, "PN532: AUCUNE REPONSE", C_ROUGE);
  }
}

// ---------------------------------------------------------------------------
// setup
// ---------------------------------------------------------------------------
void setup() {
  Serial.begin(115200);
  // USB natif : la liaison se recrée à chaque reset, on laisse 3 s au moniteur
  // pour se reconnecter avant d'écrire, sinon les premières lignes sont perdues.
  uint32_t t0 = millis();
  while (!Serial && millis() - t0 < 3000) delay(10);
  delay(200);
  Serial.println();
  Serial.println("[DIAG] Pointeuse V2 - etape 0 - diagnostic materiel");

  pinMode(PIN_BUZZER, OUTPUT);
  digitalWrite(PIN_BUZZER, LOW);
  // Pas de pull-down : la sortie du HW-740 passe par une résistance série, le
  // pull-down interne (~45 kΩ) la ramenait sur le seuil de lecture -> rafales.
  // L'AM312 a une sortie push-pull, elle tient seule le niveau bas.
  pinMode(PIN_PIR, INPUT);

  // --- Écran : test des couleurs primaires ---
  lcd.init();
  lcd.setRotation(0);                 // portrait 320 x 480
  lcd.setBrightness(200);
  lcd.setTextSize(2);
  Serial.println("[DIAG] Ecran : ROUGE, VERT, BLEU attendus dans cet ordre");
  lcd.fillScreen(C_ROUGE); delay(500);
  lcd.fillScreen(C_VERT);  delay(500);
  lcd.fillScreen(C_BLEU);  delay(500);
  lcd.fillScreen(C_NOIR);

  // --- Calibration tactile ---
  // Valeurs relevées le 12/10/2026 (écran KMRTM35018-SPI, portrait, rotation 0).
  // Pour recalibrer : toucher l'écran pendant l'affichage des couleurs.
  static uint16_t calib[8] = {3766, 3793, 3706, 306, 349, 3752, 391, 320};
  int32_t tx0, ty0;
  if (lcd.getTouchRaw(&tx0, &ty0)) {
    lcd.fillScreen(C_NOIR);
    lcd.setTextColor(C_BLANC, C_NOIR);
    lcd.setCursor(20, 200); lcd.print("CALIBRATION TACTILE");
    lcd.setCursor(20, 230); lcd.print("Touchez chaque fleche");
    delay(800);
    lcd.calibrateTouch(calib, C_JAUNE, C_NOIR, 20);
    Serial.printf("[DIAG] CALIB = {%u, %u, %u, %u, %u, %u, %u, %u}\n",
                  calib[0], calib[1], calib[2], calib[3],
                  calib[4], calib[5], calib[6], calib[7]);
  }
  lcd.setTouchCalibrate(calib);
  lcd.fillScreen(C_NOIR);
  titre();

  // --- Puce, flash, PSRAM ---
  char buf[64];
  snprintf(buf, sizeof buf, "Puce: %s rev %d", ESP.getChipModel(),
           (int)ESP.getChipRevision());
  ligne(0, buf);

  uint32_t jedec = 0;
  esp_flash_read_id(NULL, &jedec);
  uint8_t cap = jedec & 0xFF;          // octet de capacité JEDEC (0x18 = 16 Mo)
  if (cap >= 0x14 && cap <= 0x1A) {
    snprintf(buf, sizeof buf, "Flash: %lu Mo (id %06lX)",
             (unsigned long)((1UL << cap) >> 20), (unsigned long)jedec);
    ligne(1, buf, cap == 0x18 ? C_VERT : C_JAUNE);
  } else {
    snprintf(buf, sizeof buf, "Flash: id illisible %06lX", (unsigned long)jedec);
    ligne(1, buf, C_JAUNE);
  }

  if (psramFound()) {
    snprintf(buf, sizeof buf, "PSRAM: %lu Mo OK",
             (unsigned long)(ESP.getPsramSize() >> 20));
    ligne(2, buf, ESP.getPsramSize() >= (7UL << 20) ? C_VERT : C_JAUNE);
  } else {
    ligne(2, "PSRAM: ABSENTE", C_ROUGE);
  }

  // --- PN532 sur SPI3 ---
  // Essai 1 : câblage du plan (MISO=5, MOSI=6)
  spiNfc.begin(PIN_NFC_SCK, PIN_NFC_MISO, PIN_NFC_MOSI, PIN_NFC_SS);
  nfcOk = nfcInit();
  if (nfcOk) {
    Serial.println("[DIAG] PN532 : cablage SPI conforme au plan");
  } else {
    // Essai 2 : MISO et MOSI inversés, l'erreur de câblage la plus fréquente
    Serial.println("[DIAG] PN532 : essai avec MISO/MOSI inverses...");
    spiNfc.end();
    spiNfc.begin(PIN_NFC_SCK, PIN_NFC_MOSI, PIN_NFC_MISO, PIN_NFC_SS);
    nfcOk = nfcInit();
    if (nfcOk) {
      Serial.println("[DIAG] >>> PN532 REPOND AVEC MISO/MOSI INVERSES : croiser les fils 5 et 6");
    } else {
      Serial.println("[DIAG] PN532 muet dans les deux sens : verifier SCK (4) et SS (7)");
      spiNfc.end();
      spiNfc.begin(PIN_NFC_SCK, PIN_NFC_MISO, PIN_NFC_MOSI, PIN_NFC_SS);
    }
  }
  afficherEtatNfc();

  ligne(4, "Badge: presente un badge", C_GRIS);
  ligne(5, "PIR: ...");
  afficherCompteurs();
  ligne(7, "Tactile brut: -");
  dessinerZoneTactile();

  beep(80);
  Serial.println("[DIAG] Pret. Touche le titre pour effacer la zone tactile.");
}

// ---------------------------------------------------------------------------
// loop
// ---------------------------------------------------------------------------
void loop() {
  uint32_t now = millis();

  // --- Surveillance du PN532 toutes les 10 s ---
  static uint32_t dernierControle = 0;
  if (now - dernierControle >= 10000) {
    dernierControle = now;
    uint32_t v = nfc.getFirmwareVersion();
    if (v) {
      if (!nfcOk) { nfcOk = true; nfcVersion = v; afficherEtatNfc(); }
    } else {
      nbEchecsNfc++;
      nbReinitNfc++;
      Serial.println("[DIAG] PN532 muet -> reinitialisation");
      nfcOk = nfcInit();
      afficherEtatNfc();
      afficherCompteurs();
    }
  }

  // --- Lecture de badge toutes les 120 ms ---
  static uint32_t derniereLecture = 0;
  if (nfcOk && now - derniereLecture >= 120) {
    derniereLecture = now;
    uint8_t uid[7] = {0};
    uint8_t len = 0;
    if (nfc.readPassiveTargetID(PN532_MIFARE_ISO14443A, uid, &len, 100)) {
      bool memeBadge = (len == dernierLen) && memcmp(uid, dernierUid, len) == 0;
      if (!memeBadge || millis() - dernierBadge > 2000) {
        char hex[24] = {0};
        for (uint8_t i = 0; i < len && i < 7; i++) {
          snprintf(hex + i * 2, 3, "%02X", uid[i]);
        }
        char buf[64];
        snprintf(buf, sizeof buf, "Badge: %s", hex);
        ligne(4, buf, C_VERT);
        nbLectures++;
        afficherCompteurs();
        beep(80);
        memcpy(dernierUid, uid, len);
        dernierLen = len;
      }
      dernierBadge = millis();
    }
  }

  // --- PIR ---
  // Un AM312 tient sa sortie ~2 s : plus de 3 fronts/s = signal parasite
  static uint32_t fronts = 0, fenetrePir = 0;
  static int etatAffiche = -1;
  int pir = digitalRead(PIN_PIR);
  if (pir != dernierPir) { dernierPir = pir; fronts++; }
  if (now - fenetrePir >= 1000) {
    fenetrePir = now;
    if (fronts > 3) {
      char buf[64];
      snprintf(buf, sizeof buf, "PIR: INSTABLE %lu fronts/s", (unsigned long)fronts);
      ligne(5, buf, C_ROUGE);
      etatAffiche = -1;
    } else if (dernierPir != etatAffiche) {
      etatAffiche = dernierPir;
      ligne(5, dernierPir ? "PIR: MOUVEMENT" : "PIR: repos",
            dernierPir ? C_JAUNE : C_BLANC);
    }
    fronts = 0;
  }

  // --- Tactile ---
  static uint32_t dernierBrut = 0;
  int32_t tx, ty;
  if (lcd.getTouch(&tx, &ty)) {
    if (ty < 40) {
      dessinerZoneTactile();
    } else if (ty >= Y_TOUCH + 4) {
      lcd.fillCircle(tx, ty, 3, C_JAUNE);
    }
    if (now - dernierBrut >= 150) {
      dernierBrut = now;
      int32_t rx, ry;
      if (lcd.getTouchRaw(&rx, &ry)) {
        char buf[64];
        snprintf(buf, sizeof buf, "Brut:%ld,%ld Ecr:%ld,%ld",
                 (long)rx, (long)ry, (long)tx, (long)ty);
        ligne(7, buf);
      }
    }
  }
}
