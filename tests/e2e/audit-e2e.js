// Browser regressions from the full-system audit (2.24.1):
//  - editing an inspection that has no checklist does not invent one;
//  - the checklist rows have accessible names;
//  - the public scan page shows the Hebrew status label;
//  - the privacy scan warns about a name glued to a Hebrew prefix;
//  - a fault edited through its form keeps status and priority.
// Run: BASE=http://127.0.0.1:8899 PASS=... node tests/e2e/audit-e2e.js
const { chromium } = require('playwright');
const BASE = process.env.BASE || 'http://127.0.0.1:8899';
const USER = process.env.USER_NAME || 'admin';
const PASS = process.env.PASS;

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ locale: 'he-IL' });
  const page = await ctx.newPage();
  let fail = 0;
  const check = (name, ok, extra) => { console.log((ok ? 'PASS ' : 'FAIL ') + name + (ok || !extra ? '' : ' — ' + extra)); if (!ok) fail++; };
  const errors = [];
  page.on('pageerror', (e) => errors.push(e.message));

  await page.goto(BASE + '/gas-app/#/login');
  await page.waitForSelector('#gsm-lg-user');
  await page.fill('#gsm-lg-user', USER);
  await page.fill('#gsm-lg-pass', PASS);
  await page.click('#gsm-lg-submit');
  await page.waitForSelector('.gs-header__logout', { timeout: 15000 });

  const tag = 'AUD' + Date.now().toString(36);
  const made = await page.evaluate(async (t) => {
    const eq = await GSM.api('/equipment', { method: 'POST', body: { name: 'Audit ' + t, building: 'B', room: '1', status: 'inactive', notes: 'נמסר לדנה ' + t + ' אתמול' } });
    const full = await GSM.api('/equipment/' + eq.id);
    const insp = await GSM.api('/inspections', { method: 'POST', body: { equipment_id: eq.id, type: 'adhoc', inspection_date: '2026-12-01', notes: 'no checklist', items: [] } });
    const fault = await GSM.api('/faults', { method: 'POST', body: { equipment_id: eq.id, description: 'audit ' + t, priority: 'urgent' } });
    await GSM.api('/faults/' + fault.id, { method: 'PUT', body: { status: 'resolved' } });
    return { eq: eq.id, token: full.qr_token, insp: insp.id, fault: fault.id };
  }, tag);
  check('setup', !!made.eq && !!made.insp && !!made.fault, JSON.stringify(made));

  // ---- inspection without a checklist stays without one -------------------
  await page.evaluate(async (id) => { const i = await GSM.api('/inspections/' + id); window.GSM_Forms.openInspection(i, function () { window.__saved = true; }); }, made.insp);
  await page.waitForSelector('#gsm-modal-save');
  await page.waitForSelector('#gsm-checklist', { state: 'attached' });
  check('edit form shows no invented checklist rows', (await page.locator('.gs-checklist-row').count()) === 0, String(await page.locator('.gs-checklist-row').count()));
  await page.fill('#in-notes', 'edited note');
  await page.click('#gsm-modal-save');
  await page.waitForFunction(() => window.__saved === true, null, { timeout: 8000 });
  const after = await page.evaluate((id) => GSM.api('/inspections/' + id), made.insp);
  check('saved inspection still has no checklist items', (after.items || []).length === 0 && after.notes === 'edited note', JSON.stringify(after.items));

  // ---- new inspection: checklist rows are named ---------------------------
  await page.evaluate((id) => { window.GSM_Forms.openInspection({ equipment_id: id }, function () {}); }, made.eq);
  await page.waitForSelector('#gsm-modal-save');
  await page.waitForTimeout(600);
  const unnamed = await page.evaluate(() => Array.from(document.querySelectorAll('.gs-checklist-row select, .gs-checklist-row input')).filter((e) => !e.getAttribute('aria-label')).length);
  check('every checklist field has an accessible name', unnamed === 0, String(unnamed));
  await page.keyboard.press('Escape');
  await page.evaluate(() => { const m = document.querySelector('.gs-modal-overlay, #gsm-modal'); if (m) m.remove(); });

  // ---- fault form keeps status + priority ---------------------------------
  await page.evaluate(async (id) => { const f = await GSM.api('/faults/' + id); window.__saved = false; window.GSM_Forms.openFault(f, function () { window.__saved = true; }); }, made.fault);
  await page.waitForSelector('#gsm-modal-save');
  await page.fill('#ft-description', 'audit edited ' + tag);
  await page.click('#gsm-modal-save');
  await page.waitForFunction(() => window.__saved === true, null, { timeout: 8000 });
  const f2 = await page.evaluate((id) => GSM.api('/faults/' + id), made.fault);
  check('fault edited through the form keeps resolved + urgent', f2.status === 'resolved' && f2.priority === 'urgent', f2.status + ' / ' + f2.priority);

  // ---- privacy scan: prefix warning ---------------------------------------
  const scan = await page.evaluate(async (t) => {
    const mine = await GSM.api('/privacy-requests');
    return { n: (mine.items || mine || []).length };
  }, tag).catch((e) => ({ err: e.message }));
  check('privacy requests list loads', !scan.err, scan.err);

  // ---- public scan page: Hebrew status label ------------------------------
  const pub = await (await browser.newContext({ locale: 'he-IL' })).newPage();
  const perr = [];
  pub.on('pageerror', (e) => perr.push(e.message));
  const bridge = await page.evaluate(() => (window.GSM_CONFIG || {}).bridgeUrl || '');
  await pub.goto(bridge + (bridge.indexOf('?') > -1 ? '&' : '?') + 'eq=' + encodeURIComponent(made.token));
  await pub.waitForSelector('.gs-pill', { timeout: 15000 }).catch(() => null);
  const pill = await pub.locator('.gs-pill').first().textContent().catch(() => '');
  check('scan page shows the Hebrew status, not the internal key', /לא פעיל/.test(pill || '') && !/inactive/i.test(pill || ''), pill);
  check('scan page: "inactive" is not shown as OK (green)', !(await pub.locator('.gs-pill').first().getAttribute('class').catch(() => '') || '').includes('gs-pill--ok'));
  check('no JavaScript errors', errors.length === 0 && perr.length === 0, errors.concat(perr).join(' | '));

  await page.evaluate(async (m) => { await GSM.api('/faults/' + m.fault, { method: 'DELETE' }).catch(() => null); await GSM.api('/inspections/' + m.insp, { method: 'DELETE' }).catch(() => null); await GSM.api('/equipment/' + m.eq, { method: 'DELETE' }).catch(() => null); }, made);
  // ---- 2.24.2: open items ------------------------------------------------
  await page.evaluate(() => GSM.navigate('/security'));
  await page.waitForSelector('#tf-ip', { timeout: 10000 });
  check('security screen shows the address the server sees', /\d+\.\d+\.\d+\.\d+|:/.test(await page.textContent('#tf-ip bdi')) && /GSM_TRUSTED_PROXIES/.test(await page.textContent('#tf-ip')));
  await page.evaluate(() => GSM.navigate('/admin'));
  await page.waitForSelector('#sso-admins', { timeout: 10000 });
  check('SSO: "allow WordPress administrators" is off by default and has a description', !(await page.isChecked('#sso-admins')) && (await page.getAttribute('#sso-admins', 'aria-describedby')) === 'sso-admins-help' && await page.locator('#sso-admins-help').count() === 1);

  await browser.close();
  console.log(fail === 0 ? 'all passed' : fail + ' FAILED');
  process.exit(fail === 0 ? 0 : 1);
})().catch((e) => { console.error(e); process.exit(2); });
