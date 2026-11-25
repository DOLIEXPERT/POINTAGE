# DoliPointage V2 — firmware 3.0

Firmware de la pointeuse **V2** : ESP32-S3 N16R8, écran tactile 3,5" ILI9488
(paysage 480 × 320), lecteur PN532 en SPI, PIR AM312, buzzer actif.

C'est un **portage du firmware 2.2 de production** (`../doliexpert-timeclock`,
matériel V1), qui n'est pas modifié. Ce qui ne change pas :

- la même **API Dolibarr** (`api_pointer.php`, POST `key` + `uid`), les mêmes réponses ;
- le même **format d'UID** (hexadécimal majuscules sans séparateur) : les badges
  déjà enregistrés dans Dolibarr fonctionnent sans ré-enrôlement (vérifié le 12/10/2026) ;
- le même **protocole de configuration USB** : la page web `tools/webconfig` de la
  2.2 sert telle quelle ;
- la même **robustesse 24/7** : surveillance du WiFi, du lecteur, redémarrage
  préventif à 3 h, chien de garde.

## Ce qui change par rapport à la 2.2

| | 2.2 (V1) | 3.0 (V2) |
|---|---|---|
| Lecteur | RC522 | PN532 en SPI (bus SPI3 dédié) |
| Affichage | LCD 20 × 4 | écran couleur, polices lissées avec accents |
| Port de config | puce USB-série (CP2102) | **USB natif** de l'ESP32-S3, sans pilote |
| Badge laissé posé | ignoré (HaltA du RC522) | ignoré (suivi de présence, 1 s d'absence = nouvelle présentation) |
| Badge au démarrage = effacer le WiFi | **n'importe quel badge**, à chaque démarrage | **badge administrateur uniquement** (`admin_uids`, réglable par USB seulement ; vide = désactivé), et seulement après mise sous tension ou RST |
| Textes configurables | 20 caractères ASCII | 32 à 48 octets UTF-8 (accents) |
| LED de pointage | GPIO 2 | supprimée (l'écran suffit) |
| `status` | `rc522_*` | `nfc_ok`, `nfc_resets`, `nfc_fw`, `psram_free`, `hw` |

Le tactile n'est **pas encore utilisé** (calibration relevée dans `board.h`).

## Arborescence

```
platformio.ini          cible ESP32-S3, PSRAM octale, USB natif
include/board.h         brochage V2 et constantes matérielles
include/config.h        configuration persistante (NVS) — FW_VERSION
include/serialcfg.h     protocole de configuration USB (inchangé)
include/ui.h            interface écran côté ESP32
include/ui_draw.h       dessin des écrans (portable)
include/fonts/          polices lissées générées (Inter, OFL)
src/main.cpp            logique de la pointeuse
src/ui.cpp              écran ILI9488, sprites en PSRAM, horloge
src/ui_draw.cpp         dessin des écrans (accueil, résultats, messages)
tools/fonts/            générateur des polices (gen_vlw.py) + licence Inter
tools/native-tests/     tests sur PC de config.cpp et serialcfg.cpp
tools/preview/          aperçu des écrans sur PC (Linux + SDL2)
```

## Compiler et flasher

1. Ouvrir **ce dossier seul** dans VS Code (PlatformIO).
2. Optionnel : copier le `include/secrets.h` de la 2.2 ici pour pré-remplir
   l'URL et la clé API au premier démarrage (sinon, page de configuration).
3. Câble sur le port USB **natif** (celui qui apparaît en `usbmodem…`).
4. Upload. En cas de « Failed to connect » : maintenir BOOT, appuyer sur RST,
   relâcher BOOT, relancer.

## Écran

- Fréquence SPI : `TFT_SPI_HZ` dans `board.h`. **10 MHz** sur le banc (fils
  dupont) ; essayer 40 MHz une fois en boîtier avec des fils courts.
- Image à l'envers dans le boîtier : `TFT_ROTATION = 3`.
- Les polices intégrées de LovyanGFX n'ont **aucun accent** : d'où les polices
  VLW générées. Pour changer de police ou de taille : `tools/fonts/gen_vlw.py`.

## Tests

- `tools/native-tests` : `TOUT PASSE 55/55` et `42/42` (voir son README).
- `tools/preview` : produit une image de chaque écran, dessinée avec le même
  code que le firmware.
