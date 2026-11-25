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

Resultat attendu : `TOUT PASSE  40/40 assertions` (et `10/10` pour `test-slowboot.js`), et une capture de la page
dans `page.png`.

Le simulateur (dans `test.js`) reimplemente le protocole de `src/serialcfg.cpp`.
**Si tu changes le protocole cote firmware, mets-le a jour ici aussi** : c'est
ce qui garantit que la page et le firmware restent d'accord.

Note : le stub s'installe avec `Object.defineProperty`, car Chromium expose
`navigator.serial` en propriete non modifiable — une affectation directe serait
silencieusement ignoree.

Depuis la page 1.4, le port simule se comporte comme celui de Chrome : **un
seul objet** rendu a chaque `requestPort`, `open()` refuse un port deja ouvert,
`close()` refuse tant qu'un flux est verrouille. C'est ce qui a permis de
reproduire le bug « obligé de fermer l'onglet » de la page 1.3 (sections 10 et
11 du test : elles echouent sur la 1.3).
