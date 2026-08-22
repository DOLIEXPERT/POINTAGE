# DoliPointage — pointeuse NFC + module Dolibarr

Solution de pointage horaire par badge NFC, developpee par
[DoliExpert](https://www.doliexpert.com) pour CM Service.

## Contenu du depot

| Dossier | Role |
|---|---|
| `doliexpert-timeclock/` | Firmware ESP32 (PlatformIO) — lecteur RFID/NFC RC522, LCD 20x4 I2C, buzzer, PIR |
| `dolipointage/` | Module Dolibarr — API de pointage, admin, badges, conges, plannings, QR codes |

Les deux briques evoluent ensemble : le firmware appelle l'API du module.

## Firmware ESP32 — `doliexpert-timeclock/`

Version courante : **V1.8**

### Materiel / brochage

| Element | Broche |
|---|---|
| RC522 RST | GPIO 4 |
| RC522 SS | GPIO 5 |
| LED | GPIO 2 |
| PIR (presence) | GPIO 27 |
| Buzzer | GPIO 25 |
| LCD hd44780 I2C | 0x27, 20x4 |

### Build

```bash
cd doliexpert-timeclock
cp include/secrets.h.example include/secrets.h   # puis renseigner API_URL / API_KEY
pio run -t upload
pio device monitor -b 115200
```

Dependances (voir `platformio.ini`) : MFRC522, hd44780, ArduinoJson 7, WiFiManager.

### Mise en service

- Au premier demarrage la pointeuse ouvre un point d'acces WiFi
  **`DoliPointage-Setup`** (portail de config, 5 min max).
- Poser un badge pendant 3 s au demarrage efface les identifiants WiFi
  enregistres et rouvre le portail.

## Module Dolibarr — `dolipointage/`

Deployer dans `htdocs/custom/dolipointage/`, puis activer le module.
API publique appelee par la pointeuse : `public/api_pointer.php`.
Tables : `llx_dolipointage_events`, `_badges`, `_tokens`, `_conges`,
`_config`, `_user_config`, `_pending_badges`.

## Secrets

`doliexpert-timeclock/include/secrets.h` n'est **pas** versionne.
Partir de `secrets.h.example`.
