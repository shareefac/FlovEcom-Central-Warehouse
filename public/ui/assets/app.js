/* Central Warehouse staff screens: small conveniences only; every page works without them. Loaded as an external file (CSP: no inline script). */
(function () {
  'use strict';

  var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };

  // The script runs: the CSS draws what only works with it (the boards' fold chevrons).
  document.documentElement.classList.add('js');

  // A board's group title folds its rows (design v4); without the script every group stays open.
  each(document.querySelectorAll('button.grp-toggle[aria-controls]'), function (b) {
    b.addEventListener('click', function () {
      var target = document.getElementById(b.getAttribute('aria-controls'));
      if (!target) {
        return;
      }
      var open = b.getAttribute('aria-expanded') !== 'false';
      b.setAttribute('aria-expanded', open ? 'false' : 'true');
      if (target.tagName === 'TBODY') {
        // A group inside one table keeps its title row: only its other rows fold.
        target.classList.toggle('is-collapsed', open);
      } else {
        target.hidden = open;
      }
    });
  });
  // A group the page draws to start folded (Stock > Counts: inside the plan, the lines the same as the system; docs/decisions.md CV1, CV10)
  // is folded here, by the toggle's own code: without the script it stays open, so nothing is out of reach.
  each(document.querySelectorAll('button.grp-toggle[data-folded]'), function (b) { b.click(); });

  // A section's tabs scroll sideways inside their strip when they do not fit (a phone, a narrow window). The open tab is scrolled
  // into sight (the strip only: the page itself never moves), and the strip is marked with the side it can still scroll to
  // (more-left, more-right), which the stylesheet fades, so the tabs off the screen have a cue. Without the script the strip still
  // scrolls; it only has no fade.
  each(document.querySelectorAll('nav.tabs'), function (strip) {
    var mark = function () {
      var max = strip.scrollWidth - strip.clientWidth;
      strip.classList.toggle('more-left', max > 1 && strip.scrollLeft > 1);
      strip.classList.toggle('more-right', max > 1 && strip.scrollLeft < max - 1);
    };
    var reveal = function () {
      var open = strip.querySelector('[aria-current]');
      if (!open || strip.scrollWidth <= strip.clientWidth) {
        return;
      }
      // The strip is the tabs' offsetParent (position: relative), so offsetLeft is the tab's place in it.
      if (open.offsetLeft < strip.scrollLeft || open.offsetLeft + open.offsetWidth > strip.scrollLeft + strip.clientWidth) {
        strip.scrollLeft = Math.max(0, open.offsetLeft - (strip.clientWidth - open.offsetWidth) / 2);
      }
    };
    reveal();
    mark();
    strip.addEventListener('scroll', mark, { passive: true });
    // A narrower window keeps the open tab in sight; a phone's address bar showing or hiding (a resize of the height only) leaves
    // the strip where the person scrolled it.
    var width = window.innerWidth;
    window.addEventListener('resize', function () {
      if (window.innerWidth !== width) { width = window.innerWidth; reveal(); }
      mark();
    });
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(function () { reveal(); mark(); }); // the tabs' widths change once Poppins has loaded
    }
  });

  // Bulk action on a list (docs/decisions.md U108): the rows' tick boxes, "Select all on this page" (a link that also works
  // without the script: ?all=1 draws the page ticked), and the action bar, shown only while rows are ticked and kept at the bottom
  // of the screen. Its words come from the page (data-none, data-one, data-many, data-too-many: Words::BULK). Without the script
  // the bar is a plain row of buttons under the list. A row's box marked data-bulk-manual is ticked by hand only: "select all"
  // (the header box and the link) leaves it alone (By Item, docs/decisions.md M59).
  each(document.querySelectorAll('form[data-bulk]'), function (form) {
    var bar = form.querySelector('[data-bulkbar]');
    if (!bar) {
      return;
    }
    var boxes = form.querySelectorAll('input[type="checkbox"][data-bulk-row]');
    var all = form.querySelector('input[data-bulk-all]');
    var count = bar.querySelector('[data-bulk-count]');
    var big = bar.querySelector('[data-bulk-n]');
    var clear = bar.querySelector('[data-bulk-clear]');
    var max = parseInt(bar.getAttribute('data-max'), 10) || 0;
    var word = function (name) { return bar.getAttribute('data-' + name) || ''; };
    var update = function () {
      var n = 0;
      each(boxes, function (b) {
        var row = b.closest ? b.closest('tr') : null;
        if (row) { row.classList.toggle('picked', b.checked); }
        if (b.checked) { n++; }
      });
      bar.hidden = n === 0;
      bar.classList.toggle('over', max > 0 && n > max);
      if (big) { big.textContent = n > 0 ? String(n) : ''; }
      if (count) {
        count.textContent = n === 0 ? word('none') : (max > 0 && n > max ? word('too-many').replace('%s', String(n)).replace('%s', String(max))
          : (n === 1 ? word('one') : word('many').replace('%s', String(n))));
      }
      if (all) {
        // The header box speaks for the rows "tick all" ticks: a row marked data-bulk-manual is ticked by hand only.
        var auto = 0;
        var autoOn = 0;
        each(boxes, function (b) {
          if (!b.hasAttribute('data-bulk-manual')) {
            auto++;
            if (b.checked) { autoOn++; }
          }
        });
        all.checked = autoOn > 0 && autoOn === auto;
        all.indeterminate = n > 0 && !all.checked;
      }
    };
    var setAll = function (on) {
      each(boxes, function (b) {
        if (on && b.hasAttribute('data-bulk-manual')) { return; }
        b.checked = on;
      });
      update();
    };
    bar.classList.add('floating');
    if (all) {
      all.hidden = false;
      all.addEventListener('change', function () { setAll(all.checked); });
    }
    each(document.querySelectorAll('[data-bulk-all-link]'), function (a) {
      a.addEventListener('click', function (ev) {
        ev.preventDefault();
        setAll(true);
      });
    });
    if (clear) {
      clear.hidden = false;
      clear.addEventListener('click', function () { setAll(false); });
    }
    each(boxes, function (b) { b.addEventListener('change', update); });
    update();
  });

  // The answer form of a website product: choosing "create a new product" opens "Details of the new product" (plan F199).
  var details = document.getElementById('new-product');
  if (details) {
    Array.prototype.forEach.call(document.querySelectorAll('input[type="radio"][name="action"]'), function (radio) {
      radio.addEventListener('change', function () {
        if (radio.checked && radio.value === 'new_item') {
          details.open = true;
        }
      });
    });
  }

  // A password field marked data-reveal gets a "Show" button, so a person on a phone can check what they typed. Its words come
  // from the page (data-show, data-hide, data-show-label, data-hide-label: Words::SIGN_IN), English if a page has none. The
  // button goes after the field's <label>, so the field's name stays the label's words.
  Array.prototype.forEach.call(document.querySelectorAll('input[type="password"][data-reveal]'), function (input) {
    var word = function (name, fallback) { return input.getAttribute('data-' + name) || fallback; };
    var b = document.createElement('button');
    b.type = 'button';
    b.className = 'btn ghost sm reveal';
    b.textContent = word('show', 'Show');
    b.setAttribute('aria-pressed', 'false');
    b.setAttribute('aria-label', word('show-label', 'Show the password'));
    b.addEventListener('click', function () {
      var show = input.type === 'password';
      input.type = show ? 'text' : 'password';
      b.textContent = show ? word('hide', 'Hide') : word('show', 'Show');
      b.setAttribute('aria-pressed', show ? 'true' : 'false');
      b.setAttribute('aria-label', show ? word('hide-label', 'Hide the password') : word('show-label', 'Show the password'));
    });
    var label = input.closest ? input.closest('label') : null;
    (label || input).insertAdjacentElement('afterend', b);
    if (input.form) {
      input.form.addEventListener('submit', function () { input.type = 'password'; });
    }
  });

  // What the script has to say about a field or a form, in the page and never in a browser dialog (an alert froze the tab until someone
  // pressed OK: docs/decisions.md GV11): one line at the end of $box (made once, then reused), role="alert" so a screen reader says it too.
  var tell = function (box, text) {
    var line = box.querySelector('[data-said]');
    if (!line) {
      line = document.createElement('span');
      line.className = 'inline-alert';
      line.setAttribute('role', 'alert');
      line.setAttribute('data-said', '1');
      box.appendChild(line);
    }
    line.textContent = text;
  };

  // Unsaved edits (a delivery's page, a stock record's lines): another form on the page (import, copy, cancel) leaves the page, so it
  // says so first in that form instead of throwing the typed edits away; pressing its button again goes on without them (GV11). The
  // words come from the page (data-unsaved-text on the edited form, data-busy-text on the leaving one), English if a page has none.
  // A field typed in marks the form it BELONGS to (docs/decisions.md W12.17): the one around it, or the one it names with form="…" wherever
  // it stands (an invoice's planned date, an order's cancel reason, a line to place's item; a store product's "Or find another item" inside
  // the decision form is its own GET form's, never the decision form's). Listened to on the document, so a field outside its form counts.
  var markOwner = function (ev) {
    var t = ev.target;
    var owner = t && (t.form || (t.closest ? t.closest('form') : null));
    if (owner && owner.hasAttribute('data-unsaved') && !(t.closest && t.closest('[data-kg-fetch]'))) { // (Fetch items' own boxes are not the document's)
      owner.setAttribute('data-dirty', '1');
    }
  };
  document.addEventListener('input', markOwner, true);
  document.addEventListener('change', markOwner, true);
  var guarded = document.querySelectorAll('form[data-unsaved]');
  each(guarded, function (form) {
    // Sent: nothing of it is left unsaved, unless the send was stopped (Cancel on the question below: a stock record's lines form both
    // guards its edits and leaves the page, docs/decisions.md OV5).
    form.addEventListener('submit', function (ev) {
      window.setTimeout(function () {
        if (!ev.defaultPrevented) {
          form.removeAttribute('data-dirty');
        }
      }, 0);
    });
  });
  // (A form put in place by a save without reload is wired the same way: leaving(), docs/decisions.md AJ5; once a form. The head an order's
  // save draws again (its Copy under More, docs/decisions.md LP3) is wired again on kg-swapped.)
  var leaving = function (form) {
    if (form.hasAttribute('data-leaves-on')) {
      return;
    }
    form.setAttribute('data-leaves-on', '1');
    form.addEventListener('submit', function (ev) {
      var dirty = null;
      each(document.querySelectorAll('form[data-unsaved][data-dirty]'), function (f) {
        if (f !== form && dirty === null) {
          dirty = f;
        }
      });
      if (form.getAttribute('data-busy') === '1') {
        ev.preventDefault();
        tell(form, form.getAttribute('data-busy-text') || 'The photo is still being made smaller: wait a moment, then press the button again.');
        return;
      }
      if (dirty && form.getAttribute('data-go') !== '1') {
        ev.preventDefault();
        form.setAttribute('data-go', '1');
        tell(form, dirty.getAttribute('data-unsaved-text') || 'You have changes on this page that are not saved. They are lost if you go on: save them first, '
          + 'or press the same button again to go on without them.');
      }
    });
  };
  each(document.querySelectorAll('form[data-leaves]'), leaving);
  document.addEventListener('kg-swapped', function () { each(document.querySelectorAll('form[data-leaves]'), leaving); });
  // A link that leaves the page while a form holds typed values says so first too (docs/decisions.md CV14; Codex's review of 7cfcc89: a
  // tab or a filter link lost a typed count), in the page and never in a browser dialog (GV11): the first press goes nowhere and a red
  // note at the bottom of the screen says why (role="alert"; the words: the page's data-unsaved-link, Words::UI unsaved_link); the same
  // link pressed again goes on without them, as a leaving form's second press does. A tab, a filter, the pager, a crumb, the menu.
  // Registered on window, so a component's own handler (a dropdown's link, the drawer's "New …") has had its say first. A link to a part
  // of this page, a download, one that opens elsewhere, a modified click (a new tab) and "Leave without saving" (data-leave: it says what
  // it does) never stop. The tab of the page shown is no link at all (CV13).
  var leaveNote = null;
  window.addEventListener('click', function (ev) {
    if (ev.defaultPrevented || ev.button !== 0 || ev.metaKey || ev.ctrlKey || ev.shiftKey || ev.altKey) {
      return;
    }
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
    if (!a || a.hasAttribute('download') || a.hasAttribute('data-leave') || (a.getAttribute('target') || '_self') !== '_self') {
      return;
    }
    if ((a.getAttribute('href') || '').charAt(0) === '#') {
      return;
    }
    var dirty = document.querySelector('form[data-unsaved][data-dirty]');
    if (!dirty || a.getAttribute('data-go') === '1') {
      return;
    }
    ev.preventDefault();
    each(document.querySelectorAll('a[data-go]'), function (x) { x.removeAttribute('data-go'); });
    a.setAttribute('data-go', '1');
    if (!leaveNote) {
      leaveNote = document.createElement('p');
      leaveNote.className = 'toast error';
      leaveNote.setAttribute('role', 'alert');
      // A press on it puts it away (p.toast's is-gone, as the layout's message); the person stays with what they typed.
      leaveNote.addEventListener('click', function () { leaveNote.classList.add('is-gone'); });
      document.body.appendChild(leaveNote);
    }
    leaveNote.textContent = document.body.getAttribute('data-unsaved-link') || 'You have changes on this page that are not saved. They are lost if you '
      + 'leave: save them first, or press the same link again to go on without them.';
    leaveNote.classList.remove('is-gone');
  });
  // A change taken back in the page (Cancel on a name, docs/decisions.md IR7): "press again to go on" was for what it stopped, so whatever was stopped
  // asks again, and the note about it goes unless another form still holds something typed.
  var forgetLeave = function () {
    each(document.querySelectorAll('a[data-go]'), function (a) { a.removeAttribute('data-go'); });
    each(document.querySelectorAll('form[data-go]'), function (f) {
      f.removeAttribute('data-go');
      var said = f.querySelector('[data-said]');
      if (said) {
        said.parentNode.removeChild(said);
      }
    });
    if (leaveNote && !document.querySelector('form[data-unsaved][data-dirty]')) {
      leaveNote.classList.add('is-gone');
    }
  };

  // A form that changes something is sent once: the button is disabled on the first submit. Its buttons are those inside it and those
  // outside that name it (form="…": the count sheet's "Before you make it final", docs/decisions.md OV6).
  var sendOnce = function (form) {
    form.addEventListener('submit', function (ev) {
      if (ev.defaultPrevented) {
        return;
      }
      var buttons = Array.prototype.filter.call(form.elements, function (el) {
        return el.tagName === 'BUTTON' && el.getAttribute('type') === 'submit';
      });
      // Looked at again once every listener of this send has run: one that stopped it (a size or count refused in the page) leaves the
      // buttons as they were (the Codex review of 5c070f8, GV19).
      window.setTimeout(function () {
        if (ev.defaultPrevented) {
          return;
        }
        each(buttons, function (b) { b.disabled = true; });
      }, 0);
    });
  };
  each(document.querySelectorAll('form[method="post"]'), sendOnce);

  // The one read of the network: a read-only fragment of this site's own matching routes, By Item's quick match (/ui/review/products/…),
  // the lists' Check & match fold (/ui/review/listing/…/check), Simple matching's choices of a cell (/ui/match/options?…), the order's product
  // box (/ui/purchasing/orders/products?…), Lines to place's item box (/ui/queues/suspense/items?…, docs/decisions.md LQ5) and a family's
  // picker (/ui/items/families/<id>/find?…, docs/decisions.md FP3), each named by its marker. Fetched with the session's cookie for
  // this site only, parsed inert by DOMParser (nothing in it runs) and given back only when its root carries the marker of the route it
  // was asked of; anything else (the sign-in page of a session that ended, an error page, no network, another address) fails, and the
  // caller shows the page's words for that.
  // Sent (POST, with the form's CSRF token and a FormOnce key in its body; docs/decisions.md KG21, KG24), only two kinds: the lines' grid's
  // "+ Add new item" (its route answers a fragment, data-ni-fragment) and the editor's Save (its own address answers the editor's page,
  // data-kg-editor: what it gives back is the part of the page around the form, to put in place; a refusal's 409 / 422 is its answer too):
  // the order's, the supplier invoice's, a delivery's (docs/decisions.md GW7: its one form, /ui/receiving/<id>/lines) and a quick adjustment's
  // (docs/decisions.md AJ4: a new one's /ui/stock/adjustments/new, a draft's /ui/stock/adjustments/<id>/grid). A delivery's scan box reads its
  // own choices (GW3: data-gi-fragment, /ui/receiving/<id>/products?…). The Bond forms' dropdowns read theirs (BE1: data-bond-fragment,
  // /ui/bond/choices/…).
  // Each box of a draft order saved by itself (docs/decisions.md LS10, LS12): the third kind sent, a line or a head box to the order's own
  // /live/line and /live/header (the session's token in the body), and the draft's own fragment read from its /live/doc (a GET the page
  // sends by itself, passive); each answers the fragment po_live (data-live-fragment), a refusal (400, 409, 422) as well; a redirect or a
  // 401 (the session ended) is never followed: the caller is told (`out`).
  var SENT = { '[data-ni-fragment]': /^\/ui\/purchasing\/(orders|invoices)\/new-item$/, '[data-kg-editor]': /^\/ui\/(purchasing\/(orders|invoices)(\/[1-9][0-9]{0,17}\/lines)?|receiving\/[1-9][0-9]{0,17}\/lines|stock\/adjustments\/(new|[1-9][0-9]{0,17}\/grid))$/,
    '[data-live-fragment]': /^\/ui\/purchasing\/orders\/[1-9][0-9]{0,17}\/live\/(line|header)$/ };
  var FRAGMENTS = { '[data-qp-fragment]': '/ui/review/products/', '[data-lc-fragment]': '/ui/review/listing/', '[data-sm-fragment]': '/ui/match/options?', '[data-po-fragment]': '/ui/purchasing/orders/products?', '[data-lq-fragment]': '/ui/queues/suspense/items?', '[data-aj-fragment]': '/ui/stock/adjustments/products?', '[data-fp-fragment]': '/ui/items/families/', '[data-gi-fragment]': '/ui/receiving/', '[data-bond-fragment]': '/ui/bond/choices/', '[data-fetch-fragment]': '/ui/purchasing/orders/fetch?' };
  var LIVE_DOC = /^\/ui\/purchasing\/orders\/[1-9][0-9]{0,17}\/live\/doc\?since=[0-9]{1,18}&tab=[0-9a-f]{16}$/;
  // The supplier invoice's item box (docs/decisions.md PV) is the order page's: the same fragment, from the invoice's own route.
  // The product box of a count sheet is the adjustment screen's (docs/decisions.md CP2): the same fragment, from the sheet's own route
  // (/ui/stock/counts/<id>/products?…; its box checks the whole address before it asks).
  // Fetch items' list of an invoice (docs/decisions.md RF10): the order's, from the invoice's route.
  var ALSO = { '[data-po-fragment]': '/ui/purchasing/invoices/products?', '[data-aj-fragment]': '/ui/stock/counts/', '[data-fetch-fragment]': '/ui/purchasing/invoices/fetch?' };
  var fragment = function (url, marker, body, signal) {
    var path = FRAGMENTS[marker];
    if (path && url.indexOf(path) !== 0 && ALSO[marker] && url.indexOf(ALSO[marker]) === 0) {
      path = ALSO[marker];
    }
    var live = marker === '[data-live-fragment]';
    var sent = body !== undefined && SENT[marker] !== undefined && SENT[marker].test(url);
    if (live && body === undefined && LIVE_DOC.test(url)) {
      path = url; // the draft's own fragment (GET): only this address
    }
    if ((!sent && (!path || url.indexOf(path) !== 0 || body !== undefined)) || !window.fetch || !window.DOMParser) {
      return Promise.reject(new Error('not a fragment of this site'));
    }
    var editor = marker === '[data-kg-editor]';
    var status = 0; // a box saved by itself: an answer that is no fragment says its status (a refusal never tried again, only no answer is)
    var notIt = function () {
      var no = new Error('not the fragment');
      no.status = status;
      return no;
    };
    return window.fetch(url, sent ? { credentials: 'same-origin', method: 'POST', headers: { Accept: 'text/html' }, body: body, redirect: live ? 'manual' : 'follow',
      signal: live ? signal : undefined }
      : { credentials: 'same-origin', method: 'GET', headers: { Accept: 'text/html' }, redirect: live ? 'manual' : 'follow', cache: live ? 'no-store' : 'default',
        signal: live ? signal : undefined })
      .then(function (r) {
        status = r.status;
        // ONE place for every save and read of the page (CW-1271, the staff chat; the re-read's #2): a session that ended (a redirect not
        // followed, one followed to the sign-in page, a 401) or refused (403) takes the staff chat with it, before anything else is looked at
        // (the editor's own answers, a live box's refusal, a lock).
        var toSignIn = r.redirected === true && /^(?:[a-z][a-z0-9+.-]*:\/\/[^\/]*)?\/ui\/login(?:[?#]|$)/i.test(String(r.url || ''));
        if ((r.type === 'opaqueredirect' || Math.floor(r.status / 100) === 3 || r.status === 401 || r.status === 403 || toSignIn)
          && typeof chatOf === 'function' && chatOf()) {
          chatOf().wipe();
        }
        if (live && (r.type === 'opaqueredirect' || r.status === 401 || Math.floor(r.status / 100) === 3)) {
          var gone = new Error('signed out');
          gone.out = true;
          throw gone;
        }
        // The editor's Save lands on the editor's page (303, followed) or answers a refusal (409, 422) with it; a box saved by itself answers
        // its refusal (400, 409, 422) with the draft's fragment too; nothing else is an answer.
        if (editor || live ? (r.status !== 200 && r.status !== 409 && r.status !== 422 && !(live && r.status === 400)) : (!r.ok || r.redirected)) {
          throw notIt();
        }
        return r.text();
      })
      .then(function (html) {
        var doc = new window.DOMParser().parseFromString(html, 'text/html');
        var part = doc.querySelector(editor ? 'form[data-kg-editor]' : marker);
        if (!part || (editor && !part.parentNode)) {
          throw notIt();
        }
        var node = document.importNode(editor ? part.parentNode : part, true);
        if (!editor) {
          each(node.querySelectorAll('form[method="post"]'), sendOnce);
        } else {
          // The answer's own name (its <title>), for the page that puts the answer in place: a first save names the tab as its draft (kgTitle).
          node.setAttribute('data-kg-title', doc.title || '');
        }
        return node;
      });
  };

  // By Item's quick match (the owner's request of 20 Oct 2026: "directly add dropdown with full details"). "Match…" in a cell of a
  // store that has no variant for the item is a <details> with a search box. Without the script its Search opens the picker page (a
  // GET form after the list, which the box and its button name with form=: the list sits inside the bulk form). With it, opening the
  // fold and typing (250 ms after the last key; 2 letters or more, or an emptied box: every waiting variant, best sellers first, as
  // the picker's empty search) show the store's variants
  // in the cell: the read-only fragment at the address in data-options, a path of this site (the suggestions for the item first, then
  // the search), parsed inert by DOMParser (nothing in it runs) and shown only when its root says it is that fragment
  // (data-qp-fragment). Anything else (the sign-in page of a session that ended, an error page, no network) shows the page's words
  // for it (data-failed) beside the fold's way to the matching page: never a part of another page, never nothing. A row's "Match to …"
  // is a plain POST form of the variant's own decide route, so a refusal lands on the variant's page with its words, as from there.
  // In the document the rows sit inside the list's bulk form, but a control belongs to the form nearest it: neither sends the other's.
  each(document.querySelectorAll('details[data-quick-pick]'), function (box) {
    var base = box.getAttribute('data-options') || '';
    var out = box.querySelector('[data-qp-results]');
    var input = box.querySelector('input[data-qp-q]');
    if (base.indexOf('/ui/review/products/') !== 0 || base.indexOf('?') < 0 || !out || !input || !window.fetch || !window.DOMParser) {
      return;
    }
    var timer = 0;
    var asked = null;
    var turn = 0;
    var touched = false;
    var show = function (node) {
      while (out.firstChild) {
        out.removeChild(out.firstChild);
      }
      out.appendChild(node);
    };
    var line = function (text, cls) {
      var p = document.createElement('p');
      p.className = cls;
      p.textContent = text;
      return p;
    };
    // null: the plain opening (the suggestions; the item's own words when nothing is suggested); once the person typed, their words,
    // also none at all (`q=`: every waiting variant, as the picker's emptied search).
    var words = function () {
      return touched ? input.value.trim() : null;
    };
    var load = function (q) {
      var key = q === null ? '' : '&q=' + encodeURIComponent(q);
      if (key === asked) {
        return;
      }
      asked = key;
      var mine = ++turn;
      out.setAttribute('aria-busy', 'true');
      show(line(box.getAttribute('data-loading') || '', 'qp-wait muted'));
      fragment(base + key, '[data-qp-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          show(node);
          out.removeAttribute('aria-busy');
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          asked = null; // the next try asks again
          var p = line(box.getAttribute('data-failed') || '', 'qp-error');
          p.setAttribute('role', 'alert');
          show(p);
          out.removeAttribute('aria-busy');
        });
    };
    box.addEventListener('toggle', function () {
      if (box.open) {
        load(words());
      }
    });
    input.addEventListener('input', function () {
      touched = true;
      window.clearTimeout(timer);
      var v = input.value.trim();
      if (v.length === 1) {
        return; // one letter finds too much: wait for the next
      }
      timer = window.setTimeout(function () { load(words()); }, 250);
    });
    if (input.form) {
      // Search (or Enter) with the script: the variants in the fold at once; the fold's link still opens the matching page.
      input.form.addEventListener('submit', function (ev) {
        ev.preventDefault();
        touched = true;
        window.clearTimeout(timer);
        if (!box.open) {
          box.open = true;
        }
        load(words());
      });
    }
    if (box.open) {
      load(words());
    }
  });

  // The lists' Check & match fold (docs/decisions.md CM1; the owner's request of 20 Oct 2026: "add a match button here so no need to go
  // inside the page"). A row found by the check on arrival with a Likely suggestion has a <details> under its name. Without the script
  // it opens to the variant's page link. With it, each opening shows the variant checked against its suggestion in place: the fragment
  // at the address in data-check (a path of this site's check route), which alone decides whether the row may be answered here and then
  // carries the two answers (plain POST forms of the decide route). Anything else shows the page's words (data-failed) beside the link.
  each(document.querySelectorAll('details[data-check-fold]'), function (box) {
    var url = box.getAttribute('data-check') || '';
    var out = box.querySelector('[data-check-results]');
    var page = box.querySelector('.lc-page');
    if (url.indexOf('/ui/review/listing/') !== 0 || url.indexOf('/check?') < 0 || !out || !window.fetch || !window.DOMParser) {
      return;
    }
    var turn = 0;
    var show = function (node) {
      while (out.firstChild) {
        out.removeChild(out.firstChild);
      }
      out.appendChild(node);
    };
    var line = function (text, cls) {
      var p = document.createElement('p');
      p.className = cls;
      p.textContent = text;
      return p;
    };
    var load = function () {
      var mine = ++turn;
      out.setAttribute('aria-busy', 'true');
      show(line(box.getAttribute('data-loading') || '', 'lc-wait muted'));
      fragment(url, '[data-lc-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          show(node);
          if (page) {
            page.hidden = true; // the fragment leads to the variant's page itself
          }
          out.removeAttribute('aria-busy');
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          var p = line(box.getAttribute('data-failed') || '', 'lc-error');
          p.setAttribute('role', 'alert');
          show(p);
          if (page) {
            page.hidden = false;
          }
          out.removeAttribute('aria-busy');
        });
    };
    // Asked again at every opening: the row may have changed since (the fragment is what the decision is checked against).
    box.addEventListener('toggle', function () {
      if (box.open) {
        load();
      }
    });
    if (box.open) {
      load();
    }
  });

  // The site's one dropdown (docs/decisions.md SM11, PX6): a text box with a list of its own that this script draws (a browser's <datalist>
  // popup is one line as wide as the box, and cut long names), at the page's top level: no table, card or scrolling box cuts it. The list
  // opens under the box (above it when there is more room there), wider than the box where the screen allows and to the left near its
  // right edge, as tall as the room it has, with its own scroll; Down and Up move in it, Enter chooses (and sends nothing while it is
  // open), Escape, a press elsewhere or leaving the box shut it; a click or a tap chooses. One list is open at a time, and it follows its
  // box when the page scrolls. What the list holds and what a choice does are the caller's (cfg): Simple matching's cells, the order's
  // supplier box and its product box.
  //   cfg.options()   the choices the keys and taps go to, in order (a line that is not a choice is left out of it);
  //   cfg.current()   where the choice in force is among them (-1: none), the one the keys start from;
  //   cfg.choose(li)  what a choice does (the list is shut first);
  //   cfg.enter(ev, open)  what Enter does when no choice is marked (none: as a box of a form, it sends it while the list is shut).
  var comboOpen = null; // the one list open now, or null
  var combo = function (input, list, cfg) {
    var active = -1; // the choice the keys are on, or -1
    var shut = false; // Escape shut the list: an answer does not open it again until the words change
    var me = null;
    var options = function () { return cfg.options(); };
    var isOpen = function () { return !list.hidden; };
    // The choice the keys are on (Down, Up): marked for the eye, named to a screen reader, scrolled into the list's sight.
    var mark = function (i) {
      var all = options();
      active = i >= 0 && i < all.length ? i : -1;
      each(all, function (o, j) {
        o.setAttribute('aria-selected', j === active ? 'true' : 'false');
        o.classList.toggle('is-active', j === active);
      });
      if (active < 0 || !isOpen()) {
        input.removeAttribute('aria-activedescendant');
        return;
      }
      var li = all[active];
      input.setAttribute('aria-activedescendant', li.id);
      if (li.offsetTop < list.scrollTop) {
        list.scrollTop = li.offsetTop;
      } else if (li.offsetTop + li.offsetHeight > list.scrollTop + list.clientHeight) {
        list.scrollTop = li.offsetTop + li.offsetHeight - list.clientHeight;
      }
    };
    // Where the list goes (fixed, at the page's top level): under the box, above it when there is more room there; from the box's left
    // edge, 36rem wide where the screen allows (never narrower than the box); near the right edge of the screen it opens to the left
    // (its right edge on the box's); on a phone it spans the screen but for the page's gutter; never past the screen; as tall as the
    // room it has, with its own scroll. A box out of sight (scrolled away up, down or sideways, clipped by a scrolling box around it
    // such as the table's own sideways scroll, its fold shut) shuts its list.
    var clipped = function (r) {
      for (var el = input.parentElement; el && el !== document.body; el = el.parentElement) {
        var st = window.getComputedStyle(el);
        if (/(auto|scroll|hidden|clip)/.test(st.overflowX + ' ' + st.overflowY)) {
          var c = el.getBoundingClientRect();
          if (r.right <= c.left || r.left >= c.right || r.bottom <= c.top || r.top >= c.bottom) {
            return true;
          }
        }
      }
      return false;
    };
    var place = function () {
      var r = input.getBoundingClientRect();
      var root = document.documentElement;
      var vw = root.clientWidth || window.innerWidth;
      var vh = window.innerHeight;
      if ((r.width === 0 && r.height === 0) || r.bottom < 0 || r.top > vh || r.right < 0 || r.left > vw || clipped(r)) {
        close();
        return;
      }
      var css = window.getComputedStyle(root);
      // What is measured here is on the screen; the list is placed in the page, drawn at --zoom (app.css).
      var zoom = parseFloat(css.getPropertyValue('--zoom')) || 1;
      var rem = (parseFloat(css.fontSize) || 16) * zoom;
      var edge = Math.min(16, parseFloat(css.getPropertyValue('--gutter')) || 16) * zoom;
      var width = Math.min(Math.max(36 * rem, r.width), vw - 2 * edge);
      var left = r.left;
      if (left + width > vw - edge) {
        left = r.right - width; // near the right edge of the screen: it opens to the left
      }
      left = Math.max(edge, Math.min(left, vw - edge - width));
      var below = vh - r.bottom - 8;
      var above = r.top - 8;
      var up = below < 200 && above > below;
      list.style.left = left / zoom + 'px';
      list.style.width = width / zoom + 'px';
      list.style.maxHeight = Math.max(96, Math.min(24 * rem, up ? above : below)) / zoom + 'px';
      list.style.top = (up ? Math.max(4, r.top - 4 - list.offsetHeight * zoom) : r.bottom + 4) / zoom + 'px';
    };
    // Shown only while the box has the focus and the list has choices (and Escape did not shut it since the words last changed); one
    // list open at a time; the choice in force is the one the keys start from.
    var open = function () {
      if (shut || options().length === 0 || document.activeElement !== input) {
        close();
        return;
      }
      if (comboOpen && comboOpen !== me) {
        comboOpen.close();
      }
      comboOpen = me;
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
      place();
      mark(active >= 0 ? active : (cfg.current ? cfg.current() : -1));
    };
    var close = function () {
      list.hidden = true;
      input.setAttribute('aria-expanded', 'false');
      mark(-1);
      if (comboOpen === me) {
        comboOpen = null;
      }
    };
    var choose = function (li) {
      close();
      cfg.choose(li);
    };
    // The box says it has a list, and the list is the page's own, at its top level.
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');
    document.body.appendChild(list);
    input.addEventListener('keydown', function (ev) {
      if (ev.isComposing) {
        return;
      }
      var all = options();
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        if (all.length === 0) {
          return;
        }
        ev.preventDefault();
        if (!isOpen()) {
          shut = false;
          open();
          if (active < 0) {
            mark(ev.key === 'ArrowDown' ? 0 : all.length - 1);
          }
          return;
        }
        mark(ev.key === 'ArrowDown' ? Math.min(active + 1, all.length - 1) : Math.max(active - 1, 0));
      } else if (ev.key === 'Enter') {
        if (cfg.enter && (!isOpen() || active < 0)) {
          cfg.enter(ev, isOpen()); // no choice marked: the box says what Enter does (the product box: Add; the supplier box: never send)
          return;
        }
        if (!isOpen()) {
          return; // the list is shut: Enter sends the form (Apply), as before
        }
        ev.preventDefault(); // the list is open: Enter chooses, and sends nothing
        if (active >= 0) {
          choose(all[active]);
        } else {
          close();
        }
      } else if (ev.key === 'Escape' && isOpen()) {
        ev.preventDefault();
        shut = true;
        close();
      }
    });
    // A press on the list keeps the focus in the box (its blur would shut the list under the press); a click or a tap chooses (a line
    // that is not a choice, such as the one naming whom to ask, does nothing).
    list.addEventListener('mousedown', function (ev) {
      ev.preventDefault();
    });
    list.addEventListener('click', function (ev) {
      var li = ev.target && ev.target.closest ? ev.target.closest('li[role="option"]') : null;
      if (li && list.contains(li) && li.getAttribute('aria-disabled') !== 'true') {
        choose(li);
      }
    });
    input.addEventListener('input', function () {
      mark(-1); // the words changed: no choice stays marked, so Enter cannot bring an old one back (the box marks its own choice again)
    });
    input.addEventListener('click', function () {
      shut = false;
      open();
    });
    input.addEventListener('blur', function () {
      // Leaving the box (Tab, a press elsewhere) shuts its list, a moment later: a tap that moved the focus still lands on its choice.
      window.setTimeout(function () {
        if (document.activeElement !== input) {
          close();
        }
      }, 150);
    });
    me = { input: input, list: list, open: open, close: close, place: place, mark: mark, isOpen: isOpen, choose: choose,
      unshut: function () { shut = false; } };
    return me;
  };
  // The open list follows its box when the page, or a box around it, scrolls, and when the window changes size (once a frame); a press
  // anywhere but on the box or its list shuts it.
  var comboFrame = 0;
  var comboFollow = function (ev) {
    if (!comboOpen || comboFrame || (ev && ev.target === comboOpen.list)) {
      return;
    }
    comboFrame = window.requestAnimationFrame(function () {
      comboFrame = 0;
      if (comboOpen) {
        comboOpen.place();
      }
    });
  };
  window.addEventListener('scroll', comboFollow, true);
  window.addEventListener('resize', comboFollow);
  document.addEventListener('mousedown', function (ev) {
    if (comboOpen && ev.target !== comboOpen.input && !comboOpen.list.contains(ev.target)) {
      comboOpen.close();
    }
  }, true);

  // Simple matching (docs/decisions.md SM4, SM11; the owner's requests of 25 and 26 Oct 2026: "one dropdown is enough ... a normal basic
  // dropdown", then "I want to still see the full name ... I need also the status of the variant shown there from each shop"). A cell's
  // box is a plain text box with the site's one dropdown (combo). The list is filled from the read-only fragment at the form's data-options
  // (a path of this site's options route): the item's own suggestions for that store while the box is empty (asked when it gets the focus),
  // else (2 letters or more, or one digit: an ID; 300 ms after the last key) that store's products still waiting for a match, the one whose
  // ID it is first. Each choice is two lines, built here as text: its full name on the store, then its ID, its status on the store, its
  // strength and its mark. A choice (also the one the page drew chosen, to confirm a typed ID) puts its words in the box, as a datalist's
  // choice did, and fills the form's hidden fields (the website product, its version, its open suggestion); a typed ID that is exactly one
  // choice's ID is that choice, kept as the list showed it (no search is drawn over it while the box names it). Apply with nothing chosen
  // says the page's words (data-choose) and sends nothing, unless the list could not be loaded: then the typed ID goes to the server, as
  // without the script (the one waiting product of the store with that ID comes back chosen, to confirm with a second Apply). Every word
  // comes from the page (data-loading, data-failed, data-choose, the list's aria-label, the fragment's lines).
  var smForms = [];
  each(document.querySelectorAll('form[data-sm-add]'), function (form) {
    var base = form.getAttribute('data-options') || '';
    var input = form.querySelector('input[data-sm-pick]');
    var list = form.querySelector('ul[data-sm-list]');
    var note = form.querySelector('[data-sm-note]');
    var field = function (name) { return form.querySelector('input[type="hidden"][name="' + name + '"]'); };
    var lid = field('listing_id');
    var ver = field('expected_map_version');
    var prop = field('proposal_id');
    if (base.indexOf('/ui/match/options?') !== 0 || !input || !list || !list.id || !note || !lid || !ver || !prop || !window.fetch || !window.DOMParser) {
      return;
    }
    var timer = 0;
    var asked = null;
    var turn = 0;
    var failed = false;
    var say = function (text) {
      note.textContent = text;
      note.hidden = text === '';
    };
    var options = function () { return list.querySelectorAll('li[data-listing-id]'); };
    // The list's choices, built from the fragment's (or the page's) <li>: the box's words for it and what Apply sends for it, copied
    // attribute by attribute, and its two lines as text (nothing of the fragment's markup is kept).
    var draw = function (from) {
      var items = Array.prototype.slice.call(from);
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      each(items, function (o, i) {
        var li = document.createElement('li');
        li.id = list.id + '-' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        each(['data-label', 'data-listing-id', 'data-map-version', 'data-proposal-id', 'data-option'], function (name) {
          li.setAttribute(name, o.getAttribute(name) || '');
        });
        each(['sm-opt-name', 'sm-opt-meta'], function (cls) {
          var part = o.querySelector('.' + cls);
          var span = document.createElement('span');
          span.className = cls;
          span.textContent = part ? part.textContent.trim() : '';
          li.appendChild(span);
        });
        list.appendChild(li);
      });
      c.mark(-1);
    };
    // The choice the box names now: its words exactly (picked from the list), else the one choice whose ID is what was typed.
    var pick = function () {
      var typed = input.value.trim();
      var byLabel = [];
      var byId = [];
      each(options(), function (o) {
        if (o.getAttribute('data-label') === input.value) { byLabel.push(o); }
        if (typed !== '' && o.getAttribute('data-option') === typed) { byId.push(o); }
      });
      var found = byLabel.length === 1 ? byLabel[0] : null; // the words name one choice only (they start with the store's ID: they do)
      if (!found && byId.length === 1) { found = byId[0]; }
      lid.value = found ? found.getAttribute('data-listing-id') || '' : '';
      ver.value = found ? found.getAttribute('data-map-version') || '' : '';
      prop.value = found ? found.getAttribute('data-proposal-id') || '' : '';
      return found;
    };
    // Where the choice the hidden fields hold is in the list (-1: none).
    var current = function () {
      var at = -1;
      each(options(), function (o, i) {
        if (lid.value !== '' && o.getAttribute('data-listing-id') === lid.value) { at = i; }
      });
      return at;
    };
    // A choice (a click, a tap, Enter): the box takes its words (the list is shut); then an input event, as a datalist's choice fired, so
    // everything typing does follows (the hidden fields filled, no answer asked for before drawn over it, no search started).
    var c = combo(input, list, {
      options: options,
      current: current,
      choose: function (li) {
        input.value = li.getAttribute('data-label') || '';
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
      },
    });
    draw(options()); // the choice the page drew (a typed ID to confirm) is drawn as every other
    var load = function (q) {
      var key = '&q=' + encodeURIComponent(q);
      if (key === asked) {
        return;
      }
      asked = key;
      var mine = ++turn;
      say(form.getAttribute('data-loading') || '');
      fragment(base + key, '[data-sm-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          failed = false;
          draw(node.querySelectorAll('ul[data-sm-choices] > li[data-listing-id]'));
          var says = node.querySelector('[data-sm-says]');
          say(says ? says.textContent.trim() : '');
          if (pick()) {
            window.clearTimeout(timer); // a choice made from this answer: no search waiting to start may choose over it
          }
          c.open(); // (only while the box has the focus)
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          asked = null; // the next key asks again
          failed = true;
          say(form.getAttribute('data-failed') || '');
        });
    };
    input.addEventListener('focus', function () {
      if (lid.value === '') {
        load(input.value.trim()); // an empty box: the suggestions; words a refusal kept (no choice behind them): looked for again
        c.open(); // what is drawn for these words already (none yet: the answer opens it)
      }
    });
    input.addEventListener('input', function () {
      window.clearTimeout(timer);
      // The words changed: no answer asked for before them is drawn (it is about other words, and could choose over this one).
      turn++; // a search still on its way is not drawn: the choice stays
      asked = null;
      c.unshut();
      var chosen = pick();
      if (chosen) {
        // Picked from the list, or an ID typed whole that is one of its products: that choice, as the list showed it. Nothing more is
        // looked for while the box names it (docs/decisions.md SM4).
        say('');
        c.mark(current());
        return;
      }
      c.mark(-1);
      var v = input.value.trim();
      if (v.length === 1 && !/^[0-9]$/.test(v)) {
        say('');
        return; // one letter finds too much: wait for the next (one digit is an ID: asked at once)
      }
      timer = window.setTimeout(function () { load(v); }, 300);
    });
    smForms.push({ form: form, pick: pick, say: say, input: input, close: c.close, failed: function () { return failed; } });
  });
  if (smForms.length > 0) {
    // Asked before the "send once" of every form (the capture phase): a submit stopped here never leaves its button disabled.
    document.addEventListener('submit', function (ev) {
      for (var i = 0; i < smForms.length; i++) {
        var f = smForms[i];
        if (f.form !== ev.target) {
          continue;
        }
        f.close();
        if (!f.pick() && !(f.failed() && f.input.value.trim() !== '')) {
          ev.preventDefault();
          f.say(f.form.getAttribute('data-choose') || '');
          f.input.focus();
        }
        return;
      }
    }, true);
  }

  // The site's keys (docs/decisions.md KG13-KG20; the owner, 6 Nov 2026: "i need add item multiple short key option in keyboard, i need
  // standard short key option like Tally, ERPNext"): ONE listener on the document and ONE table of keys (KEYS, below), shared by every page:
  // the lines' grid (docGrid registers itself in kb.grid, a box with "+ Add new" in kb.boxes), the lists of orders and invoices
  // (table[data-kb-rows]), the panel "Keyboard shortcuts" (keys_panel). A letter is read by its place on the keyboard (ev.code: a Mac's
  // Option makes other characters); on a Mac Cmd or Ctrl is the Ctrl of a key and Option its Alt, and the page shows Cmd and Option
  // (kbd[data-mac]). No key a browser keeps is taken (Ctrl+N, T, W, Tab; Ctrl+Shift+N, T, Delete; Alt+D, E, F; the F keys), nor a key the
  // dropdown or a box took first (ev.defaultPrevented). Each key's words are the panel's (Words::KEYS); docs/dev.md has the table.
  var kb = { grid: null, boxes: [], row: -1, busy: false };
  var kbNav = window.navigator || {};
  var kbMac = /mac|iphone|ipad/i.test((kbNav.userAgentData && kbNav.userAgentData.platform) || kbNav.platform || '');
  // A Mac's names on the key chips under root: the whole page's at the start, then those of what a save's answer puts in place with chips in
  // it (a delivery's form: the staging look of 10 Nov 2026 found its hint line saying Ctrl and Alt again after every save).
  var kbNames = function (root) {
    if (!kbMac) {
      return;
    }
    each(root.querySelectorAll('kbd[data-mac]'), function (k) {
      if (k.getAttribute('data-mac') === '') {
        k.hidden = true; // a key a Mac has not (Insert)
      } else {
        k.textContent = k.getAttribute('data-mac');
      }
    });
  };
  kbNames(document);
  // Exactly these modifiers: Ctrl (on a Mac Cmd or Ctrl), Alt (Option), Shift; a Windows key never counts as Ctrl.
  var kbIs = function (ev, ctrl, alt, shift) {
    return (ev.ctrlKey || (kbMac && ev.metaKey)) === ctrl && ev.altKey === alt && ev.shiftKey === shift && (kbMac || !ev.metaKey);
  };
  // Typing in a box (where /, ?, Ctrl+Z and Up / Down are the box's own).
  var kbTyping = function (t) {
    if (!t || !t.tagName) {
      return false;
    }
    if (t.isContentEditable || t.tagName === 'TEXTAREA' || t.tagName === 'SELECT') {
      return true;
    }
    return t.tagName === 'INPUT' && !/^(checkbox|radio|button|submit|reset|hidden|file|image)$/.test(t.type || 'text');
  };
  var kbInGrid = function (t) { return !!(kb.grid && t && t.nodeType === 1 && kb.grid.table.contains(t)); };
  var kbCell = function (t) { return kbInGrid(t) && t.hasAttribute('data-kg-cell'); };
  var kbBox = function (t) {
    var found = null;
    each(kb.boxes, function (b) { if (b.input === t) { found = b; } });
    return found;
  };
  // The panel "Keyboard shortcuts": only the keys this page has (data-kb-when: grid, list, new, pdf), a group with none left out; Esc,
  // Close or a press outside its box shuts it, and the cursor goes back where it was.
  var kbPanel = document.querySelector('[data-kb-panel]');
  var kbBack = null;
  var kbRows = function () {
    return Array.prototype.filter.call(document.querySelectorAll('table[data-kb-rows] a.row-link'), function (a) { return !a.closest('[hidden]'); });
  };
  var kbShut = function () {
    if (!kbPanel || kbPanel.hidden) {
      return;
    }
    kbPanel.hidden = true;
    if (kbBack && kbBack.focus) {
      kbBack.focus();
    }
    kbBack = null;
  };
  var kbOpen = function () {
    if (!kbPanel) {
      return;
    }
    var has = { grid: !!kb.grid, list: kbRows().length > 0, 'new': !!kbPanel.querySelector('a[data-key-new]'), pdf: !!document.querySelector('a[data-key-print]') };
    // A grid that names its keys (a delivery's, docs/decisions.md GW2) shows only those of the Lines group.
    var own = kb.grid && kb.grid.keys ? kb.grid.keys : null;
    each(kbPanel.querySelectorAll('[data-kb-when]'), function (r) {
      var when = r.getAttribute('data-kb-when');
      r.hidden = !has[when] || (when === 'grid' && own !== null && own.indexOf(r.getAttribute('data-kb-key') || '') < 0);
    });
    each(kbPanel.querySelectorAll('[data-kb-group]'), function (g) { g.hidden = g.querySelector('.kb-row:not([hidden])') === null; });
    kbBack = document.activeElement;
    kbPanel.hidden = false;
    var close = kbPanel.querySelector('[data-kb-close]');
    if (close) {
      close.focus();
    }
  };
  if (kbPanel) {
    each(kbPanel.querySelectorAll('[data-kb-close]'), function (b) { b.addEventListener('click', kbShut); });
    kbPanel.addEventListener('click', function (ev) {
      if (ev.target === kbPanel) {
        kbShut(); // a press on the backdrop
      }
    });
    // Once a button; again after a save without reload draws the head again (its Keys (?): the Codex review of look-paper, round 1).
    var kbWire = function () {
      each(document.querySelectorAll('[data-kb-open]'), function (b) {
        if (!b.hasAttribute('data-kb-on')) {
          b.setAttribute('data-kb-on', '1');
          b.addEventListener('click', kbOpen);
        }
      });
    };
    kbWire();
    document.addEventListener('kg-swapped', kbWire);
  }
  // A list's rows (the orders, the invoices): Up / Down mark one (in sight), Enter opens it (its link: the unsaved-changes guard asks first).
  var kbMark = function (by) {
    var rows = kbRows();
    each(document.querySelectorAll('tr.kb-on'), function (tr) { tr.classList.remove('kb-on'); });
    kb.row = Math.max(0, Math.min(rows.length - 1, kb.row < 0 ? (by > 0 ? 0 : rows.length - 1) : kb.row + by));
    var tr = rows[kb.row].closest('tr');
    if (tr) {
      tr.classList.add('kb-on');
      if (tr.scrollIntoView) {
        tr.scrollIntoView({ block: 'nearest' });
      }
    }
  };
  var kbClick = function (sel) {
    var a = document.querySelector(sel);
    if (a) {
      a.click(); // a link pressed: the page's guard of unsaved changes asks first, as for a press with the mouse
    }
    return !!a;
  };
  var kbSearch = function () {
    var box = document.querySelector('main input[data-page-search]') || document.querySelector('main form.toolbar input[type="search"]') || document.getElementById('side-find');
    var fold = box && box.closest ? box.closest('details') : null;
    if (fold && !fold.open) {
      fold.open = true; // SX5: a folded search is opened first
    }
    if (box) {
      box.focus();
      if (box.select) {
        box.select();
      }
    }
    return !!box;
  };
  // The table of keys: the first whose test holds runs (its default action stopped), unless it answers false (not for it after all).
  var KEYS = [
    // Lines (the order's and the invoice's grid): only inside the lines, but Save, the undo and "+ Add new".
    { id: 'take', test: function (ev, t) {
      var b = kbBox(t);
      return b !== null && kbInGrid(t) && ev.key === 'Tab' && kbIs(ev, false, false, false) && (b.marked ? b.marked() : kb.grid.marked()) !== null;
    }, run: function (ev, t) {
      var b = kbBox(t);
      if (b.take) {
        b.take();
      } else {
        kb.grid.takeMarked();
      }
    } },
    { id: 'next', test: function (ev, t) { return kbCell(t) && ev.key === 'Enter' && kbIs(ev, false, false, false); }, run: function (ev, t) { kb.grid.step(t, 1); } },
    { id: 'updown', test: function (ev, t) { return kbCell(t) && (ev.key === 'ArrowUp' || ev.key === 'ArrowDown') && kbIs(ev, false, false, false); },
      run: function (ev, t) { return kb.grid.vertical(t, ev.key === 'ArrowDown' ? 1 : -1); } }, // false: the box's own (a delivery's selects, GW2)
    { id: 'new_line', test: function (ev, t) {
      return kbInGrid(t) && ((ev.key === 'Enter' && kbIs(ev, true, false, false)) || (ev.code === 'KeyN' && kbIs(ev, false, true, false))
        || (ev.key === 'Insert' && kbIs(ev, false, false, false)));
    }, run: function () { kb.grid.toEmpty(); } },
    { id: 'delete_line', test: function (ev, t) {
      return kbInGrid(t) && ((ev.key === 'Delete' && kbIs(ev, true, false, false)) || (kbMac && ev.key === 'Backspace' && kbIs(ev, true, false, false))
        || (ev.code === 'KeyR' && kbIs(ev, false, true, false)));
    }, run: function (ev, t) { return kb.grid.removeAt(t); } },
    { id: 'undo_line', test: function (ev, t) {
      return !!kb.grid && kb.grid.canUndo() && ((ev.code === 'KeyU' && kbIs(ev, false, true, false)) || (ev.code === 'KeyZ' && kbIs(ev, true, false, false) && !kbTyping(t)));
    }, run: function () { kb.grid.undo(); } },
    { id: 'fill_down', test: function (ev, t) { return kbInGrid(t) && ev.code === 'KeyD' && kbIs(ev, true, false, false); }, run: function (ev, t) { return kb.grid.fillDown(t); } },
    { id: 'add_new', test: function (ev, t) { return kbBox(t) !== null && ev.code === 'KeyC' && kbIs(ev, false, true, false); }, run: function (ev, t) { return kbBox(t).addNew(); } },
    { id: 'save', test: function (ev) { return !!kb.grid && ev.code === 'KeyS' && kbIs(ev, true, false, false); }, run: function () { kb.grid.save(); } },
    // (a grid whose boxes are not data-kg-cell names them itself, kb.grid.own: the quick adjustment's, AJ1)
    { id: 'esc', test: function (ev, t) { return ev.key === 'Escape' && (kbCell(t) || kbBox(t) !== null || (kbInGrid(t) && !!kb.grid.own && kb.grid.own(t))); },
      run: function (ev, t) { t.blur(); } },
    // Page: every page.
    { id: 'new_doc', test: function (ev) { return ev.code === 'KeyB' && kbIs(ev, true, false, false); }, run: function () { return kbClick('a[data-key-new]'); } },
    { id: 'search', test: function (ev, t) { return (ev.code === 'KeyG' && kbIs(ev, true, false, false)) || (ev.key === '/' && !ev.ctrlKey && !ev.metaKey && !ev.altKey && !kbTyping(t)); },
      run: function () { return kbSearch(); } },
    { id: 'pdf', test: function (ev) { return ev.code === 'KeyP' && kbIs(ev, true, false, false); }, run: function () { return kbClick('a[data-key-print]'); } }, // else the browser prints
    { id: 'help', test: function (ev, t) {
      return !!kbPanel && ((ev.key === '?' && !ev.ctrlKey && !ev.metaKey && !ev.altKey && !kbTyping(t)) || (ev.code === 'Slash' && kbIs(ev, true, false, false)));
    }, run: function () { kbOpen(); } },
    { id: 'rows', test: function (ev, t) { return (ev.key === 'ArrowUp' || ev.key === 'ArrowDown') && kbIs(ev, false, false, false) && !kbTyping(t) && kbRows().length > 0; },
      run: function (ev) { kbMark(ev.key === 'ArrowDown' ? 1 : -1); } },
    { id: 'open_row', test: function (ev, t) {
      return ev.key === 'Enter' && kbIs(ev, false, false, false) && kb.row >= 0 && !(t && t.closest && t.closest('a, button, input, select, textarea, summary'));
    }, run: function () {
      var rows = kbRows();
      if (!rows[kb.row]) {
        return false;
      }
      rows[kb.row].click();
      return true;
    } },
    // A label scanned with the cursor in no field: New take-out's scan box takes it (scan-take-out; docs/decisions.md SC4)
    { id: 'scan', test: function (ev, t) { return !!kb.scan && /^[a-z0-9#]$/i.test(ev.key) && !ev.ctrlKey && !ev.metaKey && !ev.altKey && kb.scan.free(t); }, run: function (ev) { kb.scan.take(ev.key); } },
  ];
  document.addEventListener('keydown', function (ev) {
    if (ev.defaultPrevented || ev.isComposing) {
      return; // the dropdown, or a box, took the key
    }
    var t = ev.target;
    if (kbPanel && !kbPanel.hidden) {
      if (ev.key === 'Escape') {
        ev.preventDefault();
        kbShut();
      }
      return; // nothing else while the panel is open
    }
    for (var i = 0; i < KEYS.length; i++) {
      if (KEYS[i].test(ev, t) && KEYS[i].run(ev, t) !== false) {
        ev.preventDefault();
        return;
      }
    }
  });

  // The order's two "+ Add new …" forms (PO on one page, docs/decisions.md PX5): each is a fold of the order's one form; without the script
  // its own header opens it. Here the header is hidden and the dropdown's last line opens it (openPanel), the first field focused, filled
  // with what the box held when it is empty; Enter in it presses its own button (never Add, the form's first button).
  var openPanel = function (panel, fill) {
    if (!panel) {
      return;
    }
    panel.open = true;
    if (fill) {
      fill(panel);
    }
    var first = panel.querySelector('input:not([type="hidden"]):not([type="checkbox"])');
    if (first) {
      first.focus();
    }
  };
  each(document.querySelectorAll('details[data-po-panel]'), function (panel) {
    var summary = panel.querySelector('summary');
    var button = panel.querySelector('button[name="action"]');
    if (summary) {
      summary.hidden = true;
    }
    panel.addEventListener('keydown', function (ev) {
      var t = ev.target;
      if (ev.key === 'Enter' && !ev.isComposing && button && t && t.tagName === 'INPUT' && t.type !== 'checkbox') {
        ev.preventDefault();
        button.click();
      }
    });
  });
  // A dropdown's last line (docs/decisions.md PX5): "+ Add new …" for a person who may add one (a choice: it opens that form), else the
  // line naming whom to ask (not a choice). The words come from the page (data-add, data-ask).
  var lastLine = function (box, list, n) {
    var add = box.getAttribute('data-add');
    var ask = box.getAttribute('data-ask');
    if (!add && !ask) {
      return;
    }
    var li = document.createElement('li');
    li.id = list.id + '-' + n;
    li.setAttribute('role', 'option');
    li.setAttribute('aria-selected', 'false');
    li.textContent = add || ask;
    if (add) {
      li.setAttribute('data-add', '1');
      li.className = 'sm-add';
    } else {
      li.setAttribute('aria-disabled', 'true');
      li.className = 'sm-ask';
    }
    list.appendChild(li);
  };
  var twoLines = function (li, name, meta) {
    each([['sm-opt-name', name], ['sm-opt-meta', meta]], function (p) {
      if (p[1] === '') {
        return;
      }
      var span = document.createElement('span');
      span.className = p[0];
      span.textContent = p[1];
      li.appendChild(span);
    });
  };

  // The order's supplier (PO on one page, docs/decisions.md PX6; the owner, 26 Oct 2026: "supplier choose option add new button in this
  // dropdown"): a plain select, which works so without the script. Here it becomes a box with the site's one dropdown: its options are the
  // list (the name, and on a second line a supplier not usable yet says so), the ones holding every word typed, then the last line. A
  // choice sets the select, which the form sends; leaving the box without one puts back the name of the supplier chosen. Enter in this box
  // never sends the order: it chooses the first supplier of the list, or opens it.
  each(document.querySelectorAll('select[data-po-supplier]'), function (select) {
    var panel = document.getElementById(select.getAttribute('data-panel') || '');
    var label = document.querySelector('label[for="' + select.id + '"]');
    var ask = select.parentNode.querySelector('.po-ask');
    var input = document.createElement('input');
    input.type = 'text';
    input.id = select.id + '-box';
    input.className = 'po-box';
    input.setAttribute('autocomplete', 'off');
    input.placeholder = select.getAttribute('data-placeholder') || '';
    var list = document.createElement('ul');
    list.id = select.id + '-list';
    list.className = 'sm-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', select.getAttribute('data-label') || '');
    list.hidden = true;
    var nameOf = function (o) { return o.getAttribute('data-name') || o.text; };
    var shown = function () {
      var o = select.options[select.selectedIndex];
      return o && o.value !== '' ? nameOf(o) : '';
    };
    input.value = shown();
    select.hidden = true;
    select.parentNode.insertBefore(input, select);
    select.parentNode.insertBefore(list, select);
    if (label) {
      label.htmlFor = input.id;
    }
    if (ask) {
      ask.hidden = true; // said as the list's last line
    }
    var options = function () { return list.querySelectorAll('li[role="option"]:not([aria-disabled="true"])'); };
    var draw = function () {
      var words = input.value === shown() ? [] : input.value.trim().toLowerCase().split(/\s+/);
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      var n = 0;
      each(select.options, function (o) {
        var name = nameOf(o);
        if (o.value === '' || words.some(function (w) { return w !== '' && name.toLowerCase().indexOf(w) < 0; })) {
          return;
        }
        var li = document.createElement('li');
        li.id = list.id + '-' + n++;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        li.setAttribute('data-value', o.value);
        twoLines(li, name, o.getAttribute('data-meta') || '');
        list.appendChild(li);
      });
      lastLine(select, list, n);
      c.mark(-1);
    };
    var cfg = {
      options: options,
      current: function () {
        var at = -1;
        each(options(), function (o, i) {
          if (o.getAttribute('data-value') === select.value) { at = i; }
        });
        return at;
      },
      choose: function (li) {
        if (kb.busy) {
          input.value = shown();
          return; // a save is on its way: the supplier stays as it was sent (the Codex re-check of 48dc75b, finding 4)
        }
        if (li.getAttribute('data-add') === '1') {
          var typed = input.value === shown() ? '' : input.value.trim();
          input.value = shown();
          openPanel(panel, function (p) {
            var name = p.querySelector('input[name="new_supplier_name"]');
            if (name && name.value === '' && typed !== '') { name.value = typed; }
          });
          return;
        }
        var value = li.getAttribute('data-value') || '';
        if (value !== select.value && select.value !== '' && hasLines() && select.getAttribute('data-change-ask')) {
          askChange(value);
          var chosen = Array.prototype.filter.call(select.options, function (x) { return x.value === value; })[0];
          input.value = chosen ? nameOf(chosen) : shown(); // the supplier asked about, until Keep puts the one chosen before back (S6)
          return;
        }
        set(value);
      },
      enter: function (ev, open) {
        ev.preventDefault(); // Enter in the supplier's box never sends the order
        if (!open) {
          draw();
          c.unshut();
          c.open();
          return;
        }
        var first = options()[0];
        if (first) {
          c.choose(first);
        }
      },
    };
    var set = function (value) {
      if (kb.busy) {
        input.value = shown();
        return; // a save is on its way: the supplier stays as it was sent (KG33, KG35)
      }
      select.value = value;
      input.value = shown();
      if (panel) {
        panel.open = false;
      }
      select.dispatchEvent(new window.Event('change', { bubbles: true }));
    };
    // Another supplier with lines on the page (docs/decisions.md KG30; the owner, 6 Nov 2026: "also in draft and new easily supplier
    // change option"): asked in the page, never a browser dialog, "Change supplier to X? Lines stay; prices come from X where it has them."
    // [Change] [Keep Y] (the words from the page). Change sets the box (the save moves the lines: the server's rule); Keep, Esc or a
    // press elsewhere leaves the supplier as it was.
    var asking = null;
    var shutAsk = function () {
      if (asking && asking.parentNode) {
        asking.parentNode.removeChild(asking);
      }
      asking = null;
    };
    var hasLines = function () {
      var f = select.form;
      return !!f && Array.prototype.some.call(f.querySelectorAll('tr[data-kg-row]:not([data-kg-charge])'), function (tr) { return !tr.hidden; });
    };
    var askChange = function (value) {
      shutAsk();
      var o = Array.prototype.filter.call(select.options, function (x) { return x.value === value; })[0];
      var name = o ? nameOf(o) : '';
      var box = document.createElement('div');
      box.className = 'kg-confirm';
      box.setAttribute('role', 'group');
      box.setAttribute('data-kg-confirm', '');
      var p = document.createElement('p');
      p.setAttribute('aria-live', 'polite');
      p.textContent = (select.getAttribute('data-change-ask') || '').replace('%s', name).replace('%s', name);
      var yes = document.createElement('button');
      yes.type = 'button';
      yes.className = 'btn sm primary';
      yes.setAttribute('data-kg-change', '');
      yes.textContent = select.getAttribute('data-change-yes') || '';
      var keep = document.createElement('button');
      keep.type = 'button';
      keep.className = 'btn ghost sm';
      keep.setAttribute('data-kg-keep', '');
      keep.textContent = (select.getAttribute('data-change-keep') || '').replace('%s', shown());
      yes.addEventListener('click', function () {
        if (kb.busy) {
          return; // a save is on its way: asked again after it (the Codex re-check of 54cf4cf, finding C)
        }
        shutAsk();
        set(value);
        input.focus();
      });
      keep.addEventListener('click', function () {
        shutAsk();
        input.value = shown();
        input.focus();
      });
      box.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
          ev.preventDefault();
          keep.click();
        }
      });
      box.appendChild(p);
      box.appendChild(yes);
      box.appendChild(keep);
      select.parentNode.insertBefore(box, select);
      asking = box;
      yes.focus();
    };
    var c = combo(input, list, cfg);
    draw();
    // Alt+C in the box (Tally's "create on the fly"): "+ Add new supplier" with what was typed, for who may add one.
    if (select.getAttribute('data-add')) {
      input.setAttribute('aria-keyshortcuts', 'Alt+C');
    }
    kb.boxes.push({ input: input, addNew: function () {
      var add = list.querySelector('li[data-add="1"]');
      if (!add) {
        return false;
      }
      c.choose(add);
      return true;
    } });
    input.addEventListener('focus', function () {
      draw();
      c.open();
    });
    input.addEventListener('input', function () {
      draw();
      c.unshut();
      c.open();
    });
    input.addEventListener('blur', function () {
      window.setTimeout(function () {
        if (document.activeElement !== input && !asking) {
          input.value = shown(); // no choice made: the box names the supplier chosen (while the question is asked, the one asked about)
        }
      }, 200);
    });
  });

  // What a save without reload says (docs/decisions.md KG24; a delivery's too, GW7): one line at the bottom of the screen, made once.
  // It goes as the layout's message after a change does (p.toast, further down: 8 s, a press on it at once, never under the mouse): the
  // staging look of 10 Nov 2026 found "Saved" still over the page's corner minutes later. Words that must be read stay: a refusal's (bad)
  // until a press on them or the next words, and "Saving" (stays) for as long as the save is on its way.
  var kgToastTimer = 0;
  var kgToastHeld = false; // the mouse is on it
  var kgToastFades = false; // the words on show are ones that go by themselves
  var kgToastWaits = false; // the words on show say a save is on its way ("Saving"): only its answer takes their place
  var kgToastGone = function () {
    var t = document.querySelector('p.toast[data-kg-toast]');
    if (t && !kgToastHeld) {
      t.classList.add('is-gone');
    }
  };
  var kgToast = function (text, bad, stays) {
    var t = document.querySelector('p.toast[data-kg-toast]');
    if (!t) {
      t = document.createElement('p');
      t.setAttribute('data-kg-toast', '1');
      document.body.appendChild(t);
      t.addEventListener('mouseenter', function () { kgToastHeld = true; });
      t.addEventListener('mouseleave', function () {
        kgToastHeld = false;
        if (kgToastFades) {
          window.clearTimeout(kgToastTimer);
          kgToastTimer = window.setTimeout(kgToastGone, 3000);
        }
      });
      t.addEventListener('click', function () {
        if (kgToastWaits) {
          return; // a press does not hide that the save is still on its way (Codex re-check 8)
        }
        kgToastHeld = false;
        window.clearTimeout(kgToastTimer);
        t.classList.add('is-gone');
      });
    }
    window.clearTimeout(kgToastTimer); // words said earlier never fade the newer ones
    t.className = bad ? 'toast error' : 'notice toast'; // (on show again: is-gone goes with the old class)
    t.setAttribute('role', bad ? 'alert' : 'status');
    t.textContent = text;
    kgToastWaits = !bad && !!stays;
    kgToastFades = !bad && !stays;
    if (kgToastFades) {
      kgToastTimer = window.setTimeout(kgToastGone, 8000);
    }
  };
  // An answer put in place names the tab as the page it is now (fragment() hands the answer's <title> over as data-kg-title): a new record's
  // first save turns the page into its draft, the address bar and the tab's name with it. An answer without a name changes nothing.
  var kgTitle = function (part) {
    var title = part.getAttribute('data-kg-title') || '';
    if (title !== '' && document.title !== title) {
      document.title = title;
    }
  };
  // While a save is on its way the form's boxes are read-only (and its lists, files and ticks switched off), so what the answer puts in place
  // is what was sent, never a later edit lost under it (the Codex review of 04421ad, finding 5): hold(true), then hold(false) with the answer.
  var kgHold = function (form) {
    var held = [];
    var disabledHere = [];
    return function (on) {
      kb.busy = on;
      if (on) {
        each(form.querySelectorAll('input, textarea, select'), function (el) {
          if (el.type === 'hidden') {
            return;
          }
          if (el.tagName === 'SELECT' || /^(file|checkbox|radio)$/.test(el.type || '')) {
            if (!el.disabled) {
              el.disabled = true;
              disabledHere.push(el);
            }
          } else if (!el.readOnly) {
            el.readOnly = true;
            held.push(el);
          }
        });
        form.setAttribute('aria-busy', 'true');
        return;
      }
      each(held, function (el) { el.readOnly = false; });
      each(disabledHere, function (el) { el.disabled = false; });
      held = [];
      disabledHere = [];
      form.removeAttribute('aria-busy');
    };
  };

  // Fetch items (docs/decisions.md RF10): what is ticked when the form is sent as a page of its own (someone else saved the document meanwhile, a save
  // that did not arrive) is there again on the page that comes back, for this tab only. Read and thrown away on whatever page comes next.
  var FETCH_KEEP = 'cw-fetch-kept';
  var fetchKept = null;
  try {
    fetchKept = JSON.parse(window.sessionStorage.getItem(FETCH_KEEP) || 'null');
    window.sessionStorage.removeItem(FETCH_KEEP);
  } catch (e) {
    fetchKept = null;
  }

  // The lines of a document as a standard grid (docs/decisions.md KG1-KG26; the owner, 6 Nov 2026: "purchase invoice and sales invoice,
  // purchase order view style need to standard feel, need also key shortcut ...", "make ajax", "save all in ajax; row wise delete option and
  // proper validation", "each row within same place edit option", "keep style erpnext"): the order's and the supplier invoice's page, later
  // the sales invoice's, one engine for all (what each page has is in its data-kg-* attributes). It is started by the product box of the
  // grid's empty last line (box: that box and what it does; its dropdown is the site's one, combo()). With the script nothing of the lines
  // is ever posted until Save, and Save itself is sent without leaving the page:
  //  - a choice in the empty line (or a scan with Enter that the products route answers with one item) is a new line, filled in place from
  //    the page's row template (the item's name and CW number, its pack, 1, the supplier's price), with a short soft highlight; a scan keeps
  //    the cursor in the box for the next one (the same item scanned again: one pack more, as Add does), a choice puts it in the line's Qty;
  //  - every box of every line is edited in place, the item too: a line's item box is the site's one dropdown (its own list), and a saved
  //    line whose item is changed is sent as a new line that takes its place (`line`: its number; its remove field sent);
  //  - a line's x, its keys, or the lines ticked and "Delete" remove lines at once (they fade out; "Line 3 removed." with Undo); "+ Add row"
  //    goes to the empty line; "Fetch items" lists what to buy, to tick and add as lines (RF10); "+ Add new item" makes the item by the
  //    new-item route (PoAddNew::newItemLine: never the document) and adds it as a line;
  //  - each line's amount and the totals follow the boxes; the boxes are checked as the person leaves them and on Save (the server's own
  //    rules, said in the page's words; a rule the server does not have only warns, never stops);
  //  - Save (Ctrl+S) sends the form by the one fetch and puts the server's answer in place (the lines, the totals, the version, the
  //    messages; a new document's address); a refusal comes back the same way with every line kept and its words on its line; anything
  //    else changes nothing and says so, and the next Save is a plain post. Confirm and "make final" stay plain posts.
  // The site's keys (kb, KEYS) call into kb.grid. Every word comes from the page (data-kg-*, data-words, the template's labels).
  var docGrid = function (table, box) {
    var form = box.input.form;
    var body = table.tBodies[0];
    var empty = body ? body.querySelector('tr[data-kg-empty]') : null;
    var section = table.closest('section') || form;
    var tpl = section ? section.querySelector('template[data-kg-row]') : null;
    var field = form ? form.querySelector('input[data-kg-field]') : null;
    var undoLine = section ? section.querySelector('[data-kg-undo-line]') : null;
    var undoText = undoLine ? undoLine.querySelector('[data-kg-undo-text]') : null;
    var undoButton = undoLine ? undoLine.querySelector('button[data-kg-undo]') : null;
    if (!form || !body || !empty || !tpl || !tpl.content || !tpl.content.firstElementChild || !field || !undoLine || !undoText || !undoButton) {
      return null;
    }
    var word = function (name) { return table.getAttribute('data-kg-' + name) || ''; };
    var max = parseInt(word('max'), 10) || 0;
    var maxQty = parseInt(word('max-qty'), 10) || 1000000;
    var minQty = parseInt(word('min-qty'), 10) || 0;
    var removeName = word('remove');
    var rates = {};
    try {
      rates = JSON.parse(word('rates') || '{}') || {};
    } catch (e) {
      rates = {};
    }
    // The page's other parts, read when needed (a save puts the server's answer in their place).
    var q = function (sel) { return form.querySelector(sel) || document.querySelector(sel); };
    var supplier = function () { return document.getElementById('po-supplier'); };
    var paperLook = form.classList.contains('kg-paper'); // the order's paper (docs/decisions.md LP1, LP9)
    var motion = !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    // The lines on show, in order (a saved line removed is hidden until it is sent; a line fading out is gone already; not the empty line).
    var lines = function () {
      return Array.prototype.filter.call(body.querySelectorAll('tr[data-kg-row]'), function (tr) { return !tr.hidden && !tr.hasAttribute('data-kg-gone'); });
    };
    var boxesOf = function (tr) { return tr.querySelectorAll('input[data-kg-cell]'); };
    var cellIn = function (tr, cell) { return tr.querySelector('input[data-kg-cell="' + cell + '"]'); };
    var goTo = function (el) {
      if (!el) {
        return;
      }
      el.focus();
      if (el.select) {
        el.select();
      }
    };
    // Each box saved by itself (live.mode on; docs/decisions.md LS12): the block "live" saves the lines one by one (kb.live, while it runs
    // on this form); the grid then hands it each change instead of keeping it for Save, and the leave guard is the block's.
    var liveSave = function () { return !!kb.live && kb.live.on(form); };
    var dirty = function () {
      if (form.hasAttribute('data-unsaved') && !liveSave()) {
        form.setAttribute('data-dirty', '1');
      }
    };
    // Figures as the services read them: a whole number of packs (PoLinesFile::wholeNumber), a pack's price in pounds with 4 decimals at
    // most (SupplierItems::packPrice, as 1/10000 of a pound), an amount in pounds and pence (signed where the page allows it).
    var whole = function (v) {
      var m = /^([0-9]{1,12})(?:\.0+)?$/.exec(String(v).replace(/,/g, '').trim());
      return m ? parseInt(m[1], 10) : null;
    };
    var e4 = function (v) {
      var m = /^([0-9]{0,10})(?:\.([0-9]{1,4}))?$/.exec(String(v).replace(/[,£\s ]/g, ''));
      if (!m || (m[1] === '' && m[2] === undefined)) {
        return null;
      }
      return parseInt(m[1] || '0', 10) * 10000 + parseInt(((m[2] || '') + '0000').slice(0, 4), 10);
    };
    // The supplier's price of an order's line (CW-1301; docs/decisions.md SP7, SP8). No price: an empty box, or £0 (DocGrid::noPrice).
    var orders = (form.getAttribute('data-kg-editor') || '').indexOf('po:') === 0; // an invoice's prices are its paper's: as they were
    var noPrice = function (v) { return /^0*\.?0*$/.test(String(v).replace(/[,£\s]/g, '')); };
    var priceText = function (n) { return Math.floor(n / 10000) + '.' + ('000' + (n % 10000)).slice(-4).replace(/0{1,2}$/, ''); }; // PoMath::price
    // What CW put in a new line's price box: that price goes with its product and follows the items per pack only while the box still holds it (a
    // price the person typed stays). data-kg-offer-put: the box's text; data-kg-offer: the price of ONE unit exactly, a fraction of 1/10000 of a
    // pound ("100000/3"), as the server sends it with the choice (data-unit; none sent: the price over its own pack). A line drawn again after a
    // refusal says both (DocGrid::rows). A new line that says neither (copied from a line whose price is not CW's: Ctrl+D) has a typed price:
    // data-kg-copied, until a price is typed on the copy itself: the price came with the line above's product and goes with it (swap).
    var offer = function (tr, price, upp, unit) {
      var n = e4(price);
      tr.setAttribute('data-kg-offer', unit || (n ? n + '/' + (whole(upp || '1') || 1) : ''));
      tr.setAttribute('data-kg-offer-put', price);
      tr.kgHeld = null; // (supplierChanged)
    };
    var offered = function (tr, price) { return tr.hasAttribute('data-kg-offer') && price.value === tr.getAttribute('data-kg-offer-put'); };
    var repack = function (tr) { // a new line's items per pack typed: the price CW put in, for the new pack (as SupplierPrices::packE4: rounded once, half up)
      var price = cellIn(tr, 'price');
      var uppBox = cellIn(tr, 'upp');
      var one = /^([1-9][0-9]{0,15})\/([1-9][0-9]{0,5})$/.exec(tr.getAttribute('data-kg-offer') || '');
      var to = uppBox ? whole(uppBox.value) : null;
      if (!orders || !tr.hasAttribute('data-kg-new') || !price || !one || !to || !offered(tr, price)) {
        return;
      }
      var num = parseInt(one[1], 10);
      var den = parseInt(one[2], 10);
      var n = Math.floor((2 * num * to + den) / (2 * den));
      price.value = n > 0 && n <= 99999999999 ? priceText(n) : ''; // nothing, or more than an order's line can hold: no price
      tr.setAttribute('data-kg-offer-put', price.value);
    };
    var e2 = function (v, signed) {
      var m = /^(-?)([0-9]{1,10})(?:\.([0-9]{1,2}))?$/.exec(String(v).replace(/[,£\s ]/g, ''));
      if (!m || (m[1] === '-' && !signed)) {
        return null;
      }
      var n = parseInt(m[2], 10) * 100 + parseInt(((m[3] || '') + '00').slice(0, 2), 10);
      return m[1] === '-' ? -n : n;
    };
    // The paper's two figures on an invoice (net and VAT): a figure typed with more pence digits than a paper has (551.178, worked out on a
    // calculator) counts as its pennies, half-up, instead of being left out of the Total; the box shows the pennies when it is left (the
    // owner, 19 Nov 2026: "the vat is not getting updated properly"). The server still takes 2 decimals only (SupplierInvoices::money).
    var paperE2 = function (v) {
      var m = /^([0-9]{1,10})\.([0-9]{3,6})$/.exec(String(v).replace(/[,£\s ]/g, ''));
      if (!m) {
        return e2(v, false);
      }
      var n = parseInt(m[1], 10) * 100 + parseInt(m[2].slice(0, 2), 10) + (parseInt(m[2].charAt(2), 10) >= 5 ? 1 : 0);
      return n > 999999999999 ? null : n; // rounded past 9,999,999,999.99 (the server's 10 digits): not a figure (Codex review of 6fc60ef)
    };
    var money = function (n) {
      var a = Math.abs(n);
      return (n < 0 ? '-' : '') + '£' + Math.floor(a / 100).toLocaleString('en-GB') + '.' + ('0' + (a % 100)).slice(-2);
    };
    // A line's amount in pence (packs x a pack's price, half-up to the penny: PoMath::lineAmountE2), or null while a box is not a figure;
    // a charge with a price only is one pack of it; a charge typed as an amount is that amount; a line without boxes, its saved amount.
    var amountOf = function (tr) {
      if (!tr.querySelector('input[data-kg-cell="qty"], input[data-kg-cell="price"], input[data-kg-cell="amount"]')) {
        var stored = tr.getAttribute('data-kg-e2') || ''; // a line shown as it is saved (too many for the form): the server's amount
        return /^-?[0-9]{1,15}$/.test(stored) ? parseInt(stored, 10) : null;
      }
      var amount = cellIn(tr, 'amount');
      if (amount) {
        return e2(amount.value, true);
      }
      var qty = cellIn(tr, 'qty');
      var price = cellIn(tr, 'price');
      var packs = qty ? whole(qty.value) : (price ? 1 : null);
      var p = price ? e4(price.value) : null;
      if (packs === null || p === null || packs > maxQty) {
        return null;
      }
      return Math.floor((packs * p + 50) / 100);
    };
    var isNew = function (tr) { return tr.hasAttribute('data-kg-new') || tr.hasAttribute('data-kg-swap'); };
    // The VAT a new line and the delivery charge take: the supplier's own (its option, on a new order), else the page's.
    var newVat = function () {
      var s = supplier();
      var o = s && s.selectedIndex >= 0 ? s.options[s.selectedIndex] : null;
      var own = o ? o.getAttribute('data-vat') || '' : '';
      return own !== '' && rates[own] ? own : word('vat');
    };
    var rateOf = function (code) { return rates[code] ? e2(rates[code].rate, false) : null; };
    var totals = function () {
      var invoice = !!q('input[name="vat_total"]'); // the supplier invoice's page (its paper figures)
      var sum = 0;
      var count = 0;
      var units = 0;
      var groups = [];
      var vat = function (code, rate, amount) {
        if (rate === null || code === '') {
          return;
        }
        var g = null;
        each(groups, function (x) { if (x.code === code && x.rate === rate) { g = x; } });
        if (!g) {
          g = { code: code, rate: rate, net: 0, vat: 0 };
          groups.push(g);
        }
        g.net += amount;
        g.vat += Math.floor((amount * rate + 5000) / 10000); // PoMath::lineVatE2, a line at a time
      };
      each(lines(), function (tr) {
        var a = amountOf(tr);
        var shown = tr.querySelector('[data-kg-amount]');
        if (shown && tr.querySelector('input[data-kg-cell]')) {
          shown.textContent = a === null ? '' : money(a);
        }
        // A line without a price: its box marked, "Type the price" under it (SP7), until one is typed.
        var need = tr.querySelector('[data-kg-need]');
        var priceBox = need ? cellIn(tr, 'price') : null;
        if (priceBox) {
          var none = noPrice(priceBox.value);
          need.hidden = !none;
          need.parentNode.classList.toggle('kg-noprice', none);
        }
        count += 1;
        var qty = cellIn(tr, 'qty');
        var packs = qty ? whole(qty.value) : null;
        if (packs !== null && !tr.hasAttribute('data-kg-charge')) {
          var uppNow = tr.hasAttribute('data-kg-swap') ? null : cellIn(tr, 'upp'); // items per pack as typed (LP11)
          var perNow = uppNow ? whole(uppNow.value) : null;
          units += packs * (perNow !== null && perNow > 0 ? perNow : (parseInt(tr.getAttribute('data-kg-upp') || '1', 10) || 1));
        }
        // The paper's pack figures under the packs box (one look, docs/decisions.md LP4): "3 × box of 10 = 30" in the page's words, as typed;
        // an item not set up with the supplier: its items per pack as typed (its pack's words from data-kg-pack-of); single items: nothing.
        // The pack's price says its pack ("per box of 10", data-kg-per) as the item or its items per pack change (the Codex review, round 1).
        var unitsEl = qty ? tr.querySelector('[data-kg-units]') : null;
        var perEl = tr.querySelector('[data-kg-per]');
        if (unitsEl || perEl) {
          var uppBox = tr.hasAttribute('data-kg-swap') ? null : cellIn(tr, 'upp'); // an item changed in place: its own pack (round 2)
          var per = uppBox ? whole(uppBox.value) : (parseInt(tr.getAttribute('data-kg-upp') || '1', 10) || 1);
          var packOf = tr.getAttribute('data-kg-pack-of') || '';
          var packWords = uppBox && packOf !== '' && per !== null ? packOf.replace('%s', per.toLocaleString('en-GB')) : tr.getAttribute('data-pack') || '';
          var several = per !== null && per > 1 && packWords !== '';
          if (unitsEl) {
            unitsEl.textContent = packs !== null && several ? (unitsEl.getAttribute('data-words') || '')
              .replace('%s', packs.toLocaleString('en-GB')).replace('%s', packWords).replace('%s', (packs * per).toLocaleString('en-GB')) : '';
          }
          if (perEl) {
            perEl.textContent = several ? (perEl.getAttribute('data-words') || '').replace('%s', packWords) : '';
          }
        }
        // An invoice's lines carry no VAT code of their own: every line at the supplier's (newVat), as the server works it out (InvoiceOnePage).
        var atSupplier = isNew(tr) || invoice;
        var code = atSupplier ? newVat() : tr.getAttribute('data-kg-vat') || '';
        if (a !== null) {
          sum += a;
          vat(code, atSupplier ? rateOf(code) : e2(tr.getAttribute('data-kg-rate') || '', false), a);
        }
        // The paper's VAT words on the item's line ("VAT S") say the code the line is worked out with: a new one's (the supplier's) once its
        // item changed in place (the Codex review of look-paper, round 2).
        var vatEl = tr.querySelector('[data-kg-vat-code]');
        if (vatEl && isNew(tr)) {
          vatEl.textContent = code !== '' ? (vatEl.getAttribute('data-words') || '').replace('%s', code) : '';
        }
      });
      // The delivery typed: its own row of the taxes table (the demo the owner approved, KG31), at the supplier's VAT; in the grand total.
      var delivery = q('input[data-kg-delivery]');
      var charge = delivery ? e2(delivery.value, false) : null;
      var chargeVat = 0;
      if (delivery) {
        var dRate = rateOf(newVat());
        var dRow = delivery.closest('tr');
        var cellOf = function (k) { return dRow ? dRow.querySelector('[data-kg-delivery-' + k + ']') : null; };
        chargeVat = charge !== null && charge > 0 ? Math.floor((charge * dRate + 5000) / 10000) : 0;
        if (cellOf('rate')) {
          cellOf('rate').textContent = (dRate / 100).toFixed(2).replace(/0+$/, '').replace(/\.$/, '') + '%';
        }
        if (cellOf('vat')) {
          cellOf('vat').textContent = charge !== null && charge > 0 ? money(chargeVat) : '';
        }
        if (cellOf('total')) {
          cellOf('total').textContent = charge !== null && charge > 0 ? money(charge + chargeVat) : '';
        }
        if (dRow) {
          var dNo = dRow.querySelector('td.c-no');
          if (dNo) {
            dNo.textContent = String(groups.length + 1);
          }
        }
      }
      if (charge === null || charge <= 0) {
        charge = 0;
      }
      var put = function (key, text) {
        each(document.querySelectorAll('[data-kg-total="' + key + '"]'), function (el) {
          if (el.tagName === 'INPUT') {
            el.value = text;
          } else {
            el.textContent = text;
          }
        });
      };
      var countEl = document.querySelector('[data-kg-total="count"]');
      if (countEl) {
        countEl.textContent = (countEl.getAttribute(count === 1 ? 'data-one' : 'data-many') || '').replace('%s', count.toLocaleString('en-GB'))
          .replace('%s', units.toLocaleString('en-GB'));
      }
      put('units', units.toLocaleString('en-GB'));
      put('net', money(sum));
      put('sum', money(sum));
      var tax = 0;
      var rows = document.querySelector('[data-kg-vat-rows]');
      var seen = {};
      each(groups, function (g) { tax += g.vat; });
      var vatWords = function (g) {
        var key = seen[g.code] ? g.code + ' ' + (g.rate / 100).toFixed(2) + '%' : g.code;
        seen[g.code] = true;
        var label = key === g.code && rates[g.code] && rates[g.code].label ? rates[g.code].label
          : (g.rate / 100).toFixed(2).replace(/0+$/, '').replace(/\.$/, '') + '%';
        return (rows.getAttribute('data-words') || '').replace('%s', key).replace('%s', label);
      };
      if (rows && rows.tagName === 'DL') {
        // The paper's totals (one look, docs/decisions.md LP4): a row a VAT code (its words and its VAT, a dt and a dd), drawn again before the
        // delivery's row (data-kg-vat-end).
        var end = rows.querySelector('[data-kg-vat-end]');
        each(rows.querySelectorAll('[data-kg-vat-row]'), function (r) { rows.removeChild(r); });
        each(groups, function (g) {
          var row = document.createElement('div');
          row.className = 'kg-vat-row';
          row.setAttribute('data-kg-vat-row', '');
          var dt = document.createElement('dt');
          dt.textContent = vatWords(g);
          var dd = document.createElement('dd');
          dd.textContent = money(g.vat);
          row.appendChild(dt);
          row.appendChild(dd);
          rows.insertBefore(row, end);
        });
      } else if (rows) {
        // The taxes and charges table (ERPNext's): a row a VAT code (No., the code and its words, the rate, the net, the VAT, the total),
        // each cell named by its column's heading (a card on a phone).
        var heads = [];
        each(rows.parentNode.querySelectorAll('thead th'), function (th) { heads.push(th.textContent); });
        while (rows.firstChild) {
          rows.removeChild(rows.firstChild);
        }
        each(groups, function (g, i) {
          var tr = document.createElement('tr');
          each([String(i + 1), vatWords(g),
            (g.rate / 100).toFixed(2).replace(/0+$/, '').replace(/\.$/, '') + '%', money(g.net), money(g.vat), money(g.net + g.vat)], function (text, j) {
            var td = document.createElement(j === 1 ? 'th' : 'td');
            td.textContent = text;
            if (j !== 1) {
              td.className = j === 0 ? 'c-no' : 'num';
              td.setAttribute('data-label', heads[j] || '');
            }
            tr.appendChild(td);
          });
          rows.appendChild(tr);
        });
      }
      put('vat', money(tax + chargeVat));
      put('gross', money(sum + tax + charge + chargeVat));
      var paperNet = q('input[name="net_total"]');
      var paperVat = q('input[name="vat_total"]');
      // The paper's two boxes follow the lines while the person has not typed in them (data-kg-auto, or empty): the total without VAT =
      // the lines (and a charge being typed), the VAT = their VAT (the owner, 19 Nov 2026: the boxes did not get the values).
      var follow = function (box, n) {
        if (box && (box.hasAttribute('data-kg-auto') || (box.value.trim() === '' && !box.hasAttribute('data-kg-typed')))) {
          var text = n > 0 ? Math.floor(n / 100) + '.' + ('0' + (n % 100)).slice(-2) : '';
          if (box.value !== text) {
            box.value = text;
          }
          if (text !== '') {
            box.setAttribute('data-kg-auto', '1');
          } else {
            box.removeAttribute('data-kg-auto');
          }
        }
      };
      if (invoice) {
        follow(paperNet, sum + charge);
        follow(paperVat, tax + chargeVat);
      }
      if (paperNet || paperVat) { // the invoice: the paper's figures when typed, else the lines (InvoiceOnePage::editPage)
        var net = paperNet ? paperE2(paperNet.value) : null;
        var pv = paperVat ? paperE2(paperVat.value) : null;
        // Not typed: the lines (and a charge being typed) and the VAT worked out from them (the owner, 19 Nov 2026: the VAT was not shown).
        put('total', money((net === null ? sum + charge : net) + (pv === null ? tax + chargeVat : pv)));
      }
    };
    var renumber = function () {
      var all = lines();
      each(all, function (tr, i) {
        var no = tr.querySelector('[data-kg-no]');
        if (no) {
          var t = no.querySelector('input[data-kg-tick]');
          no.textContent = String(i + 1); // the number; the line's tick (in the same cell) put back before it, as it was
          if (t) {
            no.insertBefore(t, no.firstChild);
          }
        }
      });
      var last = empty.querySelector('[data-kg-no]');
      if (last) {
        last.textContent = String(all.length + 1);
      }
      fetchItems.look(); // what is on the document already
    };
    var fetchItems = { look: function () {}, waits: function () { return false; }, keep: function () {}, again: function () {} }; // "Fetch items" (below), once it is there
    // The lines removed last (one removal, or the lines ticked), until the next removal or a save: Undo puts them back where they were.
    var undo = null;
    var hideUndo = function () {
      undoLine.hidden = true;
      undoText.textContent = '';
    };
    var removable = function (tr) {
      return !!tr && tr !== empty && tr.hasAttribute('data-kg-row') && !tr.hidden && (tr.hasAttribute('data-kg-new') || tr.querySelector('[data-kg-x]') !== null);
    };
    // A line out of the lines at once (the numbers, the totals), faded out, then gone: a new line from the page, a saved one hidden with its
    // remove field sent with the form (the server leaves it out without reading it).
    var takeOut = function (tr) {
      var u = { tr: tr, before: tr.nextSibling, flag: null, timer: 0, off: [] };
      tr.setAttribute('data-kg-gone', '1');
      if (!tr.hasAttribute('data-kg-new')) {
        var no = tr.getAttribute('data-kg-line') || '';
        // Its boxes are not sent, only its remove field: a long document's removals stay inside PHP's max_input_vars (the Codex review,
        // finding 10); Undo sends them again.
        u.off = offBoxes(tr);
        var flag = tr.querySelector('input[data-kg-flag]');
        if (!flag && removeName !== '' && /^[1-9][0-9]*$/.test(no)) {
          flag = document.createElement('input');
          flag.type = 'hidden';
          flag.name = removeName.replace('%d', no);
          flag.value = '1';
          flag.setAttribute('data-kg-flag', '1');
          tr.appendChild(flag);
          u.flag = flag;
        }
      }
      var end = function () {
        u.timer = 0;
        tr.removeAttribute('data-kg-gone');
        if (tr.hasAttribute('data-kg-new')) {
          if (tr.parentNode) {
            tr.parentNode.removeChild(tr);
          }
        } else {
          tr.hidden = true;
        }
        tr.classList.remove('kg-fade');
      };
      if (motion) {
        tr.classList.add('kg-fade');
        u.timer = window.setTimeout(end, 180);
      } else {
        end();
      }
      return u;
    };
    // A removed saved line's named boxes switched off (not sent), all but a remove field; a list of them, to switch on again.
    var offBoxes = function (tr) {
      var off = [];
      each(tr.querySelectorAll('input[name], select[name], textarea[name]'), function (el) {
        if (!el.disabled && !el.hasAttribute('data-kg-flag') && !(removeName !== '' && el.name === removeName.replace('%d', tr.getAttribute('data-kg-line') || ''))) {
          el.disabled = true;
          off.push(el);
        }
      });
      return off;
    };
    var putBack = function (u) {
      if (u.timer) {
        window.clearTimeout(u.timer);
      }
      u.tr.removeAttribute('data-kg-gone');
      u.tr.classList.remove('kg-fade');
      if (u.flag && u.flag.parentNode) {
        u.flag.parentNode.removeChild(u.flag);
      }
      each(u.off || [], function (el) { el.disabled = false; });
      if (!u.tr.parentNode) {
        body.insertBefore(u.tr, u.before && u.before.parentNode === body ? u.before : empty);
      }
      u.tr.hidden = false;
    };
    var removeLines = function (trs, cell) {
      if (sending) {
        return; // a save is on its way (hold)
      }
      var all = lines();
      // Saved by itself: a new line whose add went waits for its answer (it may be on the draft already: the Codex verify of be061fd, 3).
      var gone = trs.filter(removable).filter(function (tr) { return !liveSave() || !kb.live.removable || kb.live.removable(tr); });
      if (gone.length === 0) {
        return;
      }
      var at = all.indexOf(gone[0]);
      var next = null;
      for (var i = all.indexOf(gone[gone.length - 1]) + 1; i < all.length && next === null; i++) {
        next = gone.indexOf(all[i]) < 0 ? all[i] : null;
      }
      if (undo) {
        each(undo.items, function (u) { if (u.timer) { window.clearTimeout(u.timer); } }); // the earlier removal stays done
      }
      undo = { items: gone.map(takeOut) };
      if (liveSave()) {
        kb.live.removed(gone); // sent at once, one line at a time (LS8: Undo puts my own removed lines back)
      }
      undoText.textContent = gone.length === 1 ? word('removed').replace('%s', String(at + 1)) : word('removed-many').replace('%s', String(gone.length));
      undoLine.hidden = false;
      dirty();
      renumber();
      totals();
      twice(); // the line left behind no longer says that its item is on the removed one
      tick();
      goTo(next ? (cellIn(next, cell) || boxesOf(next)[0] || box.input) : box.input);
    };
    undoButton.addEventListener('click', function () {
      if (!undo || sending) {
        return; // nothing to put back, or a save on its way (hold)
      }
      var u = undo;
      undo = null;
      if (u.from && pricesFrom() && pricesFrom().value === '') {
        pricesFrom().value = u.from;
      }
      // Saved by itself: a removal already sent comes back from the server (my own line, a new id); one not sent yet is put back here.
      each(liveSave() ? kb.live.undo(u.items.map(function (x) { return x.tr; })).map(function (tr) {
        return u.items.filter(function (x) { return x.tr === tr; })[0];
      }) : u.items, function (x) {
        putBack(x);
        if (liveSave()) {
          kb.live.changed(x.tr); // typed there and held while it was out: saved now
        }
      });
      hideUndo();
      renumber();
      totals();
      twice(); // the same item on two lines said again (S4)
      goTo(boxesOf(u.items[0].tr)[0] || box.input);
    });
    // The lines ticked (ERPNext's way of taking out several at once): the head's box ticks every line, "Delete" shows while any is ticked.
    var tickAll = table.querySelector('input[data-kg-tick-all]');
    var tickDelete = section.querySelector('button[data-kg-delete]');
    var ticked = function () { return lines().filter(function (tr) { var t = tr.querySelector('input[data-kg-tick]'); return !!t && t.checked; }); };
    var tick = function () {
      var n = ticked().length;
      if (tickDelete) {
        tickDelete.hidden = n === 0;
        tickDelete.textContent = (n === 1 ? word('delete-one') : word('delete-many')).replace('%s', String(n));
      }
      if (tickAll) {
        tickAll.checked = n > 0 && n === lines().filter(removable).length;
      }
    };
    if (tickAll) {
      tickAll.addEventListener('change', function () {
        each(lines(), function (tr) {
          var t = tr.querySelector('input[data-kg-tick]');
          if (t && removable(tr)) {
            t.checked = tickAll.checked;
          }
        });
        tick();
      });
    }
    if (tickDelete) {
      tickDelete.addEventListener('click', function () { removeLines(ticked(), 'qty'); });
    }
    // A line as the page knows it, to copy (Ctrl+D) or to compare (the same item twice): its item (data-si / data-sku / data-u and its
    // words, data-name...) and its figures. now: its items per pack as its box says them (null: the box holds no whole number). price and
    // unit only while a new line's price box still holds what CW put there (a copy's is CW's too then; any other is a typed one: SP8).
    var itemOf = function (tr) {
      if (!tr || tr.getAttribute('data-name') === null || tr.hasAttribute('data-kg-charge')) {
        return null;
      }
      var qty = cellIn(tr, 'qty');
      var price = cellIn(tr, 'price');
      var ours = !!price && tr.hasAttribute('data-kg-new') && offered(tr, price);
      return { now: packNow(tr), price: ours ? price.value : undefined, unit: ours ? tr.getAttribute('data-kg-offer') : undefined,
        si: tr.getAttribute('data-si') || '', sku: tr.getAttribute('data-sku') || '', u: tr.getAttribute('data-u') || '',
        upp: tr.getAttribute('data-kg-upp') || '1', name: tr.getAttribute('data-name') || '', code: tr.getAttribute('data-code') || '',
        pack: tr.getAttribute('data-pack') || '', their: tr.getAttribute('data-their') || '', q: qty ? qty.value : '1', p: price ? price.value : '',
        stock: tr.getAttribute('data-stock') || '', coming: tr.getAttribute('data-coming') || '' };
    };
    // A line's items per pack: as typed in its box, where it has one (none typed, or no whole number the server takes: null), else its item's.
    var MAX_UPP = 100000; // PoMath::MAX_UNITS_PER_PACK
    var packNow = function (tr) {
      var upp = cellIn(tr, 'upp');
      var n = whole(upp ? upp.value : tr.getAttribute('data-kg-upp') || '1');
      return n !== null && n >= 1 && n <= MAX_UPP ? n : null;
    };
    // A saved line of an order with its items per pack typed and its price not, since both were stored: the price in its box is for the pack it had, the
    // server works it out with the save (SP8).
    var oldPackPrice = function (tr) {
      var upp = cellIn(tr, 'upp');
      var price = cellIn(tr, 'price');
      if (!orders || tr.hasAttribute('data-kg-new') || !upp || !price) {
        return false;
      }
      return liveSave() ? kb.live.oldPackPrice(tr, price) : upp.value.trim() !== upp.defaultValue && price.value.trim() === price.defaultValue;
    };
    // The choice is the product and the pack the line has already. (A saved invoice line names its item alone, the choice maybe the supplier's
    // pack of it: told by its CW code then.)
    var hasIt = function (tr, li) {
      var a = function (name) { return li.getAttribute(name) || ''; };
      var it = itemOf(tr);
      if (!it || whole(a('data-upp') || '1') !== it.now) {
        return false;
      }
      if (it.si === '' && a('data-si') !== '') {
        return !orders && !isNew(tr) && it.code !== '' && a('data-code') === it.code;
      }
      return it.si !== '' ? a('data-si') === it.si : a('data-sku') === it.sku;
    };
    var sameItem = function (a, b) { return !!a && !!b && (a.si !== '' ? a.si === b.si : (b.si === '' && a.sku === b.sku && (a.u || '1') === (b.u || '1'))); };
    // A line's item, put in its row: its attributes (what the server is sent) and its words (what the person sees: the item box, the CW code,
    // their code, the pack).
    var fill = function (tr, it) {
      tr.setAttribute('data-si', it.si);
      tr.setAttribute('data-sku', it.si !== '' ? '' : it.sku);
      tr.setAttribute('data-u', it.si !== '' ? '' : it.u);
      tr.setAttribute('data-kg-upp', it.upp || '1');
      each(['name', 'code', 'pack', 'their'], function (k) { tr.setAttribute('data-' + k, it[k]); });
      // A line of Fetch items keeps the pack its list showed and the units it suggested (RF11); another item chosen on it is no line of the list.
      each(['fetched', 'suggested'], function (k) {
        if (it[k] === undefined) {
          tr.removeAttribute('data-kg-' + k);
        } else {
          tr.setAttribute('data-kg-' + k, it[k]);
        }
      });
      // A new line's items per pack on the paper (LP11): shown at once for an item not set up with the supplier (its box one of the line's,
      // the item's figure in it, sent as the line's `u`); out of sight and out of the keys' boxes for a supplier's pack.
      var uppLine = tr.querySelector('[data-kg-upp-line]');
      if (uppLine) {
        var uppIn = uppLine.querySelector('input');
        uppLine.hidden = it.si !== '';
        if (uppIn && it.si === '') {
          uppIn.setAttribute('data-kg-cell', 'upp');
          uppIn.value = it.upp || '1';
        } else if (uppIn) {
          uppIn.removeAttribute('data-kg-cell');
        }
      }
      var item = cellIn(tr, 'item');
      if (item) {
        item.value = it.name;
        if (paperLook) {
          item.title = it.name; // a name too long for its box ends with "…" on the paper: the whole name on hover (LP9)
        }
      }
      var put = function (sel, text) {
        var el = tr.querySelector(sel);
        if (el) {
          el.textContent = text;
        }
        return el;
      };
      put('[data-kg-name]', it.name);
      put('[data-kg-code]', it.code);
      var their = put('[data-kg-their]', it.their);
      put('[data-kg-pack]', it.pack + (!their && it.their !== '' ? ' · ' + it.their : ''));
      // The item's current stock (KG34), from the choice (the products route's data-stock / data-coming); a save's answer draws the
      // server's figures in its place.
      var stockCell = tr.querySelector('[data-kg-stock]');
      if (stockCell && it.stock !== undefined) {
        tr.setAttribute('data-stock', it.stock || '');
        tr.setAttribute('data-coming', it.coming || '');
        while (stockCell.firstChild) {
          stockCell.removeChild(stockCell.firstChild);
        }
        var whole = function (v) { return /^-?[0-9]+$/.test(v || '') ? parseInt(v, 10) : null; };
        var onHand = whole(it.stock);
        var coming = whole(it.coming);
        if (onHand !== null) {
          stockCell.appendChild(document.createTextNode(onHand.toLocaleString('en-GB')));
          if (coming !== null && coming > 0) {
            var sub = document.createElement('span');
            sub.className = 'o-sub kg-coming';
            sub.textContent = word('coming').replace('%s', coming.toLocaleString('en-GB'));
            stockCell.appendChild(sub);
          }
        }
      }
    };
    // A line's item box (every box of every line is edited in place, KG22): the item's name in the site's one dropdown, its own list asked
    // of the products route as the empty line's is; a choice is the line's item (a saved line: replaced by a new line in its place, sent
    // with its remove field); "+ Add new item" opens that form for this line. Made when the box is first used. Enter with nothing marked
    // chooses the one item the words name, asked at once when the answer is not there yet (a scanner's Enter comes before the 300 ms), as in
    // the empty line's box; several: the list, the cursor stays; none: said under the box; the line's own name unchanged: on to its next box.
    var made = 0;
    var itemBox = function (tr, input) {
      var list = document.createElement('ul');
      list.className = 'sm-list';
      list.id = 'kg-item-list-' + (++made);
      list.setAttribute('role', 'listbox');
      list.setAttribute('aria-label', box.list.getAttribute('aria-label') || '');
      list.hidden = true;
      var timer = 0;
      var turn = 0;
      var asked = null; // the question on its way
      var answered = null; // the question the choices on show answer (its supplier in it: another supplier's are never offered)
      var waiting = false; // Enter came before the answer
      var options = function () { return list.querySelectorAll('li[role="option"]:not([aria-disabled="true"])'); };
      var c = null;
      var draw = function (from) {
        while (list.firstChild) {
          list.removeChild(list.firstChild);
        }
        var n = 0;
        each(from, function (o) {
          var li = document.createElement('li');
          li.id = list.id + '-' + n++;
          li.setAttribute('role', 'option');
          li.setAttribute('aria-selected', 'false');
          each(['data-label', 'data-si', 'data-sku', 'data-name', 'data-code', 'data-pack', 'data-upp', 'data-their', 'data-price', 'data-unit', 'data-stock', 'data-coming'], function (name) {
            li.setAttribute(name, o.getAttribute(name) || '');
          });
          var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
          twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
          list.appendChild(li);
        });
        lastLine(box.input, list, n);
        c.mark(-1);
      };
      var enter = function () { // the answer is there: the one item found is the line's; several or none: the list, the cursor stays
        var found = list.querySelectorAll('li[role="option"][data-label]');
        if (found.length === 1) {
          c.choose(found[0]);
          return;
        }
        c.unshut();
        c.open();
        if (found.length === 0) {
          check(tr);
        }
      };
      var load = function (v) {
        var k = box.keyFor(v);
        if (k === asked) {
          return;
        }
        asked = k;
        var mine = ++turn;
        var end = function (node) {
          if (mine !== turn) {
            return;
          }
          var enterNow = waiting && document.activeElement === input; // gone to another box meanwhile: only the list is drawn
          asked = null;
          waiting = false;
          answered = node && k === box.keyFor(v) ? k : null;
          draw(answered !== null ? node.querySelectorAll('ul[data-po-choices] > li[data-label]') : []);
          if (enterNow) {
            enter();
          } else if (node) {
            c.open();
          }
        };
        fragment(box.base + k, '[data-po-fragment]').then(end, function () { end(null); });
      };
      c = combo(input, list, {
        options: options,
        choose: function (li) {
          if (li.getAttribute('data-add') === '1') {
            newItem.open(input.value.trim(), tr);
            return;
          }
          swap(tr, li);
        },
        enter: function (ev) {
          ev.preventDefault(); // Enter in a line's item box never sends the form
          var v = input.value.trim();
          if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.shiftKey || v.length < 2 || named(tr)) {
            goTo(step(input, 1)); // nothing to choose: on to the line's next box
            return;
          }
          if (answered === box.keyFor(v)) {
            enter();
            return;
          }
          waiting = true;
          window.clearTimeout(timer);
          load(v);
        },
      });
      input.addEventListener('focus', function () {
        if (answered !== null && answered !== box.keyFor(input.value.trim())) {
          answered = null;
          draw([]); // the supplier changed since (or the box was filled again): what it showed was for another question
        }
      });
      // The keys' layer knows this box as it knows the empty line's (the Codex review of 04421ad, finding 11): Tab takes its marked choice,
      // Alt+C is "+ Add new item" with what was typed, for who may add one.
      var markedHere = function () { return list.hidden ? null : list.querySelector('li[aria-selected="true"]'); };
      kb.boxes.push({ input: input, marked: markedHere, take: function () { var m = markedHere(); if (m) { c.choose(m); } },
        addNew: function () {
          if (!box.input.getAttribute('data-add')) {
            return false;
          }
          newItem.open(input.value.trim(), tr);
          return true;
        } });
      input.addEventListener('input', function () {
        window.clearTimeout(timer);
        turn++;
        asked = null;
        answered = null;
        waiting = false;
        c.unshut();
        draw([]);
        var v = input.value.trim();
        if (v.length < 2) {
          return;
        }
        timer = window.setTimeout(function () { load(v); }, 300);
      });
    };
    // A line's item box holds the line's own item: its name (spaces told alike). Emptied, it has its name again: a line always has an item.
    var words = function (s) { return String(s).replace(/\s+/g, ' ').trim(); };
    var named = function (tr) {
      var item = cellIn(tr, 'item');
      var name = tr.getAttribute('data-name') || '';
      if (item && item.value.trim() === '') {
        item.value = name;
      }
      return !item || words(item.value) === words(name);
    };
    // The row of a saved line whose item changed: sent as a new line with its number (it takes its place).
    var swapped = function (tr) {
      tr.setAttribute('data-kg-swap', '1');
      var no = tr.getAttribute('data-kg-line') || '';
      if (!tr.querySelector('input[data-kg-flag]') && removeName !== '' && /^[1-9][0-9]*$/.test(no)) {
        var flag = document.createElement('input');
        flag.type = 'hidden';
        flag.name = removeName.replace('%d', no);
        flag.value = '1';
        flag.setAttribute('data-kg-flag', '1');
        tr.appendChild(flag);
      }
    };
    // Another item in the row: a new line's is replaced, a saved line's changed in its place.
    var become = function (tr, it) {
      fill(tr, it);
      if (!tr.hasAttribute('data-kg-new')) {
        // The old item's "items per pack" box no longer says anything about this line (its pack is the new item's): out of sight and out of
        // the grid's boxes (the keys never stop on it), as the saved line it belonged to goes on the save (the Codex review of look-paper,
        // rounds 2 and 3).
        var oldUpp = cellIn(tr, 'upp');
        if (oldUpp) {
          (oldUpp.closest('label') || oldUpp).hidden = true;
          oldUpp.removeAttribute('data-kg-cell');
        }
        swapped(tr);
      }
    };
    // A line as the row shows it now (its item, its boxes, whose its price is), and the row made to show it again (the block "live": a product
    // chosen on it and not saved).
    var MARKS = ['data-kg-offer', 'data-kg-offer-put', 'data-kg-copied'];
    var faceOf = function (tr) {
      var upp = cellIn(tr, 'upp');
      return { it: itemOf(tr), upp: upp ? upp.value : null, marks: MARKS.map(function (k) { return tr.getAttribute(k); }) };
    };
    var showFace = function (tr, face) {
      become(tr, face.it);
      each([['upp', face.upp], ['qty', face.it.q], ['price', face.it.p]], function (kv) {
        var box = cellIn(tr, kv[0]);
        if (box && kv[1] !== null) {
          box.value = kv[1];
        }
      });
      each(MARKS, function (k, i) {
        if (face.marks[i] === null) {
          tr.removeAttribute(k);
        } else {
          tr.setAttribute(k, face.marks[i]);
        }
      });
      check(tr);
      totals();
      twice();
      fetchItems.look(); // another product on the line than the panel knows
    };
    // A line's item changed in place: a new line's is replaced; a saved line is sent as a new line with its number (it takes its place).
    // $filling: its boxes are filled after it (Ctrl+D), which then tells the panel of Fetch items.
    var swap = function (tr, li, filling) {
      if (sending) {
        return; // a save is on its way (hold)
      }
      if (hasIt(tr, li)) { // its own product and pack chosen again: nothing changes (the price stays, nothing is sent), its name back in the box
        cellIn(tr, 'item').value = tr.getAttribute('data-name');
        check(tr);
        twice();
        goTo(cellIn(tr, 'qty') || cellIn(tr, 'price'));
        return;
      }
      if (liveSave()) {
        kb.live.choosing(tr); // what is typed on it for the product it has goes first
      }
      var a = function (name) { return li.getAttribute(name) || ''; };
      become(tr, { si: a('data-si'), sku: a('data-sku'), u: a('data-upp'), upp: a('data-upp') || '1', name: a('data-name') || a('data-label'), code: a('data-code'),
        pack: a('data-pack'), their: a('data-their'), stock: a('data-stock'), coming: a('data-coming') }); // its stock too (KG34, KG35)
      // The new product's price. An order's line never keeps the old one's (SP8): the box is emptied when the new product has none, unless it is
      // a line not saved yet whose price the person typed on it (one that came with a copy goes; so does any while each box is saved by itself:
      // LS12).
      var price = cellIn(tr, 'price');
      var given = a('data-price');
      if (price && given !== '') {
        price.value = given;
      } else if (price && orders && (!tr.hasAttribute('data-kg-new') || tr.hasAttribute('data-kg-replace') || offered(tr, price) || tr.hasAttribute('data-kg-copied')
        || liveSave())) {
        price.value = '';
      }
      tr.removeAttribute('data-kg-copied');
      if (orders && tr.hasAttribute('data-kg-new')) {
        offer(tr, given, a('data-upp'), a('data-unit'));
      }
      flash(tr);
      dirty();
      totals();
      check(tr);
      if (liveSave()) {
        kb.live.product(tr); // the line's product changed in place (or a new line's before it is added): saved by itself
      }
      if (!filling) {
        fetchItems.look(); // the product is on the document now, the one before it is not
      }
      goTo(cellIn(tr, 'qty') || price);
    };
    var flash = function (tr) {
      tr.classList.remove('kg-flash');
      if (motion) {
        tr.classList.add('kg-flash'); // a short soft highlight (app.css)
      }
    };
    // A line's own parts: its x removes it in place (without the script it is a submit: a save without that line), its tick box, its item box.
    var wire = function (tr) {
      if (tr.hasAttribute('data-kg-wired')) {
        return;
      }
      tr.setAttribute('data-kg-wired', '1');
      var x = tr.querySelector('[data-kg-x]');
      if (x) {
        x.tabIndex = -1; // Tab goes box to box; the x is a click (or Ctrl+Delete)
        x.addEventListener('click', function (ev) {
          ev.preventDefault();
          removeLines([tr], 'qty');
        });
      }
      var noCell = tr.querySelector('td.c-no');
      if (noCell && removable(tr) && !tr.querySelector('input[data-kg-tick]')) {
        var t = document.createElement('input');
        t.type = 'checkbox';
        t.className = 'kg-tick';
        t.tabIndex = -1;
        t.setAttribute('data-kg-tick', '1');
        t.setAttribute('aria-label', word('tick').replace('%s', noCell.textContent));
        t.addEventListener('change', tick);
        noCell.insertBefore(t, noCell.firstChild);
      }
      // The item, edited in place: the name becomes the item box; the item's page stays a link on its CW code.
      var name = tr.querySelector('.kg-name');
      if (name && removable(tr) && !tr.hasAttribute('data-kg-charge') && !cellIn(tr, 'item')) {
        var input = document.createElement('input');
        input.type = 'text';
        input.className = 'kg-item';
        input.value = tr.getAttribute('data-name') || name.textContent;
        input.setAttribute('autocomplete', 'off');
        input.setAttribute('data-kg-cell', 'item');
        input.setAttribute('aria-label', word('item-label'));
        input.setAttribute('aria-keyshortcuts', 'Control+D Alt+C');
        if (paperLook) {
          input.title = input.value; // the whole name on hover when the box ends it with "…" (LP9)
        }
        var href = name.getAttribute('href');
        var code = tr.querySelector('.kg-code');
        if (href && code && code.tagName !== 'A') {
          var a = document.createElement('a');
          a.className = 'kg-code';
          a.href = href;
          a.tabIndex = -1;
          a.title = word('open');
          a.setAttribute('data-kg-code', '');
          a.textContent = code.textContent;
          code.parentNode.replaceChild(a, code);
        }
        name.parentNode.replaceChild(input, name);
        input.addEventListener('focus', function made1() {
          input.removeEventListener('focus', made1);
          itemBox(tr, input);
        });
      }
    };
    each(body.querySelectorAll('tr[data-kg-row]'), wire);
    table.addEventListener('input', function (ev) {
      if (ev.target && ev.target.hasAttribute && ev.target.hasAttribute('data-kg-cell')) {
        if (ev.target.getAttribute('data-kg-cell') === 'upp') {
          repack(ev.target.closest('tr'));
        }
        if (ev.target.getAttribute('data-kg-cell') === 'price') {
          ev.target.closest('tr').removeAttribute('data-kg-copied');
        }
        totals();
      }
    });
    form.addEventListener('input', function (ev) {
      var t = ev.target;
      if (t && (t.name === 'net_total' || t.name === 'vat_total')) {
        t.removeAttribute('data-kg-auto'); // typed by the person: the paper's figure, no longer the lines' (emptied too: it stays empty)
        t.setAttribute('data-kg-typed', '1');
      }
      if (t && (t.hasAttribute('data-kg-delivery') || t.name === 'net_total' || t.name === 'vat_total')) {
        totals();
      }
    });
    // A paper figure always shows 2 decimals once its box is left (the owner, 19 Nov 2026: "decimal always 2"): 551 -> 551.00, 551.1 -> 551.10,
    // 551.178 -> 551.18 (paperE2, half-up), "£2,755.89" -> 2755.89. What is saved is what the Total counted. A box that is not a figure stays.
    var paperTidy = function (t) {
      if (t && (t.name === 'net_total' || t.name === 'vat_total') && String(t.value).trim() !== '') {
        var n = paperE2(t.value);
        if (n !== null) {
          t.value = Math.floor(n / 100) + '.' + ('0' + (n % 100)).slice(-2);
          return true;
        }
      }
      return false;
    };
    form.addEventListener('change', function (ev) {
      if (paperTidy(ev.target)) {
        totals();
      }
    });
    // Also on every send (Cmd+S or a button while the cursor is still in the box, so no change fired: the Codex review of 6fc60ef): this
    // listener comes before the grid's own submit listener, which reads the form after it.
    form.addEventListener('submit', function () {
      paperTidy(form.querySelector('input[name="net_total"]'));
      paperTidy(form.querySelector('input[name="vat_total"]'));
    });
    // Another supplier on a new order: a price CW put in is the supplier's before, and the server cannot know that (nothing is saved yet). The
    // new lines of a product alone are emptied of it, those Undo can put back too, and the server fills in the new supplier's on the save
    // (docs/decisions.md SP9). Back to the supplier it came from, a price emptied so comes back (kgHeld), unless something was typed there or
    // another product chosen. A typed price stays; a supplier's own pack (data-si) is the server's to move (KG30); a draft's lines too.
    var supplierWas = supplier() ? supplier().value : '';
    // The supplier whose prices the lines hold (an order's hidden prices_from: a draft's supplier as it is saved; on a new order '' until the
    // supplier is changed under its lines, then the one before; '0': none was chosen). Another one chosen since: nobody has seen its prices yet, so
    // Confirm waits for a Save (SP9).
    var pricesFrom = function () { return form.querySelector('input[type="hidden"][name="prices_from"]'); };
    var products = function (trs) { return trs.some(function (tr) { return !tr.hasAttribute('data-kg-charge'); }); };
    var moved = function () {
      var from = pricesFrom();
      var s = supplier();
      return !!from && from.value !== '' && !!s && s.value !== '' && s.value !== from.value && products(lines());
    };
    var supplierBox = function () { return document.getElementById('po-supplier-box') || supplier(); };
    var askSave = function (yes) { // said at the supplier's box; no longer so: only these words go
      var el = supplierBox();
      if (el && (yes || el.hasAttribute('data-kg-moved'))) {
        var o = supplier() ? supplier().options[supplier().selectedIndex] : null;
        say(el, yes ? word('v-moved').replace('%s', o ? o.getAttribute('data-name') || o.text : '') : '', false);
        el.removeAttribute('data-kg-moved');
        if (yes) {
          el.setAttribute('data-kg-moved', '1');
        }
      }
    };
    var supplierChanged = function (was) {
      if (!orders || editor.split(':')[1] !== 'new') {
        return;
      }
      var before = was;
      var from = pricesFrom();
      if (from) {
        was = from.value || was || '0';
        from.value = products(lines()) ? was : '';
        if (undo && from.value === '') {
          undo.from = was; // the lines taken out before it: Undo puts them back with whose prices they hold
        }
      }
      each(Array.prototype.slice.call(body.querySelectorAll('tr[data-kg-new]')).concat(undo ? undo.items.map(function (u) { return u.tr; }) : []), function (tr) {
        var price = cellIn(tr, 'price');
        if (price && (tr.getAttribute('data-si') || '') === '' && offered(tr, price)) {
          var held = price.value === '' ? tr.kgHeld : { of: before, one: tr.getAttribute('data-kg-offer'), put: price.value };
          price.value = '';
          offer(tr, '', '', '');
          tr.kgHeld = held;
          if (held && held.of === supplier().value && held.one !== '') { // back to the supplier it came from: its price again, for the pack there now
            tr.setAttribute('data-kg-offer', held.one);
            tr.setAttribute('data-kg-offer-put', held.put);
            price.value = held.put;
            repack(tr);
          }
        }
      });
    };
    document.addEventListener('change', function (ev) {
      if (ev.target === supplier()) {
        if (ev.target.value !== supplierWas) {
          var before = supplierWas;
          supplierWas = ev.target.value;
          supplierChanged(before);
          askSave(false);
          if (look && supplierBox() && look.querySelector('a[href="#' + supplierBox().id + '"]')) {
            clear([]); // the list at the top said it too (its other boxes say it themselves)
          }
        }
        fetchItems.look();
        totals();
      }
    });
    // Checks in the page (KG25): each box as it is left and every box on Save, by the server's own rules said in the page's words; the
    // server checks again and has the last word. `warn`: a rule the server does not have here only says so, it never stops a save.
    var say = function (el, text, warn) {
      var id = el.id || (el.id = 'kg-box-' + (++made));
      var msg = document.getElementById(id + '-msg');
      if (text === '') {
        el.removeAttribute('aria-invalid');
        el.classList.remove('kg-warned');
        if (msg) {
          msg.parentNode.removeChild(msg);
        }
        var d = (el.getAttribute('aria-describedby') || '').split(' ').filter(function (x) { return x !== '' && x !== id + '-msg'; }).join(' ');
        if (d === '') {
          el.removeAttribute('aria-describedby');
        } else {
          el.setAttribute('aria-describedby', d);
        }
        return;
      }
      if (!msg) {
        msg = document.createElement('span');
        msg.id = id + '-msg';
        el.parentNode.insertBefore(msg, el.nextSibling);
        el.setAttribute('aria-describedby', ((el.getAttribute('aria-describedby') || '') + ' ' + msg.id).trim());
      }
      msg.className = warn ? 'kg-msg warn' : 'kg-msg';
      msg.textContent = text;
      if (warn) {
        el.removeAttribute('aria-invalid');
        el.classList.add('kg-warned');
      } else {
        el.setAttribute('aria-invalid', 'true');
        el.classList.remove('kg-warned');
      }
    };
    var problem = function (el) {
      var msg = document.getElementById((el.id || '') + '-msg');
      return msg && msg.className.indexOf('warn') < 0 ? msg.textContent : '';
    };
    // A line's items per pack box, a new line's or a saved one's: a whole number from 1 to 100,000, else said on it. True: right, or no such box.
    var packed = function (tr) {
      var upp = cellIn(tr, 'upp');
      var bad = !!upp && packNow(tr) === null;
      if (upp) {
        say(upp, bad ? word('v-qty').replace('%s', MAX_UPP.toLocaleString('en-GB')) : '', false);
      }
      return !bad;
    };
    var check = function (tr) {
      var out = [];
      var keep = function (el, text, warn) {
        if (!el) {
          return;
        }
        say(el, text, warn);
        if (text !== '' && !warn) {
          out.push(el);
        }
      };
      keep(cellIn(tr, 'item'), named(tr) ? '' : word('v-item'), false);
      var qty = cellIn(tr, 'qty');
      if (qty) {
        var n = whole(qty.value);
        keep(qty, n === null || n < minQty || n > maxQty ? (minQty === 0 ? word('v-qty0') : word('v-qty').replace('%s', maxQty.toLocaleString('en-GB'))) : '', false);
      }
      var price = cellIn(tr, 'price');
      if (price) {
        var charge = tr.hasAttribute('data-kg-charge');
        keep(price, price.value.trim() !== '' && (charge ? e2(price.value, false) === null : e4(price.value) === null) ? word(charge ? 'v-money' : 'v-price') : '', false);
      }
      if (!packed(tr)) {
        out.push(cellIn(tr, 'upp'));
      }
      var amount = cellIn(tr, 'amount');
      keep(amount, amount && e2(amount.value, true) === null ? word('v-money') : '', false);
      return out;
    };
    // The same item on two lines: said on both (a warning; the server takes both).
    var twice = function () {
      var all = lines();
      each(all, function (tr, i) {
        var it = itemOf(tr);
        var other = -1;
        each(all, function (o, j) {
          if (j !== i && other < 0 && sameItem(it, itemOf(o))) {
            other = j;
          }
        });
        var el = cellIn(tr, 'item') || cellIn(tr, 'qty');
        if (el && problem(el) === '') {
          say(el, other >= 0 ? word('v-twice').replace('%s', String(other + 1)) : '', true);
        }
      });
    };
    table.addEventListener('focusout', function (ev) {
      if (ev.target === box.input && box.input.value.trim() === '') {
        say(box.input, '', true); // cleared: what was said about the words in it goes
      }
      var tr = ev.target && ev.target.closest ? ev.target.closest('tr[data-kg-row]') : null;
      if (tr && ev.target.hasAttribute('data-kg-cell')) {
        check(tr);
        twice();
        if (liveSave() && ev.target.getAttribute('data-kg-cell') !== 'item') {
          kb.live.left(tr, ev.target); // a box left (Tab, Enter, the arrows, a click elsewhere): its line saved by itself
        }
      }
    });
    // The details: the supplier (needed: need_supplier), a real date (bad_date), the due date not before the invoice's (due_before_date);
    // the invoice's number is needed only to make it final: a warning here.
    var head = function () {
      var out = [];
      var s = supplier();
      var sbox = document.getElementById('po-supplier-box') || s;
      if (s && sbox && form.querySelector('select[name="supplier_id"]') === s) {
        say(sbox, s.value === '' ? word('v-supplier') : '', false);
        if (s.value === '') {
          out.push(sbox);
        }
      }
      var number = form.querySelector('input[name="invoice_number"]');
      if (number) {
        say(number, number.value.trim() === '' ? word('v-number') : '', true);
      }
      var date = form.querySelector('input[name="invoice_date"]');
      var due = form.querySelector('input[name="due_date"]');
      var real = function (v) { return v === '' || /^\d{4}-\d{2}-\d{2}$/.test(v); };
      each([date, due], function (d) {
        if (d) {
          say(d, real(d.value) ? '' : word('v-date'), false);
          if (!real(d.value)) {
            out.push(d);
          }
        }
      });
      if (date && due && due.value !== '' && date.value !== '' && real(due.value) && real(date.value) && due.value < date.value) {
        say(due, word('v-due'), false);
        out.push(due);
      }
      return out;
    };
    var look = form.querySelector('[data-kg-look]');
    // What stops a send: the list at the top of the form ("2 things need a look", each a link to its box), the cursor on the first. True: nothing.
    var clear = function (bad) {
      if (look) {
        while (look.firstChild) {
          look.removeChild(look.firstChild);
        }
        look.hidden = bad.length === 0;
        if (bad.length > 0) {
          var p = document.createElement('p');
          p.textContent = bad.length === 1 ? word('look-one') : word('look-many').replace('%s', String(bad.length));
          look.appendChild(p);
          var ul = document.createElement('ul');
          each(bad, function (el) {
            var tr = el.closest('tr[data-kg-row], tr[data-kg-empty]');
            var no = tr ? tr.querySelector('[data-kg-no]') : null;
            var li = document.createElement('li');
            var a = document.createElement('a');
            a.href = '#' + el.id;
            a.textContent = (no ? word('look-line').replace('%s', no.textContent.replace(/\D/g, '')) : word('look-top')) + ': ' + problem(el);
            a.addEventListener('click', function (ev) {
              ev.preventDefault();
              goTo(el);
            });
            li.appendChild(a);
            ul.appendChild(li);
          });
          look.appendChild(ul);
        }
      }
      if (bad.length > 0) {
        goTo(bad[0]);
      }
      return bad.length === 0;
    };
    // Whose the price in a new line's box is (SP8): the choice's, or the line above's while that one is CW's (Ctrl+D); none said: typed, on the
    // line above (it.p).
    var copied = function (tr, it) {
      tr.removeAttribute('data-kg-offer');
      tr.removeAttribute('data-kg-offer-put');
      tr.removeAttribute('data-kg-copied');
      if (it.price !== undefined) {
        offer(tr, it.price, it.upp, it.unit);
      } else if (it.p !== undefined) {
        tr.setAttribute('data-kg-copied', '1');
      }
    };
    // The page's checks before a save.
    var validate = function () {
      var bad = head();
      each(lines(), function (tr) { bad = bad.concat(check(tr)); });
      twice();
      // Words left in the empty line's box are not saved (a Save is not an Add): said, as a warning only (the server takes the Save).
      say(box.input, box.input.value.trim() !== '' ? word('v-item') : '', true);
      return clear(bad);
    };
    // Before Confirm and make final only these (docs/decisions.md KG25): words in an item box that are no chosen item, a line's or the empty
    // line's (they are never sent, so the server could not refuse them: it would go through with the old item, or without the new one); an items
    // per pack box that is no whole number; and an order whose supplier was changed since its lines were priced (SP9).
    var chosen = function () {
      var bad = [];
      askSave(!liveSave() && moved()); // each box saved by itself: the change of supplier is saved at once, and stops a Confirm itself (LS9)
      if (!liveSave() && moved()) {
        bad.push(supplierBox());
      }
      each(lines(), function (tr) {
        var item = cellIn(tr, 'item');
        if (item) {
          say(item, named(tr) ? '' : word('v-item'), false);
        }
        if (!named(tr)) {
          bad.push(item);
        }
        if (!packed(tr)) {
          bad.push(cellIn(tr, 'upp'));
        }
      });
      twice();
      say(box.input, box.input.value.trim() !== '' ? word('v-item') : '', false);
      if (box.input.value.trim() !== '') {
        bad.push(box.input);
      }
      return clear(bad) && !fetchItems.waits(); // (ticked in Fetch items and not added: said there)
    };
    // The next box after (or before) one, in the page's order: every line's boxes, then the empty line's Item box.
    var step = function (from, by) {
      var all = [];
      each(lines(), function (tr) { each(boxesOf(tr), function (b) { all.push(b); }); });
      all.push(box.input);
      var i = all.indexOf(from);
      return i < 0 ? null : all[Math.max(0, Math.min(all.length - 1, i + by))];
    };
    // A new line under the others, its item and figures given.
    var putLine = function (it, qv, pv) {
      var tr = tpl.content.firstElementChild.cloneNode(true);
      body.insertBefore(tr, empty);
      wire(tr);
      fill(tr, it);
      var qty = cellIn(tr, 'qty');
      var price = cellIn(tr, 'price');
      if (qty) {
        qty.value = qv;
      }
      if (price) {
        price.value = pv;
      }
      if (orders) {
        copied(tr, it);
      }
      flash(tr);
      return tr;
    };
    // ... and counted, the cursor in its Qty box (a scan: the Item box stays, for the next one).
    var addLine = function (it, qv, pv, stay) {
      if (sending) {
        return null; // a save is on its way (hold)
      }
      if (max > 0 && lines().length >= max) {
        box.say(word('too-many'));
        return null;
      }
      var tr = putLine(it, qv, pv);
      dirty();
      renumber();
      totals();
      twice();
      if (liveSave()) {
        kb.live.added(tr); // a new line: added by itself (its key makes a retry add nothing twice)
      }
      if (!stay) {
        goTo(cellIn(tr, 'qty') || cellIn(tr, 'price') || box.input);
      }
      return tr;
    };
    var fromLi = function (li) {
      var a = function (name) { return li.getAttribute(name) || ''; };
      return { si: a('data-si'), sku: a('data-sku'), u: a('data-upp'), upp: a('data-upp') || '1', name: a('data-name') || a('data-label'), code: a('data-code'),
        pack: a('data-pack'), their: a('data-their'), price: a('data-price'), unit: a('data-unit'), stock: a('data-stock'), coming: a('data-coming') };
    };
    // "+ Add new item" (KG21): the form's fields, sent by the one fetch to the page's new-item route (the item and its pack, never the
    // document; its own FormOnce key), and the item made added as a line (or, opened from a line's item box, put in that line); a refusal
    // said in the form with the items to use instead and, for the same name, "it is a different item".
    var newItem = (function () {
      var panel = form.querySelector('details[data-ni-url]');
      var target = null;
      var url = panel ? panel.getAttribute('data-ni-url') || '' : '';
      var send = panel ? panel.querySelector('button[name="action"][value="new_item"]') : null;
      var key = panel ? panel.querySelector('input[data-ni-key]') : null;
      var area = null;
      var clear = function () {
        if (area && area.parentNode) {
          area.parentNode.removeChild(area);
        }
        area = null;
      };
      var api = {
        open: function (typed, tr) {
          if (!panel) {
            return false;
          }
          target = tr || null;
          openPanel(panel, function (p) {
            var digits = /^[0-9 ]{6,64}$/.test(typed || '');
            var to = p.querySelector('input[name="' + (digits ? 'item_barcode' : 'item_name') + '"]');
            if (to && to.value === '' && typed) {
              to.value = digits ? typed.replace(/ /g, '') : typed;
            }
          });
          return true;
        },
      };
      if (!panel || !send || !key || url === '' || !window.FormData) {
        return api;
      }
      send.addEventListener('click', function (ev) {
        ev.preventDefault();
        if (sending) {
          return; // a save is on its way (hold): the item is made after it
        }
        var data = new window.FormData();
        var csrf = form.querySelector('input[name="csrf"]');
        data.append('csrf', csrf ? csrf.value : '');
        data.append('form_key', key.value);
        var s = supplier();
        data.append('supplier_id', s ? s.value : (panel.getAttribute('data-supplier') || ''));
        each(panel.querySelectorAll('input[name^="item_"]'), function (i) {
          if (i.type !== 'checkbox' || i.checked) {
            data.append(i.name, i.value);
          }
        });
        send.disabled = true;
        fragment(url, '[data-ni-fragment]', data)
          .then(function (node) {
            send.disabled = false;
            clear();
            key.value = node.getAttribute('data-next-key') || key.value;
            var li = node.querySelector('ul[data-po-choices] > li[data-label]');
            if (li) {
              each(panel.querySelectorAll('input[name^="item_"]'), function (i) {
                if (i.type === 'checkbox') {
                  if (i.parentNode && i.hasAttribute('data-ni-made')) {
                    i.parentNode.parentNode.removeChild(i.parentNode);
                  }
                } else {
                  i.value = i.name === 'item_upp' ? '1' : '';
                }
              });
              panel.open = false;
              if (target && target.parentNode) {
                swap(target, li);
              } else {
                var it = fromLi(li);
                addLine(it, '1', it.price);
              }
              return;
            }
            // Refused: the words, the items to use instead, and the "it is a different item" box.
            area = document.createElement('div');
            area.className = 'kg-ni-says';
            var err = node.querySelector('[data-ni-error]');
            var p = document.createElement('p');
            p.className = 'error';
            p.setAttribute('role', 'alert');
            p.textContent = err ? err.textContent.trim() : '';
            area.appendChild(p);
            each(node.querySelectorAll('ul[data-ni-others] > li[data-label]'), function (o) {
              var b = document.createElement('button');
              b.type = 'button';
              b.className = 'btn sm';
              b.textContent = (err ? err.getAttribute('data-use') || '' : '') + ': ' + (o.getAttribute('data-label') || '');
              b.addEventListener('click', function () {
                clear();
                panel.open = false;
                if (target && target.parentNode) {
                  swap(target, o);
                } else {
                  var it = fromLi(o);
                  addLine(it, '1', it.price);
                }
              });
              area.appendChild(b);
            });
            var anyway = node.querySelector('[data-ni-anyway]');
            if (anyway && !panel.querySelector('input[name="item_anyway"]')) {
              var label = document.createElement('label');
              label.className = 'choice';
              var box2 = document.createElement('input');
              box2.type = 'checkbox';
              box2.name = 'item_anyway';
              box2.value = '1';
              box2.setAttribute('data-ni-made', '1');
              label.appendChild(box2);
              label.appendChild(document.createTextNode(' ' + anyway.textContent.trim()));
              area.appendChild(label);
            }
            panel.insertBefore(area, send);
          })
          .catch(function () {
            send.disabled = false;
            clear();
            area = document.createElement('div');
            area.className = 'kg-ni-says';
            var p = document.createElement('p');
            p.className = 'error';
            p.setAttribute('role', 'alert');
            p.textContent = word('item-failed');
            area.appendChild(p);
            panel.insertBefore(area, send);
          });
      });
      return api;
    })();
    // "Fetch items" (CW-1303; docs/decisions.md RF10-RF13), in place of "Add several": the list of what to buy, or of every product, under the lines:
    // filter by supplier, brand and words, tick, add. The list is the page's read-only fragment (fetch_items.php), for the document's supplier. A tick and
    // an amount typed are kept while the filters change (picks); another supplier takes them away, with the list. What is added is the row as it was shown:
    // its product, pack, amount and price. On a page saved as a whole the lines are put in the grid at once; where each box is saved by itself they go
    // one after the other (kb.live.put), counted, and one that is refused keeps its tick and says why. The panel's boxes have no name and are never
    // "not saved" (markOwner); Enter in them never sends the form. A product ticked in one pack stays so while the list shows it in another one (its
    // case found by a code); one that is on the document meanwhile by another way is unticked, and said with both amounts.
    (function () {
      var panel = section.querySelector('[data-kg-fetch]');
      if (!panel) {
        return;
      }
      var at = function (name) { return panel.querySelector('[data-kg-fetch-' + name + ']'); };
      var url = panel.getAttribute('data-kg-fetch') || '';
      var order = panel.hasAttribute('data-order');
      var by = at('by');
      var brand = at('brand');
      var words = at('q');
      var need = at('need');
      var list = at('list');
      var said = at('said');
      var add = at('add');
      var stop = at('stop');
      var opener = section.querySelector('button[data-kg-fetch-open]');
      var say2 = function (k) { return panel.getAttribute('data-w-' + k) || ''; };
      var num = function (n) { return n.toLocaleString('en-GB'); };
      var oneOf = function (k, n) { return say2(k + (n === 1 ? '-one' : '-many')).replace('%s', num(n)); };
      var coarse = !!window.matchMedia && window.matchMedia('(pointer: coarse)').matches;
      var picks = []; // what a person ticked or typed, in that order: id, of (the supplier it is for), it (the line it would be), q (the amount),
      //                 on (ticked), why (not added), there (on the document meanwhile by another way, and said), no (the run it was refused in)
      var taken = []; // ... those just found on the document, to be named
      var sid = null; // the supplier the list on show is for (null: none read yet)
      var asked = null; // ... and the one it was asked for last
      var pageNow = 1;
      var seenNow = ''; // what the pages on show hold, in the server's words (data-seen)
      var turn = 0;
      var reading = 0; // the page of the list being read (0: none)
      var timer = 0; // words typed: read a moment later
      var run = null; // lines being added one after the other: those left, as they were ticked when Add was pressed; the one on its way (one, its
      //                 pick now, back: takes it back while it was not sent); how many, added, refused, stopped; page: to read after it (0: none)
      var rows = function () { return Array.prototype.slice.call(list.querySelectorAll('tr[data-fetch-row]')); };
      var tickOf = function (tr) { return tr.querySelector('input[data-fetch-tick]'); };
      var amountIn = function (tr) { return tr.querySelector('input[data-fetch-amount]'); };
      var pickOf = function (id) { return picks.filter(function (p) { return p.id === id; })[0] || null; };
      var on = function () { return picks.filter(function (p) { return p.on; }); };
      var now = function () { var s = supplier(); return s ? s.value : ''; };
      var frozen = function () { return !!kb.live && !!kb.live.locked && kb.live.locked(); }; // confirmed by someone meanwhile, or signed out: nothing more here
      var itOf = function (tr) {
        var it = fromLi(tr);
        it.fetched = it.upp;
        it.suggested = tr.getAttribute('data-suggested') || '0';
        return it;
      };
      var tell2 = function (text, bad) {
        said.textContent = text;
        said.hidden = text === '';
        said.classList.toggle('error', bad === true);
      };
      var why = function (tr, text) {
        var el = tr.querySelector('[data-fetch-why]');
        el.textContent = text;
        el.hidden = text === '';
      };
      var shown = function (id) { return rows().filter(function (tr) { return tr.getAttribute('data-id') === id; })[0] || null; };
      var sayOf = function (k, v) { return v.reduce(function (t, x) { return t.replace('%s', function () { return x; }); }, say2(k)); };
      var inPack = function (q, pack) { return q === '' ? pack : sayOf('amount', [q, pack]); }; // "3 x box of 10"
      var packsOf = function (q, pack) { return pack !== say2('each') ? inPack(q, pack) : (q === '' ? say2('amount-none') : q); }; // single items: the number alone
      var had = function (p) { return packsOf(p.q.trim(), p.it.pack); };
      // Does the row show the product in the pack it was ticked in? If not: has the supplier that pack still (data-packs)?
      var sameAs = function (p, tr) { return p.it.si === (tr.getAttribute('data-si') || '') && p.it.upp === (tr.getAttribute('data-upp') || '1'); };
      var still = function (p, tr) {
        var packs = tr.getAttribute('data-packs') || '';
        return p.it.si === '' ? packs === '' && tr.hasAttribute('data-packs') : (' ' + packs + ' ').indexOf(' ' + p.it.si + ':' + p.it.upp + ' ') >= 0;
      };
      // The pick of a row, made at its first tick or typing; of a product ticked in another pack: in the row's from now on.
      var take = function (tr) {
        var id = tr.getAttribute('data-id');
        var p = pickOf(id);
        if (p && !sameAs(p, tr)) {
          p.it = itOf(tr);
          p.q = amountIn(tr).value;
          p.on = false;
          p.typed = false;
        }
        if (!p) {
          p = { id: id, of: sid, it: itOf(tr), q: amountIn(tr).value, on: false, why: '' };
          picks.push(p);
        }
        return p;
      };
      // One line: how many are ticked and what they cost (each line to the penny, as the document's), what has no price, what has no amount.
      var sum = function () {
        var all = on();
        var pence = 0;
        var free = 0;
        var bare = 0;
        each(all, function (p) {
          var packs = whole(p.q);
          var price = e4(p.it.price);
          free += price === null ? 1 : 0;
          bare += packs === null || packs < 1 ? 1 : 0;
          pence += Math.floor(((packs || 0) * (price || 0) + 50) / 100);
        });
        at('sum').textContent = all.length === 0 ? say2('picked-none') : [say2('picked').replace('%s', num(all.length)).replace('%s', money(pence))]
          .concat(free > 0 ? [oneOf('no-price', free)] : [], bare > 0 ? [' · ' + oneOf('bare', bare)] : []).join(' ').replace(/ +/g, ' ');
        if (!run) {
          add.disabled = all.length === 0 || frozen();
          add.textContent = all.length === 0 ? say2('add-none') : oneOf('add', all.length);
        }
        at('none').hidden = all.length === 0;
      };
      // What "Tick all" takes: the rows on show that are not on the document already, without a note, with an amount on an order, not ticked in another pack.
      var easy = function () {
        return rows().filter(function (tr) {
          var p = pickOf(tr.getAttribute('data-id'));
          return !tr.hasAttribute('data-on') && !tr.hasAttribute('data-hand') && (!order || (whole(amountIn(tr).value) || 0) > 0) && !(p && p.on && !sameAs(p, tr));
        });
      };
      // Ticked, and on the document meanwhile by another way (someone else's line, the product box): unticked, and why, for as long as it is on it. (The one
      // on its way is mine: its answer says what became of it.)
      var meanwhile = function () {
        var held = {};
        each(lines(), function (tr) { held[tr.getAttribute('data-code') || ''] = tr; });
        each(picks, function (p) {
          var tr = held[p.it.code];
          if (tr && p.on && !(run && run.now === p)) {
            var qty = cellIn(tr, 'qty');
            p.on = false;
            p.there = packsOf(qty ? qty.value.trim() : '', tr.getAttribute('data-pack') || '');
            p.why = sayOf('taken', [p.there, had(p)]);
            if (!run || p.no !== run) {
              taken.push(p); // (one refused in this run is counted there)
            }
          } else if (tr ? !p.on && !p.there : p.there) {
            p.there = '';
            p.why = ''; // it was added after all, or it is off the document again
          }
        });
        return held;
      };
      // Those found so, named once.
      var takenSaid = function () {
        var all = taken;
        taken = [];
        if (all.length === 0) {
          return '';
        }
        var names = all.slice(0, 3).map(function (p) { return sayOf('taken-item', [p.it.name, p.there, had(p)]); }).join(', ') + (all.length > 3 ? ' ' + sayOf('and-more', [num(all.length - 3)]) : '');
        return all.length === 1 ? sayOf('taken-one', [names]) : sayOf('taken-many', [num(all.length), names]);
      };
      // The rows as they stand: on the document already (its own CW number on a line now: no box, no pick), ticked, the amount typed.
      var draw = function () {
        var held = meanwhile();
        if (!run && taken.length > 0) {
          tell2(takenSaid(), true);
        }
        var left = 0;
        var off = 0; // not on the document, and not ticked in another pack
        var all = 0;
        each(rows(), function (tr) {
          var p = pickOf(tr.getAttribute('data-id'));
          var there = !!held[tr.getAttribute('data-code') || ' '];
          var other = !!p && p.on && !sameAs(p, tr); // ticked, in another pack than the row's
          var tick = tickOf(tr);
          tr.toggleAttribute('data-on', there);
          tr.querySelector('[data-fetch-on]').hidden = !there;
          tick.hidden = there;
          tick.disabled = there || run !== null || frozen();
          amountIn(tr).disabled = tick.disabled;
          tick.checked = !!p && p.on && !other;
          tr.classList.toggle('is-ticked', tick.checked);
          why(tr, !p ? '' : (p.why + (other ? ' ' + sayOf('other-pack', [inPack(p.q.trim(), p.it.pack)]) : '')).trim());
          left += !there && tr.hasAttribute('data-hand') ? 1 : 0;
          off += !there && !other ? 1 : 0;
          all += there ? 0 : 1;
        });
        var n = easy().length;
        at('all').hidden = n === 0;
        at('all').textContent = say2('tick').replace('%s', num(n));
        var none = rows().length === 0 || n > 0 ? '' : (all === 0 ? say2('all-on') : (off > 0 ? say2('by-hand') : '')); // nothing for "Tick all": why
        at('state').textContent = reading > 0 ? say2('loading') : (n > 0 && left > 0 ? oneOf('left', left) : none);
        sum();
        at('state').parentNode.classList.toggle('is-empty', n === 0 && at('none').hidden && at('state').textContent === '');
      };
      // The rows just read: a pick kept from before shows its amount. The row has another pack: the tick stays for the one it was made in while the
      // supplier has it, else it is not ticked any more, and said.
      var keepPicks = function (trs) {
        each(trs, function (tr) {
          var p = pickOf(tr.getAttribute('data-id'));
          if (!p) {
            return;
          }
          var it = itOf(tr);
          if (!sameAs(p, tr)) {
            if (p.on && still(p, tr)) {
              return;
            }
            p.why = p.on ? say2('changed') : '';
            p.on = false;
            p.typed = false;
          }
          if (!p.on && !p.typed) {
            p.q = amountIn(tr).value;
          }
          p.it = it;
          amountIn(tr).value = p.q;
        });
      };
      var empty2 = function () {
        while (list.firstChild) {
          list.removeChild(list.firstChild);
        }
      };
      var line = function (text) {
        var p = document.createElement('p');
        p.className = 'kg-fetch-none';
        p.textContent = text;
        return p;
      };
      var toRow = function (tr) {
        if (tr) {
          (tickOf(tr).disabled ? amountIn(tr) : tickOf(tr)).focus();
        }
      };
      var read = function (page) {
        window.clearTimeout(timer);
        timer = 0;
        if (run) {
          run.page = page; // not while lines are being added: after them
          return;
        }
        var mine = ++turn;
        var s = now();
        asked = s;
        reading = s === '' ? 0 : page;
        var first = sid !== s; // another supplier than the list on show was for: its filters with it
        if (first) { // ... and its rows at once: nothing of them is ticked, typed or added for this one
          picks = picks.filter(function (p) { return p.of === s; });
          empty2();
          at('for').hidden = true;
        }
        if (s === '') {
          sid = '';
          list.removeAttribute('aria-busy');
          empty2();
          list.appendChild(line(say2('choose')));
          draw();
          return;
        }
        var doc = (form.getAttribute('data-kg-editor') || '').split(':')[1] || ''; // (a new order is a draft once it is saved)
        var ask = [['supplier', s], ['by', first ? s : by.value], ['brand', first ? '' : brand.value], ['q', first ? '' : words.value.trim()], ['need', need && need.checked ? '1' : '0'],
          ['page', String(page)], ['seen', page > 1 ? seenNow : ''], ['doc', /^[1-9][0-9]*$/.test(doc) ? doc : ''], ['open', first ? '1' : '']];
        list.setAttribute('aria-busy', 'true');
        draw();
        fragment(url + ask.filter(function (kv) { return kv[1] !== ''; }).map(function (kv) { return kv[0] + '=' + encodeURIComponent(kv[1]); }).join('&'), '[data-fetch-fragment]')
          .then(function (node) {
            if (mine !== turn) {
              return; // asked again since
            }
            reading = 0;
            list.removeAttribute('aria-busy');
            if (now() !== s || node.getAttribute('data-supplier') !== s) {
              throw new Error('another supplier');
            }
            each([['suppliers', by], ['brands', brand]], function (kv) {
              var from = node.querySelector('select[data-fetch-' + kv[0] + ']');
              if (from) {
                while (kv[1].firstChild) {
                  kv[1].removeChild(kv[1].firstChild);
                }
                while (from.firstChild) {
                  kv[1].appendChild(from.firstChild);
                }
                from.parentNode.removeChild(from);
              }
            });
            if (first) {
              by.value = s;
              brand.value = '';
              words.value = '';
            }
            sid = s;
            var restarted = page > 1 && node.hasAttribute('data-again'); // the pages on show hold other products now: the list from its top, so none is left out
            page = restarted ? 1 : page;
            pageNow = page;
            seenNow = node.getAttribute('data-seen') || '';
            if (said.textContent === say2('failed') || said.textContent === say2('restarted')) {
              tell2('', false); // it was about the read before
            }
            at('for').textContent = say2('for').replace('%s', node.getAttribute('data-name') || '');
            at('for').hidden = false;
            var fresh = Array.prototype.slice.call(node.querySelectorAll('tr[data-fetch-row]'));
            var into = page > 1 ? list.querySelector('tbody') : null;
            if (into) {
              var from = rows().length;
              fresh = fresh.filter(function (tr) { return !shown(tr.getAttribute('data-id')); }); // (a product that moved up a page meanwhile)
              each(fresh, function (tr) { into.appendChild(tr); });
              each(list.querySelectorAll('.kg-fetch-count, .kg-fetch-more'), function (el) { el.parentNode.removeChild(el); });
              each(node.querySelectorAll('.kg-fetch-count, .kg-fetch-more'), function (el) { into.closest('[data-fetch-fragment]').appendChild(el); });
              keepPicks(fresh);
              draw();
              toRow(rows()[from]);
              return;
            }
            empty2();
            list.appendChild(node);
            keepPicks(fresh);
            if (restarted) {
              tell2(say2('restarted'), false);
            }
            draw();
            if (restarted) {
              toRow(rows()[0]); // ("Show more", which had the cursor, is gone)
            }
          })
          .catch(function () {
            if (mine !== turn) {
              return;
            }
            reading = 0;
            list.removeAttribute('aria-busy');
            if (page > 1) {
              list.querySelector('[data-kg-fetch-more]').disabled = false;
              draw();
              tell2(say2('failed'), true);
              return;
            }
            sid = sid === s ? s : null;
            empty2(); // never a list that is not what the filters say
            var p = line(say2('failed') + ' ');
            var again = document.createElement('button');
            again.type = 'button';
            again.className = 'btn sm';
            again.textContent = say2('again');
            again.addEventListener('click', function () { read(1); });
            p.appendChild(again);
            list.appendChild(p);
            draw();
          });
      };
      // Another supplier for the document, chosen here or by someone else: its packs and prices are others, nothing stays ticked, the list is read again.
      fetchItems.look = function () {
        if (panel.hidden && picks.length === 0) {
          return;
        }
        if (asked !== null && now() !== asked) {
          var some = on().length > 0;
          picks = [];
          taken = [];
          if (run && run.back) {
            run.back(); // a line not sent yet was for the supplier before
          }
          run = null;
          locked(false);
          tell2(some ? say2('moved') : '', false);
          if (panel.hidden) {
            sid = asked = null;
            empty2();
          } else {
            read(1);
          }
          return;
        }
        draw();
      };
      // The list on show may be behind (a save was refused because a pack changed): read again, now or when the panel is opened.
      fetchItems.again = function () {
        if (panel.hidden) {
          asked = null;
        } else {
          read(1);
        }
      };
      fetchItems.keep = function () {
        var all = on();
        if (all.length === 0) {
          return;
        }
        try {
          window.sessionStorage.setItem(FETCH_KEEP, JSON.stringify({ at: Date.now(), editor: form.getAttribute('data-kg-editor') || '', newest: panel.getAttribute('data-newest') || '', supplier: sid,
            picks: all.map(function (p) { return { id: p.id, of: p.of, it: p.it, q: p.q, on: true, why: '', typed: p.typed }; }) }));
        } catch (e) {
          return; // no storage in this browser: the ticks go with the page
        }
      };
      var show = function (focus) {
        panel.hidden = false;
        if (opener) {
          opener.setAttribute('aria-expanded', 'true');
        }
        if (asked !== now()) {
          read(1);
        } else {
          draw();
        }
        if (!focus) {
          return;
        }
        if (now() === '') {
          goTo(supplierBox()); // the supplier first
          return;
        }
        panel.scrollIntoView({ block: 'start' }); // it opens under the lines: the list in sight, not only its first box
        if (!coarse) { // (a phone's keyboard would hide the list)
          words.focus({ preventScroll: true });
        }
      };
      var shut = function () {
        if (run) {
          return; // lines on their way: Stop first
        }
        panel.hidden = true;
        if (opener) {
          opener.setAttribute('aria-expanded', 'false');
        }
        goTo(box.input);
      };
      // Confirm, or "make final", with something ticked that is not on the document: stopped, and said here.
      fetchItems.waits = function () {
        var n = on().length;
        if (n === 0) {
          return false;
        }
        show(false);
        tell2(oneOf('waits', n), true);
        (run ? stop : add).focus();
        return true;
      };
      // How many more of $all (in their order) the page may hold: its own rule (data-kg-fit), each line's fields counted as the server counts them.
      var room = function (all) {
        var fit = {};
        try {
          fit = JSON.parse(word('fit') || '{}') || {};
        } catch (e) {
          fit = {};
        }
        var weigh = function (tr) { return tr.hasAttribute('data-kg-charge') ? fit.charge : ((tr.getAttribute('data-si') || '') !== '' ? fit.si : fit.sku); };
        var used = fit.fixed;
        var n = lines().length;
        each(lines(), function (tr) { used += weigh(tr); });
        var delivery = q('input[data-kg-delivery]');
        if (delivery && (e2(delivery.value, false) || 0) > 0) { // typed, a line of its own once saved
          used += fit.charge;
          n += 1;
        }
        var most = Math.min(fit.max || 0, max > 0 ? max : fit.max || 0);
        var free = 0;
        while (free < all.length && n < most && used + (all[free].it.si !== '' ? fit.si : fit.sku) + fit.new < fit.vars) {
          used += (all[free].it.si !== '' ? fit.si : fit.sku) + fit.new;
          n += 1;
          free += 1;
        }
        return free;
      };
      var locked = function (yes) {
        each(panel.querySelectorAll('input, select, button'), function (el) {
          if (el !== stop) {
            el.disabled = yes;
          }
        });
        stop.hidden = !yes;
      };
      var end = function (text, bad) { // all said and done: the panel stays, what was not added still ticked
        var page = run && !frozen() ? run.page : 0; // the list asked for meanwhile
        meanwhile();
        run = null;
        var also = takenSaid();
        bad = bad || also !== '';
        var active = document.activeElement;
        if (frozen()) {
          stop.hidden = true; // nothing is on its way any more, and the rest stays shut
        } else {
          locked(false);
        }
        draw();
        tell2((text + ' ' + also).trim(), bad);
        if (page > 0) {
          read(page);
        }
        if (frozen() || (active && active !== document.body && !panel.contains(active))) {
          return; // the cursor is in a line meanwhile: it stays there
        }
        var told = bad ? rows().filter(function (tr) { var p = pickOf(tr.getAttribute('data-id')); return !!p && p.why !== ''; }) : [];
        var first = told.filter(function (tr) { return !tickOf(tr).disabled; })[0];
        if (first && page !== 1) { // (its row is about to be drawn again)
          tickOf(first).focus();
        } else if (told.length > 0 && !add.disabled) {
          add.focus();
        } else if (!coarse) {
          words.focus();
        }
      };
      var added = function (n, m) { return [n > 0 ? oneOf('added', n) : '', m > 0 ? oneOf('refused', m) : ''].filter(function (t) { return t !== ''; }).join(' '); };
      // One after the other, on a draft where each box is saved by itself: the next only when CW has answered the one before (RF13).
      var next = function () {
        var mine = run;
        while (mine.left.length > 0 && !mine.left[0].p.on) {
          mine.left.shift(); // on the order meanwhile (someone added it)
        }
        if (mine.left.length === 0 || mine.stopped) {
          end(mine.left.length > 0 ? say2('stopped').replace('%s', num(mine.added)).replace('%s', num(mine.all)) : added(mine.added, mine.refused), mine.left.length > 0 || mine.refused > 0);
          return;
        }
        var one = mine.left.shift();
        var p = one.p;
        mine.one = one;
        mine.now = p;
        tell2(say2('adding').replace('%s', num(mine.added)).replace('%s', num(mine.all)), false);
        var f = one.it.si !== '' ? { si: one.it.si } : { sku: one.it.sku, u: one.it.upp };
        each([['packs', String(whole(one.q))], ['price', one.it.price], ['fetch', '1'], ['supplier', one.of], ['upp', one.it.fetched], ['suggested', one.it.suggested]], function (kv) { f[kv[0]] = kv[1]; });
        mine.back = liveSave() ? kb.live.put(f, function (what, text) {
          if (run !== mine) {
            return; // another supplier since: the list and its ticks are gone
          }
          if (what === 'added') {
            p.on = false;
            p.why = '';
            mine.added += 1;
          } else {
            p.on = what !== 'unsure'; // (maybe on the order: never ticked for a second one)
            p.no = mine;
            p.why = what === 'unsure' ? say2('unsure') : (what === 'refused' || what === 'full' ? text || say2('not-added') : '');
            mine.refused += 1;
          }
          mine.now = null;
          mine.back = null;
          if (what === 'unsure' || what === 'locked' || what === 'off') {
            end(say2('stopped').replace('%s', num(mine.added)).replace('%s', num(mine.all)) + (frozen() ? ' ' + say2('locked') : ''), true);
            return;
          }
          if (what === 'full') {
            mine.stopped = mine.left.length > 0; // the next ones would be refused too
          }
          next();
        }) : null;
        if (!mine.back) {
          end(say2('stopped').replace('%s', num(mine.added)).replace('%s', num(mine.all)), true);
        }
      };
      var go = function () {
        if (sending || run) {
          return; // a save is on its way (hold): the ticks stay for after it
        }
        if (now() !== sid) {
          return; // the list for the supplier now is on its way
        }
        meanwhile(); // what the lines hold at this moment
        var all = on().filter(function (p) { return p.of === sid; });
        if (all.length === 0) {
          draw();
          return;
        }
        var wrong = all.filter(function (p) {
          var n = whole(p.q);
          return order || p.q.trim() !== '' ? n === null || n < 1 || n > maxQty : false; // (an invoice's may wait for its quantity: the line asks for it)
        });
        each(picks, function (p) { p.why = p.there ? p.why : ''; });
        if (wrong.length > 0) {
          var says = word('v-qty').replace('%s', maxQty.toLocaleString('en-GB'));
          each(wrong, function (p) { p.why = says; });
          draw();
          tell2(wrong[0].it.name + ': ' + says, true);
          var tr = shown(wrong[0].id);
          if (tr && sameAs(wrong[0], tr)) {
            goTo(amountIn(tr));
          }
          return;
        }
        var free = room(all);
        if (free < all.length) {
          draw();
          tell2((free === 0 ? say2('room-none') : say2('room' + (free === 1 ? '-one' : '-many')).replace('%s', num(free === 1 ? all.length - 1 : free))).replace('%s', num(all.length - free)), true);
          return;
        }
        if (liveSave()) {
          // Each as it is ticked now; a list on its way is left, nobody has seen it: read again after them.
          var page = timer !== 0 ? 1 : reading;
          window.clearTimeout(timer);
          timer = 0;
          turn++;
          reading = 0;
          list.removeAttribute('aria-busy');
          run = { left: all.map(function (p) { return { p: p, of: p.of, it: p.it, q: p.q }; }), one: null, now: null, back: null, all: all.length, added: 0, refused: 0,
            stopped: false, page: page };
          locked(true);
          next();
          return;
        }
        var also = takenSaid(); // those just found on it
        each(all, function (p) {
          p.on = false; // first: the line on the document is this one, not one found there (meanwhile)
          putLine(p.it, p.q.trim() === '' ? '' : String(whole(p.q)), p.it.price);
        });
        dirty();
        renumber();
        totals();
        twice();
        end((added(all.length, 0) + ' ' + say2('keep') + ' ' + also).trim(), also !== '');
      };
      add.addEventListener('click', go);
      stop.addEventListener('click', function () {
        if (!run) {
          return;
        }
        run.stopped = true; // the one on its way is answered first
        if (run.back && run.back()) { // ... not one that was never sent (it waited behind other saves, or for the network): taken back, still ticked
          run.left.unshift(run.one);
          run.now = null;
          next();
        }
      });
      at('all').addEventListener('click', function () {
        each(easy(), function (tr) {
          var p = take(tr);
          p.on = true;
          p.why = '';
        });
        tell2('', false);
        draw();
      });
      at('none').addEventListener('click', function () {
        each(picks, function (p) { p.on = false; p.why = ''; });
        tell2('', false);
        draw();
      });
      list.addEventListener('change', function (ev) {
        if (ev.target.hasAttribute('data-fetch-tick')) {
          var p = take(ev.target.closest('tr'));
          p.on = ev.target.checked;
          p.why = '';
          tell2('', false);
          draw();
        }
      });
      list.addEventListener('input', function (ev) {
        if (ev.target.hasAttribute('data-fetch-amount')) {
          var p = take(ev.target.closest('tr'));
          p.q = ev.target.value;
          p.typed = true;
          p.on = /^0*$/.test(p.q.trim()) ? !order && p.q.trim() === '' && p.on : true; // an amount ticks its row; none, or 0, unticks it on an order
          p.why = '';
          tell2('', false);
          draw();
        }
      });
      list.addEventListener('click', function (ev) {
        var b = ev.target.closest('button');
        if (b && b.hasAttribute('data-kg-fetch-more')) {
          b.disabled = true;
          read(pageNow + 1);
        } else if (b && b.hasAttribute('data-kg-fetch-everyone')) {
          by.value = '';
          read(1);
        }
      });
      each([by, brand, need], function (el) {
        if (el) {
          el.addEventListener('change', function () { read(1); });
        }
      });
      words.addEventListener('input', function () {
        window.clearTimeout(timer);
        turn++;
        timer = window.setTimeout(function () { read(1); }, 300);
      });
      panel.addEventListener('keydown', function (ev) {
        var t = ev.target;
        if (ev.isComposing) {
          return;
        }
        if (ev.key === 'Escape') {
          ev.preventDefault();
          shut();
          return;
        }
        var amount = t.hasAttribute('data-fetch-amount');
        if (ev.key === 'Enter' && t.tagName === 'INPUT') {
          ev.preventDefault(); // never the form sent
          if (t === words) {
            read(1);
          }
        }
        if (amount && (ev.key === 'Enter' || ev.key === 'ArrowDown' || ev.key === 'ArrowUp') && !ev.ctrlKey && !ev.metaKey && !ev.altKey) {
          ev.preventDefault();
          var all = rows().map(amountIn).filter(function (a) { return !a.disabled; });
          var to = all[all.indexOf(t) + (ev.key === 'ArrowUp' ? -1 : 1)];
          if (to) {
            goTo(to);
          } else if (ev.key === 'Enter' && !add.disabled) {
            add.focus();
          }
        }
      });
      if (opener) {
        opener.addEventListener('click', function () {
          if (panel.hidden) {
            show(true);
          } else {
            shut();
          }
        });
      }
      at('close').addEventListener('click', shut);
      if (panel.hasAttribute('data-open')) {
        show(true); // from Reorder, with the supplier chosen
      }
      // What was ticked when this page was sent (fetchItems.keep): there again, for the same document and supplier only. A new document's: also on the page
      // of the one its press made, whose address says what was done (notice=) and whose number is higher than any there was when the new page was drawn
      // (data-newest); never on another document opened instead.
      var mark = form.getAttribute('data-kg-editor') || '';
      if (fetchKept && fetchKept.picks && Date.now() - fetchKept.at < 60000 && now() !== '' && fetchKept.supplier === now()
        && (fetchKept.editor === mark || (fetchKept.editor === mark.split(':')[0] + ':new' && /[?&]notice=[a-z]/.test(window.location.search)
          && whole(mark.split(':')[1]) > whole(fetchKept.newest)))) {
        picks = fetchKept.picks;
        tell2(say2('kept'), false);
        show(false);
      }
    })();
    each(section.querySelectorAll('button[data-kg-add-row]'), function (b) { b.addEventListener('click', function () { goTo(box.input); }); });
    each(section.querySelectorAll('button[data-kg-new-item]'), function (b) { b.addEventListener('click', function () { newItem.open(box.input.value.trim(), null); }); });
    // The buttons that only work with the script (the page draws them hidden).
    each(section.querySelectorAll('[data-kg-js]'), function (el) { el.hidden = false; });
    // Every new line in the one field, in order (a saved line whose item changed: a new line with its number).
    var serialise = function () {
      var out = [];
      each(body.querySelectorAll('tr[data-kg-new], tr[data-kg-swap]'), function (tr) {
        if (tr.hasAttribute('data-kg-gone') || (tr.hidden && tr.hasAttribute('data-kg-new'))) {
          return;
        }
        var si = tr.getAttribute('data-si') || '';
        var o = si !== '' ? { si: parseInt(si, 10) } : { sku: parseInt(tr.getAttribute('data-sku') || '0', 10) };
        var u = tr.getAttribute('data-u') || '';
        var newUpp = cellIn(tr, 'upp'); // (a saved line whose item changed has none in use, but one that was new a moment ago: the block "live")
        var noPack = si === '' && !!newUpp && packNow(tr) === null;
        if (si === '' && newUpp) {
          u = noPack ? '' : String(packNow(tr)); // the items per pack typed on a new line (LP11)
        }
        if (si === '' && /^[1-9][0-9]*$/.test(u) && u !== '1') {
          o.u = parseInt(u, 10);
        }
        if (tr.hasAttribute('data-kg-swap') && !tr.hidden) {
          o.line = parseInt(tr.getAttribute('data-kg-line') || '0', 10);
        } else if (tr.hasAttribute('data-kg-replace')) {
          o.line = parseInt(tr.getAttribute('data-kg-replace') || '0', 10); // a changed saved line drawn again after a refusal (KG32)
        } else if (tr.hasAttribute('data-kg-swap')) {
          return; // a saved line changed, then removed: its remove field says it all
        }
        var qty = cellIn(tr, 'qty');
        var price = cellIn(tr, 'price');
        o.q = qty ? qty.value.trim() : '';
        o.p = price ? price.value.trim() : '';
        if (noPack && whole(o.q) !== 0) {
          // Items per pack emptied or no whole number: never sent as another pack. Its packs go as no figure ("3 × ?"), so the server refuses this
          // line and draws it again (a malformed `u` would refuse the whole form and lose the line); a price CW worked out for a pack goes too.
          o.q = (o.q + ' × ?').slice(-16);
          o.p = price && offered(tr, price) ? '' : o.p;
        }
        if (tr.hasAttribute('data-kg-fetched')) { // a line of Fetch items: only in the pack its list showed (RF11)
          o.f = whole(tr.getAttribute('data-kg-fetched'));
          o.s = whole(tr.getAttribute('data-kg-suggested') || '0');
        }
        out.push(o);
      });
      field.value = out.length > 0 ? JSON.stringify(out) : '';
    };
    // Save without leaving the page (KG24): the form sent by the one fetch, a POST to its own address (its CSRF token, FormOnce key, version);
    // the answer is accepted only when it is this page's editor (data-kg-editor: the same kind, the same document or a new one's first
    // save); then the parts it changes are put in place (the messages and the forms around the editor, the head, its hidden fields, the
    // lines, the totals) and the grid starts again on them, the cursor back on the same line and box; a new document's address is the
    // draft's. Anything else (no network, the sign-in page, another page) changes nothing, says so, and the next Save is a plain post.
    var plain = false;
    var sending = false;
    var editor = form.getAttribute('data-kg-editor') || '';
    var swapIn = function (part) {
      var nf = part.querySelector('form[data-kg-editor]');
      var mark = nf ? nf.getAttribute('data-kg-editor') || '' : '';
      var kind = function (m) { return m.split(':')[0]; };
      if (!nf || kind(mark) !== kind(editor) || (editor.split(':')[1] !== 'new' && mark !== editor)) {
        return false;
      }
      var active = document.activeElement;
      var at = -1;
      var cell = null;
      if (active && active.closest) {
        var atr = active.closest('tr[data-kg-row]');
        at = atr ? lines().indexOf(atr) : -1;
        cell = active.getAttribute('data-kg-cell');
      }
      // Around the editor: what comes before it (the head, the messages) and after it (the draft's other forms), as the server drew them.
      var parent = form.parentNode;
      var theirs = nf.parentNode;
      var swapSide = function (before) {
        var mine = [];
        var them = [];
        for (var el = before ? parent.firstChild : form.nextSibling; el && el !== (before ? form : null); el = el.nextSibling) {
          mine.push(el);
        }
        for (var el2 = before ? theirs.firstChild : nf.nextSibling; el2 && el2 !== (before ? nf : null); el2 = el2.nextSibling) {
          them.push(el2);
        }
        each(mine, function (el) { parent.removeChild(el); });
        each(them, function (el) {
          var copy = document.importNode(el, true);
          if (before) {
            parent.insertBefore(copy, form);
          } else {
            parent.appendChild(copy);
          }
          if (copy.querySelectorAll) {
            each(copy.querySelectorAll('form[method="post"]'), sendOnce);
            if (copy.tagName === 'FORM' && copy.getAttribute('method') === 'post') {
              sendOnce(copy);
            }
          }
        });
      };
      swapSide(true);
      swapSide(false);
      // In the editor: its address and marker, its hidden fields, the parts the server draws again.
      form.setAttribute('action', nf.getAttribute('action') || form.getAttribute('action'));
      form.setAttribute('data-kg-editor', mark);
      editor = mark;
      // A new order's first save made it a draft: who is here starts on it (the draft's data-live*, docs/decisions.md LV27); a page that
      // already shows it keeps its own (its tab).
      if (!form.hasAttribute('data-live') && nf.hasAttribute('data-live')) {
        each(nf.attributes, function (at) {
          if (at.name.indexOf('data-live') === 0) {
            form.setAttribute(at.name, at.value);
          }
        });
      } else if (form.hasAttribute('data-live-save') && !nf.hasAttribute('data-live-save')) {
        form.removeAttribute('data-live-save'); // drawn again with what was typed: saved as a whole until drawn afresh (docs/decisions.md LS16)
      }
      var hiddenOf = function (f) { return Array.prototype.filter.call(f.querySelectorAll('input[type="hidden"][name]'), function (i) { return i.parentNode === f; }); };
      var mineHidden = {};
      each(hiddenOf(form), function (i) { mineHidden[i.name] = i; });
      var anchor = form.querySelector('button.po-default');
      var theirsHidden = {};
      each(hiddenOf(nf), function (i) {
        theirsHidden[i.name] = true;
        if (mineHidden[i.name]) {
          mineHidden[i.name].value = i.value;
        } else {
          form.insertBefore(document.importNode(i, true), anchor || form.firstChild);
        }
      });
      // The fields the server no longer draws go too (a draft grown past what the editor carries has no line_count: the Codex review, finding 7).
      each(Object.keys(mineHidden), function (name) {
        if (!theirsHidden[name] && mineHidden[name].parentNode === form) {
          form.removeChild(mineHidden[name]);
        }
      });
      each(nf.querySelectorAll('[data-kg-swap-part]'), function (theirsPart) {
        var name = theirsPart.getAttribute('data-kg-swap-part');
        var minePart = form.querySelector('[data-kg-swap-part="' + name + '"]');
        if (minePart && (name !== 'header' || theirsPart.querySelector('select[data-po-supplier]') === null)) {
          minePart.parentNode.replaceChild(document.importNode(theirsPart, true), minePart);
        }
      });
      // A head kept as it is (its supplier box) still takes the invoice's "From" list the server drew for the supplier now (KG30).
      var theirFrom = nf.querySelector('select[data-pi-from]');
      var myFrom = form.querySelector('select[data-pi-from]');
      if (theirFrom && myFrom) {
        while (myFrom.firstChild) {
          myFrom.removeChild(myFrom.firstChild);
        }
        each(theirFrom.children, function (o) { myFrom.appendChild(document.importNode(o, true)); });
      }
      // The lines: the server's (saved, and any new line it kept), before the empty line.
      each(body.querySelectorAll('tr[data-kg-row]'), function (tr) { body.removeChild(tr); });
      var theirsBody = nf.querySelector('table[data-kg-grid] > tbody');
      if (theirsBody) {
        each(theirsBody.querySelectorAll('tr[data-kg-row]'), function (tr) { body.insertBefore(document.importNode(tr, true), empty); });
      }
      var theirsTable = nf.querySelector('table[data-kg-grid]');
      if (theirsTable) {
        each(['data-kg-max', 'data-kg-vat', 'data-kg-fit'], function (a) {
          if (theirsTable.getAttribute(a) !== null) {
            table.setAttribute(a, theirsTable.getAttribute(a));
          }
        });
      }
      undo = null;
      hideUndo();
      each(body.querySelectorAll('tr[data-kg-row]'), wire);
      each(body.querySelectorAll('tr[data-kg-line][hidden]'), offBoxes);
      renumber();
      tick();
      if (look) {
        look.hidden = true;
      }
      var all = lines();
      var back = at >= 0 && all[Math.min(at, all.length - 1)] ? all[Math.min(at, all.length - 1)] : null;
      goTo(back ? (cellIn(back, cell || '') || boxesOf(back)[0]) : box.input);
      var address = nf.getAttribute('data-kg-address') || '';
      if (address !== '' && window.history && window.history.replaceState && address.charAt(0) === '/') {
        window.history.replaceState(null, '', address);
      }
      kgTitle(part); // the tab's name with it (a new order's first save; a draft's supplier changed)
      document.dispatchEvent(new window.Event('kg-swapped')); // what lives outside the grid and reads the head (the posting time's button)
      return true;
    };
    var toast = kgToast;
    var canSend = function () { return !plain && !!window.FormData && !!window.fetch && !!window.DOMParser && !sending; };
    // The save itself: then(ok) after the answer is in place (ok: saved, no refusal).
    // While a save is on its way the page's boxes are read-only (and no line is added or removed): what the answer puts in place is what
    // was sent, never a later edit lost under it (the Codex review of 04421ad, finding 5).
    // Boxes are made read-only (the cursor stays); what read-only does not stop (a list, a file, a tick, a choice) is switched off, after
    // the form's data was taken (the Codex re-check of 48dc75b, finding 4). Every change by the script (a choice, fill down, a new item, Fetch
    // items, a removal, Undo, the supplier) waits for the answer too (sending, kb.busy).
    var hold = kgHold(form);
    // Saved by itself and the whole save (the supplier changed) failed or was refused as changed: the block switched to the Save button, the
    // leave guard kept, so Confirm and the next Save are the form's own posts (serialised, the page's checks: the Codex verify of be061fd, 4).
    var offLive = function () {
      if (liveSave() && kb.live.off) {
        kb.live.off(true);
      }
    };
    var ajaxSave = function (by, then) {
      serialise();
      var data = new window.FormData(form);
      data.set('action', 'save');
      sending = true;
      hold(true);
      if (by) {
        by.disabled = true;
      }
      toast(word('saving'), false, true);
      fragment(form.getAttribute('action') || '', '[data-kg-editor]', data)
        .then(function (part) {
          if (kb.live && kb.live.locked && kb.live.locked()) {
            sending = false; // confirmed or cancelled by someone meanwhile: the locked page stays as it is
            return;
          }
          sending = false;
          hold(false);
          if (by) {
            by.disabled = false;
          }
          var answered = part.querySelector('form[data-kg-editor]');
          if (answered && answered.hasAttribute('data-kg-conflict')) {
            // Changed in another tab meanwhile (the Codex review, finding 6): the page drawn again as the server has it now (the head too),
            // by a plain post of the same form: refused again as changed, the new lines kept, nothing saved.
            plain = true;
            offLive(); // saved by itself: the Save button again first, so that post (and any later one) is the form's own
            // "Saving" is over: the server's own words meanwhile (red: they stay until a press on them), so a plain post that is stopped
            // (the browser's Stop, another listener) never leaves a word that only an answer could take away (Codex re-check 9). Never
            // the words inside the form (a line's) or a <noscript>'s (an answer is read with the script off).
            var why = Array.prototype.filter.call(part.querySelectorAll('p.error[role="alert"]'), function (p) {
              return !answered.contains(p) && !p.closest('noscript');
            })[0];
            toast(why && why.textContent.trim() !== '' ? why.textContent.trim() : word('save-failed'), true);
            var again = by || form.querySelector('button[name="action"][value="save"]') || document.querySelector('button[form="' + form.id + '"][name="action"][value="save"]');
            if (form.requestSubmit && again) {
              form.requestSubmit(again);
            } else if (again) {
              again.click();
            }
            return;
          }
          if (!swapIn(part)) {
            throw new Error('not this page');
          }
          if (answered.hasAttribute('data-kg-packs')) {
            fetchItems.again(); // a pack is another one now: the list is read again, so the line can be taken out and added right
          }
          var error = form.parentNode.querySelector('p.error[role="alert"]');
          if (error) {
            toast(error.textContent.trim(), true);
          } else {
            toast(word('saved'), false);
            form.removeAttribute('data-dirty');
          }
          if (then) {
            then(!error);
          }
        })
        .catch(function () {
          sending = false;
          hold(false);
          if (by) {
            by.disabled = false;
          }
          plain = true;
          offLive();
          toast(word('save-failed'), true);
        });
    };
    form.addEventListener('submit', function (ev) {
      if (ev.defaultPrevented || liveSave()) {
        return; // stopped before it (the posting time half typed, KG35): nothing sent; saved by itself: the block "live" answers it
      }
      serialise();
      var by = ev.submitter;
      var isSave = !!by && by.getAttribute('name') === 'action' && by.getAttribute('value') === 'save';
      var isFinal = !!by && ((by.getAttribute('name') === 'action' && /^(approve|post|post_now)$/.test(by.getAttribute('value') || '')) || by.hasAttribute('data-kg-confirm-now'));
      if ((isSave && !validate()) || (isFinal && !chosen())) {
        ev.preventDefault(); // the page's checks first: nothing is sent
        return;
      }
      undo = null;
      hideUndo();
      if (!isSave || !canSend()) {
        fetchItems.keep(); // the page goes: what is ticked and not added yet comes back with it
        return; // Confirm, "make final" and the others are plain posts; after a failed Save, so is the next one
      }
      ev.preventDefault();
      ajaxSave(by, null);
    }, true);
    // The saved lines drawn removed after a refusal: their boxes off too (only their remove field is sent; finding 10).
    each(body.querySelectorAll('tr[data-kg-line][hidden]'), offBoxes);
    renumber();
    tick();
    // What the block "live" needs of the grid when the lines are saved one by one (docs/decisions.md LS12): its rows wired again after a
    // patch, the numbers, the totals, the ticks, the checks, a whole save (the supplier changed: its lines move, KG30), and the empty line.
    if ((form.getAttribute('data-kg-editor') || '').indexOf('po:') === 0 && form.classList.contains('kg-paper')) {
      kb.liveGrid = { form: form, table: table, body: body, empty: empty, wire: wire, offBoxes: offBoxes, renumber: renumber, totals: totals, tick: tick,
        check: check, chosen: chosen, fetched: function () { fetchItems.look(); }, swapped: swapped, face: faceOf, show: showFace, hideUndo: function () { undo = null; hideUndo(); }, save: function (then) { if (canSend()) { ajaxSave(null, then); return true; } return false; } };
    }
    // What the site's keys do in the lines (kb, KEYS): docGrid is their one place.
    kb.grid = {
      table: table,
      marked: function () { return box.marked(); },
      takeMarked: function () { box.choose(box.marked()); },
      step: function (from, by) { goTo(step(from, by)); }, // Enter in a box: the next box; never the form sent
      // Up / Down: the same box of the line above or below (a line without it is passed; past the last: the Item box).
      vertical: function (from, by) {
        var tr = from.closest('tr');
        var cell = from.getAttribute('data-kg-cell');
        var all = lines();
        var i = all.indexOf(tr) + by;
        while (i >= 0 && i < all.length && !cellIn(all[i], cell)) {
          i += by;
        }
        if (i >= 0 && i < all.length) {
          goTo(cellIn(all[i], cell));
        } else if (by > 0) {
          goTo(box.input);
        }
      },
      toEmpty: function () { goTo(box.input); }, // a new line: the empty line's Item box
      chosen: chosen, // the invoice's make final asks this before its question
      removeAt: function (from) { // the line the cursor is on (not the empty line, nor a line shown as saved)
        var tr = from.closest('tr');
        if (!removable(tr)) {
          return false;
        }
        removeLines([tr], from.getAttribute('data-kg-cell') || 'qty');
        return true;
      },
      canUndo: function () { return undo !== null; },
      undo: function () { undoButton.click(); },
      // Ctrl+D (the "fill down" of a spreadsheet): the line above copied into this one: in the empty line a new line, in a line its item and
      // figures (a saved line's item: replaced in its place, as a change of its item box); the cursor in its Qty box.
      fillDown: function (from) {
        if (sending) {
          return; // a save is on its way (hold)
        }
        var tr = from.closest('tr');
        var all = lines();
        var at = tr === empty ? all.length : all.indexOf(tr);
        var src = at > 0 ? itemOf(all[at - 1]) : null;
        if (!src) {
          return;
        }
        if (src.now === null) { // the line above's items per pack is no figure: nothing is copied (its price is for no pack), that box first
          check(all[at - 1]);
          goTo(cellIn(all[at - 1], 'upp'));
          return;
        }
        src.upp = String(src.now); // its pack as it stands there, not the one it was picked with
        src.u = src.si !== '' ? '' : src.upp;
        if (oldPackPrice(all[at - 1])) {
          src.p = ''; // never the old pack's price beside the new pack: none, so CW fills it in for the copy
        }
        var listed = all[at - 1].getAttribute('data-kg-fetched');
        if (listed !== null && whole(listed) === src.now) { // a line of Fetch items, still in the pack its list showed: the copy is one too (RF11)
          src.fetched = listed;
          src.suggested = all[at - 1].getAttribute('data-kg-suggested') || '0';
        }
        if (tr === empty) {
          box.clear();
          addLine(src, src.q, src.p);
          return;
        }
        if (tr.hasAttribute('data-kg-new') || cellIn(tr, 'item')) {
          var li = document.createElement('li');
          each(['si', 'sku', 'name', 'code', 'pack', 'their'], function (k) { li.setAttribute('data-' + k, src[k]); });
          li.setAttribute('data-upp', src.upp);
          li.setAttribute('data-price', src.p);
          if (cellIn(tr, 'qty') && liveSave() && tr.hasAttribute('data-kg-new') && kb.live.removable(tr)) {
            cellIn(tr, 'qty').value = src.q; // not on its way: the swap adds it (again), with these packs
          }
          if (!hasIt(tr, li)) {
            swap(tr, li, true);
          }
        }
        if (src.fetched !== undefined && isNew(tr)) {
          tr.setAttribute('data-kg-fetched', src.fetched);
          tr.setAttribute('data-kg-suggested', src.suggested);
        }
        var qty = cellIn(tr, 'qty');
        var price = cellIn(tr, 'price');
        if (qty) {
          qty.value = src.q;
        }
        if (price) {
          price.value = src.p;
        }
        if (orders && tr.hasAttribute('data-kg-new')) {
          copied(tr, src);
        }
        dirty();
        totals();
        fetchItems.look();
        if (liveSave()) {
          kb.live.changed(tr); // its boxes filled by the key, not typed: saved by itself
        }
        goTo(qty || price || from);
      },
      // The draft saved first when it holds anything not saved (or is not made yet), then $fn (the timed route of the posting time, KG27).
      saveThen: function (fn) {
        if (kb.postingBad && kb.postingBad()) {
          return; // the posting time half typed (KG35)
        }
        if (!form.hasAttribute('data-dirty') && (form.getAttribute('data-kg-editor') || '').indexOf(':new') < 0) {
          fn();
          return;
        }
        if (!validate() || !canSend()) {
          return;
        }
        ajaxSave(null, function (ok) {
          if (ok) {
            fn();
          }
        });
      },
      save: function () { // Ctrl+S: the page's Save (a draft is kept), never Confirm or make final
        var save = form.querySelector('button[name="action"][value="save"]') || document.querySelector('button[form="' + form.id + '"][name="action"][value="save"]');
        if (save && !save.disabled) {
          save.click();
        }
      },
    };
    return {
      // A choice of the empty line's box (its fragment's data-* copied to the list's line): a new line, filled in place, under the others.
      // A scan with Enter ($scan): the same new item scanned again is one pack more on its line; the cursor stays in the box, for the next.
      take: function (li, scan) {
        say(box.input, '', true); // chosen: what was said about the words in the box goes
        var it = fromLi(li);
        var same = null;
        if (scan) {
          each(lines(), function (tr) {
            if (same === null && tr.hasAttribute('data-kg-new') && sameItem(itemOf(tr), it)) {
              same = tr;
            }
          });
        }
        if (same) {
          var qty = cellIn(same, 'qty');
          var n = qty ? whole(qty.value) : null;
          if (qty && n !== null) {
            qty.value = String(n + 1);
          }
          flash(same);
          dirty();
          totals();
          if (liveSave()) {
            kb.live.changed(same);
          }
          box.clear();
          box.input.focus();
          return;
        }
        var tr = addLine(it, '1', it.price, scan);
        if (tr) {
          box.clear();
          if (scan) {
            box.input.focus();
          } else {
            goTo(cellIn(tr, 'qty') || cellIn(tr, 'price') || box.input);
          }
        }
      },
      // "+ Add new item" from the empty line's list or Alt+C: the form opened with what was typed.
      addNew: function (typed) { return newItem.open(typed, null); },
      offline: function () { table.classList.add('kg-offline'); }, // the products route failed: Add and its boxes are back, as without the script
    };
  };
  // (the lines' grid ends here)

  // The order's product box (PO on one page, docs/decisions.md PX6): the scan box with the site's one dropdown. A scan, or a CW number,
  // their code or words of the name with Enter, adds as without the script (Add, the form's first button: Enter with nothing marked in the
  // list shuts it and sends). Typing (2 letters or more, 300 ms after the last key) asks the products route (the read-only fragment at
  // data-options, for the supplier chosen on the page) for this supplier's products first; a choice puts its words in the box and its
  // product in the form's hidden fields, which Add sends; changing the words drops it, and an answer asked for before them is never drawn.
  // The list ends with "+ Add new item", which opens that form with what the box held (digits: the barcode, else the name), or with the
  // line naming whom to ask. Every word comes from the page (data-loading, data-failed, data-add, data-ask, the fragment's lines).
  each(document.querySelectorAll('input[data-po-pick]'), function (input) {
    var form = input.form;
    var base = input.getAttribute('data-options') || '';
    var list = form ? form.querySelector('ul[data-po-list]') : null;
    var note = form ? form.querySelector('[data-po-note]') : null;
    var si = form ? form.querySelector('input[type="hidden"][name="pick_si"]') : null;
    var sku = form ? form.querySelector('input[type="hidden"][name="pick_sku"]') : null;
    var panel = document.getElementById(input.getAttribute('data-panel') || '');
    var supplier = document.getElementById('po-supplier');
    // The order's route, or the supplier invoice's (docs/decisions.md PV: the invoice's item box is this one).
    if ((base.indexOf('/ui/purchasing/orders/products?') !== 0 && base.indexOf('/ui/purchasing/invoices/products?') !== 0) || !list || !list.id || !note || !si || !sku
        || !window.fetch || !window.DOMParser) {
      return;
    }
    var ask = (input.closest('section') || form).querySelector('.po-ask');
    if (ask) {
      ask.hidden = true; // said as the list's last line
    }
    var timer = 0;
    var asked = null;
    var answered = null; // the words the choices on show answer (the lines' grid: Enter takes the one item they name)
    var waiting = false; // the lines' grid: Enter came before the answer (a scanner): the one item is taken when it comes
    var offline = false; // the products route failed: Enter is Add again, as without the script
    var turn = 0;
    var say = function (text) {
      note.textContent = text;
      note.hidden = text === '';
    };
    var options = function () { return list.querySelectorAll('li[role="option"]:not([aria-disabled="true"])'); };
    var items = function () { return list.querySelectorAll('li[role="option"][data-label]'); }; // the choices, not the last line
    var keyFor = function (q) { return (supplier ? '&supplier=' + encodeURIComponent(supplier.value) : '') + '&q=' + encodeURIComponent(q); };
    var g = null; // the lines' grid whose empty line this box is (docs/decisions.md KG): a choice fills a new line in place
    // The choices, built from the fragment's <li>: the box's words for it and what Add sends, copied attribute by attribute, and its two
    // lines as text (nothing of the fragment's markup is kept); then the last line.
    var draw = function (from) {
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      var n = 0;
      each(from, function (o) {
        var li = document.createElement('li');
        li.id = list.id + '-' + n++;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        each(['data-label', 'data-si', 'data-sku', 'data-name', 'data-code', 'data-pack', 'data-upp', 'data-their', 'data-price', 'data-unit', 'data-stock', 'data-coming'], function (name) {
          li.setAttribute(name, o.getAttribute(name) || '');
        });
        var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
        twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
        list.appendChild(li);
      });
      lastLine(input, list, n);
      c.mark(-1);
    };
    // The product the box names now, put in the hidden fields (none: they are emptied): the choice made, kept as itself while the box holds
    // its words (two packs of one product may have had the same words: the Codex review of bd26fc3, finding 1), else the one choice whose
    // words the box holds exactly (words that name several name none).
    var chosen = null;
    var pick = function () {
      var found = null;
      if (chosen && list.contains(chosen) && chosen.getAttribute('data-label') === input.value) {
        found = chosen;
      } else {
        var same = [];
        each(list.querySelectorAll('li[data-label]'), function (o) {
          if (o.getAttribute('data-label') === input.value) { same.push(o); }
        });
        found = same.length === 1 ? same[0] : null; // the words name one choice only
      }
      chosen = found;
      si.value = found ? found.getAttribute('data-si') || '' : '';
      sku.value = found ? found.getAttribute('data-sku') || '' : '';
      return found;
    };
    var c = combo(input, list, {
      options: options,
      choose: function (li) {
        if (li.getAttribute('data-add') === '1') {
          openPanel(panel, function (p) {
            var typed = input.value.trim();
            var digits = /^[0-9 ]{6,64}$/.test(typed);
            var target = p.querySelector('input[name="' + (digits ? 'item_barcode' : 'item_name') + '"]');
            if (target && target.value === '' && typed !== '' && !pick()) { target.value = digits ? typed.replace(/ /g, '') : typed; }
          });
          return;
        }
        if (g) {
          g.take(li); // the lines' grid: a new line, filled in place
          return;
        }
        chosen = li;
        input.value = li.getAttribute('data-label') || '';
        input.dispatchEvent(new window.Event('input', { bubbles: true }));
      },
      enter: function (ev, open) {
        if (g && !offline) {
          // The lines' grid: Enter never sends the form; a scan (or words) with Enter takes the one item the products route answers with,
          // asked at once (the scanner's Enter comes before the 300 ms); several: the list; none: said under the box.
          if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.shiftKey) {
            return;
          }
          ev.preventDefault();
          var v = input.value.trim();
          if (v.length < 2) {
            c.close();
            return;
          }
          if (answered === keyFor(v)) {
            var all = items();
            if (all.length === 1) {
              c.close();
              g.take(all[0], true); // a scan: its line, the cursor kept in the box for the next one
            } else {
              c.unshut();
              c.open();
            }
            return;
          }
          waiting = true;
          window.clearTimeout(timer);
          load(v);
          return;
        }
        if (open) {
          c.close(); // nothing marked in the open list: Enter adds what the box says, as without the script
        }
      },
    });
    draw(list.querySelectorAll('li[data-label]')); // the choice the page drew (kept after a refusal) is drawn as any other
    pick();
    var grid = input.closest ? input.closest('table[data-kg-grid]') : null;
    if (grid) {
      g = docGrid(grid, {
        input: input,
        list: list,
        base: base,
        keyFor: keyFor,
        say: say,
        marked: function () { return c.isOpen() ? list.querySelector('li.is-active[role="option"]:not([aria-disabled="true"])') : null; },
        choose: function (li) { c.choose(li); },
        clear: function () { // the line is filled: the box is empty again, ready for the next item
          window.clearTimeout(timer);
          turn++;
          asked = null;
          answered = null;
          waiting = false;
          input.value = '';
          chosen = null;
          si.value = '';
          sku.value = '';
          draw([]);
          say('');
          c.close();
        },
      });
    }
    // Alt+C in the box (Tally's "create on the fly"): "+ Add new item" with what was typed, for who may add one.
    kb.boxes.push({ input: input, addNew: function () {
      var add = list.querySelector('li[data-add="1"]');
      if (!add) {
        draw([]);
        add = list.querySelector('li[data-add="1"]');
      }
      if (!add) {
        return false;
      }
      c.choose(add);
      return true;
    } });
    var load = function (q) {
      var key = keyFor(q);
      if (key === asked) {
        return;
      }
      asked = key;
      var mine = ++turn;
      say(input.getAttribute('data-loading') || '');
      fragment(base + key, '[data-po-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          draw(node.querySelectorAll('ul[data-po-choices] > li[data-label]'));
          answered = key;
          var says = node.querySelector('[data-po-says]');
          say(says ? says.textContent.trim() : '');
          if (waiting && g) {
            waiting = false;
            var all = items();
            if (all.length === 1) {
              c.close();
              g.take(all[0], true); // a scan with Enter: the one item, in a new line; the cursor kept in the box for the next one
              return;
            }
            c.unshut();
          }
          c.open(); // (only while the box has the focus)
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          asked = null; // the next key asks again
          waiting = false;
          draw([]);
          say(input.getAttribute('data-failed') || '');
          if (g) {
            offline = true; // Add is back (its words say "press Add"), as without the script
            g.offline();
          }
        });
    };
    input.addEventListener('input', function () {
      window.clearTimeout(timer);
      turn++; // the words changed: no answer asked for before them is drawn
      asked = null;
      answered = null;
      waiting = false;
      c.unshut();
      if (pick()) {
        say('');
        return; // a choice: nothing more is looked for while the box names it
      }
      draw([]); // the words changed: the choices on show were for other words
      var v = input.value.trim();
      if (v.length < 2) {
        say('');
        return; // one letter finds too much: wait for the next
      }
      timer = window.setTimeout(function () { load(v); }, 300);
    });
    if (supplier) {
      supplier.addEventListener('change', function () {
        // Another supplier: a choice of the last one's products goes (their supply is that supplier's), and its own are asked for anew.
        window.clearTimeout(timer);
        turn++;
        asked = null;
        if (si.value !== '' || sku.value !== '') {
          input.value = '';
        }
        draw([]);
        pick();
      });
    }
  });

  // What Confirm asks about (po_free_ask, docs/decisions.md SP10): the page opens at its top, the question and its tick in sight. The browser
  // alone would scroll to the first price box to type in (autofocus), on a long order far under the question. The cursor goes in that box only
  // when it is in sight too (not under the bar at the bottom: the page's scroll-padding), else on the question; nothing scrolls for it.
  (function () {
    var ask = document.getElementById('po-free');
    var box = ask ? document.querySelector('input[data-kg-cell="price"][autofocus]') : null;
    var on = document.activeElement;
    if (!ask || (on && on !== box && on !== document.body && on !== document.documentElement)) {
      return; // no question on the page, or the person is in a box already
    }
    var pad = window.getComputedStyle(document.documentElement);
    var top = parseFloat(pad.scrollPaddingTop) || 0;
    var bottom = window.innerHeight - (parseFloat(pad.scrollPaddingBottom) || 0);
    var seen = function (el) { var r = el.getBoundingClientRect(); return r.top >= top && r.bottom <= bottom; };
    window.scrollTo(0, 0);
    if (!seen(ask)) {
      ask.scrollIntoView({ block: 'nearest' });
    }
    if (box && seen(box)) {
      box.focus({ preventScroll: true });
      return;
    }
    ask.setAttribute('tabindex', '-1');
    ask.focus({ preventScroll: true });
  })();

  // The supplier invoice's "From" (docs/decisions.md PV): every open delivery and order, each naming its supplier (data-supplier), so the
  // plain select works without the script; here only the chosen supplier's are offered (the others hidden and switched off), and a choice
  // of another supplier's goes when the supplier changes. The server refuses another supplier's document anyway.
  each(document.querySelectorAll('select[data-pi-from]'), function (from) {
    var supplier = document.getElementById('po-supplier');
    var keep = function () {
      var chosen = supplier ? supplier.value : '';
      each(from.querySelectorAll('option[data-supplier]'), function (o) {
        var off = chosen !== '' && o.getAttribute('data-supplier') !== chosen;
        o.hidden = off;
        o.disabled = off;
        if (off && o.selected) {
          from.value = '';
        }
      });
      each(from.querySelectorAll('optgroup'), function (g) {
        g.hidden = g.querySelector('option:not([disabled])') === null;
      });
    };
    keep();
    if (supplier) {
      supplier.addEventListener('change', keep);
    }
  });

  // The supplier invoice's due date (docs/decisions.md PV): the invoice date plus the supplier's payment terms in days (data-terms: on the
  // supplier's option, or on the box when the supplier is fixed), while the box is empty or still holds the date filled for the person
  // (data-auto); once the person types in it, or clears it, it is theirs (the Codex review of 6418b15, finding 4). The new page's
  // due_shown says what the box showed, so a date cleared on purpose is not filled again by the server. No terms: left as it is.
  each(document.querySelectorAll('input[data-pi-due]'), function (due) {
    var form = due.form;
    var date = form ? form.querySelector('input[name="invoice_date"]') : null;
    var shown = form ? form.querySelector('input[type="hidden"][name="due_shown"]') : null;
    var supplier = document.getElementById('po-supplier');
    // A page drawn again after a refusal with the box cleared by the person (due_shown kept, the box empty) starts as theirs (the Codex
    // review of 8f6fbb7, M2; PV32): a new invoice date does not fill it again.
    var typed = !!(shown && shown.value !== '' && due.value === '');
    var auto = due.getAttribute('data-auto') === '1' ? due.value : null;
    if (!date) {
      return;
    }
    var terms = function () {
      var o = supplier && supplier.selectedIndex >= 0 ? supplier.options[supplier.selectedIndex] : null;
      var t = o ? o.getAttribute('data-terms') : due.getAttribute('data-terms');
      return t !== null && /^[0-9]{1,4}$/.test(t) ? parseInt(t, 10) : null;
    };
    var hint = form ? form.querySelector('[data-pi-due-hint]') : null;
    var say = function () {
      // "From the supplier's terms: 30 days." (the words from the page), shown only while the supplier chosen has terms.
      var days = terms();
      if (hint) {
        hint.hidden = days === null;
        hint.textContent = (hint.getAttribute('data-words') || '').replace('%s', String(days));
      }
    };
    var fill = function () {
      var days = terms();
      var m = /^([0-9]{4})-([0-9]{2})-([0-9]{2})$/.exec(date.value);
      if (typed || days === null || !m || (due.value !== '' && due.value !== auto)) {
        return;
      }
      var d = new Date(Date.UTC(parseInt(m[1], 10), parseInt(m[2], 10) - 1, parseInt(m[3], 10) + days));
      var two = function (n) { return (n < 10 ? '0' : '') + n; };
      due.value = d.getUTCFullYear() + '-' + two(d.getUTCMonth() + 1) + '-' + two(d.getUTCDate());
      auto = due.value;
      if (shown) {
        shown.value = due.value;
      }
    };
    due.addEventListener('input', function () { typed = true; });
    date.addEventListener('change', fill);
    if (supplier) {
      supplier.addEventListener('change', fill);
      supplier.addEventListener('change', say);
    }
  });

  // The supplier invoice's "Posting date" and "Posting time" (docs/decisions.md KG27, KG32, KG33, KG36; pack J's "make it final later"):
  // two fields of the editor's form (submit_date, submit_time, UK). The SERVER decides what the main button does: both typed, it saves the
  // draft and sets the time (a time gone refused under them), never "make final now"; one without the other is refused too; both empty, it
  // asks first (KG36: only "Make final now", post_now_confirmed=1, makes it final now). So the script says it: the button reads "Schedule"
  // while either is typed, the line under them says when the stock goes to the websites, and with both empty the main button opens the
  // question in the page. The button is found each time (a save without reload draws the head again, "kg-swapped").
  each(document.querySelectorAll('input[data-kg-posting-date]'), function (date) {
    var set = date.closest('fieldset');
    var time = set ? set.querySelector('input[data-kg-posting-time]') : null;
    if (!time) {
      return;
    }
    var sched = set.querySelector('[data-kg-sched]');
    var finalButton = function () { return document.querySelector('button[data-kg-final]'); };
    var london = function () {
      try {
        var p = new window.Intl.DateTimeFormat('en-GB', { timeZone: 'Europe/London', year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit',
          minute: '2-digit', hour12: false }).formatToParts(new Date());
        var v = {};
        each(p, function (x) { v[x.type] = x.value; });
        return v.year + '-' + v.month + '-' + v.day + 'T' + v.hour + ':' + v.minute;
      } catch (e) {
        return '';
      }
    };
    var typed = function () { return date.value !== '' && time.value !== '' ? date.value + 'T' + time.value.slice(0, 5) : ''; };
    var later = function () { var t = typed(); return t !== '' && t > london(); };
    // Something typed the browser cannot read (a date or time half typed: its value is '', validity.badInput), or one without the other
    // (the Codex re-check of 54cf4cf, finding A; KG35): never "make final now".
    var badInput = function (el) { return !!(el.validity && el.validity.badInput); };
    var bad = function () { return badInput(date) || badInput(time) || (date.value === '') !== (time.value === ''); };
    var empty = function () { return date.value === '' && time.value === '' && !badInput(date) && !badInput(time); };
    var say = function (on) {
      var err = set.querySelector('#kg-posting-error');
      if (on && !err) {
        err = document.createElement('p');
        err.className = 'field-error';
        err.id = 'kg-posting-error';
        set.insertBefore(err, sched || null);
      }
      if (err) {
        err.textContent = on ? set.getAttribute('data-kg-partial') || '' : '';
        err.hidden = !on;
      }
      each([date, time], function (el) {
        if (on) {
          el.setAttribute('aria-invalid', 'true');
          el.setAttribute('aria-describedby', 'kg-posting-error');
        } else {
          el.removeAttribute('aria-invalid');
        }
      });
    };
    kb.postingBad = bad;
    // Any send of the editor's form (a button, Enter, Ctrl+S) with the posting time half there: stopped, said under the fields, nothing sent.
    var form = date.form;
    document.addEventListener('submit', function (ev) {
      if (ev.target !== form || !bad()) {
        return;
      }
      ev.preventDefault();
      if (ev.stopImmediatePropagation) {
        ev.stopImmediatePropagation();
      }
      say(true);
      date.focus();
    }, true);
    // "Make it final now? The stock goes to the websites now." (docs/decisions.md KG36; the Codex re-check of f4358b7: round after round found
    // another step that lost a typed posting time, and the next press of the main button then made the invoice final at once.) The main
    // button with both boxes empty sends nothing: the question the server draws shut in the form (data-kg-ask-final) opens, in the page,
    // never a browser dialog, its Cancel taking the cursor (Enter twice is never "final"). Only its "Make final now" (data-kg-confirm-now:
    // post_now_confirmed=1, as the "..."'s) sends the form; the server refuses a "make final" without it (or a time to come) and draws the
    // same question open, so without the script it is asked too. Cancel, Esc, a time typed or any other send shut it; while a save is on its
    // way "Make final now" waits (pressed again after it).
    var ask = form ? form.querySelector('[data-kg-ask-final]') : null;
    var shutAsk = function () {
      if (ask) {
        ask.hidden = true;
      }
    };
    if (ask) {
      var cancel = ask.querySelector('[data-kg-ask-cancel]');
      var stop = function (ev) {
        ev.preventDefault();
        if (ev.stopImmediatePropagation) {
          ev.stopImmediatePropagation();
        }
      };
      document.addEventListener('submit', function (ev) {
        if (ev.target !== form || ev.defaultPrevented) {
          return;
        }
        var by = ev.submitter || null;
        if (by && by.hasAttribute('data-kg-final') && empty()) {
          if (kb.grid && kb.grid.chosen && !kb.grid.chosen()) {
            stop(ev); // words in an item box that are no item: said first, nothing is asked yet
            return;
          }
          stop(ev);
          ask.hidden = false;
          (cancel || ask).focus();
          return;
        }
        if (by && by.hasAttribute('data-kg-confirm-now')) {
          if (kb.busy) {
            stop(ev);
          }
          return;
        }
        shutAsk();
      }, true);
      var back = function (ev) {
        ev.preventDefault();
        shutAsk();
        date.focus();
      };
      if (cancel) {
        cancel.addEventListener('click', back);
      }
      ask.addEventListener('keydown', function (ev) {
        if (ev.key === 'Escape') {
          back(ev);
        }
      });
    }
    // "How its goods come in" (pack J) needs nothing here: its choices and its Save belong to this form (form="pi-form", the Save's
    // formaction its own route), so the posting date, time and clock typed go with it as the browser sends them, script or not, and the
    // guard above stops it half typed as every send of this form (docs/decisions.md KG37; KG36's copy into a form of its own is gone).
    var show = function () {
      var b = finalButton();
      if (b) {
        // "Save and make final" only while both boxes are truly empty; anything else is a time (or not yet one): "Schedule".
        b.textContent = empty() ? b.getAttribute('data-kg-final-words') || b.textContent : (sched ? sched.getAttribute('data-schedule') || '' : '');
      }

      if (sched) {
        // "Stock goes to the websites: 07 Nov 2026, 18:00 (UK). Until then it stays a draft." while the time is still to come.
        var shown = '';
        try {
          shown = new Date(date.value + 'T12:00:00Z').toLocaleDateString('en-GB', { day: '2-digit', month: 'short', year: 'numeric', timeZone: 'UTC' }) + ', ' + time.value.slice(0, 5);
        } catch (e) {
          shown = date.value + ' ' + time.value;
        }
        sched.textContent = (sched.getAttribute('data-words') || '').replace('%s', shown);
        sched.hidden = !later();
      }
    };
    var edited = function () {
      show();
      if (!bad()) {
        say(false); // put right: the words under the fields go (a refusal's too, once the person changes the time)
      }
      if (!empty()) {
        shutAsk(); // a time typed: the main button schedules, the question no longer applies (KG36)
      }
    };
    each(['input', 'change', 'blur'], function (type) {
      date.addEventListener(type, edited);
      time.addEventListener(type, edited);
    });
    document.addEventListener('kg-swapped', show);
    show();
  });

  // Lines to place (Approvals › From the stores, docs/decisions.md LQ4): a row's "Item in CW" is the order page's dropdown. Without the script
  // it is the text box for the item's CW code (the server reads `item` as it always did). Here: typing a name, a barcode or a CW number (2
  // characters or more, 300 ms after the last key; at once with Enter, so a scan is looked up when the scanner sends Enter) asks the items route
  // (the read-only fragment at data-options) for the items it names, each with its CW code and its stock; a choice puts its CW code in the box,
  // which the row's form sends, and shows it as a green "picked" chip with "Change" (the box back, empty). The item a usable barcode or a CW
  // number names exactly (the fragment's data-exact) is chosen by Enter; words never are.
  // The list ends with "+ Add new item" (the new item page, the line's name filled in) or the line naming whom to ask. Place with words that
  // are no choice and no CW code says the page's words (data-choose) and sends nothing. A refused answer's item comes back picked
  // (data-picked). Every word comes from the page.
  each(document.querySelectorAll('input[data-lq-pick]'), function (input) {
    var base = input.getAttribute('data-options') || '';
    var cell = input.parentNode;
    var form = input.form;
    var list = cell ? cell.querySelector('ul[data-lq-list]') : null;
    var chip = cell ? cell.querySelector('[data-lq-chip]') : null;
    var chipName = chip ? chip.querySelector('[data-lq-chip-name]') : null;
    var change = chip ? chip.querySelector('button[data-lq-change]') : null;
    var note = cell ? cell.querySelector('[data-lq-note]') : null;
    if (base.indexOf('/ui/queues/suspense/items?') !== 0 || !form || !list || !list.id || !chip || !chipName || !change || !note || !window.fetch || !window.DOMParser) {
      return;
    }
    var link = cell.querySelector('[data-lq-add-link]');
    if (link) {
      link.hidden = true; // said as the list's last line
    }
    input.removeAttribute('maxlength'); // a name is typed here; what the form sends is the CW code of the item chosen
    input.placeholder = input.getAttribute('data-placeholder') || input.placeholder;
    var timer = 0;
    var turn = 0;
    var say = function (text) {
      note.textContent = text;
      note.hidden = text === '';
    };
    var options = function () { return list.querySelectorAll('li[role="option"]:not([aria-disabled="true"])'); };
    var draw = function (from) {
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      var n = 0;
      each(from, function (o) {
        var li = document.createElement('li');
        li.id = list.id + '-' + n++;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        each(['data-label', 'data-code'], function (name) {
          li.setAttribute(name, o.getAttribute(name) || '');
        });
        var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
        twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
        list.appendChild(li);
      });
      lastLine(input, list, n);
      c.mark(-1);
    };
    // The item chosen: its CW code in the box (the form sends it), the box hidden behind the chip naming it.
    var picked = function (label) {
      window.clearTimeout(timer);
      turn++;
      say('');
      chipName.textContent = label;
      chip.hidden = false;
      input.hidden = true;
    };
    var c = combo(input, list, {
      options: options,
      choose: function (li) {
        if (li.getAttribute('data-add') === '1') {
          var href = input.getAttribute('data-add-href') || '';
          if (href.indexOf('/ui/items/new') === 0) {
            window.location.href = href;
          }
          return;
        }
        input.value = li.getAttribute('data-code') || '';
        picked(li.getAttribute('data-label') || input.value);
      },
      enter: function (ev) {
        ev.preventDefault(); // Enter in the box never sends the row: it looks the words up now (a scanner's Enter), and one item found is chosen
        window.clearTimeout(timer);
        load(input.value.trim(), true);
      },
    });
    var load = function (q, enter) {
      if (q.length < 2) {
        return;
      }
      var mine = ++turn;
      say(input.getAttribute('data-loading') || '');
      fragment(base + 'q=' + encodeURIComponent(q), '[data-lq-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          var found = node.querySelectorAll('ul[data-lq-choices] > li[data-code]');
          draw(found);
          var says = node.querySelector('[data-lq-says]');
          say(says ? says.textContent.trim() : '');
          if (enter && found.length === 1 && node.getAttribute('data-exact') === '1') {
            c.choose(options()[0]); // a usable barcode or a CW number names its item exactly (LQ9); words are never chosen for the person
            return;
          }
          c.open(); // (only while the box has the focus)
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          draw([]);
          say(input.getAttribute('data-failed') || '');
        });
    };
    input.addEventListener('input', function () {
      window.clearTimeout(timer);
      turn++; // the words changed: no answer asked for before them is drawn
      c.unshut();
      draw([]);
      var v = input.value.trim();
      if (v.length < 2) {
        say('');
        return;
      }
      timer = window.setTimeout(function () { load(v, false); }, 300);
    });
    change.addEventListener('click', function () {
      chip.hidden = true;
      input.hidden = false;
      input.value = '';
      draw([]);
      input.focus();
    });
    // Place with words in the box that are no item chosen and no CW code: asked before the "send once" of every form (the capture phase),
    // so a submit stopped here never leaves its button disabled.
    document.addEventListener('submit', function (ev) {
      var v = input.value.trim();
      if (ev.target !== form || input.hidden || v === '' || /^cw-?[0-9]{1,10}$/i.test(v)) {
        return; // an item chosen (the chip), a CW code typed, or nothing (the box is required: the browser says so)
      }
      ev.preventDefault();
      say(input.getAttribute('data-choose') || '');
      input.focus();
    }, true);
    draw([]);
    if (input.getAttribute('data-picked')) {
      picked(input.getAttribute('data-picked'));
    }
  });

  // Coming back with the back button must not leave a disabled button behind.
  window.addEventListener('pageshow', function (ev) {
    if (ev.persisted) {
      each(document.querySelectorAll('button[type="submit"]'), function (b) { b.disabled = false; });
    }
  });

  // A file input with a size limit: a camera photo larger than the limit is made smaller in the browser (JPEG, at most 2400 px),
  // anything else too large is refused here instead of by the server after the upload (its words: data-too-big, English if none).
  var shrinkOnPick = function (input) {
    var max = parseInt(input.getAttribute('data-max-bytes'), 10) || 2097152;
    input.addEventListener('change', function () {
      var said = input.parentNode ? input.parentNode.querySelector('[data-said]') : null;
      if (said) { said.textContent = ''; }
      var file = input.files && input.files[0];
      if (!file || file.size <= max) {
        return;
      }
      var tooBig = function () {
        tell(input.parentNode, input.getAttribute('data-too-big') || ('This file is too big: at most ' + (max / 1048576).toFixed(0) + ' MB. Choose a smaller one.'));
        input.value = '';
      };
      // createImageBitmap decodes the file without a blob: or data: URL (the CSP allows images from this site only).
      if (!/^image\/(jpeg|png)$/.test(file.type) || typeof window.DataTransfer !== 'function' || typeof window.createImageBitmap !== 'function') {
        tooBig();
        return;
      }
      var form = input.form;
      if (form) { form.setAttribute('data-busy', '1'); }
      var done = function () { if (form) { form.removeAttribute('data-busy'); } };
      window.createImageBitmap(file).then(function (img) {
        var scale = Math.min(1, 2400 / Math.max(img.width, img.height));
        var canvas = document.createElement('canvas');
        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);
        canvas.getContext('2d').drawImage(img, 0, 0, canvas.width, canvas.height);
        var quality = 0.85;
        var tryOnce = function () {
          canvas.toBlob(function (blob) {
            if (blob && blob.size > max && quality > 0.45) {
              quality -= 0.15;
              tryOnce();
              return;
            }
            done();
            if (!blob || blob.size > max) {
              tooBig();
              return;
            }
            var dt = new window.DataTransfer();
            dt.items.add(new File([blob], file.name.replace(/\.[^.]+$/, '') + '.jpg', { type: 'image/jpeg' }));
            input.files = dt.files;
          }, 'image/jpeg', quality);
        };
        tryOnce();
      }, function () {
        done();
        tooBig();
      });
    });
  };
  each(document.querySelectorAll('input[type="file"][data-max-bytes]'), shrinkOnPick);

  // A scanner ends with Enter: in a field marked data-enter="next" (the bench's stamp code) it moves on instead of saving the page.
  var enterNext = function (field) {
    field.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') {
        return;
      }
      ev.preventDefault();
      var fields = Array.prototype.filter.call(field.form ? field.form.elements : [], function (el) {
        return !el.disabled && el.type !== 'hidden' && typeof el.focus === 'function' && el.offsetParent !== null;
      });
      var i = fields.indexOf(field);
      if (i >= 0 && fields[i + 1]) { fields[i + 1].focus(); }
    });
  };
  each(document.querySelectorAll('[data-enter="next"]'), enterNext);

  // Goods in on one page (docs/decisions.md GV): the script only fills the page's one form and shows what it did; every press works
  // without it (the row's "All fine" sends the form, "Problem" is a link to its panel row, opened by CSS :target). Since 7 Nov 2026 the
  // lines are a standard grid (GW, below: giGrid) and Save is sent without leaving the page, so the form's own parts are wired by giWire(),
  // again after each save that put the server's answer in place.
  var giTones = ['waiting', 'done', 'needs', 'blocked', 'review', 'info', 'off'];
  var giTone = function (el, tone) {
    if (!el) { return; }
    giTones.forEach(function (t) { el.classList.remove(t); });
    el.classList.add(tone);
  };
  var giPanel = function (no) { return document.getElementById('gi-p-' + no); };
  var giOpen = function (no, open) {
    var panel = giPanel(no);
    if (!panel) { return; }
    panel.classList.toggle('open', open);
    each(document.querySelectorAll('a[data-gi-panel][aria-controls="gi-p-' + no + '"]'), function (a) { a.setAttribute('aria-expanded', open ? 'true' : 'false'); });
  };
  // What to do with the items without a stamp (and the supplier's proof) is asked only when some have none, or the pack has no stamp.
  var giStampOnly = function (no) {
    var panel = giPanel(no);
    var row = document.getElementById('line-' + no);
    if (!panel) { return; }
    var count = panel.querySelector('input[data-unstamped]');
    var duty = row ? row.querySelector('select[data-gi-duty]') : null;
    var some = (count && parseInt(count.value, 10) > 0) || (duty && duty.value === 'none');
    each(panel.querySelectorAll('[data-unstamped-only]'), function (el) { el.hidden = !some; });
  };
  // "N lines still to check" in the bar follows the ticks of this page (the server's figure counts every page).
  var giLeft = null;
  var giStart = {};
  var giCount = function () {
    if (!giLeft) { return; }
    var left = parseInt(giLeft.getAttribute('data-gi-left'), 10) || 0;
    Object.keys(giStart).forEach(function (no) {
      var box = document.querySelector('input[name="b_' + no + '_ok"]');
      var now = !!(box && box.checked);
      if (now && !giStart[no]) { left--; }
      if (!now && giStart[no]) { left++; }
    });
    left = Math.max(0, left);
    giLeft.textContent = left === 0 ? (giLeft.getAttribute('data-none') || '') : left === 1 ? (giLeft.getAttribute('data-one') || '')
      : (giLeft.getAttribute('data-many') || '%s').replace('%s', String(left));
  };
  var giSaid = function (text) {
    var said = document.getElementById('gi-scan-said');
    if (said) { said.textContent = text; }
  };
  var giNorm = function (v) { v = String(v || '').trim().toLowerCase(); return /^[0-9]+$/.test(v) ? v.replace(/^0+/, '') : v; };
  // The scan box finding a line of this page by a code (its CW number, supplier code or a barcode): highlighted, its "All fine" or "Open"
  // focused, said under the box. False when no line of this page has it.
  var giFind = function (value) {
    var scan = document.getElementById('gi-scan');
    var want = giNorm(value);
    var hit = null;
    each(document.querySelectorAll('tr.gi-row[data-codes]'), function (row) {
      row.classList.remove('found');
      if (!hit && !row.hidden && (row.getAttribute('data-codes') || '').split(/\s+/).map(giNorm).indexOf(want) >= 0) {
        hit = row;
      }
    });
    if (!hit || want === '') {
      return false;
    }
    hit.classList.add('found');
    if (hit.scrollIntoView) { hit.scrollIntoView({ block: 'center' }); }
    var go = hit.querySelector('button[data-gi-fine], a[data-gi-panel]');
    if (go) { go.focus(); }
    var name = hit.querySelector('.o-name');
    giSaid(((scan && scan.getAttribute('data-found')) || '%s: %s').replace('%s', hit.getAttribute('data-gi-line') || '').replace('%s', name ? name.textContent.trim() : ''));
    if (scan) { scan.value = ''; }
    return true;
  };
  // CW-1237 (docs/decisions.md GIP1): a line's price a pack follows its items a pack (the line's "Items a pack" box, an item not set up with the
  // supplier), so its price an item stays what it was: £2.75 each, now packs of 5: £13.75 a pack. A price the person types afterwards is
  // theirs. The price box keeps the price it moves from (data-gi-base, for data-gi-base-upp items), so going 5 -> 1 -> 6 never drifts by a
  // rounding; line_N_price_upp tells the server which pack the price sent is for (ReceivingController::pricePerPackKept: without the script
  // the server moves it itself). "= £2.75 each" beside the box follows both. Figures as the server reads them (4 decimals, half-up).
  var giE4 = function (v) {
    var m = /^([0-9]{0,10})(?:\.([0-9]{1,4}))?$/.exec(String(v).replace(/[,£\s\u00a0]/g, ''));
    if (!m || (m[1] === '' && m[2] === undefined)) { return null; }
    return parseInt(m[1] || '0', 10) * 10000 + parseInt(((m[2] || '') + '0000').slice(0, 4), 10);
  };
  var giPrice4 = function (e4) { // PoMath::price: 2 decimals, or up to 4 when it has them
    var f = ('000' + (e4 % 10000)).slice(-4).replace(/0+$/, '');
    while (f.length < 2) { f += '0'; }
    return Math.floor(e4 / 10000) + '.' + f;
  };
  // An items a pack as the server reads it (PoLinesFile::wholeNumber: "5", "5.0", "1,000"; the final review of 4cc9ae48, #2), 1 to 100,000.
  var giUpp = function (v) {
    var m = /^([0-9]{1,12})(?:\.0+)?$/.exec(String(v).replace(/,/g, '').replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ''));
    var n = m ? parseInt(m[1], 10) : 0;
    return n >= 1 && n <= 100000 ? n : null;
  };
  var giPriceFollows = function (ptr) {
    var no = ptr.getAttribute('data-gi-price');
    var box = ptr.querySelector('input[data-kg-cell="price"]');
    var forUpp = ptr.querySelector('input[data-gi-price-upp]');
    var eachEl = ptr.querySelector('[data-gi-each]');
    var uppBox = document.querySelector('input[name="line_' + no + '_upp"]');
    var row = document.getElementById('line-' + no);
    if (!box) { return; }
    var uppNow = function () {
      return (uppBox ? giUpp(uppBox.value) : null) || giUpp((row && row.getAttribute('data-kg-upp')) || '1') || 1;
    };
    var showEach = function () {
      if (!eachEl) { return; }
      var p = giE4(box.value);
      var u = uppNow();
      eachEl.textContent = p !== null && u > 1 ? (eachEl.getAttribute('data-words') || '%s').replace('%s', giPrice4(Math.floor((2 * p + u) / (2 * u)))) : '';
    };
    if (uppBox && forUpp) {
      uppBox.addEventListener('input', function () {
        var u = giUpp(uppBox.value);
        var raw = box.getAttribute('data-gi-base') || '';
        var base = giE4(raw);
        var baseUpp = giUpp(box.getAttribute('data-gi-base-upp') || '');
        if (u !== null && base !== null && baseUpp !== null && base * u < 1e15) {
          box.value = u === baseUpp ? raw : giPrice4(Math.floor((2 * base * u + baseUpp) / (2 * baseUpp)));
          forUpp.value = String(u);
        }
        showEach();
      });
    }
    box.addEventListener('input', function () {
      box.setAttribute('data-gi-base', box.value);
      box.setAttribute('data-gi-base-upp', String(uppNow()));
      if (forUpp) { forUpp.value = String(uppNow()); }
      showEach();
    });
    showEach();
  };
  var giWire = function (root) {
    // The form says the script drew it (docs/decisions.md GIP1): the server then takes line_N_price_upp as the pack each price sent is for.
    var drawn = root.querySelector('input[name="gi_script"]');
    if (drawn) { drawn.value = '1'; }
    giLeft = document.querySelector('[data-gi-left]');
    giStart = {};
    each(root.querySelectorAll('tr.gi-row[data-gi-line]'), function (row) {
      var no = row.getAttribute('data-gi-line');
      var box = document.querySelector('input[name="b_' + no + '_ok"]');
      giStart[no] = !!(box && box.checked);
      giStampOnly(no);
    });
    each(root.querySelectorAll('tr.gi-panel input[type="checkbox"]'), function (box) {
      if (/^b_[0-9]+_ok$/.test(box.name)) { box.addEventListener('change', giCount); }
    });
    // "Problem" / "Open": the panel opens on its row (the address does not change). The link is in the Tab order: Enter on it opens the panel
    // from the keyboard, the cursor in its first box (docs/decisions.md GW2); Esc in the panel shuts it, the cursor back on the link.
    each(root.querySelectorAll('a[data-gi-panel]'), function (a) {
      a.addEventListener('click', function (ev) {
        var no = (a.getAttribute('aria-controls') || '').replace('gi-p-', '');
        var panel = giPanel(no);
        if (!panel) { return; }
        ev.preventDefault();
        var open = !panel.classList.contains('open');
        giOpen(no, open);
        if (open) {
          var first = panel.querySelector('input:not([type="hidden"]), select, textarea');
          if (first) { first.focus(); }
        }
      });
    });
    // "All fine": the line ticked with no problem, in the page (nothing is sent until Save or Book in). A duty line needs its stamp
    // answer first; "No stamp" is a problem, so its panel opens instead.
    each(root.querySelectorAll('button[data-gi-fine]'), function (b) {
      b.addEventListener('click', function (ev) {
        var no = b.getAttribute('data-gi-fine');
        var row = document.getElementById('line-' + no);
        var box = document.querySelector('input[name="b_' + no + '_ok"]');
        var mark = document.querySelector('input[name="b_' + no + '_fine"]');
        if (!row || !box || !mark) { return; }
        ev.preventDefault();
        var duty = row.querySelector('select[data-gi-duty]');
        var why = row.querySelector('[data-gi-why]');
        if (kb.busy) {
          // A save is on its way: its answer is put in place of the page, so a tick now would be lost without a word (GW15). Said in the row.
          if (why) { why.textContent = b.getAttribute('data-wait') || 'Saving: press All fine again when it is saved.'; }
          return;
        }
        if (duty && duty.value === '') {
          // Refused: said in the row, next to the duty stamp cell, never in a browser dialog (GV11); the duty answer is focused where it is
          // (the page does not scroll, GV15).
          if (why) { why.textContent = b.getAttribute('data-needs-stamp') || 'Choose the duty stamp first.'; }
          duty.focus({ preventScroll: true });
          return;
        }
        if (duty && duty.value === 'none') {
          // "No stamp" is a problem: its panel opens under the row and the row says why; nothing else moves.
          if (why) { why.textContent = b.getAttribute('data-none-stamp') || 'No stamp: write below how many items have none.'; }
          giOpen(no, true);
          return;
        }
        if (why) { why.textContent = ''; }
        // All fine: the line ticked where it is; the page keeps its scroll position (GV15) and the focus stays on the button.
        var x = window.scrollX || window.pageXOffset || 0;
        var y = window.scrollY || window.pageYOffset || 0;
        ['short', 'over', 'damaged', 'wrong', 'unstamped'].forEach(function (k) {
          var f = document.querySelector('input[name="b_' + no + '_' + k + '"]');
          if (f) { f.value = '0'; }
        });
        mark.value = '1';
        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));
        var cell = row.querySelector('td.gi-check');
        giTone(cell, 'done');
        giTone(row, 'done');
        // The cell's pill takes the words (the status is a pill in its cell since the redesign, RD8); the cell keeps the tone.
        var pill = cell ? (cell.querySelector('.chip') || cell) : null;
        if (pill) { pill.textContent = cell.getAttribute('data-words') || pill.textContent; }
        giOpen(no, false);
        giStampOnly(no);
        if (typeof window.scrollTo === 'function') { window.scrollTo(x, y); }
      });
    });
    // A scanner's next code while a found line's "All fine" or "Open" has the cursor (the scan box puts it there: giFind): its characters go
    // to the scan box, so its Enter is a scan there, never a press of that line's button (docs/decisions.md GW8). Enter and Space stay the
    // button's, for a deliberate press.
    each(root.querySelectorAll('button[data-gi-fine], a[data-gi-panel]'), function (b) {
      b.addEventListener('keydown', function (ev) {
        var scan = document.getElementById('gi-scan');
        if (!scan || ev.defaultPrevented || ev.ctrlKey || ev.metaKey || ev.altKey || typeof ev.key !== 'string' || ev.key.length !== 1 || ev.key === ' ') {
          return;
        }
        ev.preventDefault();
        scan.focus();
        scan.value = ev.key;
        scan.dispatchEvent(new Event('input', { bubbles: true }));
      });
    });
    // The duty stamp answer colours its cell; "No stamp" opens the panel (count the items without one).
    each(root.querySelectorAll('select[data-gi-duty]'), function (s) {
      s.addEventListener('change', function () {
        var row = s.closest ? s.closest('tr.gi-row') : null;
        var no = row ? row.getAttribute('data-gi-line') : null;
        giTone(s.parentNode, s.value === '' ? 'waiting' : s.value === 'none' ? 'blocked' : 'done');
        var why = row ? row.querySelector('[data-gi-why]') : null;
        if (why && s.value !== '') { why.textContent = ''; }
        if (no && s.value === 'none') { giOpen(no, true); }
        if (no) { giStampOnly(no); }
      });
    });
    // A problem typed in a panel after "All fine" (or its tick taken off) is what is sent: the line is not "all fine" any more.
    each(root.querySelectorAll('tr.gi-panel'), function (panel) {
      var no = panel.id.replace('gi-p-', '');
      var unmark = function (ev) {
        var mark = document.querySelector('input[name="b_' + no + '_fine"]');
        var t = ev.target;
        if (!mark || !t || !t.name || (t.name === 'b_' + no + '_ok' && t.checked)) { return; }
        if (t.name.indexOf('b_' + no + '_') === 0) { mark.value = ''; }
      };
      panel.addEventListener('input', unmark);
      panel.addEventListener('change', unmark);
      panel.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Escape' || ev.defaultPrevented || !panel.classList.contains('open')) { return; }
        ev.preventDefault(); // Esc shuts the open panel (GW2); the cursor goes back to the line's "Problem" / "Open"
        giOpen(no, false);
        var link = document.querySelector('a[data-gi-panel][aria-controls="gi-p-' + no + '"]');
        if (link) { link.focus(); }
      });
    });
    each(root.querySelectorAll('tr.gi-panel input[data-unstamped]'), function (count) {
      count.addEventListener('input', function () {
        var panel = count.closest ? count.closest('tr.gi-panel') : null;
        if (panel) { giStampOnly(panel.id.replace('gi-p-', '')); }
      });
    });
    each(root.querySelectorAll('tr[data-gi-price]'), giPriceFollows);
  };
  // The scan box's Enter as before, when the grid's dropdown did not take it (someone who did not key the delivery, or no script for the
  // fetch): a code of a line of this page finds it; another code is added by the keyer (the form's first button, Add), or said not to be
  // on this delivery.
  var giScanPlain = function () {
    var giScan = document.getElementById('gi-scan');
    if (!giScan) {
      return;
    }
    giScan.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' || ev.defaultPrevented) {
        return;
      }
      if (giNorm(giScan.value) === '') {
        if (!giScan.hasAttribute('data-adds')) { ev.preventDefault(); }
        return;
      }
      if (giFind(giScan.value)) {
        ev.preventDefault();
        return;
      }
      if (giScan.hasAttribute('data-adds')) {
        return; // the keyer: Enter sends the form with its first button, Add
      }
      ev.preventDefault();
      giSaid((giScan.getAttribute('data-not-here') || '%s').replace('%s', giScan.value.trim()));
      giScan.value = '';
    });
  };
  // One save is one request: PHP takes at most data-max-total bytes of it (post_max_size; past it every field is lost) and data-max-files
  // files (max_file_uploads; past it the later ones are dropped, so one is kept back). Counted as the browser sends it (each field a
  // part with its boundary and header, each file its name and bytes); too much is said in the bar and not sent, so nothing typed is lost
  // (the Codex review of 5c070f8, GV19).
  var giPart = function (name, value) { return 100 + String(name).length + String(value).length; };
  each(document.querySelectorAll('form.gi-form[data-max-total]'), function (form) {
    form.addEventListener('submit', function (ev) {
      var max = parseInt(form.getAttribute('data-max-total'), 10) || 0;
      var maxFiles = parseInt(form.getAttribute('data-max-files'), 10) || 0;
      var total = 0;
      var files = 0;
      each(form.querySelectorAll('input, select, textarea'), function (f) {
        if (!f.name || f.disabled || f.type === 'submit' || f.type === 'button') { return; }
        if (f.type === 'file') {
          if (f.files && f.files[0]) {
            files++;
            total += giPart(f.name, f.files[0].name || '') + 80 + f.files[0].size;
          }
          return;
        }
        if ((f.type === 'checkbox' || f.type === 'radio') && !f.checked) { return; }
        total += giPart(f.name, f.value || '');
      });
      if (ev.submitter && ev.submitter.name) { total += giPart(ev.submitter.name, ev.submitter.value || ''); }
      var bar = form.querySelector('.doc-bar') || form;
      if (maxFiles > 0 && files > maxFiles - 1) {
        ev.preventDefault();
        tell(bar, form.getAttribute('data-files-words') || 'Too many files for one save: attach the others after saving.');
      } else if (max > 0 && total > max) {
        ev.preventDefault();
        tell(bar, form.getAttribute('data-total-words') || 'Too big together for one save: attach them one or two at a time.');
      }
    });
  });

  // Goods received as a standard grid (docs/decisions.md GW1-GW; the owner, 6 Nov 2026: "check all purchase order, purchase invoice, sales
  // order like this all form", Goods received first): a delivery's lines worked like the order's and the invoice's (KG), with the same keys
  // (the site's one table of keys, KEYS, calls into kb.grid): Tab and Enter box to box, Up / Down the same box on the line above or below,
  // Ctrl+Enter (Insert) the scan box (the delivery's "new line"), Ctrl+Delete the line the cursor is on (its keyer's, as the server allows;
  // "Line 3 removed." with Undo), Ctrl+S the page's Save (never "Book in"). The keyer's scan box is the site's one dropdown (combo()): a scan
  // with Enter, or a choice, naming one item makes a new line in place (what the delivery's Add would add, asked of its own route), or adds
  // to its line when it is on the delivery already, as Add does; a code of a line of this page still finds that line. The new lines go in
  // ONE field (new_lines) with every send of the form. Save (and Ctrl+S) is sent by the one fetch and the answer put in place (giSwap);
  // anything else is a plain post, as is the next Save after a failure. Without the script nothing of it runs: the page works as before.
  var giComboList = null;
  var giGrid = function (form) {
    var card = form.querySelector('section.gi-lines-card');
    var table = card ? card.querySelector('table.gi-lines[data-kg-grid]') : null;
    var scan = document.getElementById('gi-scan');
    var undoLine = card ? card.querySelector('[data-kg-undo-line]') : null;
    var undoText = undoLine ? undoLine.querySelector('[data-kg-undo-text]') : null;
    var undoButton = undoLine ? undoLine.querySelector('button[data-kg-undo]') : null;
    if (!table || !table.tBodies[0] || !scan || !undoLine || !undoText || !undoButton) {
      return null;
    }
    var body = table.tBodies[0];
    var field = form.querySelector('input[data-kg-field]');
    var tpl = card.querySelector('template[data-kg-row]');
    var keyer = table.hasAttribute('data-kg-keyer') && !!field && !!tpl && !!tpl.content && !!tpl.content.firstElementChild;
    var word = function (name) { return table.getAttribute('data-kg-' + name) || ''; };
    var words = function (name) { return table.getAttribute('data-gi-' + name) || ''; };
    var max = parseInt(word('max'), 10) || 0;
    var maxQty = parseInt(word('max-qty'), 10) || 1000000;
    var count = parseInt(word('count'), 10) || 0;
    var from = parseInt(word('from'), 10) || 1;
    var motion = !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var sending = false;
    var plain = false;
    var hold = kgHold(form);
    var whole = function (v) {
      var m = /^([0-9]{1,12})$/.exec(String(v).replace(/,/g, '').trim());
      return m ? parseInt(m[1], 10) : null;
    };
    var dirty = function () { form.setAttribute('data-dirty', '1'); };
    var flash = function (tr) {
      tr.classList.remove('kg-flash');
      if (motion) {
        tr.classList.add('kg-flash'); // a short soft highlight (app.css, KG's)
      }
    };
    var goTo = function (el) {
      if (!el) {
        return;
      }
      el.focus();
      if (el.select && el.tagName === 'INPUT') {
        el.select();
      }
    };
    // The lines on show, in order: the saved ones (a removed one is hidden until it is sent) and the new ones (a removed one is gone).
    var lines = function () {
      return Array.prototype.filter.call(body.querySelectorAll('tr[data-kg-row]'), function (tr) { return !tr.hidden && !tr.hasAttribute('data-kg-gone'); });
    };
    // A box the keys go to: in the page's sight (not in a shut panel, a shut fold or a hidden part) and not switched off.
    var on = function (el) {
      if (!el || el.disabled || el.type === 'hidden') {
        return false;
      }
      for (var p = el.parentNode; p && p !== form && p.nodeType === 1; p = p.parentNode) {
        if (p.hidden || (p.tagName === 'DETAILS' && !p.open)) {
          return false;
        }
        if (p.tagName === 'TR' && p.classList.contains('gi-panel') && !p.classList.contains('open') && !(window.location && window.location.hash === '#' + p.id)) {
          return false;
        }
      }
      return true;
    };
    var cells = function (scope) { return Array.prototype.filter.call(scope.querySelectorAll('[data-kg-cell]'), on); };
    var cellIn = function (tr, cell) { return tr ? tr.querySelector('[data-kg-cell="' + cell + '"]') : null; };
    var tableOf = function (el) { return el && el.closest ? el.closest('table') : null; };
    // The line a box belongs to: its row, the row of its panel, or of its line in the prices fold.
    var lineOf = function (el) {
      var tr = el && el.closest ? el.closest('tr') : null;
      if (!tr) {
        return null;
      }
      if (tr.hasAttribute('data-gi-panel-of')) {
        return document.getElementById('line-' + tr.getAttribute('data-gi-panel-of'));
      }
      if (tr.hasAttribute('data-gi-price')) {
        return document.getElementById('line-' + tr.getAttribute('data-gi-price'));
      }
      return tr.hasAttribute('data-kg-row') ? tr : null;
    };
    // The next box after (or before) one in its table, in the page's order; past the last box of the last line: the scan box.
    var step = function (from, by) {
      var all = cells(tableOf(from) || table);
      var i = all.indexOf(from);
      if (i < 0) {
        return null;
      }
      return i + by >= all.length ? scan : all[Math.max(0, i + by)];
    };
    // The lines' numbers: a saved line its number on the delivery (this page's from the first), closed up over the lines removed; a new
    // line after every line of the delivery (where the save puts it).
    var renumber = function () {
      var saved = 0;
      var added = 0;
      var gone = 0;
      each(body.querySelectorAll('tr[data-kg-line]'), function (tr) {
        if (tr.hidden || tr.hasAttribute('data-kg-gone')) { gone++; }
      });
      each(lines(), function (tr) {
        var n = tr.hasAttribute('data-kg-new') ? count - gone + (++added) : from + (saved++);
        var no = tr.querySelector('[data-kg-no]');
        if (no) { no.textContent = String(n); }
        var price = tr.hasAttribute('data-kg-line') ? form.querySelector('tr[data-gi-price="' + tr.getAttribute('data-kg-line') + '"] [data-kg-no]') : null;
        if (price) { price.textContent = String(n); }
      });
      var wrap = table.closest('.table-wrap');
      if (wrap && lines().length > 0) { wrap.removeAttribute('data-gi-none'); }
      var none = card.querySelector('[data-gi-none-hint]');
      if (none) { none.hidden = lines().length > 0; }
    };
    // A line out: a new one at once; a saved one hidden with its panel and its prices row, their fields switched off and its Got sent as 0
    // (the server's own way to take a line out: GoodsReceipts::saveDraft without it); Undo puts the last removal back.
    var undo = null;
    var hideUndo = function () {
      undoLine.hidden = true;
      undoText.textContent = '';
    };
    var removable = function (tr) {
      if (!keyer || !tr || !tr.hasAttribute('data-kg-row') || tr.hidden || tr.hasAttribute('data-kg-gone')) {
        return false;
      }
      return tr.hasAttribute('data-kg-new') || !!tr.querySelector('input[data-kg-cell="qty"][name]');
    };
    var takeOut = function (tr) {
      var u = { tr: tr, before: tr.nextSibling, parts: [], off: [], flag: null };
      if (tr.hasAttribute('data-kg-new')) {
        tr.setAttribute('data-kg-gone', '1');
        if (tr.parentNode) { tr.parentNode.removeChild(tr); }
        return u;
      }
      var no = tr.getAttribute('data-kg-line') || '';
      u.parts = [tr, giPanel(no), form.querySelector('tr[data-gi-price="' + no + '"]')].filter(function (x) { return !!x; });
      each(u.parts, function (part) {
        each(part.querySelectorAll('input[name], select[name], textarea[name]'), function (el) {
          if (!el.disabled) {
            el.disabled = true;
            u.off.push(el);
          }
        });
        part.hidden = true;
      });
      var flag = document.createElement('input');
      flag.type = 'hidden';
      flag.name = 'line_' + no + '_packs';
      flag.value = '0';
      flag.setAttribute('data-kg-flag', '1');
      tr.appendChild(flag);
      u.flag = flag;
      return u;
    };
    var putBack = function (u) {
      if (u.tr.hasAttribute('data-kg-new')) {
        u.tr.removeAttribute('data-kg-gone');
        if (u.before && u.before.parentNode === body) {
          body.insertBefore(u.tr, u.before);
        } else {
          body.appendChild(u.tr);
        }
        return;
      }
      if (u.flag && u.flag.parentNode) { u.flag.parentNode.removeChild(u.flag); }
      each(u.off, function (el) { el.disabled = false; });
      each(u.parts, function (part) { part.hidden = false; });
    };
    var removeLine = function (tr, cell) {
      if (sending || !removable(tr)) {
        return false;
      }
      var all = lines();
      var at = all.indexOf(tr);
      var next = all[at + 1] || null;
      undo = takeOut(tr);
      undoText.textContent = word('removed').replace('%s', tr.querySelector('[data-kg-no]') ? tr.querySelector('[data-kg-no]').textContent : String(at + 1));
      undoLine.hidden = false;
      dirty();
      renumber();
      goTo(next ? (cellIn(next, cell) || cells(next)[0] || scan) : scan);
      return true;
    };
    undoButton.addEventListener('click', function () {
      if (!undo || sending) {
        return;
      }
      var u = undo;
      undo = null;
      putBack(u);
      hideUndo();
      renumber();
      goTo(cellIn(u.tr, 'qty') || cells(u.tr)[0] || scan);
    });
    // A new line from what the scan box names: its item in its attributes (what the one field sends), its words, its packs.
    // $adds: the line adds to a line of the delivery already there (another page's, GW14): it makes no line, so the limit does not stop it (GW19).
    var addLine = function (it, packs, price, adds) {
      var gone = Array.prototype.filter.call(body.querySelectorAll('tr[data-kg-line]'), function (tr) { return tr.hidden; }).length;
      var made = Array.prototype.filter.call(body.querySelectorAll('tr[data-kg-new]'), function (tr) { return !tr.hasAttribute('data-gi-adds'); }).length;
      if (!adds && max > 0 && count - gone + made >= max) { // the delivery's limit (GoodsReceipts::MAX_LINES), counted on the lines the save makes
        giSaid(word('too-many'));
        return null;
      }
      var tr = tpl.content.firstElementChild.cloneNode(true);
      tr.setAttribute('data-si', it.si);
      tr.setAttribute('data-sku', it.si !== '' ? '' : it.sku);
      tr.setAttribute('data-u', it.si === '' && it.upp > 1 ? String(it.upp) : '');
      tr.setAttribute('data-kg-upp', String(it.upp));
      tr.setAttribute('data-gi-p', price);
      if (adds) {
        tr.setAttribute('data-gi-adds', '1');
      }
      each(['name', 'code', 'pack', 'their'], function (k) { tr.setAttribute('data-' + k, it[k]); });
      var put = function (sel, text) { var el = tr.querySelector(sel); if (el) { el.textContent = text; } };
      put('[data-kg-name]', it.name);
      put('[data-kg-code]', it.code);
      put('[data-kg-pack]', it.pack + (it.their !== '' ? ' · ' + words('their').replace('%s', it.their) : ''));
      var qty = cellIn(tr, 'qty');
      if (qty) { qty.value = String(packs); }
      body.appendChild(tr);
      wire(tr);
      flash(tr);
      dirty();
      renumber();
      return tr;
    };
    var wire = function (tr) {
      var x = tr.querySelector('[data-kg-x]');
      if (x && !x.hasAttribute('data-kg-wired')) {
        x.setAttribute('data-kg-wired', '1');
        x.tabIndex = -1; // Tab goes box to box; the x is a click (or Ctrl+Delete)
        x.addEventListener('click', function (ev) {
          ev.preventDefault();
          removeLine(tr, 'qty');
        });
      }
    };
    each(body.querySelectorAll('tr[data-kg-new]'), wire);
    // What the scan box named, taken (docs/decisions.md GW4): Add's own rules. The first line of this page that is the same purchase as the
    // page has it NOW (the same supplier's pack, or the same item in the same items a pack as its box says: GW11) gets the packs, in its
    // Got box, and the price typed beside the scan box in its price box (GW13); an item whose line is on another page of a big delivery
    // goes in the one field with a plain save, which adds it to that line (GW14); else a new line, the packs a scan is times the Packs box,
    // the Price box's price. The cursor goes to the line's Got box (a scanner's next code typed there is taken as the next scan: step()).
    var scanPacks = function () {
      var p = form.querySelector('input[name="packs"]');
      var n = p ? whole(p.value) : null;
      return n !== null && n > 0 ? n : 1;
    };
    var scanReset = function () {
      var p = form.querySelector('input[name="packs"]');
      var pr = form.querySelector('input[name="price"]');
      if (p) { p.value = '1'; }
      if (pr) { pr.value = ''; }
    };
    var addButton = function () { return form.querySelector('.gi-scan button[name="action"][value="add"]'); };
    var send = function (b) {
      plain = true;
      if (b && form.requestSubmit) {
        form.requestSubmit(b);
      } else if (b) {
        b.click();
      }
    };
    var plainAdd = function () { send(addButton()); };
    // A line's purchase as the page has it now: its supplier's pack, or its item and the items a pack its box says (else as saved).
    var sameAs = function (tr, it) {
      var si = tr.getAttribute('data-si') || '';
      if (it.si !== '' || si !== '') {
        return si === it.si;
      }
      var box = cellIn(tr, 'upp');
      var upp = box ? whole(box.value) : (parseInt(tr.getAttribute('data-kg-upp') || '1', 10) || 1);
      return (tr.getAttribute('data-sku') || '') === it.sku && upp === it.upp;
    };
    var take = function (li, clear) {
      if (sending) {
        return; // a save is on its way (hold)
      }
      if (supplierMoved()) {
        plainAdd(); // a choice of the saved supplier's while another is chosen on the page: never taken; Add, as before (GW16, GW20)
        return;
      }
      var a = function (name) { return li.getAttribute(name) || ''; };
      var it = { si: a('data-si'), sku: a('data-sku'), upp: parseInt(a('data-upp'), 10) || 1, name: a('data-name') || a('data-label'), code: a('data-code'),
        pack: a('data-pack'), their: a('data-their') };
      var packs = (parseInt(a('data-packs'), 10) || 1) * scanPacks();
      var pr = form.querySelector('input[name="price"]');
      var price = pr ? pr.value.trim() : '';
      var row = null;
      each(lines(), function (tr) {
        var got = cellIn(tr, 'qty');
        if (row === null && got && !got.disabled && (tr.hasAttribute('data-kg-new') || got.name) && sameAs(tr, it)) {
          row = tr;
        }
      });
      if (row === null && a('data-line') !== '' && !document.getElementById('line-' + a('data-line'))) {
        // Its line is on another page of this delivery: the chosen item in the one field and a plain save (the server adds it to that line, as
        // Add, and the page after it says so); the search is not sent (GW14).
        var far = addLine(it, packs, price, true);
        if (far) {
          clear();
          send(form.querySelector('button[name="action"][value="save"]'));
        }
        return;
      }
      if (row !== null) {
        var got = cellIn(row, 'qty');
        got.value = String((whole(got.value) || 0) + packs);
        if (price !== '') {
          if (row.hasAttribute('data-kg-new')) {
            row.setAttribute('data-gi-p', price);
          } else {
            var pbox = form.querySelector('input[name="line_' + (row.getAttribute('data-kg-line') || '') + '_price"]');
            if (pbox && !pbox.disabled) {
              pbox.value = price; // the saved line's own price box: Save sends it (Add sets the price typed with it)
              pbox.dispatchEvent(new Event('input', { bubbles: true })); // as typed: the pack it is for and the base follow (GIP1)
            }
          }
        }
        flash(row);
        dirty();
        clear();
        scanReset();
        giSaid(words('more').replace('%s', (row.querySelector('[data-kg-no]') || { textContent: '' }).textContent).replace('%s', it.name).replace('%s', got.value));
        goTo(got);
        return;
      }
      var tr = addLine(it, packs, price);
      if (!tr) {
        return;
      }
      clear();
      scanReset();
      giSaid(words('added').replace('%s', (tr.querySelector('[data-kg-no]') || { textContent: '' }).textContent).replace('%s', it.name)
        + (a('data-note') !== '' ? ' ' + a('data-note') : ''));
      goTo(cellIn(tr, 'qty'));
    };
    // The supplier chosen on the page and not saved yet (an empty delivery's): the scan box's route answers for the saved supplier, so the
    // scan box is Add, as before (the save puts the supplier first, then Add looks for the scan with it: GW16).
    var supplierBox = form.querySelector('select[name="supplier_id"]');
    var supplierMoved = function () {
      var saved = scan.getAttribute('data-gi-supplier') || '';
      return !!supplierBox && saved !== '' && supplierBox.value !== saved;
    };
    // The keyer's scan box: the site's one dropdown, its choices asked of the delivery's own route (what Add would add), drawn as text.
    var box = null;
    if (keyer && window.fetch && window.DOMParser && (scan.getAttribute('data-options') || '').indexOf('/ui/receiving/') === 0) {
      box = (function () {
        var base = scan.getAttribute('data-options') || '';
        if (giComboList && giComboList.parentNode) {
          giComboList.parentNode.removeChild(giComboList); // the list of the box a save without reload replaced
        }
        var list = document.createElement('ul');
        list.id = 'gi-scan-list';
        list.className = 'sm-list';
        list.setAttribute('role', 'listbox');
        list.setAttribute('aria-label', scan.getAttribute('data-label') || '');
        list.hidden = true;
        giComboList = list;
        var timer = 0;
        var turn = 0;
        var asked = null;
        var answered = null;
        var waiting = false;
        var offline = false;
        var options = function () { return list.querySelectorAll('li[role="option"]:not([aria-disabled="true"])'); };
        var draw = function (from) {
          while (list.firstChild) {
            list.removeChild(list.firstChild);
          }
          var n = 0;
          each(from, function (o) {
            var li = document.createElement('li');
            li.id = list.id + '-' + n++;
            li.setAttribute('role', 'option');
            li.setAttribute('aria-selected', 'false');
            each(['data-label', 'data-si', 'data-sku', 'data-name', 'data-code', 'data-pack', 'data-upp', 'data-their', 'data-packs', 'data-line', 'data-note'], function (name) {
              li.setAttribute(name, o.getAttribute(name) || '');
            });
            var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
            twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
            list.appendChild(li);
          });
          c.mark(-1);
        };
        var clear = function () {
          window.clearTimeout(timer);
          turn++;
          asked = null;
          answered = null;
          waiting = false;
          scan.value = '';
          draw([]);
          c.close();
        };
        var one = function () {
          var all = options();
          if (all.length === 1) {
            c.close();
            take(all[0], clear);
          } else if (all.length > 1) {
            c.unshut();
            c.open();
          }
        };
        var load = function (q) {
          if (asked === q) {
            return;
          }
          asked = q;
          var mine = ++turn;
          giSaid(scan.getAttribute('data-loading') || '');
          fragment(base + 'q=' + encodeURIComponent(q), '[data-gi-fragment]')
            .then(function (node) {
              if (mine !== turn || supplierMoved()) {
                return; // asked before other words, or for the saved supplier while another is chosen now (GW20)
              }
              draw(node.querySelectorAll('ul[data-po-choices] > li[data-label]'));
              answered = q;
              var says = node.querySelector('[data-po-says]');
              giSaid(says ? says.textContent.trim() : '');
              if (waiting) {
                waiting = false;
                one();
                return;
              }
              c.open(); // (only while the box has the focus)
            })
            .catch(function () {
              if (mine !== turn) {
                return;
              }
              asked = null;
              draw([]);
              giSaid(scan.getAttribute('data-failed') || '');
              offline = true; // Enter is Add again, as without the script
              if (waiting) {
                waiting = false;
                plainAdd();
              }
            });
        };
        var c = combo(scan, list, {
          options: options,
          choose: function (li) { take(li, clear); },
          enter: function (ev) {
            if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.shiftKey || offline) {
              return; // offline: Enter is Add (the form's first button), as without the script
            }
            ev.preventDefault(); // Enter in the scan box never sends the form while the grid works
            var v = scan.value.trim();
            if (v === '') {
              c.close();
              return;
            }
            if (giFind(v)) {
              clear(); // a code of a line of this page: that line, as before (nothing added)
              return;
            }
            if (supplierMoved()) {
              plainAdd(); // another supplier chosen, not saved yet: Add, as before (GW16)
              return;
            }
            if (v.length < 2) {
              c.close();
              return;
            }
            if (answered === v) {
              one(); // none: the line under the box already says so
              return;
            }
            waiting = true; // a scanner's Enter comes before the 300 ms: asked at once, the one item taken when it comes
            window.clearTimeout(timer);
            load(v);
          },
        });
        scan.addEventListener('input', function () {
          window.clearTimeout(timer);
          turn++;
          asked = null;
          answered = null;
          waiting = false;
          c.unshut();
          draw([]);
          var v = scan.value.trim();
          if (v.length < 2 || supplierMoved()) {
            return; // one letter finds too much; another supplier chosen and not saved: no list of the saved one's (GW16)
          }
          timer = window.setTimeout(function () { load(v); }, 300);
        });
        // Another supplier chosen in the page's box: the list on show and any answer on its way were the saved supplier's; both go (GW20).
        if (supplierBox) {
          supplierBox.addEventListener('change', function () {
            window.clearTimeout(timer);
            turn++;
            asked = null;
            answered = null;
            waiting = false;
            draw([]);
            c.close();
          });
        }
        var marked = function () { return c.isOpen() ? list.querySelector('li.is-active[role="option"]:not([aria-disabled="true"])') : null; };
        return { marked: marked, take: function () { var m = marked(); if (m) { c.choose(m); } }, scanned: function (v) { scan.value = v; c.close(); answered = null; asked = null; waiting = true; load(v); } };
      })();
    }
    kb.boxes = kb.boxes.filter(function (b) { return document.body.contains(b.input); });
    kb.boxes.push({ input: scan, marked: function () { return box ? box.marked() : null; }, take: function () { if (box) { box.take(); } }, addNew: function () { return false; } });
    // Every send of the form carries the new lines in their one field, in order (docs/decisions.md GW4; KG4's `new_lines`).
    var serialise = function () {
      if (!field) {
        return;
      }
      var out = [];
      each(body.querySelectorAll('tr[data-kg-new]'), function (tr) {
        if (tr.hasAttribute('data-kg-gone')) {
          return;
        }
        var si = tr.getAttribute('data-si') || '';
        var o = si !== '' ? { si: parseInt(si, 10) } : { sku: parseInt(tr.getAttribute('data-sku') || '0', 10) };
        var u = tr.getAttribute('data-u') || '';
        if (si === '' && /^[1-9][0-9]*$/.test(u) && u !== '1') {
          o.u = parseInt(u, 10);
        }
        var qty = cellIn(tr, 'qty');
        o.q = qty ? qty.value.trim() : '';
        o.p = tr.getAttribute('data-gi-p') || '';
        out.push(o);
      });
      field.value = out.length > 0 ? JSON.stringify(out) : '';
    };
    // Save without leaving the page (docs/decisions.md GW7, KG24): the form sent by the one fetch, multipart as the browser sends it (its
    // photos and papers too), a POST to its own address with its CSRF token, FormOnce key, version and stamps; the answer put in place when
    // it is this delivery's page (giSwap), the cursor back on the same line and box, "Saved." said; anything else changes nothing, says so,
    // and the next Save is a plain post. "Book in", "All fine" and the rest are as before.
    var canSend = function () { return !plain && !!window.FormData && !!window.fetch && !!window.DOMParser && !sending; };
    var ajaxSave = function (by) {
      serialise();
      var data = new window.FormData(form);
      data.set('action', 'save');
      sending = true;
      hold(true);
      if (by) {
        by.disabled = true;
      }
      kgToast(word('saving'), false, true);
      fragment(form.getAttribute('action') || '', '[data-kg-editor]', data)
        .then(function (part) {
          sending = false;
          hold(false);
          if (by) {
            by.disabled = false;
          }
          var said = giSwap(form, part);
          if (said === null) {
            throw new Error('not this page');
          }
          kgToast(said.error !== '' ? said.error : (said.notice !== '' ? said.notice : word('saved')), said.error !== '');
          if (said.error === '') {
            form.removeAttribute('data-dirty');
          }
        })
        .catch(function () {
          sending = false;
          hold(false);
          if (by) {
            by.disabled = false;
          }
          plain = true;
          kgToast(word('save-failed'), true);
        });
    };
    // The form's own send (its listeners are the form's, once: giStartup; this grid answers them while it is the page's).
    var submit = function (ev) {
      serialise();
      if (ev.defaultPrevented) {
        return; // stopped before it (a size or count refused in the page): nothing sent
      }
      var by = ev.submitter;
      var value = by && by.getAttribute('name') === 'action' ? by.getAttribute('value') : null;
      // Save, or the form's first button (Add) with nothing in the scan box (Enter in a field of the page): a save without leaving the page.
      var isSave = value === 'save' || (value === 'add' && scan.value.trim() === '');
      if (sending) {
        ev.preventDefault();
        return; // a save is on its way (hold)
      }
      undo = null;
      hideUndo();
      if (!isSave || !canSend()) {
        return; // "Book in", Add, "Save and show the next lines", the choices: plain posts; after a failed Save, so is the next one
      }
      ev.preventDefault();
      ajaxSave(by);
    };
    form.giGrid = { serialise: serialise, submit: submit };
    renumber();
    // What the site's keys do in the lines (kb, KEYS): the lines' card (the scan box, the lines, the prices fold) is the grid's place.
    kb.grid = {
      table: card,
      keys: keyer ? ['next', 'back', 'updown', 'new_line', 'delete_line', 'undo_line', 'fill_down', 'save', 'esc'] : ['next', 'back', 'updown', 'save', 'esc'],
      marked: function () { return box ? box.marked() : null; },
      takeMarked: function () { if (box) { box.take(); } },
      // Enter in a box: the next box (never the form sent). A Got box holding a scanner's code (more digits than any count can have) is the
      // next scan, not a count: the box gets back what it held, the code goes to the scan box.
      step: function (from, by) {
        var v = from.value || '';
        if (box && from.getAttribute('data-kg-cell') === 'qty' && /^[0-9]{8,}$/.test(v.trim()) && parseInt(v, 10) > maxQty) {
          from.value = from.getAttribute('data-gi-was') || '1';
          box.scanned(v.trim());
          scan.focus();
          return;
        }
        goTo(step(from, by));
      },
      // Up / Down: the same box of the line above or below (a select keeps its own); past the last line: the scan box.
      vertical: function (from, by) {
        if (from.tagName === 'SELECT') {
          return false;
        }
        var name = from.getAttribute('data-kg-cell');
        var all = cells(tableOf(from) || table).filter(function (c) { return c.getAttribute('data-kg-cell') === name; });
        var i = all.indexOf(from) + by;
        if (i >= 0 && i < all.length) {
          goTo(all[i]);
        } else if (by > 0) {
          goTo(scan);
        }
        return true;
      },
      toEmpty: function () { goTo(scan); }, // Ctrl+Enter, Insert: the scan box, the delivery's new line
      removeAt: function (from) { return removeLine(lineOf(from), from.getAttribute('data-kg-cell') || 'qty'); },
      canUndo: function () { return undo !== null; },
      undo: function () { undoButton.click(); },
      // Ctrl+D in a Got box: the figure of the line above (a spreadsheet's fill down); elsewhere the browser's.
      fillDown: function (from) {
        var name = from.getAttribute('data-kg-cell');
        if (sending || (name !== 'qty' && name !== 'upp')) {
          return false;
        }
        var all = cells(table).filter(function (c) { return c.getAttribute('data-kg-cell') === name; });
        var i = all.indexOf(from);
        if (i > 0) {
          from.value = all[i - 1].value;
          from.dispatchEvent(new Event('input', { bubbles: true })); // as typed: an items a pack moves its line's price (GIP1)
          dirty();
        }
        return true;
      },
      save: function () { // Ctrl+S: the page's Save, never "Book in" or anything that moves stock
        var save = form.querySelector('button[name="action"][value="save"]');
        if (save && !save.disabled) {
          save.click();
        }
      },
    };
    // A Got box remembers what it held when the cursor came in (a scanner's code typed over it gives it back, above).
    card.addEventListener('focusin', function (ev) {
      var t = ev.target;
      if (t && t.getAttribute && t.getAttribute('data-kg-cell') === 'qty') {
        t.setAttribute('data-gi-was', t.value);
      }
    });
    return kb.grid;
  };
  // A save's answer put in place (docs/decisions.md GW7): only this delivery's page (form[data-kg-editor] of the same delivery). Before the
  // form: the messages as the server drew them (the head stays: its More keeps its forms and their guards; its title, status and the line
  // under it are the answer's; every form of this delivery on the page takes the new version). The form: its address and limits and every
  // part, as drawn, wired again (giWire, the grid, a photo's size, a stamp code's Enter); the cursor back on the same line and box, the page
  // where it was. Returns what to say (the answer's refusal, else its notice), or null when the answer is not this page.
  var giSwap = function (form, part) {
    var nf = part.querySelector('form[data-kg-editor]');
    if (!nf || nf.getAttribute('data-kg-editor') !== form.getAttribute('data-kg-editor')) {
      return null;
    }
    var active = document.activeElement;
    var inForm = !!(active && active.closest && form.contains(active));
    var activeId = inForm && active.id ? active.id : '';
    var cell = active && active.getAttribute ? active.getAttribute('data-kg-cell') : null;
    // The line the cursor is on: its row, or the row of its problem panel or of its prices line (GW17), and which of the three it is in.
    var ptr = inForm ? active.closest('tr') : null;
    var part = ptr ? (ptr.hasAttribute('data-gi-panel-of') ? 'panel' : (ptr.hasAttribute('data-gi-price') ? 'price' : (ptr.hasAttribute('data-kg-row') ? 'row' : null))) : null;
    var row = part === 'row' ? ptr : (part ? document.getElementById('line-' + (ptr.getAttribute('data-gi-panel-of') || ptr.getAttribute('data-gi-price'))) : null);
    var named = inForm && /^(b|line)_[0-9]+_[a-z]+$/.test(active.name || '') ? (active.name || '').replace(/^(b|line)_[0-9]+_/, '') : '';
    var prefix = named !== '' ? (active.name || '').replace(/_[0-9]+_.*$/, '') : '';
    var pricesFold = form.querySelector('details.gi-prices');
    var pricesOpen = !!(pricesFold && pricesFold.open);
    var rowsNow = Array.prototype.filter.call(form.querySelectorAll('tr[data-kg-row]'), function (tr) { return !tr.hidden; });
    var at = row ? rowsNow.indexOf(row) : -1;
    var x = window.scrollX || window.pageXOffset || 0;
    var y = window.scrollY || window.pageYOffset || 0;
    var keep = function (el) { return el.nodeType === 1 && el.classList.contains('doc-head'); };
    var parent = form.parentNode;
    var theirs = nf.parentNode;
    var notice = nf.getAttribute('data-gi-notice') || '';
    var mine = [];
    for (var el = parent.firstChild; el && el !== form; el = el.nextSibling) {
      mine.push(el);
    }
    each(mine, function (el) {
      if (!keep(el)) { parent.removeChild(el); }
    });
    var myHead = parent.querySelector('.doc-head');
    var beforeHead = !!myHead;
    for (var el2 = theirs.firstChild; el2 && el2 !== nf; el2 = el2.nextSibling) {
      if (keep(el2)) {
        beforeHead = false;
        continue;
      }
      // In their order: what comes before the head (the crumbs) before it, the rest (the messages) between the head and the form.
      var copy = document.importNode(el2, true);
      parent.insertBefore(copy, beforeHead ? myHead : form);
      if (copy.nodeType === 1) {
        each(copy.querySelectorAll('form[method="post"]'), sendOnce);
        if (copy.tagName === 'FORM' && copy.getAttribute('method') === 'post') {
          sendOnce(copy);
        }
      }
    }
    var theirHead = theirs.querySelector('.doc-head');
    if (myHead && theirHead) {
      each(['h1', '.ph-meta'], function (sel) {
        var a = myHead.querySelector(sel);
        var b = theirHead.querySelector(sel);
        if (a && b) { a.parentNode.replaceChild(document.importNode(b, true), a); }
      });
    }
    var version = nf.querySelector('input[name="version"]');
    var self = form.getAttribute('action') || '';
    var stem = self.replace(/\/lines$/, '/');
    each(document.querySelectorAll('form'), function (f) {
      var fv = f !== form ? f.querySelector('input[name="version"]') : null;
      if (fv && version && (f.getAttribute('action') || '').indexOf(stem) === 0) {
        fv.value = version.value;
      }
    });
    each(['action', 'data-max-total', 'data-max-files', 'data-total-words', 'data-files-words'], function (a) {
      if (nf.getAttribute(a) !== null) { form.setAttribute(a, nf.getAttribute(a)); }
    });
    while (form.firstChild) {
      form.removeChild(form.firstChild);
    }
    each(Array.prototype.slice.call(nf.childNodes), function (n) { form.appendChild(document.importNode(n, true)); });
    kbNames(form); // the hint line as the server drew it says a PC's keys
    giWire(form);
    each(form.querySelectorAll('input[type="file"][data-max-bytes]'), shrinkOnPick);
    each(form.querySelectorAll('[data-enter="next"]'), enterNext);
    giGrid(form);
    giScanPlain();
    // "All keys (?)" of the hint line put in place opens the panel of keys again (GW18).
    if (kbPanel) {
      each(form.querySelectorAll('[data-kb-open]'), function (b) { b.addEventListener('click', kbOpen); });
    }
    // The prices fold stays open when it was; the cursor goes back to the same line (by its place) and the same box of it: in its row, its
    // problem panel (opened again) or its prices line (GW17).
    var foldThen = form.querySelector('details.gi-prices');
    if (pricesOpen && foldThen) {
      foldThen.open = true;
    }
    var rowsThen = Array.prototype.filter.call(form.querySelectorAll('tr[data-kg-row]'), function (tr) { return !tr.hidden; });
    var back = at >= 0 ? rowsThen[Math.min(at, rowsThen.length - 1)] : null;
    var target = null;
    if (back) {
      var no = back.getAttribute('data-kg-line') || '';
      if (part === 'panel' && no !== '') {
        giOpen(no, true);
      }
      if (part === 'price' && foldThen) {
        foldThen.open = true;
      }
      target = named !== '' && no !== '' ? form.querySelector('[name="' + prefix + '_' + no + '_' + named + '"]') : null;
      if (!target && part === 'row') {
        target = back.querySelector('[data-kg-cell="' + (cell || 'qty') + '"]') || back.querySelector('[data-kg-cell]');
      }
    } else if (activeId !== '') {
      target = document.getElementById(activeId);
    }
    if (target && target.focus) {
      target.focus({ preventScroll: true });
    }
    if (typeof window.scrollTo === 'function') { window.scrollTo(x, y); }
    var refused = parent.querySelector('.gi-refused p, ul.error.problems li, p.error[role="alert"]');
    return { notice: notice, error: refused ? refused.textContent.trim() : '' };
  };
  each(document.querySelectorAll('form.gi-form'), function (form) {
    // The form's sends, listened to once (the form stays when a save's answer is put in place; its parts and their grid are new).
    form.addEventListener('submit', function () { if (form.giGrid) { form.giGrid.serialise(); } }, true);
    form.addEventListener('submit', function (ev) { if (form.giGrid) { form.giGrid.submit(ev); } });
    giWire(form);
    giGrid(form);
  });
  giScanPlain();

  // A count sheet's lines (form[data-mark], Stock > Counts): a quantity is saved when Enter is pressed in its box (the form's own
  // button; the server keeps only the lines changed on this page). The script marks a box typed in and not saved yet, with the
  // page's words (data-mark-text: Words::COUNTS); the guard above (data-unsaved) asks before the scan box or another form leaves.
  // It also writes the moment a box was first typed into, into its hidden at_<line> (review M-7: a page saved once after Tab from
  // box to box gave every line the moment Enter was pressed). The moment is the page's own drawn time (data-drawn, the server's clock,
  // milliseconds) plus how long ago the page was loaded here, so the tablet's own clock does not matter; the server refuses one after
  // now or before the line was on the sheet. A box put back to what it was drawn with loses its moment.
  var loaded = Date.now();
  each(document.querySelectorAll('form[data-mark]'), function (form) {
    var prefix = form.getAttribute('data-mark') || '';
    var drawn = parseInt(form.getAttribute('data-drawn') || '', 10);
    form.addEventListener('input', function (ev) {
      var input = ev.target;
      if (!input || !input.name || input.name.indexOf(prefix) !== 0) {
        return;
      }
      var line = input.name.slice(prefix.length);
      var was = form.elements['was_' + line];
      var changed = !was || was.value !== input.value.trim();
      var at = form.elements['at_' + line];
      if (at && !isNaN(drawn)) {
        if (!changed) {
          at.value = '';
        } else if (at.value === '') {
          at.value = String(drawn + Math.max(0, Date.now() - loaded));
        }
      }
      // The line's "Saved" mark is in its row (its own cell since docs/decisions.md CV6), else beside the box.
      var row = input.closest ? input.closest('tr') : null;
      var state = (row || input.parentNode) ? (row || input.parentNode).querySelector('.save-state') : null;
      input.classList.toggle('unsaved', changed);
      if (state) {
        if (!state.hasAttribute('data-was')) {
          state.setAttribute('data-was', state.textContent);
        }
        state.textContent = changed ? (form.getAttribute('data-mark-text') || '') : state.getAttribute('data-was');
        state.classList.toggle('unsaved', changed);
      }
    });
  });

  // A count sheet's product box (docs/decisions.md CP1-CP; the owner, 23 Nov 2026: "it should be like stock adjustment page"): the scan box of
  // an open sheet (input[data-ct-pick]) is the site's one dropdown (combo()), its choices the quick adjustment screen's (AG4: the same search,
  // StockOps::resolve, and the same fragment, data-aj-fragment) asked of the sheet's own route (/ui/stock/counts/<id>/products?q=: what the
  // sheet's warehouse holds, nothing on a blind count; an item on the sheet says its line). Words of 2 letters or more are asked 300 ms after
  // the last key. A choice (a tap, Down / Up then Enter, Tab while the list is open, or Enter on words: the first, waiting for the answer when it
  // is not there yet) is sent as the scan box's offer is taken: a plain post of the scan form (its token; the guard asks first while a typed count
  // is not saved) to the sheet's own /add with the item (sku_id), so the server puts it on the sheet as a new line, or finds its line, and opens
  // the sheet at that line with its Counted box ready; Enter there saves the count and the page comes back with this box ready. Enter on a
  // barcode or a CW number with its letters (what the scan box reads) is the scan box as before (/scan: its line, its case, its offer). The
  // route failing: said, and Enter is the scan box's Find it (the server lists the choices). Without the script the box is the scan box.
  each(document.querySelectorAll('input[data-ct-pick]'), function (box) {
    var form = box.form;
    var base = box.getAttribute('data-options') || '';
    if (!form || !/^\/ui\/stock\/counts\/[1-9][0-9]{0,17}\/products\?$/.test(base) || !window.fetch || !window.DOMParser) {
      return;
    }
    var CODE = /^(?:[0-9]{4,64}|cw-?0*[0-9]{1,10})$/i; // what the scan box reads (CountSheets::find)
    var sku = document.createElement('input');
    sku.type = 'hidden';
    sku.name = 'sku_id';
    sku.value = '';
    form.appendChild(sku);
    var go = document.createElement('button');
    go.type = 'submit';
    go.hidden = true;
    go.tabIndex = -1;
    go.setAttribute('aria-hidden', 'true');
    go.setAttribute('formaction', base.slice(0, base.length - 'products?'.length) + 'add');
    form.appendChild(go);
    var line = document.createElement('p');
    line.className = 'hint ct-says';
    line.setAttribute('data-ct-says', '');
    line.setAttribute('aria-live', 'polite');
    form.appendChild(line);
    var say = function (text) { line.textContent = text; };
    var list = document.createElement('ul');
    list.id = 'ct-pick-list';
    list.className = 'sm-list';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', box.getAttribute('data-label') || '');
    list.hidden = true;
    var timer = 0;
    var turn = 0;
    var answered = null; // the words the choices on show are the answer to
    var waiting = false; // Enter came before the answer: the first is taken when it comes
    var offline = false; // the route failed: Enter is the scan box's Find it
    var viaGo = false; // this send is a pick (/add with its item), not Find it
    var held = false; // this keydown is Enter held down (the key's own repeat), not a new press
    var asked = ''; // what the last send of this form was: 'add <item>' or 'scan <words>'
    // The guard's "press again to go on" is for the one send it stopped: a pick or Find it, never the other (CP17; Find it after a stopped pick
    // lost a typed count). Seen on the page before the form's own guard (capture); Find it never names an item.
    document.addEventListener('submit', function (ev) {
      if (ev.target !== form) {
        return;
      }
      if (!viaGo) {
        sku.value = '';
      }
      var what = viaGo ? 'add ' + sku.value : 'scan ' + box.value.trim();
      if (what !== asked) {
        form.removeAttribute('data-go');
      }
      asked = what;
    }, true);
    var options = function () { return list.querySelectorAll('li[role="option"]'); };
    var c = null;
    var draw = function (from) {
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      var n = 0;
      each(from, function (o) {
        var li = document.createElement('li');
        li.id = list.id + '-' + n++;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        li.setAttribute('data-sku', o.getAttribute('data-sku') || '');
        var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
        twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
        list.appendChild(li);
      });
      if (c) {
        c.mark(-1);
      }
    };
    // An Enter that waits for its answer is taken only while the box has the cursor and the page is in front (CP10, CP15).
    var here = function () { return document.activeElement === box && (!document.hasFocus || document.hasFocus()); };
    var plain = function () {
      var find = form.querySelector('button[type="submit"]');
      if (find) {
        find.click(); // the scan box's Find it, as without the script
      }
    };
    var send = function (id) {
      window.clearTimeout(timer);
      turn++;
      waiting = false;
      if (c) {
        c.close();
      }
      if (sku.value !== id) {
        form.removeAttribute('data-go'); // the guard's "press again to go on" was for the choice it stopped, not this one (CP4)
      }
      sku.value = id; // kept until the words change: Enter again sends this same choice (the guard spoke first)
      viaGo = true;
      try {
        go.click(); // a plain post of the scan form to /add: its guard and its once-only send as for any other button
      } finally {
        viaGo = false;
      }
    };
    var take = function (li) {
      if (held) {
        return; // a held Enter's repeat chooses nothing (CP19)
      }
      if (CODE.test(box.value.trim())) {
        // A scan's choice, even tapped, is the scan box's Find it (CP18): the server says its line, a case's units, or its offer to add it.
        window.clearTimeout(timer);
        turn++;
        waiting = false;
        if (c) {
          c.close();
        }
        plain();
        return;
      }
      var id = li ? li.getAttribute('data-sku') || '' : '';
      if (/^[1-9][0-9]{0,17}$/.test(id)) {
        send(id);
      }
    };
    var load = function (q) {
      var mine = ++turn;
      say(box.getAttribute('data-loading') || '');
      fragment(base + 'q=' + encodeURIComponent(q), '[data-aj-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return; // asked before other words
          }
          offline = false;
          draw(node.querySelectorAll('ul[data-aj-choices] > li[data-sku]'));
          answered = q;
          var says = node.querySelector('[data-aj-says]');
          say(says ? says.textContent.trim() : '');
          if (waiting) {
            waiting = false;
            var all = options();
            if (all.length > 0 && here()) {
              take(all[0]);
            }
            return;
          }
          c.open(); // (only while the box has the focus)
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          draw([]);
          say(box.getAttribute('data-failed') || '');
          offline = true;
          if (waiting && here()) {
            waiting = false;
            plain();
          }
          waiting = false;
        });
    };
    // A scan stays a scan (CP5): Enter and Tab on what the scan box reads never take a choice, even one marked (the list is shut first, before
    // the dropdown's own keys); only a tap does. Registered before combo(), so it runs first.
    // Enter held down is one press (CP19; the Codex verify of 9e92685): its repeats send nothing, so they never answer the guard's "press
    // again to go on" for a typed count; a new press does. (held is put back by the box's last keydown handler, after combo()'s.)
    box.addEventListener('keydown', function (ev) {
      held = ev.key === 'Enter' && ev.repeat === true;
      if (held) {
        ev.preventDefault();
        return;
      }
      if ((ev.key === 'Enter' || ev.key === 'Tab') && c && CODE.test(box.value.trim())) { // with Ctrl, Alt or Cmd too (CP16)
        c.close();
      }
    });
    c = combo(box, list, {
      options: options,
      choose: take,
      enter: function (ev) {
        if (ev.repeat) {
          ev.preventDefault();
          return; // Enter held down: nothing (CP19)
        }
        var v = box.value.trim();
        if (ev.ctrlKey || ev.metaKey || ev.altKey || ev.shiftKey || offline || v.length < 2 || CODE.test(v)) {
          return; // a scan, a CW number with its letters, one letter, or no route: the scan box's Find it, as before
        }
        ev.preventDefault();
        if (sku.value !== '') {
          send(sku.value); // the choice the guard stopped: the same one again (CP4)
          return;
        }
        if (answered === v) {
          var all = options();
          if (all.length > 0) {
            take(all[0]);
          }
          return; // none: the line under the box says so
        }
        waiting = true; // asked at once; the first is taken when the answer comes
        window.clearTimeout(timer);
        load(v);
      },
    });
    box.addEventListener('input', function () {
      window.clearTimeout(timer);
      turn++;
      answered = null;
      waiting = false;
      offline = false;
      sku.value = '';
      form.removeAttribute('data-go'); // new words: the guard's "press again to go on" was for what it stopped, so it asks again (CP14)
      c.unshut();
      draw([]);
      say('');
      var v = box.value.trim();
      if (v.length >= 2) {
        timer = window.setTimeout(function () { load(v); }, 300);
      }
    });
    // Leaving the box, or Esc, ends an Enter that waits for its answer: nothing is added or looked up after it (CP4).
    box.addEventListener('blur', function () { waiting = false; });
    box.addEventListener('keydown', function (ev) {
      held = false;
      if (ev.key === 'Escape') {
        waiting = false;
        return;
      }
      if (ev.key !== 'Tab' || ev.shiftKey || ev.ctrlKey || ev.metaKey || ev.altKey || ev.defaultPrevented || !c.isOpen()) {
        return;
      }
      var all = options();
      if (all.length > 0) {
        ev.preventDefault(); // Tab with the list open takes the marked choice, else the first (AG5)
        take(list.querySelector('li.is-active') || all[0]);
      }
    });
  });

  // The line a scan or a choice opened (the address names it, #line-N): its Counted box gets the cursor. A browser skips autofocus when the
  // address names a part of the page, so the box the page marked (autofocus) is focused here (CP15; the scan box's own path had the same gap).
  // On a navigation (not a reload) the browser's scroll to #line-N comes after this script and puts the cursor back on the page (seen in
  // Chrome after the go-live, CP21): so it is put in the box again once the page has loaded (load / pageshow, the next frame, then a turn,
  // and one more look a moment later), only while the cursor is still on the page itself and the person has not clicked or tapped meanwhile.
  each(document.querySelectorAll('form[data-mark] input[autofocus]'), function (input, i) {
    if (i !== 0 || !input.focus) {
      return;
    }
    if (document.activeElement !== input) {
      input.focus();
    }
    var touched = false;
    var mine = function () { touched = true; };
    // A key pressed (Tab to another box) counts as the person's own move too (CP22, the Codex check of 0c22cf4).
    each(['mousedown', 'pointerdown', 'touchstart', 'keydown'], function (t) { document.addEventListener(t, mine, true); });
    var again = function () {
      var now = document.activeElement;
      if (!touched && (!now || now === document.body || now === document.documentElement) && document.body.contains(input) && !input.disabled) {
        input.focus();
      }
    };
    var later = function () {
      var next = window.requestAnimationFrame || function (fn) { return window.setTimeout(fn, 16); };
      next(function () {
        window.setTimeout(again, 0);
        window.setTimeout(again, 150);
      });
    };
    if (document.readyState === 'complete') {
      later();
    }
    window.addEventListener('load', later);
    window.addEventListener('pageshow', later);
  });

  // Stock > Counts > Next to count (docs/decisions.md CV2): the bar's "N ticked" follows the tick boxes of its form (the page's words,
  // data-words: "%s ticked"); a ticked row takes the ticked tint. Without the script the words stay hidden (nothing would keep them true).
  each(document.querySelectorAll('[data-ticked]'), function (out) {
    var form = out.closest ? out.closest('form') : null;
    if (!form) {
      return;
    }
    var boxes = form.querySelectorAll('input[type="checkbox"][data-tick]');
    var update = function () {
      var n = 0;
      each(boxes, function (b) {
        var tr = b.closest ? b.closest('tr') : null;
        if (tr) { tr.classList.toggle('picked', b.checked); }
        if (b.checked) { n++; }
      });
      out.textContent = (out.getAttribute('data-words') || '%s').replace('%s', String(n));
    };
    each(boxes, function (b) { b.addEventListener('change', update); });
    update();
    out.hidden = false;
  });

  // A link to a folded form (the toolbar's "New user", "New warehouse", "New reason" lead to #new): the fold opens.
  var openTarget = function () {
    var id = window.location.hash.slice(1);
    var el = id !== '' ? document.getElementById(id) : null;
    if (el && el.tagName === 'DETAILS') {
      el.open = true;
    }
  };

  // The create drawers (design v5: a list page's "New ..." form, details.drawer): from 700 px the open fold is a panel on the right
  // (CSS). Here: Esc, a click on the dimmed page and the panel's header close it; Tab stays inside it; focus goes to its first field
  // and, when it closes, back to what opened it. On a phone it stays an ordinary fold. A fold the server sent open (a refused form,
  // whose error is above it; an empty list) stays a fold in the page (is-inline) until it is closed and opened again.
  var wide = window.matchMedia ? window.matchMedia('(min-width: 700px)') : null;
  var isWide = function () { return !!wide && wide.matches; };
  var focusable = function (root) {
    return Array.prototype.filter.call(root.querySelectorAll('summary, a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled])'),
      function (el) { return el.offsetParent !== null || el.tagName === 'SUMMARY'; });
  };
  // One drawer at a time is the modal one: the last opened (a second one would cover it).
  var openDrawer = function () {
    var all = document.querySelectorAll('details.drawer[open]:not(.is-inline)');
    return all.length > 0 ? all[all.length - 1] : null;
  };
  var drawers = [];
  var linkOpener = null; // the "New ..." link that opened a fold (following it moves the focus to the page first)
  each(document.querySelectorAll('details.drawer'), function (d) {
    var opener = null;
    // The page column is a CSS container (its lists turn into cards), and a container holds what is fixed inside it under the dimmed
    // layer: an open drawer goes to the end of <body>, and back to its place in the page when it closes or the screen narrows.
    var home = document.createComment('drawer');
    d.parentNode.insertBefore(home, d);
    var move = function (into) {
      var focused = d.contains(document.activeElement) ? document.activeElement : null;
      into();
      if (focused) { focused.focus(); }
    };
    var lift = function () {
      if (d.parentNode !== document.body) { move(function () { document.body.appendChild(d); }); }
    };
    var settle = function () {
      if (home.parentNode && d.previousSibling !== home) { move(function () { home.parentNode.insertBefore(d, home.nextSibling); }); }
    };
    // It becomes the modal drawer: any other open one goes back into the page as a fold, it is lifted, and the focus goes inside
    // (what had it, outside, gets it back when the drawer closes).
    var enter = function () {
      drawers.forEach(function (o) {
        if (o.d !== d && o.d.open && !o.d.classList.contains('is-inline')) { o.d.classList.add('is-inline'); o.settle(); }
      });
      var was = document.activeElement;
      if (was && was !== document.body && !d.contains(was)) {
        opener = was;
      } else if (linkOpener && !d.contains(linkOpener)) {
        opener = linkOpener;
      }
      linkOpener = null;
      lift();
      if (!d.contains(document.activeElement)) {
        var first = focusable(d).filter(function (el) { return el.tagName !== 'SUMMARY'; })[0];
        (first || d.querySelector('summary')).focus();
      }
    };
    // Where an open drawer belongs now: on <body> from 700 px, in the page below that (the breakpoint, both ways).
    var place = function () {
      if (d.open && !d.classList.contains('is-inline') && isWide()) {
        if (d.parentNode !== document.body) { enter(); }
      } else {
        settle();
      }
    };
    if (d.open) {
      d.classList.add('is-inline');
    }
    d.addEventListener('toggle', function () {
      if (!d.open) {
        var wasDrawer = d.parentNode === document.body;
        d.classList.remove('is-inline');
        settle();
        if (!wasDrawer) {
          return;
        }
        if (opener && document.contains(opener)) {
          opener.focus();
        }
        if (!opener || document.activeElement !== opener) {
          d.querySelector('summary').focus(); // what opened it is gone or hidden: the fold's own header
        }
        opener = null;
        return;
      }
      if (!d.classList.contains('is-inline') && isWide()) {
        enter();
      }
    });
    drawers.push({ d: d, place: place, settle: settle });
  });
  if (wide) {
    var follow = function () { drawers.forEach(function (o) { o.place(); }); };
    if (wide.addEventListener) { wide.addEventListener('change', follow); } else if (wide.addListener) { wide.addListener(follow); }
    window.addEventListener('resize', follow); // the same again on a resize (cheap: place() only moves what is in the wrong place)
  }
  // A link to a fold of this page (the toolbar's "New ..." leads to #new) opens it, also when the address already ends in #new and no
  // hashchange comes (after the drawer was closed with Esc or the dimmed page).
  document.addEventListener('click', function (ev) {
    // Only a plain click that stays in this tab (not Ctrl, Cmd, Shift or Alt, not another button, not a new tab or a download).
    if (ev.defaultPrevented || ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) {
      return;
    }
    var a = ev.target && ev.target.closest ? ev.target.closest('a[href*="#"]') : null;
    if (!a || a.hasAttribute('download') || (a.target !== '' && a.target !== '_self')) {
      return;
    }
    var url = new URL(a.getAttribute('href'), window.location.href);
    if (url.origin !== window.location.origin || url.pathname !== window.location.pathname || url.search !== window.location.search || url.hash.length < 2) {
      return;
    }
    var el = document.getElementById(decodeURIComponent(url.hash.slice(1)));
    if (el && el.tagName === 'DETAILS' && !el.open) {
      // The link is what a drawer gives the focus back to: only for a drawer, and only a link outside it.
      linkOpener = el.classList.contains('drawer') && !el.contains(a) ? a : null;
      el.open = true;
    }
  });
  document.addEventListener('keydown', function (ev) {
    var d = openDrawer();
    if (!d || !isWide()) {
      return;
    }
    if (ev.key === 'Escape') {
      ev.preventDefault();
      d.open = false;
      return;
    }
    if (ev.key === 'Tab') {
      var list = focusable(d);
      if (list.length === 0) {
        return;
      }
      var i = list.indexOf(document.activeElement);
      if (ev.shiftKey && (i <= 0)) {
        ev.preventDefault();
        list[list.length - 1].focus();
      } else if (!ev.shiftKey && (i === -1 || i === list.length - 1)) {
        ev.preventDefault();
        list[0].focus();
      }
    }
  });
  // The dimmed page is the body's own layer: a click on it lands on <body>.
  document.addEventListener('click', function (ev) {
    var d = openDrawer();
    if (d && isWide() && ev.target === document.body) {
      d.open = false;
    }
  });
  openTarget();
  window.addEventListener('hashchange', openTarget);

  // The small menus (the person's menu, Filter and Sort, More, a page's Show): Esc or a click elsewhere closes the open one. A More holding an open step
  // (a reason being typed, or a step the server refused and opened again) stays open: only its own button closes it.
  var menus = 'details.user-menu[open], details.tb-pop[open], details.more[open], details.show-menu[open]';
  var holds = function (m) { return m.classList.contains('more') && m.querySelector('details[open]') !== null; };
  document.addEventListener('click', function (ev) {
    each(document.querySelectorAll(menus), function (m) {
      if (!m.contains(ev.target) && !holds(m)) { m.open = false; }
    });
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') {
      return;
    }
    each(document.querySelectorAll(menus), function (m) {
      if (holds(m)) { return; }
      m.open = false;
      var s = m.querySelector('summary');
      if (s) { s.focus(); }
    });
  });

  // A name changed in its own place (the item page; docs/decisions.md IR7): the pencil puts the cursor at the end of the name; Esc or Cancel puts the
  // name back as it is and closes the box, with nothing left unsaved. Without this script the pencil still opens it, and Cancel opens the page again.
  each(document.querySelectorAll('details[data-name-edit]'), function (d) {
    var form = d.querySelector('form');
    var box = form ? form.querySelector('input[name="name"]') : null;
    var now = form ? form.querySelector('input[name="name_was"]') : null;
    var pencil = d.querySelector('summary');
    if (!box || !now || !pencil) {
      return;
    }
    var pressed = false;
    pencil.addEventListener('click', function () { pressed = !d.open; });
    d.addEventListener('toggle', function () {
      if (d.open && pressed) {
        box.focus();
        box.setSelectionRange(box.value.length, box.value.length);
      }
      pressed = false;
    });
    var shut = function (ev) {
      ev.preventDefault();
      box.value = now.value;
      d.open = false;
      pencil.focus();
      form.removeAttribute('data-dirty'); // after the focus has left the box: leaving it can say "changed" once more
      forgetLeave();
    };
    var cancel = form.querySelector('[data-name-cancel]');
    if (cancel) {
      cancel.addEventListener('click', shut);
    }
    form.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && !ev.isComposing) {
        shut(ev);
      }
    });
  });

  // The message after a change (a toast at the bottom right) fades after a while; a click on it fades it at once. It stays for a
  // person who moves into it with the keyboard or the mouse.
  each(document.querySelectorAll('p.toast'), function (t) {
    var held = false;
    var gone = function () { if (!held) { t.classList.add('is-gone'); } };
    t.addEventListener('mouseenter', function () { held = true; });
    t.addEventListener('mouseleave', function () { held = false; window.setTimeout(gone, 3000); });
    t.addEventListener('click', function () { held = false; gone(); });
    window.setTimeout(gone, 8000);
  });

  // ==== search-match-ux (docs/decisions.md SX5, SX7): the page's search from the keyboard, and the next Check & match ==============
  // "/" puts the cursor in the page's own search box: the keys' layer's `search` (docs/decisions.md KG17, one listener for the site's keys),
  // which takes the box marked data-page-search first (a folded one, the variant page's "Pick a different product", opened first), unless
  // the person is typing in a field or holds Ctrl, Cmd or Alt. The box says so to a screen reader (aria-keyshortcuts="/").

  // After an answer from a list's Check & match, CW comes back to the list at the next row (#l-<id>, with the "Done" notice: the
  // address carries notice= and prev=). That row's fold is opened by itself, so the next check is one press away; the toast says so
  // in the page's words (data-opened: Words::CHECK). Opening it only reads its details (the same GET as a press on it); it answers
  // nothing.
  (function () {
    var params = window.location.search;
    var id = window.location.hash.slice(1);
    if (!/^l-[0-9]+$/.test(id) || !/[?&]notice=(decided_link|decided_reject|pending_second)(&|$)/.test(params) || !/[?&]prev=[0-9]+(&|$)/.test(params)) {
      return;
    }
    var row = document.getElementById(id);
    var fold = row ? row.querySelector('details[data-check-fold]') : null;
    if (!fold || fold.open) {
      return;
    }
    fold.open = true;
    var head = fold.querySelector('summary');
    if (head) {
      head.focus({ preventScroll: true }); // a keyboard goes on from the row the list came back to (Tab: its answers)
    }
    var toast = document.querySelector('p.toast');
    var said = fold.getAttribute('data-opened') || '';
    if (toast && said !== '') {
      toast.textContent = toast.textContent.replace(/\s+$/, '') + ' ' + said;
    }
  })();
  // ==== end search-match-ux ==========================================================================================================

  var bondLines = null; // the lines of a Bond form as bond-easy wired them (used by scan-take-out, after it)
  // ==== bond-easy (CW-1306; docs/decisions.md BE1-BE12): the Bond forms' dropdowns with a search bar, their lines, the items allowed ====
  // The owner, 23 Dec 2026: "show the drop down list as normal drop down with search bar so easy to search the product with product name
  // and all". A box marked data-bond-pick (product | from | into | tick) is hidden and keeps its name and what it posts; in its place
  // stands a field that looks like a closed dropdown (.bp-field: the words, or the choice in full, and an arrow). A click, Enter, Space, Down,
  // Up or any letter opens ONE panel at the page's top level: a search bar at its top with the cursor in it, the choices under it, already
  // there before anything is typed (the fragment of the box's data-url, a path of /ui/bond/choices/), then one line of words. Not combo():
  // there the box typed in is the box of the form and stays in sight; here it is the list's own, the form's box holds only a choice. The one
  // list open at a time is still comboOpen (it follows its field, a press elsewhere shuts it), so no two lists are ever open.
  // Keys in the search bar: Down and Up move, Enter chooses the one marked, else the one named exactly (a scanned barcode or place label), else the
  // only one (never for a whole place code or a barcode: BE29), else marks the first; Enter waits for an answer on its way, so a scanner's Enter is never
  // lost. Escape shuts the list and nothing else.
  // Words typed and not chosen are given up with Escape or Close only (BE21): left any other way they stay in the box, marked, and the server refuses the
  // line or knows the barcode; over a choice made before, the Save pressed at that moment is held and the list comes back with them.
  // Every word comes from the page (div[data-bond-words], the fragment's lines); nothing here posts anything: the server judges every line as before.
  (function () {
    var said = document.querySelector('[data-bond-words]');
    if (!said || !window.fetch || !window.DOMParser) {
      return;
    }
    var word = function (name) { return said.getAttribute('data-' + name) || ''; };
    var fill = function (text, args) {
      var i = 0;
      return text.replace(/%s/g, function () { return String(args[i++]); });
    };
    var commas = function (n) { return String(n).replace(/\B(?=(\d{3})+(?!\d))/g, ','); };
    // Units as typed ("3,600", "3 600") as the number the server takes, or 0. Only thousands are taken out: "3,6" stays as typed and is refused (BE21).
    var plain = function (text) {
      var t = text.trim();
      return /^[0-9]{1,3}([,\s])[0-9]{3}(?:\1[0-9]{3})*$/.test(t) ? t.replace(/[,\s]/g, '') : t;
    };
    var amount = function (text) { return /^[1-9][0-9]{0,6}$/.test(plain(text)) ? parseInt(plain(text), 10) : 0; };
    var make = function (tag, cls, text) {
      var el = document.createElement(tag);
      if (cls) {
        el.className = cls;
      }
      if (text !== undefined) {
        el.textContent = text;
      }
      return el;
    };
    var empty = function (el) {
      while (el.firstChild) {
        el.removeChild(el.firstChild);
      }
    };
    var fire = function (el) {
      each(['input', 'change'], function (name) { el.dispatchEvent(new window.Event(name, { bubbles: true })); });
    };
    var SLOW = 5000; // no answer after this: the request is over (the scan bar's too)
    // What a box's text names, as the server writes it: "CW-000123 Name", "A1-3 Name". A CW number as the server reads it (BondViews::cwNumber).
    var parts = function (field) {
      var m = (field.kind === 'product' ? /^(CW-(?!000000)(?:[0-9]{6}|[1-9][0-9]{6,8}))(?:\s+([\s\S]*))?$/i : /^(\S+)(?:\s+([\s\S]*))?$/).exec(field.box.value.trim());
      return m ? { code: m[1].toUpperCase(), name: (m[2] || '').trim() } : { code: '', name: field.box.value.trim() };
    };
    var skuOf = function (field) {
      var m = field ? /^CW-0*([1-9][0-9]*)$/.exec(parts(field).code) : null;
      return m ? m[1] : null;
    };

    var fields = [];
    var fieldOf = function (box) {
      for (var i = 0; i < fields.length; i++) {
        if (fields[i].box === box) {
          return fields[i];
        }
      }
      return null;
    };
    // Whether the box holds words nobody chose: left in the list, or sent back by the server (it writes a product with its CW number).
    var loose = function (field) {
      return field.kind !== 'tick' && field.box.value.trim() !== '' && (field.loose || (field.kind === 'product' && parts(field).code === ''));
    };
    var inRow = function (row, kind) {
      return row ? fieldOf(row.querySelector('input[data-bond-pick="' + kind + '"]')) : null;
    };

    // ---- the panel: one for the page -------------------------------------------------------------------------------------------------
    var panel = make('div', 'bp-panel');
    var top = make('div', 'bp-find');
    var bar = make('span', 'bp-bar');
    var icon = make('span', 'ico ico-search');
    var find = make('input');
    var shutter = make('button', 'btn', word('close'));
    var rows = make('ul', 'bp-list');
    var says = make('p', 'bp-says');
    icon.setAttribute('aria-hidden', 'true');
    find.type = 'text';
    find.maxLength = 100;
    find.setAttribute('autocomplete', 'off');
    find.setAttribute('autocapitalize', 'off');
    find.setAttribute('spellcheck', 'false');
    find.setAttribute('enterkeyhint', 'search');
    find.setAttribute('role', 'combobox');
    find.setAttribute('aria-autocomplete', 'list');
    find.setAttribute('aria-controls', 'bond-pick-list');
    find.setAttribute('aria-expanded', 'false');
    shutter.type = 'button';
    rows.id = 'bond-pick-list';
    rows.setAttribute('role', 'listbox');
    says.setAttribute('role', 'status');
    bar.appendChild(icon);
    bar.appendChild(find);
    top.appendChild(bar);
    top.appendChild(shutter);
    panel.appendChild(top);
    panel.appendChild(rows);
    panel.appendChild(says);
    panel.hidden = true;
    document.body.appendChild(panel);

    var opened = null; // the field whose list is open, or null
    var turn = 0; // an answer asked for before the last one is dropped
    var timer = 0;
    var waiting = false; // the answer to the words in the bar is on its way
    var enterNext = false; // Enter was pressed meanwhile: it acts when the answer is there
    var later = []; // the keys pressed after that Enter (the next label): fed on when it has acted
    var chosen = false; // whether that Enter chose something
    var left = null; // words typed over a choice, their list shut by this very press: a Save it makes is held
    var again = null; // the sentence of the scans to be read again, on a form without a scan bar (BE29)
    var active = null; // the choice the keys are on
    var ticks = null; // the ticked items of "Allow items" (below), or null

    var can = function (li) { return li.getAttribute('aria-disabled') !== 'true'; };
    var choices = function () { return Array.prototype.filter.call(rows.children, can); };
    var mark = function (li) {
      active = li || null;
      each(rows.children, function (o) {
        o.classList.toggle('is-active', o === active);
        if (!ticks || !opened || opened.kind !== 'tick') {
          o.setAttribute('aria-selected', o === active ? 'true' : 'false');
        }
      });
      if (!active) {
        find.removeAttribute('aria-activedescendant');
        return;
      }
      find.setAttribute('aria-activedescendant', active.id);
      if (active.offsetTop < rows.scrollTop) {
        rows.scrollTop = active.offsetTop;
      } else if (active.offsetTop + active.offsetHeight > rows.scrollTop + rows.clientHeight) {
        rows.scrollTop = active.offsetTop + active.offsetHeight - rows.clientHeight;
      }
    };
    // Where the panel stands. Wide: under its field (above it when there is more room there, then at a fixed height so that the search bar never
    // jumps while the list changes), at least as wide as the field. A phone: a sheet at the top of what the keyboard leaves free (visualViewport).
    var place = function () {
      if (!opened) {
        return;
      }
      var root = document.documentElement;
      var css = window.getComputedStyle(root);
      var zoom = parseFloat(css.getPropertyValue('--zoom')) || 1; // measured on the screen, set in the page (drawn at --zoom), as the lists' place()
      var rem = (parseFloat(css.fontSize) || 16) * zoom;
      var vw = root.clientWidth || window.innerWidth;
      var view = window.visualViewport;
      var from = view ? view.offsetTop : 0;
      var to = view ? view.offsetTop + view.height : window.innerHeight;
      var set = function (left, y, width, max, height) {
        panel.style.left = left / zoom + 'px';
        panel.style.top = y / zoom + 'px';
        panel.style.width = width / zoom + 'px';
        panel.style.maxHeight = max / zoom + 'px';
        panel.style.height = height ? height / zoom + 'px' : '';
      };
      if (!isWide()) {
        set(8, from + 8, vw - 16, Math.max(160, to - from - 16));
        return;
      }
      var r = opened.face.getBoundingClientRect();
      if ((r.bottom < 0 || r.top > window.innerHeight) && window.matchMedia('(pointer: fine)').matches) {
        leave(); // scrolled out of sight (never on a touch screen: there its own keyboard moves the page)
        return;
      }
      var least = opened.kind === 'from' || opened.kind === 'into' ? 26 : 36;
      // never over the menu: from the form's own left edge on, and no wider than the room there
      var form = opened.face.closest('form');
      var edge = Math.max(16, Math.min(r.left, form ? form.getBoundingClientRect().left : r.left));
      var wideAs = Math.min(Math.max(least * rem, r.width), vw - 16 - edge);
      var start = Math.max(edge, Math.min(r.left, vw - 16 - wideAs));
      var below = to - r.bottom - 12;
      var above = r.top - from - 12;
      if (below < 15 * rem && above > below) {
        var high = Math.max(160, Math.min(26 * rem, above));
        set(start, Math.max(from + 8, r.top - 4 - high), wideAs, high, high);
      } else {
        set(start, Math.min(r.bottom + 4, Math.max(from + 8, to - 172)), wideAs, Math.max(160, Math.min(30 * rem, below)));
      }
    };
    // Keys read behind an Enter as the scans they are; `tail`: the last one, its Enter not here yet.
    var scansOf = function (keys) {
      var all = keys.map(function (key) { return key === 'Enter' ? '\n' : key; }).join('').split('\n');
      var tail = all.pop();
      return { all: all.map(function (s) { return s.trim(); }).filter(function (s) { return s !== ''; }), tail: tail };
    };
    // Scans no list and no box is there for, on a form without a scan bar: named beside `el` (the units still to be typed) until the next choice (BE29).
    var readAgain = function (scans, el) {
      if (again) {
        again.parentNode.removeChild(again);
        again = null;
      }
      if (scans.length > 0) {
        again = make('span', 'bond-over');
        again.setAttribute('data-bond-behind', '');
        again.setAttribute('role', 'status');
        el.parentNode.appendChild(again);
        again.textContent = fill(word('behind'), [scans.join(', ')]);
      }
    };
    // Shut; `back`: the cursor goes back to the field it belongs to.
    var close = function (back) {
      if (!opened) {
        return;
      }
      var was = opened;
      opened = null;
      turn++;
      window.clearTimeout(timer);
      var kept = back ? [] : later; // left by a press while an Enter in it waited: the scans behind that Enter (Escape and Close give up all of it)
      waiting = enterNext = false;
      later = [];
      panel.hidden = true;
      find.setAttribute('aria-expanded', 'false');
      was.face.setAttribute('aria-expanded', 'false');
      if (comboOpen === was.mine) {
        comboOpen = null;
      }
      mark(null);
      empty(rows);
      says.textContent = '';
      if (back) {
        was.face.focus();
      }
      if (kept.length > 0 && bondLines && bondLines.kept) {
        bondLines.kept(kept); // New take-out: none is dropped unsaid (scan-take-out, below)
      } else if (kept.length > 0) {
        var on = was.box.closest('tr');
        readAgain(scansOf(kept.concat('Enter')).all, (on && on.querySelector('input[name^="qty_"], input[data-bond-next]')) || was.face);
      }
      if (was.pick) { // opened by a scan (scan-take-out, below) and shut without a choice
        var pick = was.pick;
        was.pick = null;
        pick(null);
      }
      if (bondLines && bondLines.shut) {
        bondLines.shut(); // a choice of the scan bar may be waiting for it
      }
    };
    // The list left for something else on the page, not given up: words nobody chose stay (BE21).
    var leave = function (pressed) {
      var field = opened;
      var text = find.value.trim();
      close(false);
      if (!field || field.kind === 'tick' || !field.wrap) { // (no wrap: the products of a scanned place, no box of the form)
        return;
      }
      if (field.box.value.trim() === '' || loose(field)) {
        if (text !== field.box.value.trim()) {
          put(field, text, null, true);
        }
      } else if (text !== '' && pressed) {
        left = { field: field, text: text, now: true };
      }
    };
    // A place another line of this form uses already: said, and after the empty ones (BE25).
    var usedPlaces = function () {
      var form = opened.kind === 'into' ? opened.box.closest('form[data-bond-form]') : null;
      var at = {};
      each(form ? form.querySelectorAll('tr[data-bond-line]') : [], function (row, i) {
        var f = inRow(row, 'into');
        var code = f && f !== opened && !loose(f) ? parts(f).code : '';
        if (code !== '' && !at[code]) {
          at[code] = i + 1;
        }
      });
      var lastEmpty = null;
      var moved = [];
      each(rows.children, function (li) {
        var no = at[li.getAttribute('data-code') || ''];
        var has = li.querySelector('.bp-code');
        if (no && has) {
          has.textContent = has.textContent.trim() + ', ' + fill(word('on-line'), [no]);
        }
        if (li.hasAttribute('data-empty')) {
          lastEmpty = li;
          if (no && find.value.trim() === '') {
            moved.push(li);
          }
        }
      });
      var after = lastEmpty ? lastEmpty.nextSibling : null;
      each(moved, function (li) { rows.insertBefore(li, after); });
    };
    // The line under the list: the answer's words, and its one link (who may allow an item: that page, in a tab of its own).
    var say = function (line) {
      var a = line ? line.querySelector('a[href^="/ui/"]') : null;
      says.textContent = line ? (a ? line.textContent.replace(a.textContent, '') : line.textContent).trim() : '';
      if (a) {
        var link = make('a', '', a.textContent.trim());
        link.href = a.getAttribute('href');
        link.target = '_blank';
        link.rel = 'noopener';
        says.appendChild(document.createTextNode(' '));
        says.appendChild(link);
      }
    };
    var draw = function (node) {
      var list = node.querySelector('ul[data-bond-choices]');
      var line = node.querySelector('[data-bond-says]');
      var now = opened.kind === 'tick' ? '' : parts(opened).code;
      var row = opened.box.closest('tr');
      var out = opened.kind === 'into' ? inRow(row, 'from') : null; // a move's To never offers the place it comes from
      var skip = out ? parts(out).code : '';
      var current = null;
      var hidden = false;
      empty(rows);
      each(list ? Array.prototype.slice.call(list.children) : [], function (li, i) {
        var code = li.getAttribute('data-code') || '';
        if (skip !== '' && code === skip) {
          hidden = true;
          return;
        }
        li.id = 'bond-pick-' + i;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', 'false');
        if (li.hasAttribute('data-off')) {
          li.setAttribute('aria-disabled', 'true');
        }
        if (now !== '' && code === now && can(li)) {
          li.classList.add('is-now');
          current = li;
        }
        rows.appendChild(li);
      });
      usedPlaces();
      if (hidden && !rows.firstChild) {
        says.textContent = word('same');
      } else {
        say(line);
      }
      if (opened.lost) { // a question of the scan bar asked again (scan-take-out, below)
        says.appendChild(document.createTextNode(' ' + opened.lost));
      }
      if (ticks && opened.kind === 'tick') {
        ticks.show();
      }
      mark(find.value.trim() === '' ? current : null);
      if (!active) {
        rows.scrollTop = 0;
      }
    };
    // Enter found nothing to choose: a form with a scan bar takes it from here (scan-take-out, below); on any other form the text is selected, so that the next
    // scan takes its place and is not typed on behind it (BE28)
    var missed = function (off) {
      if (bondLines && bondLines.missed) {
        bondLines.missed(opened, find, off);
      } else {
        find.select();
      }
    };
    // A whole place code ("A1-1", "a1") or a barcode names its own row or none: Enter never takes another row for it, not the only one there is, and says
    // so (BE29); where a product is asked a place's label names none ("A2" is in "Papaya 20mg", its space taken out). The arrows and a click choose any
    // row. '' for any other text, the sentence for these.
    var notHere = function () {
      var text = find.value.trim();
      var places = opened.kind === 'from' || opened.kind === 'into';
      var code = (places ? text.replace(/\s+/g, '') : text).toUpperCase(); // (words with a space, "a 2", are a product's)
      var label = /^[A-Z]{1,2}[1-9](-[1-9][0-9]?)?$/.test(code);
      if (!places && label) {
        return fill(word('label'), [code]);
      }
      if (!rows.firstChild) {
        return ''; // the answer's own words say it
      }
      if (!places) {
        return /^[0-9]{8,}$/.test(text) ? word('no-barcode') : '';
      }
      if (!label) {
        return '';
      }
      var out = opened.kind === 'into' ? inRow(opened.box.closest('tr'), 'from') : null; // (left out of a move's To)
      return word(opened.kind === 'from' ? 'no-from' : (out && parts(out).code === code ? 'same' : 'no-place'));
    };
    var enter = function () {
      var all = choices();
      var exact = Array.prototype.filter.call(rows.children, function (li) { return li.hasAttribute('data-exact'); });
      var none = exact.length === 0 ? notHere() : '';
      if (active) {
        choose(active);
      } else if (exact.length === 1) {
        if (can(exact[0])) {
          choose(exact[0]);
        } else {
          var why = exact[0].querySelector('.bp-why');
          says.textContent = (exact[0].getAttribute('data-code') || '') + ': ' + (why ? why.textContent.trim() : '');
          missed(true);
        }
      } else if (none !== '') {
        says.textContent = none;
        missed(false);
      } else if (all.length === 1 && find.value.trim() !== '') {
        choose(all[0]);
      } else if (all.length > 0) {
        mark(all[0]);
      } else {
        missed(false);
      }
    };
    // Enter in the search bar: at once, or when the answer on its way is there
    var press = function () {
      if (!waiting) {
        enter();
        return;
      }
      enterNext = true;
      if (timer) {
        load(); // a scanner's Enter comes right after its last key: ask now, choose when the answer is there
      }
    };
    var load = function () {
      window.clearTimeout(timer);
      timer = 0;
      var mine = ++turn;
      var url = opened.url;
      var pressed = enterNext;
      var sku = opened.kind === 'from' || opened.kind === 'into' ? skuOf(inRow(opened.box.closest('tr'), 'product')) : null;
      if (opened.kind === 'into' && sku !== null) {
        url += '&item=' + sku; // a place too full for it is not offered
      } else if (opened.kind === 'from') {
        if (sku === null) {
          waiting = enterNext = false;
          later = [];
          empty(rows);
          says.textContent = word('item-first');
          if (pressed) {
            missed(false);
          }
          return;
        }
        url += '&item=' + sku;
      }
      waiting = true;
      rows.setAttribute('aria-busy', 'true');
      window.setTimeout(function () {
        if (mine === turn && waiting && !rows.firstChild) {
          says.textContent = word('loading');
        }
      }, 150);
      // Refused, no connection, or no answer in time (a late one is dropped): said, and the scans behind its Enter go on. Typing again, or opening the list
      // again, asks again (BE29).
      var failed = function () {
        window.clearTimeout(slow);
        if (mine !== turn || !opened) {
          return;
        }
        turn++;
        pressed = enterNext;
        var keys = later;
        var asked = opened;
        waiting = enterNext = chosen = false;
        later = [];
        rows.removeAttribute('aria-busy');
        mark(null);
        empty(rows);
        says.textContent = (word('failed') + ' ' + (opened.lost || '')).trim();
        place();
        if (pressed) {
          missed(true);
          feed(keys, asked, true);
        }
      };
      var slow = window.setTimeout(failed, SLOW);
      fragment(url + (url.indexOf('?') < 0 ? '?' : '&') + 'q=' + encodeURIComponent(find.value.trim()), '[data-bond-fragment]')
        .then(function (node) {
          window.clearTimeout(slow);
          if (mine !== turn || !opened) {
            return;
          }
          waiting = false;
          rows.removeAttribute('aria-busy');
          draw(node);
          place();
          if (enterNext) {
            enterNext = false;
            var keys = later;
            var asked = opened;
            later = [];
            chosen = false;
            enter();
            feed(keys, asked);
          }
        })
        .catch(failed);
    };
    var open = function (field, typed) {
      if (comboOpen) {
        comboOpen.close(); // another list, of this block or of combo()
      }
      left = null;
      opened = field;
      comboOpen = field.mine;
      var product = field.kind === 'product' || field.kind === 'tick';
      find.value = typed || '';
      find.placeholder = word(product ? 'find-product' : 'find-place');
      find.setAttribute('aria-label', word(product ? 'find-product' : 'find-place'));
      rows.setAttribute('aria-label', field.label);
      rows.classList.toggle('with-ticks', field.kind === 'tick');
      if (field.kind === 'tick') {
        rows.setAttribute('aria-multiselectable', 'true');
      } else {
        rows.removeAttribute('aria-multiselectable');
      }
      shutter.textContent = word(field.kind === 'tick' ? 'done' : 'close');
      panel.hidden = false;
      field.face.setAttribute('aria-expanded', 'true');
      find.setAttribute('aria-expanded', 'true');
      place();
      find.focus();
      load();
    };
    // The keys that came after an Enter whose answer was still on its way (a scanner reads the next label within half a second), now that it has acted:
    // nothing was chosen: letters go on with the words, a whole scan is not part of them and is named, to be read again (BE29); else each one where the
    // cursor would have been: the next list, the units (figures only), the next line. The label of the only place, filled in by itself meanwhile, is that
    // place; another label is looked up there and said. What has neither a list nor a box there (the next line's scans before this one's units) is named.
    // `lost`: the list did not load.
    var feed = function (keys, asked, lost) {
      if (keys.length === 0) {
        return;
      }
      if (bondLines && bondLines.feed) { // New take-out: no label is dropped there (scan-take-out, below)
        bondLines.feed(keys, chosen, asked, lost);
        return;
      }
      var end = keys.indexOf('Enter');
      var text = (end < 0 ? keys : keys.slice(0, end)).join('');
      var rest = end < 0 ? [] : keys.slice(end + 1);
      if (!chosen) {
        var scans = scansOf(keys);
        text = scans.tail; // no Enter yet: the start of the next scan, or of the next word
        if (!opened) {
          return;
        }
        if (scans.all.length > 0) {
          says.textContent = (says.textContent + ' ' + fill(word('behind'), [scans.all.join(', ')])).trim();
        }
        if (text !== '') {
          find.value = ((find.selectionStart < find.selectionEnd ? '' : find.value) + text).slice(0, find.maxLength); // (nothing found: selected, these take its place)
          find.dispatchEvent(new window.Event('input', { bubbles: true }));
        }
        return;
      }
      if (text.trim() === '') {
        feed(rest, null); // a scanner that ends with two Enters
        return;
      }
      var at = document.activeElement;
      var row = at ? at.closest('tr') : null;
      var units = !opened && at && at.matches('input[name^="qty_"], input[data-bond-next]');
      var out = asked && asked.kind === 'product' ? inRow(asked.box.closest('tr'), 'from') : null; // filled in with the product
      if (out && out.box.value.trim() !== '' && text.trim().toUpperCase() === parts(out).code) {
        feed(rest, null);
        return;
      }
      if (units && /^[0-9]{1,7}$/.test(text)) {
        at.value = text;
        fire(at);
        if (end >= 0) {
          at.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true }));
          feed(rest, null);
        }
        return;
      }
      var to = opened || (units ? (out && out.box.value.trim() !== '' && row === out.box.closest('tr') ? out : null) : (at ? faceOf(at) : null));
      if (!to) {
        var over = scansOf(keys);
        readAgain(over.all, at);
        if (units && over.tail !== '') { // still being read: the rest of it comes here, and a barcode's last figures alone would be units
          at.value = over.tail;
          fire(at);
        }
        return;
      }
      if (opened === to) {
        find.value = text;
        load();
      } else {
        open(to, text);
      }
      if (end >= 0 && waiting) {
        enterNext = true;
        later = rest;
      }
    };
    var faceOf = function (el) {
      for (var i = 0; i < fields.length; i++) {
        if (fields[i].face === el) {
          return fields[i];
        }
      }
      return null;
    };
    panel.addEventListener('keydown', function (ev) {
      if (!opened || ev.isComposing || ev.ctrlKey || ev.metaKey || ev.altKey) {
        return;
      }
      if (ev.key === 'Enter' && ev.repeat && ev.target === find) {
        ev.preventDefault(); // held down: one Enter is one choice, not the first of the next list too
        ev.stopPropagation();
      } else if (enterNext && waiting && ev.target === find) {
        if (ev.key === 'Enter' || ev.key.length === 1) {
          later.push(ev.key);
        } else if (ev.key === 'Tab' && !ev.shiftKey && later.length > 0 && bondLines && bondLines.feed) {
          later.push('Enter'); // a scanner that ends with Tab (SC11)
        } else if (ev.key !== 'Backspace' || later.length === 0) {
          return;
        } else {
          later.pop();
        }
        ev.preventDefault();
        ev.stopPropagation();
      } else if (ev.target !== find && (ev.key === 'Escape' || (ev.key === 'Tab' && !ev.shiftKey))) {
        // on the link under the list
        if (ev.key === 'Escape') {
          ev.preventDefault();
          ev.stopPropagation();
        }
        close(true);
      }
    }, true);
    // Back from that link's tab with the item allowed: the same words are looked up again.
    window.addEventListener('focus', function () {
      if (opened && says.querySelector('a')) {
        load();
      }
    });
    find.addEventListener('input', function () {
      if (!opened) {
        return;
      }
      window.clearTimeout(timer);
      turn++; // the words changed: no answer asked for before them is drawn
      waiting = true;
      enterNext = false;
      later = [];
      mark(null);
      timer = window.setTimeout(load, 200);
    });
    find.addEventListener('keydown', function (ev) {
      if (!opened || ev.isComposing) {
        return;
      }
      var all = choices();
      var at = all.indexOf(active);
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        if (all.length > 0) {
          mark(ev.key === 'ArrowDown' ? all[Math.min(at + 1, all.length - 1)] : all[at < 0 ? all.length - 1 : Math.max(at - 1, 0)]);
        }
      } else if (ev.key === 'Enter') {
        ev.preventDefault();
        press();
      } else if (ev.key === 'Escape') {
        ev.preventDefault();
        ev.stopPropagation(); // this list only, not the drawer it may stand in
        close(true);
      } else if (ev.key === 'Tab' && (ev.shiftKey || !says.querySelector('a'))) {
        var on = opened.face;
        leave();
        on.focus(); // back on the field: the browser's own Tab goes on from there
      }
    });
    // A press in the panel keeps the cursor in the search bar; a click or a tap chooses.
    panel.addEventListener('mousedown', function (ev) {
      if (ev.target !== find) {
        ev.preventDefault();
      }
    });
    // The press that shut a list over a choice (just heard by the page's own listener) may be on Save; any later press, or a key in the form, is not that one.
    document.addEventListener('mousedown', function () {
      if (left && left.now) {
        left.now = false;
      } else {
        left = null;
      }
    }, true);
    var keyed = function () { left = null; }; // heard by the form itself: the site has one layer of keys (KG13)
    var heldBack = function (ev, form) {
      if (left === null || !form.contains(left.field.box)) {
        return false;
      }
      var back = left;
      ev.preventDefault();
      open(back.field, back.text);
      return true;
    };
    rows.addEventListener('click', function (ev) {
      var li = ev.target && ev.target.closest ? ev.target.closest('li[role="option"]') : null;
      if (li && can(li)) {
        choose(li, true);
      }
    });
    shutter.setAttribute('tabindex', '-1');
    shutter.addEventListener('click', function () { close(true); });
    document.addEventListener('focusin', function (ev) {
      if (opened && !panel.contains(ev.target) && ev.target !== opened.face) {
        leave();
      }
    });
    if (window.visualViewport) {
      each(['resize', 'scroll'], function (name) { window.visualViewport.addEventListener(name, place); });
    }

    // ---- a field: the closed dropdown in the box's place -------------------------------------------------------------------------------
    var redraw = function (field) {
      var p = parts(field);
      var full = field.kind !== 'tick' && field.box.value.trim() !== '';
      empty(field.face);
      var words = full && loose(field);
      if (!full) {
        field.face.appendChild(make('span', 'bp-ask', field.ask));
      } else if (words) {
        field.face.appendChild(make('span', 'bp-name', field.box.value.trim()));
        field.face.appendChild(make('span', 'bp-code', word('not-chosen')));
      } else if (field.kind === 'product') {
        field.face.appendChild(make('span', 'bp-name', p.name || p.code));
        if (p.name !== '' && p.code !== '') {
          field.face.appendChild(make('span', 'bp-code', p.code));
        }
      } else {
        var line = make('span', 'bp-name', p.code || p.name);
        if (p.code !== '' && p.name !== '') {
          line.appendChild(document.createTextNode(' '));
          line.appendChild(make('span', 'bp-own', p.name));
        }
        field.face.appendChild(line);
      }
      field.face.setAttribute('aria-label', field.label + ': ' + (full ? (p.code !== '' && field.kind === 'product' ? p.name + ' ' + p.code : field.box.value.trim()) : field.ask)
        + (words ? '. ' + word('not-chosen') : ''));
      field.wrap.classList.toggle('is-loose', words);
      field.wrap.classList.toggle('has-clear', full);
      field.clear.hidden = !full;
    };
    // A new choice (or none): what the box posts, its figure, the field; the page's guard of unsaved changes and the lines hear of it.
    // `words`: typed, not chosen.
    var put = function (field, value, units, words) {
      field.box.value = value;
      field.loose = words === true;
      if (units === null) {
        field.box.removeAttribute('data-units');
      } else {
        field.box.setAttribute('data-units', units);
      }
      redraw(field);
      fire(field.box);
    };
    var wipe = function (field) {
      var row = field.box.closest('tr');
      if (field.kind === 'product' && row) {
        // A line without its product is an empty line: nothing of it is left to be sent
        each(['from', 'into'], function (kind) {
          var other = inRow(row, kind);
          if (other) {
            put(other, '', null);
          }
        });
        each(row.querySelectorAll('input[name]'), function (el) { // its units; on a count sheet its count and its reason
          if (el.type === 'text' && !fieldOf(el)) {
            el.value = '';
          }
        });
      }
      put(field, '', null);
      field.face.focus();
    };
    var takeOver = function (box) {
      var kind = box.getAttribute('data-bond-pick');
      var url = box.getAttribute('data-url') || '';
      if (url.indexOf('/ui/bond/choices/') !== 0 || fieldOf(box)) {
        return;
      }
      var name = box.id !== '' ? document.querySelector('label[for="' + box.id + '"]') : null;
      var field = { box: box, kind: kind, url: url, wrap: make('div', 'bp-field'), face: make('button', 'bp-box'), clear: make('button', 'bp-clear', '\u00d7'),
        label: box.getAttribute('aria-label') || (name ? name.textContent.trim() : ''), ask: word(kind === 'product' ? 'product' : (kind === 'tick' ? 'products' : (box.closest('form[data-bond-form="move"]') ? 'choose' : 'place'))) }; // a move's two columns are narrow
      field.mine = { input: field.face, list: panel, close: function () { leave(true); }, place: place };
      field.face.type = field.clear.type = 'button';
      field.face.setAttribute('aria-haspopup', 'listbox');
      field.face.setAttribute('aria-expanded', 'false');
      field.face.setAttribute('aria-keyshortcuts', 'Delete');
      field.clear.setAttribute('tabindex', '-1'); // Delete on the field does the same: no stop more for Tab on every line
      field.clear.setAttribute('aria-label', fill(word('clear'), [field.label]));
      field.wrap.appendChild(field.face);
      field.wrap.appendChild(field.clear);
      box.parentNode.insertBefore(field.wrap, box.nextSibling);
      if (box.id !== '') {
        field.face.id = box.id; // its label leads to the field now
        box.removeAttribute('id');
      }
      box.hidden = true;
      box.removeAttribute('list');
      box.required = false;
      fields.push(field);
      redraw(field);
      field.face.addEventListener('click', function () {
        if (opened === field) {
          close(true);
        } else {
          open(field, loose(field) ? field.box.value.trim() : '');
        }
      });
      field.face.addEventListener('keydown', function (ev) {
        if (ev.ctrlKey || ev.metaKey || ev.isComposing) {
          return;
        }
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
          ev.preventDefault();
          open(field, loose(field) ? field.box.value.trim() : '');
        } else if ((ev.key === 'Delete' || ev.key === 'Backspace') && !field.clear.hidden) {
          ev.preventDefault();
          wipe(field);
        } else if (!ev.altKey && ev.key.length === 1 && ev.key !== ' ' && ev.key !== '/') {
          ev.preventDefault(); // a letter, or a scanner's first figure: the list opens with it, the rest goes on in the search bar
          ev.stopPropagation();
          open(field, ev.key);
        }
      });
      field.clear.addEventListener('click', function () { wipe(field); });
      if (box.hasAttribute('autofocus')) {
        box.removeAttribute('autofocus');
        field.face.focus();
      }
      return field;
    };

    // ---- the lines of a put-in, take-out or move -----------------------------------------------------------------------------------------
    var step = function (el) {
      if (el) {
        el.focus();
        if (el.select) {
          el.select();
        }
      }
    };
    // The next thing a line needs: its product, its place(s), then its units. `on`: its list opens too (BE23: after a choice in the same line; after the
    // units the next line's product only gets the cursor, its list would lie over the button that saves).
    var goOn = function (row, on) {
      var next = null;
      each(['product', 'from', 'into'], function (kind) {
        var f = inRow(row, kind);
        if (f && next === null && (f.box.value.trim() === '' || loose(f))) {
          next = f;
        }
      });
      if (next && on) {
        open(next, loose(next) ? next.box.value.trim() : '');
        return;
      }
      step(next ? next.face : row.querySelector('input[name^="qty_"], input[data-bond-next]'));
    };
    var choose = function (li, pressed) {
      var field = opened;
      chosen = true;
      readAgain([]); // what was to be scanned again is being scanned, or was seen
      if (field.kind === 'tick') {
        ticks.turn(li, pressed);
        return;
      }
      if (field.pick) { // opened by a scan: it says which line the choice goes on
        var pick = field.pick;
        field.pick = null;
        close(false);
        pick(li);
        return;
      }
      var row = field.box.closest('tr');
      var value = li.getAttribute('data-value') || '';
      var other = field.box.value !== value;
      close(false);
      put(field, value, li.getAttribute('data-units'));
      if (field.kind === 'product') {
        var out = inRow(row, 'from');
        if (out && other) {
          // The place belongs to the product: the only one that holds it by itself, else it is asked
          var one = li.getAttribute('data-one');
          put(out, one || '', one ? li.getAttribute('data-units') : null);
        }
      }
      var into = inRow(row, 'into');
      if (into && inRow(row, 'from') && into.box.value.trim() !== '' && parts(into).code === parts(inRow(row, 'from')).code) {
        put(into, '', null); // a move to the place it comes from: asked again
      }
      goOn(row, true);
    };
    each(document.querySelectorAll('form[data-bond-form]'), function (form) {
      var body = form.querySelector('table.bond-form-lines > tbody');
      var count = form.querySelector('input[data-bond-rows]');
      var total = form.querySelector('[data-bond-total]');
      var more = form.querySelector('[data-bond-more]');
      var max = parseInt(form.getAttribute('data-max') || '', 10) || 1;
      var putIn = form.getAttribute('data-bond-form') === 'put_in';
      if (!body || !count || !body.lastElementChild) {
        return;
      }
      if (more) {
        more.parentNode.removeChild(more); // the empty line comes by itself (and Enter in the note presses Save, not this)
      }
      // An empty line as the server draws one, before anything is put on it: every line added is a copy of it.
      var blank = body.lastElementChild.cloneNode(true);
      blank.classList.remove('bond-bad');
      each(blank.querySelectorAll('input'), function (el) {
        each(['value', 'data-units', 'autofocus'], function (a) { el.removeAttribute(a); });
        el.value = ''; // typed before the script came: a copy keeps it
      });
      each(blank.querySelectorAll('[data-bond-of], [data-bond-over]'), empty);
      var lines = function () { return body.querySelectorAll('tr[data-bond-line]'); };
      var used = function (row) {
        return Array.prototype.some.call(row.querySelectorAll('input[name]'), function (el) { return el.value.trim() !== ''; });
      };
      var add = function () {
        var no = lines().length + 1;
        if (no > max) {
          return null;
        }
        var row = blank.cloneNode(true);
        each(row.querySelectorAll('input[name]'), function (el) {
          el.setAttribute('name', el.getAttribute('name').replace(/_[0-9]+$/, '_' + no));
          el.setAttribute('aria-label', (el.getAttribute('aria-label') || '').replace(/[0-9]+(?=[^0-9]*$)/, String(no)));
        });
        row.querySelector('td.c-no').textContent = String(no);
        body.appendChild(row);
        each(row.querySelectorAll('input[data-bond-pick]'), takeOver);
        count.value = String(no);
        return row;
      };
      // After every change: "of 3,600 there" beside the units, "Only 3,600 there." when the lines of one product and place ask for more (all of them
      // together), the total, and an empty line under the last one used. What is here says so only: the server's refusal is the guard.
      var refresh = function () {
        var asked = {};
        var n = 0;
        var units = 0;
        each(lines(), function (row) {
          var item = inRow(row, 'product');
          var out = inRow(row, 'from');
          var qty = row.querySelector('input[name^="qty_"]');
          var of = row.querySelector('[data-bond-of]');
          var over = row.querySelector('[data-bond-over]');
          var sku = skuOf(item);
          var holder = putIn ? item : out;
          var has = sku !== null && holder && holder.box.value.trim() !== '' && holder.box.hasAttribute('data-units') ? parseInt(holder.box.getAttribute('data-units'), 10) : null;
          var asks = amount(qty.value);
          var key = sku + '|' + (putIn || !out ? '' : parts(out).code);
          asked[key] = (asked[key] || 0) + asks;
          var tooMany = has !== null && asks > 0 && asked[key] > has;
          var text = has === null ? '' : fill(word(putIn ? 'of-here' : 'of-there'), [commas(has)]);
          var warn = tooMany ? fill(word(putIn ? 'over-here' : 'over-there'), [commas(has)]) : '';
          if (of.textContent !== text) {
            of.textContent = text;
          }
          if (over.textContent !== warn) {
            over.textContent = warn;
          }
          qty.setAttribute('aria-invalid', tooMany ? 'true' : 'false');
          if (sku !== null && asks > 0) {
            n++;
            units += asks;
          }
        });
        if (total) {
          total.hidden = n === 0;
          total.textContent = n === 1 && units === 1 ? word('total-unit') : n === 1 ? fill(word('total-one'), [commas(units)]) : fill(word('total'), [commas(n), commas(units)]);
        }
        if (used(body.lastElementChild)) {
          add();
        }
        // On cards one empty line is enough (app.css hides the others: .bond-rest)
        var free = false;
        each(lines(), function (row) {
          var filled = used(row);
          row.classList.toggle('bond-rest', free && !filled);
          free = free || !filled;
        });
      };
      each(form.querySelectorAll('input[data-bond-pick]'), takeOver);
      form.addEventListener('input', refresh);
      form.addEventListener('change', function (ev) {
        if (ev.target && /^qty_/.test(ev.target.name || '')) {
          ev.target.value = plain(ev.target.value); // "3,600" is 3600
          refresh();
        }
      });
      body.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter' || ev.isComposing || !/^qty_/.test(ev.target.name || '')) {
          return;
        }
        ev.preventDefault(); // Enter goes to the next line, it never sends the form
        var row = ev.target.closest('tr[data-bond-line]');
        if (form.hasAttribute('data-bond-one') && Array.prototype.filter.call(lines(), used).length === 1 && used(row)) {
          step(save); // started from a page with its product: one line is all (BE23); the next Enter presses it
          return;
        }
        var next = row.nextElementSibling || add();
        if (next && window.getComputedStyle(next).display === 'none') {
          next = Array.prototype.filter.call(lines(), function (l) { return !used(l); })[0];
        }
        if (next) {
          goOn(next);
        }
      });
      var save = form.querySelector('.actions button[type="submit"]');
      if (save) {
        save.addEventListener('keydown', function (ev) {
          if (ev.key === 'Enter' && ev.repeat) {
            ev.preventDefault(); // the Enter that brought the cursor here, still held down
          }
        });
      }
      form.addEventListener('keydown', keyed, true);
      form.addEventListener('submit', function (ev) {
        if (heldBack(ev, form)) {
          return;
        }
        each(form.querySelectorAll('input[name^="qty_"]'), function (el) { el.value = plain(el.value); });
      });
      refresh();
      bondLines = { form: form, panel: panel, lines: lines, used: used, add: add, inRow: inRow, put: put, parts: parts, skuOf: skuOf, open: open, close: close, place: place,
        slow: SLOW, scansOf: scansOf, amount: amount, plain: plain, fire: fire, fill: fill, press: press, leave: leave, opened: function () { return opened; },
        held: function (ev) { return heldBack(ev, form); } }; // for the scan bar (scan-take-out, below): it fills these same lines
    });

    // ---- a count sheet: the items found there (no figure: a blind count); Enter goes to the next line, never sends the sheet --------------
    each(document.querySelectorAll('form.bond-count-sheet'), function (form) {
      each(form.querySelectorAll('input[data-bond-pick]'), takeOver);
      form.addEventListener('keydown', keyed, true);
      form.addEventListener('submit', function (ev) { heldBack(ev, form); });
      form.addEventListener('keydown', function (ev) {
        if (ev.key !== 'Enter' || ev.isComposing || !ev.target.hasAttribute || !ev.target.hasAttribute('data-bond-next')) {
          return;
        }
        ev.preventDefault();
        var next = ev.target.closest('tr').nextElementSibling;
        if (next) {
          goOn(next);
        } else {
          step(form.querySelector('button[type="submit"]'));
        }
      });
    });

    // ---- "Allow items in the bond": ticks, several at once, all of them or none ------------------------------------------------------------
    each(document.querySelectorAll('form.bond-admit'), function (form) {
      var box = form.querySelector('input[data-bond-pick="tick"]');
      var ids = form.querySelector('input[data-bond-items]');
      var list = form.querySelector('ul[data-bond-ticked]');
      var go = form.querySelector('button[data-bond-go]');
      var field = box && ids && list && go ? takeOver(box) : null;
      if (!field) {
        return;
      }
      box.value = ''; // what is ticked is what is sent
      redraw(field);
      var max = parseInt(ids.getAttribute('data-max') || '', 10) || 1;
      var held = function (id) { return list.querySelector('li[data-sku="' + id + '"]'); };
      var off = function (li) {
        var x = make('button', 'btn sm ghost', list.getAttribute('data-untick') || '');
        x.type = 'button';
        x.setAttribute('aria-label', fill(list.getAttribute('data-untick-label') || '', [li.textContent.trim()]));
        x.addEventListener('click', function () {
          var near = li.nextElementSibling || li.previousElementSibling;
          list.removeChild(li);
          count();
          step(near ? near.querySelector('button') : field.face);
        });
        li.appendChild(document.createTextNode(' '));
        li.appendChild(x);
      };
      var count = function () {
        var all = [];
        each(list.children, function (li) { all.push(li.getAttribute('data-sku')); });
        ids.value = all.join(',');
        go.disabled = all.length === 0;
        go.textContent = all.length === 0 ? go.getAttribute('data-none') : (all.length === 1 ? go.getAttribute('data-one') : fill(go.getAttribute('data-many') || '', [all.length]));
        list.hidden = all.length === 0;
      };
      ticks = {
        show: function () {
          each(rows.children, function (li) { li.setAttribute('aria-selected', held(li.getAttribute('data-sku')) ? 'true' : 'false'); });
        },
        turn: function (li, pressed) {
          var id = li.getAttribute('data-sku') || '';
          var have = held(id);
          if (have && !pressed) {
            says.textContent = word('ticked-already'); // Enter, or its label scanned twice, only ever ticks; a click unticks
            find.select();
            return;
          }
          if (have) {
            list.removeChild(have);
          } else if (list.children.length >= max) {
            says.textContent = ids.getAttribute('data-too-many') || '';
            return;
          } else {
            var row = make('li');
            row.setAttribute('data-sku', id);
            row.appendChild(make('span', 'fp-t-name', li.getAttribute('data-value') || ''));
            list.appendChild(row);
            off(row);
          }
          count();
          ticks.show();
          find.select(); // the next words, or the next scan, take the place of these
        }
      };
      each(list.children, off);
      count();
    });
    // Back on the page with the browser's Back: the fields show what their boxes hold.
    window.addEventListener('pageshow', function () { each(fields, redraw); });
  })();
  // ==== end bond-easy ================================================================================================================

  // ==== scan-take-out (CW-1308; docs/decisions.md SC1-SC15): New take-out by scanning the labels of the places =======================
  // The owner, 23 Dec 2026: "when i scan the code ... it load the product then staff just have to enter in the qunity taken". A scanner is a keyboard: it types
  // what the label says ("A1-1") and sends Enter (or Tab). The box over the lines takes it, asks the server what is there (the fragment of
  // /ui/bond/choices/scan: read only), and the product and the place go into the next empty line of bond-easy's form, the cursor into its units; Enter there
  // leads back to the box. One scan at a time, the others wait their turn (`waits`); what cannot be filled is said in one sentence and nothing is filled.
  // A scan that lands in Units, in a list, in the note or nowhere is taken from there (SC4, SC11). The words are the bar's (data-*) and the server's; nothing
  // here sends anything. No test of the PHP side runs this: tools/bond/js/scan.js does, key by key (docs/dev.md).
  (function () {
    var bar = document.querySelector('[data-bond-scan]');
    var on = bondLines;
    if (!bar || !on || !window.fetch || !window.DOMParser) {
      return;
    }
    var form = on.form;
    var box = bar.querySelector('input');
    var hint = bar.querySelector('.sc-hint');
    var said = bar.querySelector('.sc-said');
    var word = function (name, args) { return on.fill(bar.getAttribute('data-' + name) || '', args || []); };
    // A scan: {text}; read in Units also el (that box), keep (the units left in it), sure (they stood there before the scan) and asks (some were lost)
    var waits = []; // what was scanned while `now` is looked up or a choice is open, in order
    var now = null; // the scan whose turn it is
    var last = null; // the line of the last scan that found one: the cursor goes to its units
    var notes = []; // the sentences of these scans: they stay until the next one
    var choosing = false; // the products of a place are asked: a label read meanwhile waits too
    var asks = null; // a choice that waits until the list someone opened by hand is shut and nobody types or presses (SC14, SC15)
    var given = null; // the scan of a place whose products were asked, given up by this very press: a Take out it makes is held
    var SLOW = on.slow;
    var LABEL = /^[a-z]{1,2}[1-9](-[1-9][0-9]?)?$/i; // a place's label
    var CODE = /^([a-z]{1,2}[1-9](-[1-9][0-9]?)?|[0-9]{8,}|(cw-|#)[0-9]+)$/i; // what a scanner reads: a label, a barcode, a CW number

    // ---- what the bar says: a refusal (red), a note, "Looking up", or (heard, not seen: the marked line shows it) what was found ------------
    var tell = function (state, text) {
      said.setAttribute('data-state', state);
      if (said.textContent !== text) {
        said.textContent = text;
      }
      hint.hidden = text !== '' && state !== 'found';
    };
    var tellNotes = function () {
      tell(notes.some(function (n) { return n.bad; }) ? 'bad' : 'note', notes.map(function (n) { return n.text; }).join(' '));
    };
    var note = function (text, bad, once) { // once: takes the place of the note of that name
      notes = notes.filter(function (n) { return n.text !== text && (!once || n.once !== once); });
      notes.push({ text: text, bad: bad, once: once });
      tellNotes();
    };
    var texts = function (scans) { return scans.map(function (one) { return one.text; }).join(', '); };

    // ---- the lines -------------------------------------------------------------------------------------------------------------------------
    var unitsOf = function (row) { return row.querySelector('input[name^="qty_"]'); };
    var numberOf = function (row) { return Array.prototype.indexOf.call(on.lines(), row) + 1; };
    var bare = function (row) { return row.hasAttribute('data-scanned') && on.amount(unitsOf(row).value) === 0; }; // a scanned line still without its units
    var first = function (test) { return Array.prototype.filter.call(on.lines(), test)[0] || null; };
    var toBox = function () {
      box.setAttribute('inputmode', 'none'); // a handheld reads the next label: its keyboard would only cover the lines (a tap on the box brings it)
      box.focus({ preventScroll: true }); // the bar is always in sight (app.css)
    };
    // The cursor into a line's units, the line marked and in sight from its product's name down, right under the bar on a phone.
    var toUnits = function (row) {
      each(on.lines(), function (r) { r.classList.toggle('sc-now', r === row); });
      unitsOf(row).focus({ preventScroll: true });
      unitsOf(row).select();
      form.style.setProperty('--sc-h', bar.offsetHeight + 'px');
      row.scrollIntoView({ block: isWide() ? 'nearest' : 'start' });
    };
    // The product (and its place) of an answer or a choice onto a line: the one that has both already, else `row`, else the next empty one.
    var fillLine = function (li, place, units, row) {
      var code = place.split(' ')[0];
      var same = code === '' ? null : first(function (r) {
        return r !== row && on.skuOf(on.inRow(r, 'product')) === li.getAttribute('data-sku') && on.parts(on.inRow(r, 'from')).code === code;
      });
      if (same) {
        note(word('again', [code, numberOf(same)]), false);
      } else {
        var by = on.opened() ? on.opened().box.closest('tr') : null; // someone is choosing the product of this line: another one
        row = row || first(function (r) { return !on.used(r) && r !== by; }) || on.add();
        if (!row) {
          note(word('full', [now.text]), true);
          return null;
        }
        on.put(on.inRow(row, 'product'), li.getAttribute('data-value') || '', li.getAttribute('data-units'));
        on.put(on.inRow(row, 'from'), place, place === '' ? null : units);
      }
      last = same || row;
      last.setAttribute('data-scanned', '1');
      bar.classList.add('is-used');
      return last;
    };

    // ---- one scan after the other ------------------------------------------------------------------------------------------------------------
    var ask = function (scan) {
      if (!now) { // nothing on its way: what was said of the scans before is over
        notes = [];
        last = null;
      }
      waits.push(scan);
      next();
    };
    // A scan read in Units that named nothing to take: what stood before it may be no units at all ("2k", "1e3"), so they are asked again, and the bar says so
    // (SC4: a wrong quantity is never guessed). The cursor goes back to units still to be typed.
    var unread = function (scan) {
      if (!scan.el) {
        return;
      }
      var row = scan.el.closest('tr[data-bond-line]');
      if (!scan.sure && scan.el.value === scan.keep && scan.edits === editsOf(scan.el)) { // (else: typed anew meanwhile, the same number too: SC15)
        scan.el.value = '';
        on.fire(scan.el);
        note(word('retype', [numberOf(row)]), true, 'units ' + numberOf(row));
      }
      if (scan.el.value.trim() === '' && on.used(row)) {
        row.setAttribute('data-scanned', '1');
        last = row;
      }
    };
    var done = function () { // this one's turn is over
      now = null;
      if (last && !last.hasAttribute('data-scanned')) {
        last = null; // emptied by hand meanwhile
      }
      if (!on.opened() && on.panel.contains(document.activeElement)) {
        toBox(); // the cursor is still in the list just shut: what is read next goes into the box, not into nothing (SC14)
      }
      if (waits.length > 0) {
        next();
        return;
      }
      if (last && notes.length === 0) {
        tell('found', word('found', [on.parts(on.inRow(last, 'product')).name, numberOf(last)]));
      } else {
        tellNotes();
      }
      // The cursor moves only from the box (or the list just shut), Take out, or nowhere; never while the next label is being read into the box, or into a list
      var at = document.activeElement;
      if (last && box.value.trim() === '' && !on.opened() && (!at || at === document.body || at === box || (form.contains(at) && at.type === 'submit'))) {
        toUnits(last);
      }
    };
    var next = function () {
      if (now || waits.length === 0) {
        return;
      }
      now = waits.shift();
      // One to five figures are no code: units typed before the cursor was in Units. They are not put on a line by themselves: said, the cursor goes there
      var open = /^[0-9]{1,5}$/.test(on.plain(now.text)) ? (last && bare(last) ? last : first(bare)) : null;
      if (open) {
        last = open;
        note(word('typed', [now.text, numberOf(open)]), true, 'units ' + numberOf(open));
        done();
        return;
      }
      if (notes.length === 0 && said.textContent !== '' && said.getAttribute('data-state') !== 'found') {
        tell('wait', word('looking', [now.text])); // what the scan before it was told goes at once: the same sentence again is seen as a new one
      }
      var over = false;
      var end = function (then) {
        if (!over) {
          over = true;
          window.clearTimeout(slow);
          window.clearTimeout(looking);
          then();
        }
      };
      // No answer, or a late one: nothing is filled, and the scans waiting behind it are named too: none is dropped in silence.
      var lost = function (why) {
        end(function () {
          var all = [now].concat(waits);
          waits = [];
          note(word(why, [texts(all)]), true);
          each(all, unread);
          done();
        });
      };
      var slow = window.setTimeout(function () { lost('failed'); }, SLOW);
      var looking = window.setTimeout(function () {
        if (notes.length === 0) {
          tell('wait', word('looking', [now.text]));
        }
      }, 150);
      fragment((bar.getAttribute('data-url') || '') + '?q=' + encodeURIComponent(now.text), '[data-bond-fragment]').then(function (node) {
        end(function () { answer(node); });
      }, function (err) {
        var status = err ? err.status : 0; // the sign-in page in the answer's place (200): the session ended; another answer: refused; none: the connection
        lost(status === 200 || status === 401 ? 'out' : (status > 0 ? 'refused' : 'failed'));
      });
    };
    // One product and one place: onto a line. Several products on the place: the products' list (BE1), only that place's. A product on several
    // places: onto a line, its place's own list open. Nothing: the server's sentence.
    var answer = function (node) {
      var found = node.querySelectorAll('ul[data-bond-choices] > li');
      var li = found[0];
      var from = li && now.asks ? now.el.closest('tr[data-bond-line]') : null;
      if (from && on.used(from) && now.edits === editsOf(now.el)) { // a barcode right after figures: its product is found, the units before it are asked again
        from.setAttribute('data-scanned', '1');
        note(word('retype', [numberOf(from)]), false, 'units ' + numberOf(from));
      }
      if (!li) {
        note(node.querySelector('[data-bond-says]').textContent.trim(), true);
        unread(now);
        done();
      } else if (found.length > 1) {
        var code = (li.getAttribute('data-one') || '').split(' ')[0];
        var list = { box: box, face: box, kind: 'product', url: (bar.getAttribute('data-products') || '') + '&place=' + encodeURIComponent(code), label: word('several', [code]) };
        list.mine = { input: box, list: on.panel, close: function () { given = { text: now.text, now: true }; on.close(false); }, place: on.place };
        choose(list, word('which', [code]), function (one) {
          box.removeAttribute('aria-expanded');
          if (one) {
            fillLine(one, one.getAttribute('data-one') || '', one.getAttribute('data-units'), null);
          } else {
            note(word('given', [code]), false); // shut without a choice, whatever way: the place is on no line
          }
        });
      } else if (li.hasAttribute('data-one')) {
        fillLine(li, li.getAttribute('data-one'), li.getAttribute('data-units'), null);
        done();
      } else {
        var row = fillLine(li, '', null, null);
        if (!row) {
          done();
          return;
        }
        last = null; // its place is asked first
        var has = function (r) { return on.skuOf(on.inRow(r, 'product')) === li.getAttribute('data-sku'); };
        // The question is this line's while it has this product and no place: changed by hand meanwhile, nothing is asked and nothing written on it (SC15)
        var stands = function () { return has(row) && on.inRow(row, 'from').box.value.trim() === ''; };
        var name = (li.getAttribute('data-value') || '').replace(/^\S+\s+/, '');
        choose(on.inRow(row, 'from'), word('where', [name]), function (one) {
          if (!stands()) {
            if (!first(has)) {
              note(word('gone', [name]), false);
            }
          } else if (one && fillLine(li, one.getAttribute('data-value') || '', one.getAttribute('data-units'), row) !== row) {
            unitsOf(row).value = ''; // on another line already: this one is empty again, whole
            each(['from', 'product'], function (kind) { on.put(on.inRow(row, kind), '', null); });
          }
        }, stands);
      }
    };
    // Whether a person is busy: the cursor in Units, in the note or in another box of the page, or a mouse button down (the click that ends
    // it is for what was there when it began). No list opens over that (SC15)
    var pressed = false;
    var busy = function () {
      var el = document.activeElement;
      return pressed || (kbTyping(el) && el !== box && !on.panel.contains(el));
    };
    // The list of a question of the bar, and what to do with its answer (null: shut without one). `stands`: whether its line is still as it was asked for.
    // The bar says the question (`words`) while it is open or waits, never "Looking up" still.
    var choose = function (field, words, then, stands) {
      var waiting = on.opened() || busy();
      if (notes.length === 0 && (!stands || stands())) {
        tell(waiting ? 'note' : 'wait', words);
      }
      if (waiting) { // the list someone is in is not taken from them (SC13), nor the keys they type, nor their click (SC15)
        asks = function () { choose(field, words, then, stands); };
        asks.over = function () { return !!stands && !stands(); }; // answered by hand, or its line changed: no longer said
        return;
      }
      if (stands && !stands()) {
        then(null);
        done();
        return;
      }
      var read = box.value; // the next label, half read into the box: it goes on in the list's search bar
      box.value = '';
      choosing = field.kind === 'product';
      field.pick = function (li) {
        choosing = false;
        field.lost = '';
        if (li) { // answered: what its list did not load for is over (on.feed)
          notes = notes.filter(function (n) { return !/^list /.test(n.once || ''); });
        }
        then(li);
        done();
      };
      on.open(field, read);
      if (choosing) {
        on.panel.querySelector('input').placeholder = field.label; // "Products on A3"
      }
    };
    on.shut = function () {
      window.setTimeout(function () { // (the next list of the line may open right after it: BE23; then its units are typed first: SC14)
        var ask = asks;
        if (ask && !on.opened() && !busy()) {
          asks = null;
          ask();
        } else if (ask && !on.opened() && ask.over()) {
          tellNotes();
        }
      }, 0);
    };
    document.addEventListener('focusout', function () {
      if (asks) {
        on.shut();
      }
    });
    document.addEventListener('mousedown', function (ev) { pressed = ev.button === 0; }, true);
    each(['mouseup', 'click', 'dragend', 'mousemove'], function (name) { // (a drag, a menu or the scrollbar may end a press untold: the next move tells)
      document.addEventListener(name, function (ev) {
        if (pressed && (name !== 'mousemove' || ev.buttons === 0)) {
          pressed = false;
          on.shut();
        }
      }, true);
    });

    // ---- the box ------------------------------------------------------------------------------------------------------------------------------
    box.addEventListener('keydown', function (ev) {
      var text = box.value.trim();
      if (ev.isComposing || (ev.key !== 'Enter' && (ev.key !== 'Tab' || ev.shiftKey || text === ''))) {
        return;
      }
      ev.preventDefault();
      box.value = '';
      if (text !== '') {
        ask({ text: text });
      }
    });

    // ---- a scan read in a list's search bar (SC11): a place's label is no product's name, and a scanner that sends Tab means Enter --------------------
    on.panel.addEventListener('keydown', function (ev) {
      var find = ev.target;
      var field = on.opened();
      var text = (find.value || '').trim();
      if (!field || ev.defaultPrevented || ev.isComposing || text === '' || (ev.key !== 'Enter' && (ev.key !== 'Tab' || ev.shiftKey))) {
        return;
      }
      var label = field.kind === 'product' && LABEL.test(text) && !on.panel.querySelector('li.is-active'); // (the arrows chose one: that one)
      if (!label && (ev.key === 'Enter' || (!field.pick && !CODE.test(text)))) {
        return; // the list's own way (BE2)
      }
      ev.preventDefault();
      ev.stopPropagation();
      if (!label) {
        on.press();
      } else if (choosing) { // the products of a place are asked: the label waits, the list stays
        ask({ text: text });
        find.value = '';
        on.fire(find); // the place's products again
      } else {
        on.close(false);
        toBox();
        ask({ text: text });
      }
    }, true);
    // Enter found nothing in the list. The places of a line, opened by hand or left by an arrow: the next label goes to the bar. Else (a list a scan
    // opened, one that did not load, a place that cannot be chosen) the text is selected: the next scan takes its place.
    on.missed = function (field, find, off) {
      var text = find.value.trim();
      if (off || field.pick || field.kind !== 'from' || !CODE.test(text)) {
        find.select();
        return;
      }
      on.close(false);
      toBox();
      ask({ text: text });
    };
    // The keys that came after an Enter in a list whose answer was still on its way (BE21), now that it has acted: they are typed where the cursor is, one after
    // the other, as they would have been (SC13): the next list, the units, the box. A code that a list opened by hand did not have goes to the bar first, which
    // says so; words nobody chose stay in their box, marked. `lost`: the list did not load. When it was a question's, the code read for it is named and the
    // question asked again; the scans behind that code are the bar's, they would only take its place there (SC15).
    on.feed = function (keys, chosen, asked, lost) {
      var field = on.opened();
      if (lost && field && field.pick) {
        var find = on.panel.querySelector('input');
        var code = find.value.trim();
        var cut = keys.lastIndexOf('Enter') + 1;
        var scans = on.scansOf(keys.slice(0, cut)).all;
        if (code !== '' && scans[0] !== code) { // (the same one read again: it is asked again)
          field.lost = word('failed', [code]); // under the list too: on a phone it lies over the bar
          note(field.lost, true, 'list ' + code);
          each(scans, function (text) { ask({ text: text }); });
          find.value = '';
          on.fire(find);
          keys = keys.slice(cut);
        }
      }
      var end = keys.indexOf('Enter');
      if (keys.length > 0 && !chosen && field && !field.pick) {
        var text = on.panel.querySelector('input').value.trim();
        if (CODE.test(text)) {
          on.close(false);
          toBox();
          ask({ text: text });
        } else if (end >= 0) {
          on.leave();
          toBox();
        }
      }
      var out = chosen && asked && asked.kind === 'product' ? on.inRow(asked.box.closest('tr'), 'from') : null; // its only place, filled in with it: its label is that place
      if (out && end > 0 && out.box.value.trim() !== '' && keys.slice(0, end).join('').trim().toUpperCase() === on.parts(out).code) {
        keys = keys.slice(end + 1);
      }
      feeding = true;
      keys.forEach(function (key, i) {
        var el = document.activeElement || document.body;
        if (key === 'Enter' && (i === 0 || keys[i - 1] === 'Enter')) {
          return; // a scanner that ends with two Enters
        }
        if (el.dispatchEvent(new window.KeyboardEvent('keydown', { key: key, bubbles: true, cancelable: true })) && key !== 'Enter' && el.setRangeText) {
          el.dispatchEvent(new window.InputEvent('beforeinput', { data: key, inputType: 'insertText', bubbles: true, cancelable: true }));
          el.setRangeText(key, el.selectionStart, el.selectionEnd, 'end');
          el.dispatchEvent(new window.InputEvent('input', { data: key, inputType: 'insertText', bubbles: true }));
        }
      });
      feeding = false;
    };
    // A list left by a press while an Enter in it waited for its answer: the scans read behind that Enter are looked up; what has no Enter yet stands in the
    // box, where Take out finds it (SC14).
    on.kept = function (keys) {
      var scans = on.scansOf(keys);
      box.value += scans.tail;
      each(scans.all, function (text) { ask({ text: text }); });
    };
    box.addEventListener('pointerdown', function () { box.setAttribute('inputmode', 'text'); }); // touched: someone types the code by hand

    // ---- Units ---------------------------------------------------------------------------------------------------------------------------------
    // Eight figures or more are never units: the product's barcode at their end (a GTIN by its check digit), else all of them.
    var barcodeIn = function (figures) {
      return [figures.length, 13, 12, 14, 8].filter(function (n) {
        var sum = 0;
        for (var i = 0; i < n; i++) {
          sum += parseInt(figures.charAt(figures.length - 1 - i), 10) * (i % 2 === 0 ? 1 : 3);
        }
        return [8, 12, 13, 14].indexOf(n) >= 0 && n <= figures.length && sum % 10 === 0;
      }).map(function (n) { return figures.slice(-n); })[0] || figures;
    };
    var LETTER = /[a-z#]/i;
    var isUnits = function (el) { return /^qty_/.test(el.name || ''); };
    var remark = form.querySelector('input[name="note"]');
    // How often a units box was typed in: a scan keeps the count it left (`edits`), so that units typed anew before its answer are known, the same number too
    var edits = {};
    var editsOf = function (el) { return edits[el.name] || 0; };
    form.addEventListener('input', function (ev) {
      if (isUnits(ev.target)) {
        edits[ev.target.name] = editsOf(ev.target) + 1;
      }
    }, true);
    // A scanner's keys come within a few thousandths of a second of each other, a person's do not (by the keys' own clock); a keyboard app gives the whole
    // code in one go. `run` is the box (Units or the note) as it stood when the last run of such keys began. `hand`: not a scanner's keys only (pasted, a key
    // held down, or typed again by on.feed).
    var run = { el: null, at: 0, value: '', from: 0, tail: '', edits: 0, hand: false };
    var feeding = false;
    var heard = function (el, at, hand) {
      if (el !== run.el || at - run.at > 80) {
        run = { el: el, at: at, value: el.value, from: el.selectionStart, tail: el.value.slice(el.selectionEnd), edits: editsOf(el), hand: false };
      }
      run.at = at;
      run.hand = run.hand || hand || feeding;
    };
    form.addEventListener('keydown', function (ev) {
      if (ev.key.length === 1 && (isUnits(ev.target) || ev.target === remark)) { // (Shift, Enter, an arrow: no letter)
        heard(ev.target, ev.timeStamp, ev.repeat);
      }
    }, true);
    form.addEventListener('beforeinput', function (ev) {
      if (!isUnits(ev.target) && ev.target !== remark) {
        return;
      }
      if ((ev.data || '').length > 1) { // all of it in one go
        run.el = null;
        heard(ev.target, ev.timeStamp, false);
      }
      run.hand = run.hand || ev.inputType !== 'insertText';
    }, true);
    var was = { el: null, value: '', edits: 0 }; // what a units box held when a key took the place of all of it
    var cut = null; // a units box as it stood when the first letter came into it, and where: a scan may land in the middle of "300"
    form.addEventListener('beforeinput', function (ev) {
      var el = ev.target;
      if (!isUnits(el)) {
        return;
      }
      var from = el.selectionStart;
      var tail = el.value.slice(el.selectionEnd);
      if (from === 0 && tail === '') {
        was = { el: el, value: el.value, edits: editsOf(el) };
      }
      if (LETTER.test(ev.data || '') && !LETTER.test(el.value)) {
        cut = { el: el, value: el.value, from: from, tail: tail, edits: editsOf(el), whole: on.plain(el.value.slice(0, from) + tail) === '' };
      }
    });
    // What was scanned into a units box ("300A1-2", "A1-2"), or null when it holds units only. The box is left with the whole number that stood there before the
    // scan (`keep`), wherever the cursor was. Where that cannot be told it is left empty and asked again: never part of a number. Where units end and a
    // barcode begins cannot be told either ("30" "0123" or "300" "123").
    var takeScan = function (el) {
      var figures = el.value.replace(/[^0-9]/g, ''); // ("1,200" and a barcode behind it: no thousands any more)
      var scan = null;
      var before = null; // how often the box was typed in before the scan, when it holds again what stood in it
      if (LETTER.test(el.value)) {
        var c = cut && cut.el === el && el.value.length >= cut.from + cut.tail.length && el.value.slice(0, cut.from) === cut.value.slice(0, cut.from)
          && el.value.slice(el.value.length - cut.tail.length) === cut.tail ? cut : null;
        // (figures in front of the label in what came: units and label in one go, a paste)
        var m = /^\s*([0-9][0-9, ]*)?([\s\S]*)$/.exec(c ? el.value.slice(c.from, el.value.length - c.tail.length) : el.value);
        var stood = m[1] || (c ? c.value : '');
        var keep = c && (!m[1] || c.whole) && /^[0-9]{1,7}$/.test(on.plain(stood)) ? on.plain(stood) : '';
        var lost = keep === '' && /[0-9]/.test(stood);
        scan = { text: m[2].trim(), el: el, keep: keep, sure: !!c && c.whole && !m[1] && !lost, asks: lost };
        before = c && !m[1] && !lost ? c.edits : null;
      } else if (/^[0-9]{8,}$/.test(figures)) {
        var code = barcodeIn(figures);
        if (run.el === el && !run.hand && run.from === 0 && run.tail === '' && /^[0-9]{1,7}$/.test(on.plain(run.value))) {
          // one scan took the place of a whole number: all of it is the code and that number is known, as with letters (SC15)
          scan = { text: figures, el: el, keep: on.plain(run.value), sure: true, asks: false };
          before = run.edits;
        } else {
          var old = code === figures && was.el === el && /^[0-9]{1,7}$/.test(on.plain(was.value)) ? on.plain(was.value) : '';
          scan = { text: code, el: el, keep: old, sure: false, asks: code !== figures };
          before = code === figures && was.el === el && (old !== '' || was.value.trim() === '') ? was.edits : null;
        }
      }
      if (scan) {
        cut = null;
        run.el = null;
        el.value = scan.keep;
        on.fire(el);
        if (before !== null) {
          edits[el.name] = before;
        }
        scan.edits = editsOf(el);
      }
      return scan;
    };
    // (before bond-easy's own Enter: BE2's way stays for a line filled by hand)
    form.addEventListener('keydown', function (ev) {
      given = null;
      if (ev.isComposing || !isUnits(ev.target) || (ev.key !== 'Enter' && (ev.key !== 'Tab' || ev.shiftKey))) {
        return;
      }
      var row = ev.target.closest('tr[data-bond-line]');
      var scan = takeScan(ev.target);
      if (!scan && (ev.key === 'Tab' || !row.hasAttribute('data-scanned'))) {
        return;
      }
      ev.preventDefault();
      ev.stopPropagation();
      if (scan) {
        toBox();
        ask(scan);
      } else if (on.amount(ev.target.value) === 0) {
        tell('bad', word('units', [numberOf(row)])); // a scanner may send a second Enter: the line is not left without its units
        ev.target.setAttribute('aria-invalid', 'true'); // (until something is typed: bond-easy judges it again)
        ev.target.setAttribute('aria-describedby', said.id);
      } else {
        notes = notes.filter(function (n) { return n.once !== 'units ' + numberOf(row); }); // they are there now
        tellNotes();
        var open = first(bare); // two labels read one after the other
        if (open) {
          toUnits(open);
        } else {
          toBox();
        }
      }
    }, true);
    form.addEventListener('change', function (ev) { // left with the mouse, a label still in it (before bond-easy tidies the figures)
      var scan = isUnits(ev.target) ? takeScan(ev.target) : null;
      if (scan) {
        ask(scan);
      }
    }, true);

    // ---- the note (SC12, SC15): Enter there never sends the form, and a place's label or a product's barcode read there goes to the bar. The note stays as it
    // stood when that run of keys began (`run`, above); a barcode that was pasted or typed by hand is part of the note -----------------------------------
    remark.addEventListener('keydown', function (ev) {
      if (ev.isComposing || (ev.key !== 'Enter' && (ev.key !== 'Tab' || ev.shiftKey))) {
        return;
      }
      var all = remark.value.trim();
      var text = run.el === remark ? remark.value.slice(run.from, remark.value.length - run.tail.length).trim() : '';
      var read = LABEL.test(text) || (!run.hand && /^[0-9]{8,}$/.test(text));
      var rest = read ? run.value : '';
      text = read ? text : (LABEL.test(all) ? all : ''); // (a slow scanner, nothing else in the note)
      if (text === '' && ev.key === 'Tab') {
        return;
      }
      ev.preventDefault();
      toBox();
      if (text !== '') {
        run.el = null;
        remark.value = rest;
        on.fire(remark);
        ask({ text: text });
      }
    });
    // After every change: a line emptied is no scanned line any more.
    var tidy = function () {
      each(on.lines(), function (row) {
        if (!on.used(row)) {
          row.removeAttribute('data-scanned');
          row.classList.remove('sc-now');
        }
        unitsOf(row).maxLength = 120; // a label read here is read whole; units over 7 figures are refused as before
        unitsOf(row).removeAttribute('aria-describedby'); // (bond-easy judged them all again)
        unitsOf(row).setAttribute('enterkeyhint', 'next'); // a phone's keypad sends Enter then, instead of going to the next box by itself
      });
    };
    form.addEventListener('input', tidy);
    // Take out pressed while a label is still being read or looked up, or by the press that shut the products of a scanned place: it would be left out, so
    // nothing is sent yet and the bar says why. (A later press, or a key in the form, is not that press: the bar has said it by then.)
    document.addEventListener('mousedown', function () { // (after the page's own, which shut the list)
      if (given && given.now) {
        given.now = false;
      } else {
        given = null;
      }
    }, true);
    form.addEventListener('submit', function (ev) {
      var text = box.value.trim();
      var words = on.held(ev); // words typed over a choice: nothing is sent and their list is back (BE21): that is what is said, not this too
      var out = given ? [given] : [];
      given = null;
      box.value = '';
      if (text !== '') {
        ask({ text: text });
      }
      if (now) {
        out = out.concat(now, waits);
      }
      if (out.length > 0 && !words) {
        note(word('wait', [texts(out)]), false, 'wait');
      }
      if (out.length > 0 || text !== '') {
        ev.preventDefault();
      }
    }, true);

    // ---- a scan with the cursor in no field, or on a button (the scanner's Enter must not press it): the keys' layer brings it here (KEYS, `scan`) ----
    kb.scan = {
      free: function (t) { return !t.closest || !t.closest('input, select, textarea, [contenteditable], .bp-box, [role="dialog"], .chat-widget'); },
      take: function (key) {
        toBox();
        box.value += key;
      },
    };

    form.classList.add('has-scan');
    if (!isWide()) {
      each(form.querySelectorAll('p.actions'), function (p) { p.classList.add('sticky'); }); // Take out stays under the thumb
    }
    bar.hidden = false;
    tidy();
    var wrong = form.querySelector('input[name^="qty_"][autofocus]');
    if (bar.hasAttribute('data-start')) {
      toBox();
    } else if (wrong && wrong.value !== '') { // a refused form: the figures typed next, or a scan, take the place of the wrong units
      wrong.focus();
      wrong.select();
    }
  })();
  // ==== end scan-take-out ============================================================================================================

  // ==== bond-labels (CW-1329; docs/decisions.md BW74): Bond set-up > Places, the labels of many places at once ======================
  // Staff ticked up to 453 places one by one, and each tick was a part of the address: from about 515 on the web server refused it and every tick was lost.
  // So the ticks travel as ONE short field, `places`: the ticked numbers rising, neighbours joined ("16-19,21,30-35"), never a number that is not
  // ticked. Only what is sent changes (formdata): the boxes stay ticked after the download. They go with a bay's button too: it prints that bay only,
  // but a wrong first sticker asked again there comes back with them. And many are ticked at once: a box in each bay's head, "Tick all places" and
  // "Untick all" beside the print button, which says how many are ticked. A level that is split into lines is left to a hand (data-hand: its lines have
  // labels of their own). Each tick makes the browser style this long page again, so many boxes are set first and what follows them once. The words are
  // the page's. A browser that does not know formdata (Safari before 15) keeps the page as it is without this block: with "Tick all places" there two
  // presses would make the address too long again.
  (function () {
    var form = document.getElementById('labels-form');
    var print = form ? form.querySelector('button[data-ticked-n]') : null;
    if (!print || !window.FormDataEvent) {
      return;
    }
    var none = print.textContent;
    var bays = [];
    var update = function () {
      var all = 0;
      each(bays, function (bay) {
        var ticked = 0;
        var left = 0; // not ticked, of those the bay's box ticks
        each(bay.places, function (b) {
          if (b.checked) {
            ticked++;
          } else if (!b.hasAttribute('data-hand')) {
            left++;
          }
        });
        bay.box.checked = ticked > 0 && left === 0;
        bay.box.indeterminate = ticked > 0 && left > 0;
        all += ticked;
      });
      print.textContent = all === 0 ? none : print.getAttribute('data-ticked-n').replace('%s', all.toLocaleString('en-GB'));
    };
    var set = function (list, on) {
      each(list, function (b) { if (!on || !b.hasAttribute('data-hand')) { b.checked = on; } });
      update();
    };
    var places = document.querySelectorAll('input[name="place[]"][form="labels-form"]');
    each(places, function (b) { b.addEventListener('change', update); });
    each(document.querySelectorAll('.bond-bay th[data-tick-bay]'), function (head) {
      var bay = { box: document.createElement('input'), places: head.closest('table').querySelectorAll('input[name="place[]"]') };
      bay.box.type = 'checkbox';
      bay.box.title = form.getAttribute('data-tick-note');
      bay.box.addEventListener('change', function () { set(bay.places, bay.box.checked); });
      var label = document.createElement('label');
      var words = document.createElement('span');
      label.className = 'bond-tick-bay';
      words.textContent = head.getAttribute('data-tick-bay');
      label.appendChild(bay.box);
      label.appendChild(words);
      head.appendChild(label);
      bays.push(bay);
    });
    each(['data-untick-all', 'data-tick-all'], function (name) { // each right after the print button: the last one made stands first
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'btn ghost bond-tick-all';
      b.textContent = form.getAttribute(name);
      if (name === 'data-tick-all') {
        b.title = form.getAttribute('data-tick-note');
      }
      b.addEventListener('click', function () { set(places, name === 'data-tick-all'); });
      print.insertAdjacentElement('afterend', b);
    });
    var ranges = function (ids) {
      var parts = [];
      each(ids, function (id) {
        var last = parts[parts.length - 1];
        if (last && id === last[1] + 1) {
          last[1] = id;
        } else {
          parts.push([id, id]);
        }
      });
      return parts.map(function (p) { return p[0] === p[1] ? String(p[0]) : p[0] + '-' + p[1]; }).join(',');
    };
    form.addEventListener('formdata', function (ev) {
      var ids = ev.formData.getAll('place[]').map(Number).sort(function (a, b) { return a - b; });
      ev.formData.delete('place[]');
      if (ids.length > 0) {
        ev.formData.append('places', ranges(ids));
      }
    });
    update(); // a refusal came back with its ticks
    window.addEventListener('pageshow', update); // the browser put ticks back (Back, a reload)
  })();
  // ==== end bond-labels ==============================================================================================================

  // ==== reorder-list (CW-1303; docs/decisions.md RF6, RF7): Purchasing > Reorder, the list of what to buy ===========================
  // What is ticked in products, single items and money, in the bar at the bottom, kept right at every tick and amount; "Tick all" and
  // "Untick all" of a group ("Tick all" leaves the rows a person ticks by hand, data-hand: on a draft, on the way, hidden, bought
  // elsewhere, and never a shut box or an amount of 0); Enter in an amount goes to the next one, never sends the page (without the
  // script the form's first button is a shut one, so Enter does nothing). "Supplier has none" and its way back (data-keep) leave
  // the page and come back to the same list: the ticks and amounts of the other rows are put back once, each only for the supplier item
  // and pack it was typed for, and a row that was not there before stays unticked. An amount nobody typed is not kept: the list may suggest
  // another one now (data-rl-amount: the one suggested). A ticked row that is not on the page any more is named above the list
  // (data-rl-gone). A row's own cost (data-rl-cost) follows the amount in its box. The words are the page's (Words::REORDER_ROW).
  // (Read and thrown away on whatever page comes next, and used only on the list the press came back to: it never waits for a later visit.)
  var RL_KEEP = 'cw-reorder-kept';
  var rlKept = null;
  try {
    rlKept = JSON.parse(window.sessionStorage.getItem(RL_KEEP) || 'null');
    window.sessionStorage.removeItem(RL_KEEP);
  } catch (e) {
    rlKept = null;
  }
  if (!rlKept || !rlKept.rows || Date.now() - rlKept.at >= 60000 || !/[?&]notice=(later|again)(&|$)/.test(window.location.search)) {
    rlKept = null;
  }
  each(rlKept ? document.querySelectorAll('[data-rl-gone]') : [], function (box) {
    var pressed = (/[?&]item=([0-9]+)/.exec(window.location.search) || [])[1]; // the row whose button was pressed: the notice says it
    var word = function (k, v) { return v.reduce(function (t, x) { return t.replace('%s', function () { return x; }); }, box.getAttribute('data-' + k) || ''); };
    var names = [];
    each(Object.keys(rlKept.rows), function (id) {
      var k = rlKept.rows[id];
      if (k[0] && k[5] && id !== pressed && !document.querySelector('input[name="pick_' + id + '"]')) {
        names.push(k[6] === '' ? k[5] : word('had', [k[5], k[6]]));
      }
    });
    if (names.length > 0) {
      var all = names.slice(0, 10).join(', ') + (names.length > 10 ? ' ' + word('more', [String(names.length - 10)]) : '');
      box.textContent = names.length === 1 ? word('one', [all]) : word('many', [String(names.length), all]);
      box.hidden = false;
    }
  });
  each(document.querySelectorAll('form[data-rl]'), function (form) {
    var ticks = form.querySelectorAll('input[data-rl-tick]');
    var said = form.querySelector('[data-rl-picked]');
    var amountOf = function (tick) {
      var row = tick.closest('tr');
      return row ? row.querySelector('input[data-rl-amount]') : null;
    };
    var whole = function (box) {
      var v = box ? box.value.trim() : '';
      return /^[0-9]{1,7}$/.test(v) ? parseInt(v, 10) : 0;
    };
    var field = function (name) {
      var f = form.elements[name];
      return f ? f.value : '';
    };
    var pounds = function (e4) { return '\u00a3' + (Math.round(e4 / 100) / 100).toLocaleString('en-GB', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); };
    var costOf = function (row) {
      var t = row ? row.querySelector('input[data-rl-tick]') : null;
      var cell = row ? row.querySelector('[data-rl-cost]') : null;
      if (t && cell && t.getAttribute('data-price') !== '') { // no price: the dash stays
        cell.textContent = pounds(whole(amountOf(t)) * parseInt(t.getAttribute('data-price'), 10));
      }
    };
    var count = function () {
      if (!said) {
        return;
      }
      var n = 0;
      var items = 0;
      var cost = 0;
      var bare = 0;
      each(ticks, function (t) {
        if (!t.checked || t.disabled) {
          return;
        }
        var packs = whole(amountOf(t));
        n++;
        items += packs * (parseInt(t.getAttribute('data-upp'), 10) || 1);
        if (t.getAttribute('data-price') === '') {
          bare++;
        } else {
          cost += packs * parseInt(t.getAttribute('data-price'), 10);
        }
      });
      var word = function (k) { return said.getAttribute('data-' + k) || ''; };
      var num = function (v) { return v.toLocaleString('en-GB'); };
      said.textContent = n === 0 ? word('none') : word('text').replace('%s', num(n)).replace('%s', items === 1 ? word('one') : word('many').replace('%s', num(items)))
        .replace('%s', pounds(cost))
        + (bare > 0 ? ' ' + word('no-price').replace('%s', num(bare)) : '');
      said.hidden = false;
    };
    each(form.querySelectorAll('[data-rl-ticks]'), function (p) {
      p.hidden = false;
      each(p.querySelectorAll('button[data-rl-all]'), function (b) {
        b.addEventListener('click', function () {
          var on = b.getAttribute('data-rl-all') === '1';
          each(p.parentNode.querySelectorAll('input[data-rl-tick]'), function (t) {
            if (!on) {
              t.checked = false;
            } else if (!t.disabled && !t.hasAttribute('data-hand') && whole(amountOf(t)) > 0) {
              t.checked = true;
            }
          });
          form.setAttribute('data-dirty', '1');
          count();
        });
      });
    });
    form.addEventListener('change', count);
    form.addEventListener('input', function (ev) {
      if (ev.target.hasAttribute && ev.target.hasAttribute('data-rl-amount')) {
        costOf(ev.target.closest('tr'));
      }
      count();
    });
    form.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' || !ev.target.hasAttribute || !ev.target.hasAttribute('data-rl-amount')) {
        return;
      }
      ev.preventDefault();
      var open = Array.prototype.filter.call(form.querySelectorAll('input[data-rl-amount]'), function (a) {
        var wrap = a.closest('.table-wrap');
        return a === ev.target || !wrap || !wrap.hidden;
      });
      var next = open[open.indexOf(ev.target) + 1];
      if (next) {
        next.focus();
        next.select();
      }
    });
    // Kept over the press of a row's own button, once, for this tab only.
    each(form.querySelectorAll('button[data-keep]'), function (b) {
      b.addEventListener('click', function () {
        var rows = {};
        each(ticks, function (t) {
          var id = t.name.slice(5);
          var a = amountOf(t);
          var amount = a ? a.value : '';
          rows[id] = [t.checked, a && amount !== a.getAttribute('data-rl-amount') ? amount : null, field('si_' + id), field('upp_' + id), t.hasAttribute('data-hand'),
            t.getAttribute('data-name') || '', amount];
        });
        try {
          window.sessionStorage.setItem(RL_KEEP, JSON.stringify({ at: Date.now(), y: window.pageYOffset, dirty: form.hasAttribute('data-dirty'), rows: rows }));
        } catch (e) {
          return; // no storage in this browser: the list comes back as it is drawn
        }
      });
    });
    var kept = rlKept;
    if (kept) {
      each(ticks, function (t) {
        var id = t.name.slice(5);
        var k = kept.rows[id];
        var a = amountOf(t);
        if (!k || t.disabled) {
          t.checked = false;
        } else if (k[2] !== field('si_' + id) || k[3] !== field('upp_' + id)) {
          t.checked = false;
          if (!t.closest('tr').querySelector('.inline-alert')) {
            tell(t.closest('tr').querySelector('th'), form.getAttribute('data-changed') || '');
          }
        } else {
          t.checked = k[0] && (k[4] || !t.hasAttribute('data-hand')); // just hidden, or on a draft since: a person ticks it again
          if (a && k[1] !== null) { a.value = k[1]; }
        }
      });
      if (kept.dirty) {
        form.setAttribute('data-dirty', '1');
      }
      window.scrollTo(0, kept.y || 0);
    }
    each(form.querySelectorAll('input[data-rl-amount]'), function (a) { // typed before: put back just now, or on a page drawn again after a refusal
      if (a.value !== a.getAttribute('data-rl-amount')) {
        costOf(a.closest('tr'));
      }
    });
    count();
  });
  // ==== end reorder-list ===============================================================================================================

  // Print (the PurchaseOrder and Reports boards; docs/decisions.md DG6): the button is hidden without the script; with it, the browser's print.
  // A save without leaving the page draws the head again (a draft's paper, docs/decisions.md LP3): its button is shown and wired again.
  var showPrint = function () {
    each(document.querySelectorAll('button[data-print]'), function (b) {
      b.hidden = false;
      if (!b.hasAttribute('data-print-on')) {
        b.setAttribute('data-print-on', '1');
        b.addEventListener('click', function () { window.print(); });
      }
    });
  };
  showPrint();
  document.addEventListener('kg-swapped', showPrint);

  // New delivery: "receive all as ordered" follows the purchase order chosen.
  each(document.querySelectorAll('select[data-ticks]'), function (s) {
    var box = document.getElementById(s.getAttribute('data-ticks'));
    if (!box) {
      return;
    }
    s.addEventListener('change', function () { box.checked = s.value !== ''; });
  });

  // The quick adjustment screen (docs/decisions.md AG1-AG8; the owner's drawing of 2 Nov 2026: "ERPNext is easier"). The lines are drawn here from the form's
  // data-rows and the row template, and one empty line is always ready at the end. A line's product box is the site's one dropdown (combo), filled from the
  // read-only fragment of the products route (2 characters or more, 300 ms after the last key). Tab or Enter takes the choice marked, else the first one (when
  // the answer is still on its way, as with a scanner, it is taken when it comes), and goes to Units; Tab or Enter in Units goes to the next line, or to After
  // when Units is empty; After sets Units, and Units sets After. Up and Down move between the lines of a column, Left and Right between the cells (in a text
  // box from its ends). Sending puts every line in one field (`lines`): the server checks everything; here a typed word that names no product stops the send.
  // The site's keys work here too (docs/decisions.md AJ1-AJ8; the owner, 6 Nov 2026: "check all purchase order, purchase invoice, sales order like this all
  // form"): this grid is kb.grid for the one table of keys (KEYS): Ctrl+S the page's Save (never "Make it final"), Ctrl+Delete / Alt+R / the x a line out
  // with "Line 3 removed." and Undo (Alt+U, Ctrl+Z when not typing), Ctrl+D the box above (Units, Why, After), Ctrl+Enter / Insert / Alt+N the empty
  // line, the hint line and "All keys (?)". Save (and Ctrl+S) is sent without leaving the page (KG24's one fetch, AJ4): the answer is put in place
  // (swapIn), a new adjustment's first save makes the page its draft's; anything else changes nothing, says so, and the next Save is a plain post.
  each(document.querySelectorAll('form[data-aj-grid]'), function (form) {
    var base = form.getAttribute('data-options') || '';
    var body = form.querySelector('tbody[data-aj-rows]');
    var tpl = form.querySelector('template[data-aj-row]');
    var lines = form.querySelector('input[name="lines"]');
    var alarm = form.querySelector('[data-aj-alarm]');
    var warehouse = form.querySelector('select[name="warehouse"]');
    if (base.indexOf('/ui/stock/adjustments/products?') !== 0 || !body || !tpl || !tpl.content || !lines || !alarm || !warehouse) {
      return;
    }
    var CELLS = ['p', 'u', 'w', 'a'];
    var marker = '[data-aj-fragment]';
    var refreshing = false; // the figures are on their way from another warehouse: After waits for them
    var note = form.querySelector('input[name="note"]');
    var whyAll = form.querySelector('select[name="why"]');
    var rows = [];
    var made = 0;
    var table = form.querySelector('table.aj-table') || body;
    var counters = form.querySelectorAll('[data-aj-count]');
    var undoLine = form.querySelector('[data-kg-undo-line]');
    var undoText = undoLine ? undoLine.querySelector('[data-kg-undo-text]') : null;
    var undoButton = undoLine ? undoLine.querySelector('button[data-kg-undo]') : null;
    var word = function (name) { return form.getAttribute('data-' + name) || ''; };
    var editor = form.getAttribute('data-kg-editor') || '';
    var sending = false; // a save on its way without leaving the page (AJ4): nothing of the lines changes until its answer
    var plain = false; // a save that got no answer of this page: the next one is a plain post
    var undo = null; // the last line removed (AJ2): { r: the line, at: where it was }
    var bulk = false; // many lines drawn at once (the page's first drawing, a save's answer): the numbers and sums once, at the end (AJ7)
    // The line the red words ask a product for ("Choose a product on line 3.", the page's own check before a send; AJ13): the words belong to
    // it. They go with it when it is removed, and say its number as it is now (a line above removed, or put back by Undo): renumber(). Any other
    // words said meanwhile end that.
    var chooseFor = null;
    var say = function (text) {
      alarm.textContent = text;
      alarm.hidden = text === '';
      chooseFor = null;
    };
    var lookers = 0; // the lines whose product search is on its way: the alarm line says "Looking…" for them
    var number = function (n) { return Number(n).toLocaleString('en-GB'); };
    var units = function (r) {
      var v = r.u.value.trim();
      return /^[+-]?[0-9]{1,8}$/.test(v) ? parseInt(v, 10) : null;
    };
    var blank = function (r) { return r.sku === null && r.p.value.trim() === ''; };
    var count = function () {
      var n = { products: 0, found: 0, gone: 0 };
      each(rows, function (r) {
        var v = units(r);
        if (r.sku !== null && v !== null && v !== 0) {
          n.products += 1;
          n.found += v > 0 ? v : 0;
          n.gone += v < 0 ? -v : 0;
        }
      });
      each(counters, function (el) {
        var v = n[el.getAttribute('data-aj-count')];
        el.textContent = ((v === 1 && el.getAttribute('data-one')) || el.getAttribute('data-text') || '').replace('{n}', number(v));
      });
    };
    // A line's figures from its product and units; `typing`: After is what the person is typing, left as it is.
    var show = function (r, typing) {
      var v = units(r);
      r.tr.classList.toggle('is-up', v !== null && v > 0);
      r.tr.classList.toggle('is-down', v !== null && v < 0);
      // r.at: the warehouse its stock figure is for. Another warehouse on show (a look-up that left it out, or failed after it was chosen there):
      // no stock shown, After off, never the other warehouse's figure (Codex re-checks 1-3, MEDIUM).
      var known = r.sku !== null && r.at === warehouse.value;
      r.tr.classList.toggle('is-below', known && v !== null && r.hand + v < 0);
      r.w.classList.toggle('is-own', r.w.value !== '');
      r.now.textContent = known ? number(r.hand) : '';
      r.a.disabled = !known || refreshing;
      if (!typing) {
        r.a.value = known && v !== null ? number(r.hand + v) : '';
      }
      if (!bulk) {
        count();
      }
    };
    var goTo = function (el) {
      el.focus();
      if (el.select) {
        el.select();
      }
    };
    // A reason may ask for a note (the Reasons page): the box says so, and Make it final waits for it.
    var noted = function (select) {
      var o = select && select.options[select.selectedIndex];
      return !!o && o.getAttribute('data-note') === '1';
    };
    var noteWanted = function () {
      return rows.some(function (r) { return r.sku !== null && (r.w.value !== '' ? noted(r.w) : noted(whyAll)); });
    };
    var noteHint = function () {
      if (note) {
        note.placeholder = form.getAttribute(noteWanted() ? 'data-note-hint' : 'data-optional') || '';
      }
    };
    var renumber = function () {
      each(rows, function (r, i) { r.no.textContent = String(i + 1); });
      if (chooseFor !== null) {
        var asked = chooseFor;
        var at = rows.indexOf(asked);
        say(at < 0 ? '' : word('choose').replace('{n}', String(at + 1)));
        chooseFor = at < 0 ? null : asked;
      }
    };
    var add; // (the lines make lines)
    var hold = function () { // one empty line stays ready at the end
      if (rows.length === 0 || !blank(rows[rows.length - 1])) {
        add({});
      }
    };
    var nextLine = function (r) {
      hold();
      goTo(rows[rows.indexOf(r) + 1].p);
    };
    var move = function (ev, r, field) {
      var i = rows.indexOf(r);
      if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
        ev.preventDefault();
        var to = rows[i + (ev.key === 'ArrowDown' ? 1 : -1)];
        if (to) {
          goTo(to[field].disabled ? to.u : to[field]);
        }
      } else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowRight') {
        var t = ev.target;
        if (t.tagName === 'INPUT' && !(ev.key === 'ArrowLeft' ? t.selectionStart === 0 : t.selectionEnd === t.value.length)) {
          return;
        }
        var next = r[CELLS[CELLS.indexOf(field) + (ev.key === 'ArrowRight' ? 1 : -1)]];
        if (next && !next.disabled) {
          ev.preventDefault();
          goTo(next);
        }
      }
    };
    // After typed (the count): Units are the difference from the stock on show (AG5, AG6).
    var fromAfter = function (r) {
      var t = r.a.value.replace(/[,\s]/g, '');
      var d = /^-?[0-9]{1,8}$/.test(t) ? parseInt(t, 10) - r.hand : null;
      r.u.value = d === null ? '' : (d > 0 ? '+' + d : String(d));
      show(r, true);
    };
    // A line out at once (its x, Ctrl+Delete, Cmd+Backspace, Alt+R; AJ2): "Line 3 removed." with Undo until the next removal or a send, the cursor in
    // the same box of the line that takes its place; never the empty line at the end, nor while a save is on its way. The line given up for good
    // takes its list with it.
    var forgetUndo = function () {
      if (undo) {
        undo.r.drop();
        undo = null;
      }
      if (undoLine) {
        undoLine.hidden = true;
      }
      if (undoText) {
        undoText.textContent = '';
      }
    };
    var boxOf = function (r, field) {
      return r.sku === null ? r.p : (r[field] && !r[field].disabled ? r[field] : r.u);
    };
    var removeRow = function (r, field) {
      var at = rows.indexOf(r);
      if (sending || at < 0 || (at === rows.length - 1 && blank(r))) {
        return false;
      }
      forgetUndo();
      r.forget();
      rows.splice(at, 1);
      body.removeChild(r.tr);
      form.setAttribute('data-dirty', '1');
      hold();
      renumber();
      count();
      noteHint();
      if (undoText && undoButton) {
        undo = { r: r, at: at };
        undoText.textContent = word('removed').replace('%s', String(at + 1));
        undoLine.hidden = false;
      } else {
        r.drop();
      }
      goTo(boxOf(rows[Math.min(at, rows.length - 1)], field));
      return true;
    };
    var putBack = function () {
      if (!undo || sending) {
        return;
      }
      var u = undo;
      undo = null;
      forgetUndo();
      var at = Math.min(u.at, rows.length);
      body.insertBefore(u.r.tr, rows[at] ? rows[at].tr : null);
      rows.splice(at, 0, u.r);
      form.setAttribute('data-dirty', '1');
      show(u.r);
      renumber();
      noteHint();
      goTo(boxOf(u.r, 'u'));
    };
    if (undoButton) {
      undoButton.addEventListener('click', putBack);
    }
    add = function (d) {
      var tr = tpl.content.firstElementChild.cloneNode(true);
      var cell = function (name) { return tr.querySelector('[data-cell="' + name + '"]'); };
      var list = tr.querySelector('ul');
      list.id = 'aj-list-' + (++made);
      var r = { tr: tr, p: cell('p'), u: cell('u'), w: cell('w'), a: cell('a'), no: tr.querySelector('[data-aj-no]'), code: tr.querySelector('[data-aj-code]'),
        now: tr.querySelector('[data-aj-now]'), sku: null, hand: 0, line: 0, at: warehouse.value }; // a drawn line's figures: the page's warehouse
      body.appendChild(tr);
      rows.push(r);
      var timer = 0;
      var turn = 0;
      var waiting = false; // Tab or Enter came before the answer: the first choice is taken when it comes
      var asking = false; // this line's search is on its way
      var rest = function () {
        if (asking) {
          asking = false;
          lookers--;
        }
      };
      // A search given up (Esc, the empty line's key, its line removed, another warehouse) says nothing more: its "Looking…" goes, unless
      // another line's search is still on its way. Words that are not its own (a refusal, "Failed.") stay (the staging look of 10 Nov 2026:
      // "Looking…" stayed, in red, until the next search).
      var hush = function () {
        if (!asking) {
          return;
        }
        rest();
        if (lookers === 0 && alarm.textContent === (form.getAttribute('data-loading') || '')) {
          say('');
        }
      };
      var options = function () { return list.querySelectorAll('li[role="option"]'); };
      var c = null;
      var draw = function (from, wh) {
        while (list.firstChild) {
          list.removeChild(list.firstChild);
        }
        each(from, function (o, i) {
          var li = document.createElement('li');
          li.id = list.id + '-' + i;
          li.setAttribute('role', 'option');
          li.setAttribute('aria-selected', 'false');
          li.setAttribute('data-wh', wh || ''); // the warehouse its stock is for (Codex re-check 4)
          each(['data-label', 'data-sku', 'data-code', 'data-hand', 'data-units'], function (name) {
            li.setAttribute(name, o.getAttribute(name) || '');
          });
          var part = function (cls) { var p = o.querySelector('.' + cls); return p ? p.textContent.trim() : ''; };
          twoLines(li, part('sm-opt-name'), part('sm-opt-meta'));
          list.appendChild(li);
        });
        c.mark(-1);
      };
      var take = function (li) {
        if (sending) {
          return; // a save is on its way: the line stays as it was sent (AJ4)
        }
        window.clearTimeout(timer);
        turn++;
        waiting = false;
        rest();
        r.sku = parseInt(li.getAttribute('data-sku'), 10);
        r.hand = parseInt(li.getAttribute('data-hand'), 10) || 0;
        r.at = li.getAttribute('data-wh') || warehouse.value; // the warehouse its box asked for
        r.p.value = li.getAttribute('data-label') || '';
        r.code.textContent = li.getAttribute('data-code') || '';
        var scan = parseInt(li.getAttribute('data-units'), 10) || 1;
        if (scan > 1 && r.u.value.trim() === '') {
          r.u.value = '+' + scan; // a case's barcode stands for its units
        }
        draw([]);
        c.close();
        say('');
        show(r);
        noteHint();
        hold();
        goTo(r.u);
      };
      var load = function (q) {
        var mine = ++turn;
        var wh = warehouse.value;
        if (!asking) {
          asking = true;
          lookers++;
        }
        say(form.getAttribute('data-loading') || '');
        fragment(base + 'warehouse=' + encodeURIComponent(wh) + '&q=' + encodeURIComponent(q), marker)
          .then(function (node) {
            if (mine !== turn) {
              return;
            }
            rest();
            draw(node.querySelectorAll('ul[data-aj-choices] > li[data-sku]'), wh);
            var says = node.querySelector('[data-aj-says]');
            say(says ? says.textContent.trim() : '');
            var all = options();
            if (waiting && all.length > 0) {
              take(all[0]);
              return;
            }
            waiting = false;
            c.open(); // (only while the box has the focus)
          })
          .catch(function () {
            if (mine !== turn) {
              return;
            }
            rest();
            waiting = false;
            draw([]);
            say(form.getAttribute('data-failed') || '');
          });
      };
      var commit = function () {
        if (r.sku !== null) {
          goTo(r.u);
          return;
        }
        var all = options();
        if (all.length > 0) {
          take(list.querySelector('li.is-active') || all[0]);
          return;
        }
        var v = r.p.value.trim();
        if (v.length >= 2) {
          waiting = true;
          window.clearTimeout(timer);
          load(v);
        }
      };
      c = combo(r.p, list, {
        options: options,
        choose: take,
        enter: function (ev) {
          if (ev.ctrlKey || ev.metaKey || ev.altKey) {
            return; // Ctrl+Enter: the site's keys (the empty line, AJ1)
          }
          ev.preventDefault();
          commit();
        },
      });
      r.forget = function () { // the search on show was for another warehouse
        window.clearTimeout(timer);
        turn++;
        waiting = false;
        hush();
        draw([]);
        c.close();
      };
      r.drop = function () {
        window.clearTimeout(timer);
        turn++;
        hush();
        c.close();
        if (list.parentNode) {
          list.parentNode.removeChild(list);
        }
      };
      r.p.addEventListener('input', function () {
        window.clearTimeout(timer);
        turn++;
        waiting = false;
        rest();
        r.sku = null;
        r.hand = 0;
        r.line = 0;
        r.code.textContent = '';
        c.unshut();
        draw([]);
        say('');
        show(r);
        var v = r.p.value.trim();
        if (v.length >= 2) {
          timer = window.setTimeout(function () { load(v); }, 300);
        }
      });
      r.p.addEventListener('keydown', function (ev) {
        if (ev.isComposing || ev.defaultPrevented) {
          return; // the list took the key
        }
        if (ev.key === 'Escape') {
          r.forget(); // Esc leaves the box (the keys' layer): a search on its way, or one Enter asked for, chooses nothing after it; the words stay
          return;
        }
        if (ev.key === 'Tab' && !ev.shiftKey && !blank(r)) {
          ev.preventDefault();
          commit();
          return;
        }
        move(ev, r, 'p');
      });
      r.u.addEventListener('input', function () { show(r); });
      r.u.addEventListener('keydown', function (ev) {
        if (!ev.ctrlKey && !ev.metaKey && !ev.altKey && ((ev.key === 'Tab' && !ev.shiftKey) || ev.key === 'Enter')) {
          if (r.sku === null) {
            return; // an empty line: Tab leaves the table
          }
          ev.preventDefault();
          if (r.u.value.trim() === '') {
            goTo(r.a);
          } else {
            nextLine(r);
          }
          return;
        }
        move(ev, r, 'u');
      });
      r.w.addEventListener('keydown', function (ev) { move(ev, r, 'w'); });
      r.w.addEventListener('change', function () {
        show(r);
        noteHint();
      });
      r.a.addEventListener('input', function () { fromAfter(r); });
      r.a.addEventListener('blur', function () { show(r); });
      r.a.addEventListener('keydown', function (ev) {
        if (!ev.ctrlKey && !ev.metaKey && !ev.altKey && ((ev.key === 'Tab' && !ev.shiftKey) || ev.key === 'Enter')) {
          ev.preventDefault();
          nextLine(r);
          return;
        }
        move(ev, r, 'a');
      });
      tr.querySelector('[data-aj-x]').addEventListener('click', function () { removeRow(r, 'u'); });
      if (d.sku) {
        r.sku = d.sku;
        r.line = d.l || 0;
        r.hand = d.hand || 0;
        r.p.value = d.name || '';
        r.code.textContent = d.code || '';
        r.u.value = d.u || '';
        r.w.value = d.r || '';
      }
      show(r);
      if (!bulk) {
        renumber();
        noteHint();
      }
      return r;
    };
    // Many lines at once ($drawn: the page's, or a save's answer): drawn, then numbered and summed once (AJ7).
    var drawAll = function (drawn) {
      bulk = true;
      try {
        each(drawn, function (d) { add(d); });
        hold();
      } finally {
        bulk = false;
      }
      renumber();
      count();
      noteHint();
    };
    var kept = [];
    try {
      kept = JSON.parse(form.getAttribute('data-rows') || '[]');
    } catch (e) {
      kept = [];
    }
    drawAll(kept);
    if (whyAll) {
      whyAll.addEventListener('change', noteHint);
    }
    // Another warehouse: the figures of the lines are that warehouse's.
    // Only the last answer counts, and After waits for it: it is worked out from the figure on show. No answer: back to the warehouse the figures are for.
    var stockTurn = 0;
    var shownWarehouse = warehouse.value;
    // The line kept for Undo is asked about too, so it comes back with this warehouse's stock (Codex round 1, MEDIUM 2).
    var withUndo = function () { return undo ? rows.concat([undo.r]) : rows; };
    warehouse.addEventListener('change', function () {
      var skus = [];
      each(withUndo(), function (r) {
        if (r.sku === null) {
          r.forget();
        } else {
          if (skus.indexOf(r.sku) < 0) {
            skus.push(r.sku); // each product once (the route answers at most StockOps::MAX_LINES)
          }
          r.a.disabled = true;
        }
      });
      if (skus.length === 0) {
        shownWarehouse = warehouse.value;
        return;
      }
      refreshing = true;
      var mine = ++stockTurn;
      var asked = warehouse.value;
      fragment(base + 'warehouse=' + encodeURIComponent(asked) + '&skus=' + skus.join(','), marker)
        .then(function (node) {
          if (mine !== stockTurn) {
            return;
          }
          shownWarehouse = asked;
          refreshing = false;
          var hands = {};
          each(node.querySelectorAll('ul[data-aj-choices] > li[data-sku]'), function (o) {
            hands[o.getAttribute('data-sku')] = parseInt(o.getAttribute('data-hand'), 10) || 0;
          });
          bulk = true;
          each(withUndo(), function (r) {
            if (r.sku !== null && hands[String(r.sku)] !== undefined) {
              r.hand = hands[String(r.sku)];
              r.at = asked;
            } // left out: its figure stays the other warehouse's (show() hides it); chosen meanwhile: its own is this warehouse's already
            show(r);
          });
          bulk = false;
          count();
        })
        .catch(function () {
          if (mine !== stockTurn) {
            return;
          }
          warehouse.value = shownWarehouse;
          refreshing = false;
          each(rows, function (r) {
            if (r.sku === null) {
              r.forget(); // a search for the other warehouse (on its way, or its list on show) is dropped (Codex re-check 4)
            }
          });
          each(rows, function (r) { show(r); });
          say(form.getAttribute('data-failed') || '');
        });
    });
    // Ctrl+Enter in the lines is the empty line (AJ1), even with a product marked in a line's list, which would take it (Codex round 1, LOW 4): that
    // list is shut first (its search dropped; the words stay, to be finished or removed), before the dropdown sees the key.
    form.addEventListener('keydown', function (ev) {
      if (ev.isComposing || ev.key !== 'Enter' || !kbIs(ev, true, false, false) || !table.contains(ev.target)) {
        return; // a word being composed (an input method) keeps its keys (Codex re-check 2, LOW)
      }
      ev.preventDefault();
      toEmpty();
    }, true);
    // Enter in a box of the page never sends it: the two buttons do. Ctrl+Enter in the lines is left to the site's keys (the empty line; AJ1).
    form.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' && ev.target.tagName === 'INPUT' && !(kbIs(ev, true, false, false) && table.contains(ev.target))) {
        ev.preventDefault();
      }
    });
    form.addEventListener('submit', function (ev) {
      if (sending) {
        ev.preventDefault();
        return; // a save is on its way (AJ4)
      }
      var out = [];
      var bad = null;
      each(rows, function (r) {
        if (r.sku !== null) {
          out.push({ sku: r.sku, u: r.u.value.trim(), r: r.w.value, l: r.line });
        } else if (!blank(r) && bad === null) {
          bad = r;
        }
      });
      if (bad !== null) {
        ev.preventDefault();
        say(word('choose').replace('{n}', String(rows.indexOf(bad) + 1)));
        chooseFor = bad; // the words are this line's (AJ13)
        goTo(bad.p);
        return;
      }
      if (ev.submitter && ev.submitter.value === 'post' && note && note.value.trim() === '' && noteWanted()) {
        ev.preventDefault();
        say(form.getAttribute('data-note-needed') || '');
        note.focus();
        return;
      }
      lines.value = JSON.stringify(out);
      forgetUndo(); // a send ends the Undo (KG3)
      var by = ev.submitter;
      if (!by || by.getAttribute('name') !== 'action' || by.getAttribute('value') !== 'save' || !canSend()) {
        return; // "Make it final" is a plain post, always (KG15); so is Save after a save that got no answer of this page
      }
      ev.preventDefault();
      ajaxSave(by);
    }, true);
    if (!form.hasAttribute('data-dirty') && !document.querySelector('.error[role="alert"]:not([hidden])')) {
      rows[rows.length - 1].p.focus(); // ready to type
    }
    // Save without leaving the page (AJ4; KG24, GW7): the form sent by the one fetch, a POST to its own address (/new or the draft's /grid) with
    // its token, FormOnce key or version and every line in `lines`; meanwhile the boxes are held (kgHold) and nothing of the lines changes.
    var canSend = function () { return !plain && !sending && /^adj:/.test(editor) && !!window.FormData && !!window.fetch && !!window.DOMParser; };
    var freeze = kgHold(form);
    var ajaxSave = function (by) {
      var data = new window.FormData(form);
      data.set('action', 'save');
      sending = true;
      freeze(true);
      by.disabled = true;
      // The lines passed the page's own check: what the red line said before this send (a line without its product, a look-up that failed) is
      // over, as it was when a save drew the whole page again (Codex re-check 10: the words stayed after their line was removed and the save
      // went through). A search still on its way keeps its "Looking…".
      if (lookers === 0 || alarm.textContent !== (form.getAttribute('data-loading') || '')) {
        say('');
      }
      kgToast(word('saving'), false, true);
      var done = function () {
        sending = false;
        freeze(false);
        by.disabled = false;
      };
      fragment(form.getAttribute('action') || '', '[data-kg-editor]', data)
        .then(function (part) {
          done();
          var said = swapIn(part);
          if (said === null) {
            throw new Error('not this page');
          }
          kgToast(said.error !== '' ? said.error : (said.notice !== '' ? said.notice : word('saved')), said.error !== '');
        })
        .catch(function () {
          done();
          plain = true;
          kgToast(word('save-failed'), true);
        });
    };
    // A save's answer put in place (AJ4, AJ5). Only this grid's editor: a new adjustment's answer is itself again (a refusal) or its draft (the first
    // save); a draft's, the same draft. Changed meanwhile (data-kg-conflict, another tab): nothing changes on the page (what was typed stays to be
    // seen), the server's words are said, and the next Save is a plain post, which draws the record as it is now. Otherwise: around the form, a first
    // save takes everything as the server drew it (the draft's head with its More, its files), wired as at the start; a draft keeps its head (its
    // More's forms and their state) and takes the rest before the form (the crumbs, a refusal's words); every other form of the record on the page
    // takes the new version. In the form: its address, marker and hidden fields as drawn (a draft's version; a refusal's new FormOnce key), its
    // lines as the server has them (a refusal: as typed) and whether it holds something to save; the cursor back on the same line and box; a first
    // save's address in the address bar. Returns what to say: the refusal, else the notice (data-aj-notice: the layout's own is a toast outside the
    // part put in place); null when the answer is not this page.
    var swapIn = function (part) {
      var nf = part.querySelector('form[data-kg-editor]');
      var mark = nf ? nf.getAttribute('data-kg-editor') || '' : '';
      if (!nf || !nf.hasAttribute('data-aj-grid') || !/^adj:([1-9][0-9]{0,17}|new)$/.test(mark) || (editor !== 'adj:new' && mark !== editor)) {
        return null;
      }
      var theirs = nf.parentNode;
      // The page's own words for a browser without the script (<noscript>, AG1) are not a refusal: an answer is read with the script off
      // (DOMParser), so there they are a real paragraph, right before the form (the check of 10 Nov 2026: every good save said them in red).
      var noScript = function (el) { return el.nodeType === 1 && el.tagName === 'NOSCRIPT'; };
      var refused = Array.prototype.filter.call(theirs.querySelectorAll('p.error[role="alert"]'), function (p) {
        return !nf.contains(p) && !p.closest('noscript');
      })[0];
      var error = refused ? refused.textContent.trim() : '';
      if (nf.hasAttribute('data-kg-conflict')) {
        plain = true;
        return { error: error !== '' ? error : word('save-failed'), notice: '' };
      }
      var active = document.activeElement;
      var at = -1;
      var cell = null;
      each(rows, function (r, i) {
        if (at < 0 && active && r.tr.contains(active)) {
          at = i;
          cell = active.getAttribute('data-cell');
        }
      });
      var parent = form.parentNode;
      var whole = mark !== editor;
      var wire = function (copy) {
        if (copy.nodeType !== 1) {
          return;
        }
        var forms = Array.prototype.slice.call(copy.querySelectorAll('form[method="post"]'));
        if (copy.tagName === 'FORM' && copy.getAttribute('method') === 'post') {
          forms.push(copy);
        }
        each(forms, function (f) {
          sendOnce(f);
          if (f.hasAttribute('data-leaves')) {
            leaving(f);
          }
        });
      };
      var isHead = function (el) { return el.nodeType === 1 && el.classList.contains('doc-head'); };
      var mine = [];
      for (var el = parent.firstChild; el && el !== form; el = el.nextSibling) {
        mine.push(el);
      }
      each(mine, function (el) {
        if (whole || !isHead(el)) {
          parent.removeChild(el);
        }
      });
      var myHead = null;
      for (var h = parent.firstChild; h && h !== form; h = h.nextSibling) {
        if (isHead(h)) {
          myHead = h;
        }
      }
      var beforeHead = !!myHead;
      for (var el2 = theirs.firstChild; el2 && el2 !== nf; el2 = el2.nextSibling) {
        if (noScript(el2)) {
          continue; // not for this page: the script is on
        }
        if (myHead && isHead(el2)) {
          beforeHead = false; // in their order: the crumbs before the head kept, the rest (a refusal's words) between it and the form
          continue;
        }
        var copy = document.importNode(el2, true);
        parent.insertBefore(copy, beforeHead ? myHead : form);
        wire(copy);
      }
      if (whole) {
        var after = [];
        for (var el3 = form.nextSibling; el3; el3 = el3.nextSibling) {
          after.push(el3);
        }
        each(after, function (el) { parent.removeChild(el); });
        for (var el4 = nf.nextSibling; el4; el4 = el4.nextSibling) {
          if (noScript(el4)) {
            continue;
          }
          var copy2 = document.importNode(el4, true);
          parent.appendChild(copy2);
          wire(copy2);
        }
      }
      each(['action', 'data-kg-address', 'data-aj-notice'], function (a) {
        if (nf.getAttribute(a) !== null) {
          form.setAttribute(a, nf.getAttribute(a));
        } else {
          form.removeAttribute(a);
        }
      });
      form.setAttribute('data-kg-editor', mark);
      editor = mark;
      var hiddenOf = function (f) { return Array.prototype.filter.call(f.querySelectorAll('input[type="hidden"][name]'), function (i) { return i.parentNode === f; }); };
      var mineHidden = {};
      each(hiddenOf(form), function (i) { mineHidden[i.name] = i; });
      var theirsHidden = {};
      each(hiddenOf(nf), function (i) {
        theirsHidden[i.name] = true;
        if (i.name === 'lines') {
          return; // the lines go in at the next send
        }
        if (mineHidden[i.name]) {
          mineHidden[i.name].value = i.value;
        } else {
          form.insertBefore(document.importNode(i, true), lines);
        }
      });
      each(Object.keys(mineHidden), function (name) {
        if (!theirsHidden[name] && name !== 'lines') {
          form.removeChild(mineHidden[name]); // a draft has no FormOnce key
        }
      });
      var version = form.querySelector('input[name="version"]');
      var stem = (form.getAttribute('data-kg-address') || '') + '/';
      if (version && stem.charAt(0) === '/' && stem !== '/') {
        each(document.querySelectorAll('form'), function (f) {
          var fv = f !== form ? f.querySelector('input[name="version"]') : null;
          if (fv && (f.getAttribute('action') || '').indexOf(stem) === 0) {
            fv.value = version.value;
          }
        });
      }
      // The details as the server has them: what it saved. The reason for every line is the one it reads the lines by (a draft's first line's own
      // reason becomes it: Codex round 1, MEDIUM 1); the warehouse is the one sent, even when a look-up of its figures failed meanwhile and put the
      // box back (MEDIUM 3); a look-up still on its way is for the page before this answer. What the red line said about the page before it (a
      // look-up of another warehouse's figures that failed while the save was on its way, written after the send's own clearing) is over too: the
      // page is the server's again, and its words (a refusal, the notice) are the answer's (AJ13; Codex re-check 11, LOW).
      each(nf.querySelectorAll('section.aj-top [name]'), function (theirsField) {
        var mineField = form.querySelector('section.aj-top [name="' + theirsField.getAttribute('name') + '"]');
        if (mineField && (mineField.tagName === 'SELECT' || mineField.tagName === 'INPUT')) {
          mineField.value = theirsField.value;
        }
      });
      stockTurn++;
      refreshing = false;
      shownWarehouse = warehouse.value;
      say('');
      var drawn = [];
      try {
        drawn = JSON.parse(nf.getAttribute('data-rows') || '[]');
      } catch (e) {
        drawn = [];
      }
      forgetUndo();
      each(rows, function (r) {
        r.drop();
        if (r.tr.parentNode === body) {
          body.removeChild(r.tr);
        }
      });
      rows.splice(0, rows.length);
      drawAll(drawn);
      if (nf.hasAttribute('data-dirty')) {
        form.setAttribute('data-dirty', '1');
      } else {
        form.removeAttribute('data-dirty');
      }
      if (at >= 0 && rows.length > 0) {
        goTo(boxOf(rows[Math.min(at, rows.length - 1)], cell || 'u'));
      }
      var address = form.getAttribute('data-kg-address') || '';
      if (whole && address.charAt(0) === '/' && window.history && window.history.replaceState) {
        window.history.replaceState(null, '', address);
      }
      kgTitle(part); // the tab's name with it (a first save: "New adjustment" becomes the draft's)
      return { error: error, notice: error === '' ? nf.getAttribute('data-aj-notice') || '' : '' };
    };
    // What the site's keys do in these lines (kb, KEYS; AJ1): the cells keep their own Tab / Enter / arrows (AG5: they are not data-kg-cell, so
    // the table's next and updown pass them by); the keys that need the lines call in here.
    kb.grid = {
      table: table,
      keys: ['next', 'back', 'updown', 'new_line', 'delete_line', 'undo_line', 'fill_down', 'save', 'esc'],
      own: function (t) { return t.hasAttribute('data-cell') && rowOf(t) !== null; }, // Esc leaves one of these boxes (the list, when open, shuts first)
      marked: function () { return null; },
      takeMarked: function () {},
      step: function () {},
      vertical: function () { return false; },
      toEmpty: function () { toEmpty(); }, // Ctrl+Enter, Insert, Alt+N: the empty line's Product box
      removeAt: function (from) {
        var r = rowOf(from);
        return r ? removeRow(r, from.getAttribute('data-cell') || 'u') : false;
      },
      canUndo: function () { return undo !== null; },
      undo: putBack,
      // Ctrl+D (a spreadsheet's fill down): the box above into this one: Units, Why, or After (its Units then from this line's own stock). In
      // Product, the browser's own; on the first line nothing to copy.
      fillDown: function (from) {
        var r = rowOf(from);
        var name = from.getAttribute('data-cell');
        if (!r || (name !== 'u' && name !== 'w' && name !== 'a')) {
          return false;
        }
        var above = rows[rows.indexOf(r) - 1];
        if (sending || !above) {
          return true;
        }
        if (name === 'u') {
          r.u.value = above.u.value;
          show(r);
        } else if (name === 'w') {
          r.w.value = above.w.value;
          show(r);
          noteHint();
        } else {
          if (r.sku === null || above.sku === null || r.a.disabled) {
            return true;
          }
          r.a.value = above.a.value;
          fromAfter(r);
        }
        form.setAttribute('data-dirty', '1');
        goTo(from);
        return true;
      },
      save: function () { // Ctrl+S: the page's Save, never "Make it final" (KG15)
        var save = form.querySelector('button[name="action"][value="save"]');
        if (save && !save.disabled) {
          save.click();
        }
      },
    };
    // The empty line's Product box (Ctrl+Enter, Insert, Alt+N): a product box left first drops its search still on its way and shuts its list, so
    // neither a marked choice nor a late answer takes a product there (Codex round 1 LOW, re-check LOW); its words stay, to finish or remove.
    var toEmpty = function () {
      var at = document.activeElement;
      var from = at ? rowOf(at) : null;
      if (from && at === from.p) {
        from.forget();
      }
      hold();
      goTo(rows[rows.length - 1].p);
    };
    var rowOf = function (el) {
      var found = null;
      each(rows, function (r) {
        if (found === null && r.tr.contains(el)) {
          found = r;
        }
      });
      return found;
    };
  });

  // A family's "Add items" picker (the owner, 5 Nov 2026: "i need a drop down with search and multicheck option"; docs/decisions.md FP1-FP11).
  // The picker is ONE POST form of the family's /pick route, drawn hidden: shown here (without the script, or without fetch, the pasted list
  // under it is the way, open as drawn; here it is folded unless it holds a refused list). Typing (2 letters or more, 300 ms after the last
  // key; at once with Enter, which never sends the form: a scanner's Enter) asks the family's find route (the read-only fragment at
  // data-options) for the items the words name; its list replaces the one shown when it comes, and an answer asked for before newer words is
  // never drawn. A tick copies the item into the form's ticked list, and the form's ONE field `items` holds the ticked ids in that list's
  // order (one field however many are ticked: a field each could pass PHP's max_input_vars, FP11): the ticks stay while the words change,
  // and only `items` is sent (a tick in the list has no name). Untick there or in the list. "Tick all shown" ticks every item
  // shown that may be ticked; "Untick all" unticks every one. At most data-max (Families::bulkMax) are ticked: a tick past it, or a "Tick all
  // shown" that would pass it, is refused with the page's words (data-too-many). The count and the button say how many; the button is off at
  // none. The form holds something to keep (data-dirty: the page's guard asks before another form or a link leaves) while, and only while,
  // something is ticked. Every word comes from the page.
  each(document.querySelectorAll('form[data-fp]'), function (form) {
    var base = form.getAttribute('data-options') || '';
    var input = form.querySelector('input[data-fp-q]');
    var says = form.querySelector('[data-fp-says]');
    var out = form.querySelector('[data-fp-results]');
    var list = form.querySelector('ul[data-fp-ticked]');
    var empty = form.querySelector('[data-fp-empty]');
    var count = form.querySelector('[data-fp-count]');
    var warn = form.querySelector('[data-fp-warn]');
    var all = form.querySelector('button[data-fp-all]');
    var none = form.querySelector('button[data-fp-none]');
    var go = form.querySelector('button[data-fp-go]');
    var items = form.querySelector('input[type="hidden"][data-fp-items]');
    if (base.indexOf('/ui/items/families/') !== 0 || base.indexOf('/find?') < 0 || !input || !says || !out || !list || !empty || !count || !warn || !all
      || !none || !go || !items || !window.fetch || !window.DOMParser) {
      return;
    }
    var max = parseInt(form.getAttribute('data-max') || '', 10) || 1;
    var word = function (name) { return form.getAttribute('data-' + name) || ''; };
    var fill = function (text, v) { return text.replace('%s', String(v)); };
    var ticked = {}; // an item's id => its <li> in the ticked list
    var has = function (id) { return Object.prototype.hasOwnProperty.call(ticked, id); };
    var n = 0;
    var timer = 0;
    var turn = 0;
    var alarm = function (text) {
      warn.textContent = text;
      warn.hidden = text === '';
    };
    var boxes = function () { return out.querySelectorAll('input[type="checkbox"][data-fp-box]'); };
    var clear = function () {
      while (out.firstChild) {
        out.removeChild(out.firstChild);
      }
      out.removeAttribute('aria-busy');
    };
    // Everything follows the ticked list: what the form sends, the count, the button, the empty line, the ticks in the list shown, Tick
    // all shown, and whether the form holds something to keep.
    var redraw = function () {
      var ids = [];
      each(list.querySelectorAll('li[data-sku]'), function (li) { ids.push(li.getAttribute('data-sku')); });
      items.value = ids.join(',');
      count.textContent = fill(word('ticked-text'), n);
      go.textContent = fill(word('go-text'), n);
      go.disabled = n === 0;
      empty.hidden = n > 0;
      if (n > 0) {
        form.setAttribute('data-dirty', '1');
      } else {
        form.removeAttribute('data-dirty');
      }
      var free = 0;
      each(boxes(), function (b) {
        b.checked = has(b.value);
        free += !b.disabled && !b.checked ? 1 : 0;
      });
      all.disabled = free === 0;
    };
    var add = function (id, code, name) {
      if (has(id) || !/^[1-9][0-9]{0,17}$/.test(id)) {
        return;
      }
      var li = document.createElement('li');
      li.setAttribute('data-sku', id);
      var part = function (cls, text) {
        var s = document.createElement('span');
        s.className = cls;
        s.textContent = text;
        return s;
      };
      var x = document.createElement('button');
      x.type = 'button';
      x.className = 'btn sm ghost';
      x.setAttribute('data-fp-untick', '');
      x.setAttribute('aria-label', fill(word('untick-label'), code));
      x.textContent = word('untick-text');
      li.appendChild(part('fp-t-name', name));
      li.appendChild(document.createTextNode(' '));
      li.appendChild(part('fp-t-code', code));
      li.appendChild(document.createTextNode(' '));
      li.appendChild(x);
      list.appendChild(li);
      ticked[id] = li;
      n++;
    };
    var drop = function (id) {
      if (!has(id)) {
        return;
      }
      var li = ticked[id];
      if (li.parentNode) {
        li.parentNode.removeChild(li);
      }
      delete ticked[id];
      n--;
    };
    // The ticked items the page drew (a refused picker brings them back).
    each(list.querySelectorAll('li[data-sku]'), function (li) {
      var id = li.getAttribute('data-sku') || '';
      if (has(id)) {
        li.parentNode.removeChild(li);
        return;
      }
      ticked[id] = li;
      n++;
    });
    var load = function (q) {
      var mine = ++turn;
      out.setAttribute('aria-busy', 'true');
      says.textContent = word('loading');
      fragment(base + 'q=' + encodeURIComponent(q), '[data-fp-fragment]')
        .then(function (node) {
          if (mine !== turn) {
            return;
          }
          var found = node.querySelector('ul[data-fp-choices]');
          var line = node.querySelector('[data-fp-says]');
          clear();
          if (found) {
            out.appendChild(found);
          }
          says.textContent = line ? line.textContent.trim() : '';
          redraw();
        })
        .catch(function () {
          if (mine !== turn) {
            return;
          }
          clear();
          says.textContent = word('failed');
          redraw();
        });
    };
    input.addEventListener('input', function () {
      window.clearTimeout(timer);
      turn++; // the words changed: no answer asked for before them is drawn
      var v = input.value.trim();
      if (v.length < 2) {
        clear();
        says.textContent = v === '' ? '' : word('short');
      } else {
        timer = window.setTimeout(function () { load(v); }, 300);
      }
      redraw(); // words typed are no tick: the form holds something to keep only while something is ticked
    });
    input.addEventListener('change', redraw); // nor when the box is left (the page's marker counts a change as an edit)
    input.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') {
        return;
      }
      ev.preventDefault(); // Enter in the search never sends the form: it looks the words up now
      window.clearTimeout(timer);
      var v = input.value.trim();
      if (v.length >= 2) {
        load(v);
      }
    });
    out.addEventListener('change', function (ev) {
      var b = ev.target;
      if (!b || !b.hasAttribute || !b.hasAttribute('data-fp-box') || b.disabled) {
        return;
      }
      alarm('');
      if (b.checked && !has(b.value)) {
        if (n >= max) {
          alarm(word('too-many'));
        } else {
          add(b.value, b.getAttribute('data-cw') || '', b.getAttribute('data-name') || '');
        }
      } else if (!b.checked) {
        drop(b.value);
      }
      redraw();
    });
    all.addEventListener('click', function () {
      var free = [];
      each(boxes(), function (b) {
        if (!b.disabled && !has(b.value)) {
          free.push(b);
        }
      });
      alarm('');
      if (n + free.length > max) {
        alarm(word('too-many'));
        return;
      }
      each(free, function (b) { add(b.value, b.getAttribute('data-cw') || '', b.getAttribute('data-name') || ''); });
      redraw();
    });
    none.addEventListener('click', function () {
      each(Object.keys(ticked), drop);
      alarm('');
      redraw();
    });
    list.addEventListener('click', function (ev) {
      var b = ev.target && ev.target.closest ? ev.target.closest('button[data-fp-untick]') : null;
      var li = b ? b.closest('li[data-sku]') : null;
      if (!li) {
        return;
      }
      // The focus goes to the next untick in the list (else the one before, else the search), never lost with the row.
      var near = li.nextElementSibling || li.previousElementSibling;
      var next = near ? near.querySelector('button[data-fp-untick]') : null;
      drop(li.getAttribute('data-sku') || '');
      alarm('');
      redraw();
      (next || input).focus();
    });
    form.addEventListener('submit', function (ev) {
      if (n === 0 || n > max) {
        ev.preventDefault();
        alarm(n === 0 ? '' : word('too-many'));
      }
    });
    form.hidden = false;
    var paste = form.parentNode ? form.parentNode.querySelector('details.fp-paste[data-fold]') : null;
    if (paste) {
      paste.open = false; // the second way, folded (without the script it is the way, open)
    }
    // Opening "Add items" puts the cursor in the search box.
    var fold = form.closest('details');
    var head = fold ? fold.querySelector('summary') : null;
    if (head) {
      head.addEventListener('click', function () {
        window.setTimeout(function () {
          if (fold.open) {
            input.focus();
          }
        }, 0);
      });
    }
    redraw();
  });

  // A short page (a new purchase order with a line or two) left the bottom bar half way up the screen (seen 2 Nov 2026): the free space
  // under the page goes above the bar, so the bar stands at the foot of the screen as on a long page. A page that scrolls, or one with
  // something drawn under its bar (a stock operation's files), is not touched.
  var footBars = document.querySelectorAll('.work .doc-bar');
  var footBar = footBars.length > 0 ? footBars[footBars.length - 1] : null;
  var work = footBar ? footBar.closest('.work') : null;
  if (footBar && work) {
    var lift = function () {
      footBar.style.marginTop = '';
      footBar.style.marginBottom = '';
      if (footBar.offsetParent === null) {
        return; // not drawn
      }
      // Measured on the screen, set in the page, drawn at --zoom (app.css), as the lists' place() does.
      var zoom = parseFloat(window.getComputedStyle(document.documentElement).getPropertyValue('--zoom')) || 1;
      var pad = parseFloat(window.getComputedStyle(work).paddingBottom) || 0;
      var end = work.getBoundingClientRect().bottom;
      var free = window.innerHeight - end;
      if (free > 1 && Math.abs(end - pad * zoom - footBar.getBoundingClientRect().bottom) < 2) {
        // The work area's own bottom padding moves above the bar too: flush with the foot of the screen, and still nothing to scroll.
        footBar.style.marginTop = (parseFloat(window.getComputedStyle(footBar).marginTop) || 0) + free / zoom + pad + 'px';
        footBar.style.marginBottom = -pad + 'px';
      }
    };
    lift();
    window.addEventListener('resize', lift);
    if (window.ResizeObserver) {
      new window.ResizeObserver(lift).observe(footBar.closest('.page') || work); // a fold opened, a line added
    }
  }
  // chat: the staff chat (CW-1271; PLAN 4.1-4.14; docs/decisions.md CH1-CH65; the owner, 16 Dec 2026: "i want you to add an internal chat for
  // cw. so users can chat in between. a flaoting widget"). Started on the element that carries data-chat (the layout draws it only for a
  // signed-in chat person while chat.mode is on). Everything it needs is printed there: the chat's addresses (each checked against its own
  // route here: nothing else is ever asked), the session's token (the form's csrf field), the paces and the rhythm, the privacy time (the
  // session's idle limit), the reader's staff id, the CW number prefixes the reader may open, the longest text and file, and every word.
  //  - ONE scheduler (4.5, 4.6): the chat keeps its own due time (its pace: a chat open in a shown tab, the panel shut, the tab hidden or no
  //    key or mouse for data-chat-idle-ms); while a live draft page's poll runs, that poll carries the chat when it is due (chatHook: the live
  //    block asks due(), sends the fields, hands its answer's `chat` to took()), so a draft page sends one request a tick; when live stops,
  //    pauses, hides, leaves, or twice answers without the chat it asked for, the chat's own timer (one setTimeout) runs again. Never two
  //    chat polls out. A poll is given up at data-chat-max-ms; no answer, an error or a slow answer doubles the wait up to the same.
  //  - Every request the page sends by itself is passive (the poll, the read marker, the people, the history, the download tickets); the
  //    poll says active=1 only after a real chat gesture (typing in the box, send, edit, delete, attach), at most once in data-chat-active-ms.
  //  - ONE wipe() (the final review's H2-H4, H7): the panel, the list, the names, every draft and file, the photos, the counts and the tab
  //    title's number are emptied, every request on its way is given up, the generation moves on (late answers dropped), the timers stop, the
  //    sound marker goes, and only the signed-out sentence stays. On: a 401, a 403, a redirect, an answer for another account, a 400 or 404 of
  //    the poll or one that is not the chat's own refusal (the way back has no chat), a sign-out here or in another tab, a live poll's or a
  //    draft save's signing out or refusal (chatHook.wipe), and no good poll for the session's idle limit (a PC left disconnected).
  //  - Put away (pagehide) or shown again: the whole panel is concealed and only a poll asked AFTER that, for the same account, shows it again.
  //  - One composer state PER conversation (H1): its text, its file, its mentions and its retry key; another room never carries a file; a draft
  //    is emptied by its answer only if it is still the one sent.
  //  - Messages are merged by their random id (pub) and replaced only by a higher revision; an answer for a conversation no longer open is
  //    dropped (M8); the open chat is polled only after its opening snapshot answered, and "Show earlier" goes by the history's own cursor
  //    (M9); the read marker moves only through messages drawn and is sent again after a failure (M10); messages past the 12 months the
  //    poll names are dropped (M13). Text goes in as text nodes; CW numbers of the reader's prefixes become buttons that POST the number to
  //    /ui/chat/go (never in a URL, H4 of the plan review). A file's token is never an address: a single-use ticket is asked by a POST (H5).
  //  - The sound (4.8): Web Audio, two soft notes, after the person's first key or tap; for a NEW private message or mention outside the
  //    conversation open in a shown, focused tab; only a tab that can play takes the shared counter, which never moves back (M22); one tab
  //    plays (Web Locks, else a localStorage lease); localStorage keeps one number per staff id, removed at sign-out. A storage that refuses
  //    never stops the chat or a live poll (M19).
  var chatHook = null;
  var CHAT_URL = { poll: '/ui/chat/poll', people: '/ui/chat/people', history: '/ui/chat/history', send: '/ui/chat/send', edit: '/ui/chat/edit',
    del: '/ui/chat/delete', read: '/ui/chat/read', ticket: '/ui/chat/ticket', file: '/ui/chat/file', go: '/ui/chat/go' };
  var CHAT_FILE = /^\/ui\/chat\/file\?t=[0-9a-f]{32}$/;
  var chatStart = function (root) {
    var attr = function (n) { return root.getAttribute('data-chat-' + n) || ''; };
    var num = function (n) {
      var v = parseInt(attr(n), 10);
      return isFinite(v) && v > 0 ? v : 0;
    };
    var me = num('me');
    var known = true;
    each(['poll', 'people', 'history', 'send', 'edit', 'read', 'ticket', 'file', 'go'], function (k) { known = known && attr(k) === CHAT_URL[k]; });
    known = known && attr('delete') === CHAT_URL.del;
    var pace = { shut: num('shut-ms'), open: num('open-ms'), hidden: num('hidden-ms') };
    var idleMs = num('idle-ms');
    var activeMs = num('active-ms');
    var maxMs = num('max-ms');
    var slowMs = num('slow-ms');
    var jitterMs = num('jitter-ms');
    var maxChars = num('max-chars');
    var maxBytes = num('max-bytes');
    var privacyMs = num('privacy-ms');
    var today = attr('today');
    var bubble = root.querySelector('[data-chat-bubble]');
    var count = root.querySelector('[data-chat-count]');
    var panel = root.querySelector('[data-chat-panel]');
    var backBtn = root.querySelector('[data-chat-back]');
    var titleEl = root.querySelector('[data-chat-title]');
    var soundBtn = root.querySelector('[data-chat-sound]');
    var closeBtn = root.querySelector('[data-chat-close]');
    var sub = root.querySelector('[data-chat-sub]');
    var body = root.querySelector('[data-chat-body]');
    var note = root.querySelector('[data-chat-note]');
    var form = root.querySelector('[data-chat-form]');
    var box = root.querySelector('[data-chat-text]');
    var fileIn = root.querySelector('[data-chat-file]');
    var picked = root.querySelector('[data-chat-picked]');
    var mentionList = root.querySelector('[data-chat-mentions]');
    if (!me || !known || !pace.shut || !pace.open || !pace.hidden || !idleMs || !activeMs || !maxMs || !slowMs || !maxChars || !maxBytes || !privacyMs || !bubble
      || !count || !panel || !body || !form || !box || !fileIn || !window.fetch || !window.URLSearchParams || !window.FormData || !window.JSON || !window.Promise) {
      return;
    }
    var w = function (code) { return attr('w-' + code.replace(/_/g, '-')); };
    var err = function (code) {
      var t = typeof code === 'string' && /^chat_[a-z_]{1,40}$/.test(code) ? attr('e-' + code.replace(/_/g, '-')) : '';
      return t || attr('e-chat-failed');
    };
    var fill = function (text, args) {
      var i = 0;
      return text.replace(/%s/g, function () { return String(args[i++] === undefined ? '' : args[i - 1]); });
    };
    var prefixes = attr('prefixes').split(' ').filter(function (p) { return /^[A-Z]{2,4}$/.test(p); });
    var numberRe = prefixes.length > 0 ? new RegExp('\\b((?:' + prefixes.join('|') + ')-[0-9]{6,10})\\b', 'g') : null;
    // The browser's storage, guarded: a storage that refuses (full, private mode) never stops the chat or the live poll (M19).
    var store = null;
    try {
      store = window.localStorage;
    } catch (e) {
      store = null;
    }
    var sget = function (k) {
      try {
        return store ? store.getItem(k) : null;
      } catch (e) {
        return null;
      }
    };
    var sset = function (k, v) {
      try {
        if (store) {
          store.setItem(k, v);
        }
      } catch (e) {
        // nothing kept: the chat goes on
      }
    };
    var sdel = function (k) {
      try {
        if (store) {
          store.removeItem(k);
        }
      } catch (e) {
        // nothing to remove
      }
    };
    var heardKey = 'cw-chat-heard-' + me;
    var soundKey = 'cw-chat-sound-' + me;
    var coarse = window.matchMedia ? window.matchMedia('(pointer: coarse)').matches : false;

    // ---- state
    var gen = 1; // moves on at every wipe and every veil: an answer of an older generation is dropped
    var stopped = false;
    var veiled = false; // the panel concealed until a poll asked after the veil answers for this account
    var wasOpen = false;
    var people = {}; // staff id -> { name, on }
    var peopleAsked = 0;
    var list = []; // the poll's conversations
    var notifyBy = null; // c -> the notify counter of the last answer (null: no answer yet)
    var lastTotal = -1; // the sum of the notify counters of the last answer
    var open = null; // { c, kind, with, msgs: {pub: msg}, after, more, oldest, read, shown, loading }
    var view = 'list';
    var dueAt = 0;
    var timer = 0;
    var own = false; // the chat's own poll is on its way
    var ownTag = 0; // which own poll that is (a veil or a wipe gives the next one its own)
    var asked = false; // a live poll carrying the chat is on its way
    var carried = false; // the live poll carries the chat now
    var misses = 0;
    var backoff = 0;
    var lastInput = Date.now();
    var lastGood = Date.now(); // the last good poll answer (the privacy time counts from it)
    var gestureAt = 0; // the last real chat gesture
    var activeSent = 0;
    var unread = 0;
    var cut = 0; // where the owner's 12 months begin (unix seconds), from the poll
    var baseTitle = document.title.replace(/^\([0-9]+\+?\) /, '');
    var drafts = {}; // c -> { text, file, picks: {label: id}, key, sending }
    var flights = []; // every request on its way: { ctl, timer }
    var photos = {}; // token + ('t' | 'f') -> img (a ticket asked once; the same picture when the chat is drawn again)
    var wanted = []; // photos still to ask a ticket for: [token, thumb, img]
    var toolsTimer = 0;
    var audio = null;
    var goLink = null;
    var tabId = '';
    var lastPing = 0;
    var privacyTimer = 0; // the privacy time's own timer: set again only by a good poll answer (the re-read's #1)
    var historyTimer = 0; // an opening history asked again after a failure (#11)
    var ticketTimer = 0; // photos asked again after a refused ticket or a picture that did not load (#8)
    var ticketsOut = 0; // ticket asks on their way (at most two at once)
    var later = []; // photos to ask again when ticketTimer fires: [token, thumb, img, tries]
    var soundTimer = 0; // a sound's lock asked again (#17)
    var memHeard = -1; // the shared sound counter, kept here too: a storage that refuses still counts (#17)
    var polled = 0; // poll answers taken: a read marker's answer older than the last one changes no count (#19)

    var hidden = function () { return document.visibilityState === 'hidden'; };
    var focused = function () { return !hidden() && (!document.hasFocus || document.hasFocus()); };
    var isOpen = function () { return !panel.hidden; };
    var clear = function (el) {
      while (el.firstChild) {
        el.removeChild(el.firstChild);
      }
    };
    var make = function (tag, cls, text) {
      var el = document.createElement(tag);
      if (cls) {
        el.className = cls;
      }
      if (text !== undefined && text !== null) {
        el.textContent = String(text);
      }
      return el;
    };
    var button = function (cls, text, fn) {
      var b = make('button', cls, text);
      b.type = 'button';
      b.addEventListener('click', fn);
      return b;
    };
    // The look (the owner, 16 Dec 2026: "edit , dleete make it small icon"): small icons, drawn by the page itself (inline SVG in the widget's
    // own markup, copied here: no file, no other address); an icon button keeps its words as its label and title, so a screen reader and a
    // pointer's hover say what it does.
    var icon = function (name) {
      var src = root.querySelector('[data-chat-icons] [data-chat-icon="' + name + '"]');
      var copy = src ? src.cloneNode(true) : make('span');
      copy.removeAttribute('data-chat-icon');
      return copy;
    };
    var iconButton = function (cls, words, name, fn) {
      var b = button('chat-tool' + (cls ? ' ' + cls : ''), null, fn);
      b.setAttribute('aria-label', words);
      b.setAttribute('title', words);
      b.appendChild(icon(name));
      return b;
    };
    // A person's round mark: their initials (two words: the first letters of both), its colour fixed by their staff id.
    var initials = function (name) {
      var p = String(name || '').trim().split(/\s+/).filter(function (x) { return x !== ''; });
      var first = function (x) { return Array.from(x)[0] || ''; }; // a whole character (one beyond U+FFFF too: the look's review)
      return (p.length > 1 ? first(p[0]) + first(p[1]) : first(p[0] || '?')).toUpperCase();
    };
    var tell = function (text, info) {
      if (!note) {
        return;
      }
      note.textContent = text || '';
      note.hidden = !text;
      note.classList.toggle('info', !!info);
    };
    var hex = function () {
      var a = new Uint8Array(16);
      (window.crypto || window.msCrypto).getRandomValues(a);
      return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    };
    var csrf = function () {
      var f = form.querySelector('input[name="csrf"]');
      return f ? f.value : '';
    };
    var nameOf = function (m) {
      if (m.mine === 1 || m.by === me) {
        return w('you');
      }
      if (typeof m.who === 'string' && m.who !== '') {
        return m.who; // every message carries its author's label (L25)
      }
      return people[m.by] ? people[m.by].name : '';
    };
    var draftOf = function (c) {
      if (!drafts[c]) {
        drafts[c] = { text: '', file: null, picks: {}, key: null, sending: false };
      }
      return drafts[c];
    };

    // ---- the network: ONE fetch, only to the chat's own routes; a redirect is never followed (the session ended)
    var forget = function (f) {
      if (f.timer) {
        window.clearTimeout(f.timer);
      }
      flights = flights.filter(function (x) { return x !== f; });
    };
    var abortAll = function () {
      each(flights.slice(), function (f) {
        forget(f);
        if (f.ctl) {
          try {
            f.ctl.abort();
          } catch (e) {
            // already done
          }
        }
        f.kill(new Error('stale')); // its answer, whenever it comes, changes nothing
      });
      flights = [];
    };
    // ONE rule for every answer of the chat (the agreed rule of the final review, H2-H4; the re-read's #18): a redirect, a 401 or a 403 is the
    // session gone; a 400 or 404 that is not the chat's own refusal is no chat there (the way back); the poll's own 400 or 404 (its own, or the
    // part a live poll carried with its status) and the chat's refusals chat_bad and chat_not_person anywhere: the chat cannot go on. Each wipes.
    // Any other refusal (a number not found, a message no longer there, the minute's limit) is said in words.
    var terminal = function (status, j, poll) {
      var own = !!(j && typeof j.error === 'string');
      if (status === 401 || status === 403 || ((status === 400 || status === 404) && (poll || !own))) {
        return true;
      }
      return own && (j.error === 'chat_bad' || j.error === 'chat_not_person');
    };
    // opts: deadline (ms: the request is given up then, its answer's body too: the re-read's #1), poll (the poll's own answer: a 400 or 404 wipes)
    var call = function (url, data, method, opts) {
      if (stopped || !(url === CHAT_URL.poll || url === CHAT_URL.people || url === CHAT_URL.history || url === CHAT_URL.send || url === CHAT_URL.edit
        || url === CHAT_URL.del || url === CHAT_URL.read || url === CHAT_URL.ticket || url === CHAT_URL.go)) {
        return Promise.reject(new Error('chat'));
      }
      var g = gen;
      var o = opts || {};
      if (data) {
        data.append('csrf', csrf());
      }
      var f = { ctl: window.AbortController ? new window.AbortController() : null, timer: 0, kill: null };
      // the request's end, whatever the network does: its deadline (or a wipe) settles it, its body's read too (an answer whose body never
      // ends is given up at the same deadline: the re-read's #1)
      var dead = new Promise(function (resolve, reject) { f.kill = reject; });
      dead.catch(function () {
        return null; // nobody waits on it any more
      });
      var race = function (p) { return Promise.race([p, dead]); };
      flights.push(f);
      if (o.deadline) {
        f.timer = window.setTimeout(function () {
          f.timer = 0;
          if (f.ctl) {
            try {
              f.ctl.abort();
            } catch (e) {
              // already done
            }
          }
          f.kill(new Error('deadline'));
        }, o.deadline);
      }
      return race(window.fetch(url, { credentials: 'same-origin', signal: f.ctl ? f.ctl.signal : undefined, method: method || 'POST', headers: { Accept: 'application/json' },
        body: data || undefined, redirect: 'manual', cache: 'no-store' }))
        .then(function (r) {
          if (g !== gen || stopped) {
            throw new Error('stale');
          }
          if (r.type === 'opaqueredirect' || r.redirected || Math.floor(r.status / 100) === 3 || r.status === 401 || r.status === 403) {
            wipe();
            throw new Error('out');
          }
          return race(r.json()).then(function (j) { return { status: r.status, j: j }; }, function (e) {
            if (String(e && e.message) === 'deadline' || String(e && e.message) === 'stale') {
              throw e;
            }
            return { status: r.status, j: null }; // not JSON (the way back's page)
          });
        })
        .then(function (x) {
          forget(f);
          if (g !== gen || stopped) {
            throw new Error('stale');
          }
          if (terminal(x.status, x.j, !!o.poll)) {
            wipe();
            throw new Error('out');
          }
          if (x.j && typeof x.j.me === 'number' && x.j.me !== me) {
            wipe();
            throw new Error('out');
          }
          if (x.j && x.j.mode === 'off') {
            off();
            throw new Error('off');
          }
          return x;
        }, function (e) {
          forget(f);
          throw e;
        });
    };

    // ---- the sound (4.8, M22)
    var soundOn = function () { return sget(soundKey) !== 'off'; };
    var drawSound = function () {
      if (soundBtn) {
        var words = soundOn() ? w('sound_on') : w('sound_off');
        soundBtn.setAttribute('aria-label', words); // the icon (speaker, or speaker struck through) says it in words too
        soundBtn.setAttribute('title', words);
        soundBtn.setAttribute('aria-pressed', soundOn() ? 'true' : 'false');
        soundBtn.classList.toggle('off', !soundOn());
      }
    };
    // run() under the one sound lock of this person's tabs; missed() when another tab holds it at that moment
    var underLock = function (run, missed) {
      var nav = window.navigator || {};
      if (nav.locks && nav.locks.request) {
        try {
          nav.locks.request('cw-chat-sound-' + me, { ifAvailable: true }, function (lock) {
            if (stopped) {
              return;
            }
            if (lock) {
              run();
            } else if (missed) {
              missed();
            }
          });
        } catch (e) {
          run();
        }
        return;
      }
      var parts = (sget('cw-chat-lease-' + me) || '').split(' ');
      if (parts.length === 2 && parts[0] !== tabId && parseInt(parts[1], 10) > Date.now()) {
        if (missed) {
          missed(); // another tab holds the lease now
        }
        return;
      }
      sset('cw-chat-lease-' + me, tabId + ' ' + (Date.now() + 3000));
      run();
    };
    // The shared counter: the browser's (other tabs move it) or, when the storage refuses, this tab's own (#17)
    var readHeard = function () {
      var v = parseInt(sget(heardKey) || '', 10);
      if (!isFinite(v)) {
        return memHeard >= 0 ? memHeard : NaN;
      }
      return Math.max(v, memHeard);
    };
    var writeHeard = function (v) {
      memHeard = Math.max(memHeard, v);
      sset(heardKey, String(v));
    };
    var wake = function (ev) {
      if (ev.isTrusted === false || audio) {
        return;
      }
      var Ctx = window.AudioContext || window.webkitAudioContext;
      if (!Ctx) {
        return;
      }
      try {
        audio = new Ctx();
      } catch (e) {
        audio = null;
        return;
      }
      // this tab can play from now on: what came before is heard (a backlog never sounds), only what comes next does
      var seen = lastTotal;
      if (seen >= 0) {
        underLock(function () {
          var was = readHeard();
          if (!isFinite(was) || seen > was) {
            writeHeard(seen);
          }
        });
      }
    };
    var beep = function () {
      if (!audio || !soundOn()) {
        return;
      }
      try {
        var t = audio.currentTime;
        each([[660, 0], [880, 0.14]], function (n) {
          var o = audio.createOscillator();
          var g = audio.createGain();
          o.type = 'sine';
          o.frequency.value = n[0];
          g.gain.setValueAtTime(0, t + n[1]);
          g.gain.linearRampToValueAtTime(0.08, t + n[1] + 0.03);
          g.gain.linearRampToValueAtTime(0, t + n[1] + 0.12);
          o.connect(g);
          g.connect(audio.destination);
          o.start(t + n[1]);
          o.stop(t + n[1] + 0.13);
        });
      } catch (e) {
        // no sound: the number still shows
      }
    };
    // The shared counter only ever moves up; the first answer in this browser sets it without a sound; only a tab that can play takes a
    // growth (so a background tab with no sound never swallows one: M22), and only such a tab asks for the lock at all (the re-read's #17); a
    // lock held by another tab at that moment is asked again shortly (that tab may have been busy with something else).
    var heard = function (total, grew, tries) {
      if (!audio) {
        if (!isFinite(readHeard())) {
          writeHeard(total); // the first count, no sound (a backlog never sounds); no lock taken from a tab that can play
        }
        return;
      }
      underLock(function () {
        var was = readHeard();
        if (!isFinite(was)) {
          writeHeard(total);
          return;
        }
        if (total > was) {
          writeHeard(total);
          if (grew) {
            beep();
          }
        }
      }, function () {
        if ((tries || 0) < 3) {
          if (soundTimer) {
            window.clearTimeout(soundTimer);
          }
          soundTimer = window.setTimeout(function () {
            soundTimer = 0;
            heard(total, grew, (tries || 0) + 1);
          }, 400);
        }
      });
    };
    tabId = hex().slice(0, 16);

    // ---- the number and the tab's title (4.9)
    var drawCount = function () {
      count.textContent = unread > 99 ? '99+' : String(unread);
      count.hidden = unread < 1;
      bubble.setAttribute('aria-label', unread < 1 ? w('bubble') : (unread === 1 ? w('bubble_one') : fill(w('bubble_many'), [unread > 99 ? '99+' : unread])));
      var want = (unread > 0 ? '(' + (unread > 99 ? '99+' : unread) + ') ' : '') + baseTitle;
      if (document.title !== want) {
        document.title = want;
      }
    };
    var retitle = function () {
      baseTitle = document.title.replace(/^\([0-9]+\+?\) /, '');
      drawCount();
    };

    // ---- ONE wipe (4.14; the final review's H2-H4, H7)
    var stopTimers = function () {
      if (timer) {
        window.clearTimeout(timer);
        timer = 0;
      }
      if (toolsTimer) {
        window.clearTimeout(toolsTimer);
        toolsTimer = 0;
      }
      each([privacyTimer, historyTimer, ticketTimer, soundTimer], function (t) {
        if (t) {
          window.clearTimeout(t);
        }
      });
      privacyTimer = 0;
      historyTimer = 0;
      ticketTimer = 0;
      soundTimer = 0;
    };
    // Every photo of the page lets go of its picture (a wipe; a conversation left: the re-read's #9); an ask on its way changes nothing then.
    var clearPhotos = function () {
      for (var k in photos) {
        if (Object.prototype.hasOwnProperty.call(photos, k)) {
          photos[k].removeAttribute('src');
        }
      }
      photos = {};
      wanted = [];
      later = [];
    };
    // One file's pictures let go (its message deleted or past the 12 months).
    var dropPhotos = function (f) {
      if (f && typeof f.k === 'string') {
        each(['t', 'f'], function (v) {
          if (photos[f.k + v]) {
            photos[f.k + v].removeAttribute('src');
            delete photos[f.k + v];
          }
        });
      }
    };
    var clearComposer = function () {
      box.value = '';
      fileIn.value = '';
      if (picked) {
        clear(picked);
        picked.hidden = true;
      }
      if (mentionList) {
        clear(mentionList);
        mentionList.hidden = true;
      }
    };
    var wipe = function () {
      stopped = true;
      gen += 1;
      abortAll();
      stopTimers();
      carried = false;
      asked = false;
      own = false;
      ownTag += 1;
      clear(body);
      clearComposer();
      clearPhotos();
      drafts = {};
      people = {};
      list = [];
      open = null;
      notifyBy = null;
      unread = 0;
      drawCount();
      sdel(heardKey);
      memHeard = -1;
      ticketsOut = 0;
      form.hidden = true;
      // every text it hid is emptied too (the re-read's #3): the private chat's sentence with the partner's name, the number's link
      if (sub) {
        sub.textContent = '';
        sub.hidden = true;
      }
      if (goLink) {
        if (goLink.parentNode) {
          goLink.parentNode.removeChild(goLink);
        }
        goLink = null;
      }
      box.removeAttribute('aria-activedescendant');
      box.placeholder = w('placeholder');
      if (backBtn) {
        backBtn.hidden = true;
      }
      if (titleEl) {
        titleEl.textContent = w('title');
      }
      if (veiled) {
        veiled = false;
        panel.hidden = !wasOpen;
      }
      tell(w('signed_out'), true);
    };
    var off = function () {
      wipe();
      root.hidden = true;
      document.body.classList.remove('chat-on');
    };
    // No good poll for the session's idle limit (a PC whose network went): nothing private stays on the screen (H7). Its own timer too, set
    // again only by a good poll answer, so even with every other timer and request stuck the page wipes in time (the re-read's #1).
    var armPrivacy = function () {
      if (privacyTimer) {
        window.clearTimeout(privacyTimer);
      }
      // never above 2^31 - 1 ms: a browser fires a longer timer AT ONCE (the live fault of 16 Dec 2026: a 30-day idle limit wiped at start)
      privacyTimer = window.setTimeout(function () {
        privacyTimer = 0;
        if (!stopped) {
          wipe();
        }
      }, Math.min(privacyMs, 2147483647));
    };
    var privacyGone = function () {
      if (!stopped && Date.now() - lastGood > privacyMs) {
        wipe();
        return true;
      }
      return stopped;
    };
    // Put away or shown again: the whole panel concealed; only a poll asked after this, for this account, shows it again (H2).
    var veil = function () {
      if (stopped) {
        return;
      }
      if (!veiled) {
        wasOpen = isOpen();
        veiled = true;
      }
      panel.hidden = true;
      bubble.setAttribute('aria-expanded', 'false');
      gen += 1; // every answer asked before is dropped
      own = false;
      ownTag += 1;
    };
    var unveil = function () {
      veiled = false;
      panel.hidden = !wasOpen;
      bubble.setAttribute('aria-expanded', wasOpen ? 'true' : 'false');
      if (open && open.loading) {
        history(null); // its opening snapshot was asked before the veil: again
      }
    };

    // ---- the scheduler (4.5, 4.6)
    var paceNow = function () {
      if (hidden() || Date.now() - lastInput >= idleMs) {
        return pace.hidden;
      }
      return isOpen() && view === 'conv' && open ? pace.open : pace.shut;
    };
    var plan = function (wait) {
      if (privacyGone()) {
        return;
      }
      var step = wait === undefined ? paceNow() : wait;
      if (wait === undefined && backoff > 0) {
        step = Math.max(step, backoff);
      } else if (wait === undefined && jitterMs > 0) {
        step += Math.round((Math.random() * 2 - 1) * jitterMs);
      }
      dueAt = Date.now() + Math.max(0, step);
      if (timer) {
        window.clearTimeout(timer);
        timer = 0;
      }
      if (!carried) {
        timer = window.setTimeout(function () {
          timer = 0;
          ownPoll();
        }, Math.max(0, dueAt - Date.now()));
      }
    };
    // The poll's fields: the open conversation only once its opening snapshot answered (M9).
    var fields = function (prefix) {
      var ready = open && !open.loading;
      return [[prefix + 'c', ready ? open.c : ''], [prefix + 'after', String(ready ? open.after : 0)], [prefix + 'gen', String(gen)]];
    };
    var ownPoll = function () {
      if (stopped || own || asked || carried || privacyGone()) {
        return;
      }
      own = true;
      var tag = ++ownTag;
      var data = new window.URLSearchParams();
      each(fields(''), function (kv) { data.append(kv[0], kv[1]); });
      var now = Date.now();
      var act = gestureAt > activeSent && now - gestureAt < activeMs * 2 && (activeSent === 0 || now - activeSent >= activeMs);
      if (act) {
        activeSent = now;
      }
      data.append('active', act ? '1' : '0');
      var started = Date.now();
      call(CHAT_URL.poll, data, 'POST', { deadline: maxMs, poll: true }).then(function (x) {
        if (tag === ownTag) {
          own = false;
        }
        if (x.status !== 200 || !x.j) {
          throw new Error('later');
        }
        took(x.j, Date.now() - started > slowMs);
      }).catch(function (e) {
        if (tag !== ownTag) {
          return; // a poll of before a veil: the one asked since decides
        }
        own = false;
        if (stopped || String(e && e.message) === 'stale') {
          if (!stopped && !timer && !carried) {
            plan(0); // a poll of before a veil: the fresh one goes now
          }
          return;
        }
        backoff = Math.min(maxMs, backoff > 0 ? backoff * 2 : paceNow() * 2);
        plan();
      });
    };
    // An answer of the poll (the chat's own, or the part a live poll carried).
    var took = function (j, slow) {
      if (stopped || !j || typeof j !== 'object') {
        return;
      }
      if (j.signed_out === true || (typeof j.me === 'number' && j.me !== me)) {
        wipe();
        return;
      }
      if (j.mode === 'off') {
        off();
        return;
      }
      if (typeof j.error === 'string') {
        // a live poll's chat part keeps the status its own poll would have answered: the same rule as there (the re-read's #18)
        if (terminal(typeof j.status === 'number' ? j.status : 200, j, true)) {
          wipe();
          return;
        }
        backoff = Math.min(maxMs, backoff > 0 ? backoff * 2 : paceNow() * 2);
        plan();
        return;
      }
      if (j.gen !== gen) {
        plan(veiled ? 0 : undefined);
        return;
      }
      lastGood = Date.now();
      armPrivacy();
      polled += 1;
      backoff = slow ? Math.min(maxMs, Math.max(backoff * 2, paceNow() * 2)) : 0;
      if (veiled) {
        unveil();
      }
      if (j.pace && typeof j.pace === 'object') {
        each(['shut', 'open', 'hidden'], function (k) {
          if (typeof j.pace[k] === 'number' && j.pace[k] >= 1000 && j.pace[k] <= 300000) {
            pace[k] = j.pace[k];
          }
        });
      }
      if (typeof j.cut === 'number') {
        cut = j.cut;
      }
      var grew = false;
      var before = notifyBy;
      var nowBy = {};
      list = [];
      unread = 0;
      var total = 0;
      each(Array.isArray(j.list) ? j.list : [], function (r) {
        if (!r || typeof r.c !== 'string' || !/^(team|p[1-9][0-9]{0,9})$/.test(r.c)) {
          return;
        }
        var row = { c: r.c, kind: r.kind === 'team' ? 'team' : 'private', with: typeof r.with === 'number' ? r.with : 0, unread: r.unread > 0 ? r.unread : 0,
          notify: r.notify > 0 ? r.notify : 0, off: r.off === 1 };
        list.push(row);
        unread += row.unread;
        total += row.notify;
        nowBy[row.c] = row.notify;
        if (before && row.notify > (before[row.c] || 0) && !(open && open.c === row.c && isOpen() && view === 'conv' && focused())) {
          grew = true;
        }
        if (row.with > 0 && !people[row.with]) {
          peopleAsked = 0; // someone new wrote to me: the names again
        }
      });
      notifyBy = nowBy;
      lastTotal = total;
      heard(total, grew);
      drawCount();
      var more = false;
      var dropped = expire();
      if (j.open && open && !open.loading && j.open.c === open.c && Array.isArray(j.open.msgs)) {
        merge(open, j.open.msgs, false);
        if (typeof j.open.after === 'number' && j.open.after > open.after) {
          open.after = j.open.after;
        }
        more = j.open.more === true;
        if (!more && typeof j.open.last === 'number') {
          open.upto = Math.max(open.upto, j.open.last); // every message up to the snapshot's last number came by the cursor (#10)
        }
        reach(open);
        if (j.open.msgs.length > 0 || dropped) {
          drawOpen(false);
        }
      } else if (dropped) {
        drawOpen(false);
      }
      markRead();
      if (view === 'list' && isOpen()) {
        drawList();
      }
      if (Date.now() - peopleAsked > 600000) {
        loadPeople();
      }
      plan(more ? 0 : undefined);
    };
    // Messages past the owner's 12 months (the poll's cut) leave the page at once, their row and photos too (M13), even while an edit has
    // the focus and the conversation is not drawn again (the re-read's #9).
    var expire = function () {
      if (!open || !cut) {
        return false;
      }
      var gone = false;
      for (var k in open.msgs) {
        if (Object.prototype.hasOwnProperty.call(open.msgs, k) && typeof open.msgs[k].ts === 'number' && open.msgs[k].ts > 0 && open.msgs[k].ts < cut) {
          dropPhotos(open.msgs[k].f);
          delete open.msgs[k];
          var row = /^[0-9a-f]{32}$/.test(k) ? body.querySelector('li[data-p="' + k + '"]') : null;
          if (row && row.parentNode) {
            row.parentNode.removeChild(row);
          }
          gone = true;
        }
      }
      return gone;
    };
    // The read marker's reach (#10): the conversation's messages delivered without a gap from its opening snapshot on (my own send's answer is
    // no proof that the messages before it came).
    var reach = function (o) {
      var have = {};
      for (var k in o.msgs) {
        if (Object.prototype.hasOwnProperty.call(o.msgs, k)) {
          have[o.msgs[k].n] = true;
        }
      }
      while (have[o.upto + 1]) {
        o.upto += 1;
      }
    };

    var safe = function (fn) {
      return function () {
        try {
          return fn.apply(null, arguments);
        } catch (e) {
          return null; // the chat never breaks the page or the live poll (M19)
        }
      };
    };
    chatHook = {
      // the live poll tells whether it carries the chat now (it runs, is shown and not paused)
      carry: safe(function (on) {
        if (stopped) {
          return;
        }
        var was = carried;
        carried = !!on;
        misses = 0;
        if (carried && timer) {
          window.clearTimeout(timer);
          timer = 0;
        }
        if (was && !carried && !asked) {
          plan(Math.max(0, dueAt - Date.now()));
        }
      }),
      // the fields the live poll adds when the chat is due (null: not due, or a chat poll is out)
      due: safe(function () {
        if (!carried || stopped || own || asked || Date.now() < dueAt || privacyGone()) {
          return null;
        }
        asked = true;
        return fields('chat_');
      }),
      // the live poll's answer: its `chat` part (null: none came, or the poll failed); out: the live poll was signed out
      took: safe(function (part, out) {
        if (!asked) {
          return;
        }
        asked = false;
        if (out === true) {
          wipe();
          return;
        }
        if (part && typeof part === 'object') {
          misses = 0;
          took(part, false);
          return;
        }
        misses += 1;
        if (misses >= 2) {
          carried = false; // twice without the chat: its own poll again
        }
        plan(misses >= 2 ? 0 : undefined);
      }),
      // the live poll or a draft's save was signed out or refused: the chat goes too, asked or not (H4)
      wipe: safe(function () { wipe(); })
    };

    // ---- the people (names for the list, the @ picker)
    var loadPeople = function () {
      peopleAsked = Date.now();
      call(CHAT_URL.people, null, 'GET').then(function (x) {
        if (x.status !== 200 || !x.j || !Array.isArray(x.j.people)) {
          return;
        }
        var next = {};
        each(x.j.people, function (p) {
          if (p && typeof p.id === 'number' && p.id > 0 && typeof p.name === 'string') {
            next[p.id] = { name: p.name, on: p.on === true };
          }
        });
        people = next;
        if (view === 'list' && isOpen()) {
          drawList();
        } else if (open) {
          drawHead();
        }
      }).catch(function () {
        peopleAsked = 0;
      });
    };

    // ---- the list of chats (4.2)
    var rowOf = function (c) {
      for (var i = 0; i < list.length; i++) {
        if (list[i].c === c) {
          return list[i];
        }
      }
      return null;
    };
    var listRow = function (c, name, n, offPerson) {
      var li = make('li');
      var b = button('chat-row' + (offPerson ? ' off' : '') + (n > 0 ? ' unread' : ''), null, function () { openChat(c); });
      var av = make('span', 'chat-av ' + (c === 'team' ? 'team' : 'c' + (parseInt(c.slice(1), 10) % 7)));
      av.setAttribute('aria-hidden', 'true');
      if (c === 'team') {
        av.appendChild(icon('group'));
      } else {
        av.textContent = initials(name);
      }
      b.appendChild(av);
      var line = make('span', 'chat-line');
      line.appendChild(make('span', 'chat-who', name));
      if (c === 'team' || offPerson) {
        line.appendChild(make('span', 'chat-line2', c === 'team' ? w('team_note') : w('off_mark')));
      }
      b.appendChild(line);
      if (n > 0) {
        var badge = make('span', 'chat-n', n > 99 ? '99+' : n);
        badge.setAttribute('aria-hidden', 'true');
        b.appendChild(badge);
        b.setAttribute('aria-label', name + ', ' + fill(w('unread'), [n]));
      }
      li.appendChild(b);
      return li;
    };
    var drawList = function () {
      if (stopped) {
        return;
      }
      view = 'list';
      clear(body);
      form.hidden = true;
      if (backBtn) {
        backBtn.hidden = true;
      }
      if (titleEl) {
        titleEl.textContent = w('title');
      }
      if (sub) {
        sub.textContent = '';
        sub.hidden = true;
      }
      var ul = make('ul', 'chat-list');
      var team = rowOf('team');
      ul.appendChild(listRow('team', w('team'), team ? team.unread : 0, false));
      body.appendChild(ul);
      body.appendChild(make('h3', 'chat-list-head', w('people')));
      var ids = Object.keys(people).map(Number).filter(function (id) { return id !== me; });
      ids.sort(function (a, b) {
        var pa = people[a];
        var pb = people[b];
        if (pa.on !== pb.on) {
          return pa.on ? -1 : 1;
        }
        return pa.name.toLowerCase() < pb.name.toLowerCase() ? -1 : (pa.name.toLowerCase() > pb.name.toLowerCase() ? 1 : a - b);
      });
      var pl = make('ul', 'chat-list');
      each(ids, function (id) {
        var r = rowOf('p' + id);
        pl.appendChild(listRow('p' + id, people[id].name, r ? r.unread : 0, !people[id].on));
      });
      body.appendChild(pl);
    };

    // ---- the composer of each conversation (H1)
    var drawPicked = function () {
      if (!picked) {
        return;
      }
      clear(picked);
      var d = open ? draftOf(open.c) : null;
      var f = d ? d.file : null;
      picked.hidden = !f;
      if (!f) {
        return;
      }
      picked.appendChild(make('span', 'chat-fname', f.name + ' (' + sizeWord(f.size) + ')'));
      var x = button('chat-icon', '×', function () {
        if (open) {
          var dd = draftOf(open.c);
          dd.file = null;
          dd.key = null;
        }
        drawPicked();
      });
      x.setAttribute('aria-label', w('remove_file'));
      picked.appendChild(x);
    };
    var keepDraft = function () {
      if (open) {
        draftOf(open.c).text = box.value;
      }
    };
    // The box grows with its text up to 120 px and only then scrolls: no scrollbar on an empty or short box (the owner's look, 16 Dec 2026).
    var fit = function () {
      box.style.height = 'auto';
      box.style.height = Math.min(120, box.scrollHeight) + 'px';
      box.style.overflowY = box.scrollHeight > 120 ? 'auto' : 'hidden';
    };
    var showDraft = function () {
      var d = open ? draftOf(open.c) : null;
      box.value = d ? d.text : '';
      fit();
      fileIn.value = '';
      if (mentionList) {
        clear(mentionList);
        mentionList.hidden = true;
      }
      drawPicked();
    };

    // ---- a conversation (4.2, 4.7)
    var drawHead = function () {
      if (!open) {
        return;
      }
      var name = open.kind === 'team' ? w('team') : (people[open.with] ? people[open.with].name : '');
      if (titleEl) {
        titleEl.textContent = name;
      }
      if (sub) {
        var offPerson = open.kind !== 'team' && people[open.with] && !people[open.with].on;
        sub.textContent = open.kind === 'team' ? w('team_note') : (offPerson ? fill(w('off_sentence'), [name]) : fill(w('private_note'), [name]));
        sub.hidden = false;
        form.hidden = !!offPerson;
      }
      box.placeholder = open.kind === 'team' ? w('placeholder_team') : w('placeholder');
    };
    var openChat = function (c) {
      if (stopped) {
        return;
      }
      keepDraft();
      clearPhotos();
      var withId = c === 'team' ? 0 : parseInt(c.slice(1), 10);
      open = { c: c, kind: c === 'team' ? 'team' : 'private', with: withId, msgs: {}, after: 0, more: false, oldest: 0, read: 0, shown: 0, upto: 0, loading: true };
      view = 'conv';
      clear(body);
      tell('');
      if (backBtn) {
        backBtn.hidden = false;
      }
      drawHead();
      showDraft();
      body.appendChild(make('p', 'chat-day', w('loading')));
      history(null);
      if (form.hidden) {
        (backBtn || closeBtn).focus();
      } else {
        box.focus();
      }
    };
    // A conversation's opening snapshot (before: null) or "Show earlier". One that fails (no answer, busy) says so with a Try again, and the
    // opening one is asked again by itself after 2, 4, 8, 16, 30 and 30 seconds (the re-read's #11); a refusal in words is not asked again.
    var history = function (before, tries) {
      if (!open) {
        return;
      }
      var mine = open;
      var data = new window.URLSearchParams();
      data.append('c', mine.c);
      data.append('gen', String(gen));
      if (before) {
        data.append('before', String(before));
      }
      if (historyTimer) {
        window.clearTimeout(historyTimer);
        historyTimer = 0;
      }
      call(CHAT_URL.history, data, 'POST', { deadline: maxMs }).then(function (x) {
        if (open !== mine) {
          return;
        }
        if (x.status !== 200 || !x.j) {
          if (x.status < 500 && x.status !== 429 && x.j && typeof x.j.error === 'string') {
            tell(err(x.j.error));
            return;
          }
          throw new Error('later');
        }
        if (x.j.c !== mine.c || x.j.gen !== gen) {
          return; // asked before a veil: the unveil asks again
        }
        if (typeof x.j.cut === 'number') {
          cut = x.j.cut;
        }
        merge(mine, Array.isArray(x.j.msgs) ? x.j.msgs : [], true);
        if (!before && typeof x.j.after === 'number') {
          mine.after = Math.max(mine.after, x.j.after);
        }
        if (!before && typeof x.j.last === 'number') {
          mine.upto = Math.max(mine.upto, x.j.last); // the snapshot's own messages: read through them once they are drawn
        }
        reach(mine);
        mine.more = x.j.more === true;
        mine.loading = false;
        if (mine.failed) {
          mine.failed = false;
          tell(''); // its own failure's words go (nothing else said meanwhile)
        }
        expire();
        drawOpen(!before);
        markRead();
        plan();
      }).catch(function (e) {
        var why = String(e && e.message);
        if (open !== mine || stopped || why === 'out' || why === 'off' || why === 'stale') {
          return;
        }
        mine.failed = true;
        tell(w('failed'), true);
        note.appendChild(document.createTextNode(' '));
        note.appendChild(button('chat-link', w('retry'), function () {
          tell('');
          history(before, tries);
        }));
        var n = (tries || 0) + 1;
        if (!before && mine.loading && n <= 6) {
          historyTimer = window.setTimeout(function () {
            historyTimer = 0;
            if (open === mine && mine.loading && !stopped) {
              history(null, n);
            }
          }, Math.min(30000, 2000 * Math.pow(2, n - 1)));
        }
      });
    };
    // Merge by pub into the conversation they were asked for: a message is replaced only by a higher revision (M7); the history's own
    // cursor (oldest) moves only with the history's answers (M9).
    var merge = function (into, msgs, fromHistory) {
      if (!into) {
        return;
      }
      var at = window.performance && window.performance.now ? window.performance.now() : Date.now();
      each(msgs, function (m) {
        if (!m || typeof m.p !== 'string' || !/^[0-9a-f]{32}$/.test(m.p) || typeof m.n !== 'number' || typeof m.r !== 'number') {
          return;
        }
        if (fromHistory && (!into.oldest || m.n < into.oldest)) {
          into.oldest = m.n;
        }
        var had = into.msgs[m.p];
        if (had && had.r >= m.r) {
          return;
        }
        if (had && had.f && m.d === 1) {
          dropPhotos(had.f); // deleted: its pictures go from the page too (the re-read's #9)
        }
        m.until = m.mine === 1 && m.d !== 1 && m.s > 0 ? at + m.s * 1000 : 0;
        into.msgs[m.p] = m;
      });
    };
    var ordered = function () {
      var out = [];
      for (var k in open.msgs) {
        if (Object.prototype.hasOwnProperty.call(open.msgs, k)) {
          out.push(open.msgs[k]);
        }
      }
      out.sort(function (a, b) { return a.n - b.n; });
      return out;
    };
    var dayWord = function (day) {
      if (day === today) {
        return w('today');
      }
      var p = day.split('-');
      var d = new Date(parseInt(p[0], 10), parseInt(p[1], 10) - 1, parseInt(p[2], 10));
      var t = today.split('-');
      var y = new Date(parseInt(t[0], 10), parseInt(t[1], 10) - 1, parseInt(t[2], 10) - 1);
      if (d.getFullYear() === y.getFullYear() && d.getMonth() === y.getMonth() && d.getDate() === y.getDate()) {
        return w('yesterday');
      }
      return d.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', year: d.getFullYear() === y.getFullYear() ? undefined : 'numeric' });
    };
    var sizeWord = function (z) {
      return z >= 1048576 ? fill(w('size_mb'), [(z / 1048576).toFixed(1)]) : fill(w('size_kb'), [Math.max(1, Math.round(z / 1024))]);
    };
    // A file's picture by a single-use ticket (H5): asked once (in one POST for many of the chat's photos), the same element when drawn again.
    // A picture that does not load (its ticket used or past its time) asks a new ticket, three times at most (the re-read's #8).
    var photo = function (token, thumb, alt) {
      var k = token + (thumb ? 't' : 'f');
      if (!photos[k]) {
        var img = make('img', 'chat-thumb');
        img.alt = alt;
        photos[k] = img;
        wanted.push([token, thumb, img, 0]);
        var tries = 0;
        img.addEventListener('error', function () {
          if (photos[k] === img && !stopped && tries < 3) {
            tries += 1;
            later.push([token, thumb, img, tries]);
            ticketsSoon(1000 * tries);
          }
        });
      }
      return photos[k];
    };
    var ticketsSoon = function (ms) {
      if (ticketTimer || stopped) {
        return;
      }
      ticketTimer = window.setTimeout(function () {
        ticketTimer = 0;
        wanted = wanted.concat(later.filter(function (it) { return photos[it[0] + (it[1] ? 't' : 'f')] === it[2]; }));
        later = [];
        askTickets();
      }, ms);
    };
    // Every photo waiting gets its ticket (the re-read's #8): asks of at most 40 of one kind, two on their way at a time, until none waits; a
    // refused or failed ask is tried again after 2, 4 and 6 seconds; a photo given no ticket in a good answer is not visible (none asked again).
    var askTickets = function () {
      while (ticketsOut < 2 && wanted.length > 0 && !stopped) {
        var thumb = wanted[0][1];
        var these = wanted.filter(function (x) { return x[1] === thumb; }).slice(0, 40);
        wanted = wanted.filter(function (x) { return these.indexOf(x) < 0; });
        askBatch(these, thumb);
      }
    };
    var askBatch = function (these, thumb) {
      ticketsOut += 1;
      var mine = function (it) { return photos[it[0] + (it[1] ? 't' : 'f')] === it[2]; };
      var settle = function (missed) {
        ticketsOut = Math.max(0, ticketsOut - 1);
        if (stopped) {
          return;
        }
        var wait = 0;
        each(missed, function (it) {
          if (it[3] < 3) {
            later.push([it[0], it[1], it[2], it[3] + 1]);
            wait = Math.max(wait, 2000 * (it[3] + 1));
          } else {
            delete photos[it[0] + (it[1] ? 't' : 'f')]; // given up: asked afresh when the chat is drawn again
          }
        });
        if (wait > 0) {
          ticketsSoon(wait);
        }
        askTickets();
      };
      var data = new window.URLSearchParams();
      data.append('k', these.map(function (x) { return x[0]; }).join(','));
      data.append('v', thumb ? 'thumb' : '');
      call(CHAT_URL.ticket, data, 'POST', { deadline: maxMs }).then(function (x) {
        var t = x.status === 200 && x.j && x.j.tickets && typeof x.j.tickets === 'object' ? x.j.tickets : {};
        var missed = [];
        each(these, function (it) {
          if (!mine(it)) {
            return; // let go meanwhile (a conversation left, a message deleted)
          }
          var u = typeof t[it[0]] === 'string' ? CHAT_URL.file + '?t=' + t[it[0]] : '';
          if (CHAT_FILE.test(u)) {
            it[2].src = u;
          } else if (x.status !== 200) {
            missed.push(it);
          }
        });
        settle(missed);
      }).catch(function () {
        settle(these.filter(mine));
      });
    };
    // The whole file, downloaded by a single-use ticket through a link (the page's guard lets a download through).
    var download = function (token) {
      var data = new window.URLSearchParams();
      data.append('k', token);
      data.append('v', '');
      gesture();
      call(CHAT_URL.ticket, data).then(function (x) {
        var t = x.status === 200 && x.j && x.j.tickets ? x.j.tickets[token] : null;
        var u = typeof t === 'string' ? CHAT_URL.file + '?t=' + t : '';
        if (!CHAT_FILE.test(u)) {
          tell(err('chat_not_found'));
          return;
        }
        var a = make('a', 'visually-hidden');
        a.setAttribute('download', '');
        a.setAttribute('href', u);
        a.setAttribute('tabindex', '-1');
        root.appendChild(a);
        a.click();
        root.removeChild(a);
      }).catch(function () {
        tell(w('failed'), true);
      });
    };
    // A web address stays plain text whole, numbers in it too (PLAN 2.8).
    var WEB = /\b(?:https?:\/\/|www\.)\S+/gi;
    var numbersInto = function (el, part) {
      var last = 0;
      part.replace(numberRe, function (all, n, at) {
        if (at > last) {
          el.appendChild(document.createTextNode(part.slice(last, at)));
        }
        el.appendChild(button('chat-link', n, function () { go(n); }));
        last = at + all.length;
        return all;
      });
      if (last < part.length) {
        el.appendChild(document.createTextNode(part.slice(last)));
      }
    };
    var textInto = function (el, text) {
      if (!numberRe) {
        el.appendChild(document.createTextNode(text));
        return;
      }
      var last = 0;
      text.replace(WEB, function (all, at) {
        if (at > last) {
          numbersInto(el, text.slice(last, at));
        }
        el.appendChild(document.createTextNode(all));
        last = at + all.length;
        return all;
      });
      if (last < text.length) {
        numbersInto(el, text.slice(last));
      }
    };
    var go = function (n) {
      var data = new window.URLSearchParams();
      data.append('n', n);
      gesture();
      call(CHAT_URL.go, data).then(function (x) {
        var to = x.j && typeof x.j.to === 'string' ? x.j.to : '';
        if (x.status !== 200 || !/^\/ui\/[a-z0-9\/_-]{1,200}$/.test(to)) {
          tell(x.j && x.j.error ? err(x.j.error) : w('link_failed'));
          return;
        }
        // a link the page's unsaved-changes guard sees, as any other link (kept, so pressing the number again goes on without the changes)
        if (!goLink) {
          goLink = make('a', 'visually-hidden');
          goLink.setAttribute('tabindex', '-1');
          goLink.setAttribute('aria-hidden', 'true');
          root.appendChild(goLink);
        }
        if (goLink.getAttribute('href') !== to) {
          goLink.removeAttribute('data-go');
          goLink.setAttribute('href', to);
        }
        goLink.click();
      }).catch(function () {
        tell(w('link_failed'));
      });
    };
    var fileView = function (li, f) {
      if (f.kind === 'photo' && f.th === 1) {
        // the thumbnail in a button drawn with the message: one click (or Enter, Space) one download, however often it was drawn (#7)
        var b = button('chat-photo', null, function () { download(f.k); });
        b.appendChild(photo(f.k, true, f.n));
        li.appendChild(b);
        return;
      }
      var card = make('div', 'chat-file-card');
      card.appendChild(make('span', 'chat-fname', f.n));
      card.appendChild(make('span', 'chat-meta', (w('type_' + f.x) || f.x) + ', ' + sizeWord(f.z)));
      if (f.kind === 'photo') {
        card.appendChild(button('chat-small', w('show_photo'), function () {
          card.parentNode.replaceChild(photo(f.k, false, f.n), card);
          askTickets();
        }));
      } else {
        card.appendChild(button('chat-small', w('open_file'), function () { download(f.k); }));
      }
      li.appendChild(card);
    };
    // A message as a bubble: mine on the right, the others' on the left; in the team room another person's carries their name; the time
    // (and "edited") in a small line at its foot, with my Edit and Delete as two small icons there while the 10 minutes last.
    var msgView = function (m, clock) {
      var li = make('li', 'chat-msg' + (m.mine === 1 ? ' mine' : '') + (m.m === 1 ? ' mention' : '') + (m.d === 1 ? ' gone' : ''));
      li.setAttribute('data-p', m.p);
      if (m.mine !== 1 && m.by !== me && open && open.kind === 'team') {
        li.appendChild(make('span', 'chat-name', nameOf(m)));
      } else {
        li.appendChild(make('span', 'visually-hidden', nameOf(m))); // "You", or the partner: a screen reader tells in from out (the look's review)
      }
      if (m.d === 1) {
        li.appendChild(make('div', 'chat-text', w('deleted')));
      } else {
        if (m.t !== '') {
          var t = make('div', 'chat-text');
          textInto(t, m.t);
          li.appendChild(t);
        }
        if (m.f && typeof m.f.k === 'string' && /^[0-9a-f]{32}$/.test(m.f.k)) {
          fileView(li, m.f);
        }
      }
      var meta = make('span', 'chat-meta');
      meta.appendChild(make('span', 'chat-at', m.at + (m.e === 1 && m.d !== 1 ? ' · ' + w('edited') : '')));
      if (m.d !== 1 && m.until > clock) {
        var tools = make('span', 'chat-tools');
        tools.appendChild(iconButton('', w('edit'), 'pencil', function () { editMsg(li, m); }));
        tools.appendChild(iconButton('risky', w('delete'), 'bin', function () { askDelete(li, m); }));
        meta.appendChild(tools);
      }
      li.appendChild(meta);
      return li;
    };
    var drawOpen = function (toEnd) {
      if (!open || stopped || view !== 'conv') {
        return;
      }
      var atEnd = toEnd || body.scrollHeight - body.scrollTop - body.clientHeight < 40;
      var keepFocus = document.activeElement && body.contains(document.activeElement) && document.activeElement.tagName === 'TEXTAREA';
      if (keepFocus) {
        return; // an edit is being typed: the next answer draws it (and only what is drawn counts as read: M10)
      }
      clear(body);
      if (open.more) {
        body.appendChild(button('chat-more', w('earlier'), function () { history(open.oldest); }));
      }
      var log = make('ol', 'chat-log');
      log.setAttribute('role', 'log');
      log.setAttribute('aria-live', 'polite');
      var clock = window.performance && window.performance.now ? window.performance.now() : Date.now();
      var lastDay = '';
      var next = 0;
      var top = 0;
      var all = ordered();
      if (all.length === 0 && !open.loading) {
        log.appendChild(make('li', 'chat-day', w('empty')));
      }
      each(all, function (m) {
        if (m.day !== lastDay) {
          log.appendChild(make('li', 'chat-day', dayWord(m.day)));
          lastDay = m.day;
        }
        log.appendChild(msgView(m, clock));
        top = Math.max(top, m.n);
        if (m.until > clock && (next === 0 || m.until < next)) {
          next = m.until;
        }
      });
      body.appendChild(log);
      open.shown = Math.max(open.shown, top);
      askTickets();
      if (atEnd) {
        body.scrollTop = body.scrollHeight;
      }
      if (toolsTimer) {
        window.clearTimeout(toolsTimer);
        toolsTimer = 0;
      }
      if (next > 0) {
        toolsTimer = window.setTimeout(function () {
          toolsTimer = 0;
          drawOpen(false);
        }, Math.max(250, next - clock + 50));
      }
    };
    // The read marker: through the messages actually drawn and delivered without a gap (#10), of the conversation open when it was sent; a
    // failure sends it again (M10). Its answer moves the counts only while that conversation is still open and no newer poll answer came
    // meanwhile (the re-read's #19: an older count never hides a newer message).
    var markRead = function () {
      if (!open || !isOpen() || view !== 'conv' || !focused() || veiled || open.loading) {
        return;
      }
      var mine = open;
      var top = Math.min(mine.shown, mine.upto);
      if (top <= mine.read) {
        return;
      }
      var was = mine.read;
      var seen = polled;
      mine.read = top;
      var data = new window.URLSearchParams();
      data.append('c', mine.c);
      data.append('n', String(top));
      call(CHAT_URL.read, data).then(function (x) {
        if (x.status !== 200 || !x.j || typeof x.j.unread !== 'number') {
          mine.read = Math.min(mine.read, was);
          return;
        }
        if (open !== mine || polled !== seen) {
          return;
        }
        var row = rowOf(mine.c);
        if (row) {
          unread -= row.unread - x.j.unread;
          row.unread = x.j.unread;
          drawCount();
        }
        if (Date.now() - lastPing > 5000) {
          lastPing = Date.now();
          sset('cw-chat-ping', String(lastPing)); // the other tabs look again (each at most once in a few seconds: M18)
        }
      }).catch(function () {
        mine.read = Math.min(mine.read, was);
      });
    };

    // ---- edit and delete my own message within the 10 minutes (counted down from the answer's arrival)
    // A message's own part by its class: a direct child only (a file card inside the message has a time line of its own: the look's review).
    var ownPart = function (el, cls) {
      for (var c = el ? el.firstChild : null; c; c = c.nextSibling) {
        if (c.classList && c.classList.contains(cls)) {
          return c;
        }
      }
      return null;
    };
    var ownTools = function (li) {
      return ownPart(ownPart(li, 'chat-meta'), 'chat-tools');
    };
    var editMsg = function (li, m) {
      gesture();
      var mine = open;
      var t = ownPart(li, 'chat-text');
      var area = make('textarea', 'chat-edit-box');
      area.value = m.t;
      area.maxLength = maxChars;
      var tools = make('div', 'chat-confirm');
      tools.appendChild(button('chat-small primary', w('save'), function () {
        gesture();
        var data = new window.URLSearchParams();
        data.append('m', m.p);
        data.append('r', String(m.r));
        data.append('text', area.value);
        data.append('mentions', ''); // an edit has its own picks (none): the message keeps its own mentions while their names stay (L24)
        call(CHAT_URL.edit, data).then(function (x) {
          if (open !== mine) {
            return; // another conversation is open now: this answer is not for it (M8)
          }
          if (x.status === 200 && x.j && x.j.msg) {
            area.blur();
            merge(mine, [x.j.msg], false);
            drawOpen(false);
            return;
          }
          tell(err(x.j && x.j.error));
        }).catch(function () {
          if (open === mine) {
            tell(w('failed'), true);
          }
        });
      }));
      tools.appendChild(button('chat-small', w('cancel'), function () {
        area.blur();
        drawOpen(false);
      }));
      var old = ownTools(li);
      if (old && old.parentNode) {
        old.parentNode.removeChild(old);
      }
      if (t) {
        li.replaceChild(area, t);
      } else {
        li.insertBefore(area, ownPart(li, 'chat-meta')); // a message that is only a file: the box above its time line
      }
      li.appendChild(tools);
      area.focus();
    };
    var askDelete = function (li, m) {
      gesture();
      var mine = open;
      var old = ownTools(li);
      var tools = make('div', 'chat-confirm');
      tools.appendChild(make('span', 'chat-ask', w('delete_ask')));
      tools.appendChild(button('chat-small risky', w('delete_yes'), function () {
        gesture();
        var data = new window.URLSearchParams();
        data.append('m', m.p);
        data.append('r', String(m.r));
        call(CHAT_URL.del, data).then(function (x) {
          if (open !== mine) {
            return; // M8
          }
          if (x.status === 200 && x.j && x.j.msg) {
            merge(mine, [x.j.msg], false);
            drawOpen(false);
            return;
          }
          tell(err(x.j && x.j.error));
        }).catch(function () {
          if (open === mine) {
            tell(w('failed'), true);
          }
        });
      }));
      tools.appendChild(button('chat-small', w('cancel'), function () { drawOpen(false); }));
      if (old && old.parentNode) {
        old.parentNode.removeChild(old);
        li.appendChild(tools);
      }
    };

    // ---- the box: Enter sends on a computer (Shift+Enter a new line), only the button on a phone; one file at a time (4.2, 6.5)
    var gesture = function () {
      gestureAt = Date.now();
      lastInput = gestureAt;
    };
    var mentionIds = function (d, text) {
      var out = [];
      if (!open || open.kind !== 'team') {
        return out;
      }
      for (var label in d.picks) {
        if (Object.prototype.hasOwnProperty.call(d.picks, label) && text.indexOf('@' + label) !== -1 && out.indexOf(d.picks[label]) === -1) {
          out.push(d.picks[label]);
        }
      }
      return out;
    };
    var send = function () {
      if (stopped || !open || form.hidden) {
        return;
      }
      var c = open.c;
      var d = draftOf(c);
      d.text = box.value;
      if (d.sending) {
        return;
      }
      var text = d.text;
      var f = d.file;
      if (text.trim() === '' && !f) {
        return;
      }
      if (text.length > maxChars) {
        tell(fill(w('too_long'), [maxChars]));
        return;
      }
      if (f && f.size > maxBytes) {
        tell(fill(w('too_big'), [Math.round(maxBytes / 1048576)]));
        return;
      }
      gesture();
      d.sending = true;
      d.key = d.key || hex();
      var data = new window.FormData();
      data.append('c', c);
      data.append('k', d.key);
      data.append('text', text);
      data.append('mentions', mentionIds(d, text).join(','));
      if (f) {
        data.append('file', f, f.name);
      }
      tell(w('sending'), true);
      call(CHAT_URL.send, data).then(function (x) {
        d.sending = false;
        // the same conversation shown now, opened again meanwhile or not (the re-read's #12): its composer is this draft's
        var here = open && open.c === c && drafts[c] === d ? open : null;
        if (x.status === 200 && x.j && x.j.msg) {
          // the draft is emptied only if it is still the one sent (a word typed meanwhile is kept)
          if (d.text === text && d.file === f) {
            d.text = '';
            d.file = null;
            d.picks = {};
            d.key = null;
            if (here) {
              box.value = '';
              fit();
              drawPicked();
            }
          } else {
            d.key = null;
          }
          if (here) {
            tell('');
            if (!here.loading) {
              merge(here, [x.j.msg], false);
              drawOpen(true);
            }
            plan(0);
          }
          return;
        }
        if (x.status === 409 && x.j && x.j.error === 'chat_key_reused') {
          d.key = null;
        }
        if (!here) {
          return;
        }
        if (x.status >= 500 && x.j && x.j.error !== 'chat_folder' && x.j.error !== 'chat_busy') {
          notSent();
          return;
        }
        tell(err(x.j && x.j.error));
      }).catch(function (e) {
        d.sending = false;
        if (!stopped && open && open.c === c && String(e && e.message) !== 'stale') {
          notSent();
        }
      });
    };
    var notSent = function () {
      tell(w('not_sent'));
      note.appendChild(document.createTextNode(' '));
      note.appendChild(button('chat-link', w('send_again'), send));
    };
    // The @ list (team room only, M11): chat persons filtered as typed; Up, Down, Enter, Esc; the chosen person is kept by staff id.
    var mentionAt = -1;
    var mentionChoices = [];
    var mentionQuery = function () {
      var upto = box.value.slice(0, box.selectionStart || 0);
      var m = /(^|\s)@([^\s@]{0,30})$/.exec(upto);
      return m ? m[2] : null;
    };
    var drawMentions = function () {
      if (!mentionList) {
        return;
      }
      var q = open && open.kind === 'team' ? mentionQuery() : null;
      clear(mentionList);
      mentionChoices = [];
      if (q === null) {
        mentionList.hidden = true;
        box.removeAttribute('aria-activedescendant');
        return;
      }
      for (var id in people) {
        if (Object.prototype.hasOwnProperty.call(people, id) && Number(id) !== me && people[id].on && people[id].name.toLowerCase().indexOf(q.toLowerCase()) === 0) {
          mentionChoices.push(Number(id));
        }
      }
      mentionChoices.sort(function (a, b) { return people[a].name.toLowerCase() < people[b].name.toLowerCase() ? -1 : 1; });
      mentionChoices = mentionChoices.slice(0, 8);
      mentionAt = mentionChoices.length > 0 ? Math.max(0, Math.min(mentionAt, mentionChoices.length - 1)) : -1;
      each(mentionChoices, function (id, i) {
        var li = make('li', '', people[id].name);
        li.id = 'chat-mention-' + id;
        li.setAttribute('role', 'option');
        li.setAttribute('aria-selected', i === mentionAt ? 'true' : 'false');
        li.addEventListener('mousedown', function (ev) {
          ev.preventDefault();
          pickMention(id);
        });
        mentionList.appendChild(li);
      });
      mentionList.hidden = mentionChoices.length === 0;
      if (mentionAt >= 0) {
        box.setAttribute('aria-activedescendant', 'chat-mention-' + mentionChoices[mentionAt]);
      }
    };
    var pickMention = function (id) {
      var label = people[id] ? people[id].name : '';
      if (label === '' || !open) {
        return;
      }
      var at = box.selectionStart || 0;
      var upto = box.value.slice(0, at).replace(/@([^\s@]{0,30})$/, '@' + label + ' ');
      box.value = upto + box.value.slice(at);
      box.selectionStart = box.selectionEnd = upto.length;
      var d = draftOf(open.c);
      d.picks[label] = id;
      d.text = box.value;
      mentionAt = -1;
      drawMentions();
      box.focus();
    };
    box.addEventListener('input', function (ev) {
      if (ev.isTrusted !== false) {
        gesture();
      }
      fit();
      if (open) {
        var d = draftOf(open.c);
        d.text = box.value;
        d.key = null;
      }
      drawMentions();
    });
    box.addEventListener('keydown', function (ev) {
      if (mentionList && !mentionList.hidden && mentionChoices.length > 0) {
        if (ev.key === 'ArrowDown' || ev.key === 'ArrowUp') {
          ev.preventDefault();
          mentionAt = (mentionAt + (ev.key === 'ArrowDown' ? 1 : mentionChoices.length - 1)) % mentionChoices.length;
          drawMentions();
          return;
        }
        if (ev.key === 'Enter' || ev.key === 'Tab') {
          ev.preventDefault();
          pickMention(mentionChoices[Math.max(0, mentionAt)]);
          return;
        }
        if (ev.key === 'Escape') {
          ev.preventDefault();
          ev.stopPropagation();
          mentionList.hidden = true;
          return;
        }
      }
      if (ev.key === 'Enter' && !ev.shiftKey && !coarse && !ev.isComposing) {
        ev.preventDefault();
        send();
      }
    });
    // A chosen file belongs to the conversation open now, never to the input (which is emptied at once: H1).
    fileIn.addEventListener('change', function () {
      gesture();
      var f = fileIn.files && fileIn.files[0] ? fileIn.files[0] : null;
      fileIn.value = '';
      if (!open || !f) {
        drawPicked();
        return;
      }
      var d = draftOf(open.c);
      d.key = null;
      if (f.size > maxBytes) {
        tell(fill(w('too_big'), [Math.round(maxBytes / 1048576)]));
      } else {
        d.file = f;
        tell('');
      }
      drawPicked();
    });
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      send();
    });

    // ---- the panel: a dialog that is not modal; Esc shuts it and the focus goes back to the bubble (4.12)
    var show = function () {
      if (veiled) {
        return;
      }
      panel.hidden = false;
      bubble.setAttribute('aria-expanded', 'true');
      if (open && view === 'conv') {
        drawHead();
        drawOpen(true);
        markRead();
      } else {
        drawList();
      }
      if (Date.now() - peopleAsked > 60000) {
        loadPeople();
      }
      var first = view === 'conv' && !form.hidden ? box : body.querySelector('button') || closeBtn;
      if (first) {
        first.focus();
      }
      plan(0);
    };
    var hide = function () {
      panel.hidden = true;
      bubble.setAttribute('aria-expanded', 'false');
      bubble.focus();
      plan();
    };
    bubble.addEventListener('click', function () {
      gesture();
      if (isOpen()) {
        hide();
      } else {
        show();
      }
    });
    if (closeBtn) {
      closeBtn.addEventListener('click', hide);
    }
    if (backBtn) {
      backBtn.addEventListener('click', function () {
        keepDraft();
        open = null;
        clearPhotos(); // the room's pictures go with it (the re-read's #9)
        tell('');
        clearComposer();
        drawList();
        var b = body.querySelector('button');
        if (b) {
          b.focus();
        }
        plan();
      });
    }
    if (soundBtn) {
      soundBtn.addEventListener('click', function () {
        sset(soundKey, soundOn() ? 'off' : 'on');
        drawSound();
      });
    }
    // The page's own keys (Ctrl+S, the grid's, ?) never act on a key pressed in the panel (they listen on the document, after this).
    root.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && isOpen()) {
        ev.preventDefault();
        hide();
      }
      ev.stopPropagation();
    });

    // ---- above the page's own bars (4.4; M23): the bubble stands 12 px above the highest bar shown near the bottom, a floating one too
    var BARS = '.tabbar, .doc-bar, .decide-bar, .item-bar, .actions.sticky, .bulkbar, .aj-foot, .kg-fetch-bar';
    var liftFrame = 0;
    var lift = function () {
      liftFrame = 0;
      var zoom = parseFloat(window.getComputedStyle(document.documentElement).getPropertyValue('--zoom')) || 1;
      var h = window.innerHeight;
      var top = 0;
      each(document.querySelectorAll(BARS), function (bar) {
        if (bar.hidden || (bar.offsetParent === null && window.getComputedStyle(bar).position !== 'fixed')) {
          return;
        }
        var r = bar.getBoundingClientRect();
        if (r.height > 0 && r.top < h && r.bottom > h - 160) {
          top = Math.max(top, h - r.top);
        }
      });
      document.documentElement.style.setProperty('--chat-lift', top > 0 ? Math.round(top / zoom + 12 - 24) + 'px' : '0px');
    };
    var liftSoon = function () {
      if (!liftFrame) {
        liftFrame = window.requestAnimationFrame ? window.requestAnimationFrame(lift) : window.setTimeout(lift, 16);
      }
    };
    window.addEventListener('resize', liftSoon);
    window.addEventListener('scroll', liftSoon, { passive: true });
    if (window.ResizeObserver) {
      new window.ResizeObserver(liftSoon).observe(document.body);
    }
    if (window.MutationObserver) {
      // a bar that appears or goes (rows ticked, a save's bar, the bulk bar) moves the bubble at once
      new window.MutationObserver(liftSoon).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'hidden'] });
    }

    // ---- the person, the tab, the other tabs
    each(['keydown', 'pointerdown', 'touchstart'], function (type) {
      document.addEventListener(type, function (ev) {
        if (ev.isTrusted === false) {
          return;
        }
        var wasIdle = Date.now() - lastInput >= idleMs;
        lastInput = Date.now();
        wake(ev);
        if (wasIdle && !carried && !own && !stopped) {
          plan(0);
        }
      }, { capture: true, passive: true });
    });
    document.addEventListener('visibilitychange', function () {
      if (stopped) {
        return;
      }
      if (!hidden()) {
        veil(); // nothing shows until a fresh poll of this account answers (4.14)
        plan(0);
      }
    });
    window.addEventListener('pagehide', function () {
      veil(); // concealed before the page is kept in the back/forward cache (H2)
    });
    window.addEventListener('pageshow', function (ev) {
      if (ev.persisted && !stopped) {
        veil();
        plan(0);
      }
    });
    window.addEventListener('storage', function (ev) {
      if (ev.key === 'cw-chat-out' && ev.newValue) {
        wipe();
      } else if (ev.key === 'cw-chat-ping' && !carried && !own && !stopped && !hidden() && Date.now() - lastInput < idleMs && Date.now() - lastPing > 5000) {
        // a hidden tab and an idle one keep their pace (M18; the re-read's #20: the same test as paceNow); a shown one in use looks again at
        // most once in a few seconds
        lastPing = Date.now();
        plan(0);
      }
    });
    each(document.querySelectorAll('form.signout'), function (f) {
      f.addEventListener('submit', function () {
        sset('cw-chat-out', String(Date.now()));
        sdel('cw-chat-out');
        wipe(); // here too, at once (H2)
      });
    });
    document.addEventListener('kg-swapped', retitle);

    root.hidden = false;
    document.body.classList.add('chat-on');
    drawSound();
    drawCount();
    lift();
    armPrivacy();
    loadPeople();
    plan(jitterMs > 0 ? Math.round(Math.random() * jitterMs) : 0);
  };
  var chatRoot = document.querySelector('[data-chat]');
  if (chatRoot) {
    try {
      chatStart(chatRoot);
    } catch (e) {
      chatHook = null; // the chat never breaks the page (R3)
    }
  }
  // (chat ends here)
  // live drafts: who else has a draft order open, and where (the live drafts plan, step 3b, 3.1 and 3.4; docs/decisions.md LV18-LV25; the
  // owner, 18 Nov 2026: "we need to show each other if each others are in the same window as like in google sheets where we know which line
  // they are pressed in"). Started on the element that carries data-live (the order's editor form, or a draft's paper for a person who may
  // only look; drawn only while the setting live.mode is not off). Each open page posts a short poll to its own address
  // (/ui/purchasing/orders/<id>/live, LiveController): its tab, the version it shows, the box the cursor is in ("7:qty", "h:note"), active
  // or away, typing. The answer (JSON: numbers and names, never words) says who else is here; the page draws them:
  //  - under the title (data-live-here): the page's sentence with each person a chip in their colour (who-c1..8), faded when away; three or
  //    more: their initials on a phone, the 4th on folded into "+N";
  //  - on the lines: the row of a person's line gets a coloured edge (live-row), the box they are in an outline (live-at) and their name tag
  //    (live-tag); the head's boxes the same. Names go in as text only (never as markup). The colour is never the only sign.
  //  - one polite live region says who came and who left, in whole sentences, at most once in data-live-say-ms.
  // The rhythm (every number is the page's, data-live-*-ms): ONE timer (setTimeout, never setInterval; set again only after it fired or was
  // cleared) and at most one poll on its way; the next poll after the answer: the server's poll_ms (quick while someone else is here, slow
  // alone), spread by the jitter; no key or mouse for data-live-away-ms: "away" and the slow pace; for data-live-stop-ms: no more polls, a
  // goodbye, the paused note (Words LIVE paused) until a key or the mouse is used again; the page hidden: one away poll, then none until it is
  // shown again (then at once); the page left: a goodbye by the browser's beacon, its row goes; no answer, an error or a slow answer: the wait
  // doubles up to data-live-max-ms (a poll on its way longer than that is given up), back to the server's pace at the first good answer.
  // The session (LV4): a poll is passive; it says active=1 only after a real key or mouse (ev.isTrusted), at most once in
  // data-live-active-ms, so a page left open is still signed out after the idle limit. A 303 (signed out) is never followed: polling stops
  // and the page says so. 400, 403, 404: this page cannot show who is here (another sign-in in this browser, the right to look taken away):
  // polling stops, quietly. The answer mode "off": nothing more is drawn or sent. A draft confirmed, sent for its OK or cancelled by someone:
  // polling stops and the page says who, with the way to the order. A draft saved since the page was drawn (the answer's version is newer
  // than the page's): who saved it and when, with a button: the page again (a GET), or, with something typed, the editor's form sent
  // with action=show (the server draws the draft as it is now with the new lines typed kept, as after a refused save; nothing saved).
  var LIVE_PATH = /^\/ui\/purchasing\/orders\/[1-9][0-9]{0,17}\/live$/;
  var LIVE_PAGE = /^\/ui\/purchasing\/orders\/[1-9][0-9]{0,17}$/;
  var LIVE_TAB = /^[0-9a-f]{16}$/;
  // The staff chat's hook (CW-1271, PLAN 4.6; set by the block "chat" when the page has the chat; null otherwise): this poll carries the chat.
  var chatOf = function () { return typeof chatHook === 'undefined' ? null : chatHook; };
  var liveStart = function (root) {
    var url = root.getAttribute('data-live') || '';
    var tab = root.getAttribute('data-live-tab') || '';
    var page = root.getAttribute('data-live-page') || '';
    var login = root.getAttribute('data-live-login') || '';
    var num = function (v) {
      var n = parseInt(v || '', 10);
      return isFinite(n) && n > 0 ? n : 0;
    };
    var aloneMs = num(root.getAttribute('data-live-ms'));
    var awayMs = num(root.getAttribute('data-live-away-ms'));
    var stopMs = num(root.getAttribute('data-live-stop-ms'));
    var maxMs = num(root.getAttribute('data-live-max-ms'));
    var slowMs = num(root.getAttribute('data-live-slow-ms'));
    var activeMs = num(root.getAttribute('data-live-active-ms'));
    var jitterMs = num(root.getAttribute('data-live-jitter-ms'));
    var sayMs = num(root.getAttribute('data-live-say-ms'));
    if (!LIVE_PATH.test(url) || url !== page + '/live' || !LIVE_PAGE.test(page) || !LIVE_TAB.test(tab) || !aloneMs || !awayMs || !stopMs || !maxMs || !slowMs
      || !activeMs || !sayMs || !window.fetch || !window.URLSearchParams) {
      return;
    }
    var form = root.tagName === 'FORM' ? root : null;
    var say = function (code) { return root.getAttribute('data-live-' + code) || ''; };
    // A word with its places (%s) filled in order: the parts are text, or elements put in their place (the chips).
    var fill = function (into, words, parts) {
      var bits = words.split('%s');
      each(bits, function (bit, i) {
        if (bit !== '') {
          into.appendChild(document.createTextNode(bit));
        }
        if (i < bits.length - 1 && i < parts.length) {
          var p = parts[i];
          into.appendChild(typeof p === 'string' || typeof p === 'number' ? document.createTextNode(String(p)) : p);
        }
      });
      return into;
    };
    var text = function (words, parts) {
      var bits = words.split('%s');
      var out = '';
      each(bits, function (bit, i) {
        out += bit + (i < bits.length - 1 && i < parts.length ? String(parts[i]) : '');
      });
      return out;
    };
    var make = function (tag, classes, words) {
      var el = document.createElement(tag);
      each(classes, function (c) { el.classList.add(c); });
      if (words !== undefined) {
        el.textContent = words;
      }
      return el;
    };
    var clean = function (el) {
      while (el.firstChild) {
        el.removeChild(el.firstChild);
      }
    };

    // The state of this page.
    var timer = null;
    var busy = false;
    var stopped = false;
    var paused = false;
    var left = false;
    var hiddenSent = false;
    var backoff = 0;
    var nextMs = aloneMs;
    var lastInput = Date.now();
    var lastReal = 0;
    var lastActive = 0;
    var inputSinceActive = false;
    var again = false;
    var ctl = null;
    var place = '';
    var typing = false;
    var people = [];
    var known = null;
    var queue = [];
    var lastSaid = 0;
    var note = null;
    var saver = null; // each box saved by itself (data-live-save): saving() below

    // The one timer: set again only after it fired or was cleared.
    var cancel = function () {
      if (timer !== null) {
        window.clearTimeout(timer);
        timer = null;
      }
    };
    var schedule = function (fn, ms) {
      cancel();
      timer = window.setTimeout(function () {
        timer = null;
        fn();
      }, Math.max(0, ms));
    };
    var hidden = function () { return document.visibilityState === 'hidden'; };
    var pageV = function () {
      if (saver && saver.on()) {
        return saver.v(); // saved box by box: the version the page shows (the form's own may wait for a line of mine behind it)
      }
      var input = form ? form.querySelector('input[type="hidden"][name="version"]') : null;
      return num(input ? input.value : root.getAttribute('data-live-v'));
    };
    var token = function () {
      var c = root.querySelector('input[name="csrf"]');
      return c ? c.value : '';
    };

    // The place of an element: a head box ("h:note") or a line's box ("7:qty"), else none.
    var placeOf = function (el) {
      if (!el || !el.closest || !root.contains(el)) {
        return '';
      }
      var box = el.closest('[data-live-box]');
      if (box) {
        var key = box.getAttribute('data-live-box') || '';
        return /^h:[a-z][a-z_]{0,21}$/.test(key) ? key : '';
      }
      var row = el.closest('tr[data-uid]');
      var cell = el.closest('[data-live-cell]');
      if (!row || !cell || !row.contains(cell)) {
        return '';
      }
      var uid = row.getAttribute('data-uid') || '';
      var field = cell.getAttribute('data-live-cell') || '';
      return /^[1-9][0-9]{0,9}$/.test(uid) && /^[a-z][a-z_]{0,23}$/.test(field) ? uid + ':' + field : '';
    };

    // What is drawn: the marks on the lines and the head (removed before each drawing), the chips, the note.
    var marked = [];
    var unmark = function () {
      each(marked, function (m) {
        m.el.classList.remove('live-row');
        m.el.classList.remove('live-at');
        for (var c = 1; c <= 8; c++) {
          m.el.classList.remove('who-c' + c);
        }
        if (m.tag && m.tag.parentNode) {
          m.tag.parentNode.removeChild(m.tag);
        }
      });
      marked = [];
    };
    var markBox = function (el, p) {
      for (var i = 0; i < marked.length; i++) {
        if (marked[i].el === el && marked[i].tag) {
          marked[i].tag.textContent = marked[i].tag.textContent + ', ' + p.name;
          return;
        }
      }
      el.classList.add('live-at');
      el.classList.add('who-c' + p.c);
      var tag = make('span', ['live-tag', 'who-c' + p.c], p.name);
      tag.setAttribute('aria-hidden', 'true');
      el.appendChild(tag);
      marked.push({ el: el, tag: tag });
    };
    var markRow = function (row, p) {
      for (var i = 0; i < marked.length; i++) {
        if (marked[i].el === row) {
          return;
        }
      }
      row.classList.add('live-row');
      row.classList.add('who-c' + p.c);
      marked.push({ el: row, tag: null });
    };
    var initials = function (name) {
      var out = '';
      each(name.split(/\s+/), function (w) {
        if (w !== '' && out.length < 2) {
          out += w.charAt(0).toUpperCase();
        }
      });
      return out;
    };
    var chip = function (p, alone) {
      var label = p.state === 'away' ? text(say('away'), [p.name]) : (!p.edits && !alone ? text(say('looks'), [p.name]) : p.name);
      var el = make('span', p.state === 'away' ? ['live-chip', 'who-c' + p.c, 'live-away'] : ['live-chip', 'who-c' + p.c]);
      var dot = make('span', ['live-dot']);
      dot.setAttribute('aria-hidden', 'true');
      el.appendChild(dot);
      el.appendChild(make('span', ['live-name'], label));
      var short = make('span', ['live-init'], initials(p.name));
      short.setAttribute('aria-hidden', 'true');
      el.appendChild(short);
      el.setAttribute('title', label);
      return el;
    };
    // Drawn again only when what it says changed (or the element is a new one, put in place by a save): a button keeps the cursor, a
    // screen reader is not told the same again.
    var drawn = function (el, key) {
      if (el.getAttribute('data-live-drawn') === key) {
        return true;
      }
      el.setAttribute('data-live-drawn', key);
      return false;
    };
    var drawWho = function () {
      var who = document.querySelector('[data-live-here] [data-live-who]');
      if (!who || drawn(who, stopped ? '' : JSON.stringify(people.map(function (p) { return [p.id, p.name, p.c, p.state, p.edits]; })))) {
        return;
      }
      clean(who);
      who.classList.remove('live-many');
      if (stopped || people.length === 0) {
        who.hidden = true;
        return;
      }
      var n = people.length;
      if (n === 1) {
        fill(who, say(people[0].edits || people[0].state === 'away' ? 'one' : 'looking'), [chip(people[0], true)]);
      } else if (n === 2) {
        fill(who, say('two'), [chip(people[0], false), chip(people[1], false)]);
      } else {
        who.classList.add('live-many');
        fill(who, say('many'), [n]);
        each(people, function (p) { who.appendChild(chip(p, false)); });
        if (n > 3) {
          var more = make('small', ['live-more'], text(say('more'), [n - 3]));
          more.setAttribute('aria-hidden', 'true');
          who.appendChild(more);
        }
      }
      who.hidden = false;
    };
    var drawMarks = function () {
      unmark();
      if (stopped) {
        return;
      }
      each(people, function (p) {
        if (p.state !== 'active' || p.field === null) {
          return;
        }
        if (p.field.indexOf('h:') === 0) {
          var box = root.querySelector('[data-live-box="' + p.field + '"]');
          if (box) {
            markBox(box, p);
          }
          return;
        }
        if (p.uid === null) {
          return;
        }
        var row = root.querySelector('tr[data-uid="' + p.uid + '"]');
        if (!row || row.hidden) {
          return;
        }
        markRow(row, p);
        var cell = row.querySelector('[data-live-cell="' + p.field + '"]') || row.querySelector('[data-live-cell]');
        if (cell) {
          markBox(cell, p);
        }
      });
    };
    var drawNote = function () {
      var el = document.querySelector('[data-live-here] [data-live-note]');
      if (!el || drawn(el, note ? note.key : '')) {
        return;
      }
      clean(el);
      if (!note) {
        el.hidden = true;
        return;
      }
      note.fill(el);
      el.hidden = false;
    };
    var draw = function () {
      drawWho();
      drawMarks();
      drawNote();
    };
    // Who came and who left: said by the polite region, one sentence at a time.
    var tell = function () {
      var now = {};
      each(people, function (p) { now[p.id] = p.name; });
      if (known !== null) {
        each(people, function (p) {
          if (!(p.id in known)) {
            queue.push(text(say('joined'), [p.name]));
          }
        });
        each(Object.keys(known), function (id) {
          if (!(id in now)) {
            queue.push(text(say('left'), [known[id]]));
          }
        });
      }
      known = now;
      while (queue.length > 3) {
        queue.shift();
      }
      var region = document.querySelector('[data-live-here] [data-live-say]');
      if (region && queue.length > 0 && Date.now() - lastSaid >= sayMs) {
        region.textContent = queue.shift();
        lastSaid = Date.now();
      }
    };

    // The notes: one at a time, drawn again when a save puts the head in place.
    var button = function (words, onPress) {
      var b = make('button', ['btn'], words);
      b.type = 'button';
      b.addEventListener('click', onPress);
      return b;
    };
    var link = function (words, href) {
      var a = make('a', [], words);
      a.setAttribute('href', href);
      return a;
    };
    var showIt = function (el, words) {
      el.appendChild(make('span', [], words));
      var b = button(say('show'), function (ev) {
        if (form && form.id && (form.hasAttribute('data-dirty') || form.querySelector('tbody > tr[data-kg-new]'))) {
          return;
        }
        ev.preventDefault();
        window.location.assign(page);
      });
      if (form && form.id) {
        b.type = 'submit';
        b.setAttribute('form', form.id);
        b.setAttribute('name', 'action');
        b.setAttribute('value', 'show');
      }
      el.appendChild(b);
    };

    // A change in words said by the polite region (one at a time, at its rate); a note of the save's own (Confirm, a lock, a choice).
    var told = function (words) {
      queue.push(words);
      tell();
    };
    var setNote = function (key, fill) {
      note = fill === null ? null : { key: key + ' ' + Date.now() + ' ' + Math.random(), fill: fill };
      drawNote();
    };
    var signedOut = function () {
      if (chatOf()) {
        chatOf().wipe(); // the staff chat goes with the session, asked on this poll or not (CW-1271, the final review's H4)
      }
      note = { key: 'out', fill: function (el) {
        el.appendChild(make('span', [], say('signed-out')));
        if (login.indexOf('/ui/login') === 0) {
          el.appendChild(link(say('sign-in'), login));
        }
      } };
      stop();
    };
    var meId = function () { return num(root.getAttribute('data-live-me')); };

    // The poll.
    var stop = function () {
      stopped = true;
      cancel();
      if (chatOf()) {
        chatOf().carry(false); // the staff chat polls by itself again (CW-1271, PLAN 4.6)
      }
      people = [];
      draw();
    };
    var bye = function () {
      if (!window.navigator || !window.navigator.sendBeacon) {
        return;
      }
      var body = new window.URLSearchParams();
      body.append('csrf', token());
      body.append('tab', tab);
      body.append('bye', '1');
      window.navigator.sendBeacon(url, body);
    };
    // The pace in force: the server's, never quicker than the slow one while away.
    var pace = function () {
      return Date.now() - lastInput >= awayMs ? Math.max(nextMs, aloneMs) : nextMs;
    };
    var next = function () {
      if (stopped || paused || left || busy) {
        return;
      }
      if (hidden()) {
        if (!hiddenSent) {
          send();
        }
        return;
      }
      if (again) {
        again = false;
        send();
        return;
      }
      var wait = pace();
      if (backoff > 0) {
        wait = Math.max(wait, backoff);
      } else if (jitterMs > 0) {
        wait += Math.round((Math.random() * 2 - 1) * jitterMs);
      }
      schedule(send, wait);
    };
    var pause = function () {
      paused = true;
      cancel();
      if (chatOf()) {
        chatOf().carry(false);
      }
      bye();
      people = [];
      known = null;
      note = { key: 'paused', fill: function (el) { el.appendChild(button(say('paused'), function () { resume(); })); } };
      draw();
    };
    var resume = function () {
      if (!paused || stopped) {
        return;
      }
      paused = false;
      lastInput = Date.now();
      note = null;
      draw();
      if (chatOf() && !hidden()) {
        chatOf().carry(true);
      }
      if (!busy) {
        send();
      }
    };
    var valid = function (raw) {
      var out = [];
      if (!Array.isArray(raw)) {
        return out;
      }
      each(raw, function (p) {
        if (!p || typeof p.name !== 'string' || typeof p.id !== 'number' || p.id < 1 || typeof p.c !== 'number' || p.c < 1 || p.c > 8 || Math.floor(p.c) !== p.c) {
          return;
        }
        var field = typeof p.field === 'string' && /^(h:[a-z][a-z_]{0,21}|[a-z][a-z_]{0,23})$/.test(p.field) ? p.field : null;
        var uid = typeof p.uid === 'number' && p.uid >= 1 && Math.floor(p.uid) === p.uid ? p.uid : null;
        out.push({ id: p.id, name: p.name, c: p.c, state: p.state === 'away' ? 'away' : 'active', edits: p.edits === true, uid: uid, field: field, typing: p.typing === true });
      });
      return out;
    };
    var answer = function (j, sentV) {
      if (!j || typeof j !== 'object') {
        throw new Error('answer');
      }
      if (j.mode === 'off') {
        if (saver && saver.on()) {
          saver.off(); // the Save button again before the page stops checking
        }
        note = null;
        stop();
        return;
      }
      if (saver && saver.on() && j.mode !== 'on') {
        saver.off(); // live.mode taken back to presence: the Save button again
      }
      if (j.status !== 'draft') {
        var by = typeof j.by === 'string' && j.by !== '' ? j.by : say('someone');
        var words = j.status === 'posted' ? text(say('confirmed'), [by, typeof j.number === 'string' ? j.number : ''])
          : (j.status === 'awaiting_approval' ? text(say('sent-ok'), [by]) : (j.status === 'cancelled' ? text(say('cancelled'), [by]) : ''));
        // Saved box by box: every box locked, and the page names my box that was not saved (the plan's section 5).
        var lost = saver && saver.on() ? saver.lock(null) : '';
        note = words === '' ? null : { key: 'done ' + words, fill: function (el) {
          el.appendChild(make('span', [], words + (lost === '' ? '' : ' ' + lost)));
          el.appendChild(link(say('open'), page));
        } };
        stop();
        return;
      }
      nextMs = typeof j.poll_ms === 'number' && j.poll_ms > 0 && j.poll_ms <= stopMs ? j.poll_ms : aloneMs;
      people = valid(j.here);
      tell();
      var v = pageV();
      if (saver && saver.on()) {
        if (typeof j.v === 'number') {
          saver.moved(j.v); // the draft moved: its fragment fetched and patched in (never the box I am typing in)
        }
      } else if (typeof j.v === 'number' && j.v > v && sentV === v && root.getAttribute('aria-busy') !== 'true') {
        var ch = j.changed && typeof j.changed === 'object' ? j.changed : null;
        if (ch && typeof ch.by === 'string' && typeof ch.at === 'string') {
          var said = ch.you === true ? text(say('saved-you'), [ch.at]) : text(say('saved'), [ch.by, ch.at]);
          note = { key: 'saved ' + said, fill: function (el) { showIt(el, said); } };
        }
      } else if (typeof j.v === 'number' && j.v <= v && !paused) {
        note = null;
      }
      draw();
    };
    var send = function () {
      cancel();
      if (stopped || paused || left || busy) {
        return;
      }
      var now = Date.now();
      if (now - lastInput >= stopMs) {
        pause();
        return;
      }
      var away = hidden() || now - lastInput >= awayMs;
      if (hidden()) {
        hiddenSent = true;
      }
      var body = new window.URLSearchParams();
      body.append('csrf', token());
      body.append('tab', tab);
      var sentV = pageV();
      body.append('v', String(sentV));
      body.append('focus', away ? '' : place);
      body.append('state', away ? 'away' : 'active');
      body.append('typing', !away && typing && place !== '' ? '1' : '0');
      // active=1: a real key or mouse since the last one said, and lately (a key from before the page was hidden is not the person now).
      var act = inputSinceActive && !hidden() && now - lastReal < activeMs * 2 && (lastActive === 0 || now - lastActive >= activeMs);
      if (act) {
        lastActive = now;
        inputSinceActive = false;
      }
      body.append('active', act ? '1' : '0');
      // The staff chat rides this poll when it is due (CW-1271, PLAN 4.6): its fields, and its answer handed back below.
      var chatAsk = chatOf() ? chatOf().due() : null;
      if (chatAsk) {
        body.append('chat', '1');
        each(chatAsk, function (kv) { body.append(kv[0], kv[1]); });
      }
      busy = true;
      ctl = window.AbortController ? new window.AbortController() : null;
      var mine = ctl;
      // A poll on its way too long is given up (the same one timer: no other is set while a poll is out).
      if (mine) {
        schedule(function () { mine.abort(); }, maxMs);
      }
      window.fetch(url, { credentials: 'same-origin', method: 'POST', headers: { Accept: 'application/json' }, body: body, redirect: 'manual', cache: 'no-store',
        signal: mine ? mine.signal : undefined })
        .then(function (r) {
          if (r.type === 'opaqueredirect' || r.redirected || Math.floor(r.status / 100) === 3 || r.status === 401) {
            return { out: true };
          }
          if (r.status === 200) {
            return r.json();
          }
          if (r.status === 400 || r.status === 403 || r.status === 404) {
            return { refused: true };
          }
          throw new Error('later');
        })
        .then(function (j) {
          busy = false;
          ctl = null;
          cancel();
          if (chatAsk && chatOf()) {
            chatOf().took(j && j.out !== true && j.refused !== true ? j.chat : null, !!(j && j.out === true));
          }
          if (j && j.refused === true && chatOf()) {
            chatOf().wipe(); // a 400, 403 or 404 of this poll: the staff chat goes too (H4)
          }
          if (stopped || left) {
            return;
          }
          if (j && j.out === true) {
            signedOut();
            return;
          }
          if (j && j.refused === true) {
            note = null;
            stop();
            return;
          }
          answer(j, sentV);
          if (stopped) {
            return;
          }
          backoff = Date.now() - now > slowMs ? Math.min(maxMs, Math.max(backoff * 2, pace() * 2)) : 0;
          next();
        })
        .catch(function () {
          busy = false;
          ctl = null;
          cancel();
          if (chatAsk && chatOf()) {
            chatOf().took(null, false);
          }
          if (stopped || left) {
            return;
          }
          if (saver) {
            saver.watch(); // a save out too long is given up even while the polls fail
          }
          backoff = Math.min(maxMs, backoff > 0 ? backoff * 2 : pace() * 2);
          next();
        });
    };

    // ---- Each box saved by itself (live.mode on, the live drafts plan step 4: 4.4, 4.5 and section 5; docs/decisions.md LS12) ----------------
    // Started on the paper's editor form when it carries data-live-save (the line's address), data-live-head, data-live-doc, data-live-confirm,
    // data-live-e (the newest line-by-line change the page shows) and data-live-retry-ms. The grid (docGrid, kb.liveGrid) hands over each
    // change (kb.live): a box left (Tab, Enter, the arrows, a click elsewhere), a line removed (x, Alt/Option+R, ticked Delete), a product
    // picked (a new line), a product changed in place, Undo (my own removed lines, put back by the server with a new id), a box filled by a
    // key. Here:
    //  - liveQueue: my saves, ONE on its way, in order; two waiting saves of figures of the same line become one (the version of the first: the
    //    version the line had at my first key in it; what was said last wins); a line's change of product is a save of its own, alone: after what
    //    was typed before it, and what is typed after it waits for its answer (changeOf()); my own new
    //    version is carried to the next save of that line; no answer: tried again after each
    //    of data-live-retry-ms (then the last again), the bar saying so (data-live-offline); every request is the same
    //    when sent twice (the server: a stored value is no change, an add and an undo carry their key, a line gone is removed once);
    //  - liveApply: the draft's own fragment (po_live: the answer of each save, or fetched when the poll says the draft moved) patched in: an
    //    answer older than what the page shows is not drawn; each line by its id: the same version is kept, another version replaces it,
    //    UNLESS I have typing not saved yet on it, a save of it on its way, or a choice open there (then my boxes stay and the line says who
    //    changed it); a line gone is taken out (or marked gone when I was typing in it); a new one is put in its place with a short flash in
    //    its author's colour; my new lines on their way stay; the head's boxes the same; the totals, the notes and the History card the
    //    server's; the names of the boxes follow their line's number (the whole form, without the script, is the server's); the cursor kept;
    //  - liveConflict: a refusal on its line or box (the server's words and buttons, live_conflict): "Keep Fazil's" / "Use mine", "Put it
    //    back with my change" / "Leave it removed", "Add 5 more" / "Leave it", "Remove it anyway" / "Keep it"; the cursor moves into it, Esc
    //    takes the safe one (data-live-safe); the line's other saves wait for it;
    //  - the bar: Save becomes the status (saving, all saved at 14:02, not saved yet: data-live-saving, -all-saved, -not-saved); Cmd/Ctrl+S saves
    //    the box the cursor is in;
    //    Confirm waits for my saves, is refused while a choice is open, says first when someone is typing, then sends the version the page
    //    shows (to data-live-confirm: changed since, the server says who changed which line);
    //  - the draft confirmed or cancelled by someone: every box locked, the page says who and which box of mine was not saved.
    // Every word is the page's; names go in as text; nothing is drawn from a string of markup; the fragment is read inert (fragment()).
    var saving = function () {
      var saveUrl = root.getAttribute('data-live-save') || '';
      var headUrl = root.getAttribute('data-live-head') || '';
      var docUrl = root.getAttribute('data-live-doc') || '';
      var confirmUrl = root.getAttribute('data-live-confirm') || '';
      var retries = (root.getAttribute('data-live-retry-ms') || '').split(' ').map(num).filter(function (n) { return n > 0; });
      if (!form || saveUrl !== page + '/live/line' || headUrl !== page + '/live/header' || docUrl !== page + '/live/doc' || confirmUrl !== page + '/approve'
        || retries.length === 0 || !kb.liveGrid || kb.liveGrid.form !== form) {
        return null;
      }
      var g = kb.liveGrid;
      var id = page.split('/').pop();
      var queue = [];
      var flying = null;
      var later = null; // the retry's one timer
      var tries = 0;
      var on = true;
      var locked = false;
      var shownE = num(root.getAttribute('data-live-e'));
      var docBusy = false;
      var docAgain = false;
      var wholeAfter = false; // the supplier changed: its whole save goes once my saves are done
      var lastAt = '';
      var removedLast = [];
      var localGone = []; // new lines taken out before their add went (Undo puts them back and adds them)
      var confirming = false;
      // A Confirm that waited for my saves goes no further: its words make way for "The order was not confirmed." (LS9)
      var halt = function () {
        if (confirming) {
          confirming = false;
          setNote('stopped', function (el) { el.appendChild(make('span', [], say('confirm-stopped'))); });
        }
      };
      var askedTyping = false;
      var cmdS = false;
      var seq = 0;
      var liveV = pageV(); // the version the page shows (the form's own version input moves only while no line of mine is behind it)
      var flyCtl = null;
      var flyingSince = 0;
      var docCtl = null;
      var docSince = 0;
      var draftLines = null; // the draft's lines as the newest fragment has them
      var key = function () {
        var out = '';
        var bytes = window.crypto && window.crypto.getRandomValues ? window.crypto.getRandomValues(new window.Uint8Array(8)) : null;
        for (var i = 0; i < 8; i++) {
          out += ('0' + ((bytes ? bytes[i] : Math.floor(Math.random() * 256)) & 255).toString(16)).slice(-2);
        }
        return out;
      };
      var rows = function () { return Array.prototype.slice.call(g.body.querySelectorAll('tr[data-kg-row]')); };
      var rowOf = function (uid) { return g.body.querySelector('tr[data-kg-row][data-uid="' + uid + '"]'); };
      var cells = function (tr) { return Array.prototype.slice.call(tr.querySelectorAll('input[data-kg-cell]')); };
      var was = function (el) { return el.getAttribute('data-live-was'); };
      var product = function (tr) {
        var si = tr.getAttribute('data-si') || '';
        return si !== '' ? { si: si } : { sku: tr.getAttribute('data-sku') || '', u: tr.getAttribute('data-u') || tr.getAttribute('data-kg-upp') || '1' };
      };
      // The product and pack a save names, to compare (data-live-on: what the draft held on the line as this page last knew it).
      var keyOf = function (f) { return f.si !== undefined ? 'si ' + f.si : 'sku ' + f.sku + ' x ' + String(f.u).replace(/^0+(?=[0-9])/, ''); };
      // A box holds typing not saved yet: its value is not the one last saved or drawn, or its save was refused (data-live-bad).
      var typed = function (el) { return was(el) !== null && (el.value !== was(el) || el.hasAttribute('data-live-bad')); };
      var keep = function (tr) {
        each(cells(tr), function (el) { el.setAttribute('data-live-was', el.value); });
        tr.setAttribute('data-live-on', keyOf(product(tr)));
      };
      var hasChoice = function (tr) { return !!tr && !!tr.nextSibling && tr.nextSibling.hasAttribute && tr.nextSibling.hasAttribute('data-live-choice-row'); };
      var pendingFor = function (tr) {
        return queue.concat(flying ? [flying] : []).some(function (it) { return it.tr === tr; });
      };
      var busyRow = function (tr) {
        if (tr.hasAttribute('data-live-take')) {
          return false; // "Keep theirs": the server's line, whatever the boxes hold
        }
        return cells(tr).some(typed) || pendingFor(tr) || hasChoice(tr) || tr.hasAttribute('data-live-hold') || tr.hasAttribute('data-kg-new');
      };
      var heads = function () { return Array.prototype.slice.call(form.querySelectorAll('input[data-live-field]')); };
      // The box of a field of a line's save (packs, price, items per pack).
      var cellFor = function (tr, name) {
        return tr ? tr.querySelector('input[data-kg-cell="' + ({ packs: 'qty', pack_price: 'price', price: 'price', upp: 'upp', units_per_pack: 'upp' }[name] || 'qty') + '"]') : null;
      };
      var sameTarget = function (a, b) { return (!!a.tr && a.tr === b.tr) || (!!a.el && a.el === b.el); };
      var choiceOpen = function () { return document.querySelector('[data-live-choice-row]') !== null; };
      var adding = function (tr) { return queue.concat(flying ? [flying] : []).some(function (x) { return x.op === 'add' && x.tr === tr; }); };
      // An add of this new line that went at least once (on its way, or waiting to be sent again after no answer): maybe on the draft already.
      var sentAdd = function (tr) { return queue.concat(flying ? [flying] : []).some(function (x) { return x.op === 'add' && x.tr === tr && (x === flying || !!x.read); }); };
      // Its box holds a newer figure that waits to be saved: the refusal of the older one is not about it.
      var newer = function (it, k) { return it.op === 'set' && queue.slice(queue.indexOf(it) + 1).some(function (q) { return q.tr === it.tr && q.op === 'set' && q.f[k] !== undefined; }); };
      // A save refused without a choice (a figure that is not one): every box it carried stays marked not saved, sent again when left.
      var markBad = function (it) {
        var boxes = it.el ? [it.el] : (it.op === 'add' && it.tr ? cells(it.tr) : Object.keys(it.f || {}).filter(function (k) { return !newer(it, k); }).map(function (k) { return cellFor(it.tr, k); }));
        each(boxes, function (el) {
          if (el && el.getAttribute('data-kg-cell') !== 'item') {
            el.setAttribute('data-live-bad', '1');
          }
        });
      };
      var statusEl = function () { return document.querySelector('[data-live-status]'); };
      var saveButton = function () { return document.querySelector('button[form="' + form.id + '"][name="action"][value="save"]'); };
      // The bar: Save hidden, the status in its place, in the page's words.
      var status = function (code, part) {
        var el = statusEl();
        var b = saveButton();
        if (!el) {
          return;
        }
        if (b) {
          b.hidden = on;
        }
        el.hidden = !on;
        el.textContent = code === '' ? '' : (part !== undefined ? text(say(code), [part]) : say(code));
        el.classList.toggle('live-unsaved', code === 'not-saved' || code === 'offline');
      };
      // Switched back to the Save button (off): never taken away here any more (the boxes' marks may not say what is stored: the form's own
      // guard again, sent or not; the Codex verify of 7491a84).
      var dirty = function () {
        var any = queue.length > 0 || flying !== null || rows().some(function (tr) { return cells(tr).some(typed) || hasChoice(tr) || tr.hasAttribute('data-live-take'); })
          || heads().some(function (h) { return h.value !== (h.getAttribute('data-live-base') || ''); });
        if (any) {
          form.setAttribute('data-dirty', '1');
        } else if (on) {
          form.removeAttribute('data-dirty');
        }
        return any;
      };
      var wentWith = []; // the lines as the whole save of another supplier took them, for the rows its answer draws (sinceThen)
      var idle = function () {
        if (wholeAfter && queue.length === 0 && !flying) {
          wholeAfter = false;
          wentWith = rows();
          each(wentWith, keep);
          g.save(null);
          return;
        }
        if (queue.length > 0 || flying) {
          status('saving');
        } else if (!dirty()) {
          status(cmdS ? 'box-saved' : (lastAt !== '' ? 'all-saved' : ''), lastAt);
          cmdS = false;
        }
      };

      // Another product on a line of the draft (or on its way there): one rule (docs/decisions.md LS12). The change is a save marked `product`
      // (product(), below) and goes ALONE: what was typed on the line before it is sent and answered first, the line's own add too (choosing());
      // what is typed after it belongs to the new product: it stays in its boxes (left() holds it) and goes once the change is saved, on the
      // version that save gave (answered()). The change refused, or a save before it refused or in conflict: refusedChange().
      var waiting = function () { return queue.concat.apply(queue, queue.map(function (q) { return q.sets || []; })); }; // (a removal keeps its line's: removed)
      var changeOf = function (tr) { return queue.concat(flying ? [flying] : []).filter(function (x) { return x.product && x.tr === tr; })[0] || null; };
      var waitingChange = function (tr) { return queue.filter(function (x) { return x.product && x.tr === tr && !x.went; })[0] || null; };
      // A line on its way out: fading or out of sight, its removal waiting or out. Nothing of it is sent any more (its removal keeps it: removed).
      var leaving = function (tr) {
        return tr.hidden || tr.hasAttribute('data-kg-gone') || queue.concat(flying ? [flying] : []).some(function (x) { return x.op === 'remove' && x.tr === tr && !x.parked; });
      };
      // Words on a line about what was not saved of it: until it is changed here again, whoever draws the line meanwhile (apply); said too.
      var words = function (tr, sentence) {
        if (sentence !== '') {
          tr.setAttribute('data-live-words', sentence);
          told(sentence);
          halt(); // looked at before anything is confirmed
        } else {
          tr.removeAttribute('data-live-words');
        }
        drawWords(tr);
      };
      var drawWords = function (tr) {
        var now = tr.getAttribute('data-live-words') || '';
        var el = tr.querySelector('[data-live-said]');
        var cell = tr.querySelector('th.c-item') || tr.querySelector('th') || tr.firstChild;
        if (el && now === '') {
          el.parentNode.removeChild(el);
        } else if (now !== '' && cell) {
          el = el || cell.appendChild(make('span', ['kg-msg', 'live-refused']));
          el.setAttribute('data-live-said', '');
          el.textContent = now;
        }
      };
      // The line as the draft holds it, by the newest fragment drawn; and drawn in place of mine (its saves waiting name the new row).
      var stored = function (tr) { return draftLines && uidOf(tr) ? draftLines.querySelector('tr[data-kg-row][data-uid="' + uidOf(tr) + '"]') : null; };
      var asStored = function (tr, node) {
        if (node) {
          apply(node);
        }
        tr.hidden = false;
        tr.removeAttribute('data-kg-gone');
        tr.removeAttribute('data-live-hold');
        var srow = stored(tr);
        var row = rowOf(uidOf(tr));
        if (row && row !== tr) { // drawn by that answer already
          each(waiting(), function (q) { q.tr = q.tr === tr ? row : q.tr; });
          return row;
        }
        if (!srow || !tr.parentNode) {
          tr.removeAttribute('data-live-at'); // no longer on the draft, or never drawn: the read asked for says
          tr.setAttribute('data-live-take', '1');
          tr.setAttribute('data-rev', '0');
          fetchDoc();
          return tr;
        }
        row = document.importNode(srow, true);
        keep(row);
        var cursor = tr.contains(document.activeElement) ? document.activeElement.getAttribute('data-kg-cell') : null;
        tr.setAttribute('data-live-drop', '1'); // (left(): nothing of it is sent any more)
        tr.parentNode.replaceChild(row, tr);
        g.wire(row);
        var box = cursor ? row.querySelector('input[data-kg-cell="' + cursor + '"]') || cells(row)[0] : null;
        if (box) {
          box.focus();
        }
        g.renumber();
        g.totals();
        each(waiting(), function (q) { q.tr = q.tr === tr ? row : q.tr; });
        drawMarks();
        dirty();
        return row;
      };
      // $it (the change itself, or a save of its line before it) was refused: the product chosen and what was typed after it are dropped, the line
      // is drawn as the draft holds it, and says so and why. A line never added goes back to the product its add named (it is not on the draft).
      var refusedChange = function (it, why, node) {
        var waits = queue.filter(function (q) { return q.product && q.tr === it.tr; });
        var chg = waits[waits.length - 1] || it; // the product the line shows
        var earlier = it.tr.getAttribute('data-live-words') || ''; // said since that product was chosen: still so
        queue = queue.filter(function (q) { return waits.indexOf(q) < 0; });
        halt();
        var row = it.tr;
        if (it.op === 'add') {
          g.show(row, chg.face);
          each(cells(row), function (el) {
            var sent = chg.sent[el.getAttribute('data-kg-cell')];
            el.setAttribute('data-live-was', sent === undefined || sent === null ? el.value : sent);
          });
          if (node) {
            apply(node);
          }
        } else {
          row = asStored(row, node);
        }
        words(row, (earlier !== '' ? earlier + ' ' : '') + text(say('not-changed'), [chg.name]) + (why !== '' ? ' ' + why : '') + (it.op === 'add' ? '' : ' ' + say('as-saved')));
        return { row: row, chg: chg };
      };
      // The whole line as the page shows it.
      var whole = function (tr) {
        var f = product(tr);
        each([['upp', 'u'], ['qty', 'packs'], ['price', 'price']], function (kv) {
          var box = tr.querySelector('input[data-kg-cell="' + kv[0] + '"]');
          if (box && (kv[1] !== 'u' || f.u !== undefined)) {
            f[kv[1]] = box.value.trim() || (kv[1] === 'price' ? '' : '0'); // (emptied: refused, never a pack of 1)
          }
        });
        return f;
      };
      // Items per pack typed on the line of $it, no price of mine: the price shown is still the one of the pack before. My whole line then goes as
      // that pack, and the one typed after it on its own: the server works its price out (SP8). That pack, else ''. $it: my newest change of
      // product, else my save asked about; $more: my saves taken with it.
      var packBefore = function (it, more) {
        var held = /^sku ([0-9]+) x ([0-9]+)$/.exec(it.product ? keyOf(it.f) : it.on || '');
        var upp = cellFor(it.tr, 'upp');
        var now = upp ? upp.value.trim().replace(/^0+/, '') : '';
        if (!held || held[1] !== it.tr.getAttribute('data-sku') || !/^[1-9][0-9]*$/.test(now) || now === held[2] || typed(cellFor(it.tr, 'price'))
          || (!it.product && [it].concat(more).some(function (q) { return q.f.price !== undefined; }))) {
          return '';
        }
        return held[2];
      };
      // "Use mine" on a line: my save goes on the version now ($rev). The draft holds the product and pack it was made on: each box I did not type in
      // takes the draft's value, one I typed in goes with it. Another product or pack: my whole line goes as my page shows it (never my price or
      // packs alone onto theirs), and what else of mine waited on the line with it.
      var useMine = function (it, rev) {
        var tr = it.tr;
        var s = stored(tr);
        var chg = queue.filter(function (q) { return q.product && q.tr === tr; })[0] || null; // chosen while the question was open
        var others = queue.filter(function (q) { return q.tr === tr && q.op === 'set' && !q.product; });
        var boxes = cells(tr).filter(function (el) { return el.getAttribute('data-kg-cell') !== 'item'; });
        var nameOf = function (el) { return { qty: 'packs', price: 'price', upp: 'upp' }[el.getAttribute('data-kg-cell')]; };
        var same = s ? keyOf(product(s)) === it.on : !it.cut; // (gone meanwhile: the server says so)
        queue = queue.filter(function (q) { return others.indexOf(q) < 0 && (same || q !== chg); });
        tr.setAttribute('data-live-at', String(rev));
        if (same && chg && it.product) {
          chg.rev = rev; // the product chosen since takes the place of the one asked about
          send();
          return;
        }
        if (same) {
          each(others, function (q) { each(Object.keys(q.f), function (k) { it.f[k] = q.f[k]; }); });
          each(boxes, function (el) {
            var name = nameOf(el);
            var chosen = it.product || chg !== null; // another product is shown: its pack and price stay as they are, what is typed for it goes after it
            var theirs = s ? s.querySelector('input[data-kg-cell="' + el.getAttribute('data-kg-cell') + '"]') : null;
            if (chosen && (name !== 'packs' || typed(el))) {
              return;
            }
            if (typed(el)) {
              it.f[name] = el.value.trim();
            } else if (it.f[name] !== undefined) {
              el.value = it.f[name];
            } else if (theirs) {
              el.value = theirs.value;
            }
            unmarkBad(el);
            el.setAttribute('data-live-was', el.value);
          });
        } else {
          if (it.cut && !chg) { // the row shows theirs (the product I had chosen on mine was dropped): mine again
            var lost = boxes.filter(typed).map(function (el) { return el.value; });
            each(others, function (q) { lost = q.on === it.on ? lost : lost.concat(Object.keys(q.f).map(function (k) { return q.f[k]; })); });
            var theirName = tr.getAttribute('data-name') || '';
            g.show(tr, it.cut);
            words(tr, lost.length > 0 ? text(say('typed-for'), [lost.join(', '), theirName]) : '');
          }
          var pack = packBefore(chg || it, others);
          it.f = whole(tr);
          it.product = true;
          it.name = tr.getAttribute('data-name') || '';
          each(cells(tr), function (el) {
            unmarkBad(el);
            el.setAttribute('data-live-was', el.value);
          });
          if (pack !== '') {
            it.f.u = pack;
            cellFor(tr, 'upp').setAttribute('data-live-was', pack); // (typed: it goes once this is saved)
          }
        }
        it.rev = rev;
        it.cut = null;
        g.totals();
        enqueue(it, true);
      };

      // liveQueue: enqueue (merging an unsent save of the same line or box), then send the first that may go.
      var unmarkBad = function (el) {
        if (el && el.hasAttribute('data-live-bad')) {
          el.removeAttribute('data-live-bad');
          el.removeAttribute('aria-invalid');
          if (el.nextSibling && el.nextSibling.classList && el.nextSibling.classList.contains('live-refused')) {
            el.parentNode.removeChild(el.nextSibling);
          }
        }
      };
      // $front: an older save sent again on the version now ("Use mine"): it goes under what was said since, never over it. Else $it is the newest
      // and goes onto the last one waiting (one that got no answer waits in front of a newer one). A product change is never made one with another.
      var enqueue = function (it, front) {
        if (locked || !on) {
          return;
        }
        if ((it.op === 'set' && !it.product) || it.op === 'header') {
          var same = queue.filter(function (q) { return q.op === it.op && q.tr === it.tr && q.field === it.field && !q.parked && !q.product; });
          if (same.length > 0) {
            var q = front ? same[0] : same[same.length - 1];
            each(Object.keys(it.f), function (k) {
              if (!front || q.f[k] === undefined) {
                q.f[k] = it.f[k];
              }
            });
            if (front) {
              each(same, function (w) {
                w.rev = it.rev;
                w.base = it.base;
              });
            }
            send();
            return;
          }
        }
        if (front) {
          queue.unshift(it);
        } else {
          queue.push(it);
        }
        status('saving');
        dirty();
        send();
      };
      var uidOf = function (tr) { return tr ? num(tr.getAttribute('data-uid')) : 0; };
      var send = function () {
        if (flying || locked || !on || later !== null) {
          return;
        }
        var it = null;
        var dropped = false;
        for (var i = 0; i < queue.length && !it; i++) {
          var q = queue[i];
          if (q.op === 'set' && !q.tr.parentNode && !rowOf(uidOf(q.tr)) && !adding(q.tr)) {
            queue.splice(i, 1); // its line is no longer on the page (taken out, or left removed): nothing to send or to ask, nothing waits for it
            i--;
            dropped = true;
            continue;
          }
          if (q.parked || queue.some(function (p) { return p.parked && sameTarget(p, q); }) || (q.tr && hasChoice(q.tr))) {
            continue; // a choice open on its line or box: that line's saves wait for it, the others go
          }
          if ((q.op === 'set' || q.op === 'remove') && !uidOf(q.tr)) {
            if (!adding(q.tr)) {
              queue.splice(i, 1); // a new line taken out before it was ever added: nothing to send
              i--;
            }
            continue; // its line is still being added: after the add's answer
          }
          it = q;
          queue.splice(i, 1);
        }
        if (!it) {
          idle();
          if (dropped && confirming && queue.length === 0) {
            confirmNow(); // what it waited for went with its line
          }
          return;
        }
        flying = it;
        it.went = true; // from now on it may be on the draft, whatever becomes of its answer
        var body = new window.URLSearchParams();
        body.append('csrf', token());
        body.append('tab', tab);
        body.append('since', String(shownE));
        var url = saveUrl;
        if (it.op === 'header') {
          url = headUrl;
          body.append('field', it.field);
          body.append('base', it.base);
          body.append('value', it.f.value);
        } else {
          body.append('op', it.op);
          if (it.op !== 'add') {
            body.append('uid', String(uidOf(it.tr) || it.uid || ''));
          }
          if (it.op === 'set' || it.op === 'remove') {
            // The version the page saw: the one my typing was based on, else the line's (a new line: the version its add gave it).
            var seenRow = rowOf(uidOf(it.tr)) || it.tr;
            it.sentRev = it.rev || num(it.tr.getAttribute('data-live-at')) || num(it.tr.getAttribute('data-rev')) || num(seenRow.getAttribute('data-rev'));
            body.append('rev', String(it.sentRev));
          }
          if (it.op === 'add' && it.tr && !it.read) {
            it.read = true; // read once: a retry sends what was sent (the server's key does it once), typing since is saved after it
            // A new line: what its boxes hold now (typed after it was picked, before it went).
            var qty = it.tr.querySelector('input[data-kg-cell="qty"]');
            var price = it.tr.querySelector('input[data-kg-cell="price"]');
            var upp = it.tr.querySelector('input[data-kg-cell="upp"]');
            it.f.packs = qty ? qty.value.trim() : (it.f.packs || '1');
            it.f.price = price ? price.value.trim() : (it.f.price || '');
            if (it.own === undefined) { // a price the person typed on it (answered: the line it is added to keeps its own)
              it.own = it.f.price !== '' && price.value !== it.tr.getAttribute('data-kg-offer-put') && !it.tr.hasAttribute('data-kg-copied');
            }
            if (upp && !(it.tr.getAttribute('data-si') || '')) {
              it.f.u = upp.value.trim() || '0'; // emptied: refused by the server (none sent would be a pack of 1 at another pack's price)
            }
            each(['si', 'sku'], function (k) {
              var v = it.tr.getAttribute('data-' + k) || '';
              if (v !== '' && it.f.si === undefined && it.f.sku === undefined) {
                it.f[k] = v;
              }
            });
            if (it.f.u === undefined && (it.tr.getAttribute('data-u') || '') !== '') {
              it.f.u = it.tr.getAttribute('data-u');
            }
            keep(it.tr); // every box's value as sent (items per pack too): typing after it is told apart
            if (it.pack) { // "Put it back": the pack its price is for, the one typed after it (packBefore)
              it.f.u = it.pack;
              upp.setAttribute('data-live-was', it.pack);
            }
            it.tr.setAttribute('data-live-on', keyOf(it.f));
          }
          each(Object.keys(it.f || {}), function (k) { body.append(k, String(it.f[k])); });
          if (it.after) {
            body.append('after', String(it.after));
          }
          if (it.key) {
            body.append('k', it.key);
          }
          if (it.more) {
            body.append('more', '1');
          }
        }
        status('saving');
        flyCtl = window.AbortController ? new window.AbortController() : null;
        flyingSince = Date.now();
        fragment(url, '[data-live-fragment]', body, flyCtl ? flyCtl.signal : undefined)
          .then(function (node) {
            flying = null;
            tries = 0;
            answered(it, node);
            send();
          })
          .catch(function (e) {
            flying = null;
            if (e && e.out) {
              tellPut(it, it.lost ? 'unsure' : 'off');
              out();
              return;
            }
            if (!on || locked) {
              return;
            }
            if (e && (e.status === 401 || e.status === 403) && chatOf()) {
              chatOf().wipe(); // the staff chat goes with the session (H4)
            }
            if (e && e.status >= 400 && e.status < 500) {
              // An answer that is no fragment (a request CW cannot take): never tried again; its boxes stay not saved.
              halt();
              if (it.product || (it.op === 'set' && changeOf(it.tr))) {
                refusedChange(it, '');
              } else {
                markBad(it);
              }
              tellPut(it, it.lost ? 'unsure' : 'refused');
              status('not-saved');
              dirty();
              send();
              return;
            }
            // No answer (no network, a server error): the same save again a little later (the server takes it twice as once).
            it.lost = true;
            queue.unshift(it);
            tries += 1;
            status(tries > 1 ? 'offline' : 'not-saved');
            var wait = retries[Math.min(tries - 1, retries.length - 1)];
            if (later !== null) {
              window.clearTimeout(later);
            }
            later = window.setTimeout(function () {
              later = null;
              send();
            }, wait);
          });
      };
      // A save or a fetch out longer than the poll's own limit (data-live-max-ms) is given up (then tried again): checked at each poll's
      // answer, so no timer of its own.
      // A line of Fetch items (kb.live.put): what became of it, told once.
      var tellPut = function (it, what, text) {
        var told = it.told;
        it.told = null;
        if (told) {
          told(what, text);
        }
      };
      var watchdog = function () {
        var now = Date.now();
        if (flying && flyCtl && now - flyingSince > maxMs) {
          flyCtl.abort();
        }
        if (docBusy && docCtl && now - docSince > maxMs) {
          docCtl.abort();
        }
      };
      window.addEventListener('online', function () {
        if (later !== null) {
          window.clearTimeout(later);
          later = null;
          send();
        }
      });
      var out = function () {
        on = false;
        locked = true;
        if (later !== null) {
          window.clearTimeout(later);
          later = null;
        }
        status('not-saved');
        signedOut();
        unheard();
      };
      // Saving stopped with a line of Fetch items on its way: nobody knows whether it was added, so it is never added again by itself.
      var unheard = function () {
        each(queue.concat(flying ? [flying] : []), function (it) { tellPut(it, it === flying || it.lost ? 'unsure' : 'off'); });
      };

      // The product and pack the draft holds on the line since my save $it: the row its answer drew, when that is the version my save gave it (an item
      // whose pack the supplier sells is that pack there), else $what it said. My saves of the line that wait were made on it too.
      var heldNow = function (it, node, uid, rev, what) {
        var srow = node.querySelector('[data-live-part="lines"] tr[data-uid="' + uid + '"]');
        var held = srow && rev > 0 && num(srow.getAttribute('data-rev')) === rev ? keyOf(product(srow)) : what;
        each(waiting(), function (q) { q.on = q.tr === it.tr && q.on === it.on ? held : q.on; });
        it.tr.setAttribute('data-live-on', held);
      };
      // An answer of my own save: what it did, a refusal on its line or box, then the draft as it is now.
      var answered = function (it, node) {
        if (!node || node.getAttribute('data-live-fragment') !== 'po:' + id) {
          throw new Error('draft');
        }
        if (!on || locked) {
          return; // switched back to the Save button, or locked: a late answer draws nothing
        }
        var done = node.getAttribute('data-op-status') || '';
        var clash = node.querySelector('[data-live-part="conflict"]');
        var code = clash ? clash.getAttribute('data-code') || '' : '';
        if (code === 'not_draft') {
          lock(clash, it); // before anything is drawn: my box not saved is named, never taken away
          tellPut(it, it.lost ? 'unsure' : 'locked'); // (sent before, its answer lost: it may have been added then)
          return;
        }
        if (code === 'live_off') {
          markBad(it); // not saved: kept as typed for the Save button
          off();
          tellPut(it, it.lost ? 'unsure' : 'off');
          return;
        }
        // A product chosen after this save, or this save's own: refused, it is dropped (refusedChange). My own change in conflict asks, as any save;
        // a line gone asks too ("Put it back with my change": the line as my page shows it).
        var chg = it.tr ? queue.filter(function (q) { return q.product && q.tr === it.tr; })[0] || null : null;
        var going = it.tr ? queue.filter(function (q) { return q.op === 'remove' && q.tr === it.tr && !q.parked; })[0] || null : null;
        if (clash && going && code !== 'line_gone' && (it.product || going.sets.some(function (q) { return q.product; }))) {
          going.sets = []; // taken out meanwhile: nothing to ask; put back, it is as the draft holds it
          going.unsaved = true;
          going.cut = true;
          apply(node);
          return;
        }
        if (clash && it.tr && code !== 'line_gone' && (chg || (it.product && code !== 'line_conflict'))) {
          var why = Array.prototype.map.call(clash.querySelectorAll('p'), function (p) { return p.textContent.replace(/\s+/g, ' ').trim(); })
            .filter(function (w) { return w !== ''; });
          var choices = clash.querySelectorAll('button[data-live-choice]').length > 0;
          var asks = choices && !it.product;
          var back = refusedChange(it, (choices ? why.slice(0, 1) : why).join(' '), node);
          if (asks || it.op === 'add') {
            it.tr = back.row;
            it.cut = it.op === 'set' ? back.chg.face : null; // my line as it was before that choice, if I use mine
            refused(it, clash);
          }
          return;
        }
        var theirs = clash && it.op === 'set' && !it.product && !going && code !== 'line_gone' && code !== 'line_conflict'
          ? node.querySelector('[data-live-part="lines"] tr[data-uid="' + uidOf(it.tr) + '"]') : null;
        if (theirs && keyOf(product(theirs)) !== it.on) {
          // Figures for a product no longer on the line, refused by the one a colleague put there (its pack has no other items per pack): not asked,
          // the line is drawn as it is stored and says what was not saved.
          var figures = [];
          var mine = queue.filter(function (q) { return q.tr === it.tr && q.op === 'set'; });
          each([it].concat(mine), function (q) { each(Object.keys(q.f), function (k) { figures.push(q.f[k]); }); });
          each(cells(it.tr), function (el) {
            if (el.getAttribute('data-kg-cell') !== 'item' && el.value !== was(el)) {
              figures.push(el.value);
            }
          });
          queue = queue.filter(function (q) { return mine.indexOf(q) < 0; });
          var before = it.tr.getAttribute('data-name') || '';
          halt();
          words(asStored(it.tr, node), text(say('typed-for'), [figures.join(', '), before]));
          return;
        }
        if (clash && it.tr) {
          it.tr.setAttribute('data-live-hold', '1'); // my values stay on the line while I choose
        }
        var carry = null;
        var instead = null; // a product chosen on a new line that was added to one already there
        if (done !== 'refused' && done !== '') {
          var uid = num(node.getAttribute('data-op-uid'));
          if ((it.op === 'add' || it.op === 'restore') && it.tr && uid) {
            var twins = rows().filter(function (r) { return r !== it.tr && uidOf(r) === uid; });
            it.tr.setAttribute('data-uid', String(uid)); // the line it became (later saves of this line name it, on the version the add gave it)
            it.tr.setAttribute('data-rev', String(num(node.getAttribute('data-op-rev')) || 0));
            if (it.op === 'add') {
              it.on = it.tr.getAttribute('data-live-on');
              heldNow(it, node, uid, num(node.getAttribute('data-op-rev')), it.on);
            }
            // Drawn by the server's row now (added to a line already there: that line). What was typed in it since it went is carried over to
            // the server's row and saved on the version the add gave that line (also when it was sent again: data-op-was says what the first
            // time did, data-op-rev the version it gave). On a line it was added to, the packs typed since go as the difference from the packs
            // sent (5 there, 1 added, 3 typed since: 7), never as that line's packs; the other boxes as typed (the Codex verify of be061fd, 1).
            var opWas = node.getAttribute('data-op-was') || done;
            var opRev = num(node.getAttribute('data-op-rev')) || 1;
            // Added to a line already there. A price typed before the add went: that line kept its own, so mine goes there as a save of its own too.
            // And while another product I chose there waits (or is asked about), that line keeps the packs it had: the ones added are this product's.
            var also = {};
            if (opWas === 'incremented') {
              var other = twins[0] ? changeOf(twins[0]) : null;
              if (other) {
                also.qty = { value: it.f.packs, sent: it.f.packs };
                other.f.packs = other.f.packs === undefined ? was(cellFor(twins[0], 'packs')) : other.f.packs;
              }
              if (it.own) {
                also.price = { value: it.f.price, sent: it.f.price };
              }
            }
            var given = function (since) { // what goes to that line: typed since the add went ($since), else what the add itself brought (also)
              var out = {};
              each(['upp', 'qty', 'price'], function (k) { if (since[k] || also[k]) { out[k] = since[k] || also[k]; } });
              return out;
            };
            if (chg && opWas === 'added' && !twins.some(busyRow)) {
              // Another product was chosen on it meanwhile: my row stays, it is that line now (as a saved line whose item changed), and shows the
              // product chosen; what was typed before the choice goes first, then the choice.
              each(twins, function (r) { r.parentNode.removeChild(r); });
              var srow = node.querySelector('[data-live-part="lines"] tr[data-uid="' + uid + '"]');
              it.tr.removeAttribute('data-kg-new');
              it.tr.setAttribute('data-kg-line', srow ? srow.getAttribute('data-kg-line') || '' : '');
              it.tr.setAttribute('data-live-at', String(opRev));
              g.swapped(it.tr);
              chg.rev = opRev;
              if (Object.keys(chg.before).length > 0) {
                var f = {};
                each(Object.keys(chg.before), function (k) { f[{ qty: 'packs', price: 'price', upp: 'upp' }[k]] = chg.before[k].value.trim(); });
                queue.splice(queue.indexOf(chg), 0, { op: 'set', tr: it.tr, f: f, rev: opRev, on: chg.on });
              }
            } else if (chg) {
              // Added to a line already there: that line is never replaced by the choice.
              queue = queue.filter(function (q) { return !(q.product && q.tr === it.tr); });
              instead = chg.name;
              var before_ = given(chg.before);
              carry = Object.keys(before_).length > 0 ? { uid: uid, rev: num(node.getAttribute('data-op-rev')), grew: opWas === 'incremented', boxes: before_,
                on: chg.on, name: chg.face.it.name } : null;
              it.tr.setAttribute('data-live-drop', '1');
            } else if (opWas === 'added' || opWas === 'incremented') {
              var boxes = {};
              each(cells(it.tr), function (el) {
                if (typed(el)) {
                  boxes[el.getAttribute('data-kg-cell')] = { value: el.value, sent: was(el) };
                }
              });
              boxes = given(boxes);
              if (Object.keys(boxes).length > 0) {
                carry = { uid: uid, rev: num(node.getAttribute('data-op-rev')), grew: opWas === 'incremented', boxes: boxes, on: it.tr.getAttribute('data-live-on'),
                  name: it.tr.getAttribute('data-name') || '' };
              }
            }
            if (!chg) {
              it.tr.setAttribute('data-live-drop', '1');
            }
          }
          var mineRev = num(node.getAttribute('data-op-rev'));
          if (it.op === 'set' && it.tr && done === 'saved' && mineRev > 0) {
            // The version this save itself wrote: my waiting saves of the line based on the version I sent move onto it (never onto a version
            // someone else wrote, nor after an unchanged answer: their change is then a choice, never overwritten).
            each(waiting(), function (q) {
              if (q.tr === it.tr && (q.op === 'set' || q.op === 'remove') && (q.rev || 0) === it.sentRev) {
                q.rev = mineRev;
              }
            });
            if (num(it.tr.getAttribute('data-live-at')) === it.sentRev) {
              it.tr.setAttribute('data-live-at', String(mineRev));
            }
          }
          if (it.op === 'set' && it.tr && (it.product || it.f.upp !== undefined)) {
            // The product and pack the draft holds on the line now, for my saves of it that wait.
            heldNow(it, node, uidOf(it.tr), mineRev, it.product ? keyOf(it.f) : String(it.on).replace(/ x [^ ]*$/, ' x ' + it.f.upp));
          }
          if (it.op === 'header' && it.el) {
            // The value this save stored (or found stored), never the fragment's (read later: maybe someone else's since).
            var now = node.hasAttribute('data-op-value') ? node.getAttribute('data-op-value') : it.f.value;
            it.el.setAttribute('data-live-base', now);
            each(queue, function (q) {
              if (q.op === 'header' && q.el === it.el && q.base === it.base) {
                q.base = now; // my own value is the base of my newer save of that box
              }
            });
          }
          if (it.charge && it.el && it.el.value === it.f.charge) {
            it.el.value = '';
          }
          if (it.op === 'remove') {
            it.tr.setAttribute('data-live-drop', '1'); // off the draft: off the page too, whatever its boxes hold
            queue = queue.filter(function (q) { return q.tr !== it.tr; });
            removedLast.push({ uid: it.uid || uidOf(it.tr), after: it.after || 0, unsaved: it.unsaved });
            if (it.undo) {
              enqueue({ op: 'restore', uid: it.uid || uidOf(it.tr), after: it.after || 0, f: {}, key: key(), unsaved: it.unsaved }); // Undo pressed while it went
            }
          }
          lastAt = node.getAttribute('data-at') || lastAt;
        }
        // The carried typing is put in before the page takes the draft's version: a line someone changed since my add keeps the whole form on
        // the version it had until that save is answered (the Codex verify of be061fd, 2).
        apply(node, carry === null ? null : function () { return carried(carry); });
        var there = done !== 'refused' ? rowOf(num(node.getAttribute('data-op-uid'))) : null;
        if (instead !== null) {
          halt(); // the line is not what I chose: looked at before anything is confirmed
          if (there) {
            words(there, (carry && carry.said ? carry.said + ' ' : '') + text(say('add-instead'), [there.getAttribute('data-kg-line') || '', instead]));
          }
        }
        if (it.op === 'restore' && it.unsaved && there) {
          words(there, say('back-as-saved'));
        }
        if (it.product && !clash && it.tr.parentNode && !changeOf(it.tr)) {
          each(cells(it.tr), function (el) { // typed for the product since: on the version its save gave (the box the cursor is in: when it is left)
            if (typed(el) && el.getAttribute('data-kg-cell') !== 'item' && el !== document.activeElement) {
              left(it.tr, el);
            }
          });
        }
        if (clash) {
          halt(); // a refusal stops a Confirm that waited for my saves: the person looks first
          if (it.told) { // a line of Fetch items: said in its list, no question here (docs/decisions.md RF12)
            tellPut(it, code === 'no_room' ? 'full' : 'refused', Array.prototype.map.call(clash.querySelectorAll('p'), function (p) { return p.textContent.replace(/\s+/g, ' ').trim(); }).join(' '));
          } else {
            refused(it, clash);
          }
        } else {
          tellPut(it, 'added');
        }
        if (confirming && queue.length === 0 && !flying) {
          confirmNow();
        }
      };

      // My typing on a new line since its add went (answered: carry), put on the line it became or was added to, and saved there on the version
      // that add gave the line (data-live-at). True when that line is no longer that version (someone changed it since): the whole form then
      // keeps the version it had and the line says who. No version known (an add recorded before the version was kept): saved on version 1,
      // which a line packs were added to never has (it is 2 or more), so the server refuses it as changed and the person chooses; never saved
      // on the line's version now, maybe someone else's (the Codex verify of 7491a84). A sum of packs below 1 (someone took packs off since) is
      // shown not saved, never sent as a removal.
      var carried = function (c) {
        var target = rows().filter(function (r) { return r.getAttribute('data-uid') === String(c.uid) && !r.hasAttribute('data-live-drop'); })[0];
        if (!target) {
          status('not-saved'); // the line is no longer on the draft (the History says who)
          return false;
        }
        each(rows(), function (r) {
          if (r !== target && r.getAttribute('data-uid') === String(c.uid) && r.hasAttribute('data-live-drop') && r.parentNode) {
            r.parentNode.removeChild(r); // an answer older than the page: my new line, already drawn as the server's row
          }
        });
        if (target.getAttribute('data-live-on') !== c.on || changeOf(target)) {
          // Another product or pack on it meanwhile, a colleague's or one I chose there (waiting, out or asked about): my figures are not for that one.
          c.said = text(say('typed-for'), [Object.keys(c.boxes).map(function (k) { return c.boxes[k].value; }).join(', '), c.name]);
          words(target, c.said);
          halt();
          return false;
        }
        // Based on the version the add gave the line, unless I was typing on that line already (that typing keeps the version it saw).
        if (!cells(target).some(typed)) {
          target.setAttribute('data-live-at', String(c.rev > 0 ? c.rev : 1));
        }
        var whole = function (s) { return /^[0-9]+$/.test((s || '').trim()) ? parseInt(s.trim(), 10) : null; };
        var full = [];
        each(Object.keys(c.boxes), function (cellName) {
          var box = target.querySelector('input[data-kg-cell="' + cellName + '"]');
          if (!box) {
            return;
          }
          var b = c.boxes[cellName];
          var value = b.value;
          var bad = false;
          if (c.grew && cellName === 'qty' && whole(b.value) !== null && whole(b.sent) !== null && whole(box.value) !== null) {
            var sum = whole(box.value) + whole(b.value) - whole(b.sent);
            value = String(sum);
            bad = sum < 1;
          }
          box.value = value;
          if (bad) {
            box.setAttribute('data-live-bad', '1');
          } else if (box !== document.activeElement) {
            full.push(box); // the box the cursor is in: saved when it is left
          }
        });
        each(full, function (box) { left(target, box); }); // (every box filled first: a price goes with the items per pack typed with it)
        var behindNow = (target.getAttribute('data-rev') || '') !== (target.getAttribute('data-live-at') || '');
        if (behindNow && c.rev > 0) {
          markRow(target, 'changed-by', target.getAttribute('data-by-name') || say('someone'));
        }
        dirty();
        return behindNow;
      };

      // liveApply: the draft's fragment patched into the page.
      var flashIn = function (tr, by) {
        var p = people.filter(function (x) { return String(x.id) === by; })[0];
        tr.classList.add('live-new');
        if (p) {
          tr.classList.add('who-c' + p.c);
        }
      };
      var renameRow = function (tr, no) {
        var old = tr.getAttribute('data-kg-line') || '';
        if (old === no || !/^[1-9][0-9]*$/.test(no)) {
          return;
        }
        tr.setAttribute('data-kg-line', no);
        each(tr.querySelectorAll('input[name], button[name="remove_line"]'), function (el) {
          if (el.tagName === 'BUTTON') {
            el.setAttribute('value', no);
          } else {
            el.name = el.name.replace(/^line_[0-9]+_/, 'line_' + no + '_');
          }
        });
      };
      // after (answered: my typing carried onto my new line's line) runs once the lines are in, before the version is taken; true: behind.
      var apply = function (node, after) {
        if (!on || locked) {
          return;
        }
        var v = num(node.getAttribute('data-v'));
        var vIn = form.querySelector('input[type="hidden"][name="version"]');
        if (v < liveV) {
          // Older than what the page shows: never drawn over it. My typing carried still goes to its line (drawn by the newer fragment); when
          // that line is behind it, the whole form takes this older version (its Save refused as changed, never over the newer change).
          if (after && after() && vIn) {
            vIn.value = String(Math.min(num(vIn.value), v));
          }
          return;
        }
        liveV = v;
        // A line or box of mine kept while someone else changed it: the whole form keeps the version it was drawn on (its Save is then refused,
        // never saved over their change).
        var behind = false;
        var e = num(node.getAttribute('data-e'));
        shownE = Math.max(shownE, e);
        root.setAttribute('data-live-e', String(shownE));
        var part = function (name) { return node.querySelector('[data-live-part="' + name + '"]'); };
        var lines = part('lines');
        var active = document.activeElement;
        var focusRow = active && active.closest ? active.closest('tr[data-kg-row]') : null;
        var focusCell = active && active.getAttribute ? active.getAttribute('data-kg-cell') : null;
        var refocus = null;
        if (lines) {
          draftLines = lines;
          var theirs = Array.prototype.slice.call(lines.querySelectorAll('tr[data-kg-row][data-uid]'));
          var want = [];
          var seen = {};
          each(theirs, function (srow) {
            var uid = srow.getAttribute('data-uid');
            seen[uid] = true;
            var dropped = false;
            each(rows(), function (r) {
              if (r.getAttribute('data-uid') === uid && r.hasAttribute('data-live-drop')) {
                if (r === focusRow) {
                  refocus = uid;
                }
                dropped = true;
                r.parentNode.removeChild(r); // my new line, now the server's own row
              }
            });
            var mine = rowOf(uid);
            if (mine && mine.hidden) {
              want.push(mine); // removed here, its removal on its way: stays out of sight
              return;
            }
            if (!mine) {
              var fresh = document.importNode(srow, true);
              keep(fresh);
              if (!dropped) {
                flashIn(fresh, srow.getAttribute('data-by') || '');
              }
              want.push(fresh);
              return;
            }
            renameRow(mine, srow.getAttribute('data-kg-line') || '');
            if (mine.getAttribute('data-rev') === srow.getAttribute('data-rev') && !mine.hasAttribute('data-live-gone')) {
              // The same version drawn: still behind when my typing there is based on an older one (typing carried onto a line someone changed
              // since my add, its save refused: the Codex verify of 7491a84).
              if (busyRow(mine) && (mine.getAttribute('data-live-at') || mine.getAttribute('data-rev') || '') !== (srow.getAttribute('data-rev') || '')) {
                behind = true;
              }
              want.push(mine);
              return;
            }
            var take = mine.hasAttribute('data-live-take');
            mine.removeAttribute('data-live-take');
            if (!take && busyRow(mine)) {
              // My typing, my save on its way or my choice: my boxes stay; the line says who changed it meanwhile.
              mine.setAttribute('data-live-server-rev', srow.getAttribute('data-rev') || '');
              // Behind: the server's version is not the one my typing is based on, nor the one my own saves wrote (another tab of the same
              // person is someone else here: the Codex re-check of c84b4bb).
              var base = mine.getAttribute('data-live-at') || mine.getAttribute('data-rev') || '';
              if (srow.getAttribute('data-rev') !== base) {
                behind = true;
                markRow(mine, 'changed-by', srow.getAttribute('data-by-name') || say('someone'));
              } else if (!changeOf(mine) && !mine.hasAttribute('data-live-hold') && keyOf(product(srow)) === mine.getAttribute('data-live-on')) {
                // My own save is in and only another box holds typing: the boxes I typed nothing in show what is stored (another pack has another price).
                // (Not in the answer that refuses a figure of mine: its box is marked after this.)
                each(cells(mine), function (el) {
                  var cell = el.getAttribute('data-kg-cell');
                  var name = { qty: 'packs', price: 'price', upp: 'upp' }[cell];
                  var box = name && !typed(el) ? srow.querySelector('input[data-kg-cell="' + cell + '"]') : null;
                  if (box && !queue.some(function (q) { return q.tr === mine && q.f[name] !== undefined; })) {
                    el.value = box.value;
                    el.setAttribute('data-live-was', box.value);
                  }
                });
              }
              want.push(mine);
              return;
            }
            var next = document.importNode(srow, true);
            keep(next);
            if (mine.getAttribute('data-live-words')) {
              next.setAttribute('data-live-words', mine.getAttribute('data-live-words'));
              drawWords(next);
            }
            mine.setAttribute('data-live-drop', '1');
            if (mine === focusRow) {
              refocus = uid;
            } else if ((srow.getAttribute('data-by') || '') !== String(meId())) {
              flashIn(next, srow.getAttribute('data-by') || '');
            }
            mine.parentNode.replaceChild(next, mine);
            want.push(next);
          });
          // Who removed a line, from the changes in words (data-name), else the page's word for someone.
          var removedBy = {};
          var ev = part('events');
          each(ev ? ev.querySelectorAll('li[data-op="remove"][data-uid]') : [], function (li) { removedBy[li.getAttribute('data-uid')] = li.getAttribute('data-name') || ''; });
          // Lines no longer there: gone (marked when I was typing in them); my new lines on their way stay, after the others.
          each(rows(), function (r) {
            var uid = r.getAttribute('data-uid');
            if (r.hasAttribute('data-live-drop') || (uid && !seen[uid] && !busyRow(r))) {
              if (r.parentNode && want.indexOf(r) < 0) {
                r.parentNode.removeChild(r);
              }
              return;
            }
            if (uid && !seen[uid]) {
              r.setAttribute('data-live-gone', '1');
              behind = true;
              markRow(r, 'removed-by', removedBy[uid] || say('someone'));
              // Its boxes stay (the cursor may be in one), out of the whole form; leaving a box sends it: the server's line_gone and its choice.
              each(r.querySelectorAll('input[name]'), function (el) {
                el.setAttribute('data-live-name', el.name);
                el.removeAttribute('name');
              });
              return;
            }
            if (!uid && want.indexOf(r) < 0) {
              want.push(r);
            }
          });
          // In the server's order, moving only the rows out of their place (a moved row with the cursor would lose it); a line's choice moves
          // with it; a line gone that I was typing in stays where it is.
          var choiceOf = function (r) {
            var n = r.nextSibling;
            return n && n.nodeType === 1 && n.hasAttribute('data-live-choice-row') ? n : null;
          };
          var at = g.body.firstChild;
          var skip = function () {
            while (at && at !== g.empty && !(at.nodeType === 1 && at.hasAttribute('data-kg-row') && !at.hasAttribute('data-live-gone'))) {
              at = at.nextSibling;
            }
          };
          each(want, function (r) {
            var c = choiceOf(r);
            skip();
            if (at === r) {
              at = c ? c.nextSibling : r.nextSibling;
              return;
            }
            g.body.insertBefore(r, at || g.empty);
            if (c) {
              g.body.insertBefore(c, at || g.empty);
            }
          });
          each(rows(), function (r) {
            if (!r.hasAttribute('data-kg-wired')) {
              g.wire(r);
            }
          });
          var count = form.querySelector('input[type="hidden"][name="line_count"]');
          if (count) {
            count.value = lines.getAttribute('data-count') || count.value;
          }
          g.renumber();
          g.totals();
          g.tick();
        }
        // The totals: the server's figures win over the page's own.
        var foot = part('foot');
        if (foot) {
          each(foot.querySelectorAll('[data-live-total]'), function (dd) {
            var k = dd.getAttribute('data-live-total');
            each(document.querySelectorAll('[data-kg-total="' + k + '"]'), function (mineTotal) {
              mineTotal.textContent = dd.textContent;
            });
          });
        }
        // The head: each box the server's value, unless I am typing in it; the supplier's address and terms.
        var head = part('header');
        if (head) {
          each(head.querySelectorAll('[data-live-field]'), function (h) {
            var box = form.querySelector('input[data-live-field="' + h.getAttribute('data-live-field') + '"]');
            if (!box) {
              return;
            }
            var mineTyping = box.value !== (box.getAttribute('data-live-base') || ''); // the cursor alone in it is no typing
            var queued = queue.some(function (q) { return q.el === box; }) || (flying && flying.el === box);
            if (!mineTyping && !queued && !box.hasAttribute('data-live-clash')) {
              box.value = h.value;
              box.setAttribute('data-live-base', h.value);
            } else if (box.getAttribute('data-live-base') !== h.value) {
              behind = true;
            }
          });
          // The supplier someone else chose (its lines moved to its packs: a whole save, KG30): the box says it, the product box asks it; never a
          // save of its own. A supplier of mine waiting to be saved stays.
          var sel = form.querySelector('select[data-po-supplier]');
          var sid = head.getAttribute('data-supplier') || '';
          if (sel && sid !== '' && sel.value !== sid && !wholeAfter) {
            sel.value = sid;
            var opt = sel.querySelector('option[value="' + sid + '"]');
            var shownBox = document.getElementById(sel.id + '-box');
            if (shownBox && opt) {
              shownBox.value = opt.getAttribute('data-name') || opt.textContent;
            }
            var from = form.querySelector('input[type="hidden"][name="prices_from"]');
            if (from) {
              from.value = sid; // the lines came with it: the prices the page shows are that supplier's
            }
            g.fetched(); // the list of Fetch items is for the supplier now
          }
          var party = head.querySelector('[data-live-party]');
          var mineParty = form.querySelector('[data-kg-swap-part="party"]');
          if (party && mineParty) {
            clean(mineParty);
            each(party.children, function (p) { mineParty.appendChild(document.importNode(p, true)); });
          }
          var terms = head.querySelector('[data-live-terms]');
          var mineTerms = form.querySelector('[data-kg-swap-part="terms"]');
          if (terms && mineTerms) {
            mineTerms.textContent = terms.textContent;
          }
        }
        var notes = part('notes');
        var mineNotes = document.querySelector('[data-live-notes]');
        if (notes && mineNotes) {
          clean(mineNotes);
          each(notes.children, function (c) { mineNotes.appendChild(document.importNode(c, true)); });
        }
        var hist = part('history');
        var mineHist = document.querySelector('section.po-history');
        var theirHist = hist ? hist.querySelector('section.po-history') : null;
        if (mineHist && theirHist) {
          var opened = Array.prototype.map.call(mineHist.querySelectorAll('details.live-fold'), function (d) { return d.open; });
          var copy = document.importNode(theirHist, true);
          each(copy.querySelectorAll('details.live-fold'), function (d, i) { d.open = !!opened[i]; });
          mineHist.parentNode.replaceChild(copy, mineHist);
        }
        var events = part('events');
        if (events) {
          each(events.querySelectorAll('li[data-id]'), function (li) { told(li.textContent); });
        }
        if (refocus !== null) {
          var back = rowOf(refocus);
          var box = back ? (back.querySelector('input[data-kg-cell="' + focusCell + '"]') || cells(back)[0]) : null;
          if (box) {
            box.focus();
          }
        }
        if (after && after()) {
          behind = true;
        }
        if (vIn && !behind) {
          vIn.value = String(v); // the whole form is what the server holds, with my own saves on their way: its version too
        }
        drawMarks();
        dirty();
      };
      var markRow = function (tr, code, name) {
        var m = tr.querySelector('[data-live-mark]');
        if (!m) {
          var cell = tr.querySelector('th.c-item') || tr.querySelector('th') || tr.firstChild;
          if (!cell) {
            return;
          }
          m = make('span', ['o-sub', 'live-mark']);
          m.setAttribute('data-live-mark', '');
          cell.appendChild(m);
        }
        m.textContent = text(say(code), [name]);
      };

      // liveConflict: the server's refusal under its line (or head box), its buttons wired; the cursor in it; Esc the safe one.
      var refused = function (it, clash) {
        var code = clash.getAttribute('data-code') || '';
        if (it.tr && !it.tr.parentNode && !it.tr.hasAttribute('data-live-drop')) {
          status('not-saved'); // its line is no longer on the page
          return;
        }
        var box = document.importNode(clash, true);
        box.removeAttribute('data-live-part');
        var choose = function (choice) {
          close();
          if (choice === 'mine') {
            it.parked = false;
            if (it.op === 'header') {
              it.base = box.getAttribute('data-theirs') || '';
              it.el.setAttribute('data-live-base', it.base);
              enqueue(it, true);
            } else {
              useMine(it, num(box.getAttribute('data-rev')));
            }
          } else if (choice === 'theirs' || choice === 'keep') {
            if (it.op === 'header') {
              it.el.value = box.getAttribute('data-theirs') || '';
              it.el.setAttribute('data-live-base', it.el.value);
            } else if (it.tr) {
              // Their line as it is now: my waiting saves of it go, the server's line is drawn in its place at once.
              queue = queue.filter(function (q) { return q.tr !== it.tr; });
              var back = asStored(it.tr);
              if (it.unsaved) {
                words(back, say('back-as-saved')); // its removal taken back: what waited on it went with that
              }
              fetchDoc();
            }
          } else if (choice === 'remove') {
            it.rev = num(box.getAttribute('data-rev'));
            it.parked = false;
            it.tr.hidden = true; // on its way out again
            it.unsaved = it.unsaved || cells(it.tr).some(typed) || queue.some(function (q) { return q.op === 'set' && q.tr === it.tr; });
            enqueue(it, true);
          } else if (choice === 'more') {
            it.more = true;
            it.parked = false;
            enqueue(it, true);
          } else if (choice === 'put_back') {
            var tr = it.tr;
            var vals = {};
            each(cells(tr), function (el) { vals[el.getAttribute('data-kg-cell')] = el.value.trim(); });
            var f = {};
            if ((tr.getAttribute('data-si') || '') !== '') {
              f.si = tr.getAttribute('data-si');
            } else {
              f.sku = tr.getAttribute('data-sku') || '';
              f.u = vals.upp !== undefined ? vals.upp || '0' : tr.getAttribute('data-kg-upp') || '1';
            }
            f.packs = vals.qty || '1';
            f.price = vals.price || '';
            var sets = queue.concat([it]).filter(function (q) { return q.tr === tr && q.op === 'set'; });
            var pack = packBefore(changeOf(tr) || it, sets);
            var own = typed(cellFor(tr, 'price')) || sets.some(function (q) { return !q.product && q.f.price !== undefined; }); // (else the price it had)
            tr.removeAttribute('data-uid');
            tr.setAttribute('data-kg-new', '');
            queue = queue.filter(function (q) { return q.tr !== tr; }); // the add says all the line holds: nothing more waits for the line gone
            enqueue({ op: 'add', tr: tr, f: f, key: key(), pack: pack, own: own }, true);
          } else if (choice === 'leave' && it.op === 'add' && changeOf(it.tr)) {
            queue = queue.filter(function (q) { return q.tr !== it.tr; }); // left as it is: my new line is another product since, added as that
            enqueue({ op: 'add', tr: it.tr, f: {}, key: key() });
          } else if (choice === 'leave') {
            queue = queue.filter(function (q) { return !it.tr || q.tr !== it.tr; }); // its other waiting saves go with it
            if (it.tr && it.tr.parentNode) {
              it.tr.parentNode.removeChild(it.tr);
              g.renumber();
              g.totals();
            }
          }
          dirty();
          send();
        };
        var row = null;
        var close = function () {
          queue = queue.filter(function (q) { return q !== it; });
          if (row && row.parentNode) {
            row.parentNode.removeChild(row);
          }
          if (it.tr) {
            it.tr.removeAttribute('data-live-hold');
          }
          if (it.el) {
            it.el.removeAttribute('data-live-clash');
          }
          if (it.tr) {
            it.tr.classList.remove('live-clash');
          }
        };
        var buttons = box.querySelectorAll('button[data-live-choice]');
        if (buttons.length === 0) {
          // A refusal without a choice: its words on the box, which keeps what was typed, marked not saved (sent again when it is left).
          var target = it.el || (it.tr ? (cellFor(it.tr, box.getAttribute('data-field') || '') || cells(it.tr)[0]) : null);
          var named = { pack_price: 'price', units_per_pack: 'upp' }[box.getAttribute('data-field')] || box.getAttribute('data-field') || '';
          var rest = {};
          if (it.op === 'set' && !it.product && it.f[named] !== undefined && !leaving(it.tr)) {
            each(Object.keys(it.f), function (k) {
              if (k !== named && !(named === 'upp' && k === 'price')) { // (the price is for the pack refused: it goes with the one that mends it)
                rest[k] = it.f[k]; // the other figures of that save are not at fault: they go again without it
                delete it.f[k];
              }
            });
          }
          if (it.tr) {
            it.tr.removeAttribute('data-live-hold');
          }
          var sentAs = named === 'packs' ? it.f.packs : named === 'upp' ? it.f.u : undefined;
          if (it.op === 'add' && it.tr && target && sentAs !== undefined && target !== document.activeElement && ['', String(sentAs)].indexOf(target.value.trim()) < 0) {
            left(it.tr, target); // a new line refused for packs or items per pack put right meanwhile: added again with what it holds now
            return;
          }
          markBad(it);
          if (target && !newer(it, named)) {
            var msg = make('span', ['kg-msg', 'live-refused'], box.textContent.replace(/\s+/g, ' ').trim());
            target.setAttribute('aria-invalid', 'true');
            target.setAttribute('data-live-bad', '1');
            if (target.nextSibling && target.nextSibling.classList && target.nextSibling.classList.contains('live-refused')) {
              target.parentNode.removeChild(target.nextSibling);
            }
            target.parentNode.insertBefore(msg, target.nextSibling);
          }
          if (Object.keys(rest).length > 0) {
            enqueue({ op: 'set', tr: it.tr, f: rest, rev: it.rev, on: it.on }, true);
          }
          status('not-saved');
          return;
        }
        if (it.tr && !it.tr.parentNode) {
          status('not-saved'); // a question that can be drawn nowhere is not asked, and nothing waits for it
          return;
        }
        it.parked = true;
        queue.unshift(it);
        // The line's other saves wait behind it (they would meet the same change).
        each(buttons, function (b) {
          b.addEventListener('click', function () { choose(b.getAttribute('data-live-choice')); });
        });
        box.addEventListener('keydown', function (ev) {
          if (ev.key === 'Escape') {
            ev.preventDefault();
            var safe = box.querySelector('button[data-live-safe]');
            choose(safe ? safe.getAttribute('data-live-choice') : 'theirs');
          }
        });
        if (it.op === 'header' && it.el) {
          it.el.setAttribute('data-live-clash', code);
          row = make('div', ['live-choice-box']);
          row.setAttribute('data-live-choice-row', '');
          row.appendChild(box);
          var holder = it.el.closest('dd, p') || it.el.parentNode;
          holder.parentNode.insertBefore(row, holder.nextSibling);
        } else if (!it.tr) {
          // An undo asked (no line on the page yet): under the chips, a choice like any other (Confirm waits for it).
          row = make('div', ['live-choice-box']);
          row.setAttribute('data-live-choice-row', '');
          row.appendChild(box);
          (document.querySelector('[data-live-here]') || form).appendChild(row);
        } else if (it.tr) {
          it.tr.classList.add('live-clash');
          it.tr.hidden = false;
          row = make('tr', ['live-choice-row']);
          row.setAttribute('data-live-choice-row', '');
          var td = make('td', []);
          td.setAttribute('colspan', String(Math.max(1, it.tr.children.length)));
          td.appendChild(box);
          row.appendChild(td);
          it.tr.parentNode.insertBefore(row, it.tr.nextSibling);
        }
        status('not-saved');
        var first = buttons[0];
        if (first) {
          first.focus();
        }
      };

      // The draft's fragment fetched when the poll says it moved (passive: GET, it marks no session seen).
      var fetchDoc = function () {
        if (docBusy || flying) {
          docAgain = true;
          return;
        }
        docBusy = true;
        docAgain = false;
        docCtl = window.AbortController ? new window.AbortController() : null;
        docSince = Date.now();
        fragment(docUrl + '?since=' + shownE + '&tab=' + tab, '[data-live-fragment]', undefined, docCtl ? docCtl.signal : undefined)
          .then(function (node) {
            docBusy = false;
            if (!on || locked) {
              return;
            }
            if (node.getAttribute('data-live-fragment') !== 'po:' + id) {
              return;
            }
            var clash = node.querySelector('[data-live-part="conflict"]');
            if (clash && clash.getAttribute('data-code') === 'live_off') {
              off();
              return;
            }
            if (clash && clash.getAttribute('data-code') === 'not_draft') {
              lock(clash);
              return;
            }
            if (!flying) {
              apply(node);
              send(); // (nothing waits: the bar says what is saved)
            }
            if (docAgain) {
              docAgain = false;
              fetchDoc();
            }
          })
          .catch(function (e) {
            docBusy = false;
            if (e && e.out) {
              out();
            }
          });
      };

      // Confirm: my saves first, never with a choice open, someone typing said first; then the version the page shows.
      var flushAll = function () {
        each(rows(), function (tr) {
          each(cells(tr), function (el) {
            if (el.getAttribute('data-kg-cell') !== 'item' && (typed(el) || (tr.hasAttribute('data-kg-new') && !tr.getAttribute('data-uid')))) {
              left(tr, el);
            }
          });
        });
        each(heads(), function (h) { headLeft(h); });
        var del = form.querySelector('input[data-kg-delivery]');
        if (del) {
          headLeft(del);
        }
      };
      var confirmNow = function () {
        if (g.chosen && !g.chosen()) {
          if (!confirming) {
            setNote('', null);
          }
          halt(); // words in an item box that are no chosen item, items per pack that are none: said there and at the top, nothing is confirmed (KG25)
          return;
        }
        confirming = false;
        flushAll(); // every box with typing not saved yet goes first, also what was typed while Confirm waited
        if (choiceOpen()) {
          setNote('confirm', function (el) { el.appendChild(make('span', [], say('confirm-first'))); });
          return;
        }
        if (queue.length > 0 || flying || wholeAfter || kb.busy) {
          confirming = true; // my saves first, the supplier's whole save too
          setNote('confirm', function (el) { el.appendChild(make('span', [], say('confirm-saving'))); });
          return;
        }
        var typist = people.filter(function (p) { return p.typing && p.state === 'active'; })[0];
        if (typist && !askedTyping) {
          var row = typist.uid !== null ? rowOf(typist.uid) : null;
          var no = row ? (row.querySelector('[data-kg-no]') || {}).textContent : '';
          var words = row ? text(say('typing-line'), [typist.name, (no || '').replace(/\D/g, '')]) : text(say('typing-head'), [typist.name]);
          setNote('typing', function (el) {
            el.appendChild(make('span', [], words));
            el.appendChild(button(say('confirm-anyway'), function () { askedTyping = true; setNote('', null); confirmNow(); })); // the same checks again
            el.appendChild(button(say('wait'), function () { setNote('', null); }));
          });
          return;
        }
        askedTyping = false;
        setNote('', null);
        var f = document.createElement('form');
        f.method = 'post';
        f.setAttribute('action', confirmUrl);
        f.hidden = true;
        var values = [['csrf', token()], ['version', String(pageV())], ['live', '1']];
        var free = document.querySelector('input[data-po-free]');
        if (free && free.checked) {
          values.push(['free', free.value]); // "These products are free": what the page's question was ticked for (docs/decisions.md SP10)
        }
        each(values, function (kv) {
          var i = document.createElement('input');
          i.type = 'hidden';
          i.name = kv[0];
          i.value = kv[1];
          f.appendChild(i);
        });
        document.body.appendChild(f);
        form.removeAttribute('data-dirty');
        f.submit();
      };
      var confirmIt = function () {
        askedTyping = false;
        confirmNow();
      };

      // The draft confirmed or cancelled by someone (the poll, or a save's 409 not_draft): every box locked, the page says who and which box
      // of mine was not saved.
      var lock = function (clash, it) {
        if (locked && !clash) {
          return '';
        }
        locked = true;
        var lost = it ? (it.el || (it.product ? cells(it.tr)[0] : (it.op === 'set' ? cellFor(it.tr, Object.keys(it.f || {})[0] || 'packs') : null))) : null;
        each(rows(), function (tr) {
          each(cells(tr), function (el) {
            if (!lost && (typed(el) || pendingFor(tr))) {
              lost = el;
            }
          });
        });
        each(heads(), function (h) {
          if (!lost && h.value !== (h.getAttribute('data-live-base') || '')) {
            lost = h;
          }
        });
        if (later !== null) {
          window.clearTimeout(later);
          later = null;
        }
        unheard();
        queue = [];
        each(form.querySelectorAll('input, select, textarea, button'), function (el) {
          if (el.type !== 'hidden') {
            el.disabled = true;
          }
        });
        each(document.querySelectorAll('button[form="' + form.id + '"]'), function (b) { b.disabled = true; }); // the bar's Save and Confirm too
        status('not-saved');
        form.removeAttribute('data-dirty');
        var lostText = !lost ? '' : text(say('last-box'), [lost.getAttribute('aria-label') || '', lost.value]);
        if (clash) {
          var words = Array.prototype.map.call(clash.querySelectorAll('p'), function (p) { return p.textContent.trim(); }).join(' ');
          setNote('locked', function (el) {
            el.appendChild(make('span', [], words + (lostText === '' ? '' : ' ' + lostText)));
            el.appendChild(link(say('open'), page));
          });
          stop();
        }
        return lostText;
      };
      var off = function (keep) {
        // live.mode taken back to presence: the Save button again (the form's names follow the lines: its whole save is right). keep: the form
        // holds what was not saved for certain (a whole save failed, or drawn again with what was typed: boxes the page cannot tell apart
        // from stored ones), so the leave guard and the words stay (the Codex verify of be061fd, 4 and 5).
        on = false;
        each(queue.concat(flying ? [flying] : []), markBad); // not saved: kept as typed for the whole form's Save
        unheard();
        queue = [];
        if (later !== null) {
          window.clearTimeout(later);
          later = null;
        }
        var el = statusEl();
        var b = saveButton();
        if (el) {
          el.hidden = true;
        }
        if (b) {
          b.hidden = false;
        }
        if (dirty() || keep === true) {
          form.setAttribute('data-dirty', '1');
          setNote('off', function (n) { n.appendChild(make('span', [], say('save-back'))); });
        } else {
          form.removeAttribute('data-dirty');
        }
      };
      // The box the cursor is in, saved now (Cmd/Ctrl+S, Confirm, Enter in a head box).
      var flushBox = function () {
        var a = document.activeElement;
        if (!a || !form.contains(a)) {
          return;
        }
        var tr = a.closest ? a.closest('tr[data-kg-row]') : null;
        if (tr && a.hasAttribute('data-kg-cell')) {
          left(tr, a);
        } else if (a.hasAttribute('data-live-field') || a.hasAttribute('data-kg-delivery')) {
          headLeft(a);
        }
      };
      var left = function (tr, el) {
        if (!on || locked || kb.busy || tr.hasAttribute('data-live-drop') || leaving(tr)) {
          return; // (a line drawn anew, or taken off: a browser says its box is left as it goes, and what was typed there is dealt with already;
          // the supplier's whole save out: sinceThen)
        }
        if (tr.hasAttribute('data-kg-new') && !tr.getAttribute('data-uid')) {
          if (!adding(tr)) {
            each(cells(tr), function (c) { c.removeAttribute('data-live-bad'); });
            enqueue({ op: 'add', tr: tr, f: {}, key: key() }); // its add refused before: added again with what it holds now
          }
          return; // a new line on its way sends what it holds when it goes; typing after it is carried over to its line
        }
        var name = { qty: 'packs', price: 'price', upp: 'upp' }[el.getAttribute('data-kg-cell') || ''];
        if (!name || !typed(el)) {
          return;
        }
        if (name === 'packs' && /^0+$/.test(el.value.trim())) {
          // 0 packs takes the line out, as without the script.
          kb.grid.removeAt(el);
          return;
        }
        if (changeOf(tr)) {
          return; // typed for a product not saved yet: held in its box until it is
        }
        var upp = cellFor(tr, 'upp');
        var pack = !upp || (g.check(tr) || []).indexOf(upp) < 0;
        if (name === 'price' && !pack) {
          return; // its items per pack is no whole number: a price for no pack is held, and goes with the pack once that is right
        }
        var f = {};
        each(name === 'upp' && pack ? ['upp', 'price'] : [name], function (k) {
          var box = cellFor(tr, k);
          if (box && typed(box)) {
            f[k] = box.value.trim();
            box.setAttribute('data-live-was', box.value);
            unmarkBad(box);
          }
        });
        enqueue({ op: 'set', tr: tr, f: f, rev: num(tr.getAttribute('data-live-at')) || num(tr.getAttribute('data-rev')), on: tr.getAttribute('data-live-on') });
      };
      var headLeft = function (el) {
        if (!on || locked || el.disabled) {
          return;
        }
        if (el.hasAttribute('data-kg-delivery')) {
          if (el.value.trim() !== '' && !queue.some(function (q) { return q.el === el; }) && !(flying && flying.el === el)) {
            enqueue({ op: 'add', el: el, charge: true, f: { charge: el.value.trim() }, key: key() });
          }
          return;
        }
        var base = el.getAttribute('data-live-base') || '';
        if (el.value !== base) {
          unmarkBad(el);
          enqueue({ op: 'header', el: el, field: el.getAttribute('data-live-field'), base: base, f: { value: el.value } });
        }
      };
      form.addEventListener('focusout', function (ev) {
        var t = ev.target;
        if (t && t.hasAttribute && (t.hasAttribute('data-live-field') || t.hasAttribute('data-kg-delivery'))) {
          headLeft(t);
        }
      });
      form.addEventListener('input', function (ev) {
        var t = ev.target;
        var tr = t && t.closest ? t.closest('tr[data-kg-row]') : null;
        if (tr && t.hasAttribute('data-kg-cell') && !tr.hasAttribute('data-live-at')) {
          tr.setAttribute('data-live-at', tr.getAttribute('data-rev') || ''); // the version this typing is based on
        }
        if (tr && tr.getAttribute('data-live-words')) {
          words(tr, '');
        }
        dirty();
      });
      // The form's buttons: Save (and Cmd/Ctrl+S, and Enter in a box) saves the box the cursor is in; Confirm as above; the others as before.
      form.addEventListener('submit', function (ev) {
        if (!on) {
          return; // the Save button again (also after the grid's whole save failed: kb.live.off, so its plain post goes as before)
        }
        var by = ev.submitter;
        var act = by ? by.getAttribute('value') || '' : '';
        if (by && by.getAttribute('name') === 'action' && act === 'approve') {
          ev.preventDefault();
          confirmIt();
          return;
        }
        if (!by || (by.getAttribute('name') === 'action' && (act === 'save' || act === 'add'))) {
          ev.preventDefault();
          cmdS = act === 'save';
          flushBox();
          idle();
        }
      }, true);
      // The supplier changed (its lines move to its packs, KG30): a whole save, after my saves.
      var supplier = form.querySelector('select[data-po-supplier]');
      if (supplier) {
        supplier.addEventListener('change', function () {
          if (!on || locked) {
            return;
          }
          wholeAfter = true;
          flushBox();
          if (queue.length === 0 && !flying) {
            idle();
          }
        });
      }
      // A whole save's answer put in place (the supplier changed): the head again (the status beside Save), the rows the server's.
      document.addEventListener('kg-swapped', function () {
        if (!on || locked) {
          return;
        }
        var before = wentWith;
        wentWith = [];
        if (!form.hasAttribute('data-live-save')) {
          // The whole save was refused and drawn again with what was typed (its boxes are not the stored values): the Save button again
          // (the Codex re-check of c84b4bb), the leave guard kept (the Codex verify of be061fd, 5).
          off(true);
          each(before, sinceThen);
          return;
        }
        each(rows(), keep);
        each(heads(), function (h) { h.setAttribute('data-live-base', h.value); });
        var vIn = form.querySelector('input[type="hidden"][name="version"]');
        liveV = Math.max(liveV, vIn ? num(vIn.value) : 0);
        status(lastAt !== '' ? 'all-saved' : '', lastAt);
        halt(); // the whole save of another supplier is in: its packs and prices are to be seen before Confirm is pressed again (KG30)
        each(before, sinceThen);
      });
      // A line as the supplier's whole save took it (tr), and the row its answer drew: what was put in it while that save was out is not saved, and is said;
      // else what was said of it before is said there still.
      var sinceThen = function (tr) {
        var row = uidOf(tr) ? rowOf(uidOf(tr)) : null;
        var since = cells(tr).filter(function (el) { return el.value !== was(el) && el.value.trim() !== ''; });
        var item = since.filter(function (el) { return el.getAttribute('data-kg-cell') === 'item'; }).map(function (el) { return el.value.trim(); });
        var figures = since.filter(function (el) { return el.getAttribute('data-kg-cell') !== 'item'; }).map(function (el) { return el.value.trim(); });
        var said = item.map(function (name) { return text(say('not-changed'), [name]); })
          .concat(figures.length > 0 ? [text(say('typed-for'), [figures.join(', '), item[0] || tr.getAttribute('data-name') || ''])] : []).join(' ');
        if (row && (said !== '' || tr.getAttribute('data-live-words'))) {
          words(row, said || tr.getAttribute('data-live-words'));
        }
        if (row && said !== '') {
          status('not-saved');
        }
      };

      // What the grid hands over.
      var choice = null; // the product being chosen on a line: what the line was before it (choosing, then product)
      var unsaid = ''; // ... and the words about a price that goes with the product before
      kb.live = {
        on: function (f) { return on && f === form; },
        locked: function () { return locked; },
        off: function (keep) { off(keep); }, // the grid's whole save failed or was refused as changed: the Save button again, first
        left: function (tr, el) { left(tr, el); },
        changed: function (tr) {
          if (tr.getAttribute('data-uid')) {
            each(cells(tr), function (el) {
              if (el.getAttribute('data-kg-cell') !== 'item' && typed(el)) {
                left(tr, el);
              }
            });
          } else {
            left(tr, cells(tr)[0]); // a new line refused before: added again with what it holds now
          }
        },
        added: function (tr) { enqueue({ op: 'add', tr: tr, f: {}, key: key() }); },
        // A line of Fetch items, as its list showed it (docs/decisions.md RF12): drawn when CW has it. told(what, words), once: added, refused, full (the page
        // holds no more), off (saving by itself stopped, it was not added), locked, unsure (no answer to know it by). Null: nothing was taken; else what
        // takes the line back, true when it was never sent (one that was, its answer lost too, may be on the order), and then nothing is told of it.
        put: function (f, told) {
          if (!on || locked) {
            return null;
          }
          var it = { op: 'add', f: f, key: key(), told: told };
          enqueue(it);
          return function () {
            if (it.went || queue.indexOf(it) < 0) {
              return false;
            }
            queue.splice(queue.indexOf(it), 1);
            if (later !== null) {
              status(tries > 1 ? 'offline' : 'not-saved'); // as before it: the saves in front of it wait for the network
            }
            dirty();
            return true;
          };
        },
        // Another product is about to be put in the line's boxes: what is typed there for the one it has goes first; the line's look is kept (its
        // add refused, or "Use mine" after all, shows it again).
        choosing: function (tr) {
          words(tr, '');
          // A price typed for a product that is not saved (waiting, or its line not added yet) goes with that product: said (product()).
          var price = cellFor(tr, 'price');
          var fresh = tr.hasAttribute('data-kg-new') && !tr.getAttribute('data-uid');
          var mine = price && (changeOf(tr) ? typed(price) : fresh && !sentAdd(tr) && price.value !== tr.getAttribute('data-kg-offer-put') && !tr.hasAttribute('data-kg-copied'));
          unsaid = mine && price.value.trim() !== '' ? text(say('typed-for'), [price.value.trim(), tr.getAttribute('data-name') || '']) : '';
          if (changeOf(tr)) {
            return; // what else the boxes hold stays with the line
          }
          choice = { tr: tr, face: g.face(tr), sent: {}, before: {}, on: tr.getAttribute('data-live-on') };
          each(cells(tr), function (el) {
            var cell = el.getAttribute('data-kg-cell');
            choice.sent[cell] = was(el);
            if (cell === 'item' || !typed(el)) {
              return;
            }
            if (!fresh) {
              if (!/^0+$/.test(el.value.trim())) { // (0 packs in a box a copy is put over: no removal)
                left(tr, el);
              }
            } else if (sentAdd(tr)) {
              choice.before[cell] = { value: el.value, sent: was(el) }; // since its add went: after that is answered
            }
          });
        },
        product: function (tr) {
          if (unsaid !== '') {
            words(tr, unsaid);
            unsaid = '';
          }
          var add = queue.concat(flying ? [flying] : []).filter(function (x) { return x.op === 'add' && x.tr === tr; })[0];
          if (tr.hasAttribute('data-kg-new') && !tr.getAttribute('data-uid') && (!add || !add.read)) {
            choice = null;
            if (add) {
              add.f = {}; // not sent yet: it goes with the product it holds now
            } else {
              left(tr, cells(tr)[0]); // refused before: added again with what it holds now
            }
            return;
          }
          var was_ = choice && choice.tr === tr ? choice : { before: {}, sent: {}, face: null, on: tr.getAttribute('data-live-on') };
          var it = waitingChange(tr);
          if (!it) {
            it = { op: 'set', product: true, tr: tr, rev: add ? 0 : num(tr.getAttribute('data-live-at')) || num(tr.getAttribute('data-rev')),
              on: was_.on, before: was_.before, sent: was_.sent, face: was_.face };
          }
          choice = null;
          it.f = priced(tr);
          it.name = tr.getAttribute('data-name') || '';
          if (!add && !tr.getAttribute('data-live-at')) {
            tr.setAttribute('data-live-at', tr.getAttribute('data-rev') || '');
          }
          if (queue.indexOf(it) < 0) {
            enqueue(it);
          }
        },
        // A line may be taken out unless it is a new line whose add went (on its way, or waiting to be sent again): it may be on the draft
        // already (its answer lost), so it waits for that answer (the Codex verify of be061fd, 3).
        removable: function (tr) { return !sentAdd(tr); },
        // Its items per pack wait to be saved, or are on their way, and no price since: the one in its box is for the pack before.
        oldPackPrice: function (tr, price) {
          var sets = (flying ? [flying] : []).concat(queue).filter(function (q) { return q.tr === tr && q.op === 'set'; });
          var last = -1;
          each(sets, function (q, n) { last = q.f.upp !== undefined ? n : last; });
          return last >= 0 && !typed(price) && !sets.slice(last).some(function (q) { return q.f.price !== undefined; });
        },
        removed: function (trs) {
          removedLast = [];
          each(trs, function (tr) {
            if (sentAdd(tr)) {
              return; // never handed over (removable); if it is, nothing is taken back before the add's answer
            }
            var unsent = queue.filter(function (q) { return q.op === 'add' && q.tr === tr; });
            if (unsent.length > 0) {
              queue = queue.filter(function (q) { return q.tr !== tr; }); // never sent: nothing to take back
              localGone.push({ tr: tr, add: unsent[0] }); // Undo puts it back here and adds it again: the same add, its key
              return;
            }
            var prev = tr.previousSibling;
            while (prev && (!prev.getAttribute || !prev.getAttribute('data-uid') || prev.hidden)) {
              prev = prev.previousSibling;
            }
            // Its waiting saves go with it: Undo before the removal is sent takes them up again; after it, the line comes back as it was stored,
            // and says so when more was on it (unsaved).
            var sets = queue.filter(function (q) { return q.tr === tr && q.op === 'set'; });
            queue = queue.filter(function (q) { return sets.indexOf(q) < 0; });
            var none = cellFor(tr, 'packs'); // holding 0: that took it out, it is no figure lost
            none = none && /^0+$/.test(none.value.trim()) ? none : null;
            enqueue({ op: 'remove', tr: tr, f: {}, uid: uidOf(tr), rev: num(tr.getAttribute('data-live-at')) || num(tr.getAttribute('data-rev')), after: prev ? uidOf(prev) : 0,
              sets: sets, unsaved: sets.length > 0 || cells(tr).some(function (el) { return el !== none && typed(el); }) });
          });
        },
        undo: function (trs) {
          var here = [];
          each(trs, function (tr) {
            var gone = localGone.filter(function (x) { return x.tr === tr; })[0];
            if (gone) {
              localGone = localGone.filter(function (x) { return x !== gone; });
              here.push(tr);
              gone.add.f = {}; // read again when it goes (what the line holds then)
              enqueue(gone.add); // a new line taken out before its add went: back, and added (never sent: its own key still)
              return;
            }
            var sentOne = queue.concat(flying ? [flying] : []).filter(function (q) { return q.op === 'remove' && q.tr === tr && q.went && !q.parked; })[0];
            if (sentOne) {
              sentOne.undo = true; // put back once its removal is done (sent, maybe done already: its answer lost)
              return;
            }
            var unsent = queue.filter(function (q) { return q.op === 'remove' && q.tr === tr && !q.parked; });
            if (unsent.length > 0) {
              queue = queue.filter(function (q) { return unsent.indexOf(q) < 0; }).concat(unsent[0].sets);
              if (unsent[0].cut) { // a save of it was refused meanwhile (answered): drawn as the draft holds it
                words(asStored(tr), say('back-as-saved'));
                return;
              }
              var packs = cellFor(tr, 'packs');
              if (packs && /^0+$/.test(packs.value.trim())) {
                packs.value = was(packs); // the 0 that took it out: back with the packs it had, else it would go again
              }
              here.push(tr);
              return;
            }
            var done = removedLast.filter(function (r) { return r.uid === uidOf(tr); })[0];
            if (done) {
              enqueue({ op: 'restore', uid: done.uid, after: done.after, f: {}, key: key(), unsaved: done.unsaved });
            }
          });
          dirty();
          send();
          return here;
        },
      };
      // A line's new product with the price its box holds now, an empty one too: the old product's price never stays (docs/decisions.md SP8). What
      // the boxes hold is said with it: typing in them from now on is told apart.
      var priced = function (tr) {
        var f = product(tr);
        var upp = tr.querySelector('input[data-kg-cell="upp"]');
        if (upp && f.u !== undefined) {
          upp.setAttribute('data-live-was', f.u); // (a supplier's pack has no such box)
        }
        var item = tr.querySelector('input[data-kg-cell="item"]');
        if (item) {
          item.setAttribute('data-live-was', item.value);
        }
        var price = tr.querySelector('input[data-kg-cell="price"]');
        if (price) {
          f.price = price.value.trim();
          price.setAttribute('data-live-was', price.value);
          unmarkBad(price);
        }
        return f;
      };
      each(rows(), keep);
      each(['expected_date', 'external_ref', 'note'], function (f) {
        var h = form.querySelector('input[name="' + f + '"]');
        if (h && !h.hasAttribute('data-live-field')) {
          h.setAttribute('data-live-field', f);
          h.setAttribute('data-live-base', h.value);
        }
      });
      status('');
      return {
        watch: function () { watchdog(); },
        moved: function (v) {
          watchdog();
          if ((v > liveV || rows().some(function (tr) { return tr.hasAttribute('data-live-take'); })) && !locked && on) {
            fetchDoc(); // (a line of mine to be drawn as stored whose re-read got no answer: read again)
          }
        },
        v: function () { return liveV; },
        lock: lock,
        off: off,
        on: function () { return on; },
      };
    };

    // The person: a real key or mouse (never one the script made) is what "active" means.
    var used = function (ev) {
      if (ev.isTrusted === false || stopped || left) {
        return;
      }
      var wasAway = Date.now() - lastInput >= awayMs;
      lastInput = Date.now();
      lastReal = lastInput;
      inputSinceActive = true;
      if (paused) {
        resume();
      } else if (wasAway && !busy && !hidden()) {
        send();
      }
    };
    each(['keydown', 'pointerdown', 'mousedown', 'touchstart', 'wheel'], function (type) {
      document.addEventListener(type, used, { capture: true, passive: true });
    });
    root.addEventListener('focusin', function (ev) {
      place = placeOf(ev.target);
      typing = false;
    });
    root.addEventListener('focusout', function () {
      place = '';
      typing = false;
    });
    root.addEventListener('input', function (ev) {
      if (place !== '' && placeOf(ev.target) === place) {
        typing = true;
      }
    });
    document.addEventListener('visibilitychange', function () {
      if (stopped || left) {
        return;
      }
      // Hidden: one away poll now (or, with a poll on its way, after its answer: next()), then none. Shown again: the person is back (for
      // away and paused only; active=1 still waits for a real key or mouse), one poll at once.
      hiddenSent = false;
      if (chatOf()) {
        chatOf().carry(!hidden() && !paused); // a hidden tab: live sends nothing, the chat polls itself at its hidden pace
      }
      if (!hidden()) {
        lastInput = Date.now();
        if (paused) {
          resume();
          return;
        }
        // A poll still out (the away one): the next goes right after its answer.
        again = busy;
      }
      if (!busy && !paused) {
        send();
      }
    });
    window.addEventListener('pagehide', function () {
      if (stopped || left) {
        return;
      }
      left = true;
      cancel();
      if (chatOf()) {
        chatOf().carry(false);
      }
      if (ctl) {
        ctl.abort();
      }
      if (!paused) {
        bye();
      }
    });
    window.addEventListener('pageshow', function (ev) {
      if (!ev.persisted || !left || stopped) {
        return;
      }
      left = false;
      known = null;
      if (chatOf() && !paused) {
        chatOf().carry(true);
      }
      if (!paused && !busy) {
        send();
      }
    });
    window.addEventListener('online', function () {
      if (backoff > 0 && !busy && !stopped && !paused && !left && !hidden()) {
        backoff = 0;
        send();
      }
    });
    // A save without leaving the page puts the head, the lines and the chips in place again: the marks and the chips drawn again at once.
    document.addEventListener('kg-swapped', draw);
    // The box the cursor is in already (a new order's first save puts it back before this starts: the Codex re-check, LOW).
    place = placeOf(document.activeElement);
    if (form && form.hasAttribute('data-live-save')) {
      saver = saving();
    }
    schedule(send, jitterMs > 0 ? Math.round(Math.random() * jitterMs) : 0);
    if (chatOf() && !hidden()) {
      chatOf().carry(true); // this poll carries the staff chat from now on (CW-1271, PLAN 4.6)
    }
  };
  // Started once: on the page drawn, or when a new order's first save without leaving the page made it a draft (swapIn takes the draft's
  // data-live* onto the form, then says kg-swapped).
  var liveOn = false;
  var liveFind = function () {
    var root = liveOn ? null : document.querySelector('[data-live]');
    if (root) {
      liveOn = true;
      liveStart(root);
    }
  };
  liveFind();
  document.addEventListener('kg-swapped', liveFind);
  // (live ends here)

  // An expense's total as it is typed (CW-1150; docs/decisions.md EX4): the amount without VAT + the VAT, in pounds and pence, in the form's
  // <output data-expense-total>; "-" while either is not an amount; with "This is a credit note" ticked, as minus (EX37). Whole pence only (no
  // float sums); CW works the total out again on save.
  // The total with VAT (EX65; the owner, 25 Nov 2026: "When I type in price including VAT, why the non-VAT is not automatically calculated
  // and shown?"): typing the invoice's total (input[data-expense-gross]) fills "Amount without VAT" and "VAT" by the VAT choice (vat_way):
  // "Includes" the rate (data-vat-bp, basis points): without VAT = total x 10000 / (10000 + rate) to the penny, half up, in whole pence
  // (ExpenseMoney::netOfTotal, the same sum), VAT = the rest, so the two always add up to the total; "No VAT": without VAT = the total, VAT
  // 0; "Different VAT": the VAT stays as typed, without VAT = the total - VAT.
  //  - The total leads once the person has typed something in it (or sent it back: data-expense-anchor), whether it reads as an amount or
  //    not (a total not read is never written over: Codex's final review, H2); until then (an empty Add form; an expense's Change, whose page
  //    leaves the box empty) typing the amount or the VAT works the old way and the total box shows their sum.
  //  - A box typed by hand is never overwritten: while the total leads the other box follows the total; a box typed by hand, before or
  //    after the total, shows "Different VAT" (M1); with both typed by hand neither moves and the line under them says when they do not add
  //    up. Which boxes were typed by hand goes with the form (input[name="hand"]: net, vat; and sum when the total box holds the sum this
  //    script wrote, not the person's figure) and comes back with a refusal (H1), so a total the person typed leads again and a sum does not.
  //    Pressing "Includes" or "No VAT" (again) works both out afresh.
  //  - One money rule with the server (ExpenseMoney::pence; L1): spaces, tabs and the no-break spaces around, an optional £, pounds (with
  //    thousands commas, or up to 8 figures) and pence; at most a box's worth, a total two boxes' worth (M2); anything else is not an amount.
  //  - A total still being typed - an amount and its point ("8.", whose lowest end is within two boxes' worth) or the £ alone - says nothing
  //    and leaves the boxes as they are ("8.4" is an amount already: 840p, 7.00 + 1.40 at 20%); one that cannot become an amount ("8,47": a
  //    comma for the pence; "8,": a thousands group of fewer than three figures; three decimals; a letter; "20,000,000." above two boxes'
  //    worth) says so under the boxes and empties the boxes this script filled from the total, never one typed by hand, so no split of an
  //    old total is shown (CW-1176, the lead's browser test of 27dea71; Codex's final of 332aba7). Which boxes it filled goes with the form
  //    in "hand" too (fnet, fvat), so a refused form empties them as well; the server refuses all of these on save, as before.
  // Values set here raise no input event, so only the person's own typing marks a box. CW saves the two boxes as they are; the server
  // refuses a total that is not their sum.
  each(document.querySelectorAll('form.expense-form'), function (form) {
    var out = form.querySelector('output[data-expense-total]');
    var boxes = form.querySelectorAll('input[data-expense-sum]');
    var credit = form.querySelector('input[data-expense-credit]');
    if (!out || boxes.length !== 2) {
      return;
    }
    var netBox = boxes[0];
    var vatBox = boxes[1];
    var gross = form.querySelector('input[data-expense-gross]');
    var ways = form.querySelectorAll('input[name="vat_way"]');
    var warn = form.querySelector('[data-expense-adds-up]');
    var handBox = form.querySelector('input[name="hand"]');
    var bp = parseInt(form.getAttribute('data-vat-bp') || '', 10);
    var MAX = 999999999;
    var MAX_TOTAL = 1999999998;
    var hand = { net: false, vat: false };
    var filled = { net: false, vat: false };
    var led = false;
    var summed = false;
    var pence = function (v, max) {
      var m = /^[ \t\u00A0\u202F\u2007]*£?[ \t\u00A0\u202F\u2007]*(\d{1,3}(?:,\d{3}){1,2}|\d{1,8})(?:\.(\d{1,2}))?[ \t\u00A0\u202F\u2007]*$/.exec(v);
      var p = m ? parseInt(m[1].replace(/,/g, ''), 10) * 100 + parseInt(((m[2] || '') + '00').slice(0, 2), 10) : null;
      return p !== null && p <= (max || MAX) ? p : null;
    };
    var blank = function (v) {
      return /^[ \t\u00A0\u202F\u2007]*$/.test(v);
    };
    var typing = function (v) {
      var m = /^[ \t\u00A0\u202F\u2007]*£?[ \t\u00A0\u202F\u2007]*((\d{1,3}(?:,\d{3}){1,2}|\d{1,8})\.)?[ \t\u00A0\u202F\u2007]*$/.exec(v);
      return !!m && (!m[1] || pence(v.replace(/\.(?=[ \t\u00A0\u202F\u2007]*$)/, ''), MAX_TOTAL) !== null);
    };
    var total = function () {
      return gross ? pence(gross.value, MAX_TOTAL) : null;
    };
    var money = function (p) {
      return '£' + String(Math.floor(p / 100)).replace(/\B(?=(\d{3})+(?!\d))/g, ',') + '.' + ('0' + (p % 100)).slice(-2);
    };
    var plain = function (p) {
      return Math.floor(p / 100) + '.' + ('0' + (p % 100)).slice(-2);
    };
    var way = function () {
      var w = 'inc';
      each(ways, function (r) {
        if (r.checked) {
          w = r.value;
        }
      });
      return w;
    };
    var setWay = function (v) {
      each(ways, function (r) { r.checked = r.value === v; });
    };
    // The choice two amounts make, as the server reads a saved expense (ExpensesController::wayOf): VAT 0 is No VAT, the rate's split of
    // their sum is Includes, anything else Different.
    var splitWay = function (a, b) {
      return b === 0 ? 'none' : (a === Math.floor((2 * (a + b) * 10000 + (10000 + bp)) / (2 * (10000 + bp))) ? 'inc' : 'other');
    };
    var keepHand = function () {
      if (handBox) {
        handBox.value = (hand.net ? 'net ' : '') + (hand.vat ? 'vat ' : '') + (summed ? 'sum ' : '') + (filled.net ? 'fnet ' : '') + (filled.vat ? 'fvat' : '');
      }
    };
    var show = function () {
      var a = pence(netBox.value);
      var b = pence(vatBox.value);
      var t = total();
      if (warn) {
        // A total that is not an amount ("8,47", "8.475") is said so, never written over (Fable's L2); one that is, when the boxes disagree.
        warn.textContent = gross && t === null && !blank(gross.value) && !typing(gross.value) ? (warn.getAttribute('data-words-bad') || '')
          : t !== null && a !== null && b !== null && a + b !== t
            ? (warn.getAttribute('data-words') || '%s / %s').replace('%s', money(a + b)).replace('%s', money(t)) : '';
      }
      if (a === null || b === null) {
        out.textContent = '-';
        return;
      }
      out.textContent = (credit && credit.checked && a + b > 0 ? '-' : '') + money(a + b);
    };
    // The boxes this script filled from the total, emptied when the total cannot become an amount (a box typed by hand stays).
    var unfill = function () {
      if (filled.net && !hand.net) {
        netBox.value = '';
        filled.net = false;
      }
      if (filled.vat && !hand.vat) {
        vatBox.value = '';
        filled.vat = false;
      }
      keepHand();
    };
    // The two boxes from the total, by the VAT choice; a box typed by hand stays as it is and shows "Different VAT".
    var fill = function () {
      var t = total();
      if (t === null || isNaN(bp)) {
        if (gross && t === null && !typing(gross.value)) {
          unfill();
        }
        show();
        return;
      }
      var n = pence(netBox.value);
      var v = pence(vatBox.value);
      if (hand.net && hand.vat) {
        if (n !== null && v !== null) {
          setWay(splitWay(n, v));
        }
        show();
        return;
      }
      if (hand.net || hand.vat) {
        setWay('other');
      }
      if (hand.net) {
        if (n !== null && n <= t) {
          vatBox.value = plain(t - n);
          filled.vat = true;
        }
      } else if (hand.vat || way() === 'other') {
        if (v !== null && v < t) {
          netBox.value = plain(t - v);
          filled.net = true;
        }
      } else if (way() === 'none') {
        netBox.value = plain(t);
        vatBox.value = plain(0);
        filled.net = true;
        filled.vat = true;
      } else {
        var net = Math.floor((2 * t * 10000 + (10000 + bp)) / (2 * (10000 + bp)));
        netBox.value = plain(net);
        vatBox.value = plain(t - net);
        filled.net = true;
        filled.vat = true;
      }
      keepHand();
      show();
    };
    var byHand = function (which) {
      return function () {
        hand[which] = true;
        filled[which] = false;
        keepHand();
        if (led) {
          fill();
          return;
        }
        // The old way: the total box shows the two boxes' sum, written only into an empty box or over the sum written here before
        // (Fable's L2); the VAT choice says what the two are, as the server's reading of a saved expense does (wayOf: VAT 0 is No VAT, the
        // rate's split is Includes, anything else Different; Fable's L1), so "Includes 20% VAT" never shows over a split that is not 20%.
        var a = pence(netBox.value);
        var b = pence(vatBox.value);
        if (gross && a !== null && b !== null && (summed || blank(gross.value))) {
          gross.value = plain(a + b);
          summed = true;
          keepHand();
        }
        if (a !== null && b !== null && !isNaN(bp)) {
          setWay(splitWay(a, b));
        }
        show();
      };
    };
    if (handBox) {
      hand.net = /\bnet\b/.test(handBox.value);
      hand.vat = /\bvat\b/.test(handBox.value);
      summed = /\bsum\b/.test(handBox.value);
      filled.net = /\bfnet\b/.test(handBox.value);
      filled.vat = /\bfvat\b/.test(handBox.value);
    }
    netBox.addEventListener('input', byHand('net'));
    vatBox.addEventListener('input', byHand('vat'));
    if (gross) {
      led = gross.hasAttribute('data-expense-anchor') && blank(gross.value) === false;
      gross.addEventListener('input', function () {
        led = blank(gross.value) === false;
        summed = false;
        keepHand();
        fill();
      });
    }
    // A press (mouse, touch, a label, Space) on a choice, even the one picked already (click), or a choice moved to by the arrow keys
    // (change): the total leads from then on; "Includes" or "No VAT" works both boxes out afresh from it; "Different VAT" keeps the VAT.
    // Twice for one press is the same sum.
    each(ways, function (r) {
      var pick = function () {
        if (r.value !== 'other') {
          hand.net = false;
          hand.vat = false;
          keepHand();
        }
        led = !!gross && blank(gross.value) === false;
        fill();
      };
      r.addEventListener('click', pick);
      r.addEventListener('change', pick);
    });
    if (credit) {
      credit.addEventListener('change', show);
    }
    // An empty total box shows the two boxes' sum (an expense's Change: the page leaves it empty, so a change sent without this script never
    // meets a stale total); it leads only once typed.
    if (gross && !led && blank(gross.value)) {
      var a0 = pence(netBox.value);
      var b0 = pence(vatBox.value);
      if (a0 !== null && b0 !== null) {
        gross.value = plain(a0 + b0);
        summed = true;
        keepHand();
      }
    }
    show();
  });
})();

/* CW-1198 (docs/decisions.md OV13): the Profit pages' conveniences. Every page works without them. */
(function () {
  'use strict';
  var each = function (list, fn) { Array.prototype.forEach.call(list, fn); };

  // The From / To rule (the owner, 30 Nov 2026): a change of From or To sets Days to "Choose the days"; a named period puts its dates in.
  each(document.querySelectorAll('form.rp-options'), function (form) {
    var period = form.querySelector('select[name="period"]');
    if (!period) {
      return;
    }
    each(form.querySelectorAll('input[name="from"], input[name="to"]'), function (box) {
      box.addEventListener('change', function () {
        if (period.querySelector('option[value="choose"]')) {
          period.value = 'choose';
        }
      });
    });
  });

  // The charts' tooltip: the bar under the pointer (or tapped, or focused) is highlighted and its figures shown (data-tip: one line per "|").
  var tip = null;
  var on = null;
  var hide = function () {
    if (tip) {
      tip.hidden = true;
    }
    if (on) {
      on.classList.remove('is-on');
      on = null;
    }
  };
  var show = function (el, x, y) {
    if (!tip) {
      tip = document.createElement('div');
      tip.className = 'chart-tip';
      tip.setAttribute('role', 'status');
      document.body.appendChild(tip);
    }
    if (on && on !== el) {
      on.classList.remove('is-on');
    }
    on = el;
    el.classList.add('is-on');
    var lines = (el.getAttribute('data-tip') || '').split('|');
    tip.textContent = '';
    each(lines, function (line, i) {
      var p = document.createElement(i === 0 ? 'strong' : 'span');
      p.textContent = line;
      tip.appendChild(p);
      if (i > 0) {
        tip.appendChild(document.createElement('br'));
      }
    });
    tip.hidden = false;
    var w = tip.offsetWidth;
    var h = tip.offsetHeight;
    var left = Math.min(Math.max(8, x + 12), window.innerWidth - w - 8);
    var top = y - h - 12 < 8 ? y + 16 : y - h - 12;
    tip.style.left = left + 'px';
    tip.style.top = top + 'px';
  };
  // the charts' marks, and a waterfall row (its one link: name, bar and amount; CW-1198 LOOK3)
  each(document.querySelectorAll('svg [data-tip], .wf-cells[data-tip]'), function (el) {
    el.addEventListener('mousemove', function (ev) { show(el, ev.clientX, ev.clientY); });
    el.addEventListener('mouseleave', hide);
    el.addEventListener('focus', function () {
      var r = el.getBoundingClientRect();
      show(el, r.left + r.width / 2, r.top);
    });
    el.addEventListener('blur', hide);
    el.addEventListener('touchstart', function (ev) {
      var t = ev.touches[0];
      if (on !== el) {
        ev.preventDefault(); // the first tap shows the figures; the next opens the page behind it
        show(el, t.clientX, t.clientY);
      }
    }, { passive: false });
  });
  document.addEventListener('scroll', hide, { passive: true });

  // A legend's series switch: the line on / off.
  each(document.querySelectorAll('button[data-toggle-series]'), function (b) {
    b.addEventListener('click', function () {
      var fig = b.closest('figure');
      var svg = fig ? fig.querySelector('svg.chart') : null;
      if (!svg) {
        return;
      }
      var name = b.getAttribute('data-toggle-series');
      var hidden = svg.classList.toggle('is-hidden-' + name);
      b.setAttribute('aria-pressed', hidden ? 'false' : 'true');
    });
  });

  // Sortable tables: a click on a heading sorts the rows shown (numbers by value); the server's order is the first one.
  each(document.querySelectorAll('table[data-sortable]'), function (table) {
    var body = table.tBodies[0];
    if (!body) {
      return;
    }
    each(table.tHead ? table.tHead.rows[0].cells : [], function (th, col) {
      th.setAttribute('data-sort', '1');
      th.setAttribute('tabindex', '0');
      var dir = 1;
      var sort = function () {
        var rows = Array.prototype.slice.call(body.rows);
        var key = function (row) {
          var cell = row.cells[col];
          var text = cell ? cell.textContent.trim() : '';
          var num = parseFloat(text.replace(/[£,%\s]/g, '').replace(/^-$/, ''));
          return isNaN(num) ? text.toLowerCase() : num;
        };
        rows.sort(function (a, b) {
          var x = key(a);
          var y = key(b);
          return (x < y ? -1 : x > y ? 1 : 0) * dir;
        });
        dir = -dir;
        each(rows, function (row) { body.appendChild(row); });
      };
      th.addEventListener('click', sort);
      th.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter' || ev.key === ' ') {
          ev.preventDefault();
          sort();
        }
      });
    });
  });
})();
