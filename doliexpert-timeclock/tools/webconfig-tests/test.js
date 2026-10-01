// Fait dialoguer la page de configuration avec une pointeuse simulee en JS,
// dans un vrai Chromium. Verifie le parcours complet sans materiel.
const { chromium } = require('playwright');
const path = require('path');

let fails = 0, total = 0;
const check = (ok, what) => { total++; if (!ok) { fails++; console.log('  FAIL ' + what); } else console.log('  ok   ' + what); };

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  page.on('pageerror', e => { fails++; console.log('  ERREUR JS : ' + e.message); });
  page.on('console', m => { if (m.type()==='error') console.log('  CONSOLE-ERR : ' + m.text()); });

  // --- Pointeuse simulee : implemente le protocole de serialcfg.cpp ---
  await page.addInitScript(() => {
    const enc = new TextEncoder();
    let push = null;
    const FIELDS = [
      {k:'wifi_ssid',l:'Reseau WiFi (SSID)',t:'str',n:32,f:1},
      {k:'wifi_pass',l:'Mot de passe WiFi',t:'str',n:64,f:5},
      {k:'api_url',l:"URL de l'API Dolibarr",t:'str',n:160,f:1},
      {k:'api_key',l:'Cle API',t:'str',n:64,f:5},
      {k:'site_name',l:'Nom du site (11 car. max)',t:'str',n:20,f:3},
      {k:'msg_prompt',l:"Message d'accueil",t:'str',n:20,f:3},
      {k:'backlight_s',l:'Extinction ecran (s)',t:'u32',n:0,f:3}
    ];
    const VALUES = { wifi_ssid:'ClanCampbell', wifi_pass:'***', api_url:'https://x.fr/gestion/custom/dolipointage/public/api_pointer.php',
                     api_key:'***', site_name:'CM Services', msg_prompt:'Presentez un badge', backlight_s:30 };
    window.__sent = [];
    // Ouvrir le port fait redemarrer la carte : elle reste muette le temps
    // d'initialiser lecteur, ecran et WiFi. Cas reellement rencontre.
    const BOOT_MS = 3500;
    let booted = false;
    const reply = (o) => push('#CFG#' + JSON.stringify(o) + '\r\n');

    function onLine(line) {
      window.__sent.push(line);
      if (!booted) return;               // commande recue pendant le demarrage : perdue
      let m; try { m = JSON.parse(line); } catch (e) { return; }
      switch (m.cmd) {
        case 'hello':  return reply({cmd:'hello',ok:true,product:'DoliExpert Timeclock',fw:'2.0',proto:1,provisioned:true});
        case 'schema': return reply({cmd:'schema',ok:true,fields:FIELDS});
        case 'get':    return reply({cmd:'get',ok:true,cfg:VALUES});
        case 'set': {
          let ch = 0;
          for (const k in m.cfg) {
            if (k === 'api_key' && m.cfg[k] === '***') continue;
            if (k === 'wifi_pass' && m.cfg[k] === '***') continue;
            if (String(VALUES[k]) !== String(m.cfg[k])) { VALUES[k] = m.cfg[k]; ch++; }
          }
          return reply({cmd:'set',ok:true,changed:ch});
        }
        case 'save':   return reply({cmd:'save',ok:true});
        case 'scan':   return reply({cmd:'scan',ok:true,total:3,nets:[
                          {ssid:'Voisin',rssi:-81,enc:1},{ssid:'ClanCampbell',rssi:-50,enc:1},{ssid:'FreeWifi',rssi:-70,enc:0}]});
        case 'status': return reply({cmd:'status',ok:true,wifi:'CONNECTED',ssid:'ClanCampbell',ip:'192.168.1.139',
                          rssi:-50,time:'22/08/2026  18:22:24',synced:true,uptime_s:3725,heap:180224,last_uid:'5B22D506'});
        case 'test':   return reply({cmd:'test',ok:true,http:400,status:'NO_UID',verdict:'ok',message:'URL et cle API valides'});
        case 'reboot': return reply({cmd:'reboot',ok:true});
        default:       return reply({cmd:m.cmd,ok:false,err:'commande inconnue'});
      }
    }

    const fakeSerial = {
      addEventListener() {},
      requestPort: async () => ({
        open: async () => {},
        close: async () => {},
        setSignals: async () => {},
        readable: new ReadableStream({ start(c) {
          push = (s) => c.enqueue(enc.encode(s));
          // traces de demarrage, puis la carte devient repondante
          setTimeout(() => push('rst:0x1 (POWERON_RESET),boot:0x13\r\n'), 100);
          setTimeout(() => push('=== DoliExpert Timeclock V2.0 ===\r\n'), 400);
          setTimeout(() => push('WIFI Connecte. IP: 192.168.1.139\r\n'), 2200);
          setTimeout(() => { booted = true; push('Pret.\r\n'); }, BOOT_MS);
          setTimeout(() => push('[18:22:30] NFC  IDLE -> CARD_READ\r\n'), BOOT_MS + 300);
        }}),
        writable: new WritableStream({ write(chunk) {
          const txt = new TextDecoder().decode(chunk);
          txt.split(/[\r\n]/).filter(Boolean).forEach(onLine);
        }})
      })
    };
    // Chromium expose navigator.serial en propriete non modifiable :
    // l'affectation directe serait ignoree.
    Object.defineProperty(navigator, 'serial', { value: fakeSerial, configurable: true });
  });

  await page.goto('file://' + path.join(__dirname, '..', 'webconfig', 'index.html'));

  console.log('\n[1] Chargement');
  check(await page.isVisible('#app'), "interface affichee (Web Serial detecte)");
  check(!(await page.isVisible('#unsupported')), "pas de message d'incompatibilite");

  console.log('\n[2] Connexion malgre le redemarrage de la carte (3,5 s de silence)');
  await page.click('#btnConnect');
  try {
    await page.waitForSelector('#form input[data-key="wifi_ssid"]', { timeout: 30000 });
  } catch (e) {
    console.log('  --- DIAGNOSTIC ---');
    console.log('  banner  : ' + (await page.textContent('#banner')).trim());
    console.log('  lien    : ' + (await page.textContent('#linkText')).trim());
    console.log('  envoye  : ' + JSON.stringify(await page.evaluate(() => window.__sent)));
    console.log('  console : ' + (await page.textContent('#console')).trim().slice(0, 500));
    throw e;
  }
  check((await page.textContent('#linkText')) === 'Connectee', "etat passe a Connectee");
  check((await page.textContent('#banner')).indexOf('ne repond pas') < 0, "aucune erreur : la page a attendu le demarrage");
  const helloCount = (await page.evaluate(() => window.__sent)).filter(l => l.includes('"hello"')).length;
  check(helloCount >= 2, "la page a renvoye hello jusqu'a la reponse (" + helloCount + " tentatives)");
  check((await page.textContent('#fwLine')).includes('firmware 2.0'), "version firmware affichee");
  check((await page.inputValue('#form input[data-key="site_name"]')) === 'CM Services', "valeur chargee dans le formulaire");
  check((await page.getAttribute('#form input[data-key="api_key"]', 'type')) === 'password', "cle API en champ masque");
  check((await page.getAttribute('#form input[data-key="backlight_s"]', 'type')) === 'number', "entier en champ numerique");
  const groups = await page.$$eval('#form b', els => els.map(e => e.textContent));
  check(groups.includes('Connexion et serveur') && groups.includes('Exploitation'), "champs repartis en deux groupes");

  console.log('\n[2b] Garde-fou : Enregistrer inactif tant que rien n\'est charge');
  {
    const p2 = await browser.newPage();
    await p2.goto('file://' + path.join(__dirname, '..', 'webconfig', 'index.html'));
    check(await p2.isDisabled('#btnSave'), "Enregistrer inactif avant toute connexion");
    await p2.close();
  }

  console.log('\n[3] Les traces ne polluent pas le protocole');
  await page.waitForTimeout(400);
  const cons = await page.textContent('#console');
  check(cons.includes('NFC  IDLE -> CARD_READ'), "trace de fonctionnement affichee dans la console");
  check(cons.includes('=== DoliExpert Timeclock V2.0 ==='), "traces de demarrage visibles dans la console");
  check(!cons.includes('#CFG#{"cmd":"hello"'), "la trame de reponse n'est pas melangee au JSON brut affiche");

  console.log('\n[4] Scan WiFi');
  await page.click('#form button:has-text("Scanner les reseaux")');
  await page.waitForSelector('#form select', { timeout: 5000 });
  const opts = await page.$$eval('#form select option', o => o.map(x => x.textContent));
  check(opts.length === 4, "3 reseaux proposes");
  check(opts[1].includes('ClanCampbell') && opts[1].includes('-50'), "trie par signal decroissant");
  await page.selectOption('#form select', 'FreeWifi');
  check((await page.inputValue('#form input[data-key="wifi_ssid"]')) === 'FreeWifi', "selection reportee dans le champ");

  console.log('\n[5] Test Dolibarr');
  await page.click('#btnTest');
  await page.waitForSelector('#testResult .msg.ok', { timeout: 5000 });
  check((await page.textContent('#testResult')).includes('URL et cle API valides'), "verdict favorable affiche en vert");

  console.log('\n[6] Etat');
  await page.click('#btnStatus');
  await page.waitForTimeout(300);
  const st = await page.textContent('#statusList');
  check(st.includes('192.168.1.139') && st.includes('5B22D506'), "IP et dernier badge affiches");
  check(st.includes('1 h 2 min'), "duree de fonctionnement mise en forme");

  console.log('\n[7] Enregistrement');
  await page.fill('#form input[data-key="site_name"]', 'Atelier PL');
  await page.click('#btnSave');
  await page.waitForSelector('#banner .msg', { timeout: 5000 });
  const ban = await page.textContent('#banner');
  check(ban.includes('enregistree'), "confirmation affichee");
  check(ban.includes('reseau WiFi a change'), "avertissement de redemarrage (SSID modifie)");
  const sent = await page.evaluate(() => window.__sent);
  const setCmd = JSON.parse(sent.filter(l => l.includes('"set"')).pop());
  check(setCmd.cfg.api_key === '***', "la cle API masquee est renvoyee telle quelle, jamais en clair");
  check(setCmd.cfg.site_name === 'Atelier PL', "nouvelle valeur transmise");
  check(typeof setCmd.cfg.backlight_s === 'number', "les entiers sont transmis en nombres, pas en texte");
  check((await page.inputValue('#form input[data-key="site_name"]')) === 'Atelier PL', "formulaire recharge apres sauvegarde");

  await page.screenshot({ path: path.join(__dirname, 'page.png'), fullPage: true });
  console.log('\n' + (fails ? 'ECHEC' : 'TOUT PASSE') + '  ' + (total - fails) + '/' + total + ' assertions\n');
  await browser.close();
  process.exit(fails ? 1 : 0);
})();
