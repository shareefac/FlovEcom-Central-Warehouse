// CW-1308: New take-out by scanning, driven key by key: the real app.js in the page the real PHP drew, its lookups answered by the real PHP (docs/dev.md says
// how to run it, and when it must be run). node scan.js [sections]
'use strict';
const { Page, api, wait, check, same, section, done } = require('./client.js');
const face = (p, name) => p.$('input[name="' + name + '"]').nextElementSibling.querySelector('.bp-box');
const val = (p, n) => p.$('input[name="' + n + '"]').value;
const qty = (p, n) => p.$('input[name="qty_' + n + '"]');
const box = (p) => p.$('#bond-scan');
const isOpen = (p) => !p.$('.bp-panel').hidden;
const at = (p) => { const e = p.doc.activeElement; if (!e || e === p.doc.body) { return 'body'; } if (e === box(p)) { return 'scan'; } if (e.classList.contains('bp-box')) { return 'field ' + e.parentNode.previousElementSibling.name; } return e === p.$('.bp-find input') ? 'search' : (e.name || e.tagName); };
const said = (p) => p.$('.sc-said').textContent;
const list = (p) => p.$$('.bp-list > li').map((li) => [...li.children].map((s) => s.textContent.replace(/\s+/g, ' ').trim()).filter((x, i) => i !== 1).join(' | '));
const line = (p, n) => [val(p, 'item_' + n).slice(10), val(p, 'place_' + n), val(p, 'qty_' + n)];
const of = (p, n) => qty(p, n).closest('tr').querySelector('[data-bond-of]').textContent;
const looks = (p) => p.sent.filter((s) => /\/choices\/scan/.test(s.path)).map((s) => decodeURIComponent(s.path.split('q=')[1]));
const posts = (p) => p.sent.filter((s) => s.m === 'POST').length;
const go = (p) => p.$('form[data-bond-form] p.actions button.primary');
const picked = (p) => { const e = p.doc.activeElement; return e.value.slice(e.selectionStart, e.selectionEnd); };
const isScan = (r) => /choices\/scan/.test(r.path);
const click = (p, el) => { el.dispatchEvent(new p.w.MouseEvent('mousedown', { bubbles: true, cancelable: true })); el.focus && /^(BUTTON|INPUT|A)$/.test(el.tagName) && el.focus(); el.click(); };
// a scan and its answer: the cursor back in Units, or a sentence, or a list
const scan = async (p, code, end) => { const n = looks(p).length; p.keys(code, end); await p.until(() => looks(p).length > n, 6000, 'asked ' + code); await wait(80); };
const BLUE = 'Blue Razz Gummy Bear 5mg'; const ICE = 'Elux Legend Banana Ice 20mg'; const COLA = 'Cola Ice 20mg'; const MANGO = 'Mango 10mg';
const fresh = async (q, phone, who) => { const p = new Page(who); if (phone) { p.phone = { height: 640 }; } return p.open('/ui/bond/take-outs/new' + (q || '')); };

