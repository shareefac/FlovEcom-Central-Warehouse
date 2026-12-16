// CW-1271 PLAN 7.5: the staff chat's script (app.js block "chat", from "  // chat: the staff chat" to "  // (chat ends here)") driven in node with
// dom.js, together with the live block (its poll carries the chat when due). Usage: node run_chat.js <app.js>. Fake clock, timers, fetch,
// localStorage, Web Locks; prints PASS/FAIL per check and exits 1 on any FAIL. Covers: one scheduler and its paces, the back-off, the
// hidden pace, the live handoff both ways; every request's address (no number, no id but a file's token); the wipe on 401, 403, another
// account, a sign-out in another tab, the back/forward cache; the merge by revision; the read marker; the sound; the title; the links.
'use strict';
const fs = require('fs');
const nodeCrypto = require('crypto');
const D = require('./dom.js');
const src = fs.readFileSync(process.argv[2], 'utf8');
const cut = (from, to) => { const a = src.indexOf(from); const b = src.indexOf(to); if (a < 0 || b < 0) { throw new Error('markers not found: ' + from); } return src.slice(a, b); };
const chatBlock = cut('  // chat: the staff chat', '  // (chat ends here)');
const liveBlock = cut('  // live drafts', '  // (live ends here)');
// the page's one fragment reader (its SENT, FRAGMENTS, LIVE_DOC, ALSO and fragment()): every save and fetch of a draft page goes through it (round 2, #2)
const fragBlock = cut('  var SENT = {', "  // By Item's quick match");
let fails = 0;
let passes = 0;
const check = (what, ok, detail) => { console.log((ok ? 'PASS ' : 'FAIL ') + what + (ok ? '' : '  -- ' + (detail === undefined ? '' : JSON.stringify(detail)))); if (ok) { passes++; } else { fails++; } };
const each = (list, fn) => { Array.prototype.forEach.call(list, fn); };
const { el, Ev } = D;
const flush = async () => { for (let i = 0; i < 8; i++) { await new Promise((r) => setImmediate(r)); } };
const ME = 7;
const W_ = { bubble: 'W-Chat', 'bubble-one': 'W-1 new', 'bubble-many': 'W-%s new', title: 'W-Chat', team: 'W-Team room', 'team-note': 'W-team note', 'private-note': 'W-only %s',
  people: 'W-People', 'off-mark': 'W-off', 'off-sentence': 'W-%s off', back: 'W-back', close: 'W-close', earlier: 'W-earlier', empty: 'W-empty', deleted: 'W-Message deleted',
  edited: 'W-edited', you: 'W-You', edit: 'W-Edit', delete: 'W-Delete', save: 'W-Save', cancel: 'W-Cancel', 'delete-ask': 'W-ask', 'delete-yes': 'W-yes', placeholder: 'W-ph',
  'placeholder-team': 'W-ph-team', send: 'W-Send', attach: 'W-attach', 'remove-file': 'W-remove', sending: 'W-sending', 'not-sent': 'W-not sent', 'send-again': 'W-again',
  'type-pdf': 'W-PDF', 'size-kb': '%s KB', 'size-mb': '%s MB', unread: '%s unread', today: 'W-Today', yesterday: 'W-Yesterday', 'sound-on': 'W-sound on',
  'sound-off': 'W-sound off', 'signed-out': 'W-signed out', failed: 'W-failed', loading: 'W-loading', 'too-big': 'W-big %s', 'too-long': 'W-long %s', 'link-failed': 'W-link failed',
  'show-photo': 'W-show photo', 'open-file': 'W-Open', retry: 'W-retry' };

const world = (opts = {}) => {
  const document = D.setup();
  const w = global.window;
  let clock = 5_000_000;
  let timers = [];
  let maxPending = 0;
  let ids = 0;
  // as browsers do: a delay above 2^31 - 1 ms is not kept, the timer fires at once (the live fault of 16 Dec 2026: a 30-day privacy time)
  w.setTimeout = (fn, ms) => { const t = { fn, at: clock + (ms > 2147483647 ? 0 : (ms || 0)), id: ++ids }; timers.push(t); maxPending = Math.max(maxPending, timers.length); return t.id; };
  w.clearTimeout = (id) => { timers = timers.filter((t) => t.id !== id); };
  const winListeners = {};
  w.addEventListener = (t, fn) => { (winListeners[t] = winListeners[t] || []).push(fn); };
  w.URLSearchParams = URLSearchParams;
  w.FormData = class { constructor() { this.e = []; } append(k, v) { this.e.push([k, typeof v === 'string' ? v : '[file]']); } entries() { return this.e[Symbol.iterator](); } };
  w.JSON = JSON;
  w.Promise = Promise;
  w.crypto = nodeCrypto.webcrypto;
  w.performance = { now: () => clock };
  w.AbortController = opts.noAbort ? undefined : AbortController;
  const store = {};
  w.localStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { if (opts.badStore) { throw new Error('quota'); } store[k] = String(v); },
    removeItem: (k) => { delete store[k]; } };
  let lockHeld = false;
  let lockBusy = 0; // the next n asks find the lock held by another tab
  let lockAsks = 0;
  w.navigator = opts.noLocks ? { sendBeacon: () => true } : { locks: { request: (name, o, fn) => { lockAsks++; const got = !lockHeld && lockBusy <= 0; if (lockBusy > 0) { lockBusy--; } if (got) { lockHeld = true; } return Promise.resolve(fn(got ? { name } : null)).then((v) => { if (got) { lockHeld = false; } return v; }); } },
    sendBeacon: () => true };
  const beeps = [];
  w.AudioContext = function () { this.currentTime = 0; this.destination = {}; this.createOscillator = () => ({ frequency: {}, connect() {}, start: (t) => beeps.push(t), stop() {} });
    this.createGain = () => ({ gain: { setValueAtTime() {}, linearRampToValueAtTime() {} }, connect() {} }); };
  w.matchMedia = () => ({ matches: !!opts.phone });
  w.ResizeObserver = undefined;
  document.documentElement.style = { setProperty: (k, v) => { document.documentElement.lift = v; } };
  document.visibilityState = 'visible';
  document.hasFocus = () => true;
  document.title = 'Page - Central Warehouse';
  const reqs = [];
  w.fetch = (u, o) => new Promise((resolve, reject) => {
    const body = o.body ? Object.fromEntries(o.body.entries()) : null;
    const p = { url: u, opts: o, body, resolve: (v) => { p.settled = true; resolve(v); }, reject: (e) => { p.settled = true; reject(e); }, settled: false, at: clock };
    if (o.signal) { o.signal.addEventListener('abort', () => p.reject(new Error('aborted'))); }
    reqs.push(p);
  });
  const realNow = Date.now;
  Date.now = () => clock;
  const realRandom = Math.random;
  Math.random = () => 0.5;
  const attrs = { 'data-chat': '', hidden: '', 'data-chat-me': String(ME), 'data-chat-poll': '/ui/chat/poll', 'data-chat-people': '/ui/chat/people', 'data-chat-history': '/ui/chat/history',
    'data-chat-send': '/ui/chat/send', 'data-chat-edit': '/ui/chat/edit', 'data-chat-delete': '/ui/chat/delete', 'data-chat-read': '/ui/chat/read', 'data-chat-file': '/ui/chat/file',
    'data-chat-ticket': '/ui/chat/ticket', 'data-chat-privacy-ms': String(opts.privacy || 1800000),
    'data-chat-go': '/ui/chat/go', 'data-chat-shut-ms': '15000', 'data-chat-open-ms': '4000', 'data-chat-hidden-ms': '60000', 'data-chat-idle-ms': '120000',
    'data-chat-active-ms': '60000', 'data-chat-max-ms': '30000', 'data-chat-slow-ms': '2000', 'data-chat-jitter-ms': '1000', 'data-chat-edit-s': '600',
    'data-chat-max-chars': '2000', 'data-chat-max-bytes': '10485760', 'data-chat-prefixes': opts.prefixes === undefined ? 'PO GRN CW' : opts.prefixes, 'data-chat-today': '2026-12-16',
    'data-chat-e-chat-failed': 'E-failed', 'data-chat-e-chat-person-off': 'E-person off', 'data-chat-e-chat-not-found': 'E-not found' };
  Object.entries(W_).forEach(([k, v]) => { attrs['data-chat-w-' + k] = v; });
  const bubble = el('button', { type: 'button', 'data-chat-bubble': '', 'aria-expanded': 'false' }, [el('span', { 'data-chat-count': '', hidden: '' })]);
  const count = bubble.children[0];
  const body = el('div', { 'data-chat-body': '' });
  body.scrollHeight = 0;
  const note = el('p', { 'data-chat-note': '', hidden: '' });
  const box = el('textarea', { 'data-chat-text': '' });
  const fileIn = el('input', { type: 'file', name: 'file', 'data-chat-file': '' });
  fileIn.files = [];
  const form = el('form', { 'data-chat-form': '', hidden: '' }, [el('input', { type: 'hidden', name: 'csrf', value: 'tok' }), el('div', { 'data-chat-picked': '', hidden: '' }), box, fileIn,
    el('button', { type: 'submit' }), el('ul', { 'data-chat-mentions': '', hidden: '' })]);
  const panel = el('section', { 'data-chat-panel': '', hidden: '' }, [el('button', { 'data-chat-back': '', hidden: '' }), el('h2', { 'data-chat-title': '' }),
    el('button', { 'data-chat-sound': '' }), el('button', { 'data-chat-close': '' }), el('p', { 'data-chat-sub': '', hidden: '' }), body, note, form]);
  // the icons the widget's markup holds for the script to copy (the chat's look, 16 Dec 2026)
  const icons = el('div', { 'data-chat-icons': '', hidden: '' }, ['pencil', 'bin', 'group'].map((n) => el('svg', { 'data-chat-icon': n, 'aria-hidden': 'true' }, [el('path', { d: 'M0 0' })])));
  const root = el('div', attrs, [icons, bubble, panel]);
  const signout = el('form', { class: 'signout' });
  document.body.appendChild(signout);
  const bars = el('div', {});
  document.body.appendChild(bars);
  if (opts.live) {
    const live = el('form', { id: 'po-form', 'data-live': '/ui/purchasing/orders/41/live', 'data-live-tab': '0123456789abcdef', 'data-live-v': '5', 'data-live-page': '/ui/purchasing/orders/41',
      'data-live-login': '/ui/login', 'data-live-ms': '10000', 'data-live-away-ms': '120000', 'data-live-stop-ms': '600000', 'data-live-max-ms': '30000', 'data-live-slow-ms': '2000',
      'data-live-active-ms': '60000', 'data-live-jitter-ms': '0', 'data-live-say-ms': '5000' }, [el('input', { type: 'hidden', name: 'csrf', value: 'tok' }), el('input', { type: 'hidden', name: 'version', value: '5' })]);
    document.body.appendChild(el('div', { 'data-live-here': '' }, [el('p', { 'data-live-who': '' }), el('p', { 'data-live-note': '' }), el('p', { 'data-live-say': '' })]));
    document.body.appendChild(live);
  }
  document.body.appendChild(root);
  const made = new Function('window', 'document', 'each', 'sendOnce', chatBlock + liveBlock + (opts.frag ? fragBlock + '\n  return { fragment: fragment };' : ''))(w, document, each, () => {}); // eslint-disable-line no-new-func -- our own app.js, read from the repo
  const W = {
    document, w, root, bubble, count, panel, body, note, box, form, fileIn, signout, store, reqs, beeps, bars,
    fragment: made ? made.fragment : null,
    lockBusy: (n) => { lockBusy = n; },
    lockAsks: () => lockAsks,
    pending: () => timers.length,
    soon: (ms) => timers.filter((t) => t.at - clock < ms).length, // timers due within ms (the privacy timer of round 2 is due at its full time)
    maxPending: () => maxPending,
    now: () => clock,
    nextAt: () => (timers.length ? Math.min(...timers.map((t) => t.at)) - clock : null),
    advance: (ms) => { const end = clock + ms; for (;;) { const due = timers.filter((t) => t.at <= end).sort((a, b) => a.at - b.at)[0]; if (!due) { break; } clock = due.at; timers = timers.filter((t) => t !== due); due.fn(); } clock = end; },
    fire: (t, ev) => { (winListeners[t] || []).forEach((fn) => fn(ev || { type: t })); },
    open: () => W.reqs.filter((r) => !r.settled),
    last: (url) => { const l = W.reqs.filter((r) => !url || r.url === url); return l[l.length - 1]; },
    reply: async (p, j, status = 200, extra = {}) => { p.resolve(Object.assign({ status, type: 'basic', redirected: false, json: () => Promise.resolve(j) }, extra)); await flush(); },
    key: () => { const ev = new Ev('keydown', { bubbles: true, key: 'a' }); ev.isTrusted = true; document.body.dispatchEvent(ev); },
    done: () => { Date.now = realNow; Math.random = realRandom; },
  };
  return W;
};
const msg = (o) => Object.assign({ p: '0'.repeat(31) + '1', n: 1, r: 1, by: 3, mine: 0, t: 'hello', d: 0, e: 0, at: '14:02', day: '2026-12-16', s: 0, m: 0 }, o);
const poll = (o = {}) => Object.assign({ me: ME, gen: 1, mode: 'on', pace: { shut: 15000, open: 4000, hidden: 60000 }, list: [{ c: 'team', kind: 'team', with: 0, unread: 0, notify: 0, last: 0 }],
  unread: 0, notify: 0 }, o);
