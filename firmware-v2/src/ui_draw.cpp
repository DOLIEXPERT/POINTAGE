#include "ui_draw.h"

#include <math.h>
#include <stdio.h>
#include <string.h>

#include "fonts/font_body.h"
#include "fonts/font_clock.h"
#include "fonts/font_small.h"
#include "fonts/font_title.h"

namespace uidraw {

// ------------------------------------------------------------------ palette
// Thème sombre : bon contraste sous l'éclairage d'un atelier, et un fond
// sombre fatigue moins la dalle et l'œil qu'un fond blanc permanent.
namespace col {
constexpr uint32_t BG      = 0x0B1220;   // fond
constexpr uint32_t SURFACE = 0x18233A;   // cartes, pastilles
constexpr uint32_t LINE    = 0x1F2B44;   // séparateurs
constexpr uint32_t TEXT    = 0xF1F5F9;   // texte principal
constexpr uint32_t MUTED   = 0x94A3B8;   // texte secondaire
constexpr uint32_t WHITE   = 0xFFFFFF;
}  // namespace col

struct ToneColors { uint32_t bg, accent, light; };
static ToneColors toneColors(Tone t) {
  switch (t) {
    case Tone::OK:   return {0x072A1D, 0x22C55E, 0xBBF7D0};
    case Tone::WARN: return {0x2C2007, 0xF59E0B, 0xFDE68A};
    case Tone::ERR:  return {0x2E0D0F, 0xEF4444, 0xFECACA};
    case Tone::INFO: default:
                     return {0x0A2236, 0x38BDF8, 0xBAE6FD};
  }
}

// ------------------------------------------------------------------ polices
// Les polices VLW sont chargées une fois depuis la flash ; chaque surface
// pointe ensuite dessus avec setFont(), sans recharger quoi que ce soit.
static lgfx::PointerWrapper s_wrap[4];
static lgfx::VLWfont        s_font[4];
static bool                 s_fontsReady = false;
enum FontId { F_CLOCK = 0, F_TITLE, F_BODY, F_SMALL };

void initFonts() {
  if (s_fontsReady) return;
  const uint8_t* data[4] = {FONT_CLOCK, FONT_TITLE, FONT_BODY, FONT_SMALL};
  const uint32_t size[4] = {sizeof(FONT_CLOCK), sizeof(FONT_TITLE), sizeof(FONT_BODY), sizeof(FONT_SMALL)};
  for (int i = 0; i < 4; i++) {
    s_wrap[i].set(data[i], size[i]);
    s_font[i].loadFont(&s_wrap[i]);
  }
  s_fontsReady = true;
}
static const lgfx::IFont* font(FontId id) { return &s_font[id]; }

// Texte centré horizontalement, centré verticalement sur y. Si le texte
// dépasse maxW, on essaie la police plus petite proposée, puis on tronque
// avec « … ».
static void textCentered(lgfx::LovyanGFX& g, const char* s, int cx, int cy, FontId f,
                         uint32_t color, int maxW, FontId fallback) {
  if (!s || !*s) return;
  FontId use = f;
  if (g.textWidth(s, font(f)) > maxW) use = fallback;
  g.setFont(font(use));
  g.setTextColor(color);
  g.setTextDatum(textdatum_t::middle_center);
  if (g.textWidth(s) <= maxW) { g.drawString(s, cx, cy); return; }
  // Troncature caractère par caractère (UTF-8) jusqu'à ce que « … » tienne
  char buf[96];
  size_t n = strlen(s);
  if (n > sizeof(buf) - 4) n = sizeof(buf) - 4;
  memcpy(buf, s, n);
  while (n > 0) {
    do { n--; } while (n > 0 && ((uint8_t)buf[n] & 0xC0) == 0x80);   // recule d'un caractère
    size_t k = n;
    while (k > 0 && buf[k - 1] == ' ') k--;                           // pas d'espace avant « … »
    memcpy(buf + k, "\xE2\x80\xA6", 4);                               // … + NUL
    if (g.textWidth(buf) <= maxW) break;
  }
  g.drawString(buf, cx, cy);
}

// ------------------------------------------------------------- pictogrammes
static void drawIcon(lgfx::LovyanGFX& g, Icon icon, int cx, int cy, int r, uint32_t disc, uint32_t ink) {
  g.fillSmoothCircle(cx, cy, r, disc);
  const float w = r * 0.13f;   // demi-épaisseur des traits
  switch (icon) {
    case Icon::CHECK:
      g.drawWideLine(cx - r * 0.42f, cy + r * 0.02f, cx - r * 0.12f, cy + r * 0.32f, w, ink);
      g.drawWideLine(cx - r * 0.12f, cy + r * 0.32f, cx + r * 0.45f, cy - r * 0.30f, w, ink);
      break;
    case Icon::CROSS:
      g.drawWideLine(cx - r * 0.32f, cy - r * 0.32f, cx + r * 0.32f, cy + r * 0.32f, w, ink);
      g.drawWideLine(cx - r * 0.32f, cy + r * 0.32f, cx + r * 0.32f, cy - r * 0.32f, w, ink);
      break;
    case Icon::ALERT:
      g.drawWideLine(cx, cy - r * 0.45f, cx, cy + r * 0.12f, w, ink);
      g.fillSmoothCircle(cx, cy + r * 0.42f, (int)(w * 1.25f), ink);
      break;
    case Icon::CLOCK: {
      int rr = (int)(r * 0.58f);
      g.fillSmoothCircle(cx, cy, rr, ink);
      g.fillSmoothCircle(cx, cy, rr - (int)(w * 1.6f), disc);
      g.drawWideLine(cx, cy, cx, cy - rr * 0.6f, w * 0.8f, ink);
      g.drawWideLine(cx, cy, cx + rr * 0.45f, cy + rr * 0.2f, w * 0.8f, ink);
      break;
    }
    case Icon::WIFI:
    case Icon::WIFI_OFF: {
      int by = cy + (int)(r * 0.36f);
      for (int i = 0; i < 3; i++) {
        int ro = (int)(r * (0.34f + 0.24f * i));
        g.fillArc(cx, by, ro, ro - (int)(w * 1.1f), 225, 315, ink);
      }
      g.fillSmoothCircle(cx, by - (int)(w * 0.4f), (int)(w * 1.1f), ink);
      if (icon == Icon::WIFI_OFF) {
        g.drawWideLine(cx - r * 0.48f, cy - r * 0.42f, cx + r * 0.48f, cy + r * 0.48f, w * 1.6f, disc);
        g.drawWideLine(cx - r * 0.48f, cy - r * 0.42f, cx + r * 0.48f, cy + r * 0.48f, w * 0.75f, ink);
      }
      break;
    }
    case Icon::DOTS:
      for (int i = -1; i <= 1; i++) g.fillSmoothCircle(cx + i * (int)(r * 0.36f), cy, (int)(w * 1.3f), ink);
      break;
    case Icon::NFC: {
      // Symbole « sans contact » : trois ondes qui partent vers la droite
      int ox = cx - (int)(r * 0.42f);
      g.fillSmoothCircle(ox, cy, (int)(w * 1.0f), ink);
      for (int i = 0; i < 3; i++) {
        int ro = (int)(r * (0.34f + 0.24f * i));
        g.fillArc(ox, cy, ro, ro - (int)(w * 1.1f), -50, 50, ink);
      }
      break;
    }
    case Icon::REBOOT: {
      int rr = (int)(r * 0.48f);
      g.fillArc(cx, cy, rr, rr - (int)(w * 1.6f), -60, 240, ink);
      // pointe de flèche au bout de l'arc (angle -60°)
      float a = -60.0f * 3.14159265f / 180.0f;
      int ax = cx + (int)(cosf(a) * (rr - w * 0.8f));
      int ay = cy + (int)(sinf(a) * (rr - w * 0.8f));
      g.fillTriangle(ax - (int)(w * 2.4f), ay - (int)(w * 0.4f), ax + (int)(w * 1.6f), ay - (int)(w * 2.4f),
                     ax + (int)(w * 1.2f), ay + (int)(w * 2.2f), ink);
      break;
    }
  }
}

// ------------------------------------------------------------------ accueil
// Disposition :  bandeau 0-52 · horloge · date · carte « Présentez votre badge »
static constexpr int HEADER_H   = 52;
static constexpr int CLOCK_BASE = 172;   // ligne de base des chiffres de l'horloge
static constexpr int SEC_GAP    = 10;    // espace horloge -> secondes
static constexpr int DATE_Y     = 206;
static constexpr int CARD_X = 20, CARD_Y = 234, CARD_W = W - 40, CARD_H = 70;

// Largeurs mesurées une fois (chiffres tabulaires : largeur constante)
static int s_clockW = 0, s_secW = 0, s_clockTop = 0, s_clockH = 0;  // s_clockH : voir measure()
static void measure() {
  if (s_clockW) return;
  lgfx::LGFX_Sprite probe;   // surface vide : sert seulement à mesurer
  probe.setFont(font(F_CLOCK));
  s_clockW = probe.textWidth("00:00");
  // Hauteur des chiffres au-dessus de la ligne de base : 0,727 em pour Inter
  // Display (132 px -> 96 px), plus une marge. Ne pas utiliser fontHeight(),
  // qui inclut la place des jambages (p, q) absents de l'horloge.
  s_clockH   = 102;
  s_clockTop = CLOCK_BASE - s_clockH;
  probe.setFont(font(F_BODY));
  s_secW = probe.textWidth("00") + 4;
}

Rect clockRect() {
  measure();
  int total = s_clockW + SEC_GAP + s_secW;
  int x = (W - total) / 2;
  return {x - 4, s_clockTop, s_clockW + 8, CLOCK_BASE + 12 - s_clockTop};
}
Rect secondsRect() {
  measure();
  Rect c = clockRect();
  return {c.x + c.w - 4 + SEC_GAP - 2, CLOCK_BASE - 40, s_secW + 4, 48};
}
Rect headerRect() { return {0, 0, W, HEADER_H}; }

void clock(lgfx::LovyanGFX& g, int ox, int oy, bool valid, int hh, int mm) {
  Rect r = clockRect();
  g.fillRect(r.x - ox, r.y - oy, r.w, r.h, col::BG);
  char buf[8];
  if (valid) snprintf(buf, sizeof(buf), "%02d:%02d", hh, mm);
  else       strcpy(buf, "--:--");
  g.setFont(font(F_CLOCK));
  g.setTextColor(valid ? col::TEXT : col::MUTED);
  g.setTextDatum(textdatum_t::baseline_left);
  g.drawString(buf, r.x + 4 - ox, CLOCK_BASE - oy);
}

void seconds(lgfx::LovyanGFX& g, int ox, int oy, bool valid, int ss) {
  Rect r = secondsRect();
  g.fillRect(r.x - ox, r.y - oy, r.w, r.h, col::BG);
  if (!valid) return;
  char buf[4];
  snprintf(buf, sizeof(buf), "%02d", ss);
  g.setFont(font(F_BODY));
  g.setTextColor(col::MUTED);
  g.setTextDatum(textdatum_t::baseline_left);
  g.drawString(buf, r.x + 2 - ox, CLOCK_BASE - oy);
}

void header(lgfx::LovyanGFX& g, int ox, int oy, const char* site, Net net) {
  g.fillRect(0 - ox, 0 - oy, W, HEADER_H, col::BG);
  g.fillRect(0 - ox, HEADER_H - 1 - oy, W, 1, col::LINE);

  // Pastille réseau, alignée à droite
  const char* label;
  uint32_t dot;
  switch (net) {
    case Net::ONLINE:     label = "En ligne";        dot = 0x22C55E; break;
    case Net::CONNECTING: label = "Connexion\xE2\x80\xA6"; dot = 0xF59E0B; break;
    case Net::PORTAL:     label = "Config. WiFi";    dot = 0x38BDF8; break;
    case Net::OFFLINE: default:
                          label = "Hors ligne";      dot = 0xEF4444; break;
  }
  g.setFont(font(F_SMALL));
  int tw = g.textWidth(label);
  int pw = tw + 40, ph = 32;
  int px = W - 14 - pw, py = (HEADER_H - ph) / 2;
  g.fillSmoothRoundRect(px - ox, py - oy, pw, ph, ph / 2, col::SURFACE);
  g.fillSmoothCircle(px + 17 - ox, py + ph / 2 - oy, 5, dot);
  g.setTextColor(col::TEXT);
  g.setTextDatum(textdatum_t::middle_left);
  g.drawString(label, px + 29 - ox, py + ph / 2 - oy);

  // Nom du site, à gauche, tronqué pour ne pas toucher la pastille
  if (site && *site) {
    int maxW = px - 20 - 16;
    g.setFont(font(F_BODY));
    if (g.textWidth(site) > maxW) g.setFont(font(F_SMALL));
    g.setTextColor(col::TEXT);
    g.setTextDatum(textdatum_t::middle_left);
    // La troncature centrée sert aussi ici : on calcule le centre du texte
    int w = g.textWidth(site);
    if (w <= maxW) g.drawString(site, 20 - ox, HEADER_H / 2 - oy);
    else textCentered(g, site, 20 + maxW / 2 - ox, HEADER_H / 2 - oy, F_SMALL, col::TEXT, maxW, F_SMALL);
  }
}

void idle(lgfx::LovyanGFX& g, const Idle& m) {
  g.fillScreen(col::BG);
  header(g, 0, 0, m.site, m.net);
  clock(g, 0, 0, m.timeValid, m.hh, m.mm);
  seconds(g, 0, 0, m.timeValid, m.ss);

  const char* date = m.timeValid ? m.date : "Synchronisation de l\xE2\x80\x99heure\xE2\x80\xA6";
  textCentered(g, date, W / 2, DATE_Y, F_SMALL, col::MUTED, W - 40, F_SMALL);

  // Carte d'invite
  g.fillSmoothRoundRect(CARD_X, CARD_Y, CARD_W, CARD_H, 20, col::SURFACE);
  int icx = CARD_X + 44, icy = CARD_Y + CARD_H / 2;
  drawIcon(g, Icon::NFC, icx, icy, 24, 0x0E7490, col::WHITE);
  int tx = icx + 40;
  int maxW = CARD_X + CARD_W - 20 - tx;
  g.setFont(font(F_BODY));
  if (g.textWidth(m.prompt) > maxW) g.setFont(font(F_SMALL));
  g.setTextColor(col::TEXT);
  g.setTextDatum(textdatum_t::middle_left);
  g.drawString(m.prompt ? m.prompt : "", tx, icy);
}

// ------------------------------------------------------------------ résultat
void result(lgfx::LovyanGFX& g, const Result& m) {
  ToneColors c = toneColors(m.tone);
  g.fillScreen(c.bg);
  // Liseré coloré en haut : identifie le résultat d'un coup d'œil, même de loin
  g.fillRect(0, 0, W, 6, c.accent);

  drawIcon(g, m.icon, W / 2, 70, 40, c.accent, col::WHITE);
  textCentered(g, m.title, W / 2, 146, F_TITLE, col::WHITE, W - 32, F_BODY);
  textCentered(g, m.line1, W / 2, 194, F_BODY, c.light, W - 32, F_SMALL);
  textCentered(g, m.big,   W / 2, 242, F_TITLE, col::WHITE, W - 32, F_BODY);
  textCentered(g, m.line2, W / 2, 292, F_SMALL, c.light, W - 32, F_SMALL);
}

// ------------------------------------------------------------------ messages
static constexpr int PROG_X = 90, PROG_Y = 262, PROG_W = W - 180, PROG_H = 8;
Rect progressRect() { return {PROG_X - 2, PROG_Y - 2, PROG_W + 4, PROG_H + 4}; }

void progress(lgfx::LovyanGFX& g, int ox, int oy, Tone tone, int pct) {
  ToneColors c = toneColors(tone);
  if (pct < 0) pct = 0;
  if (pct > 100) pct = 100;
  Rect r = progressRect();
  g.fillRect(r.x - ox, r.y - oy, r.w, r.h, col::BG);
  g.fillSmoothRoundRect(PROG_X - ox, PROG_Y - oy, PROG_W, PROG_H, PROG_H / 2, col::SURFACE);
  int fw = PROG_W * pct / 100;
  if (fw >= PROG_H) g.fillSmoothRoundRect(PROG_X - ox, PROG_Y - oy, fw, PROG_H, PROG_H / 2, c.accent);
}

void message(lgfx::LovyanGFX& g, const Message& m) {
  ToneColors c = toneColors(m.tone);
  g.fillScreen(col::BG);
  drawIcon(g, m.icon, W / 2, 78, 38, c.accent, col::WHITE);
  textCentered(g, m.title, W / 2, 150, F_TITLE, col::TEXT, W - 32, F_BODY);
  textCentered(g, m.line1, W / 2, 196, F_BODY, c.light, W - 32, F_SMALL);
  textCentered(g, m.line2, W / 2, 232, F_SMALL, col::MUTED, W - 32, F_SMALL);
  if (m.progress >= 0) progress(g, 0, 0, m.tone, m.progress);
  textCentered(g, m.footer, W / 2, 300, F_SMALL, 0x64748B, W - 32, F_SMALL);
}

}  // namespace uidraw
