// CW-1271: copied into the repo for the staff chat's harness (tools/chat/js/run_chat.js) from /root/cw_work/runs/countpick_js_harness/dom.js.
// A minimal DOM (copied from runs/pione_js_harness/dom.js, + cloneNode, siblings, tBodies, template content, name/tabIndex setters,
// key modifiers: the lines' grid, kg; childNodes: a delivery's grid, gw). Just what app.js's
// combo engine, the "+ Add new" folds, the supplier box and the product box touch: elements, attributes, a small selector engine (tag, #id,
// .class, [attr], [attr="v"], :not(...), descendant and child combinators), events with capture and bubbling, focus, timers by hand.
'use strict';
let timers = [];
let now = 0;
const win = {};
class Ev {
  constructor(type, opts = {}) { this.type = type; this.bubbles = !!opts.bubbles; this.defaultPrevented = false; this.key = opts.key; this.isComposing = false; this.target = null; this.button = 0;
    this.ctrlKey = !!opts.ctrlKey; this.metaKey = !!opts.metaKey; this.shiftKey = !!opts.shiftKey; this.altKey = !!opts.altKey; this.code = opts.code || ''; this.repeat = !!opts.repeat; }
  preventDefault() { this.defaultPrevented = true; }
  stopPropagation() { this.stopped = true; } // CW-1271: the chat panel's key guard is checked
}
class El {
  constructor(tag) {
    this.tagName = tag.toUpperCase(); this.attrs = {}; this.children = []; this.parentNode = null; this.listeners = []; this.style = {};
    this._text = ''; this._value = ''; this.scrollTop = 0; this.offsetTop = 0; this.offsetHeight = 20; this.clientHeight = 200;
    const self = this;
    this.classList = {
      add: (c) => { const s = new Set(self.cls()); s.add(c); self.attrs.class = [...s].join(' '); },
      remove: (c) => { self.attrs.class = self.cls().filter((x) => x !== c).join(' '); },
      toggle: (c, on) => { if (on === undefined ? !self.classList.contains(c) : on) { self.classList.add(c); } else { self.classList.remove(c); } },
      contains: (c) => self.cls().includes(c),
    };
  }
  cls() { return (this.attrs.class || '').split(/\s+/).filter(Boolean); }
  get id() { return this.attrs.id || ''; } set id(v) { this.attrs.id = String(v); }
  get className() { return this.attrs.class || ''; } set className(v) { this.attrs.class = String(v); }
  get nodeType() { return this.tagName === '#DOCUMENT' ? 9 : (this.tagName === '#FRAGMENT' ? 11 : 1); }
  get hidden() { return 'hidden' in this.attrs; } set hidden(v) { if (v) { this.attrs.hidden = ''; } else { delete this.attrs.hidden; } }
  get open() { return 'open' in this.attrs; } set open(v) { if (v) { this.attrs.open = ''; } else { delete this.attrs.open; } }
  get disabled() { return 'disabled' in this.attrs; } set disabled(v) { if (v) { this.attrs.disabled = ''; } else { delete this.attrs.disabled; } }
  get selected() { return 'selected' in this.attrs; }
  get type() { return this.attrs.type || (this.tagName === 'BUTTON' ? 'submit' : 'text'); } set type(v) { this.attrs.type = v; }
  get name() { return this.attrs.name || ''; } set name(v) { this.attrs.name = String(v); }
  set tabIndex(v) { this.attrs.tabindex = String(v); } get tabIndex() { return parseInt(this.attrs.tabindex || '0', 10); }
  get nextSibling() { const p = this.parentNode; if (!p) { return null; } const i = p.children.indexOf(this); return p.children[i + 1] || null; }
  get firstElementChild() { return this.children[0] || null; }
  get childNodes() { return this.children; } // gw: a save's answer put in place (giSwap)
  get tBodies() { return this.children.filter((c) => c.tagName === 'TBODY'); }
  select() { this.selected_ = true; }
  blur() { const d = global.document; if (d.activeElement === this) { d.activeElement = d.body; this.dispatchEvent(new Ev('blur')); } }
  get checked() { return 'checked' in this.attrs; } set checked(v) { if (v) { this.attrs.checked = ''; } else { delete this.attrs.checked; } }
  get previousSibling() { const p = this.parentNode; if (!p) { return null; } const i = p.children.indexOf(this); return i > 0 ? p.children[i - 1] : null; }
  replaceChild(n, o) { const i = this.children.indexOf(o); if (n.parentNode) { n.parentNode.removeChild(n); } n.parentNode = this; this.children[i] = n; o.parentNode = null; return o; }
  get href() { return this.attrs.href || ''; } set href(v) { this.attrs.href = String(v); }
  get title() { return this.attrs.title || ''; } set title(v) { this.attrs.title = String(v); }
  cloneNode(deep) { const c = new El(this.tagName.toLowerCase()); c.attrs = Object.assign({}, this.attrs); c._text = this._text; c._value = this._value;
    if (deep) { this.children.forEach((k) => c.appendChild(k.cloneNode(true))); } return c; }
  get placeholder() { return this.attrs.placeholder || ''; } set placeholder(v) { this.attrs.placeholder = v; }
  set htmlFor(v) { this.attrs.for = v; }
  get value() {
    if (this.tagName === 'SELECT') { const o = this.options[this.selectedIndex]; return o ? o.value : ''; }
    if (this.tagName === 'OPTION') { return 'value' in this.attrs ? this.attrs.value : this.textContent; }
    if (this.tagName === 'BUTTON') { return this.attrs.value || ''; }
    return this._value;
  }
  set value(v) {
    if (this.tagName === 'SELECT') { this.options.forEach((o) => { if (o.value === String(v)) { o.attrs.selected = ''; } else { delete o.attrs.selected; } }); return; }
    this._value = String(v);
  }
  get options() { return this.all().filter((e) => e.tagName === 'OPTION'); }
  get selectedIndex() { const os = this.options; const i = os.findIndex((o) => 'selected' in o.attrs); return i < 0 ? 0 : i; }
  get text() { return this.textContent; }
  get textContent() { return this._text + this.children.map((c) => c.textContent).join(''); }
  set textContent(v) { this.children.forEach((c) => { c.parentNode = null; }); this.children = []; this._text = String(v); }
  get firstChild() { return this.children[0] || null; }
  get parentElement() { return this.parentNode instanceof El ? this.parentNode : null; }
  get form() { if (this.attrs.form && global.document && global.document.getElementById) { return global.document.getElementById(this.attrs.form); } // form="id" (KG36)
    let p = this.parentNode; while (p && p.tagName !== 'FORM') { p = p.parentNode; } return p || null; }
  getAttribute(n) { return n in this.attrs ? this.attrs[n] : null; }
  setAttribute(n, v) { this.attrs[n] = String(v); }
  hasAttribute(n) { return n in this.attrs; }
  removeAttribute(n) { delete this.attrs[n]; }
  appendChild(c) { if (c.parentNode) { c.parentNode.removeChild(c); } c.parentNode = this; this.children.push(c); return c; }
  insertBefore(c, ref) { if (ref && this.children.indexOf(ref) < 0) { const e = new Error('NotFoundError: the node before which the new node is to be inserted is not a child of this node'); e.name = 'NotFoundError'; throw e; } // as the DOM does (CW-1271's look review)
    if (c.parentNode) { c.parentNode.removeChild(c); } c.parentNode = this; const i = this.children.indexOf(ref); this.children.splice(i < 0 ? this.children.length : i, 0, c); return c; }
  removeChild(c) { const i = this.children.indexOf(c); if (i >= 0) { this.children.splice(i, 1); } c.parentNode = null; return c; }
  all() { const out = []; const walk = (e) => { e.children.forEach((c) => { out.push(c); walk(c); }); }; walk(this); return out; }
  contains(e) { for (let p = e; p; p = p.parentNode) { if (p === this) { return true; } } return false; }
  querySelectorAll(sel) { return this.all().filter((e) => matches(e, sel, this)); }
  querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
  closest(sel) { for (let p = this; p instanceof El; p = p.parentNode) { if (matches(p, sel, null)) { return p; } } return null; }
  addEventListener(t, fn, cap) { this.listeners.push({ t, fn, cap: !!cap }); }
  removeEventListener(t, fn, cap) { this.listeners = this.listeners.filter((l) => !(l.t === t && l.fn === fn && l.cap === !!cap)); }
  dispatchEvent(ev) { return dispatch(this, ev); }
  getBoundingClientRect() { return { left: 10, right: 300, top: 100, bottom: 140, width: 290, height: 40 }; }
  focus() { const d = global.document; const old = d.activeElement; if (old === this) { return; } d.activeElement = this; if (old && old.dispatchEvent) { old.dispatchEvent(new Ev('blur')); } this.dispatchEvent(new Ev('focus')); }
  click() {
    const ev = new Ev('click', { bubbles: true }); this.dispatchEvent(ev);
    if (!ev.defaultPrevented && this.tagName === 'BUTTON' && this.type === 'submit' && this.form) { submit(this.form, this); }
  }
}
function parts(sel) {
  // "a > b c" -> [[compound, combinator-before], ...]
  const toks = []; let cur = ''; let depth = 0; let comb = ' ';
  const flush = () => { if (cur.trim()) { toks.push([cur.trim(), comb]); comb = ' '; } cur = ''; };
  for (const ch of sel) {
    if (ch === '[' || ch === '(') { depth++; } if (ch === ']' || ch === ')') { depth--; }
    if (depth === 0 && (ch === ' ' || ch === '>')) { flush(); if (ch === '>') { comb = '>'; } continue; }
    cur += ch;
  }
  flush();
  return toks;
}
function simple(e, c) {
  let rest = c;
  const m = rest.match(/^[a-zA-Z]+/); if (m) { if (e.tagName !== m[0].toUpperCase()) { return false; } rest = rest.slice(m[0].length); }
  while (rest) {
    let x;
    if ((x = rest.match(/^#([\w-]+)/))) { if (e.id !== x[1]) { return false; } }
    else if ((x = rest.match(/^\.([\w-]+)/))) { if (!e.cls().includes(x[1])) { return false; } }
    else if ((x = rest.match(/^\[([\w-]+)(?:([\^]?=)"([^"]*)")?\]/))) {
      if (!(x[1] in e.attrs)) { return false; }
      if (x[2] === '=' && e.attrs[x[1]] !== x[3]) { return false; }
      if (x[2] === '^=' && !e.attrs[x[1]].startsWith(x[3])) { return false; }
    } else if ((x = rest.match(/^:not\(([^()]*)\)/))) { if (simple(e, x[1])) { return false; } }
    else { throw new Error('selector not handled: ' + c); }
    rest = rest.slice(x[0].length);
  }
  return true;
}
function matches(e, sel, scope) {
  return sel.split(',').some((one) => {
    const ps = parts(one.trim());
    const test = (el, i) => {
      if (!simple(el, ps[i][0])) { return false; }
      if (i === 0) { return true; }
      if (ps[i][1] === '>') { const p = el.parentNode; return p instanceof El && test(p, i - 1); }
      for (let p = el.parentNode; p instanceof El; p = p.parentNode) { if (test(p, i - 1)) { return true; } }
      return false;
    };
    return test(e, ps.length - 1);
  });
}
function dispatch(target, ev) {
  ev.target = target;
  const path = []; for (let p = target; p; p = p.parentNode) { path.push(p); } if (!path.includes(global.document)) { path.push(global.document); }
  for (let i = path.length - 1; i >= 0; i--) { (path[i].listeners || []).filter((l) => l.t === ev.type && l.cap).forEach((l) => l.fn(ev)); }
  (target.listeners || []).filter((l) => l.t === ev.type && !l.cap).forEach((l) => l.fn(ev));
  if (ev.bubbles) { for (let i = 1; i < path.length && !ev.stopped; i++) { (path[i].listeners || []).filter((l) => l.t === ev.type && !l.cap).forEach((l) => l.fn(ev)); } }
  return !ev.defaultPrevented;
}
const sent = [];
const sentTo = []; // where each send went: the submitter's formaction, else the form's action (KG37)
function submit(form, submitter) {
  const ev = new Ev('submit', { bubbles: true }); ev.submitter = submitter; form.dispatchEvent(ev);
  if (ev.defaultPrevented) { return; }
  const data = {};
  // A form's controls: its own (but those naming another form) and those that name it with form="id" wherever they stand (KG37).
  const outside = form.id && global.document && global.document.body ? global.document.body.all().filter((e) => e.attrs.form === form.id && !form.contains(e)) : [];
  form.all().filter((e) => !e.attrs.form || e.attrs.form === form.id).concat(outside).forEach((e) => {
    if (!e.name || 'disabled' in e.attrs) { return; }
    if (e.tagName === 'INPUT' && !['submit', 'button', 'checkbox', 'radio'].includes(e.type)) { data[e.name] = e.value; }
    if (e.tagName === 'INPUT' && ['checkbox', 'radio'].includes(e.type) && e.checked) { data[e.name] = e.value; }
    if (e.tagName === 'SELECT') { data[e.name] = e.value; }
  });
  if (submitter && submitter.name) { data[submitter.name] = submitter.value; }
  sent.push(data);
  sentTo.push((submitter && submitter.attrs.formaction) || form.attrs.action || '');
}
function key(el, k, mods) {
  const ev = new Ev('keydown', Object.assign({ bubbles: true, key: k }, mods || {})); el.dispatchEvent(ev);
  if (mods && (mods.ctrlKey || mods.metaKey || mods.altKey || mods.shiftKey)) { return ev; }
  if (k === 'Enter' && !ev.defaultPrevented && el.tagName === 'INPUT' && el.form) {
    const first = el.form.all().find((e) => e.tagName === 'BUTTON' && e.type === 'submit');
    if (first) { first.click(); }
  }
  return ev;
}
function typeIn(el, text) { el.value = text; el.dispatchEvent(new Ev('input', { bubbles: true })); }
function advance(ms) { now += ms; const due = timers.filter((t) => t.at <= now); timers = timers.filter((t) => t.at > now); due.forEach((t) => t.fn()); }
function setup() {
  const document = new El('#document');
  document.tagName = '#DOCUMENT';
  document.body = new El('body'); document.appendChild(document.body);
  document.documentElement = { clientWidth: 1200, classList: { add() {} } };
  document.activeElement = document.body;
  document.createElement = (t) => new El(t);
  document.createTextNode = (t) => { const e = new El('#text'); e._text = String(t); return e; };
  document.getElementById = (id) => document.body.all().find((e) => e.id === id) || null;
  global.document = document;
  Object.assign(win, {
    innerWidth: 1200, innerHeight: 800, document,
    addEventListener() {}, Event: Ev,
    setTimeout: (fn, ms) => { const t = { fn, at: now + (ms || 0), id: Math.random() }; timers.push(t); return t.id; },
    clearTimeout: (id) => { timers = timers.filter((t) => t.id !== id); },
    requestAnimationFrame: (fn) => { fn(); return 1; },
    getComputedStyle: () => ({ overflowX: 'visible', overflowY: 'visible', fontSize: '16px', getPropertyValue: () => '' }),
    fetch: () => Promise.reject(new Error('no network in the harness')), DOMParser: function () {},
  });
  global.window = win;
  return document;
}
function el(tag, attrs, kids) { const e = new El(tag); Object.entries(attrs || {}).forEach(([k, v]) => { if (k === 'text') { e._text = v; } else if (k === 'value' && tag === 'input') { e._value = v; } else { e.attrs[k] = v; } }); (kids || []).forEach((c) => e.appendChild(c)); return e; }
module.exports = { setup, el, key, typeIn, advance, sent, sentTo, Ev, El };
