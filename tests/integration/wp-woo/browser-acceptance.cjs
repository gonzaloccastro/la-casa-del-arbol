/* Real Chrome/CDP acceptance, no npm packages. Started inside the runner's PHP Job Object. */
'use strict';
const fs = require('node:fs');
const path = require('node:path');
const { spawn } = require('node:child_process');
const assert = require('node:assert/strict');
const root = fs.realpathSync(process.argv[2]);
const id = fs.readFileSync(path.join(root, 'owner.id'), 'utf8').trim();
assert.equal(path.basename(root), 'lcda-mysql-' + id);
const manifest = JSON.parse(fs.readFileSync(path.join(root, 'browser.json')));
assert.equal(new URL(manifest.url).hostname, '127.0.0.1');
const evidence = path.join(path.dirname(root), 'lcda-browser-evidence-' + id + '-' + Date.now());
fs.mkdirSync(evidence); // Unique run; never overwrite another run's evidence.
const profile = path.join(root, 'chrome-acceptance-' + Date.now());
const log = fs.openSync(path.join(root, 'chrome-acceptance.log'), 'w');
const chrome = spawn('C:/Program Files/Google/Chrome/Application/chrome.exe', [
  '--headless', '--disable-gpu', '--no-first-run', '--disable-background-networking',
  '--disable-component-update', '--disable-sync', '--remote-debugging-address=127.0.0.1',
  '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank'
], { windowsHide: true, stdio: ['ignore', log, log] });
let launchError;
chrome.on('error', error => { launchError = error; });
const delay = ms => new Promise(resolve => setTimeout(resolve, ms));
let socket, sequence = 0, failure = null;
const pending = new Map(), consoleErrors = [], networkErrors = [], external = [], requests = [], checks = [];
function check(value, label) { assert.ok(value, label); checks.push(label); console.log('PASS ' + label); }
function call(method, params = {}) {
  return new Promise((resolve, reject) => {
    const n = ++sequence;
    const timer = setTimeout(() => { pending.delete(n); reject(new Error('CDP timeout: ' + method)); }, 20000);
    pending.set(n, { resolve, reject, timer });
    socket.send(JSON.stringify({ id: n, method, params }));
  });
}
async function evaluate(expression) {
  const result = await call('Runtime.evaluate', { expression, awaitPromise: true, returnByValue: true });
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
  return result.result.value;
}
async function until(expression) {
  for (let n = 0; n < 600; n++) {
    try { if (await evaluate(expression)) return; } catch (e) { if (!/context|navigat/i.test(e.message)) throw e; }
    await delay(100);
  }
  throw new Error('Page condition timed out: ' + expression);
}
async function navigate(url, selector = 'body') {
  const marker = String(++sequence);
  await evaluate(`window.__qaNavigation = ${JSON.stringify(marker)}`);
  await call('Page.navigate', { url });
  await until(`window.__qaNavigation !== ${JSON.stringify(marker)} && location.pathname === ${JSON.stringify(new URL(url).pathname)} && document.readyState === 'complete' && !!document.querySelector(${JSON.stringify(selector)})`);
  await delay(200);
}
async function click(selector, next) {
  const marker = String(++sequence);
  await evaluate(`window.__qaNavigation = ${JSON.stringify(marker)}; document.querySelector(${JSON.stringify(selector)}).click()`);
  if (next) await until(`window.__qaNavigation !== ${JSON.stringify(marker)} && document.readyState === 'complete' && (${next})`);
}
async function fill(values) {
  await evaluate(`(() => { const values = ${JSON.stringify(values)}; for (const [name, value] of Object.entries(values)) {
    const input = document.getElementsByName(name)[0]; if (!input) throw new Error('Missing input ' + name);
    input.value = value; input.dispatchEvent(new Event('input', { bubbles:true })); input.dispatchEvent(new Event('change', { bubbles:true }));
  } })()`);
}
async function capture(name, width) {
  await call('Emulation.setDeviceMetricsOverride', { width, height: 900, deviceScaleFactor: 1, mobile: width < 768 });
  await evaluate(`new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve)))`);
  // Load below-fold and horizontal-rail images before full-page evidence.
  await evaluate(`Promise.all(Array.from(document.images, img => { img.loading = 'eager'; return img.decode().catch(() => {}); }))`);
  await evaluate('document.fonts.ready'); await delay(150);
  const metrics = await evaluate(`({width:innerWidth, scroll:document.documentElement.scrollWidth, h1:document.querySelectorAll('h1').length,
    fonts:document.fonts.status, title:document.title, bodyFont:getComputedStyle(document.body).fontFamily})`);
  check(metrics.scroll <= metrics.width, name + ' no horizontal overflow at ' + width);
  if (name.startsWith('agenda')) check(await evaluate(`getComputedStyle(document.querySelector('.lcda-event-grid--agenda')).columnCount === '${width < 768 ? 1 : 3}'`), name + ' responsive column count at ' + width);
  check(await evaluate(`Array.from(document.images).every(img => img.complete && img.naturalWidth > 0)`), name + ' images loaded at ' + width);
  if (name === 'event') {
    check(await evaluate(`(() => {
      const box = s => document.querySelector(s).getBoundingClientRect();
      const back = box('.lcda-back-link'), title = box('.lcda-event-detail__title'), meta = box('.lcda-event-detail .lcda-event-meta');
      const poster = box('.lcda-event-detail__poster'), description = box('.lcda-event-detail__description'), selector = box('.casa-ticket-selector');
      return document.querySelectorAll('.casa-ticket-selector').length === 1 && document.querySelectorAll('h1').length === 1 &&
        (${width} < 768 ? back.bottom <= title.top && title.bottom <= meta.top && meta.bottom <= poster.top && poster.bottom <= description.top && description.bottom <= selector.top
        : poster.right < title.left && Math.abs(poster.top - document.querySelector('.lcda-event-detail__info').getBoundingClientRect().top) < 2);
    })()`), 'Single content order and unique selector at ' + width);
  }
  // Allow focused buyer UX runs to retain all checks without unrelated screenshots.
  if (process.env.LCDA_QA_BUYER_UX === '1' && !['event', 'checkout', 'pending'].includes(name)) return;
  // Native viewport tiles avoid Chrome full-page capture changing responsive
  // layout/rasterization. Preserve the 900px viewport; overlap tiles by 100px.
  const height = await evaluate('document.documentElement.scrollHeight');
  for (let y = 0, part = 0; y < height; y += 800, part++) {
    await evaluate(`window.scrollTo({left:0, top:${y}, behavior:'instant'}); new Promise(r => requestAnimationFrame(() => requestAnimationFrame(r)))`);
    await delay(150);
    const shot = await call('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
    fs.writeFileSync(path.join(evidence, name + '-' + width + (part ? '-part' + (part + 1) : '') + '.png'), Buffer.from(shot.data, 'base64'));
  }
  await evaluate(`window.scrollTo({left:0, top:0, behavior:'instant'})`);
  fs.writeFileSync(path.join(evidence, name + '-' + width + '.json'), JSON.stringify(metrics, null, 2));
}
async function login(user) {
  await call('Network.clearBrowserCookies');
  await navigate(manifest.url + '/wp-login.php?redirect_to=' + encodeURIComponent(manifest.url + '/wp-admin/edit.php?post_type=casa_evento&page=casa-eventos-operational'), '#user_login');
  await fill({ log: user, pwd: manifest.password });
  await click('#wp-submit', `location.pathname.includes('/wp-admin/') && document.readyState === 'complete'`);
}
async function createEvent(role) {
  await navigate(manifest.url + '/wp-admin/edit.php?post_type=casa_evento&page=casa-eventos-operational', '#e32-title');
  const category = await evaluate(`Array.from(document.querySelector('#e32-category_ids').options).find(o=>o.value && o.value !== '__preserve').value`);
  const date = new Date(Date.now() + 21 * 86400000).toISOString().slice(0,16);
  await fill({ 'fields[title]': 'QA ' + role + ' event', 'fields[start]': date, 'fields[category_ids]': category,
    'fields[access_mode]': 'tickets', 'fields[entry_kind]': 'paid', 'fields[capacity]': '25' });
  await click('button[value=save_draft]', `document.body.innerText.includes('Borrador guardado.')`);
  const eventId = await evaluate(`document.querySelector('.casa-operational-editorial input[name=event_id]').value`);
  check(Number(eventId) > 0, role + ' creates draft through real handler');
  await fill({ 'ticket_fields[name]': 'General QA', 'ticket_fields[price]': '100.00', 'ticket_fields[capacity]': '10', 'ticket_fields[maximum]': '5' });
  await click('.casa-ticket-form input[type=checkbox]');
  await click('.casa-ticket-form button', `document.body.innerText.includes('Tipo guardado.')`);
  await evaluate(`document.querySelector('.casa-ticket-card').open = true`);
  await fill({ 'ticket_fields[price]': '125.00', 'ticket_fields[capacity]': '9' });
  await click('.casa-ticket-form button', `document.body.innerText.includes('Tipo guardado.')`);
  await until(`document.querySelector('.casa-ticket-form input[name="ticket_fields[price]"]').value === '125.00' && document.body.innerText.includes('Tipo guardado.')`);
  await navigate(manifest.url + '/wp-admin/edit.php?post_type=casa_evento&page=casa-eventos-operational&event_id=' + eventId, '#e32-title');
  check(await evaluate(`document.querySelector('.casa-ticket-form input[name="ticket_fields[price]"]').value === '125.00' && document.querySelector('.casa-ticket-form input[name="ticket_fields[capacity]"]').value === '9'`), role + ' ticket price and capacity persist');
  await fill({ 'fields[title]': 'QA ' + role + ' published event' });
  await click('button[value=publish]', `document.body.innerText.includes('Evento publicado.')`);
  check(await evaluate(`document.querySelector('#e32-title').value === ${JSON.stringify('QA ' + role + ' published event')}`), role + ' edits and publishes event');
}
async function main() {
  const portFile = path.join(profile, 'DevToolsActivePort');
  for (let i = 0; i < 100 && !fs.existsSync(portFile); i++) { if (launchError) throw launchError; if (chrome.exitCode !== null) throw new Error('Chrome exited'); await delay(100); }
  const port = Number(fs.readFileSync(portFile, 'utf8').split('\n')[0]);
  const target = await (await fetch(`http://127.0.0.1:${port}/json/new?about:blank`, { method: 'PUT' })).json();
  socket = new WebSocket(target.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => { socket.onopen = resolve; socket.onerror = reject; });
  socket.onmessage = event => {
    const msg = JSON.parse(event.data);
    if (msg.id) { const p = pending.get(msg.id); if (p) { clearTimeout(p.timer); pending.delete(msg.id); msg.error ? p.reject(new Error(msg.error.message)) : p.resolve(msg.result); } return; }
    if (msg.method === 'Runtime.exceptionThrown') consoleErrors.push(msg.params.exceptionDetails.text);
    if (msg.method === 'Runtime.consoleAPICalled' && msg.params.type === 'error') consoleErrors.push(msg.params.args.map(a => a.value).join(' '));
    if (msg.method === 'Network.responseReceived' && msg.params.response.status >= 400) networkErrors.push({ url: msg.params.response.url, status: msg.params.response.status });
    if (msg.method === 'Network.requestWillBeSent' && msg.params.request.method === 'POST') requests.push(msg.params.request);
    if (msg.method === 'Fetch.requestPaused') {
      const request = msg.params;
      if (!request.request.url.startsWith(manifest.url + '/') && !request.request.url.startsWith('data:')) {
        external.push(request.request.url); call('Fetch.failRequest', { requestId: request.requestId, errorReason: 'BlockedByClient' }).catch(() => {});
      } else call('Fetch.continueRequest', { requestId: request.requestId }).catch(() => {});
    }
  };
  await call('Page.enable'); await call('Runtime.enable'); await call('Network.enable');
  await call('Fetch.enable', { patterns: [{ urlPattern: '*' }] });
  for (const [name, url, selector] of [['home', manifest.home, '.lcda-hero'], ['agenda', manifest.agenda + '?mes=' + manifest.agenda_month, '.lcda-event-card'], ['event', manifest.event, '.casa-ticket-selector']]) {
    await navigate(url, selector);
    check(await evaluate(`!!document.querySelector('link[href*="la-casa-del-arbol/assets/css/"]')`), name + ' uses real theme CSS');
    check(await evaluate(`document.documentElement.lang === 'es-AR'`), name + ' renders with es_AR locale');
    if (name === 'agenda') {
      check(await evaluate(`document.querySelectorAll('.lcda-event-card--full').length === 6 && document.querySelectorAll('.lcda-filter-chip').length === 6`), 'Agenda has six events across five cultural categories');
      const month = new Intl.DateTimeFormat('es-AR', { month: 'long', timeZone: 'UTC' }).format(new Date(manifest.agenda_month + '-15T12:00:00Z'));
      check(await evaluate(`document.querySelector('h1').textContent.toLocaleLowerCase('es-AR').includes(${JSON.stringify(month)})`), 'Agenda renders the Spanish month');
    }
    if (name === 'event') {
      check(await evaluate(`(() => { const time = document.querySelector('.lcda-event-detail time');
        const day = new Intl.DateTimeFormat('es-AR', { weekday: 'long', timeZone: 'America/Argentina/Buenos_Aires' }).format(new Date(time.dateTime));
        return time.textContent.toLocaleLowerCase('es-AR').includes(day); })()`), 'Event renders the Spanish weekday');
    }
    await capture(name, 1440); await capture(name, 390);
    if (name === 'home') {
      await click('[data-lcda-menu-open]'); check(await evaluate(`document.querySelector('#lcda-mobile-menu').open`), 'mobile menu opens');
      await call('Input.dispatchKeyEvent', { type: 'rawKeyDown', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27, nativeVirtualKeyCode: 27 });
      await call('Input.dispatchKeyEvent', { type: 'keyUp', key: 'Escape', code: 'Escape', windowsVirtualKeyCode: 27, nativeVirtualKeyCode: 27 });
      await until(`!document.querySelector('#lcda-mobile-menu').open`);
      check(await evaluate(`document.querySelectorAll('.lcda-event-card--featured').length === 4`), 'four featured events appear on Home');
      await click('a[href="' + manifest.agenda + '"]', `!!document.querySelector('.lcda-agenda-header')`);
      check(true, 'Home navigation opens the real Agenda');
    } else if (name === 'agenda') {
      await click('a[href="' + manifest.visual_events[0].url + '"]', `!!document.querySelector('.lcda-event-detail')`);
      check(true, 'Agenda card opens the real Event template');
      await click('.lcda-back-link a', `!!document.querySelector('.lcda-agenda-header')`);
      check(await evaluate(`document.querySelectorAll('.lcda-event-card--full').length === 6`), 'Event back link restores its Agenda month');
    }
  }
  for (const [name, url, selector] of [
    ['event-long-title', manifest.visual_events[2].url, '.lcda-event-detail'],
    ['agenda-one-event', manifest.one_event_agenda, '.lcda-event-card--full']
  ]) {
    await navigate(url, selector);
    if (name === 'agenda-one-event') check(await evaluate(`document.querySelectorAll('.lcda-event-card--full').length === 1 && document.querySelector('.lcda-filter-chip.is-active').textContent.trim() === 'Cine'`), 'Cine filter isolates the one-event edge case');
    else check(await evaluate(`document.querySelector('h1').textContent === ${JSON.stringify(manifest.visual_events[2].title)}`), 'long title is rendered in full');
    await capture(name, 1440); await capture(name, 390);
  }
  await navigate(manifest.event, '.casa-ticket-selector');
  const quantity = 'lines[' + manifest.type_id + ']';
  await fill({ [quantity]: '2' });
  check(await evaluate(`document.querySelector('[data-casa-ticket-total]').textContent.includes('200')`), 'quantity update computes ARS 200 display');
  await fill({ [quantity]: '1' });
  check(await evaluate(`document.querySelector('[data-casa-ticket-total]').textContent.includes('100')`), 'single ticket displays ARS 100');
  const startFields = await evaluate(`Object.fromEntries(new FormData(document.querySelector('.casa-ticket-selector')))`);
  await click('.casa-ticket-selector button[type=submit]', `document.body.innerText.includes('Datos de compra') || document.body.innerText.includes('Solicitud inválida')`);
  fs.writeFileSync(path.join(root, 'buyer-request-private.json'), JSON.stringify(requests, null, 2));
  const sentStart = requests.find(r => new URLSearchParams(r.postData).get('action') === 'lcda_ticket_start');
  assert.deepEqual(Object.fromEntries(new URLSearchParams(sentStart?.postData)), startFields);
  check(true, 'raw browser POST preserves action, event, request key, nonce and quantities');
  check(await evaluate(`document.body.innerText.includes('Datos de compra')`), 'real browser POST creates reservation and opens buyer form');
  check(await evaluate(`['ARS 100.00','ARS 15.00','ARS 115.00'].every(s => document.body.innerText.includes(s))`), 'server breakdown ARS 100 + 15 = 115');
  check(await evaluate(`(() => { const summary = document.querySelector('.casa-checkout-page__summary');
    return summary && summary.querySelector('strong').textContent.trim() && summary.querySelector('time').dateTime &&
      summary.querySelector('li').textContent.includes('Cantidad: 1') && summary.getBoundingClientRect().bottom <= document.querySelector('.casa-checkout-form').getBoundingClientRect().top &&
      document.body.innerText.includes('reserva es temporal') && document.body.innerText.includes('QA, sin pago') && !document.body.innerText.includes('Continuar al pago'); })()`), 'event, date and quantity precede buyer form with temporary reservation and QA copy');
  await capture('checkout', 1440); await capture('checkout', 390);
  const purchase = await evaluate(`Object.fromEntries(new FormData(document.querySelector('.casa-checkout-form')))`);
  await fill({ first_name: 'QA', last_name: 'Browser', email: 'browser@example.invalid', phone: '+54 11 5555 0101' });
  await click('.casa-checkout-form button', `document.body.innerText.includes('Pedido pendiente')`);
  check(await evaluate(`['ARS 100.00','ARS 15.00','ARS 115.00','El pago online todavía no está disponible'].every(s => document.body.innerText.includes(s))`), 'pending unpaid page shows frozen total and disabled payment');
  await capture('pending', 1440); await capture('pending', 390);
  check(await evaluate(`document.querySelector('form button').getBoundingClientRect().height >= 44`), 'buyer-status button meets mobile touch target');
  const cookies = (await call('Network.getCookies', { urls: [manifest.url] })).cookies;
  fs.writeFileSync(path.join(root, 'buyer-result.json'), JSON.stringify({ ...purchase, secret: cookies.find(c => c.name === 'lcda_ticket_session').value }));
  await click('form button', `document.body.innerText.includes('Estado') || document.body.innerText.includes('estado de')`);
  await capture('buyer-status', 1440); await capture('buyer-status', 390);
  // Negative controls exercise the same real HTTP handler, never alter its guards.
  const denied = await evaluate(`(async () => { const fields = ${JSON.stringify(startFields)}; fields.checkout_nonce = '0'.repeat(64);
    const r = await fetch('/wp-admin/admin-post.php', {method:'POST',body:new URLSearchParams(fields)}); return {status:r.status,text:await r.text()}; })()`);
  check(denied.status === 403 && denied.text.includes('Solicitud inválida'), 'tampered CSRF remains rejected');
  await call('Network.setCookie', { name: 'lcda_ticket_session', value: 'b'.repeat(64), url: manifest.url, path: '/', httpOnly: true, sameSite: 'Lax' });
  const staleSession = await evaluate(`(async () => {const r=await fetch('/wp-admin/admin-post.php',{method:'POST',body:new URLSearchParams(${JSON.stringify(startFields)})});return {status:r.status,text:await r.text()};})()`);
  check(staleSession.status === 403 && staleSession.text.includes('Solicitud inválida'), 'stale form with changed session reproduces exact CSRF rejection');
  const foreignStatus = await evaluate(`fetch('/wp-admin/admin-post.php', {method:'POST',body:new URLSearchParams(${JSON.stringify({action:'lcda_ticket_status',event_id:purchase.event_id,reservation_id:purchase.reservation_id,request_key:purchase.request_key})})}).then(r=>r.status)`);
  check(foreignStatus === 403, 'request key alone cannot reveal buyer status to another session');
  await login('qa-admin');
  await navigate(manifest.url + '/wp-admin/edit.php?post_type=casa_evento&page=casa-eventos-operational&event_id=' + manifest.event_id, '.casa-operational');
  await capture('admin-event', 1440);
  const exported = await evaluate(`(async()=>{const f=document.querySelector('#casa-buyer-export form'); const r=await fetch(f.getAttribute('action'),{method:'POST',body:new URLSearchParams(new FormData(f))});
    const bytes=new Uint8Array(await r.arrayBuffer()); return {status:r.status,type:r.headers.get('content-type'),data:btoa(Array.from(bytes,b=>String.fromCharCode(b)).join(''))};})()`);
  fs.writeFileSync(path.join(evidence, 'export-response.json'), JSON.stringify({status:exported.status,type:exported.type,prefix:Buffer.from(exported.data,'base64').subarray(0,200).toString()},null,2));
  check(exported.status === 200 && exported.type.includes('spreadsheetml') && Buffer.from(exported.data,'base64').subarray(0,2).toString() === 'PK', 'administrator downloads real door XLSX handler');
  fs.writeFileSync(path.join(evidence, 'door.xlsx'), Buffer.from(exported.data,'base64'));
  for (const [name, page] of [['payments','casa-eventos-payments'], ['refunds','casa-eventos-refunds']]) {
    await navigate(manifest.url + '/wp-admin/admin.php?page=' + page);
    check(await evaluate(`!document.body.innerText.includes('Sorry, you are not allowed')`), 'administrator ' + name + ' screen');
    await capture(name, 1440);
  }
  await createEvent('administrator');
  await login('qa-programador');
  await until(`!!document.querySelector('.casa-operational')`);
  check(await evaluate(`!!document.querySelector('#e32-title')`), 'organizer login reaches event creation form');
  await capture('organizer', 390);
  await createEvent('organizer');
  for (const page of ['casa-eventos-payments', 'casa-eventos-refunds']) {
    const status = await evaluate(`fetch('/wp-admin/admin.php?page=${page}').then(r=>r.status)`);
    check(status === 403, 'organizer denied ' + page);
  }
  const exportDenied = await evaluate(`fetch('/wp-admin/admin-post.php', {method:'POST',body:new URLSearchParams({action:'lcda_event_buyers_export',event_id:'${manifest.event_id}'})}).then(r=>r.status)`);
  check(exportDenied === 403, 'organizer denied buyer XLSX');
  check(consoleErrors.length === 0, 'no browser JavaScript exceptions');
  check(networkErrors.length === 6 && networkErrors.every(r => r.status === 403), 'only the six expected CSRF and permission denials return HTTP errors');
  check(external.length === 0, 'no unexpected external page requests');
}
main().then(() => { console.log('EVIDENCE ' + evidence); }).catch(error => { failure = error.message; console.error(error.stack); process.exitCode = 1; }).finally(async () => {
  fs.writeFileSync(path.join(evidence, 'results.json'), JSON.stringify({ checks, failure, consoleErrors, networkErrors, external }, null, 2));
  if (socket?.readyState === 1) { await call('Browser.close').catch(() => {}); socket.close(); }
  else if (!launchError && chrome.exitCode === null) { chrome.kill(); }
  for (let i = 0; i < 100 && chrome.exitCode === null; i++) await delay(100);
  if (chrome.exitCode === null) { console.error('Chrome exit uncertain; parent Job Object must terminate it.'); process.exitCode = 1; }
  fs.closeSync(log);
});
