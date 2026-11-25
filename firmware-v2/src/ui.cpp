#include "ui.h"

#include <Arduino.h>
#include <time.h>

#include "board.h"
#include "config.h"

// ---------------------------------------------------------------------------
// Configuration LovyanGFX : ILI9488 + XPT2046 sur le même bus FSPI.
// Reprise telle quelle du diagnostic validé le 12/10/2026.
// ---------------------------------------------------------------------------
class LGFX : public lgfx::LGFX_Device {
  lgfx::Panel_ILI9488 _panel;
  lgfx::Bus_SPI       _bus;
  lgfx::Light_PWM     _light;
  lgfx::Touch_XPT2046 _touch;

 public:
  LGFX() {
    {
      auto cfg = _bus.config();
      cfg.spi_host    = SPI2_HOST;
      cfg.spi_mode    = 0;
      cfg.freq_write  = TFT_SPI_HZ;
      cfg.freq_read   = 16000000;
      cfg.spi_3wire   = false;
      cfg.use_lock    = true;
      cfg.dma_channel = SPI_DMA_CH_AUTO;
      cfg.pin_sclk    = pins::TFT_SCK;
      cfg.pin_mosi    = pins::TFT_MOSI;
      cfg.pin_miso    = pins::TFT_MISO;
      cfg.pin_dc      = pins::TFT_DC;
      _bus.config(cfg);
      _panel.setBus(&_bus);
    }
    {
      auto cfg = _panel.config();
      cfg.pin_cs           = pins::TFT_CS;
      cfg.pin_rst          = pins::TFT_RST;
      cfg.pin_busy         = -1;
      cfg.panel_width      = 320;
      cfg.panel_height     = 480;
      cfg.offset_x         = 0;
      cfg.offset_y         = 0;
      cfg.offset_rotation  = 0;
      cfg.dummy_read_pixel = 8;
      cfg.dummy_read_bits  = 1;
      cfg.readable         = false;   // SDO de l'ILI9488 volontairement non câblé
      cfg.invert           = false;
      cfg.rgb_order        = false;
      cfg.dlen_16bit       = false;
      cfg.bus_shared       = true;    // partagé avec le tactile
      _panel.config(cfg);
    }
    {
      auto cfg = _light.config();
      cfg.pin_bl      = pins::TFT_BL;
      cfg.invert      = false;
      cfg.freq        = 44100;
      cfg.pwm_channel = 7;
      _light.config(cfg);
      _panel.setLight(&_light);
    }
    {
      auto cfg = _touch.config();
      cfg.x_min           = 300;
      cfg.x_max           = 3900;
      cfg.y_min           = 300;
      cfg.y_max           = 3900;
      cfg.pin_int         = pins::TOUCH_IRQ;
      cfg.bus_shared      = true;
      cfg.offset_rotation = 0;
      cfg.spi_host        = SPI2_HOST;
      cfg.freq            = 1000000;
      cfg.pin_sclk        = pins::TFT_SCK;
      cfg.pin_mosi        = pins::TFT_MOSI;
      cfg.pin_miso        = pins::TFT_MISO;
      cfg.pin_cs          = pins::TOUCH_CS;
      _touch.config(cfg);
      _panel.setTouch(&_touch);
    }
    setPanel(&_panel);
  }
};