const people = { me: ME, people: [{ id: 3, name: 'Fazil', on: true }, { id: 4, name: 'Moh', on: true }] };
const boot = async (W, make) => { await answerAll(W, make || auto); W.advance(600); await answerAll(W, make || auto); };
const answerAll = async (W, make) => { for (let i = 0; i < 20; i++) { const o = W.open(); if (o.length === 0) { return; } for (const p of o) { await W.reply(p, make(p)); } } };
const ticketsFor = (p) => { const out = {}; (p.body.k || '').split(',').filter(Boolean).forEach((k, i) => { out[k] = 'f'.repeat(30) + String(10 + i); }); return { tickets: out }; };
const auto = (p) => (p.url === '/ui/chat/people' ? people : (p.url === '/ui/chat/history' ? { me: ME, gen: 1, c: p.body.c, msgs: [], more: false, after: 0, last: 0 }
  : (p.url === '/ui/chat/ticket' ? ticketsFor(p) : (p.url === '/ui/chat/read' ? { me: ME, unread: 0 } : poll({ gen: Number((p.body && p.body.gen) || 1) })))));
const text = (e) => e._text + e.children.map(text).join('');
const said = (e) => e.attrs['aria-label'] || text(e); // a button's words: an icon button says them as its label (the chat's look, 16 Dec)
const btnOf = (root, words) => root.all().find((e) => e.tagName === 'BUTTON' && said(e) === words);

