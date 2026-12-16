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
  'show-photo': 'W-show photo', 'open-file': 'W-Open' };

const world = (opts = {}) => {
  const document = D.setup();
  const w = global.window;
  let clock = 5_000_000;
  let timers = [];
  let maxPending = 0;
  let ids = 0;
  w.setTimeout = (fn, ms) => { const t = { fn, at: clock + (ms || 0), id: ++ids }; timers.push(t); maxPending = Math.max(maxPending, timers.length); return t.id; };
  w.clearTimeout = (id) => { timers = timers.filter((t) => t.id !== id); };
  const winListeners = {};
  w.addEventListener = (t, fn) => { (winListeners[t] = winListeners[t] || []).push(fn); };
  w.URLSearchParams = URLSearchParams;
  w.FormData = class { constructor() { this.e = []; } append(k, v) { this.e.push([k, typeof v === 'string' ? v : '[file]']); } entries() { return this.e[Symbol.iterator](); } };
  w.JSON = JSON;
  w.Promise = Promise;
  w.crypto = nodeCrypto.webcrypto;
  w.performance = { now: () => clock };
  w.AbortController = AbortController;
  const store = {};
  w.localStorage = { getItem: (k) => (k in store ? store[k] : null), setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
  let lockHeld = false;
  w.navigator = { locks: { request: (name, o, fn) => { const got = !lockHeld; if (got) { lockHeld = true; } return Promise.resolve(fn(got ? { name } : null)).then((v) => { if (got) { lockHeld = false; } return v; }); } },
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
  const root = el('div', attrs, [bubble, panel]);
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
  new Function('window', 'document', 'each', chatBlock + liveBlock)(w, document, each); // eslint-disable-line no-new-func -- our own app.js, read from the repo
  const W = {
    document, w, root, bubble, count, panel, body, note, box, form, fileIn, signout, store, reqs, beeps, bars,
    pending: () => timers.length,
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
const auto = (p) => (p.url === '/ui/chat/people' ? people : (p.url === '/ui/chat/history' ? { me: ME, gen: 1, c: p.body.c, msgs: [], more: false, after: 0, last: 0 } : poll()));
const text = (e) => e._text + e.children.map(text).join('');

(async () => {
  // ---- 1. Start: shown, one timer for the poll, the people asked; the first poll's address and body ----------------------------------
  {
    const W = world();
    check('1 the widget shows', !W.root.hidden && W.document.body.cls().includes('chat-on'));
    check('1 the people asked at once (GET, passive)', W.reqs.length === 1 && W.reqs[0].url === '/ui/chat/people' && W.reqs[0].opts.method === 'GET', W.reqs.map((r) => r.url));
    check('1 one timer for the poll', W.pending() === 1, W.pending());
    await W.reply(W.reqs[0], people);
    W.advance(600);
    const p = W.last('/ui/chat/poll');
    check('1 the poll: POST to its own address, no redirect followed', p && p.opts.method === 'POST' && p.opts.redirect === 'manual' && p.opts.credentials === 'same-origin');
    check('1 its body: no conversation, cursor 0, generation, passive', p && JSON.stringify(p.body) === JSON.stringify({ c: '', after: '0', gen: '1', active: '0', csrf: 'tok' }), p && p.body);
    await W.reply(p, poll({ list: [{ c: 'team', kind: 'team', with: 0, unread: 2, notify: 0 }, { c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], unread: 3, notify: 1 }));
    check('1 the number on the bubble and the tab title', text(W.count) === '3' && !W.count.hidden && W.document.title === '(3) Page - Central Warehouse', [text(W.count), W.document.title]);
    check('1 the bubble says it in words', W.bubble.getAttribute('aria-label') === 'W-3 new', W.bubble.getAttribute('aria-label'));
    check('1 the next poll at the shut pace (15 s, jitter spread)', W.pending() === 1 && W.nextAt() === 15000, W.nextAt());
    W.advance(15000);
    check('1 one poll at a time', W.open().length === 1);
    W.advance(60000);
    check('1 no second while one is out', W.open().length === 1);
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
    const img = W.body.all().find((e) => e.tagName === 'IMG');
    check('2 a photo: its thumbnail by token, lazily', img && img.attrs.src === undefined && img.src === '/ui/chat/file?t=' + 'a'.repeat(32) + '&v=thumb' && img.loading === 'lazy', img && [img.src, img.loading]);
    links[0].click();
    await flush();
    const go = W.last('/ui/chat/go');
    check('2 a number is sent in the body, never the URL', go && go.url === '/ui/chat/go' && go.body.n === 'PO-000123', go && go.body);
    await W.reply(go, { to: '/ui/purchasing/orders/12' });
    const allUrls = W.reqs.map((r) => r.url);
    check('2 every address is one of the chat\'s, with no number or id', allUrls.every((u) => /^\/ui\/chat\/(poll|people|history|send|edit|delete|read|go)$/.test(u)), allUrls);
    check('2 the read marker: the highest number shown, in the body', W.reqs.some((r) => r.url === '/ui/chat/read' && r.body.c === 'team' && r.body.n === '2'), W.reqs.filter((r) => r.url === '/ui/chat/read').map((r) => r.body));
    check('2 my own message has Edit and Delete while its seconds last', text(W.body).includes('W-Edit') && text(W.body).includes('W-Delete'));
    W.advance(301000);
    await answerAll(W, auto);
    check('2 after its 10 minutes (counted from the answer): no buttons', !text(W.body).includes('W-Edit'), text(W.body));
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
    await answerAll(W, auto);
    W.fire('pageshow', { persisted: true });
    W.advance(0);
    check('4 back/forward cache: nothing shown until a fresh poll answers', W.body.hidden === true && W.open().length === 1);
    await W.reply(W.last('/ui/chat/poll'), poll());
    check('4 the fresh poll of the same account: shown again', W.body.hidden === false);
    W.done();
  }
  // ---- 5. The sound (4.8): after a gesture; a NEW private message or mention outside the open chat; one tab; per staff id -------------
  {
    const W = world();
    await boot(W);
    check('5 the first answer sets the marker, no sound', W.store['cw-chat-heard-7'] === '0' && W.beeps.length === 0, W.store);
    W.advance(16000);
    await W.reply(W.last('/ui/chat/poll'), poll({ list: [{ c: 'p3', kind: 'private', with: 3, unread: 1, notify: 1 }], notify: 1 }));
    check('5 before any key or tap: no sound, the marker moves', W.beeps.length === 0 && W.store['cw-chat-heard-7'] === '1', [W.beeps.length, W.store]);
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
    check('6 shown again: veiled until a poll answers, which goes at once', W.body.hidden === true && W.nextAt() === 0, [W.body.hidden, W.nextAt()]);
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
  console.log(`PASS: ${passes} FAIL: ${fails}`);
  process.exit(fails > 0 ? 1 : 0);
})().catch((e) => { console.log('FAIL harness: ' + (e && e.stack)); process.exit(1); });
