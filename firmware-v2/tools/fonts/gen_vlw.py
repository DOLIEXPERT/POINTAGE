#!/usr/bin/env python3
"""
Génère les polices lissées (format VLW, anti-aliasées) de la pointeuse V2.

Les polices intégrées à LovyanGFX ne contiennent que l'ASCII : aucun accent.
Ce script rastérise une police TrueType (Inter, licence OFL) en VLW, le format
« smooth font » que LovyanGFX sait afficher, avec le jeu Latin-1 complet
(é è ê à ç ù ô î ï ë...) plus quelques signes typographiques français.

Usage :
    pip install pillow
    python3 gen_vlw.py <dossier_des_ttf_inter> ../../include/fonts

Les fichiers .h produits sont versionnés : il n'est nécessaire de relancer ce
script que pour changer de police, de taille ou de jeu de caractères.

Format VLW (entiers 32 bits big-endian) :
    en-tête  : nb_glyphes, version(11), taille, 0, ascent, descent
    par glyphe (trié par code Unicode croissant) :
               unicode, hauteur, largeur, avance_x, dY (haut au-dessus de la
               ligne de base), dX (décalage gauche), 0
    puis les bitmaps 8 bits (alpha), largeur x hauteur, dans le même ordre.
"""
import os
import struct
import sys

from PIL import Image, ImageDraw, ImageFont

# Jeu de caractères de l'interface : ASCII + Latin-1 + typographie française
UI_CHARS = (
    [chr(c) for c in range(0x20, 0x7F)]
    + [chr(c) for c in range(0xA0, 0x100)]
    + ["’", "…", "–", "—", "€", "Œ", "œ", "•"]
)
# Grande horloge : chiffres, deux-points et tiret (affichage « --:-- »)
CLOCK_CHARS = list("0123456789:-")

# (nom C, fichier TTF, taille en pixels, jeu, chiffres tabulaires)
FONTS = [
    ("FONT_CLOCK", "InterDisplay-SemiBold.ttf", 132, CLOCK_CHARS, True),
    # Pas de chiffres tabulaires ici : dans Inter, la fonction tnum élargit
    # aussi le trait d'union (« Box - CMS »).
    ("FONT_TITLE", "Inter-Bold.ttf",             40, UI_CHARS,    False),
    ("FONT_BODY",  "Inter-SemiBold.ttf",         28, UI_CHARS,    False),
    ("FONT_SMALL", "Inter-Medium.ttf",           20, UI_CHARS,    False),
]


def build_vlw(ttf_path, size, chars, tnum):
    font = ImageFont.truetype(ttf_path, size)
    features = ["tnum"] if tnum else None

    def bbox(ch):
        return font.getbbox(ch, anchor="ls", features=features)

    ascent = -bbox("d")[1]
    descent = bbox("p")[3]

    glyphs = []
    for ch in sorted(set(chars), key=ord):
        code = ord(ch)
        adv = int(round(font.getlength(ch, features=features)))
        x0, y0, x1, y1 = bbox(ch)
        w, h = max(0, x1 - x0), max(0, y1 - y0)
        if ch == " " or w == 0 or h == 0:
            w = h = 0
            bitmap = b""
            dY = dX = 0
        else:
            img = Image.new("L", (w, h), 0)
            ImageDraw.Draw(img).text((-x0, -y0), ch, font=font, fill=255,
                                     anchor="ls", features=features)
            bitmap = img.tobytes()
            dY, dX = -y0, x0
        if w > 255 or adv > 255 or not (-128 <= dX <= 127):
            raise ValueError(f"glyphe U+{code:04X} trop grand pour le format VLW ({w}px)")
        glyphs.append((code, h, w, adv, dY, dX, bitmap))

    out = bytearray()
    out += struct.pack(">6i", len(glyphs), 11, size, 0, ascent, descent)
    for code, h, w, adv, dY, dX, _ in glyphs:
        out += struct.pack(">7i", code, h, w, adv, dY, dX, 0)
    for *_, bitmap in glyphs:
        out += bitmap
    return bytes(out), len(glyphs)


def write_header(path, cname, data, ttf, size, count):
    with open(path, "w", encoding="utf-8") as f:
        f.write("#pragma once\n")
        f.write(f"// Police lissée VLW générée par tools/fonts/gen_vlw.py — ne pas modifier.\n")
        f.write(f"// Source : {ttf} (Inter, SIL Open Font License 1.1), {size} px, {count} glyphes.\n")
        f.write("#include <stdint.h>\n\n")
        f.write(f"static const uint8_t {cname}[{len(data)}] = {{\n")
        for i in range(0, len(data), 24):
            f.write("  " + ",".join(f"0x{b:02X}" for b in data[i:i + 24]) + ",\n")
        f.write("};\n")


def main():
    if len(sys.argv) != 3:
        print(__doc__)
        sys.exit(1)
    ttf_dir, out_dir = sys.argv[1], sys.argv[2]
    os.makedirs(out_dir, exist_ok=True)
    total = 0
    for cname, ttf, size, chars, tnum in FONTS:
        data, count = build_vlw(os.path.join(ttf_dir, ttf), size, chars, tnum)
        header = os.path.join(out_dir, cname.lower() + ".h")
        write_header(header, cname, data, ttf, size, count)
        total += len(data)
        print(f"{cname:11s} {ttf:28s} {size:4d} px  {count:4d} glyphes  {len(data)/1024:7.1f} Ko")
    print(f"Total : {total/1024:.1f} Ko en flash")


if __name__ == "__main__":
    main()