(async () => {
  let blue; let ice; let cola; let mango;
  await section('data', async () => {
    await api('bond');
    blue = await api('item', { name: BLUE, here: 8000, barcode: '5056168833443' });
    ice = await api('item', { name: ICE, here: 503, barcode: '5056168811113' });
    cola = await api('item', { name: COLA, here: 77 });
    mango = await api('item', { name: MANGO, here: 900, barcode: '012345678905' });
    await api('putin', { sku: blue, place: 'A1-1', qty: 3600 });
    await api('putin', { sku: mango, place: 'A1-2', qty: 500 });
    await api('putin', { sku: ice, place: 'A2', qty: 100 });
    await api('putin', { sku: ice, place: 'A3', qty: 20 });
    await api('putin', { sku: cola, place: 'A3', qty: 7 });
    check('data made', blue > 0 && mango > 0);
  });

  await section('one after the other', async () => {
    const p = await fresh();
    same('the bar is shown, the cursor in it, nothing asked', [p.$('.sc-bar').hidden, at(p), looks(p), isOpen(p)], [false, 'scan', [], false]);
    same('no on-screen keyboard over the lines until the box is touched', box(p).getAttribute('inputmode'), 'none');
    box(p).dispatchEvent(new p.w.Event('pointerdown', { bubbles: true })); same('touched: letters can be typed', box(p).getAttribute('inputmode'), 'text');
    await scan(p, 'a1-1');
    same('the product, the place, what is there, Units empty, the cursor in Units', [line(p, 1), of(p, 1), at(p)], [[BLUE, 'A1-1', ''], 'of 3,600 there', 'qty_1']);
    same('the box is empty again, what was found is heard', [box(p).value, said(p), p.$('.sc-said').getAttribute('data-state')], ['', BLUE + ', line 1. Type how many you took.', 'found']);
    same('the line is marked and brought in sight', [p.$$('tr.sc-now').length, p.$('tr.sc-now') === qty(p, 1).closest('tr'), p.scrolls.slice(-1)[0]], [1, true, ['into', 'TR']]);
    p.keys('', 'Enter'); same('a second Enter of the scanner: still in Units, said', [at(p), said(p)], ['qty_1', 'Type how many you took on line 1 first: a whole number above 0.']);
    p.keys('0'); same('0 is no number', at(p), 'qty_1');
    qty(p, 1).select(); p.keys('300'); same('Units + Enter: back to the scan box', [at(p), val(p, 'qty_1'), said(p)], ['scan', '300', '']);
    await scan(p, 'A2', 'Tab');
    same('the next one, a scanner that sends Tab', [line(p, 2), at(p), p.$$('tr[data-bond-line]').length], [[ICE, 'A2', ''], 'qty_2', 3]);
    p.keys('5'); await scan(p, '5056168833443');
    same('a barcode of what is on line 1 already: that line, no second one', [at(p), line(p, 1), line(p, 3), said(p)], ['qty_1', [BLUE, 'A1-1', '300'], ['', '', ''], 'A1-1 is on line 1 already. Type all you took from it there.']);
    same('its units are selected: the next figures take their place', [qty(p, 1).selectionStart, qty(p, 1).selectionEnd], [0, 3]);
    p.keys('350'); same('350 now', [val(p, 'qty_1'), at(p)], ['350', 'scan']);
    p.keys('', 'Tab'); p.keys('', 'Enter'); same('Enter in the empty box asks nothing', looks(p).length, 3);
    await p.press(p.$('form[data-bond-form] button.primary'));
    same('saved', [p.status, /take-outs\/\d+\?notice=saved$/.test(p.path), await api('lines', { kind: 'take_out' })], [200, true, [BLUE + ' A1-1>- 350', ICE + ' A2>- 5']]);
    same('no script error', p.errors, []);
  });

  await section('a label scanned in Units', async () => {
    const p = await fresh();
    await scan(p, 'A1-1'); p.keys('300', ''); await scan(p, 'A1-2');
    same('"300A1-2": 300 stays, A1-2 is the next line', [line(p, 1), line(p, 2), at(p)], [[BLUE, 'A1-1', '300'], [MANGO, 'A1-2', ''], 'qty_2']);
    await scan(p, 'a2');
    same('no units typed yet: the scan is taken, no letter left behind, the cursor on the new line', [line(p, 2), line(p, 3), at(p)], [[MANGO, 'A1-2', ''], [ICE, 'A2', ''], 'qty_3']);
    p.keys('4'); same('Enter: the line still without its units first', at(p), 'qty_2');
    p.keys('6'); same('then the box', at(p), 'scan');
    qty(p, 1).focus(); qty(p, 1).select(); await scan(p, 'A2');
    same('a scan over the selected 300 leaves 300', [val(p, 'qty_1'), at(p)], ['300', 'qty_3']);
    qty(p, 1).focus(); qty(p, 1).setSelectionRange(3, 3); await scan(p, '5056168811113');
    same('a barcode after 300: where the units end is not guessed, they are asked again', [val(p, 'qty_1'), looks(p).slice(-1)], ['', ['5056168811113']]);
    p.key(p.$('.bp-find input'), 'Escape');
    qty(p, 1).focus(); p.keys('300', ''); qty(p, 1).setSelectionRange(3, 3); await scan(p, '012345678905');
    same('the same for a barcode of 12 figures that starts with 0', [val(p, 'qty_1'), parseInt(looks(p).slice(-1)[0], 10)], ['', 12345678905]);
    qty(p, 1).focus(); await scan(p, '123456789');
    same('figures that are no units and no barcode: looked up, not left there', [val(p, 'qty_1'), said(p)], ['', 'No place or product has the code 123456789. Type the units of line 1 again.']);
    qty(p, 1).focus(); p.keys('7', ''); qty(p, 1).setSelectionRange(1, 1); p.keys('a3', ''); click(p, p.$('input[name="note"]'));
    await p.until(() => isOpen(p), 6000, 'the list of A3');
    same('a label left in Units with the mouse: taken from there', [val(p, 'qty_1'), looks(p).slice(-1)], ['7', ['a3']]);
    same('no script error', p.errors, []);
  });

  await section('several', async () => {
    const p = await fresh();
    await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice');
    same('a place with two products: only those, with their units there', [list(p), at(p), line(p, 1)], [[COLA + ' | 7 there', ICE + ' | 20 there'], 'search', ['', '', '']]);
    p.keys('A1-2'); await wait(300);
    same('a label read meanwhile waits', [isOpen(p), list(p).length, line(p, 1)], [true, 2, ['', '', '']]);
    click(p, p.$$('.bp-list > li')[1]); await p.until(() => val(p, 'item_2') !== '', 6000, 'the one that waited');
    same('chosen: product and place; then the label that waited', [line(p, 1), line(p, 2), at(p)], [[ICE, 'A3', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    await scan(p, '#' + ice); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places');
    same('a product on two places: on its line, its places asked', [line(p, 3), list(p), at(p)], [[ICE, '', ''], ['A2', 'A3'], 'search']);
    p.keys('a2'); await p.until(() => val(p, 'place_3') !== '', 6000, 'the place label');
    same('the label of the place answers it', [line(p, 3), of(p, 3), at(p)], [[ICE, 'A2', ''], 'of ' + await api('held', { place: 'A2', sku: ice }) + ' there', 'qty_3']);
    await scan(p, '5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places again');
    p.keys('a3'); await p.until(() => val(p, 'item_4') === '', 6000, 'on a line already');
    same('chosen place is on line 1 already: that line, the new one empty again', [at(p), line(p, 4), said(p)], ['qty_1', ['', '', ''], 'A3 is on line 1 already. Type all you took from it there.']);
    await scan(p, 'A3'); await p.until(() => isOpen(p), 6000, 'the choice'); await wait(60); p.key(p.$('.bp-find input'), 'Escape'); await wait(60);
    same('shut without a choice: nothing filled, back in the box', [isOpen(p), at(p), line(p, 4)], [false, 'scan', ['', '', '']]);
    await scan(p, 'A1-1'); same('and the next scan works', [line(p, 4), at(p)], [[BLUE, 'A1-1', ''], 'qty_4']);
    same('no script error', p.errors, []);
  });

  // ---- what the independent test found (fix round 1) ------------------------------------------------------------------------------------------------
  const start = () => '?sku=' + blue + '&place=A1-1';
  await section('units are never cut', async () => {
    // line 1 is there, the cursor in its Units: `was` stands in it, `typed` over it, the cursor put at `caret`, then a label
    const units = async (was, typed, caret, label) => { const p = await fresh(start()); if (was) { p.keys(was, ''); qty(p, 1).select(); } p.keys(typed, ''); if (caret !== null) { qty(p, 1).setSelectionRange(caret, caret); } p.keys(label || ''); await p.settle(); return p; };
    for (const [typed, code] of [['2k', 'k'], ['1e3', 'e3'], ['3o0', 'o0'], ['5 boxes', 'boxes'], ['24 units', 'units'], ['3600mg', 'mg'], ['300Q9', 'Q9']]) {
      const p = await units('', typed, null); same(typed + ' + Enter: no figure of it stays, it is asked again', [val(p, 'qty_1'), said(p), at(p)], ['', 'No place or product has the code ' + code + '. Type the units of line 1 again.', 'qty_1']);
    }
    for (const [what, was, typed, caret, n] of [['before the last 0', '', '300', 2, '300'], ['at the start', '', '300', 0, '300'], ['at the start, 5 before that', '5', '300', 0, '300'], ['before the 2', '', '302', 2, '302'], ['at the end', '', '3,000', 5, '3000']]) {
      const p = await units(was, typed, caret, 'A1-2'); same(typed + ', the cursor ' + what + ', a label: the whole number stays, the label is read', [looks(p), line(p, 1), line(p, 2), at(p)], [['A1-2'], [BLUE, 'A1-1', n], [MANGO, 'A1-2', ''], 'qty_2']);
    }
    let p = await units('77', '', null, 'Q9'); same('an unknown label over the selected 77: 77 as it stood', [val(p, 'qty_1'), said(p)], ['77', 'No place or product has the code Q9.']);
    p = await fresh(start()); p.keys('77', ''); qty(p, 1).select(); p.keys('Q9'); await p.settle(); same('the same, no key in between', [val(p, 'qty_1'), at(p)], ['77', 'scan']);
    p = await fresh(start()); p.keys('77', ''); qty(p, 1).select(); p.keys('012345678905'); await p.settle(); same('a barcode over the selected 77: found, 77 stays', [val(p, 'qty_1'), line(p, 2), at(p)], ['77', [MANGO, 'A1-2', ''], 'qty_2']);
    p = await fresh(start()); p.keys('5', ''); qty(p, 1).select(); p.keys('301234567890'); await p.settle(); same('30 typed over 5, then a code of figures nobody knows: never 5 again, asked', [val(p, 'qty_1'), / Type the units of line 1 again\.$/.test(said(p)), at(p)], ['', true, 'qty_1']);
    p = await fresh(start()); p.keys('300', ''); await scan(p, '012345678905'); same('a barcode after 300: found, the units of line 1 are asked, and said', [val(p, 'qty_1'), line(p, 2), said(p), at(p)], ['', [MANGO, 'A1-2', ''], 'Type the units of line 1 again.', 'qty_2']);
    p.keys('4'); same('Enter: back to line 1', at(p), 'qty_1');
    p = await fresh(start()); p.put(qty(p, 1), '300A1-2', 'insertFromPaste'); p.keys(''); await p.settle(); same('units and label in one go', [val(p, 'qty_1'), line(p, 2)], ['300', [MANGO, 'A1-2', '']]);
    p = await fresh(start()); p.drop = isScan; p.keys('2k'); await p.settle(); same('no answer: asked again too', [val(p, 'qty_1'), said(p), at(p)], ['', 'No answer for k. Check the connection, then scan it again. Type the units of line 1 again.', 'qty_1']);
    p = await fresh(start()); p.hold = isScan; p.keys('2k'); await p.until(() => p.held.length === 1); qty(p, 1).focus(); qty(p, 1).select(); p.keys('2000', ''); p.hold = null; p.letGo(); await p.settle(); same('typed anew before the answer: that stays', [val(p, 'qty_1'), said(p)], ['2000', 'No place or product has the code k.']);
    p = await fresh(start()); p.keys('2k', ''); const n = await api('docs'); await p.press(go(p)); await p.settle();
    same('2k, Take out: nothing is sent, the units are asked', [posts(p), val(p, 'qty_1'), at(p), said(p)], [0, '', 'qty_1', 'k was scanned just before Take out, so nothing is saved yet. Check the lines, then press Take out again. No place or product has the code k. Type the units of line 1 again.']);
    await p.press(go(p)); await p.settle(); same('Take out again: refused, nothing saved', [p.status, p.$('p.error') && p.$('p.error').textContent.trim(), (await api('docs')) - n], [422, 'Line 1: Units are a whole number above 0.', 0]);
    p = await fresh(start()); p.keys('9999', ''); await p.press(go(p)); await p.settle(); same('a refused form: the wrong units are selected', [p.status, at(p), picked(p)], [409, 'qty_1', '9999']);
    const r = p; await scan(r, 'A1-2'); same('a label right then is read, 9999 as it stood', [line(r, 1), line(r, 2), at(r)], [[BLUE, 'A1-1', '9999'], [MANGO, 'A1-2', ''], 'qty_2']);
    p = await fresh(start()); p.keys('9999', ''); await p.press(go(p)); await p.settle(); p.keys('90', ''); same('90 typed right then takes its place', val(p, 'qty_1'), '90');
    same('no script error', [p.errors, r.errors], [[], []]);
  });

  await section('a label in a list', async () => {
    const two = [[MANGO, 'A1-2', ''], 'qty_1', false];
    for (const [what, name, end, by] of [['the closed product box', 'item_1', 'Enter'], ['the same, a scanner that sends Tab', 'item_1', 'Tab'], ['the closed place box, no product yet', 'place_1', 'Enter'], ['the same, Tab', 'place_1', 'Tab'], ['the open product list', 'item_1', 'Enter', 'click']]) {
      const p = await fresh(); if (by) { click(p, face(p, name)); await p.until(() => list(p).length > 0); } else { face(p, name).focus(); } p.keys('A1-2', end); await p.settle(); same(what + ': the label goes to the bar', [line(p, 1), at(p), isOpen(p)], two); same('no script error', p.errors, []);
    }
    for (const phone of [false, true]) {
      const p = await fresh(start(), phone); p.keys('12'); same('from Bond stock, 12, Enter: the next line (BE2)', at(p), 'field item_2'); p.keys('A1-2'); await p.settle(); same('and the next label is read' + (phone ? ', on a phone' : ''), [line(p, 1), line(p, 2), at(p), isOpen(p)], [[BLUE, 'A1-1', '12'], [MANGO, 'A1-2', ''], 'qty_2', false]);
    }
    const p = await fresh(); await scan(p, '5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); p.keys('A1-2'); await p.settle();
    same('its places asked, a wrong label: said, selected', [isOpen(p), p.$('.bp-says').textContent, picked(p), line(p, 1)], [true, 'This product is not on that place.', 'A1-2', [ICE, '', '']]);
    p.keys('A2'); await p.settle(); same('the right label then takes its place', [line(p, 1), at(p)], [[ICE, 'A2', ''], 'qty_1']);
    const q = await fresh(); await scan(q, '5056168811113'); await q.until(() => isOpen(q) && list(q).length === 2, 6000, 'its places'); q.key(q.$('.bp-find input'), 'Escape'); same('the places shut', at(q), 'field place_1');
    q.keys('A1-2'); await q.settle(); same('then a label of another place: a line of its own', [line(q, 1), line(q, 2), at(q)], [[ICE, '', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    const s = await fresh(); await scan(s, 'A3'); await s.until(() => isOpen(s) && list(s).length === 2, 6000, 'the choice'); s.keys('5056168833443'); await s.settle(); same('a place\'s products asked, a barcode of none of them: selected', [isOpen(s), picked(s)], [true, '5056168833443']);
    s.keys('CW-' + String(cola).padStart(6, '0')); await s.settle(); same('the right one then', [line(s, 1), at(s)], [[COLA, 'A3', ''], 'qty_1']);
    const t = await fresh(); await scan(t, 'A3', 'Tab'); await t.until(() => isOpen(t) && list(t).length === 2, 6000, 'the choice'); t.keys('A1-2', 'Tab'); await t.settle(); same('a Tab scanner: the label waits, the list stays', [isOpen(t), list(t).length], [true, 2]);
    click(t, t.$$('.bp-list > li')[0]); await t.settle(); same('then both', [line(t, 1), line(t, 2)], [[COLA, 'A3', ''], [MANGO, 'A1-2', '']]);
    const u = await fresh(); await scan(u, '5056168811113', 'Tab'); await u.until(() => isOpen(u) && list(u).length === 2, 6000, 'its places'); u.keys('A2', 'Tab'); await u.settle(); same('a Tab scanner: the label of its place', [line(u, 1), at(u)], [[ICE, 'A2', ''], 'qty_1']);
    const v = await fresh(); face(v, 'item_1').focus(); v.keys('cola'); await v.settle(); same('words with Enter choose as before (BE2)', [line(v, 1), looks(v)], [[COLA, 'A3', ''], []]);
    const x = await new Page().open('/ui/bond/moves/new'); face(x, 'item_1').focus(); x.keys('A1-2'); await x.settle(); same('a move: as it was', [isOpen(x), x.$('.bp-find input').value, picked(x)], [true, 'A1-2', '']);
    same('no script error', [p.errors, q.errors, s.errors, t.errors, u.errors, v.errors, x.errors], [[], [], [], [], [], [], []]);
  });

  await section('units in the scan box', async () => {
    const no = '300 was typed in the scan box. Type how many you took in Units of line 1.';
    const p = await fresh(); p.hold = isScan; p.keys('A1-1'); p.keys('300'); p.hold = null; p.letGo(); await p.settle(); same('300, Enter before the answer: not looked up, said, the cursor in Units', [looks(p), line(p, 1), said(p), at(p)], [['A1-1'], [BLUE, 'A1-1', ''], no, 'qty_1']);
    const q = await fresh(); q.hold = isScan; q.keys('A1-1'); q.keys('30', ''); q.hold = null; q.letGo(); await q.settle(); same('half typed when the answer comes: nothing of it lost', [box(q).value, at(q)], ['30', 'scan']); q.keys('0'); await q.settle(); same('then Enter', [looks(q), said(q), at(q)], [['A1-1'], no, 'qty_1']);
    q.keys('300'); same('typed there: done', [val(q, 'qty_1'), at(q), said(q)], ['300', 'scan', '']);
    const r = await fresh(); await scan(r, 'A1-1'); await scan(r, 'Q9'); same('a wrong label while line 1 waits for its units: said, the cursor back there', [said(r), at(r)], ['No place or product has the code Q9.', 'qty_1']); r.keys('300'); same('300 goes in', [val(r, 'qty_1'), at(r)], ['300', 'scan']);
    await scan(r, '300'); same('no line waits for units: looked up', said(r), 'No place or product has the code 300.');
    const s = await fresh(); await scan(s, 'A1-1'); box(s).focus(); s.keys('300', ''); await s.press(go(s)); await s.settle(); same('300 in the box, Take out: nothing is sent', [posts(s), said(s), at(s)], [0, no, 'qty_1']);
    same('no script error', [p.errors, q.errors, r.errors, s.errors], [[], [], [], []]);
  });

  await section('the note', async () => {
    const remark = (p) => p.$('input[name="note"]'); const n = await api('docs');
    const p = await fresh(start()); p.keys('3', ''); p.told(qty(p, 1)); remark(p).focus(); p.keys('A1-2'); await p.settle(); same('a label read in the note: nothing is saved', [posts(p), (await api('docs')) - n], [0, 0]); same('it is on its line, the note empty', [val(p, 'note'), line(p, 2), at(p)], ['', [MANGO, 'A1-2', ''], 'qty_2']);
    const q = await fresh(start()); q.keys('3', ''); remark(q).focus(); q.keys('for Leeds', ''); await wait(200); q.keys('A1-2', 'Tab'); await q.settle(); same('after words of a person: the words stay', [val(q, 'note'), line(q, 2), at(q)], ['for Leeds', [MANGO, 'A1-2', ''], 'qty_2']);
    const r = await fresh(start()); r.keys('3', ''); remark(r).focus(); for (const c of 'box of A1-2') { r.keys(c, ''); await wait(110); } r.keys(''); await r.settle(); same('typed by hand: it is a note, and Enter saves nothing', [posts(r), val(r, 'note'), looks(r), at(r)], [0, 'box of A1-2', [], 'scan']);
    same('nothing was saved', (await api('docs')) - n, 0);
    await r.press(go(r)); await r.settle(); same('Take out does', [/take-outs\/\d+\?notice=saved$/.test(r.path), (await api('docs')) - n], [true, 1]);
    same('no script error', [p.errors, q.errors, r.errors], [[], [], []]);
  });

  await section('what the bar says', async () => {
    const p = await fresh(start()); p.keys('5'); box(p).focus(); p.hold = isScan; p.keys('A1-2'); for (let i = 0; i < 3; i++) { await p.press(go(p)); }
    same('Take out three times during a lookup: said once', [said(p), posts(p)], ['A1-2 was scanned just before Take out, so nothing is saved yet. Check the lines, then press Take out again.', 0]); p.hold = null; p.letGo(); await p.settle(); same('the line of the label, its units next', [line(p, 2), at(p)], [[MANGO, 'A1-2', ''], 'qty_2']);
    const q = await fresh(); await scan(q, 'Q9'); q.hold = isScan; q.keys('Q9'); same('the same unknown code again: the sentence before it goes at once', [said(q), q.$('.sc-hint').hidden], ['Looking up Q9...', true]); q.hold = null; q.letGo(); await q.settle(); same('and is said again', said(q), 'No place or product has the code Q9.');
    const refused = 'CW could not look up A1-2. Scan it again, or choose the product on its line by hand.'; for (const n of [500, 403, 404]) { q.fake = (r) => isScan(r) && n; await scan(q, 'A1-2'); same(n + ': not the connection', [said(q), at(q), line(q, 1)], [refused, 'scan', ['', '', '']]); }
    q.fake = (r) => isScan(r) && 401; await scan(q, 'A1-2'); same('401', said(q), 'You were signed out, so A1-2 was not looked up. What you typed is still on this page, but it is not saved.');
    const r = await fresh(); await scan(r, 'A1-1'); r.keys(''); const u = qty(r, 1); const by = r.doc.getElementById(u.getAttribute('aria-describedby') || '-'); same('Enter with no units: the box says so itself', [u.getAttribute('aria-invalid'), by && by.textContent], ['true', 'Type how many you took on line 1 first: a whole number above 0.']);
    r.keys('3', ''); same('until something is typed', [u.getAttribute('aria-invalid'), u.hasAttribute('aria-describedby')], ['false', false]);
    same('no script error', [p.errors, q.errors, r.errors], [[], [], []]);
  });

  await section('says why', async () => {
    await api('count', { place: 'A2' }); await api('off', { place: 'A1-3' });
    const p = await fresh(); const ask = async (q) => { await scan(p, q); return [said(p), at(p), box(p).value, line(p, 1), p.$('.sc-said').getAttribute('data-state')]; };
    const no = (text) => [text, 'scan', '', ['', '', ''], 'bad'];
    same('no such code', await ask('B9'), no('No place or product has the code B9.'));
    same('a split level', await ask('A1'), no('A1 is split into lines. Scan the label of the line, for example A1-1.'));
    same('switched off', await ask('A1-3'), no('A1-3 is switched off: it holds nothing.'));
    same('being counted', await ask('A2'), no('A2 is being counted: nothing leaves it until the count is done.'));
    same('the sentence is told at once', [p.$('.sc-said').getAttribute('role'), p.$('.sc-hint').hidden], ['status', true]);
    await wait(400); same('and stays until the next scan', said(p), 'A2 is being counted: nothing leaves it until the count is done.');
    await scan(p, 'A1-2'); same('then it is gone', [p.$('.sc-said').getAttribute('data-state'), line(p, 1)], ['found', [MANGO, 'A1-2', '']]);
    await scan(p, '5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); p.keys('A2'); await p.settle(); same('one of its places is being counted: said there, selected', [/^A2: /.test(p.$('.bp-says').textContent), picked(p)], [true, 'A2']);
    p.keys('A3'); await p.settle(); same('the other one then', line(p, 2), [ICE, 'A3', '']);
    const f = [p.$('.sc-bar').contains(p.$('form[data-bond-form]')), box(p).name]; same('nothing of the bar is sent', f, [false, '']);
    same('no script error', p.errors, []);
  });

  await section('quick', async () => {
    const p = await fresh(); let n = 0; p.hold = (r) => isScan(r) && ++n === 1;
    p.keys('A1-1'); p.keys('A1-2'); p.keys('ZZ1'); p.keys('A1-1'); await p.until(() => p.held.length === 1, 3000, 'held'); await wait(200);
    same('the first is on its way: said, the others wait, nothing filled', [said(p), looks(p), line(p, 1), at(p)], ['Looking up A1-1...', [], ['', '', ''], 'scan']);
    p.letGo(); await p.until(() => looks(p).length === 4, 6000, 'all four'); await wait(100);
    same('in their order, one line each, the same place once', [looks(p), line(p, 1), line(p, 2), line(p, 3)], [['A1-1', 'A1-2', 'ZZ1', 'A1-1'], [BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], ['', '', '']]);
    same('what went wrong is still said', said(p), 'No place or product has the code ZZ1. A1-1 is on line 1 already. Type all you took from it there.');
    same('the cursor on the last one found', at(p), 'qty_1');
    const q = await fresh(); q.hold = (r) => /choices\/scan/.test(r.path) && looks(q).length === 0 && !q.held.length;
    q.keys('A1-1'); await q.until(() => q.held.length === 1, 3000, 'held'); q.keys('A1', ''); q.letGo(); await q.until(() => val(q, 'item_1') !== '', 6000, 'line 1'); await wait(60);
    same('the answer comes in the middle of the next label: the cursor stays', [at(q), box(q).value], ['scan', 'A1']);
    q.keys('-2'); await q.until(() => val(q, 'item_2') !== '', 6000, 'line 2'); await wait(60); same('nothing of it lost', [line(q, 2), at(q)], [[MANGO, 'A1-2', ''], 'qty_2']);
    q.keys('8'); same('Enter: line 1 has no units yet', at(q), 'qty_1');
    const l = await fresh(); l.hold = (r) => /choices\/scan/.test(r.path) && !l.held.length && looks(l).length === 0;
    l.keys('A3'); await l.until(() => l.held.length === 1, 3000, 'held'); l.keys('A1', ''); l.letGo(); await l.until(() => isOpen(l), 6000, 'the choice');
    same('a choice comes in the middle of the next label: it goes on in the list, the place is named', [l.$('.bp-find input').value, l.$('.bp-find input').placeholder, at(l), box(l).value], ['A1', 'Products on A3', 'search', '']);
    l.keys('-2'); await l.until(() => list(l).length === 2, 6000, 'both products'); click(l, l.$$('.bp-list > li')[0]); await l.until(() => val(l, 'item_2') !== '', 6000, 'line 2'); await wait(60);
    same('both on their lines', [line(l, 1), line(l, 2), at(l)], [[COLA, 'A3', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    same('no script error', [p.errors, q.errors, l.errors], [[], [], []]);
  });

  await section('no answer', async () => {
    const p = await fresh(); await scan(p, 'A1-1'); p.keys('9');
    p.hold = (r) => /choices\/scan/.test(r.path) && !p.held.length; const t = Date.now(); p.keys('A1-2'); p.keys('A2');
    await p.until(() => /^No answer/.test(said(p)), 7000, 'given up'); const ms = Date.now() - t;
    same('5 seconds, then both are named, nothing filled', [said(p), line(p, 2), at(p), ms >= 4900 && ms < 5900], ['No answer for A1-2, A2. Check the connection, then scan it again.', ['', '', ''], 'scan', true]);
    p.letGo(); await wait(300); same('the late answer fills nothing', [line(p, 2), said(p)], [['', '', ''], 'No answer for A1-2, A2. Check the connection, then scan it again.']);
    p.hold = null; p.drop = (r) => /choices\/scan/.test(r.path); await scan(p, 'A1-2');
    same('no connection', [said(p), line(p, 2)], ['No answer for A1-2. Check the connection, then scan it again.', ['', '', '']]);
    p.drop = null; await scan(p, 'A1-2'); same('again: it works', [line(p, 2), at(p)], [[MANGO, 'A1-2', ''], 'qty_2']); p.keys('3');
    p.who = 'guest'; await scan(p, 'A3');
    same('signed out: said, what was typed is there', [said(p), line(p, 1), line(p, 2), at(p), posts(p)],
      ['You were signed out, so A3 was not looked up. What you typed is still on this page, but it is not saved.', [BLUE, 'A1-1', '9'], [MANGO, 'A1-2', '3'], 'scan', 0]);
    same('no script error', p.errors, []);
  });

  await section('by hand', async () => {
    const p = await fresh(); p.key(face(p, 'item_1'), 'ArrowDown'); await p.until(() => p.$$('.bp-list > li').length > 0, 6000, 'list');
    click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(BLUE) >= 0)); same('chosen by hand', at(p), 'qty_1');
    p.keys('10'); same('Enter keeps its way: the next line (BE2)', at(p), 'field item_2');
    p.$('button.btn.primary').focus(); await scan(p, 'A1-2'); same('a scan on a button: in the box, the button not pressed', [line(p, 2), at(p), posts(p)], [[MANGO, 'A1-2', ''], 'qty_2', 0]);
    p.doc.activeElement.blur(); same('nowhere', at(p), 'body'); await scan(p, 'A1-1'); same('a scan with the cursor nowhere', [at(p), said(p)], ['qty_1', 'A1-1 is on line 1 already. Type all you took from it there.']);
    p.key(face(p, 'item_2'), 'Delete'); same('a line emptied is no scanned line any more', [qty(p, 2).closest('tr').hasAttribute('data-scanned'), line(p, 2)], [false, ['', '', '']]);
    const n = p.sent.length; p.hold = (r) => /choices\/scan/.test(r.path); box(p).focus(); p.keys('A1-2', ''); p.$('form[data-bond-form] button.primary').click(); await wait(50);
    same('Take out with a label in the box: looked up first, nothing sent', [said(p), posts(p)], ['A1-2 was scanned just before Take out, so nothing is saved yet. Check the lines, then press Take out again.', 0]);
    p.hold = null; p.letGo(); await p.until(() => p.sent.length > n && val(p, 'item_2') !== '', 6000, 'line 2'); await wait(60); same('on its line', [line(p, 2), at(p), /^A1-2 was scanned/.test(said(p))], [[MANGO, 'A1-2', ''], 'qty_2', true]);
    same('no script error', p.errors, []);
  });

  await section('starts', async () => {
    const p = await fresh('?sku=' + mango + '&place=A1-2'); same('from Bond stock: the cursor in Units, the bar there', [at(p), p.$('.sc-bar').hidden, val(p, 'place_1')], ['qty_1', false, 'A1-2']);
    const r = await fresh('?release=1'); same('the release list\'s form too', [at(r), r.$('.sc-bar').hidden], ['scan', false]); await scan(r, 'A1-2'); same('and works', [line(r, 1), at(r)], [[MANGO, 'A1-2', ''], 'qty_1']);
    for (const path of ['/ui/bond/put-ins/new', '/ui/bond/moves/new']) { const q = await new Page().open(path); same('no bar on ' + path, [q.$('.sc-bar'), q.$('.has-scan'), q.errors], [null, null, []]); }
    const none = new Page(); none.before = (w) => { delete w.fetch; }; await none.open('/ui/bond/take-outs/new'); same('without what it needs the bar is not drawn', [none.$('.sc-bar').hidden, none.errors], [true, []]);
    const m = await fresh('', true); await scan(m, 'A1-1');
    same('a phone\'s keypad sends Enter on every line, the new one too', [m.$$('input[name^="qty_"]').map((x) => x.getAttribute('enterkeyhint')), m.$$('input[name^="qty_"]').map((x) => x.maxLength)], [['next', 'next', 'next'], [120, 120, 120]]);
    same('a phone: Take out sticks, the empty line and no more', [m.$('p.actions').className, m.$$('tr.sc-rest').length, m.$$('tr[data-bond-line]').length, at(m)], ['actions sticky', 1, 3, 'qty_1']);
    m.keys('12', ''); m.keys('', 'Enter'); await scan(m, 'A1-2'); m.keys('3'); same('two lines, the third waiting', [line(m, 1), line(m, 2), m.$$('tr.sc-rest').length, at(m)], [[BLUE, 'A1-1', '12'], [MANGO, 'A1-2', '3'], 0, 'scan']);
    same('no script error', [p.errors, r.errors, m.errors], [[], [], []]);
  });

  await section('full', async () => {
    const p = await fresh(); const max = parseInt(p.$('form[data-bond-form]').getAttribute('data-max'), 10);
    const f = p.$('form[data-bond-form]'); for (let i = 1; i <= max; i++) { p.$('input[name="qty_' + i + '"]').value = '1'; f.dispatchEvent(new p.w.Event('input', { bubbles: true })); }
    await scan(p, 'A1-1'); same('no line left: said, nothing filled', [said(p), at(p), p.$$('tr[data-bond-line]').length], ['This form is full, so A1-1 was not added. Save it with Take out, then scan it again on a new one.', 'scan', max]);
    same('no script error', p.errors, []);
  });
  done();
})();
