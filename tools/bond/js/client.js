// CW-1308: a page as a browser has it (jsdom): the real app.js in the page the real PHP drew, its requests answered by that PHP over HTTP (BondScanServeTest.php).
// Every key goes to what has the cursor, as a scanner's do. CW_APP: the app.js; CW_PORT: where the PHP answers; CW_JSDOM: jsdom's folder when it is not
// installed beside this file.
'use strict';
const http = require('http');
const fs = require('fs');
const { JSDOM, VirtualConsole } = require(process.env.CW_JSDOM || 'jsdom');
const PORT = parseInt(process.env.CW_PORT || '18738', 10);
const APP = fs.readFileSync(process.env.CW_APP || require('path').join(__dirname, '../../../public/ui/assets/app.js'), 'utf8');
const HOST = 'https://cw-ui.review.invalid';
const wait = (ms) => new Promise((r) => setTimeout(r, ms));
const raw = (method, path, body, headers) => new Promise((ok, no) => {
  const data = body === undefined ? null : Buffer.from(body);
  const q = http.request({ host: '127.0.0.1', port: PORT, method, path, headers: Object.assign({}, headers, data ? { 'content-length': data.length } : {}) }, (r) => {
    const parts = [];
    r.on('data', (d) => parts.push(d));
    r.on('end', () => ok({ status: r.statusCode, headers: r.headers, body: Buffer.concat(parts).toString('utf8') }));
  });
  q.on('error', no);
  if (data) { q.write(data); }
  q.end();
});
const api = async (op, a) => {
  const r = await raw('POST', '/__api', JSON.stringify(Object.assign({ op }, a || {})));
  if (r.status !== 200) { throw new Error('api ' + op + ' ' + r.status + ' ' + r.body.slice(0, 300)); }
  return JSON.parse(r.body);
};
const enc = (pairs) => pairs.map(([k, v]) => encodeURIComponent(k) + '=' + encodeURIComponent(String(v).replace(/\r?\n/g, '\r\n'))).join('&');