namespace ui {

static LGFX s_lcd;
static lgfx::LGFX_Sprite s_canvas(&s_lcd);   // écran complet 480 x 320
static lgfx::LGFX_Sprite s_clock(&s_lcd);    // HH:MM
static lgfx::LGFX_Sprite s_secs(&s_lcd);     // secondes
static lgfx::LGFX_Sprite s_header(&s_lcd);   // bandeau
static lgfx::LGFX_Sprite s_prog(&s_lcd);     // barre de progression
static bool s_ok = false;
static bool s_backlight = true;

enum class Screen : uint8_t { NONE, IDLE, OTHER };
static Screen s_screen    = Screen::NONE;
static Net    s_net       = Net::CONNECTING;
static bool   s_timeValid = false;
static int    s_lastH = -1, s_lastM = -1, s_lastS = -1, s_lastYday = -1;

// Crée un sprite 16 bits en PSRAM. La PSRAM est indispensable : l'écran
// complet à lui seul occupe 300 Ko.
static bool makeSprite(lgfx::LGFX_Sprite& s, int w, int h) {
  s.setColorDepth(16);
  s.setPsram(true);
  return s.createSprite(w, h) != nullptr;
}

bool begin() {
  s_lcd.init();
  s_lcd.setRotation(TFT_ROTATION);
  s_lcd.setBrightness(BACKLIGHT_ON);
  s_lcd.setTouchCalibrate(const_cast<uint16_t*>(TOUCH_CALIB));
  s_lcd.fillScreen(TFT_BLACK);
  s_backlight = true;

  uidraw::initFonts();
  uidraw::Rect c = uidraw::clockRect();
  uidraw::Rect s = uidraw::secondsRect();
  uidraw::Rect h = uidraw::headerRect();
  uidraw::Rect p = uidraw::progressRect();
  s_ok = makeSprite(s_canvas, uidraw::W, uidraw::H) && makeSprite(s_clock, c.w, c.h) &&
         makeSprite(s_secs, s.w, s.h) && makeSprite(s_header, h.w, h.h) &&
         makeSprite(s_prog, p.w, p.h);
  if (!s_ok) {
    Serial.println("UI   ERREUR : sprites impossibles (PSRAM absente ?) - ecran inactif");
    s_lcd.fillScreen(TFT_RED);
  }
  return s_ok;
}

void setBacklight(bool on) {
  if (on == s_backlight) return;
  s_lcd.setBrightness(on ? BACKLIGHT_ON : 0);
  s_backlight = on;
}
bool backlightOn() { return s_backlight; }

static void pushCanvas() { s_canvas.pushSprite(0, 0); }

void showMessage(Tone tone, Icon icon, const char* title, const char* line1,
                 const char* line2, const char* footer, int progress) {
  if (!s_ok) return;
  uidraw::message(s_canvas, {tone, icon, title, line1, line2, footer, progress});
  pushCanvas();
  s_screen = Screen::OTHER;
}

void updateProgress(Tone tone, int pct) {
  if (!s_ok || s_screen != Screen::OTHER) return;
  uidraw::Rect r = uidraw::progressRect();
  uidraw::progress(s_prog, r.x, r.y, tone, pct);
  s_prog.pushSprite(r.x, r.y);
}

void showResult(Tone tone, Icon icon, const char* title, const char* line1,
                const char* big, const char* line2) {
  if (!s_ok) return;
  uidraw::result(s_canvas, {tone, icon, title, line1, big, line2});
  pushCanvas();
  s_screen = Screen::OTHER;
}

// --------------------------------------------------------------- accueil
static const char* const JOURS[] = {"Dimanche", "Lundi", "Mardi", "Mercredi",
                                    "Jeudi", "Vendredi", "Samedi"};
static const char* const MOIS[]  = {"janvier", "f\xC3\xA9vrier", "mars", "avril", "mai", "juin",
                                    "juillet", "ao\xC3\xBBt", "septembre", "octobre",
                                    "novembre", "d\xC3\xA9" "cembre"};

static bool readClock(struct tm& t) {
  return s_timeValid && getLocalTime(&t, 0);
}

void showIdle() {
  if (!s_ok) return;
  struct tm t = {};
  bool valid = readClock(t);
  char date[48] = "";
  if (valid) {
    snprintf(date, sizeof(date), "%s %d %s %d", JOURS[t.tm_wday % 7], t.tm_mday,
             MOIS[t.tm_mon % 12], t.tm_year + 1900);
  }
  const Config& cfg = cfgstore::get();
  uidraw::idle(s_canvas, {cfg.siteName, cfg.msgPrompt, s_net, valid,
                          t.tm_hour, t.tm_min, t.tm_sec, date});
  pushCanvas();
  s_screen    = Screen::IDLE;
  s_lastH     = valid ? t.tm_hour : -1;
  s_lastM     = valid ? t.tm_min : -1;
  s_lastS     = valid ? t.tm_sec : -1;
  s_lastYday  = valid ? t.tm_yday : -1;
}

void tick() {
  if (!s_ok || s_screen != Screen::IDLE) return;
  struct tm t;
  if (!readClock(t)) return;
  if (t.tm_yday != s_lastYday) { showIdle(); return; }   // minuit : la date change
  if (t.tm_hour != s_lastH || t.tm_min != s_lastM) {
    uidraw::Rect r = uidraw::clockRect();
    uidraw::clock(s_clock, r.x, r.y, true, t.tm_hour, t.tm_min);
    s_clock.pushSprite(r.x, r.y);
    s_lastH = t.tm_hour;
    s_lastM = t.tm_min;
  }
  if (t.tm_sec != s_lastS) {
    uidraw::Rect r = uidraw::secondsRect();
    uidraw::seconds(s_secs, r.x, r.y, true, t.tm_sec);
    s_secs.pushSprite(r.x, r.y);
    s_lastS = t.tm_sec;
  }
}

void setNet(Net n) {
  if (n == s_net) return;
  s_net = n;
  if (!s_ok || s_screen != Screen::IDLE) return;
  uidraw::Rect r = uidraw::headerRect();
  uidraw::header(s_header, r.x, r.y, cfgstore::get().siteName, n);
  s_header.pushSprite(r.x, r.y);
}

void setTimeValid(bool valid) {
  if (valid == s_timeValid) return;
  s_timeValid = valid;
  if (s_screen == Screen::IDLE) showIdle();   // l'horloge et la date apparaissent
}

}  // namespace ui
