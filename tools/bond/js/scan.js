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
const isList = (r) => /choices\/(products|places)/.test(r.path);
const rest = (p) => p.$$('tr.bond-rest').length; // the empty lines a phone does not show (app.css)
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
    await p.settle(); same('a label left in Units with the mouse: taken from there', [val(p, 'qty_1'), looks(p).slice(-1)], ['7', ['a3']]);
    p.keys(''); await p.until(() => isOpen(p), 6000, 'the list of A3'); same('its products when the note is left', at(p), 'search');
    same('no script error', p.errors, []);
  });

  await section('several', async () => {
    const p = await fresh();
    await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice');
    same('a place with two products: only those, with their units there', [list(p), at(p), line(p, 1)], [[COLA + ' | 7 there', ICE + ' | 20 there'], 'search', ['', '', '']]);
    same('... and the bar says what is asked', said(p), 'More than one product is on A3: choose the one you took.');
    p.keys('A1-2'); await wait(300);
    same('a label read meanwhile waits', [isOpen(p), list(p).length, line(p, 1)], [true, 2, ['', '', '']]);
    click(p, p.$$('.bp-list > li')[1]); await p.until(() => val(p, 'item_2') !== '', 6000, 'the one that waited');
    same('chosen: product and place; then the label that waited', [line(p, 1), line(p, 2), at(p)], [[ICE, 'A3', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    await scan(p, '#' + ice); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places');
    same('a product on two places: on its line, its places asked', [line(p, 3), list(p), at(p), said(p)], [[ICE, '', ''], ['A2', 'A3'], 'search', ICE + ' is on more than one place: choose the place you took it from.']);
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
    p = await fresh(start()); p.keys('5', ''); qty(p, 1).select(); p.keys('30', ''); await wait(120); p.keys('1234567890'); await p.settle(); same('30 typed over 5, then a code of figures nobody knows: never 5 again, asked', [val(p, 'qty_1'), / Type the units of line 1 again\.$/.test(said(p)), at(p)], ['', true, 'qty_1']);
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
      const p = await fresh(start(), phone); p.keys('12'); same('from Bond stock, 12, Enter: Take out has the cursor (BE23)', p.doc.activeElement === go(p), true); p.keys('A1-2'); await p.settle(); same('a label read there goes to the bar, Take out is not pressed' + (phone ? ', on a phone' : ''), [line(p, 1), line(p, 2), at(p), isOpen(p), posts(p)], [[BLUE, 'A1-1', '12'], [MANGO, 'A1-2', ''], 'qty_2', false, 0]);
      p.keys('3'); same('the units of a scanned line: back to the scan box', at(p), 'scan'); p.keys('Q9'); await p.settle(); go(p).focus(); p.keys('Q9'); await p.settle(); same('a wrong label on the button: said, nothing sent', [said(p), posts(p)], ['No place or product has the code Q9.', 0]);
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
    const x = await new Page().open('/ui/bond/moves/new'); face(x, 'item_1').focus(); x.keys('A1-2'); await x.settle(); same('a move: no bar takes it; selected, the next scan takes its place (BE28)', [isOpen(x), x.$('.bp-find input').value, picked(x)], [true, 'A1-2', 'A1-2']);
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

  // ---- the scan bar and the lists of the Bond pages as one (CW-1306 BE21-BE23 with SC1-SC12; decisions SC13) ------------------------------------------------------
  // These answers wait, the keys go on, then the answers come: `scans` as a scanner sends them, one right after the other
  const behind = async (p, which, scans, end) => { p.hold = which; for (const [i, one] of scans.entries()) { p.keys(one, end); if (i === 0) { await p.until(() => p.held.length > 0, 4000, 'held'); } } p.hold = null; p.letGo(); await p.settle(); await wait(300); await p.settle(); };
  const onLine = (p, name) => face(p, name).focus();
  await section('labels behind an answer', async () => {
    const all = [];
    for (const end of ['Enter', 'Tab']) {
      const by = end === 'Tab' ? ' (a scanner that sends Tab)' : ''; let p = await fresh(); all.push(p); onLine(p, 'item_1');
      await behind(p, isList, ['5056168833443', 'A1-2', 'A2'], end); same('a product by hand, two labels behind its answer: a line each, none lost' + by, [line(p, 1), line(p, 2), line(p, 3), at(p), isOpen(p)], [[BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], [ICE, 'A2', ''], 'qty_3', false]);
      p = await fresh(); all.push(p); onLine(p, 'item_1'); await behind(p, isList, ['5056168811113', 'A3', '4', 'A1-2'], end);
      same('product, its place, its units, the next label' + by, [line(p, 1), line(p, 2), at(p), looks(p)], [[ICE, 'A3', '4'], [MANGO, 'A1-2', ''], 'qty_2', ['A1-2']]);
      p = await fresh(); all.push(p); await scan(p, '5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); await behind(p, isList, ['A2', 'A1-1', 'A1-2'], end);
      same('into the places a scan opened: its place, then a line each' + by, [line(p, 1), line(p, 2), line(p, 3), at(p)], [[ICE, 'A2', ''], [BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], 'qty_3']);
      p = await fresh(); all.push(p); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); await behind(p, isList, ['5056168811113', 'A1-2'], end);
      same('into the products a scan opened' + by, [line(p, 1), line(p, 2), at(p)], [[ICE, 'A3', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    }
    let p = await fresh(); all.push(p); onLine(p, 'item_1'); await behind(p, isList, ['0000000000000', 'A1-2']);
    same('a barcode nobody knows, a label behind it: both looked up, the first is said', [line(p, 1), said(p), at(p), isOpen(p)], [[MANGO, 'A1-2', ''], 'No place or product has the code 0000000000000.', 'qty_1', false]);
    p = await fresh(); all.push(p); onLine(p, 'item_1'); await behind(p, isList, ['20mg', 'A1-2']);
    same('words that name several, a label behind them: the words stay, marked, the label has its line', [val(p, 'item_1'), /Not chosen yet/.test(face(p, 'item_1').textContent), line(p, 2), at(p), isOpen(p)], ['20mg', true, [MANGO, 'A1-2', ''], 'qty_2', false]);
    p = await fresh(); all.push(p); await scan(p, '5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); await behind(p, isList, ['A1-2', 'A2']);
    same('a wrong label, the right one behind it: the right one takes its place', [line(p, 1), at(p), isOpen(p)], [[ICE, 'A2', ''], 'qty_1', false]);
    p = await fresh(); all.push(p); onLine(p, 'item_1'); p.hold = isList; p.keys('5056168811113'); await p.until(() => p.held.length > 0); p.keys('A1-2'); p.keys('A1', ''); p.hold = null; p.letGo(); await p.until(() => /^A1/.test(box(p).value) || at(p) === 'scan', 4000, 'in the box'); p.keys('-1'); await p.settle();
    same('the answer comes in the middle of the third label: read whole', [line(p, 1), line(p, 2), line(p, 3), at(p)], [[ICE, '', ''], [MANGO, 'A1-2', ''], [BLUE, 'A1-1', ''], 'qty_3']);
    p = await fresh(); all.push(p); onLine(p, 'item_1'); p.drop = isList; await behind(p, isList, ['5056168833443', 'A1-2']); p.drop = null;
    same('the list does not load, a label behind it: both looked up by the bar', [line(p, 1), line(p, 2), at(p)], [[BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    p = await fresh(); all.push(p); onLine(p, 'item_1'); p.keys('5056168811113'); await p.until(() => isOpen(p) && list(p).length === 2 && val(p, 'item_1') !== '', 6000, 'the places open by themselves'); await behind(p, isList, ['A1-2', 'A1-1']);
    same('the places of a line just opened by themselves (BE23), two labels of other places: a line each', [line(p, 1), line(p, 2), line(p, 3), at(p), isOpen(p)], [[ICE, '', ''], [MANGO, 'A1-2', ''], [BLUE, 'A1-1', ''], 'qty_3', false]);
    p = await fresh(); all.push(p); onLine(p, 'item_1'); p.hold = isList; p.keys('5056168833443'); await p.until(() => p.held.length > 0); p.keys(''); p.keys('5', ''); p.hold = null; p.letGo(); await p.settle();
    same('two Enters and units behind the answer: the units are on the line', [line(p, 1), at(p)], [[BLUE, 'A1-1', '5'], 'qty_1']);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a list opened by hand while a label is looked up', async () => {
    for (const [name, n] of [['item_2', 1], ['item_1', 2]]) {
      const p = await fresh(); p.hold = isScan; p.keys('A1-1'); await p.until(() => p.held.length === 1); click(p, face(p, name)); await p.until(() => list(p).length > 0); p.keys('A1', ''); p.hold = null; p.letGo(); await p.until(() => val(p, 'item_' + n) !== '', 6000, 'its line'); await wait(80);
      same('the answer in the middle of the next label, read in the list of ' + name + ': the cursor stays, the label is not cut', [isOpen(p), at(p), p.$('.bp-find input').value, val(p, name), line(p, n)], [true, 'search', 'A1', '', [BLUE, 'A1-1', '']]);
      p.keys('-2'); await p.settle(); same('then it is read whole, no red words left', [p.$$('.is-loose').length, [line(p, 1)[1], line(p, 2)[1]].sort(), isOpen(p)], [0, ['A1-1', 'A1-2'], false]);
      same('no script error', p.errors, []);
    }
    const p = await fresh(); p.hold = isScan; p.keys('A3'); await p.until(() => p.held.length === 1); click(p, face(p, 'item_2')); await p.until(() => list(p).length > 0); p.keys('man', ''); p.hold = null; p.letGo(); await p.settle(); await wait(300);
    same('a place with several products: the list someone is in is not taken from them', [isOpen(p), p.$('.bp-find input').value, p.$('.bp-find input').placeholder === 'Products on A3'], [true, 'man', false]);
    click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(MANGO) >= 0)); await p.settle(); await wait(100); p.keys('4'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked');
    same('when it is shut and its units are typed (SC14) the products of A3 are asked', [line(p, 2), isOpen(p), p.$('.bp-find input').placeholder], [[MANGO, 'A1-2', '4'], true, 'Products on A3']);
    click(p, p.$$('.bp-list > li')[0]); await p.settle(); same('and go on their line', line(p, 1), [COLA, 'A3', '']);
    const q = await fresh(); await scan(q, 'A3'); await q.until(() => isOpen(q) && list(q).length === 2, 6000, 'the choice'); q.keys('ban', ''); q.$('input[name="note"]').focus(); await q.settle();
    same('the products of a place left for the note: nothing filled, the words are not put in the scan box', [isOpen(q), box(q).value, line(q, 1)], [false, '', ['', '', '']]);
    same('no script error', [p.errors, q.errors], [[], []]);
  });

  await section('Take out with words and a label', async () => {
    const n = await api('docs'); const over = async () => { const p = await fresh(start()); p.keys('5', ''); p.hold = isScan; box(p).focus(); p.keys('A1-2'); await p.until(() => p.held.length === 1); click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0); p.keys('ban', ''); return p; };
    let p = await over(); click(p, go(p)); await wait(60);
    same('words typed over a product and a label on its way, Take out: the list is back with the words, that alone is said, nothing is sent', [isOpen(p), p.$('.bp-find input').value, / was scanned just before/.test(said(p)), posts(p)], [true, 'ban', false, 0]);
    p.hold = null; p.letGo(); await p.settle(); same('the label has its line, the list stays', [line(p, 2), isOpen(p), at(p)], [[MANGO, 'A1-2', ''], true, 'search']);
    p.key(p.$('.bp-find input'), 'Escape'); qty(p, 2).focus(); p.keys('2', ''); await p.press(go(p)); await p.settle(); same('given up with Escape, Take out: what is seen is saved', [(await api('docs')) - n, await api('lines', { kind: 'take_out' })], [1, [BLUE + ' A1-1>- 5', MANGO + ' A1-2>- 2']]);
    const m = await api('docs'); p = await fresh(start()); p.keys('5', ''); p.hold = isScan; box(p).focus(); p.keys('A1-2'); await p.until(() => p.held.length === 1); click(p, face(p, 'item_2')); await p.until(() => list(p).length > 0); p.keys('ban', ''); click(p, go(p)); await wait(60);
    same('words nobody chose on an empty line and a label on its way: the bar\'s sentence, the words marked, no list', [isOpen(p), val(p, 'item_2'), p.$$('.is-loose').length, said(p), posts(p)], [false, 'ban', 1, 'A1-2 was scanned just before Take out, so nothing is saved yet. Check the lines, then press Take out again.', 0]);
    p.hold = null; p.letGo(); await p.settle(); same('the label has a line of its own', line(p, 3), [MANGO, 'A1-2', '']); p.keys('1', ''); await p.press(go(p)); await p.settle();
    same('Take out again: the server names line 2, nothing is booked', [p.status, p.$$('p.error').length, /^Line 2:/.test(p.$('p.error').textContent.trim()), said(p), (await api('docs')) - m], [422, 1, true, '', 0]);
    same('no script error', p.errors, []);
  });

  // ---- the joined release's fix round (SC14, BE28): no scanned place leaves the page without a word ----------------------------------------------------------------
  const GIVEN = 'No product was chosen on A3, so it is not on a line. Scan it again if you took some.';
  const WAIT = (codes) => codes + ' was scanned just before Take out, so nothing is saved yet. Check the lines, then press Take out again.';
  const several = async (phone) => { const p = await fresh('', phone); await scan(p, 'A1-1'); p.keys('5'); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); return p; };
  await section('the products of a place given up', async () => {
    for (const phone of [false, true]) {
      const n = await api('docs'); const by = phone ? ', on a phone' : ''; const p = await several(phone); click(p, go(p)); await p.settle();
      same('Take out pressed while they are asked: nothing is sent, the place is named' + by, [posts(p), (await api('docs')) - n, isOpen(p), said(p), line(p, 1)], [0, 0, false, GIVEN + ' ' + WAIT('A3'), [BLUE, 'A1-1', '5']]);
      click(p, go(p)); await p.settle(); same('it was said: pressed again, what is seen is saved' + by, [(await api('docs')) - n, await api('lines', { kind: 'take_out' }), p.errors], [1, [BLUE + ' A1-1>- 5'], []]);
    }
    let p = await several(); p.keys('A1-2'); await wait(50); click(p, go(p)); await p.settle();
    same('another label waits behind it: both are named, that one has its line', [posts(p), said(p), line(p, 2)], [0, GIVEN + ' ' + WAIT('A3, A1-2'), [MANGO, 'A1-2', '']]);
    qty(p, 2).focus(); p.keys('2'); same('its units typed: A3 is still named', said(p).startsWith(GIVEN), true); same('no script error', p.errors, []);
    const remark = (x) => x.$('input[name="note"]'); const n = await api('docs');
    p = await several(); click(p, remark(p)); await p.settle(); same('left for the note: said', [isOpen(p), said(p), p.$('.sc-said').getAttribute('data-state'), at(p)], [false, GIVEN, 'note', 'note']);
    click(p, go(p)); await p.settle(); same('... then Take out is not held', (await api('docs')) - n, 1);
    p = await several(); p.key(p.$('.bp-find input'), 'Escape'); await p.settle(); same('Escape: said, back in the box', [isOpen(p), said(p), at(p)], [false, GIVEN, 'scan']);
    await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked again'); same('scanned again: asked again, the sentence is gone', said(p) === GIVEN, false); click(p, p.$$('.bp-list > li')[0]); await p.settle(); same('and on its line', [line(p, 2), at(p)], [[COLA, 'A3', ''], 'qty_2']);
    const q = await several(); q.key(q.$('.bp-find input'), 'Escape'); await q.settle(); click(q, go(q)); await q.settle(); same('Escape, then Take out: not held', (await api('docs')) - n, 2);
    same('no script error', [p.errors, q.errors], [[], []]);
  });

  await section('behind the choice, another label waiting', async () => {
    const all = [];
    for (const end of ['Enter', 'Tab']) {
      const by = end === 'Tab' ? ' (a scanner that sends Tab)' : ''; let p = await fresh(); all.push(p); await scan(p, 'A3', end); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.keys('A1-1', end); await p.settle();
      await behind(p, isList, ['5056168811113', 'A1-2'], end); same('its barcode, then a label before the answer: three places, three lines' + by, [line(p, 1), line(p, 2), line(p, 3), at(p)], [[ICE, 'A3', ''], [BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], 'qty_3']);
      p = await fresh(); all.push(p); await scan(p, 'A3', end); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.keys('A1-1', end); await p.settle();
      await behind(p, isList, ['5056168811113', '7'], end); same('units there: not lost, asked for' + by, [line(p, 1), line(p, 2), said(p), at(p)], [[ICE, 'A3', ''], [BLUE, 'A1-1', ''], '7 was typed in the scan box. Type how many you took in Units of line 2.', 'qty_2']);
    }
    const p = await fresh(); all.push(p); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.keys('A1-1'); await p.settle(); p.hold = isScan; click(p, p.$$('.bp-list > li')[1]); same('chosen with a tap: the cursor is in the scan box at once', at(p), 'scan'); p.keys('A1-2'); p.hold = null; p.letGo(); await p.settle();
    same('and the label read right then has its line', [line(p, 1), line(p, 2), line(p, 3), at(p)], [[ICE, 'A3', ''], [BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], 'qty_3']);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a label behind an Enter, then a press', async () => {
    const all = []; const start = async (name, first, then, end) => { const p = await fresh(); all.push(p); await scan(p, 'A1-1'); p.keys('5'); click(p, face(p, name)); await p.until(() => list(p).length > 0); p.hold = isList; p.keys(first); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys(then, end); return p; };
    const free = async (p) => { p.hold = null; p.letGo(); await p.settle(); await wait(200); await p.settle(); };
    for (const first of ['5056168811113', 'mg']) {
      for (const what of ['note', 'qty_1']) { const p = await start('item_2', first, 'A1-2'); click(p, p.$('input[name="' + what + '"]')); await free(p); same(first + ', a label, a press in ' + what + ' before the answer: the words stay, marked, the label has its line', [val(p, 'item_2'), p.$$('.is-loose').length, line(p, 3), at(p)], [first, 1, [MANGO, 'A1-2', ''], what]); }
      const n = await api('docs'); const p = await start('item_2', first, 'A1-2'); click(p, go(p)); await wait(30); same(first + ', a label, Take out: the label is named, nothing is sent', [said(p), posts(p)], [WAIT('A1-2'), 0]); await free(p); same('... and it has its line', [val(p, 'item_2'), line(p, 3), (await api('docs')) - n], [first, [MANGO, 'A1-2', ''], 0]);
    }
    let p = await start('item_1', 'mg', 'A1-2'); click(p, go(p)); await wait(30); same('words over a choice, a label, Take out: the list is back with the words, that alone is said', [isOpen(p), p.$('.bp-find input').value, / was scanned just before/.test(said(p)), posts(p)], [true, 'mg', false, 0]); await free(p); same('... and the label has its line', line(p, 2), [MANGO, 'A1-2', '']);
    p = await start('item_2', 'mg', 'A1-2', ''); click(p, p.$('input[name="note"]')); await free(p); same('a label without its Enter yet: in the scan box', [box(p).value, line(p, 3)], ['A1-2', ['', '', '']]); click(p, go(p)); await p.settle(); same('... where Take out finds it', [posts(p), line(p, 3)], [0, [MANGO, 'A1-2', '']]);
    p = await fresh(); all.push(p); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.hold = isList; p.keys('5056168811113'); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys('A1-2'); click(p, p.$('input[name="note"]')); await free(p);
    same('the products of a place asked, its barcode, a label, a press in the note before the answer: the place is named, the label has its line', [said(p), line(p, 1), isOpen(p)], [GIVEN, [MANGO, 'A1-2', ''], false]);
    p = await start('item_2', 'mg', 'A1-2'); p.key(p.$('.bp-find input'), 'Escape'); await free(p); same('Escape gives all of it up, as before', [line(p, 2), line(p, 3), looks(p)], [['', '', ''], ['', '', ''], ['A1-1']]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('units typed after a choice by hand', async () => { // the bar has a question of its own meanwhile
    const p = await fresh(); p.hold = isScan; p.keys('5056168811113'); await p.until(() => p.held.length === 1); click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0); p.hold = null; p.letGo(); await p.settle();
    click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(BLUE) >= 0)); await wait(150); same('chosen: the cursor is in its units, the question waits', [isOpen(p), at(p)], [false, 'qty_1']);
    p.keys('50', ''); await wait(50); same('50 is on its line', [line(p, 1), isOpen(p)], [[BLUE, 'A1-1', '50'], false]); p.keys(''); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('Enter: then the places of the scanned one are asked', [list(p), line(p, 2)], [['A2', 'A3'], [ICE, '', '']]);
    p.keys('A2'); await p.settle(); same('and answered', [line(p, 2), at(p)], [[ICE, 'A2', ''], 'qty_2']);
    const q = await fresh(); q.hold = isScan; q.keys('A3'); await q.until(() => q.held.length === 1); click(q, face(q, 'item_1')); await q.until(() => list(q).length > 0); q.hold = null; q.letGo(); await q.settle(); click(q, q.$$('.bp-list > li').find((li) => li.textContent.indexOf(BLUE) >= 0)); await wait(100);
    click(q, go(q)); await q.settle(); same('Take out while it waits: nothing is sent, said, and asked', [posts(q), said(q), isOpen(q)], [0, WAIT('A3'), true]); click(q, q.$$('.bp-list > li')[0]); await q.settle(); same('then on its line', line(q, 2), [COLA, 'A3', '']);
    same('no script error', [p.errors, q.errors], [[], []]);
  });

  // ---- the outside review (BE29, SC15): what was scanned is what is saved ------------------------------------------------------------------------------------------
  const KIWI = 'Kiwi Passion 10mg'; const PLUM = 'Plum 10mg'; const REFILL = 'Refill 12345678 10mg'; let kiwi; let plum;
  const NOT_THERE = 'This product is not on that place.'; const text = (p) => p.$('.bp-says').textContent.trim(); const find = (p) => p.$('.bp-find input');
  await section('data of the outside review', async () => { // C1-1 .. C2-10: Kiwi on C1-10 and C2-10, Plum on C1-1 and C2-2, Refill (its name has eight figures) on C2-3
    await api('bay', { bay: 'C', levels: 2, lines: 10 }); kiwi = await api('item', { name: KIWI, here: 90, barcode: '5012345678900' }); plum = await api('item', { name: PLUM, here: 90 }); const refill = await api('item', { name: REFILL, here: 90 });
    for (const [sku, place] of [[kiwi, 'C1-10'], [kiwi, 'C2-10'], [plum, 'C1-1'], [plum, 'C2-2'], [refill, 'C2-3']]) { await api('putin', { sku, place, qty: 30 }); }
    check('data made', kiwi > 0 && plum > 0 && refill > 0);
  });
  await section('a whole code takes only its own row', async () => {
    const all = []; const places = async () => { const p = await fresh(); all.push(p); await scan(p, '5012345678900'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); return p; };
    for (const code of ['C1-1', 'c1-1', 'C1 - 1', 'C1', 'c 1', 'C2-1']) {
      const p = await places(); p.keys(code); await p.settle(); same(code + ', Kiwi is on C1-10 and C2-10: not taken, said, selected', [line(p, 1), isOpen(p), text(p), picked(p)], [[KIWI, '', ''], true, NOT_THERE, code]);
      p.keys(''); await wait(50); p.keys(''); await wait(50); same('... nor by the Enters after it', [line(p, 1), isOpen(p)], [[KIWI, '', ''], true]);
    }
    let p = await places(); p.keys('C1-1'); await p.settle(); click(p, p.$('.bp-list > li')); same('a click still chooses the row there is', [line(p, 1), at(p)], [[KIWI, 'C1-10', ''], 'qty_1']);
    p = await places(); p.keys('C1-1'); await p.settle(); p.key(find(p), 'ArrowDown'); p.keys(''); same('the arrows too', line(p, 1), [KIWI, 'C1-10', '']);
    p = await places(); p.keys('C1-10'); await p.settle(); same('its own label', [line(p, 1), at(p)], [[KIWI, 'C1-10', ''], 'qty_1']);
    p = await fresh(); all.push(p); face(p, 'item_1').focus(); p.keys('5012345678900'); await p.until(() => isOpen(p) && list(p).length === 2 && val(p, 'item_1') !== '', 6000, 'its places'); p.keys('C1-1'); await p.settle();
    same('places opened by hand (SC11): the label goes to the bar, a line of its own', [line(p, 1), line(p, 2), at(p)], [[KIWI, '', ''], [PLUM, 'C1-1', ''], 'qty_2']);
    p = await new Page().open('/ui/bond/moves/new'); all.push(p); face(p, 'item_1').focus(); p.keys('5012345678900'); await p.until(() => isOpen(p) && list(p).length === 2 && val(p, 'item_1') !== '', 6000, 'its places'); p.keys('C1-1'); await p.settle();
    same('a move\'s From', [val(p, 'from_1'), isOpen(p), text(p), picked(p)], ['', true, NOT_THERE, 'C1-1']);
    p = await new Page().open('/ui/bond/moves/new'); all.push(p); face(p, 'item_1').focus(); p.keys('#' + plum); await p.until(() => isOpen(p) && list(p).length === 2 && val(p, 'item_1') !== '', 6000, 'its places'); p.keys('C1-1'); await p.until(() => val(p, 'from_1') === 'C1-1' && isOpen(p), 6000, 'its To');
    p.keys('C1-1'); await p.settle(); same('a move\'s To, the label of its From: C1-10, the only one left, is not taken', [val(p, 'to_1'), isOpen(p), text(p), picked(p)], ['', true, 'That is the place it comes from: choose another one.', 'C1-1']);
    p.keys('C1-2'); await p.settle(); same('another label then', [val(p, 'to_1'), at(p)], ['C1-2', 'qty_1']);
    for (const path of ['take-outs', 'put-ins', 'moves']) {
      p = await new Page().open('/ui/bond/' + path + '/new'); all.push(p); face(p, 'item_1').focus(); p.keys('12345678'); await p.settle(); same(path + ': a barcode nobody has, a name with its figures in it: not taken', [val(p, 'item_1'), isOpen(p), list(p).length, text(p), picked(p)], ['', true, 1, 'No product in this list has that barcode.', '12345678']);
    }
    click(p, p.$('.bp-list > li')); same('a click chooses it', val(p, 'item_1').slice(10), REFILL); p = await new Page().open('/ui/bond/put-ins/new'); all.push(p); face(p, 'item_1').focus(); p.keys('kiwi'); await p.settle(); same('words with one row are taken with Enter, as before', val(p, 'item_1').slice(10), KIWI);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('no list opens over what is being typed', async () => {
    const all = []; const held = async (q) => { const p = await fresh(q); all.push(p); p.hold = isScan; box(p).focus(); p.keys('A3'); await p.until(() => p.held.length === 1, 4000, 'held'); return p; };
    const free = async (p) => { p.hold = null; p.letGo(); await p.settle(); await wait(150); };
    let p = await held(); click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0); click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(BLUE) >= 0)); p.keys('1', ''); await free(p);
    same('the products of A3 come after the 1 of 125: they wait', [isOpen(p), at(p), line(p, 1)], [false, 'qty_1', [BLUE, 'A1-1', '1']]); p.keys('25', ''); same('125 is on its line', val(p, 'qty_1'), '125');
    click(p, go(p)); await p.settle(); same('Take out meanwhile: nothing is sent, said, and asked', [posts(p), said(p), isOpen(p), list(p).length], [0, WAIT('A3'), true, 2]); click(p, p.$$('.bp-list > li')[0]); await p.settle(); same('then on its line', [line(p, 1), line(p, 2)], [[BLUE, 'A1-1', '125'], [COLA, 'A3', '']]);
    p = await held(start()); qty(p, 1).focus(); await free(p); same('the cursor in Units, nothing typed yet: they wait too', [isOpen(p), at(p)], [false, 'qty_1']); p.keys('7'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('Enter: asked', val(p, 'qty_1'), '7');
    p = await held(start()); p.$('input[name="note"]').focus(); p.keys('for Le', ''); await free(p); same('in the note, words half typed', [isOpen(p), at(p), val(p, 'note')], [false, 'note', 'for Le']); p.keys('eds', ''); await wait(100); p.keys(''); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('left: asked, the note whole', val(p, 'note'), 'for Leeds');
    p = await held(start()); p.$('input[name="note"]').focus(); await free(p); same('in the note, nothing typed yet: they wait too, and the bar says so', [isOpen(p), at(p), said(p)], [false, 'note', 'More than one product is on A3: choose the one you took.']); p.keys('for Leeds', ''); same('its words are the note', [isOpen(p), val(p, 'note')], [false, 'for Leeds']); p.keys(''); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('left: asked', val(p, 'note'), 'for Leeds');
    p = await held(start()); p.$('input[name="note"]').focus(); await free(p); p.keys('A1-2'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('a label read in the empty note meanwhile: the question first', [val(p, 'note'), line(p, 2)], ['', ['', '', '']]); click(p, p.$$('.bp-list > li')[0]); await p.settle(); same('... then the label', [line(p, 2), line(p, 3)], [[COLA, 'A3', ''], [MANGO, 'A1-2', '']]);
    p = await fresh(start()); all.push(p); p.hold = isScan; box(p).focus(); p.keys('5056168811113'); await p.until(() => p.held.length === 1, 4000, 'held'); qty(p, 1).focus(); p.keys('1', ''); await free(p); same('a product on several places: its line is there, its places wait', [isOpen(p), at(p), line(p, 2)], [false, 'qty_1', [ICE, '', '']]);
    p.keys('2'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); p.keys('A2'); await p.settle(); same('Enter: they are asked, and answered', [line(p, 1), line(p, 2)], [[BLUE, 'A1-1', '12'], [ICE, 'A2', '']]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('the line of a question changed meanwhile', async () => {
    const all = []; const GONE = ICE + ' is on no line now. Scan it again if you took some.';
    // Ice is scanned while someone chooses Blue on line 1: it goes on line 2, its places wait
    const waits = async () => { const p = await fresh(); all.push(p); p.hold = isScan; p.keys('5056168811113'); await p.until(() => p.held.length === 1, 4000, 'held'); click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0); p.hold = null; p.letGo(); await p.settle();
      click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(BLUE) >= 0)); await wait(50); p.keys('5', ''); same('Ice is on line 2, its places wait', [line(p, 1), line(p, 2), isOpen(p)], [[BLUE, 'A1-1', '5'], [ICE, '', ''], false]); return p; };
    const by = async (p, name, words) => { click(p, face(p, name)); await p.until(() => list(p).length > 0 && !p.$('.bp-list').hasAttribute('aria-busy'), 6000, 'the list'); click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(words) >= 0)); await wait(50); };
    let p = await waits(); await by(p, 'item_2', MANGO); p.keys('15'); await p.settle(); await wait(150);
    same('another product and 15 units on that line: nothing is asked, they stay, Ice is named', [isOpen(p), line(p, 2), said(p)], [false, [MANGO, 'A1-2', '15'], GONE]); await scan(p, 'A2'); same('and the next label is read', line(p, 3), [ICE, 'A2', '']);
    p = await waits(); const x = p.$('input[name="item_2"]').nextElementSibling.querySelector('.bp-clear'); click(p, x); await p.settle(); await wait(150); same('that line emptied: the same', [isOpen(p), line(p, 2), said(p)], [false, ['', '', ''], GONE]);
    p = await waits(); await by(p, 'place_2', 'A2'); p.keys('6'); await p.settle(); await wait(150); same('its place chosen by hand: nothing more is asked, nothing to say', [isOpen(p), line(p, 2), said(p)], [false, [ICE, 'A2', '6'], '']);
    p = await waits(); await by(p, 'item_2', MANGO); p.keys('15', ''); await by(p, 'item_3', ICE); p.key(find(p), 'Escape'); await p.settle(); await wait(150); same('Ice on another line by hand: nothing asked for line 2, nothing said', [isOpen(p), line(p, 2), line(p, 3), said(p)], [false, [MANGO, 'A1-2', '15'], [ICE, '', ''], '']);
    p = await waits(); click(p, go(p)); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('nothing changed: asked as before', [line(p, 2), posts(p)], [[ICE, '', ''], 0]); p.keys('A2'); await p.settle(); same('and answered', line(p, 2), [ICE, 'A2', '']);
    // the place chosen is on a line already, units typed on the line that asked: that line is empty again, units and all
    p = await fresh(start()); all.push(p); await scan(p, 'A2'); p.keys('3'); p.hold = isScan; box(p).focus(); p.keys('5056168811113'); await p.until(() => p.held.length === 1, 4000, 'held'); qty(p, 1).focus(); p.keys('5', ''); p.hold = null; p.letGo(); await p.settle(); qty(p, 3).focus(); p.keys('9', '');
    p.keys(''); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'its places'); p.keys('A2'); await p.settle(); same('on line 2 already: said, line 3 is empty, no figure left on it', [line(p, 2), line(p, 3), said(p)], [[ICE, 'A2', '3'], ['', '', ''], 'A2 is on line 2 already. Type all you took from it there.']);
    // the line just scanned emptied while the next label is looked up: the cursor does not go to it
    p = await fresh(); all.push(p); let n = 0; p.hold = (r) => isScan(r) && ++n > 1; p.keys('A1-1'); p.keys('Q9'); await p.until(() => p.held.length === 1 && line(p, 1)[0] === BLUE, 6000, 'line 1'); click(p, p.$('input[name="item_1"]').nextElementSibling.querySelector('.bp-clear')); box(p).focus(); p.hold = null; p.letGo(); await p.settle(); same('the line scanned before it emptied by hand: the cursor stays', [line(p, 1), at(p)], [['', '', ''], 'scan']);
    same('no script error', all.map((y) => y.errors).filter((y) => y.length > 0), []);
  });

  await section('eight figures are no CW number', async () => {
    const p = await fresh(); const code = String(mango).padStart(8, '0'); await scan(p, code); same(code + ', a barcode nobody has: CW-' + String(mango).padStart(6, '0') + ' is not put on the line', [line(p, 1), said(p), at(p)], [['', '', ''], 'No place or product has the code ' + code + '.', 'scan']);
    face(p, 'item_1').focus(); p.keys(code); await p.settle(); same('nor in a list', [line(p, 1), list(p).length], [['', '', ''], 0]); p.key(find(p), 'Escape'); box(p).focus();
    await scan(p, String(mango).padStart(6, '0')); same('the six figures of a CW label: that item', line(p, 1), [MANGO, 'A1-2', '']);
    const q = new Page(); q.before = (w) => { const b = w.document.querySelectorAll('input[name^="item_"]'); b[0].value = 'CW-' + mango; b[1].value = 'CW-' + String(mango).padStart(6, '0') + '-34'; b[2].value = 'CW-' + String(mango).padStart(6, '0') + ' ' + MANGO; }; await q.open('/ui/bond/put-ins/new');
    same('what the server reads as no item is shown as not chosen', [1, 2, 3].map((i) => /Not chosen yet/.test(face(q, 'item_' + i).textContent)), [true, true, false]);
    same('no script error', [p.errors, q.errors], [[], []]);
  });

  await section('a list that never comes', async () => {
    const all = []; const over = (p, was) => p.until(() => /did not load/.test(text(p)) || p.gave, 7500, was); const LATE = 'The list did not load. Check the connection and type again, or reload the page.';
    let p = await fresh(); all.push(p); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.keys('A1-1'); await p.settle(); p.hold = isList; p.keys('5056168811113'); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys('A1-2'); p.hold = null; const t = Date.now();
    await p.until(() => list(p).length === 2 && find(p).value === '', 7500, 'over'); const ms = Date.now() - t; same('the products of A3 asked, its barcode never answered, two labels wait: after 5 seconds the products are asked again, nothing is filled', [isOpen(p), line(p, 1), ms >= 4700 && ms < 6200], [true, ['', '', ''], true]);
    p.letGo(); await wait(400); same('the late answer fills nothing', [isOpen(p), line(p, 1)], [true, ['', '', '']]); click(p, p.$$('.bp-list > li')[0]); await p.settle(); same('chosen: every label has its line', [line(p, 1), line(p, 2), line(p, 3)], [[COLA, 'A3', ''], [BLUE, 'A1-1', ''], [MANGO, 'A1-2', '']]);
    p = await fresh(); all.push(p); await scan(p, 'A3'); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); p.keys('A1-1'); await p.settle(); p.hold = isList; p.keys('5056168811113'); await p.until(() => p.held.length > 0, 4000, 'held'); await over(p, 'given up'); same('the words of a list that did not load, the code selected', [isOpen(p), text(p), picked(p), line(p, 1)], [true, LATE, '5056168811113', ['', '', '']]);
    p.hold = null; p.keys('5056168811113'); await p.settle(); same('scanned again: asked again; and the label that waited', [line(p, 1), line(p, 2)], [[ICE, 'A3', ''], [BLUE, 'A1-1', '']]); p.letGo(); await wait(300); same('the late answer changes nothing', [line(p, 1), line(p, 2), line(p, 3)], [[ICE, 'A3', ''], [BLUE, 'A1-1', ''], ['', '', '']]);
    p = await fresh(); all.push(p); face(p, 'item_1').focus(); p.hold = isList; p.keys('5056168833443'); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys('A1-2'); await p.until(() => line(p, 2)[0] !== '', 7500, 'both'); await p.settle(); same('a list opened by hand, a label behind it: the bar looks both up', [line(p, 1), line(p, 2), at(p)], [[BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], 'qty_2']);
    p = await fresh(); all.push(p); p.hold = isList; click(p, face(p, 'item_1')); await over(p, 'nothing typed'); same('nothing typed: said', text(p), LATE); p.key(find(p), 'Escape'); p.hold = null; click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0, 4000, 'opened again'); check('opened again: asked again', true);
    p = await new Page().open('/ui/bond/put-ins/new'); all.push(p); face(p, 'item_1').focus(); p.hold = isList; p.keys('5056168833443'); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys('5056168', ''); p.hold = null; await over(p, 'given up'); p.keys('811113'); await p.settle(); same('a put-in: the end of it in the middle of the next barcode: that one is read whole', val(p, 'item_1').slice(10), ICE);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a scan behind a list that named nothing', async () => { // no bar on these forms: it is named, never dropped without a word
    const all = []; const behind = async (path, first) => { const p = await new Page().open('/ui/bond/' + path + '/new'); all.push(p); face(p, 'item_1').focus(); p.hold = isList; p.keys(first); await p.until(() => p.held.length > 0, 4000, 'held'); p.keys('A1-2'); return p; };
    let p = await behind('put-ins', '5056168833443'); p.drop = isList; p.hold = null; p.letGo(); await p.until(() => /did not load/.test(text(p)), 4000, 'failed');
    same('the list did not load', [text(p), picked(p), val(p, 'item_1')], ['The list did not load. Check the connection and type again, or reload the page. Then scan this again: A1-2.', '5056168833443', '']);
    p.drop = null; p.keys('5056168833443'); await p.settle(); same('scanned again: chosen, that sentence gone', [val(p, 'item_1').slice(10), /A1-2/.test(text(p))], [BLUE, false]);
    p = await behind('moves', '9999999999994'); p.keys('A1-3'); p.hold = null; p.letGo(); await p.settle(); same('a barcode nobody has', [/Then scan this again: A1-2, A1-3\.$/.test(text(p)), picked(p), val(p, 'item_1')], [true, '9999999999994', '']);
    p = await behind('put-ins', '9999999999994'); p.keys('5056168', ''); p.hold = null; p.letGo(); await p.settle(); p.keys('811113'); await p.settle(); same('the end of it in the middle of the next barcode: that one is read whole, no six figures of it', val(p, 'item_1').slice(10), ICE);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a barcode in the note', async () => {
    const all = []; const remark = (p) => p.$('input[name="note"]'); const inNote = async (words) => { const p = await fresh(start()); all.push(p); p.keys('3', ''); remark(p).focus(); if (words) { p.keys(words, ''); await wait(200); } return p; };
    let p = await inNote(''); p.keys('012345678905'); await p.settle(); same('a barcode read in the note: on its line, the note empty', [val(p, 'note'), line(p, 1), line(p, 2), at(p)], ['', [BLUE, 'A1-1', '3'], [MANGO, 'A1-2', ''], 'qty_2']);
    p = await inNote('for Leeds'); p.keys('012345678905', 'Tab'); await p.settle(); same('after words of a person: the words stay', [val(p, 'note'), line(p, 2)], ['for Leeds', [MANGO, 'A1-2', '']]);
    p = await inNote('for Leeds'); p.put(remark(p), '012345678905', 'insertText'); p.keys(''); await p.settle(); same('in one go, from a keyboard app', [val(p, 'note'), line(p, 2)], ['for Leeds', [MANGO, 'A1-2', '']]);
    p = await inNote(''); p.keys('9999999999994'); await p.settle(); same('one nobody has: said', [val(p, 'note'), said(p)], ['', 'No place or product has the code 9999999999994.']);
    p = await inNote('order '); p.key(remark(p), 'v'); p.put(remark(p), '012345678905', 'insertFromPaste'); p.keys(''); await p.settle(); same('pasted: a note', [val(p, 'note'), looks(p), at(p)], ['order 012345678905', [], 'scan']);
    p = await inNote('order '); for (const c of '012345678905') { p.keys(c, ''); await wait(100); } p.keys(''); await p.settle(); same('typed by hand: a note', [val(p, 'note'), looks(p), at(p)], ['order 012345678905', [], 'scan']);
    p = await inNote(''); let at0 = Date.now(); for (let i = 0; i < 9; i++) { const e = new p.w.KeyboardEvent('keydown', { key: '1', repeat: i > 0, bubbles: true, cancelable: true }); Object.defineProperty(e, 'timeStamp', { value: at0 += 30 }); remark(p).dispatchEvent(e); p.put(remark(p), '1', 'insertText'); } p.keys(''); await p.settle(); same('a key held down: a note', [val(p, 'note'), looks(p)], ['111111111', []]);
    p = await inNote(''); p.keys('1234567'); await p.settle(); same('seven figures are no barcode', [val(p, 'note'), looks(p)], ['1234567', []]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('units typed anew while a scan is looked up', async () => {
    const all = []; const asked = async (typed) => { const p = await fresh(start()); all.push(p); p.hold = isScan; p.keys(typed); await p.until(() => p.held.length === 1, 4000, 'held'); return p; };
    const free = async (p) => { p.hold = null; p.letGo(); await p.settle(); }; const RETYPE = ' Type the units of line 1 again.'; const no = (code) => 'No place or product has the code ' + code + '.';
    let p = await asked('50X9'); click(p, p.$('input[name="item_1"]').nextElementSibling.querySelector('.bp-clear')); click(p, face(p, 'item_1')); await p.until(() => list(p).length > 0); click(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(MANGO) >= 0)); p.keys('50', ''); await free(p);
    same('the line emptied, another product, 50 again: X9 is refused, the new 50 stays', [line(p, 1), said(p), at(p)], [[MANGO, 'A1-2', '50'], no('X9'), 'qty_1']);
    p = await asked('50X9'); qty(p, 1).focus(); qty(p, 1).select(); p.keys('50', ''); await free(p); same('50 typed over it again: it stays', [val(p, 'qty_1'), said(p)], ['50', no('X9')]);
    p = await asked('50X9'); await free(p); same('not touched: asked again, as before', [val(p, 'qty_1'), said(p)], ['', no('X9') + RETYPE]);
    p = await asked('2k'); qty(p, 1).focus(); qty(p, 1).setSelectionRange(1, 1); p.keys('A1-2'); await free(p); same('another label read in the same units is no typing: 2 is asked again, the label has its line', [val(p, 'qty_1'), said(p), line(p, 2)], ['', no('k') + RETYPE, [MANGO, 'A1-2', '']]);
    p = await fresh(start()); all.push(p); p.keys('30', ''); await wait(120); p.hold = isScan; p.keys('012345678905'); await p.until(() => p.held.length === 1, 4000, 'held'); qty(p, 1).focus(); p.keys('30', ''); await free(p); same('a barcode after 30, 30 typed again before its answer: not asked a second time', [line(p, 1), line(p, 2), said(p)], [[BLUE, 'A1-1', '30'], [MANGO, 'A1-2', ''], MANGO + ', line 2. Type how many you took.']);
    p = await asked('50X9'); click(p, p.$('input[name="item_1"]').nextElementSibling.querySelector('.bp-clear')); await free(p); same('the line emptied: nothing of it is asked', [line(p, 1), said(p)], [['', '', ''], no('X9')]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a barcode over the units', async () => {
    const all = []; const fifty = async () => { const p = await fresh(start()); all.push(p); p.keys('50', ''); await wait(120); qty(p, 1).select(); return p; }; const no = (code) => 'No place or product has the code ' + code + '.';
    let p = await fifty(); p.keys('9999999999994'); await p.settle(); same('one nobody has, over the selected 50: 50 stays', [val(p, 'qty_1'), said(p)], ['50', no('9999999999994')]);
    p = await fifty(); p.keys('9999934567890'); await p.settle(); same('one with no check digit: all of it is looked up, 50 stays', [val(p, 'qty_1'), looks(p), said(p)], ['50', ['9999934567890'], no('9999934567890')]);
    p = await fifty(); p.put(qty(p, 1), '9999999999994', 'insertText'); p.keys(''); await p.settle(); same('in one go, from a keyboard app', [val(p, 'qty_1'), said(p)], ['50', no('9999999999994')]);
    p = await fifty(); p.drop = isScan; p.keys('9999999999994'); await p.settle(); same('no answer: 50 stays', [val(p, 'qty_1'), said(p)], ['50', 'No answer for 9999999999994. Check the connection, then scan it again.']);
    p = await fifty(); p.keys('30', ''); await wait(120); p.keys('012345678905'); await p.settle(); same('30 typed over 50 by hand, then a barcode: neither is known, asked', [val(p, 'qty_1'), line(p, 2), said(p)], ['', [MANGO, 'A1-2', ''], 'Type the units of line 1 again.']);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a wrong scan on the other forms', async () => {
    const none = '4006381333931'; const seen = (p) => [isOpen(p), p.$('.bp-find input').value, picked(p)];
    const p = await new Page().open('/ui/bond/put-ins/new'); face(p, 'item_1').focus(); p.keys(none); await p.settle(); same('a put-in: a barcode nobody knows is selected', seen(p), [true, none, none]);
    p.keys('5056168833443'); await p.settle(); same('the next one takes its place', val(p, 'item_1').slice(10), BLUE); p.keys('Z9'); await p.settle(); same('its place: the same', seen(p), [true, 'Z9', 'Z9']); p.keys('A1-3'); await p.settle(); same('...', [val(p, 'place_1'), at(p)], ['A1-3', 'qty_1']);
    const h = await new Page().open('/ui/bond/put-ins/new'); face(h, 'item_1').focus(); h.hold = isList; h.keys(none); await h.until(() => h.held.length > 0, 4000, 'held'); h.keys('50561', ''); h.hold = null; h.letGo(); await wait(300); h.keys('68833443'); await h.settle(); same('the answer in the middle of the next barcode: read whole', val(h, 'item_1').slice(10), BLUE);
    const m = await new Page().open('/ui/bond/moves/new'); face(m, 'item_1').focus(); m.keys(none); await m.settle(); m.keys('5056168811113'); await m.settle(); same('a move: the same', val(m, 'item_1').slice(10), ICE); m.keys('B9'); await m.settle(); m.keys('A2'); await m.settle(); same('its From', val(m, 'from_1'), 'A2');
    const id = await api('count', { place: 'A1-3' }); const c = await new Page().open('/ui/bond/counts/' + id); face(c, 'item_1').focus(); c.keys(none); await c.settle(); c.keys('5056168811113'); await c.settle(); same('an item found on a count sheet', [val(c, 'item_1').slice(10), at(c)], [ICE, 'counted_1']); await api('abandon', { doc: id });
    const w = await new Page().open('/ui/bond/put-ins/new'); face(w, 'item_1').focus(); w.keys('mg'); await w.settle(); w.keys(' banana', ''); await wait(600); same('words that name several go on, as before', [w.$('.bp-find input').value, list(w).length], ['mg banana', 1]);
    same('no script error', [p.errors, h.errors, m.errors, c.errors, w.errors], [[], [], [], [], []]);
  });

  // ---- the tester's last round (BE29, SC15) ----------------------------------------------------------------------------------------------------------------------
  const slowly = async (p, el) => { p.told(p.doc.activeElement); if (el.dispatchEvent(new p.w.MouseEvent('mousedown', { bubbles: true, cancelable: true }))) { const f = el.closest('button, input'); if (f) { f.focus(); } else { p.doc.activeElement.blur(); } } await wait(80); el.dispatchEvent(new p.w.MouseEvent('mouseup', { bubbles: true, cancelable: true })); el.click(); await wait(60); }; // a real mouse: down, 80 thousandths of a second, up and click
  const pickBy = async (p, name, words) => { await slowly(p, face(p, name)); await p.until(() => isOpen(p) && list(p).length > 0 && !p.$('.bp-list').hasAttribute('aria-busy'), 6000, 'the list'); await slowly(p, p.$$('.bp-list > li').find((li) => li.textContent.indexOf(words) >= 0)); };
  const behindUnits = (p, name) => { const s = p.$('input[name="' + name + '"]').parentNode.querySelector('[data-bond-behind]'); return s ? s.textContent : null; };
  const PAPAYA = 'Papaya 20mg'; const GUAVA = 'Guava 20mg'; const NO_PRODUCT = (code) => code + ' is a place\'s label, not a product. Scan the product, or pick it from the list.';

  await section('a place label where a product is asked', async () => { // "A2" is in "Papaya 20mg" with its space taken out
    const all = []; const papaya = await api('item', { name: PAPAYA, here: 90, barcode: '5034567890121' }); await api('item', { name: GUAVA, here: 5, allow: false }); await api('putin', { sku: papaya, place: 'C2-9', qty: 30 });
    const on = async (path) => { const p = await new Page().open('/ui/bond/' + path); all.push(p); return p; };
    for (const path of ['put-ins', 'moves']) {
      const p = await on(path + '/new'); face(p, 'item_1').focus(); p.keys('A2'); await p.settle(); same(path + ': A2, Papaya the only row: not taken, said, selected', [val(p, 'item_1'), isOpen(p), list(p).length, text(p), picked(p)], ['', true, 1, NO_PRODUCT('A2'), 'A2']);
      p.keys(''); await wait(50); p.keys(''); await wait(50); same('... nor by the Enters after it', [val(p, 'item_1'), isOpen(p)], ['', true]);
      p.keys('a2'); await p.settle(); same('small letters', [val(p, 'item_1'), text(p)], ['', NO_PRODUCT('A2')]); p.keys('A1-1'); await p.settle(); same('a line\'s label, no row at all', [val(p, 'item_1'), text(p), picked(p)], ['', NO_PRODUCT('A1-1'), 'A1-1']);
      p.keys('E2'); await p.settle(); p.keys(''); await wait(50); same('one that several names hold: none is marked, two Enters take none', [val(p, 'item_1'), list(p).length > 1, text(p)], ['', true, NO_PRODUCT('E2')]);
      p.keys('5034567890121'); await p.settle(); same('the product\'s barcode takes its place', val(p, 'item_1').slice(10), PAPAYA);
    }
    let p = await on('put-ins/new'); face(p, 'item_1').focus(); p.keys('A2'); await p.settle(); click(p, p.$('.bp-list > li')); same('a click still chooses the row there is', val(p, 'item_1').slice(10), PAPAYA);
    p = await on('put-ins/new'); face(p, 'item_1').focus(); p.keys('A2'); await p.settle(); p.key(find(p), 'ArrowDown'); p.keys(''); same('the arrows too', val(p, 'item_1').slice(10), PAPAYA);
    const id = await api('count', { place: 'A1-3' }); p = await on('counts/' + id); face(p, 'item_1').focus(); p.keys('A2'); await p.settle(); same('an item found on a count sheet', [val(p, 'item_1'), at(p), text(p)], ['', 'search', NO_PRODUCT('A2')]); await api('abandon', { doc: id });
    p = await on('items'); const tick = p.$('input[data-bond-pick="tick"]'); if (tick.closest('details')) { tick.closest('details').open = true; } tick.nextElementSibling.querySelector('.bp-box').focus(); p.keys('A2'); await p.settle(); same('Allow items: nothing is ticked', [p.$('input[data-bond-items]').value, list(p).length, text(p)], ['', 2, NO_PRODUCT('A2')]);
    p = await fresh(); all.push(p); face(p, 'item_1').focus(); await scan(p, 'A2'); await p.settle(); same('New take-out: its bar takes the label, as before', line(p, 1), [ICE, 'A2', '']);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('a mouse on the line of a question', async () => {
    const all = []; const GONE = ICE + ' is on no line now. Scan it again if you took some.';
    // Blue and 5 units on line 1, the cursor there; Ice, on A2 and A3, on line 2: its places wait
    const waits = async () => { const p = await fresh(start()); all.push(p); p.keys('5', ''); p.hold = isScan; box(p).focus(); p.keys('5056168811113'); await p.until(() => p.held.length === 1, 4000, 'held'); qty(p, 1).focus(); p.hold = null; p.letGo(); await p.settle(); await wait(60); return p; };
    let p = await waits(); same('Ice is on line 2, its places wait', [line(p, 1), line(p, 2), isOpen(p), at(p)], [[BLUE, 'A1-1', '5'], [ICE, '', ''], false, 'qty_1']);
    await slowly(p, face(p, 'place_2')); await p.settle(); same('its place pressed: that list is open and stays', [isOpen(p), list(p), at(p)], [true, ['A2', 'A3'], 'search']); await slowly(p, p.$$('.bp-list > li')[1]); await p.settle(); same('chosen: nothing more is asked or said', [line(p, 2), isOpen(p), said(p), at(p)], [[ICE, 'A3', ''], false, '', 'qty_2']);
    p = await waits(); await pickBy(p, 'item_2', MANGO); await p.settle(); p.keys('15', ''); await slowly(p, p.$('h1')); await p.settle(); same('its product pressed, another one chosen: Ice is named', [line(p, 2), isOpen(p), said(p)], [[MANGO, 'A1-2', '15'], false, GONE]);
    p = await waits(); const h1 = p.$('h1'); p.doc.activeElement.blur(); h1.dispatchEvent(new p.w.MouseEvent('mousedown', { bubbles: true, cancelable: true })); await wait(100); const under = isOpen(p); h1.dispatchEvent(new p.w.MouseEvent('mouseup', { bubbles: true, cancelable: true })); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); same('a press on nothing: asked when the button is up, not under it', under, false);
    p = await fresh(); all.push(p); p.hold = isScan; p.keys('A3'); await p.until(() => p.held.length === 1, 4000, 'held'); const f = face(p, 'item_1'); f.dispatchEvent(new p.w.MouseEvent('mousedown', { bubbles: true, cancelable: true })); f.focus(); p.hold = null; p.letGo(); await p.settle(); const while1 = isOpen(p); f.dispatchEvent(new p.w.MouseEvent('mouseup', { bubbles: true, cancelable: true })); f.click(); await p.until(() => list(p).length > 0); await wait(60);
    same('the answer comes while the button is down: no list then, and the one that was pressed opens', [while1, isOpen(p), find(p).placeholder === 'Products on A3'], [false, true, false]); p.key(find(p), 'Escape'); await p.until(() => isOpen(p) && find(p).placeholder === 'Products on A3', 6000, 'asked'); check('shut: then the products of A3 are asked', true);
    p = await waits(); await slowly(p, go(p)); await p.settle(); same('Take out: nothing is sent, said, asked', [posts(p), isOpen(p), list(p).length, said(p)], [0, true, 2, WAIT('5056168811113')]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('the list of a question fails', async () => { // the label read for it is named, the next one waits for the bar
    const all = []; const MANGO_CODE = '012345678905'; const no = (code) => 'No answer for ' + code + '. Check the connection, then scan it again.';
    const asked = async (code) => { const p = await fresh(); all.push(p); await scan(p, code); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'the choice'); return p; };
    const fails = async (p, first, then, how) => { let n = 0; const one = (r) => isList(r) && ++n === 1; p.hold = isList; p.keys(first); await p.until(() => p.held.length > 0, 4000, 'held'); p.hold = null; for (const t of then) { p.keys(t); } if (how === 'refused') { p.drop = one; p.letGo(); } await p.until(() => /^No answer/.test(said(p)) || /not on that place|has that barcode/.test(text(p)), 7500, 'over'); await p.settle(); await p.until(() => list(p).length === 2, 4000, 'asked again'); };
    for (const how of ['refused', 'never']) {
      let p = await asked('5056168811113'); await fails(p, 'A2', ['A1-2'], how); same(how + ': the places of Ice, its label, the next one: the label is named, the places are asked again', [said(p), text(p), isOpen(p), list(p), find(p).value, line(p, 1), line(p, 2)], [no('A2'), no('A2'), true, ['A2', 'A3'], '', [ICE, '', ''], ['', '', '']]);
      p.letGo(); await wait(200); p.keys('A2'); await p.settle(); same('scanned again: on its line, the next one too, and that sentence is gone', [line(p, 1), line(p, 2), /^No answer/.test(said(p)), at(p)], [[ICE, 'A2', ''], [MANGO, 'A1-2', ''], false, 'qty_2']);
    }
    let p = await asked('5056168811113'); await fails(p, 'A2', ['A1-2', 'A1-1'], 'refused'); p.key(find(p), 'Escape'); await p.settle(); same('the question given up: the ones behind have their lines, the first is still named', [line(p, 1), line(p, 2), line(p, 3), said(p)], [[ICE, '', ''], [MANGO, 'A1-2', ''], [BLUE, 'A1-1', ''], no('A2')]);
    p = await asked('5056168811113'); p.drop = isList; p.keys('A2'); p.keys('A1-2'); await p.settle(); await wait(300); await p.settle(); same('asked again and still no connection: the label is named under the list too', [text(p), isOpen(p), line(p, 2)], ['The list did not load. Check the connection and type again, or reload the page. ' + no('A2'), true, ['', '', '']]);
    p = await asked('5056168811113'); let k = 0; p.hold = isList; p.keys('A2'); await p.until(() => p.held.length > 0, 4000, 'held'); p.hold = null; p.keys('A2'); p.keys('A1-2'); p.drop = (r) => isList(r) && ++k === 1; p.letGo(); await p.settle(); same('the same label read twice, the first fails: the second answers', [line(p, 1), line(p, 2), said(p), at(p)], [[ICE, 'A2', ''], [MANGO, 'A1-2', ''], MANGO + ', line 2. Type how many you took.', 'qty_2']);
    p = await asked('A3'); await fails(p, '5056168811113', [MANGO_CODE], 'refused'); same('the products of A3, a barcode, the next one', [said(p), isOpen(p), list(p).length, find(p).value], [no('5056168811113'), true, 2, '']); p.keys('5056168811113'); await p.settle(); same('scanned again: each its line', [line(p, 1), line(p, 2)], [[ICE, 'A3', ''], [MANGO, 'A1-2', '']]);
    p = await asked('5056168811113'); await fails(p, 'A2', [], 'refused').catch(() => 0); same('nothing behind it: its list says so, the label stands there selected', [/did not load/.test(text(p)), picked(p)], [true, 'A2']);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('units with a comma, then a barcode', async () => {
    const all = []; const RETYPE = 'Type the units of line 1 again.';
    for (const u of ['1,200', '1 200', '1.200']) for (const end of ['Enter', 'Tab']) {
      const p = await fresh(start()); all.push(p); p.keys(u, ''); await wait(120); p.keys('012345678905', end); await p.settle(); same(u + ', a barcode (' + end + '): on its line, the units before it asked again', [line(p, 1), line(p, 2), said(p)], [[BLUE, 'A1-1', ''], [MANGO, 'A1-2', ''], RETYPE]);
    }
    let p = await fresh(start()); all.push(p); p.keys('1,200', ''); await wait(120); p.keys('9999999999994'); await p.settle(); same('one nobody has: named', [val(p, 'qty_1'), said(p)], ['', 'No place or product has the code 9999999999994. ' + RETYPE]);
    p = await fresh(start()); all.push(p); p.keys('1,200', ''); await wait(120); p.keys('012345678905', ''); await slowly(p, p.$('h1')); await p.settle(); same('left with the mouse', [val(p, 'qty_1'), line(p, 2)], ['', [MANGO, 'A1-2', '']]);
    p = await fresh(start()); all.push(p); p.keys('1,200', ''); await wait(120); p.keys('A1-2'); await p.settle(); same('a label: 1,200 stays, as before', [on1200(p), line(p, 2)], ['1200', [MANGO, 'A1-2', '']]); p = await fresh(start()); all.push(p); p.keys('3,6'); same('3,6 is no number and no barcode, as before', [val(p, 'qty_1'), looks(p)], ['3,6', []]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
    function on1200(q) { return val(q, 'qty_1').replace(',', ''); }
  });

  await section('typing in another box of the page', async () => {
    const all = []; const side = (p) => p.$('#side-find');
    for (const [code, what] of [['A3', 'the products of a place'], ['5056168811113', 'the places of a product']]) {
      const p = await fresh(); all.push(p); p.hold = isScan; p.keys(code); await p.until(() => p.held.length === 1, 4000, 'held'); side(p).focus(); p.keys('or', ''); p.hold = null; p.letGo(); await p.settle(); await wait(60); p.keys('der', ''); same(what + ': the search box of the page keeps the cursor and the whole word', [isOpen(p), p.doc.activeElement === side(p), side(p).value], [false, true, 'order']);
      await slowly(p, p.$('h1')); await p.until(() => isOpen(p) && list(p).length === 2, 6000, 'asked'); check('left: asked', true);
    }
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
  });

  await section('scans behind a line that waits for its units', async () => { // the forms without a bar: named under the units
    const all = []; const AGAIN = (codes) => 'Then scan this again: ' + codes + '.'; const M = '012345678905';
    const late = async (path, first, name) => { const p = await new Page().open('/ui/bond/' + path); all.push(p); face(p, name || 'item_1').focus(); p.hold = isList; p.keys(first); await p.until(() => p.held.length > 0, 4000, 'held'); return p; };
    const free = async (p) => { p.hold = null; p.letGo(); await p.settle(); await wait(60); };
    let p = await late('put-ins/new', '5056168833443'); for (const c of ['A1-3', M, 'A2']) { p.keys(c); } await free(p); same('a put-in: product, place, the next product and its place: the last two are named under the units', [line(p, 1), line(p, 2), at(p), behindUnits(p, 'qty_1')], [[BLUE, 'A1-3', ''], ['', '', ''], 'qty_1', AGAIN(M + ', A2')]);
    p.keys('5', ''); same('still there with the units typed', [val(p, 'qty_1'), behindUnits(p, 'qty_1')], ['5', AGAIN(M + ', A2')]); p.keys(''); p.keys(M); await p.settle(); same('scanned again: on the next line, the sentence gone', [line(p, 2), behindUnits(p, 'qty_1')], [[MANGO, '', ''], null]);
    p = await late('put-ins/new', '5056168833443'); p.keys('A1-3'); p.keys('01234567', ''); await free(p); p.keys('8905', ''); same('the next barcode half read when the answer came: whole in Units, not its last figures', [val(p, 'qty_1'), behindUnits(p, 'qty_1')], [M, null]);
    p = await late('put-ins/new', '5056168833443'); p.keys('A1-3'); p.keys('12'); p.keys(M); await free(p); same('with its units: the next line, as before', [line(p, 1), line(p, 2)], [[BLUE, 'A1-3', '12'], [MANGO, '', '']]);
    p = await late('moves/new', M); for (const c of ['A1-2', 'C2-8', '5056168833443']) { p.keys(c); } await free(p); same('a move', [val(p, 'item_1').slice(10), val(p, 'from_1'), val(p, 'to_1'), at(p), behindUnits(p, 'qty_1')], [MANGO, 'A1-2', 'C2-8', 'qty_1', AGAIN('5056168833443')]);
    const id = await api('count', { place: 'A1-3' }); p = await late('counts/' + id, '5056168833443'); p.keys(M); await free(p); same('a count sheet', [val(p, 'item_1').slice(10), at(p), behindUnits(p, 'counted_1')], [BLUE, 'counted_1', AGAIN(M)]); await api('abandon', { doc: id });
    p = await late('put-ins/new', '5056168833443'); p.keys('A1-3'); p.keys(M); click(p, p.$('input[name="note"]')); await free(p); same('the list left by a press while its answer was out: the scans behind it are named', [val(p, 'item_1'), val(p, 'note'), behindUnits(p, 'qty_1')], ['5056168833443', '', AGAIN('A1-3, ' + M)]);
    p = await late('put-ins/new', '5056168833443'); p.keys('A1-3'); p.key(find(p), 'Escape'); await free(p); same('Escape gives all of it up, as before', [val(p, 'item_1'), behindUnits(p, 'qty_1')], ['', null]);
    same('no script error', all.map((x) => x.errors).filter((x) => x.length > 0), []);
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
    same('a phone: Take out sticks, the empty line and no more', [m.$('p.actions').className, rest(m), m.$$('tr[data-bond-line]').length, at(m)], ['actions sticky', 1, 3, 'qty_1']);
    m.keys('12', ''); m.keys('', 'Enter'); await scan(m, 'A1-2'); m.keys('3'); same('two lines, the third waiting', [line(m, 1), line(m, 2), rest(m), at(m)], [[BLUE, 'A1-1', '12'], [MANGO, 'A1-2', '3'], 0, 'scan']);
    same('no script error', [p.errors, r.errors, m.errors], [[], [], []]);
  });

  await section('full', async () => {
    const p = await fresh(); const max = parseInt(p.$('form[data-bond-form]').getAttribute('data-max'), 10);
    const f = p.$('form[data-bond-form]'); for (let i = 1; i <= max; i++) { p.$('input[name="qty_' + i + '"]').value = '1'; f.dispatchEvent(new p.w.Event('input', { bubbles: true })); }
    await scan(p, 'A1-1'); same('no line left: said, nothing filled', [said(p), at(p), p.$$('tr[data-bond-line]').length], ['This form is full, so A1-1 was not added. Save it with Take out, then scan it again on a new one.', 'scan', max]);
    same('no script error', p.errors, []);
  });

  await section('a phone, many labels', async () => { // the last section: it fills bay B
    const grape = await api('item', { name: 'Grape 5mg', here: 500 }); await api('bay', { bay: 'B', levels: 1, lines: 12 }); const codes = []; for (let i = 1; i <= 12; i++) { codes.push('B1-' + i); await api('putin', { sku: grape, place: 'B1-' + i, qty: 10, reason: 'the run' }); }
    for (const many of [2, 5, 12]) {
      const p = await fresh('', true); const few = codes.slice(0, many); const shown = () => p.$$('tr[data-bond-line]').length - rest(p);
      p.hold = isScan; for (const code of few) { p.keys(code); } p.hold = null; p.letGo(); await p.until(() => looks(p).length === many, 20000, 'all looked up'); await p.settle();
      same(many + ' labels at once: a line each in their order, one empty line shown, the cursor on the last', [few.map((c, i) => val(p, 'place_' + (i + 1))), shown(), at(p)], [few, many + 1, 'qty_' + many]);
      for (let i = 0; i < many; i++) { p.keys(String(i % 9 + 1)); } same('Enter goes through the lines still without units, then to the box', [few.map((c, i) => val(p, 'qty_' + (i + 1))).every((x) => /^[1-9]$/.test(x)), at(p), shown()], [true, 'scan', many + 1]);
      const n = await api('docs'); await p.press(go(p)); await p.settle(); same('saved as one record of ' + many + ' lines', [(await api('docs')) - n, (await api('lines', { kind: 'take_out' })).length, p.errors], [1, many, []]);
    }
    const p = await fresh('', true); for (const code of codes.slice(0, 3)) { await scan(p, code); p.keys('1'); } same('one after the other, each with its units', [[1, 2, 3].map((i) => val(p, 'place_' + i) + ' ' + val(p, 'qty_' + i)), at(p), p.$$('tr[data-bond-line]').length - rest(p), p.errors], [['B1-1 1', 'B1-2 1', 'B1-3 1'], 'scan', 4, []]);
  });
  done();
})();
