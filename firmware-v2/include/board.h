#pragma once
//
// DoliPointage V2 — brochage et constantes matérielles
//
// Brochage validé sur le banc le 12/10/2026 avec le projet pointeuse-v2-diag.
// Ne pas modifier sans refaire le plan de câblage.
//
// GPIO À NE JAMAIS UTILISER sur l'ESP32-S3 N16R8 :
//   35, 36, 37  PSRAM octale        19, 20  USB natif (port de configuration)
//   0, 3, 45, 46  broches de démarrage     43, 44  UART0
//   38 / 48     LED RVB de la carte (selon la révision)
//
#include <stdint.h>

namespace pins {
// Écran ILI9488 + tactile XPT2046 : bus FSPI (SPI2), broches IOMUX
constexpr int TFT_SCK   = 12;
constexpr int TFT_MOSI  = 11;
constexpr int TFT_MISO  = 13;   // relié au T_OUT du tactile UNIQUEMENT (SDO de l'écran en l'air)
constexpr int TFT_CS    = 10;
constexpr int TFT_DC    = 9;
constexpr int TFT_RST   = 14;
constexpr int TFT_BL    = 21;   // rétroéclairage, PWM (transistor Q1 sur le module)
constexpr int TOUCH_CS  = 15;
constexpr int TOUCH_IRQ = 16;
// Lecteur PN532 : bus SPI3 dédié (micro-interrupteurs 1 = OFF, 2 = ON)
constexpr int NFC_SCK   = 4;
constexpr int NFC_MISO  = 5;
constexpr int NFC_MOSI  = 6;
constexpr int NFC_SS    = 7;
// Divers
constexpr int PIR       = 18;   // AM312 / HW-740 : entrée SANS pull-down (voir main.cpp)
constexpr int BUZZER    = 47;   // buzzer actif, état haut = son
// Mesure de l'alimentation du PN532 (ajout 17/10/2026) — ADC1 obligatoire
// (l'ADC2 est inutilisable quand le WiFi tourne). Pont diviseur
// 100 kΩ / 100 kΩ soudé CÔTÉ LECTEUR, entre sa broche VCC et sa broche GND,
// point milieu vers cette borne (+ 100 nF entre la borne et GND).
// Soudé au lecteur, il voit aussi un fil VCC coupé ou un mauvais contact.
// -1 = pont non monté : surveillance désactivée.
constexpr int NFC_VSENSE = -1;   // non monté (décision du 17/10/2026) ; 1 si on ajoute le pont
}  // namespace pins

// Pont diviseur de la mesure ci-dessus : (R_haut + R_bas) / R_bas
constexpr float    NFC_VSENSE_RATIO = 2.0f;
// Seuils sur la tension du PN532 (millivolts, 3 300 attendus)
constexpr uint16_t NFC_VCC_LOW_MV   = 3000;  // en dessous : alerte (journal + status)
constexpr uint16_t NFC_VCC_OFF_MV   = 2700;  // en dessous : lecteur non alimenté

// Fréquence SPI de l'écran. 10 MHz : obligatoire avec des fils dupont de
// 20 cm (à 40 MHz l'écran restait blanc). En boîtier, avec des fils courts,
// essayer 40000000.
constexpr uint32_t TFT_SPI_HZ = 10000000;

// Orientation : paysage 480 x 320. Mettre 3 si l'image est à l'envers une
// fois l'écran monté dans le boîtier.
constexpr uint8_t TFT_ROTATION = 1;

// Luminosité du rétroéclairage (0-255)
constexpr uint8_t BACKLIGHT_ON = 220;

// Calibration du tactile relevée le 12/10/2026 (écran KMRTM35018-SPI).
// Le tactile n'est pas encore utilisé par le firmware 3.0.
constexpr uint16_t TOUCH_CALIB[8] = {3766, 3793, 3706, 306, 349, 3752, 391, 320};
