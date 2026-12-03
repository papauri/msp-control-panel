// Copy-to picker (owner 2026-12-03). Every "Copy to" box (input name="cc") on a send form becomes removable chips with
// a pick-from-a-list panel: this client's copies, the Always-copy list, panel admins, and other clients' contacts
// (search only, never ticked for you). Progressive: the original box stays in the form, hidden, and holds the chips as
// "a@x.com, b@y.com", so the server reads exactly what it read before. Without this script the plain box works.
// Choices come from <script type="application/json" id="cc-candidates"> (app/clients.php client_cc_candidates).
(function () {
  'use strict';

  var boxes = document.querySelectorAll('input[name="cc"]');
  if (!boxes.length) {
    return;
  }

  var cands = [];
  var src = document.getElementById('cc-candidates');
  if (src) {
    try {
      var parsed = JSON.parse(src.textContent || '[]');
      if (Array.isArray(parsed)) {
        cands = parsed.filter(function (c) {
          return c && typeof c.email === 'string' && typeof c.group === 'string';
        }).map(function (c) {
          return { group: c.group, email: c.email, label: typeof c.label === 'string' ? c.label : '' };
        });
      }
    } catch (e) {
      cands = [];
    }
  }

  var GROUPS = [
    ['client', 'This client\'s copies'],
    ['always', 'Always copy'],
    ['admins', 'Panel admins']
  ];
  var MIN_SEARCH = 2;
  var MAX_RESULTS = 20;
  var seq = 0;

  function split(text) {
    return String(text || '').split(/[\s,;]+/).filter(function (t) { return t !== ''; });
  }
  function key(a) {
    return String(a).trim().toLowerCase();
  }
  // A light check only: something@domain with a dot in the domain (PHP FILTER_VALIDATE_EMAIL refuses "a@b"), no space
  // or separator. It lets through everything the server accepts (billing_parse_emails); the server stays the judge and
  // refuses the rest at the preview.
  function valid(a) {
    return a.length <= 190 && /^[^\s,;@]+@[^\s,;@]*\.[^\s,;@]+$/.test(a);
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) {
      n.className = cls;
    }
    if (text !== undefined) {
      n.textContent = text;
    }
    return n;
  }
  function otherFor(k) {
    for (var i = 0; i < cands.length; i++) {
      if (cands[i].group === 'others' && key(cands[i].email) === k) {
        return cands[i];
      }
    }
    return null;
  }

  function setup(box) {
    var form = box.form;
    var label = box.closest('label');
    if (!form || !label || box.dataset.ccPicker === 'on') {
      return;
    }
    box.dataset.ccPicker = 'on';
    var n = ++seq;
    var toBox = form.querySelector('input[name="to"], input[name="to_emails"]');
    var max = box.maxLength > 0 ? box.maxLength : 1500;

    // The chips start from the box's own value (prefilled defaults or the "Back to edit" draft), in its order.
    // An entry that does not look like an email is kept as a flagged chip, never dropped: the server judges it.
    var chips = [];
    split(box.value).forEach(function (t) {
      if (!has(key(t))) {
        chips.push({ email: t, bad: !valid(t) });
      }
    });

    function has(k) {
      for (var i = 0; i < chips.length; i++) {
        if (key(chips[i].email) === k) {
          return true;
        }
      }
      return false;
    }
    function inTo(k) {
      return toBox ? split(toBox.value).map(key).indexOf(k) !== -1 : false;
    }
    function joined(list) {
      return list.map(function (c) { return c.email; }).join(', ');
    }

    // --- markup (built with textContent only) ---
    var wrap = el('div', ('ccp-field ' + label.className).trim());
    label.parentNode.insertBefore(wrap, label);
    wrap.appendChild(label);
    var ui = el('div', 'ccp');
    var list = el('ul', 'ccp-chips');
    list.setAttribute('aria-label', 'Copy to addresses');
    var add = el('input', 'ccp-add');
    add.type = 'text';
    add.id = 'ccp-add-' + n;
    add.setAttribute('inputmode', 'email');
    add.setAttribute('autocomplete', 'off');
    add.setAttribute('aria-label', 'Copy to: add another address');
    add.placeholder = 'Add another address, then Enter';
    var msg = el('p', 'ccp-msg');
    msg.setAttribute('role', 'status');
    msg.setAttribute('aria-live', 'polite');
    ui.appendChild(list);
    ui.appendChild(add);
    ui.appendChild(msg);

    var checks = [];
    var groupCount = 0;
    var panel = el('details', 'ccp-pick');
    panel.appendChild(el('summary', '', 'Pick from a list'));
    GROUPS.forEach(function (g) {
      var rows = cands.filter(function (c) { return c.group === g[0]; });
      if (!rows.length) {
        return;
      }
      groupCount++;
      var fs = el('fieldset', 'ccp-group');
      fs.appendChild(el('legend', '', g[1]));
      rows.forEach(function (c) {
        var row = el('label', 'ccp-opt');
        var cb = el('input');
        cb.type = 'checkbox';
        cb.addEventListener('change', function () {
          if (cb.checked) {
            if (tryAdd(c.email) !== 'ok') {
              cb.checked = false;
            }
          } else {
            removeKey(key(c.email));
          }
        });
        row.appendChild(cb);
        row.appendChild(el('span', '', c.email));
        fs.appendChild(row);
        checks.push({ cb: cb, k: key(c.email), row: row });
      });
      panel.appendChild(fs);
    });

    // Other clients: a search, never an open list and never ticked for you (one business's invoice must not go to
    // another business by accident).
    var others = cands.filter(function (c) { return c.group === 'others'; });
    var search = null;
    var results = null;
    if (others.length) {
      groupCount++;
      var ofs = el('fieldset', 'ccp-group ccp-others');
      ofs.appendChild(el('legend', '', 'Other clients'));
      search = el('input', 'ccp-search');
      search.type = 'search';
      search.id = 'ccp-search-' + n;
      search.setAttribute('autocomplete', 'off');
      search.setAttribute('aria-label', 'Search other clients by name or email');
      search.placeholder = 'Type ' + MIN_SEARCH + ' or more letters of a name or email';
      results = el('ul', 'ccp-results');
      results.id = 'ccp-results-' + n;
      search.setAttribute('aria-controls', results.id);
      ofs.appendChild(el('p', 'ccp-hint', 'Another business\'s contact. Only add one when it really should get this email.'));
      ofs.appendChild(search);
      ofs.appendChild(results);
      panel.appendChild(ofs);
      search.addEventListener('input', renderResults);
      search.addEventListener('keydown', function (ev) {
        if (ev.key === 'Enter') {
          ev.preventDefault();
        }
      });
    }
    if (groupCount) {
      ui.appendChild(panel);
    }
    wrap.appendChild(ui);
    box.hidden = true;
    label.htmlFor = add.id;

    // --- behaviour ---
    function say(text) {
      msg.textContent = text;
    }
    function sync() {
      box.value = joined(chips);
    }
    function tryAdd(raw) {
      var a = String(raw).trim();
      var k = key(a);
      if (a === '') {
        return 'empty';
      }
      if (!valid(a)) {
        say('"' + a + '" is not a valid email address.');
        return 'bad';
      }
      if (has(k)) {
        say(a + ' is already in Copy to.');
        return 'dup';
      }
      if (inTo(k)) {
        say(a + ' is already in To.');
        return 'to';
      }
      if (joined(chips.concat([{ email: a }])).length > max) {
        say('Copy to is full (' + max + ' characters). Remove an address first.');
        return 'full';
      }
      chips.push({ email: a, bad: false });
      say('');
      sync();
      render();
      return 'ok';
    }
    function removeAt(i) {
      if (i < 0 || i >= chips.length) {
        return;
      }
      chips.splice(i, 1);
      say('');
      sync();
      render();
    }
    function removeKey(k) {
      for (var i = 0; i < chips.length; i++) {
        if (key(chips[i].email) === k) {
          removeAt(i);
          return;
        }
      }
    }
    // Adds what was typed. Anything that could not be added (not an email, or no room) stays in the box.
    function commitTyped() {
      var left = [];
      split(add.value).forEach(function (t) {
        var r = tryAdd(t);
        if (r === 'bad' || r === 'full') {
          left.push(t);
        }
      });
      add.value = left.join(' ');
      return left.length === 0;
    }

    function render() {
      while (list.firstChild) {
        list.removeChild(list.firstChild);
      }
      chips.forEach(function (c, i) {
        var o = otherFor(key(c.email));
        var li = el('li', 'ccp-chip' + (c.bad ? ' ccp-chip-bad' : '') + (o ? ' ccp-chip-other' : ''));
        li.appendChild(el('span', 'ccp-chip-text', c.email + (o && o.label ? ' (' + o.label + ')' : '')));
        if (c.bad) {
          li.title = 'Not a valid email address: the preview will refuse it.';
        }
        var x = el('button', 'ccp-x', '×');
        x.type = 'button';
        x.setAttribute('aria-label', 'Remove ' + c.email);
        // Keep the focus in the typing box on a mouse press: otherwise its blur adds the typed text and redraws the
        // chips before this click lands, and the click is lost.
        x.addEventListener('mousedown', function (ev) {
          ev.preventDefault();
        });
        x.addEventListener('click', function () {
          removeAt(i);
          add.focus();
        });
        li.appendChild(x);
        list.appendChild(li);
      });
      list.hidden = chips.length === 0;
      checks.forEach(function (c) {
        var to = inTo(c.k);
        c.cb.checked = has(c.k);
        c.cb.disabled = to && !c.cb.checked;
        c.row.title = c.cb.disabled ? 'Already in To' : '';
      });
      renderResults();
    }

    function renderResults() {
      if (!results) {
        return;
      }
      while (results.firstChild) {
        results.removeChild(results.firstChild);
      }
      var q = search.value.trim().toLowerCase();
      if (q.length < MIN_SEARCH) {
        return;
      }
      var hits = others.filter(function (c) {
        return c.email.toLowerCase().indexOf(q) !== -1 || c.label.toLowerCase().indexOf(q) !== -1;
      });
      if (!hits.length) {
        results.appendChild(el('li', 'ccp-none', 'No other client matches.'));
        return;
      }
      hits.slice(0, MAX_RESULTS).forEach(function (c) {
        var k = key(c.email);
        var li = el('li', 'ccp-result');
        li.appendChild(el('span', 'ccp-result-text', (c.label ? c.label + ': ' : '') + c.email));
        var b = el('button', 'secondary ccp-result-add', has(k) ? 'Added' : inTo(k) ? 'In To' : 'Add');
        b.type = 'button';
        b.disabled = has(k) || inTo(k);
        b.setAttribute('aria-label', 'Add ' + c.email + (c.label ? ' (' + c.label + ')' : '') + ' to Copy to');
        b.addEventListener('click', function () {
          tryAdd(c.email);
          search.focus();
        });
        li.appendChild(b);
        results.appendChild(li);
      });
      if (hits.length > MAX_RESULTS) {
        results.appendChild(el('li', 'ccp-none', (hits.length - MAX_RESULTS) + ' more: type more letters.'));
      }
    }

    add.addEventListener('keydown', function (ev) {
      if (ev.key === 'Enter' || ev.key === ',' || ev.key === ';') {
        ev.preventDefault();
        commitTyped();
      } else if (ev.key === 'Backspace' && !ev.repeat && add.value === '' && chips.length) {
        ev.preventDefault();
        removeAt(chips.length - 1);
      }
    });
    add.addEventListener('blur', function () {
      if (add.value.trim() !== '') {
        commitTyped();
      }
    });
    if (toBox) {
      toBox.addEventListener('input', render);
    }
    // Typed but not yet added: add it before the form goes; if it is not an email, stop and say so.
    form.addEventListener('submit', function (ev) {
      if (add.value.trim() !== '' && !commitTyped()) {
        ev.preventDefault();
        add.focus();
      }
    });

    render();
  }

  for (var i = 0; i < boxes.length; i++) {
    setup(boxes[i]);
  }
})();
