// Reproduit l'incident du 22/08/2026 chez CM Service : sur un site ou le WiFi
// configure n'existe pas, la pointeuse reste sourde pendant plusieurs dizaines
// de secondes (tentatives de connexion puis ouverture du portail). La page
// doit patienter et se connecter d'elle-meme, sans intervention.
const { chromium } = require('playwright');
const path = require('path');

let fails = 0, total = 0;
const check = (ok, what) => { total++; if (!ok) { fails++; console.log('  FAIL ' + what); } else console.log('  ok   ' + what); };
const PAGE = 'file://' + path.join(__dirname, '..', 'webconfig', 'index.html');

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage();
  page.on('pageerror', e => { fails++; console.log('  ERREUR JS : ' + e.message); });

  await page.addInitScript(() => {
    const enc = new TextEncoder();
    let push = null;
    const BOOT_MS = 30000;            // au-dela du delai de la poignee de main
    let booted = false;
    const FIELDS = [
      {k:'wifi_ssid',l:'Reseau WiFi (SSID)',t:'str',n:32,f:1},
      {k:'site_name',l:'Nom du site',t:'str',n:20,f:3}
    ];
    const VALUES = { wifi_ssid:'ClanCampbell', site_name:'CM SERVICES' };
    window.__sent = [];
    const reply = (o) => push('#CFG#' + JSON.stringify(o) + '\r\n');
    function onLine(line) {
      window.__sent.push(line);
      if (!booted) return;
      let m; try { m = JSON.parse(line); } catch (e) { return; }
      if (m.cmd === 'hello')  return reply({cmd:'hello',ok:true,product:'DoliExpert Timeclock',fw:'2.1',proto:1,provisioned:true});
      if (m.cmd === 'schema') return reply({cmd:'schema',ok:true,fields:FIELDS});
      if (m.cmd === 'get')    return reply({cmd:'get',ok:true,cfg:VALUES});
      if (m.cmd === 'status') return reply({cmd:'status',ok:true,wifi:'FAILED'});
      return reply({cmd:m.cmd,ok:false,err:'commande inconnue'});
    }
    const fake = { addEventListener(){}, requestPort: async () => ({
      open: async()=>{}, close: async()=>{}, setSignals: async()=>{},
      readable: new ReadableStream({ start(c) {
        push = (s) => c.enqueue(enc.encode(s));
        setTimeout(()=>push('=== DoliExpert Timeclock V2.1 ===\r\n'), 300);
        setTimeout(()=>push('WIFI Tentative avec les identifiants configures (SSID: ClanCampbell)\r\n'), 1500);
        setTimeout(()=>push('WIFI Echec avec les identifiants configures, passage au portail.\r\n'), 16000);
        setTimeout(()=>push('*wm:StartAP with SSID: DoliPointage-Setup\r\n'), 17000);
        setTimeout(()=>{ booted = true; push('Pret.\r\n'); }, BOOT_MS);
      }}),
      writable: new WritableStream({ write(chunk) {
        new TextDecoder().decode(chunk).split(/[\r\n]/).filter(Boolean).forEach(onLine);
      }})
    })};
    Object.defineProperty(navigator, 'serial', { value: fake, configurable: true });
  });

  await page.goto(PAGE);
  await page.click('#btnConnect');

  console.log('\n[1] Pendant que la pointeuse demarre (30 s de silence)');
  await page.waitForTimeout(27000);
  const ban = await page.textContent('#banner');
  check(ban.includes('En attente de la pointeuse'), "la page annonce qu'elle patiente, sans declarer d'echec");
  check(!ban.includes('ne repond pas'), "aucun message d'echec premature");
  check(/\d+ s\)/.test(ban), "un compteur indique le temps ecoule");
  check(await page.isDisabled('#btnSave'), "Enregistrer reste inactif tant que rien n'est charge");

  console.log('\n[2] Des que la pointeuse repond');
  await page.waitForSelector('#form input[data-key="wifi_ssid"]', { timeout: 20000 });
  check(true, "le formulaire se charge automatiquement, sans clic");
  check((await page.inputValue('#form input[data-key="site_name"]')) === 'CM SERVICES', "valeurs reelles chargees");
  check((await page.textContent('#fwLine')).includes('firmware 2.1'), "version du firmware affichee");
  check(!(await page.isDisabled('#btnSave')), "Enregistrer devient actif");
  const b2 = await page.textContent('#banner');
  check(b2.includes('Pointeuse detectee'), "confirmation affichee");
  const hellos = (await page.evaluate(() => window.__sent)).filter(l => l.includes('"hello"')).length;
  check(hellos >= 15, "la page a rappele la pointeuse en continu (" + hellos + " appels)");

  console.log('\n' + (fails ? 'ECHEC' : 'TOUT PASSE') + '  ' + (total - fails) + '/' + total + ' assertions\n');
  await browser.close();
  process.exit(fails ? 1 : 0);
})();
