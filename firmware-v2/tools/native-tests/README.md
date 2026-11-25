# Tests natifs (aucun ESP32 requis)

Deux suites, executees avec g++ sur le poste de dev.

- `test_config.cpp` (55 assertions) : valeurs d'usine, graine `secrets.h`,
  persistance NVS, masquage des secrets, troncature, et surtout le
  cloisonnement des portees — le serveur Dolibarr ne doit jamais pouvoir
  modifier le WiFi ni la cle API.
- `test_serialcfg.cpp` (42 assertions) : protocole de configuration USB —
  format des trames, generation du schema, robustesse aux entrees invalides,
  echappement des caracteres speciaux, degradation propre quand une commande
  materielle n'est pas disponible.

## Lancer les tests

```bash
cd tools/native-tests

# 1) recuperer ArduinoJson (header unique, non versionne)
curl -sL -o ArduinoJson.h \
  https://github.com/bblanchon/ArduinoJson/releases/download/v7.0.4/ArduinoJson-v7.0.4.h

# 2) configuration
g++ -std=c++17 -Wall -Wextra -Wno-unused-parameter -I../../include -I. \
    test_config.cpp ../../src/config.cpp Preferences.cpp -o test_config
./test_config

# 3) protocole serie
g++ -std=c++17 -Wall -Wextra -Wno-unused-parameter -I../../include -I. \
    test_serialcfg.cpp ../../src/serialcfg.cpp ../../src/config.cpp Preferences.cpp \
    -o test_serialcfg
./test_serialcfg
```

Resultat attendu : `TOUT PASSE  55/55` puis `TOUT PASSE  42/42`.

`Preferences.h/.cpp` est un bouchon qui emule la NVS de l'ESP32 en memoire.
`serialcfg.cpp` compile en natif parce que la boucle serie est isolee derriere
`#ifdef ARDUINO` : seul le coeur du protocole (`processLine`) est teste ici,
les quatre commandes materielles passent par des bouchons.
