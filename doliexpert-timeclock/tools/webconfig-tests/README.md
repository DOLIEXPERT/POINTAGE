# Tests de la page de configuration

Fait dialoguer `tools/webconfig/index.html` avec une **pointeuse simulee en
JavaScript**, dans un vrai Chromium. Verifie le parcours complet — connexion,
chargement du formulaire, scan WiFi, test Dolibarr, enregistrement — sans
brancher le moindre materiel.

```bash
cd tools/webconfig-tests
npm install playwright
npx playwright install chromium     # une seule fois
node test.js
```

Resultat attendu : `TOUT PASSE  22/22 assertions`, et une capture de la page
dans `page.png`.

Le simulateur (dans `test.js`) reimplemente le protocole de `src/serialcfg.cpp`.
**Si tu changes le protocole cote firmware, mets-le a jour ici aussi** : c'est
ce qui garantit que la page et le firmware restent d'accord.

Note : le stub s'installe avec `Object.defineProperty`, car Chromium expose
`navigator.serial` en propriete non modifiable — une affectation directe serait
silencieusement ignoree.
