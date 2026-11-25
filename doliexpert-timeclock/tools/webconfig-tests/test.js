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
        // Comme le firmware : les secrets sortent toujours en "***".
        case 'get':    return reply({cmd:'get',ok:true,cfg:Object.assign({}, VALUES,
                          { wifi_pass: VALUES.wifi_pass ? '***' : '', api_key: VALUES.api_key ? '***' : '' })});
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

    // Port simule FIDELE a Chrome (1.4) : UN SEUL objet port, rendu a chaque
    // requestPort ; open() refuse un port deja ouvert (InvalidStateError) ;
    // close() refuse tant qu'un lecteur ou un redacteur verrouille un flux
    // (TypeError). C'est ce qui piegeait la page 1.3 apres une deconnexion.
    const listeners = {};
    const fakePort = {
      isOpen: false, readable: null, writable: null, opens: 0, closes: 0, closeErrors: 0,
      async open() {
        if (this.isOpen) throw new DOMException('The port is already open.', 'InvalidStateError');
        this.isOpen = true; this.opens++; booted = false;
        this.readable = new ReadableStream({ start(c) {
          push = (s) => { try { c.enqueue(enc.encode(s)); } catch (e) {} };
          setTimeout(() => push('rst:0x1 (POWERON_RESET),boot:0x13\r\n'), 100);
          setTimeout(() => push('=== DoliExpert Timeclock V2.0 ===\r\n'), 400);
          setTimeout(() => push('WIFI Connecte. IP: 192.168.1.139\r\n'), 2200);
          setTimeout(() => { booted = true; push('Pret.\r\n'); }, BOOT_MS);
          setTimeout(() => push('[18:22:30] NFC  IDLE -> CARD_READ\r\n'), BOOT_MS + 300);
        }});
        this.writable = new WritableStream({ write(chunk) {
          const txt = new TextDecoder().decode(chunk);
          txt.split(/[\r\n]/).filter(Boolean).forEach(onLine);
        }});
      },
      async close() {
        if (!this.isOpen) throw new DOMException('The port is already closed.', 'InvalidStateError');
        if (this.readable.locked || this.writable.locked) {
          this.closeErrors++;
          throw new TypeError('Cannot cancel a locked stream');
        }
        this.isOpen = false; this.closes++; this.readable = null; this.writable = null;
      },
      setSignals: async () => {}
    };
    window.__port = fakePort;
    window.__unplug = () => {            // cable arrache : flux en erreur + evenement
      if (fakePort.readable) { try { push = null; } catch (e) {} }
      (listeners.disconnect || []).forEach((h) => h({ target: fakePort }));
    };
    const fakeSerial = {
      addEventListener(type, h) { (listeners[type] = listeners[type] || []).push(h); },
      requestPort: async () => fakePort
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

  console.log('\n[8] Oeil sur les champs secrets (1.4)');
  const keySel = '#form input[data-key="api_key"]';
  const eyeSel = '#form label.field:has(input[data-key="api_key"]) button.eye';
  check(await page.isVisible(eyeSel), "bouton oeil present sur la cle API");
  check(await page.isVisible('#form label.field:has(input[data-key="wifi_pass"]) button.eye'), "bouton oeil present sur le mot de passe WiFi");
  check(!(await page.isVisible('#form label.field:has(input[data-key="site_name"]) button.eye')), "pas d'oeil sur un champ ordinaire");
  await page.fill(keySel, 'NouvelleCle42');
  await page.click(eyeSel);
  check((await page.getAttribute(keySel, 'type')) === 'text', "clic : la saisie devient lisible");
  check((await page.inputValue(keySel)) === 'NouvelleCle42', "la saisie est conservee");
  await page.click(eyeSel);
  check((await page.getAttribute(keySel, 'type')) === 'password', "second clic : la saisie est de nouveau masquee");

  console.log('\n[9] Secrets masques dans la console (1.4)');
  await page.fill('#form input[data-key="wifi_pass"]', 'MotDePasseSecret');
  await page.click('#btnSave');
  await page.waitForFunction(() => window.__sent.some(l => l.includes('MotDePasseSecret')), null, { timeout: 5000 });
  await page.waitForTimeout(300);
  const cons2 = await page.textContent('#console');
  check(!cons2.includes('MotDePasseSecret') && !cons2.includes('NouvelleCle42'), "aucun secret en clair dans la console");
  check(cons2.includes('<nouveau, 16 car.>'), "la console indique seulement la longueur du secret modifie");
  const sent2 = await page.evaluate(() => window.__sent);
  const set2 = JSON.parse(sent2.filter(l => l.includes('"set"')).pop());
  check(set2.cfg.wifi_pass === 'MotDePasseSecret', "la pointeuse recoit bien la vraie valeur");

  console.log('\n[10] Deconnexion puis reconnexion dans le meme onglet (1.4)');
  await page.click('#btnDisconnect');
  await page.waitForFunction(() => document.getElementById('linkText').textContent === 'Non connectee', null, { timeout: 5000 });
  let ps = await page.evaluate(() => ({ open: window.__port.isOpen, err: window.__port.closeErrors }));
  check(!ps.open, "le port est reellement ferme (il restait ouvert en 1.3)");
  check(ps.err === 0, "aucune fermeture refusee pour flux verrouille");
  await page.click('#btnConnect');
  await page.waitForFunction(() => document.getElementById('linkText').textContent === 'Connectee', null, { timeout: 10000 });
  await page.waitForSelector('#banner .msg.ok', { timeout: 30000 });
  check((await page.textContent('#banner')).includes('parametres charges'), "reconnexion reussie sans fermer l'onglet");

  console.log('\n[11] Cable debranche puis rebranche (1.4)');
  await page.evaluate(() => window.__unplug());
  await page.waitForFunction(() => document.getElementById('linkText').textContent === 'Cable debranche', null, { timeout: 5000 });
  check(!(await page.evaluate(() => window.__port.isOpen)), "le port est ferme apres le debranchement");
  await page.click('#btnConnect');
  await page.waitForSelector('#banner .msg.ok', { timeout: 30000 });
  check((await page.textContent('#linkText')) === 'Connectee', "reconnexion apres rebranchement");

  await page.screenshot({ path: path.join(__dirname, 'page.png'), fullPage: true });
  console.log('\n' + (fails ? 'ECHEC' : 'TOUT PASSE') + '  ' + (total - fails) + '/' + total + ' assertions\n');
  await browser.close();
  process.exit(fails ? 1 : 0);
})();
