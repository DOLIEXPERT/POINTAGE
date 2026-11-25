# Tests natifs (aucun ESP32 requis)

Trois suites, executees avec g++ sur le poste de dev.

- `test_config.cpp` (41 assertions) : valeurs d'usine, graine `secrets.h`,
  persistance NVS, masquage des secrets, troncature, et surtout le
  cloisonnement des portees — le serveur Dolibarr ne doit jamais pouvoir
  modifier le WiFi ni la cle API.
- `test_serialcfg.cpp` (45 assertions) : protocole de configuration USB —
  format des trames, generation du schema, robustesse aux entrees invalides,
  echappement des caracteres speciaux, degradation propre quand une commande
  materielle n'est pas disponible, commandes `diag` / `diagclear` (V2.3).
- `test_blackbox.cpp` (27 assertions, V2.3) : boite noire — persistance a
  travers les redemarrages, scenario "lecteur muet puis debranchement",
  economie de la flash, anneau des redemarrages, donnees corrompues ; et le
  CRC_A de reference du test fonctionnel du RC522 (vecteurs ISO 14443-3).

## Lancer les tests

```bash
cd tools/native-tests

# 1) recuperer ArduinoJson (header unique, non versionne)
curl -sL -o ArduinoJson.h \
  https://github.com/bblanchon/ArduinoJson/releases/download/v7.4.3/ArduinoJson-v7.4.3.h

FLAGS="-std=c++17 -Wall -Wextra -Wno-unused-parameter -I../../include -I."

# 2) configuration
g++ $FLAGS test_config.cpp ../../src/config.cpp Preferences.cpp -o test_config && ./test_config

# 3) protocole serie
g++ $FLAGS test_serialcfg.cpp ../../src/serialcfg.cpp ../../src/config.cpp Preferences.cpp \
    -o test_serialcfg && ./test_serialcfg

# 4) boite noire + CRC_A (V2.3)
g++ $FLAGS test_blackbox.cpp ../../src/blackbox.cpp Preferences.cpp -o test_blackbox && ./test_blackbox
```

Resultat attendu : `TOUT PASSE  41/41`, `TOUT PASSE  45/45`, `TOUT PASSE  27/27`.

`Preferences.h/.cpp` est un bouchon qui emule la NVS de l'ESP32 en memoire
(chaines, entiers et, depuis la V2.3, blobs `putBytes`/`getBytes`).
`serialcfg.cpp` compile en natif parce que la boucle serie est isolee derriere
`#ifdef ARDUINO` : seul le coeur du protocole (`processLine`) est teste ici,
les commandes materielles passent par des bouchons.