(async () => {
  // ---- 1. Start: shown, one timer for the poll, the people asked; the first poll's address and body ----------------------------------
  {
    const W = world();
    check('1 the widget shows', !W.root.hidden && W.document.body.cls().includes('chat-on'));
    check('1 the people asked at once (GET, passive)', W.reqs.length === 1 && W.reqs[0].url === '/ui/chat/people' && W.reqs[0].opts.method === 'GET', W.reqs.map((r) => r.url));
    check('1 one timer for the poll (and the privacy timer at its full time)', W.soon(1800000) === 1 && W.pending() === 2, [W.soon(1800000), W.pending()]);
    await W.reply(W.reqs[0], people);
    W.advance(600);
    const p = W.last('/ui/chat/poll');
    check('1 the poll: POST to its own address, no redirect followed', p && p.opts.method === 'POST' && p.opts.redirect === 'manual' && p.opts.credentials === 'same-origin');
    check('1 its body: no conversation, cursor 0, generation, passive', p && JSON.stringify(p.body) === JSON.stringify({ c: '', after: '0', gen: '1', active: '0', csrf: 'tok' }), p && p.body);
    await W.reply(p, poll({ list: [{ c: 'team', kind: 'team', with: 0, unread: 2, notify: 0 }, { c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], unread: 3, notify: 1 }));
    check('1 the number on the bubble and the tab title', text(W.count) === '3' && !W.count.hidden && W.document.title === '(3) Page - Central Warehouse', [text(W.count), W.document.title]);
    check('1 the bubble says it in words', W.bubble.getAttribute('aria-label') === 'W-3 new', W.bubble.getAttribute('aria-label'));
    check('1 the next poll at the shut pace (15 s, jitter spread)', W.soon(1800000) === 1 && W.nextAt() === 15000, W.nextAt());
    W.advance(15000);
    check('1 one poll at a time', W.open().length === 1);
    W.advance(20000);
    check('1 no second while one is out (within its 30 s deadline)', W.open().length === 1);
    W.open()[0].reject(new Error('offline'));
    await flush();
    check('1 no answer: the wait doubles', W.nextAt() === 30000, W.nextAt());
    W.done();
  }
  // ---- 2. Every request's address: only the chat's routes, nothing private in a URL (H4) ----------------------------------------------
  {
    const W = world();
    await answerAll(W, auto);
    W.bubble.click();
    await answerAll(W, auto);
    const team = W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room'));
    check('2 the list: the team room first, then people A-Z', team && text(W.body).indexOf('W-Team room') < text(W.body).indexOf('Fazil') && text(W.body).indexOf('Fazil') < text(W.body).indexOf('Moh'));
    team.click();
    await answerAll(W, (p) => (p.url === '/ui/chat/history' ? { me: ME, gen: 1, c: 'team', after: 9, last: 2, more: false, msgs: [msg({ n: 1, r: 4, t: 'see PO-000123 and GRN-000216 and SINV-000001 and https://x.example/PO-000124' }),
      msg({ p: '0'.repeat(31) + '2', n: 2, r: 9, by: ME, mine: 1, s: 300, t: 'mine', f: { k: 'a'.repeat(32), n: 'shelf.png', kind: 'photo', x: 'png', z: 2048, th: 1 } })] } : auto(p)));
    const links = W.body.all().filter((e) => e.cls().includes('chat-link'));
    check('2 links only for the page\'s prefixes', links.map(text).join(',') === 'PO-000123,GRN-000216', links.map(text));
    check('2 the text is text nodes and buttons, never markup', W.body.all().every((e) => !('innerHTML' in e.attrs)));
    const tk = W.reqs.find((r) => r.url === '/ui/chat/ticket');
    check('2 a photo: its thumbnail asked by a ticket (POST, the token in the body)', tk && tk.body.k === 'a'.repeat(32) && tk.body.v === 'thumb' && tk.opts.method === 'POST', tk && tk.body);
    const img = W.body.all().find((e) => e.tagName === 'IMG');
    check('2 ... then shown by its single-use ticket, never the token', img && img.src === '/ui/chat/file?t=' + 'f'.repeat(30) + '10', img && img.src);
    check('2 no address holds the file\'s token', W.reqs.every((r) => r.url.indexOf('a'.repeat(32)) < 0));
    links[0].click();
    await flush();
    const go = W.last('/ui/chat/go');
    check('2 a number is sent in the body, never the URL', go && go.url === '/ui/chat/go' && go.body.n === 'PO-000123', go && go.body);
    await W.reply(go, { to: '/ui/purchasing/orders/12' });
    const allUrls = W.reqs.map((r) => r.url);
    check('2 every address is one of the chat\'s, with no number or id', allUrls.every((u) => /^\/ui\/chat\/(poll|people|history|send|edit|delete|read|ticket|go)$/.test(u)), allUrls);
    check('2 the read marker: the highest number shown, in the body', W.reqs.some((r) => r.url === '/ui/chat/read' && r.body.c === 'team' && r.body.n === '2'), W.reqs.filter((r) => r.url === '/ui/chat/read').map((r) => r.body));
    check('2 my own message has Edit and Delete while its seconds last', !!btnOf(W.body, 'W-Edit') && !!btnOf(W.body, 'W-Delete'));
    W.advance(301000);
    await answerAll(W, auto);
    check('2 after its 10 minutes (counted from the answer): no buttons', !btnOf(W.body, 'W-Edit') && !btnOf(W.body, 'W-Delete'), text(W.body));
    W.done();
  }
  // ---- 3. Merge by revision; an old answer changes nothing; another generation is dropped (M7) ------------------------------------------
  {
    const W = world();
    await answerAll(W, auto);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await answerAll(W, (p) => (p.url === '/ui/chat/history' ? { me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ r: 5, t: 'edited words', e: 1 })] } : auto(p)));
    W.advance(5000);
    const pp = W.last('/ui/chat/poll');
    check('3 the open chat\'s poll says its cursor', pp && pp.body.c === 'p3' && pp.body.after === '5', pp && pp.body);
    await W.reply(pp, poll({ open: { c: 'p3', msgs: [msg({ r: 3, t: 'old words' })], after: 5, more: false } }));
    check('3 an older revision changes nothing', text(W.body).includes('edited words') && !text(W.body).includes('old words'), text(W.body));
    W.advance(5000);
    await W.reply(W.last('/ui/chat/poll'), poll({ gen: 99, open: { c: 'p3', msgs: [msg({ r: 8, t: 'other gen' })], after: 8 } }));
    check('3 an answer of another generation is dropped', !text(W.body).includes('other gen'));
    check('3 the open pace: 4 s', W.nextAt() === 4000 || W.nextAt() === 3000 || W.nextAt() === 5000, W.nextAt());
    W.done();
  }
  // ---- 4. The wipe (H3): 401, 403, another account, the other tab's sign-out, the back/forward cache --------------------------------------
  for (const [what, act] of [['401', async (W) => W.reply(W.last('/ui/chat/poll'), { signed_out: true }, 401)], ['403', async (W) => W.reply(W.last('/ui/chat/poll'), {}, 403)],
    ['another account', async (W) => W.reply(W.last('/ui/chat/poll'), poll({ me: 99 }))], ['a redirect', async (W) => W.reply(W.last('/ui/chat/poll'), {}, 0, { type: 'opaqueredirect' })],
    ['the other tab', async (W) => { W.fire('storage', { key: 'cw-chat-out', newValue: '1' }); await flush(); }]]) {
    const W = world();
    await answerAll(W, auto);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await answerAll(W, (p) => (p.url === '/ui/chat/history' ? { me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ t: 'private words' })] } : auto(p)));
    W.box.value = 'unsent words';
    W.store['cw-chat-heard-7'] = '3';
    W.advance(5000);
    await act(W);
    check(`4 ${what}: the messages are gone from the page`, !text(W.body).includes('private words') && W.body.children.length === 0, text(W.body));
    check(`4 ${what}: the box emptied`, W.box.value === '');
    check(`4 ${what}: only the signed-out sentence`, text(W.note) === 'W-signed out' && !W.note.hidden && W.form.hidden);
    check(`4 ${what}: the sound marker forgotten`, !('cw-chat-heard-7' in W.store));
    check(`4 ${what}: no timer left, nothing more sent`, W.pending() === 0, W.pending());
    const n = W.reqs.length;
    W.advance(120000);
    check(`4 ${what}: still nothing sent`, W.reqs.length === n);
    W.done();
  }
  {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.fire('pageshow', { persisted: true });
    W.advance(0);
    check('4 back/forward cache: the panel concealed until a fresh poll answers', W.panel.hidden === true && W.open().length === 1, [W.panel.hidden, W.open().length]);
    const fresh = W.last('/ui/chat/poll');
    await W.reply(fresh, poll({ gen: Number(fresh.body.gen) }));
    check('4 the fresh poll of the same account: shown again', W.panel.hidden === false);
    W.done();
  }
  // ---- 5. The sound (4.8): after a gesture; a NEW private message or mention outside the open chat; one tab; per staff id -------------
  {
    const W = world();
    await boot(W);
    check('5 the first answer sets the marker, no sound', W.store['cw-chat-heard-7'] === '0' && W.beeps.length === 0, W.store);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    check('5 before any key or tap: no sound, the marker left for a tab that can play (M22)', W.beeps.length === 0 && W.store['cw-chat-heard-7'] === '0', [W.beeps.length, W.store]);
    W.key();
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 2, notify: 2 }], notify: 2 }));
    check('5 after a key: two soft notes', W.beeps.length === 2, W.beeps.length);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 3, notify: 2 }, { c: 'team', kind: 'team', with: 0, unread: 5, notify: 0 }], notify: 2 }));
    check('5 team chatter and edits: silent', W.beeps.length === 2, W.beeps.length);
    W.store['cw-chat-heard-7'] = '3'; // another tab heard it first
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 3, notify: 3 }], notify: 3 }));
    check('5 another tab heard it: silent here', W.beeps.length === 2, W.beeps.length);
    W.signout.dispatchEvent(new Ev('submit', { bubbles: true }));
    check('5 sign-out: the marker removed, the other tabs told', !('cw-chat-heard-7' in W.store));
    W.done();
  }
  // ---- 6. Hidden and away: the slow pace, still polling; back: at once ---------------------------------------------------------------------
  {
    const W = world();
    await answerAll(W, auto);
    W.document.visibilityState = 'hidden';
    W.document.listeners.filter((l) => l.t === 'visibilitychange').forEach((l) => l.fn(new Ev('visibilitychange')));
    W.advance(16000);
    await answerAll(W, auto);
    check('6 hidden: the hidden pace (60 s)', W.nextAt() === 60000 || W.nextAt() === 59000 || W.nextAt() === 61000, W.nextAt());
    W.document.visibilityState = 'visible';
    W.document.listeners.filter((l) => l.t === 'visibilitychange').forEach((l) => l.fn(new Ev('visibilitychange')));
    check('6 shown again: concealed until a poll answers, which goes at once', W.panel.hidden === true && W.nextAt() === 0, [W.panel.hidden, W.nextAt()]);
    W.done();
  }
  // ---- 7. A live draft page: ONE request a tick; the chat rides the live poll when due; the handoff both ways (4.6) ----------------------
  {
    const W = world({ live: true });
    const isLive = (r) => r.url === '/ui/purchasing/orders/41/live';
    await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: poll() } : auto(p)));
    const own = W.reqs.filter((r) => r.url === '/ui/chat/poll').length;
    let carried = 0;
    for (let i = 0; i < 12; i++) {
      W.advance(3000);
      for (const p of W.open()) {
        if (isLive(p) && p.body.chat === '1') {
          carried++;
          check('7 the chat\'s fields ride the live poll', p.body.chat_gen === '1' && p.body.chat_c === '' && p.body.chat_after === '0', p.body);
        }
        await W.reply(p, isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: p.body.chat === '1' ? poll() : undefined } : auto(p));
      }
    }
    check('7 while live runs the chat sends no poll of its own', W.reqs.filter((r) => r.url === '/ui/chat/poll').length === own, [own, W.reqs.filter((r) => r.url === '/ui/chat/poll').length]);
    check('7 carried at its own pace (15 s): about 2 in 36 s', carried >= 2 && carried <= 3, carried);
    // live answers twice without the chat it asked for: the chat's own poll again
    let asked = 0;
    for (let i = 0; i < 20 && asked < 2; i++) {
      W.advance(3000);
      for (const p of W.open()) {
        if (isLive(p) && p.body.chat === '1') {
          asked++;
        }
        await W.reply(p, isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [] } : auto(p));
      }
    }
    W.advance(100);
    check('7 twice without the chat: its own poll goes', W.open().some((r) => r.url === '/ui/chat/poll'), W.open().map((r) => r.url));
    check('7 never two chat polls out', W.open().filter((r) => r.url === '/ui/chat/poll' || (isLive(r) && r.body.chat === '1')).length <= 1);
    W.done();
  }
  {
    const W = world({ live: true });
    const isLive = (r) => r.url === '/ui/purchasing/orders/41/live';
    await answerAll(W, auto);
    W.advance(10);
    await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'off' } : auto(p)));
    W.advance(16000);
    check('7 live switched off: the chat polls by itself', W.open().some((r) => r.url === '/ui/chat/poll'), W.open().map((r) => r.url));
    W.done();
  }
  // ---- 8. Sending: the key kept for "Send again"; a refusal in words; the text kept ----------------------------------------------------------
  {
    const W = world();
    await answerAll(W, auto);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room')).click();
    await answerAll(W, auto);
    W.box.value = 'Hello @Fa';
    W.box.selectionStart = W.box.value.length;
    W.box.dispatchEvent(new Ev('input', { bubbles: true }));
    const list = W.form.all().find((e) => e.attrs['data-chat-mentions'] !== undefined);
    check('8 typing @ opens the people to mention', !list.hidden && text(list) === 'Fazil', text(list));
    const enter = new Ev('keydown', { bubbles: true, key: 'Enter' });
    W.box.dispatchEvent(enter);
    check('8 Enter chooses the person', W.box.value === 'Hello @Fazil ', W.box.value);
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    const s1 = W.last('/ui/chat/send');
    check('8 Enter sends: the mention by id, a 32-hex key', s1 && s1.body.mentions === '3' && /^[0-9a-f]{32}$/.test(s1.body.k) && s1.body.c === 'team', s1 && s1.body);
    s1.reject(new Error('offline'));
    await flush();
    check('8 not sent: the text stays, "Send again"', W.box.value === 'Hello @Fazil ' && text(W.note).includes('W-not sent') && text(W.note).includes('W-again'), text(W.note));
    W.note.all().find((e) => text(e) === 'W-again').click();
    await flush();
    const s2 = W.last('/ui/chat/send');
    check('8 sent again with the same key: one message', s2 !== s1 && s2.body.k === s1.body.k, [s1.body.k, s2.body.k]);
    await W.reply(s2, { error: 'chat_person_off' }, 409);
    check('8 a refusal: its words', text(W.note) === 'E-person off', text(W.note));
    W.done();
  }
  // ---- 9. Keys stop at the panel; Esc shuts it and gives the focus back to the bubble -----------------------------------------------------------
  {
    const W = world();
    let pageKeys = 0;
    W.document.addEventListener('keydown', () => { pageKeys++; });
    await answerAll(W, auto);
    W.bubble.click();
    await answerAll(W, auto);
    W.box.dispatchEvent(Object.assign(new Ev('keydown', { bubbles: true, key: 's', ctrlKey: true })));
    check('9 the page\'s keys never act on a key in the panel', pageKeys === 0, pageKeys);
    W.document.body.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'x' }));
    check('9 outside the panel they do', pageKeys === 1);
    W.panel.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Escape' }));
    check('9 Esc shuts it, the focus back on the bubble', W.panel.hidden === true && W.document.activeElement === W.bubble);
    W.done();
  }
  // ---- 10. chat.mode off: the widget goes ---------------------------------------------------------------------------------------------------------
  {
    const W = world();
    await boot(W, (p) => (p.url === '/ui/chat/poll' ? { mode: 'off' } : auto(p)));
    check('10 {"mode":"off"}: the widget goes, nothing more is sent', W.root.hidden === true && W.pending() === 0);
    W.done();
  }
  // each check below runs on its own: a script error in one is a FAIL of it, never the end of the run
  const section = async (fn) => { try { await fn(); } catch (e) { check('a section ran without an error', false, String(e && e.stack).slice(0, 400)); } };
  // ======== The final review of b3a581b7 (Codex astra; the lead's FINAL_DECISIONS.md), written red first ========
  const openRoom = async (W, name, hist) => {
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes(name)).click();
    await answerAll(W, (p) => (p.url === '/ui/chat/history' && hist ? hist(p) : auto(p)));
  };
  const back = (W) => { W.panel.all().find((e) => e.attrs['data-chat-back'] !== undefined).click(); };
  const pick = (W, name) => { W.fileIn.files = [{ name, size: 1000 }]; W.fileIn.dispatchEvent(new Ev('change', { bubbles: true })); };
  const typeBox = (W, t) => { W.box.value = t; W.box.selectionStart = t.length; W.box.dispatchEvent(new Ev('input', { bubbles: true })); };
  // ---- H1: one composer per conversation: a private draft and its file never go to another room ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil');
    typeBox(W, 'secret words');
    pick(W, 'secret.pdf');
    check('H1 the private draft and its file show', W.box.value === 'secret words' && text(W.form).includes('secret.pdf'), text(W.form));
    back(W);
    await openRoom(W, 'W-Team room');
    check('H1 another room: an empty box, no file', W.box.value === '' && !text(W.form).includes('secret.pdf'), [W.box.value, text(W.form)]);
    typeBox(W, 'hello team');
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    const s = W.last('/ui/chat/send');
    check('H1 the team send carries no private file and its own text', s && s.body.c === 'team' && s.body.text === 'hello team' && !('file' in s.body), s && s.body);
    await W.reply(s, { msg: msg({ p: '0'.repeat(31) + '9', n: 9, r: 9, by: ME, mine: 1, t: 'hello team' }) });
    back(W);
    await openRoom(W, 'Fazil');
    check('H1 back in the private chat: its own draft and file again', W.box.value === 'secret words' && text(W.form).includes('secret.pdf'), [W.box.value, text(W.form)]);
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    const s2 = W.last('/ui/chat/send');
    check('H1 the private send carries its file', s2 && s2.body.c === 'p3' && s2.body.file === '[file]', s2 && s2.body);
    typeBox(W, 'secret words and more');
    await W.reply(s2, { msg: msg({ p: '0'.repeat(31) + 'a', n: 10, r: 10, by: ME, mine: 1, t: 'secret words' }) });
    check('H1 a draft changed while it was sent is kept', W.box.value === 'secret words and more', W.box.value);
    W.done();
  });
  // ---- H2: a tab put away is concealed whole; only a poll asked afterwards shows it again; a local sign-out wipes here too ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ t: 'private words' })] }));
    pick(W, 'private.pdf');
    W.advance(4100);
    const early = W.last('/ui/chat/poll');
    W.fire('pagehide', { persisted: true });
    check('H2 put away: the whole panel concealed (partner, draft, file)', W.panel.hidden === true, W.panel.hidden);
    W.fire('pageshow', { persisted: true });
    check('H2 restored: still concealed', W.panel.hidden === true);
    await W.reply(early, poll({ open: { c: 'p3', msgs: [], after: 5 } }));
    check('H2 a poll asked before it was put away never shows it again', W.panel.hidden === true);
    W.advance(10);
    const fresh = W.last('/ui/chat/poll');
    check('H2 a fresh poll goes', fresh && fresh !== early && !fresh.settled);
    await W.reply(fresh, poll({ gen: Number(fresh.body.gen) }));
    check('H2 the fresh poll of the same account shows it again', W.panel.hidden === false && text(W.body).includes('private words'), text(W.body));
    W.signout.dispatchEvent(new Ev('submit', { bubbles: true }));
    check('H2 a sign-out in this tab wipes here too', !text(W.body).includes('private words') && text(W.note) === 'W-signed out' && !text(W.form).includes('private.pdf'));
    W.done();
  });
  // ---- H3: a terminal answer of the poll (404, 400: the way back has no chat) wipes, never just stops ----
  for (const code of [404, 400]) { await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ t: 'private words' })] }));
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), null, code);
    check(`H3 a poll ${code}: wiped`, !text(W.body).includes('private words') && text(W.note) === 'W-signed out' && W.pending() === 0, [text(W.body), W.pending()]);
    W.done();
  }); }
  // ---- H4: a live poll's 401 or 403 wipes the chat, chat asked or not ----
  for (const code of [401, 403]) { await section(async () => {
    const W = world({ live: true });
    const isLive = (r) => r.url === '/ui/purchasing/orders/41/live';
    await boot(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: poll() } : auto(p)));
    W.bubble.click();
    await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [] } : auto(p)));
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ t: 'private words' })] }));
    for (let i = 0; i < 5; i++) {
      W.advance(3000);
      const l = W.open().find((r) => isLive(r) && r.body.chat !== '1');
      if (l) {
        await W.reply(l, null, code);
        break;
      }
      await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: p.body.chat === '1' ? poll() : undefined } : auto(p)));
    }
    check(`H4 a live ${code} without the chat asked: the chat wiped`, !text(W.body).includes('private words') && text(W.note) === 'W-signed out', text(W.body));
    W.done();
  }); }
  // ---- H5: thumbnails asked once by ticket and kept across redraws ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    const photo = msg({ t: '', f: { k: 'b'.repeat(32), n: 'shelf.png', kind: 'photo', x: 'png', z: 2048, th: 1 } });
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [photo] }));
    const tickets = () => W.reqs.filter((r) => r.url === '/ui/chat/ticket').length;
    const n1 = tickets();
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll({ open: { c: 'team', msgs: [msg({ p: '0'.repeat(31) + '5', n: 2, r: 6, t: 'more' })], after: 6 } }));
    await answerAll(W, auto);
    check('H5 one ticket for a photo, the same picture kept when the chat is drawn again', n1 === 1 && tickets() === 1, [n1, tickets()]);
    W.done();
  });
  // ---- H7: a stalled poll is given up after its deadline; no good poll for the session's idle limit: wiped ----
  await section(async () => {
    const W = world({ privacy: 120000 });
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 1, more: false, msgs: [msg({ t: 'private words' })] }));
    W.advance(4100);
    const stalled = W.last('/ui/chat/poll');
    W.advance(30000);
    await flush();
    check('H7 a stalled poll is given up at its deadline', stalled.settled === true);
    for (let i = 0; i < 10; i++) {
      W.advance(31000);
      for (const p of W.open()) { p.reject(new Error('offline')); }
      await flush();
    }
    check('H7 no good poll for the idle limit: wiped', !text(W.body).includes('private words') && text(W.note) === 'W-signed out', text(W.body));
    W.done();
  });
  // ---- M8: an answer for the chat that was open when it was asked never lands in another ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    const mine = msg({ p: '0'.repeat(31) + '4', n: 41, r: 41, by: ME, mine: 1, s: 300, t: 'private 41' });
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 41, last: 41, more: false, msgs: [mine] }));
    btnOf(W.body, 'W-Edit').click();
    W.body.all().find((e) => e.tagName === 'TEXTAREA').value = 'private 41 edited';
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e) === 'W-Save').click();
    await flush();
    const ed = W.last('/ui/chat/edit');
    check('L24 an edit sends its own picks, never the box\'s', ed && ed.body.mentions === '', ed && ed.body);
    back(W);
    await openRoom(W, 'W-Team room');
    await W.reply(ed, { msg: Object.assign({}, mine, { r: 50, t: 'private 41 edited', e: 1 }) });
    const reads = W.reqs.filter((r) => r.url === '/ui/chat/read' && r.body.c === 'team').map((r) => r.body.n);
    check('M8 the private edit never shows under the team room', !text(W.body).includes('private 41'), text(W.body));
    check('M8 nor moves the team room\'s read marker', reads.every((n) => n !== '41'), reads);
    W.done();
  });
  // ---- M9: the open chat is not polled until its opening snapshot answered; "Show earlier" goes by the history's own cursor ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room')).click();
    W.advance(5000);
    const pl = W.last('/ui/chat/poll');
    check('M9 while the history loads, the poll does not ask for the open chat', pl && pl.body.c === '', pl && pl.body);
    await W.reply(pl, poll());
    const h = W.last('/ui/chat/history');
    await W.reply(h, { me: ME, gen: 1, c: 'team', after: 300, last: 250, more: true, msgs: [221, 222].map((n) => msg({ p: n.toString(16).padStart(32, '0'), n, r: n })) });
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll({ open: { c: 'team', msgs: [msg({ p: '1'.padStart(32, '0'), n: 1, r: 301, t: 'old edited' })], after: 301 } }));
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e) === 'W-earlier').click();
    await flush();
    check('M9 "Show earlier" asks before the oldest the history gave', W.last('/ui/chat/history').body.before === '221', W.last('/ui/chat/history').body);
    W.done();
  });
  // ---- M10: read only through what was shown; a failed read is sent again ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await W.reply(W.last('/ui/chat/history'), { me: ME, gen: 1, c: 'p3', after: 5, last: 5, more: false, msgs: [msg({ n: 5, r: 5 })] });
    const r1 = W.last('/ui/chat/read');
    check('M10 the read marker: the number drawn', r1 && r1.body.n === '5', r1 && r1.body);
    await W.reply(r1, { error: 'chat_busy' }, 503);
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll());
    await answerAll(W, auto);
    const again = W.reqs.filter((r) => r.url === '/ui/chat/read');
    check('M10 a failed read is sent again', again.length >= 2 && again[again.length - 1].body.n === '5', again.map((r) => r.body));
    W.done();
  });
  // ---- M18: a read in another tab never wakes a hidden tab; pings are taken once a few seconds ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.document.visibilityState = 'hidden';
    W.document.listeners.filter((l) => l.t === 'visibilitychange').forEach((l) => l.fn(new Ev('visibilitychange')));
    W.advance(16000);
    await answerAll(W, auto);
    const n = W.reqs.filter((r) => r.url === '/ui/chat/poll').length;
    for (let i = 0; i < 15; i++) {
      W.fire('storage', { key: 'cw-chat-ping', newValue: String(i) });
      W.advance(4000);
      await answerAll(W, auto);
    }
    const m = W.reqs.filter((r) => r.url === '/ui/chat/poll').length - n;
    check('M18 a hidden tab keeps its slow pace through pings', m <= 1, m);
    W.done();
  });
  // ---- M19: storage that fails and no Web Locks never break the chat or the live poll ----
  await section(async () => {
    const W = world({ live: true, badStore: true, noLocks: true });
    const isLive = (r) => r.url === '/ui/purchasing/orders/41/live';
    let threw = null;
    try {
      await boot(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }) } : auto(p)));
      for (let i = 0; i < 8; i++) {
        W.advance(3000);
        await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'off' } : auto(p)));
      }
    } catch (e) {
      threw = e;
    }
    check('M19 nothing thrown', threw === null, threw && String(threw));
    W.advance(16000);
    check('M19 live switched off was still taken: the chat polls by itself', W.open().some((r) => r.url === '/ui/chat/poll'), W.open().map((r) => r.url));
    W.done();
  });
  // ---- M22: a tab that cannot play never claims the sound; after its first key a backlog never sounds, the next message does ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    check('M22 no sound yet and the counter left for a tab that can play', W.beeps.length === 0 && W.store['cw-chat-heard-7'] === '0', W.store);
    W.key();
    check('M22 at its first key the backlog is heard (no sound for it)', W.store['cw-chat-heard-7'] === '1' && W.beeps.length === 0, [W.store, W.beeps.length]);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 2, notify: 2 }], notify: 2 }));
    check('M22 the next message sounds', W.beeps.length === 2, W.beeps.length);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    check('M22 an older answer never moves the counter back', W.store['cw-chat-heard-7'] === '2', W.store);
    W.done();
  });
  // ---- M23: a floating bar above the bottom edge lifts the bubble too ----
  await section(async () => {
    const W = world();
    const bar = el('div', { class: 'bulkbar floating' });
    bar.getBoundingClientRect = () => ({ left: 300, right: 900, top: 700, bottom: 760, width: 600, height: 60 });
    W.document.body.appendChild(bar);
    W.fire('resize');
    check('M23 the bubble stands above a floating bulk bar', W.document.documentElement.lift === '88px', W.document.documentElement.lift);
    W.done();
  });
  // ---- L25: a message names its author even when the people list does not ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [msg({ by: 99, who: 'Old Sam' })] }));
    check('L25 a former person\'s message keeps its name', text(W.body).includes('Old Sam'), text(W.body));
    W.done();
  });
  // ======== Fix round 2: Codex astra's targeted re-read of f2bebc85 (review_final/astra_reread.txt; the lead's FINAL_DECISIONS.md), red first ========
  const privateRoom = (words) => () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 5, more: false, msgs: [msg({ n: 5, r: 5, t: words || 'private words' })] });
  const wiped = (W) => text(W.note) === 'W-signed out' && !text(W.body).includes('private words');
  const photoMsg = (n, k) => msg({ p: n.toString(16).padStart(32, '0'), n, r: n, t: '', f: { k, n: 'shelf' + n + '.png', kind: 'photo', x: 'png', z: 2048, th: 1 } });
  const ticketAsks = (W, v) => W.reqs.filter((r) => r.url === '/ui/chat/ticket' && (v === undefined || r.body.v === v));
  // ---- #1 H7: a poll whose answer stalls in its body is still given up at its deadline ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', privateRoom());
    W.advance(4100);
    const stalled = W.last('/ui/chat/poll');
    stalled.resolve({ status: 200, type: 'basic', redirected: false, json: () => new Promise(() => {}) });
    await flush();
    W.advance(30000);
    await flush();
    W.advance(70000);
    await flush();
    check('R2-1 H7 a body that never ends is given up at the deadline: the next poll goes', W.last('/ui/chat/poll') !== stalled, W.reqs.filter((r) => r.url === '/ui/chat/poll').length);
    W.done();
  });
  // ---- #1 H7: no AbortController and no answer at all: the privacy timer (reset only by a good poll) still wipes ----
  await section(async () => {
    const W = world({ privacy: 120000, noAbort: true });
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', privateRoom());
    for (let i = 0; i < 14; i++) {
      W.advance(10000);
      await flush();
    }
    check('R2-1 H7 nothing answers for the privacy time: wiped', wiped(W), text(W.body));
    W.done();
  });
  // ---- #2 H4: every save and fetch of a draft page goes through fragment(): a sign-in redirect, a 401 or a 403 there wipes the chat ----
  for (const [what, url, marker, body, answer, out] of [
    ['the whole order\'s Save followed to the sign-in page', '/ui/purchasing/orders', '[data-kg-editor]', 'form', { status: 200, redirected: true, url: 'https://cw.test/ui/login?why=lost' }, true],
    ['the whole order\'s Save refused 403', '/ui/purchasing/orders', '[data-kg-editor]', 'form', { status: 403 }, true],
    ['the live document read refused 403', '/ui/purchasing/orders/41/live/doc?since=5&tab=0123456789abcdef', '[data-live-fragment]', undefined, { status: 403 }, true],
    ['a line saved by itself refused 403', '/ui/purchasing/orders/41/live/line', '[data-live-fragment]', 'form', { status: 403 }, true],
    ['a line saved by itself answered 401', '/ui/purchasing/orders/41/live/line', '[data-live-fragment]', 'form', { status: 401 }, true],
    ['a quick match not found (404): not the session', '/ui/review/products/12', '[data-qp-fragment]', undefined, { status: 404 }, false]]) {
    await section(async () => {
      const W = world({ frag: true });
      await boot(W);
      W.bubble.click();
      await answerAll(W, auto);
      await openRoom(W, 'Fazil', privateRoom());
      let failed = false;
      const done = W.fragment(url, marker, body === 'form' ? new W.w.URLSearchParams('qty=1') : undefined).catch(() => { failed = true; });
      await flush();
      const f = W.last(url);
      await W.reply(f, null, answer.status, Object.assign({ redirected: false, url: 'https://cw.test' + url, text: () => Promise.resolve('<html><body>made up</body></html>') }, answer));
      await done;
      check(`R2-2 H4 ${what}: ${out ? 'the chat wiped' : 'the chat kept'}`, failed && wiped(W) === out, [failed, text(W.note), text(W.body)]);
      W.done();
    });
  }
  // ---- #3 H2: after a wipe no staff name and no chat text stays anywhere in the widget (the subtitle, the number's link) ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', privateRoom('private words PO-000123'));
    W.body.all().find((e) => e.cls().includes('chat-link')).click();
    await flush();
    await W.reply(W.last('/ui/chat/go'), { to: '/ui/purchasing/orders/12' });
    W.signout.dispatchEvent(new Ev('submit', { bubbles: true }));
    const left = [W.root, ...W.root.all()].filter((e) => [e._text, ...Object.values(e.attrs)].some((v) => /Fazil|private words|PO-000123|orders\/12/.test(String(v))));
    check('R2-3 H2 wiped: no name, no chat text, no link left in the widget', left.length === 0, left.map((e) => e.tagName + ' ' + e._text + ' ' + JSON.stringify(e.attrs)));
    W.done();
  });
  // ---- #7: a photo's click asks ONE ticket however often it was drawn; it is a button (keys reach it) ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [photoMsg(1, 'b'.repeat(32))] }));
    for (let i = 0; i < 2; i++) {
      W.advance(4100);
      await W.reply(W.last('/ui/chat/poll'), poll({ open: { c: 'team', msgs: [msg({ p: (20 + i).toString(16).padStart(32, '0'), n: 2 + i, r: 6 + i, t: 'more ' + i })], after: 6 + i } }));
      await answerAll(W, auto);
    }
    const img = W.body.all().find((e) => e.tagName === 'IMG');
    const n = ticketAsks(W, '').length;
    img.click();
    await flush();
    check('R2-7 one click on a photo drawn three times: one ticket', ticketAsks(W, '').length - n === 1, ticketAsks(W, '').length - n);
    check('R2-7 the photo is inside a button', img.parentNode && img.parentNode.tagName === 'BUTTON', img.parentNode && img.parentNode.tagName);
    W.done();
  });
  // ---- #8: 44 photos: every one gets its ticket (all batches); a refused ticket and a picture that fails to load are asked again ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    const many = [];
    for (let n = 1; n <= 44; n++) {
      many.push(photoMsg(n, n.toString(16).padStart(32, 'a')));
    }
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 50, last: 44, more: false, msgs: many }));
    W.advance(3000);
    await answerAll(W, auto);
    const imgs = W.body.all().filter((e) => e.tagName === 'IMG');
    check('R2-8 44 photos: all 44 shown', imgs.length === 44 && imgs.every((i) => typeof i.src === 'string' && i.src.indexOf('/ui/chat/file?t=') === 0), imgs.filter((i) => !i.src).length);
    W.done();
  });
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room')).click();
    await W.reply(W.last('/ui/chat/history'), { me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [photoMsg(1, 'c'.repeat(32))] });
    await W.reply(W.last('/ui/chat/ticket'), { error: 'chat_busy' }, 503);
    W.advance(10000);
    await answerAll(W, auto);
    const img = W.body.all().find((e) => e.tagName === 'IMG');
    check('R2-8 a ticket refused 503 is asked again', img && typeof img.src === 'string' && img.src.indexOf('/ui/chat/file?t=') === 0, img && img.src);
    const n = ticketAsks(W, 'thumb').length;
    img.dispatchEvent(new Ev('error'));
    W.advance(10000);
    await answerAll(W, auto);
    check('R2-8 a picture that fails to load asks a new ticket', ticketAsks(W, 'thumb').length > n, ticketAsks(W, 'thumb').length - n);
    W.done();
  });
  // ---- #9: a message past the 12 months leaves the page at once, even while an edit has the focus; Back lets the photos go ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 2, more: false, msgs: [msg({ n: 1, r: 1, t: 'expiring words', ts: 1000 }),
      msg({ p: '0'.repeat(31) + '2', n: 2, r: 2, by: ME, mine: 1, s: 300, t: 'mine words', ts: 9e9 })] }));
    btnOf(W.body, 'W-Edit').click();
    check('R2-9 (the edit has the focus)', W.document.activeElement && W.document.activeElement.tagName === 'TEXTAREA');
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll({ cut: 2000, open: { c: 'p3', msgs: [], after: 5, last: 2 } }));
    check('R2-9 the expired message left the page though an edit has the focus', !text(W.body).includes('expiring words'), text(W.body));
    W.done();
  });
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [photoMsg(1, 'd'.repeat(32))] }));
    const n = ticketAsks(W).length;
    back(W);
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 1, more: false, msgs: [photoMsg(1, 'd'.repeat(32))] }));
    check('R2-9 Back let the room\'s photos go: opened again, the photo is asked again', ticketAsks(W).length > n, [n, ticketAsks(W).length]);
    W.done();
  });
  // ---- #10: the read marker never jumps a message not yet delivered (my own send's number is no proof) ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await W.reply(W.last('/ui/chat/history'), privateRoom()());
    await W.reply(W.last('/ui/chat/read'), { me: ME, unread: 0 });
    W.advance(4100);
    const older = W.last('/ui/chat/poll');
    typeBox(W, 'mine');
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    await W.reply(W.last('/ui/chat/send'), { msg: msg({ p: '0'.repeat(31) + '7', n: 7, r: 9, by: ME, mine: 1, t: 'mine' }) });
    await W.reply(older, poll({ open: { c: 'p3', msgs: [], after: 5, last: 5 } }));
    const reads = () => W.reqs.filter((r) => r.url === '/ui/chat/read').map((r) => Number(r.body.n));
    check('R2-10 no read through 7 while 6 was never delivered', reads().every((n) => n <= 5), reads());
    await answerAll(W, auto);
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll({ open: { c: 'p3', msgs: [msg({ p: '0'.repeat(31) + '6', n: 6, r: 8, t: 'six' })], after: 9, last: 7 } }));
    check('R2-10 once 6 is shown: read through 7', reads().includes(7), reads());
    W.done();
  });
  // ---- #11: an opening history that fails is asked again by itself (bounded), and a Try again is shown ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    const h1 = W.last('/ui/chat/history');
    await W.reply(h1, { error: 'chat_busy' }, 503);
    check('R2-11 a Try again is shown', W.panel.all().some((e) => e.tagName === 'BUTTON' && text(e) === 'W-retry'), text(W.panel));
    W.advance(30000);
    await flush();
    const h2 = W.last('/ui/chat/history');
    check('R2-11 the opening history is asked again by itself', h2 !== h1 && h2.body.c === 'p3' && !h2.body.before, h2 && h2.body);
    await W.reply(h2, privateRoom()());
    check('R2-11 ... and the chat opens', text(W.body).includes('private words'), text(W.body));
    W.done();
  });
  // ---- #12: the send's answer empties the composer of the same conversation opened again meanwhile ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil');
    typeBox(W, 'secret words');
    pick(W, 'secret.pdf');
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    const s = W.last('/ui/chat/send');
    back(W);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await W.reply(W.last('/ui/chat/history'), privateRoom()());
    await W.reply(s, { msg: msg({ p: '0'.repeat(31) + '8', n: 8, r: 8, by: ME, mine: 1, t: 'secret words', f: { k: 'e'.repeat(32), n: 'secret.pdf', kind: 'file', x: 'pdf', z: 1000, th: 0 } }) });
    check('R2-12 the reopened composer is emptied by the answer', W.box.value === '' && !text(W.form).includes('secret.pdf'), [W.box.value, text(W.form)]);
    W.done();
  });
  // ---- #17: the sound: a lock missed is tried again; a storage that refuses keeps the count in memory; a tab that cannot play never asks ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.key();
    W.lockBusy(1);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    W.advance(2000);
    await flush();
    check('R2-17 a lock held by another tab at that moment: asked again, the sound plays', W.beeps.length === 2, W.beeps.length);
    W.done();
  });
  await section(async () => {
    const W = world({ badStore: true });
    await boot(W);
    W.key();
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    W.advance(2000);
    await flush();
    check('R2-17 a storage that refuses: the count kept in memory, the sound plays', W.beeps.length === 2, W.beeps.length);
    W.done();
  });
  await section(async () => {
    const W = world();
    await boot(W);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    await flush();
    check('R2-17 a tab that cannot play never asks for the lock', W.lockAsks() === 0, W.lockAsks());
    W.done();
  });
  // ---- #18: one rule: the live poll's chat part refused as a poll would be (its status kept) wipes; a standalone 400 chat_bad too; a 404 of a link does not ----
  await section(async () => {
    const W = world({ live: true });
    const isLive = (r) => r.url === '/ui/purchasing/orders/41/live';
    await boot(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: p.body.chat === '1' ? poll() : undefined } : auto(p)));
    W.bubble.click();
    await answerAll(W, (p) => (isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [] } : auto(p)));
    await openRoom(W, 'Fazil', privateRoom());
    let hit = false;
    for (let i = 0; i < 12 && !hit; i++) {
      W.advance(3000);
      for (const p of W.open()) {
        if (isLive(p) && p.body.chat === '1') {
          hit = true;
          await W.reply(p, { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [], chat: { error: 'chat_bad', status: 400 } });
        } else {
          await W.reply(p, isLive(p) ? { v: 5, status: 'draft', mode: 'presence', poll_ms: 3000, here: [] } : auto(p));
        }
      }
    }
    check('R2-18 the live poll\'s chat part refused 400: wiped as a poll of its own', hit && wiped(W), [hit, text(W.note)]);
    W.done();
  });
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'Fazil', privateRoom('private words PO-000123'));
    W.body.all().find((e) => e.cls().includes('chat-link')).click();
    await flush();
    await W.reply(W.last('/ui/chat/go'), { error: 'chat_not_found' }, 404);
    check('R2-18 a number not found (404 chat_not_found): words, the chat kept', !wiped(W) && text(W.note) === 'E-not found', text(W.note));
    back(W);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await W.reply(W.last('/ui/chat/history'), { error: 'chat_bad' }, 400);
    check('R2-18 a standalone 400 chat_bad: wiped as the poll\'s', text(W.note) === 'W-signed out', text(W.note));
    W.done();
  });
  // ---- #19: a late read answer never changes the counts after its conversation was left ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil')).click();
    await W.reply(W.last('/ui/chat/history'), privateRoom()());
    const r1 = W.last('/ui/chat/read');
    back(W);
    W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room')).click();
    await W.reply(W.last('/ui/chat/history'), { me: ME, gen: 1, c: 'team', after: 5, last: 0, more: false, msgs: [] });
    W.advance(4100);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'team', kind: 'team', with: 0, unread: 0, notify: 0 }, { c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], unread: 1, notify: 1 }));
    await W.reply(r1, { me: ME, unread: 0 });
    check('R2-19 the newer private unread stays', text(W.count) === '1' && !W.count.hidden, text(W.count));
    W.done();
  });
  // ---- #20: a ping from another tab never wakes a shown tab that is idle ----
  await section(async () => {
    const W = world();
    await boot(W);
    for (let i = 0; i < 4; i++) {
      W.advance(40000);
      await answerAll(W, auto);
    }
    const n = W.reqs.filter((r) => r.url === '/ui/chat/poll').length;
    for (let i = 0; i < 10; i++) {
      W.fire('storage', { key: 'cw-chat-ping', newValue: String(i) });
      W.advance(6000);
      await answerAll(W, auto);
    }
    const m = W.reqs.filter((r) => r.url === '/ui/chat/poll').length - n;
    check('R2-20 an idle shown tab keeps its idle pace through pings (one a minute)', m <= 2, m);
    W.done();
  });
  // ---- live 16 Dec 2026: a session idle limit of 30 days (privacy time 2,592,000,000 ms, above a browser's longest timer) never wipes at start ----
  await section(async () => {
    const W = world({ privacy: 2592000000 });
    await boot(W);
    check('L1 a 30-day privacy time: the chat is not wiped at start', text(W.note) !== 'W-signed out' && !W.root.hidden, text(W.note));
    check('L1 ... and its first poll is sent', W.reqs.some((r) => r.url === '/ui/chat/poll'), W.reqs.map((r) => r.url));
    W.advance(16000);
    await answerAll(W, auto);
    check('L1 ... and it goes on polling', W.reqs.filter((r) => r.url === '/ui/chat/poll').length >= 2 && text(W.note) !== 'W-signed out', W.reqs.filter((r) => r.url === '/ui/chat/poll').length);
    W.done();
  });
  // ---- the look (the owner, 16 Dec 2026 16:2x UK: "edit , dleete make it small icon. same sound on make it an icon small"; on the list "this doesnt
  // look good the dessing"): small icon buttons that keep their words as label and title; avatars; bubbles; every behaviour as before ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    const team = W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('W-Team room'));
    const fazil = W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('Fazil'));
    const av = (b) => b && b.all().find((e) => e.cls().includes('chat-av'));
    check('LK1 the team row: a round icon and its note under the name', team && av(team) && av(team).all().some((e) => e.tagName === 'SVG') && text(team).includes('W-team note'),
      team && text(team));
    check('LK1 a person\'s row: an avatar of their initials, the same colour for the same id', fazil && av(fazil) && text(av(fazil)) === 'F' && av(fazil).cls().includes('c3')
      && av(fazil).getAttribute('aria-hidden') === 'true', fazil && av(fazil) && av(fazil).attrs);
    const sound = W.panel.all().find((e) => e.attrs['data-chat-sound'] !== undefined);
    check('LK2 the sound switch: an icon that says its state as its label and title', sound.getAttribute('aria-label') === 'W-sound on' && sound.getAttribute('title') === 'W-sound on'
      && sound.getAttribute('aria-pressed') === 'true' && text(sound) === '', [sound.attrs, text(sound)]);
    sound.click();
    check('LK2 ... pressed: off, in words too', sound.getAttribute('aria-label') === 'W-sound off' && sound.getAttribute('aria-pressed') === 'false' && sound.cls().includes('off'), sound.attrs);
    await openRoom(W, 'W-Team room', () => ({ me: ME, gen: 1, c: 'team', after: 5, last: 2, more: false, msgs: [msg({ n: 1, r: 1, t: 'from Fazil', who: 'Fazil' }),
      msg({ p: '0'.repeat(31) + '2', n: 2, r: 2, by: ME, mine: 1, s: 300, t: 'mine' })] }));
    const edit = btnOf(W.body, 'W-Edit');
    const del = btnOf(W.body, 'W-Delete');
    check('LK3 Edit and Delete: small icon buttons, their words as label and title, no text', edit && del && edit.cls().includes('chat-tool') && text(edit) === '' && text(del) === ''
      && edit.getAttribute('title') === 'W-Edit' && del.getAttribute('title') === 'W-Delete' && edit.all().some((e) => e.tagName === 'SVG'), edit && edit.attrs);
    check('LK3 ... in the bubble\'s time line', edit && edit.parentNode && edit.parentNode.parentNode && edit.parentNode.parentNode.cls().includes('chat-meta'));
    const bubbles = W.body.all().filter((e) => e.cls().includes('chat-msg'));
    const hiddenName = (b) => b.all().filter((e) => e.cls().includes('visually-hidden')).map(text).join('');
    const shownName = (b) => b.all().filter((e) => e.cls().includes('chat-name')).map(text).join('');
    check('LK4 a team message from someone else names them; mine says "You" to a screen reader only', bubbles.length === 2 && shownName(bubbles[0]) === 'Fazil'
      && shownName(bubbles[1]) === '' && hiddenName(bubbles[1]) === 'W-You', bubbles.map((b) => [shownName(b), hiddenName(b)]));
    del.click();
    const yes = btnOf(W.body, 'W-yes');
    check('LK5 Delete asks first, inline, in words', !!yes && text(W.body).includes('W-ask') && !btnOf(W.body, 'W-Delete'), text(W.body));
    btnOf(W.body, 'W-Cancel').click();
    check('LK5 ... Cancel: the icons again', !!btnOf(W.body, 'W-Delete') && !btnOf(W.body, 'W-yes'));
    W.done();
  });
  // ---- the look: the box grows with its text up to its height, and only then scrolls (no scrollbar on an empty or short box) ----
  await section(async () => {
    const W = world();
    await boot(W);
    W.bubble.click();
    await answerAll(W, auto);
    await openRoom(W, 'W-Team room');
    W.box.scrollHeight = 44;
    typeBox(W, 'short');
    check('LK6 a short text: the box fits it, no scrollbar', W.box.style.height === '44px' && W.box.style.overflowY === 'hidden', W.box.style);
    W.box.scrollHeight = 300;
    typeBox(W, 'a long text '.repeat(40));
    check('LK6 past the box\'s height: it stops growing and scrolls', W.box.style.height === '120px' && W.box.style.overflowY === 'auto', W.box.style);
    W.box.scrollHeight = 44;
    W.box.dispatchEvent(new Ev('keydown', { bubbles: true, key: 'Enter' }));
    await flush();
    await W.reply(W.last('/ui/chat/send'), { msg: msg({ p: '0'.repeat(31) + '9', n: 9, r: 9, by: ME, mine: 1, t: 'x' }) });
    check('LK6 sent: the emptied box is one row again, no scrollbar', W.box.value === '' && W.box.style.height === '44px' && W.box.style.overflowY === 'hidden', W.box.style);
    W.done();
  });
  // ---- the look's review (Codex astra on 9e163f85..20e9e11a): a file-only message of mine can be edited; a private message says its author to a
  // screen reader; initials take a whole first character ----
  await section(async () => {
    const W = world();
    const withAnna = (p) => (p.url === '/ui/chat/people' ? { me: ME, people: [{ id: 3, name: 'Fazil', on: true }, { id: 4, name: '\u{1D4D0}nna Ray', on: true }] } : auto(p));
    await boot(W, withAnna); // the names come with the chat's start (asked again only after a minute)
    W.bubble.click();
    await answerAll(W, withAnna);
    const anna = W.body.all().find((e) => e.tagName === 'BUTTON' && text(e).includes('nna Ray'));
    const mark = anna && anna.all().find((e) => e.cls().includes('chat-av'));
    check('LR4 initials take a whole first character', mark && text(mark) === '\u{1D4D0}R', mark && text(mark));
    await openRoom(W, 'Fazil', () => ({ me: ME, gen: 1, c: 'p3', after: 5, last: 2, more: false, msgs: [msg({ n: 1, r: 1, t: 'from Fazil' }),
      msg({ p: '0'.repeat(31) + '2', n: 2, r: 2, by: ME, mine: 1, s: 300, t: '', f: { k: 'c'.repeat(32), n: 'list.pdf', kind: 'file', x: 'pdf', z: 2048, th: 0 } })] }));
    const bubbles = W.body.all().filter((e) => e.cls().includes('chat-msg'));
    check('LR2 a private chat: no name shown, each says its author to a screen reader', bubbles.length === 2
      && bubbles.every((b) => !b.all().some((e) => e.cls().includes('chat-name')))
      && bubbles[0].all().some((e) => e.cls().includes('visually-hidden') && text(e) === 'Fazil') && bubbles[1].all().some((e) => e.cls().includes('visually-hidden') && text(e) === 'W-You'),
      bubbles.map(text));
    let threw = null;
    try {
      btnOf(W.body, 'W-Edit').click();
    } catch (e) {
      threw = e;
    }
    const area = W.body.all().find((e) => e.tagName === 'TEXTAREA');
    check('LR1 editing my message that is only a file works (no error, a box to type in)', threw === null && !!area, threw && String(threw));
    if (area) {
      area.value = 'the list';
      btnOf(W.body, 'W-Save').click();
      await flush();
      const ed = W.last('/ui/chat/edit');
      check('LR1 ... its Save sends the edit', ed && ed.body.text === 'the list', ed && ed.body);
      await W.reply(ed, { msg: msg({ p: '0'.repeat(31) + '2', n: 2, r: 3, by: ME, mine: 1, s: 280, e: 1, t: 'the list', f: { k: 'c'.repeat(32), n: 'list.pdf', kind: 'file', x: 'pdf', z: 2048, th: 0 } }) });
      check('LR1 ... and the message is drawn again with its file', text(W.body).includes('the list') && text(W.body).includes('list.pdf') && !W.body.all().some((e) => e.tagName === 'TEXTAREA'), text(W.body));
    }
    let threw2 = null;
    try {
      btnOf(W.body, 'W-Delete').click();
      btnOf(W.body, 'W-Cancel').click();
    } catch (e) {
      threw2 = e;
    }
    check('LR1 ... its Delete asks and Cancel puts the icons back', threw2 === null && !!btnOf(W.body, 'W-Delete'), threw2 && String(threw2));
    W.done();
  });
  console.log(`PASS: ${passes} FAIL: ${fails}`);
  process.exit(fails > 0 ? 1 : 0);
})().catch((e) => { console.log('FAIL harness: ' + (e && e.stack)); process.exit(1); });