// open(path), or a form sent. Everything asked of the server is in page.sent (method, path, status). hold / drop / fake: a request waits (letGo()), gets no
// answer, gets this one.
class Page {
  constructor(who) { this.who = who || 'stock_controller'; this.sent = []; this.errors = []; this.scrolls = []; this.held = []; this.nav = null; this.busy = 0; }
  async open(path) { const r = await raw('GET', path, undefined, { 'x-who': this.who, accept: 'text/html' }); this.sent.push({ m: 'GET', path, status: r.status }); await this.draw(path, r); return this; }
  async go(method, path, body) { // a navigation, redirects followed
    let r = await raw(method, path, body, { 'x-who': this.who, accept: 'text/html' }); let at = path;
    this.sent.push({ m: method, path, status: r.status });
    for (let i = 0; i < 5 && r.status >= 300 && r.status < 400; i++) { at = r.headers.location; r = await raw('GET', at, undefined, { 'x-who': this.who }); this.sent.push({ m: 'GET', path: at, status: r.status }); }
    await this.draw(at, r);
  }
  async draw(path, r) {
    if (this.dom) { this.dom.window.close(); }
    this.status = r.status; this.path = path;
    const vc = new VirtualConsole(); const page = this;
    vc.on('jsdomError', (e) => { if (!/Not implemented/.test(e.message)) { this.errors.push(String(e.stack || e.message).slice(0, 700)); } });
    vc.on('error', (e) => this.errors.push('console: ' + String(e).slice(0, 300)));
    this.dom = new JSDOM(r.body, { url: HOST + path, runScripts: 'outside-only', pretendToBeVisual: true, virtualConsole: vc });
    const w = this.dom.window; const doc = w.document; this.w = w; this.doc = doc; const el = w.HTMLElement.prototype; const width = this.phone ? 360 : 1280;
    const hidden = (x) => { for (let e = x; e && e.nodeType === 1; e = e.parentElement) { if (e.hidden || (e.style && e.style.display === 'none') || (e.tagName === 'DETAILS' && !e.open && e !== x)) { return true; } } return !x.isConnected; };
    const get = (name, f) => Object.defineProperty(el, name, { configurable: true, get: f });
    get('offsetParent', function () { return hidden(this) ? null : doc.body; }); get('clientWidth', () => width); get('clientHeight', () => 800);
    el.getClientRects = function () { return hidden(this) ? [] : [{ top: 0, bottom: 10 }]; };
    el.getBoundingClientRect = function () { return hidden(this) ? { top: 0, bottom: 0, left: 0, right: 0, width: 0, height: 0 } : { top: 100, bottom: 130, left: 50, right: 350, width: 300, height: 30 }; };
    el.scrollIntoView = function () { page.scrolls.push(['into', this.id || this.tagName]); };
    w.scrollTo = () => {}; w.innerWidth = width; w.innerHeight = 800; w.navigator.sendBeacon = () => true;
    w.matchMedia = (q) => ({ matches: /min-width: 700px|pointer: fine/.test(q) && !page.phone, addEventListener() {}, addListener() {}, removeEventListener() {} });
    if (this.phone) { const v = new w.EventTarget(); v.offsetTop = 0; v.height = this.phone.height; v.width = width; w.visualViewport = v; }
    w.fetch = (url, o) => page.fetch(String(url), o || {});
    w.HTMLFormElement.prototype.submit = function () { page.leave(this, null); };
    w.addEventListener('submit', (ev) => { if (!ev.defaultPrevented) { ev.preventDefault(); page.leave(ev.target, ev.submitter || null); } });
    // As a browser: what was typed is told as a change when the cursor leaves, also by a script's focus()
    const focus = el.focus;
    el.focus = function (o) { const was = doc.activeElement; if (was && was !== this) { page.told(was); } focus.call(this, o); };
    if (this.before) { this.before(w); }
    w.eval(APP);
    const auto = doc.querySelector('[autofocus]'); // as a browser: after the scripts, only when nothing has the cursor
    if (auto && (!doc.activeElement || doc.activeElement === doc.body)) { auto.focus(); }
  }
  told(el) { if (el._typed) { el._typed = false; el.dispatchEvent(new this.w.Event('change', { bubbles: true })); } }
  leave(form, by) { // the browser's own sending of a form
    const method = (form.getAttribute('method') || 'get').toUpperCase(); const path = (by && by.getAttribute('formaction')) || form.getAttribute('action') || this.path;
    const f = [...new this.w.FormData(form)].filter(([, v]) => typeof v === 'string'); if (by && by.name) { f.push([by.name, by.value]); }
    this.nav = method === 'GET' ? this.go('GET', path + '?' + enc(f)) : this.go('POST', path, enc(f));
    return this.nav;
  }
  async fetch(url, o) {
    const path = url.replace(HOST, ''); const method = o.method || 'GET'; const rec = { m: method, path, status: 0 };
    if (/\/live$/.test(path.split('?')[0])) { return new Promise(() => {}); } // the poll of who is here
    const made = (status, body, at, moved) => ({ ok: status >= 200 && status < 300, status, type: 'basic', redirected: !!moved, url: HOST + (at || path), headers: { get: () => null }, text: async () => body, json: async () => JSON.parse(body) });
    if (this.hold && this.hold(rec)) { await new Promise((ok) => this.held.push(ok)); }
    if (this.drop && this.drop(rec)) { rec.status = 'dropped'; this.sent.push(rec); throw new TypeError('network'); }
    const fake = this.fake && this.fake(rec); if (fake) { rec.status = fake; this.sent.push(rec); return made(fake, '<p>no</p>'); }
    this.busy++; let r; let at = path;
    try { r = await raw(method, path, o.body === undefined || o.body === null ? undefined : String(o.body), { 'x-who': this.who, accept: 'text/html' }); } finally { this.busy--; }
    rec.status = r.status; this.sent.push(rec);
    if (r.status >= 300 && r.status < 400) { at = r.headers.location; r = await raw('GET', at, undefined, { 'x-who': this.who }); this.sent.push({ m: 'GET', path: at, status: r.status }); }
    return made(r.status, r.body, at, at !== path);
  }
  letGo() { const h = this.held; this.held = []; h.forEach((f) => f()); }
  $(s) { return this.doc.querySelector(s); }
  $$(s) { return [...this.doc.querySelectorAll(s)]; }
  key(el, key, clock) { // clock: when the key itself was pressed, as a browser tells it, however busy the page is
    const e = new this.w.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true }); Object.defineProperty(e, 'timeStamp', { value: clock || Date.now() }); el.dispatchEvent(e);
    if (key === 'Enter' && !e.defaultPrevented && el.form && el.tagName === 'INPUT') { const b = [...el.form.elements].find((x) => x.type === 'submit' && !x.disabled); if (b) { b.click(); } }
    return e;
  }
  put(el, text, how) { // into a box, over what is selected in it
    el.dispatchEvent(new this.w.InputEvent('beforeinput', { bubbles: true, cancelable: true, data: text, inputType: how }));
    const from = el.selectionStart; const next = el.value.slice(0, from) + text + el.value.slice(el.selectionEnd);
    if (el.maxLength > 0 && next.length > el.maxLength) { return; }
    el._typed = true; el.value = next; el.setSelectionRange(from + text.length, from + text.length);
    el.dispatchEvent(new this.w.InputEvent('input', { bubbles: true, data: text, inputType: how }));
  }
  // A scanner: 8 thousandths of a second from key to key, each to what has the cursor (or to the page). end: the last key, '' for none. (A person: one call a key.)
  keys(text, end) {
    let clock = Date.now();
    for (const c of text) {
      const el = this.doc.activeElement || this.doc.body; const e = this.key(el, c, clock += 8);
      if (!e.defaultPrevented && el === this.doc.activeElement && el.tagName === 'INPUT') { this.put(el, c, 'insertText'); }
    }
    if (end !== '') { this.key(this.doc.activeElement || this.doc.body, end || 'Enter', clock + 8); }
  }
  async until(f, ms, what) { const end = Date.now() + (ms || 6000); while (Date.now() < end) { let v; try { v = f(); } catch (e) { v = false; } if (v) { return v; } await wait(25); } throw new Error('waited in vain: ' + (what || String(f)) + ' | ' + JSON.stringify(this.errors.slice(0, 2))); }
  async settle() { let n = -1; for (let i = 0; i < 100 && (this.sent.length !== n || this.busy > 0); i++) { n = this.sent.length; await wait(80); if (this.nav) { await this.nav; } } } // nothing on its way any more
  async press(b) { this.nav = null; this.told(this.doc.activeElement); b.focus(); b.click(); await wait(30); if (this.nav) { await this.nav; } }
}
let passes = 0; let fails = 0; let part = '';
const check = (what, ok, detail) => { console.log((ok ? 'PASS ' : 'FAIL ') + part + ' | ' + what + (ok ? '' : '  -- ' + JSON.stringify(detail === undefined ? '' : detail))); if (ok) { passes++; } else { fails++; } };
const same = (what, got, want) => check(what, JSON.stringify(got) === JSON.stringify(want), { got, want });
const only = process.argv.slice(2);
const section = async (name, fn) => { if (only.length && !only.includes(name)) { return; } part = name; try { await fn(); } catch (e) { check('the run stopped', false, String(e && e.stack).split('\n').slice(0, 5)); } };
const done = () => { console.log('TOTAL ' + passes + ' passed, ' + fails + ' failed'); process.exit(fails ? 1 : 0); };
module.exports = { Page, api, wait, check, same, section, done, raw };
