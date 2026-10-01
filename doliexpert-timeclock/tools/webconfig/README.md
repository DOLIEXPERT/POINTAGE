# Outil de configuration par USB

Page autonome (un seul fichier, aucune dependance externe) qui dialogue avec la
pointeuse par le cable USB, via l'API **Web Serial**. Elle ne depend pas du
WiFi : c'est le seul moyen de configurer un boitier qui n'arrive pas a se
connecter.

**Ce dossier est celui a mettre en ligne.** Deposer `index.html` et `.htaccess` ;
ce README reste local.

## Prerequis cote technicien

- **Chrome, Edge ou Opera sur ordinateur.** Ni Firefox, ni Safari, ni mobile.
- Un **cable USB de donnees** (certains cables ne transportent que le courant).
- Aucun autre logiciel n'occupe le port : moniteur serie, Arduino IDE, VS Code.
  **Un seul programme a la fois.**
- Le pilote du convertisseur USB (CP2102 ou CH340) doit etre reconnu. macOS
  recent et Windows 11 le font seuls. Symptome d'un pilote manquant : la
  fenetre de selection de Chrome s'ouvre mais ne propose aucun port.
- Firmware **2.0 ou superieur** sur la pointeuse.

## Essai en local (developpement)

```bash
cd tools/webconfig
python3 -m http.server 8000
```

Puis <http://localhost:8000> dans Chrome. Ouverte par double-clic
(`file://`), la page ne fonctionne pas : Web Serial exige une origine sure.

## Mise en ligne — https://doliexpert.fr/pointeuse/

Copier `index.html` **et** `.htaccess` dans un dossier `pointeuse/` a la racine
du site, par FTP ou par le gestionnaire de fichiers de l'hebergeur. Rien
d'autre : pas de PHP, pas de base, permissions 644.

Les clients FTP masquent souvent les fichiers commencant par un point. Si
`.htaccess` n'apparait pas, activer l'affichage des fichiers caches
(FileZilla : Serveur > Forcer l'affichage des fichiers caches).

Le `.htaccess` force HTTPS, retire la page des moteurs de recherche, desactive
le cache navigateur et interdit le listage du dossier.

### Verification apres depot

1. Ouvrir <https://doliexpert.fr/pointeuse/> : l'encart « Avant de commencer »
   doit s'afficher, avec la version en pied de page.
2. Verifier que la version **http://** bascule bien en **https://**. Sinon
   `mod_rewrite` n'est pas actif chez l'hebergeur : demander son activation ou
   forcer le HTTPS depuis le panneau. **C'est bloquant** — sans HTTPS le bouton
   de connexion reste sans effet.
3. Brancher une pointeuse et se connecter.

### Mise a jour ulterieure

Remplacer `index.html` et incrementer `PAGE_VERSION` (debut du bloc `<script>`).
La version s'affiche en pied de page : c'est ce qui permet, au telephone avec
un technicien, de savoir quelle version il a sous les yeux.

## Ce que fait la page

| Zone | Role |
|---|---|
| Parametres | Formulaire **genere depuis le firmware** (commande `schema`). Ajouter un parametre dans `CFG_FIELDS` le fait apparaitre ici sans toucher a la page. |
| Scanner les reseaux | Liste les WiFi visibles par la pointeuse, tries par puissance. |
| Tester Dolibarr | Interroge l'API sans rien ecrire en base et traduit le resultat en clair. |
| Diagnostic | WiFi, IP, signal, heure, memoire, dernier badge lu. |
| Console | Traces de la pointeuse en direct — precieux pour un depannage sur site. |

Les valeurs secretes (mot de passe WiFi, cle API) arrivent masquees par `***`.
Laisser le champ tel quel conserve la valeur enregistree ; la remplacer la
change. **La vraie valeur ne sort jamais du boitier**, et la page ne contient
elle-meme aucun secret : elle peut etre en ligne sans risque.

## Notes de fonctionnement

Ouvrir le port fait **redemarrer la pointeuse** : les signaux DTR et RTS
pilotent son reset, et le pilote USB les active brievement avant que la page
puisse les neutraliser. La carte reste donc muette 3 a 4 secondes. La page
renvoie `hello` en boucle pendant 25 secondes plutot que d'abandonner au
premier silence.

## Tests

`tools/webconfig-tests/` fait dialoguer la page avec une pointeuse simulee en
JavaScript, dans un vrai Chromium (Playwright). 26 assertions, aucun materiel.
