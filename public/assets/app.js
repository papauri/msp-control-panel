// Business type and modules on the add/edit page. External file because the CSP forbids inline script.
(function () {
  var sel = document.getElementById('business_type');
  var box = document.getElementById('modules');
  if (!sel || !box) { return; }
  var boxes = box.querySelectorAll('input[type=checkbox]');

  // Choosing a type ticks that type's usual modules. Custom leaves the ticks as they are.
  sel.addEventListener('change', function () {
    var opt = sel.options[sel.selectedIndex];
    if (!opt || opt.value === 'custom') { return; }
    var want = (opt.getAttribute('data-modules') || '').split(',');
    for (var i = 0; i < boxes.length; i++) {
      var v = boxes[i].value;
      // The Assistant is an add-on, never part of a type: leave it as the owner set it.
      if (v === 'ai_assistant') { continue; }
      boxes[i].checked = want.indexOf(v) !== -1;
    }
  });

  // Changing a box by hand makes it a custom setup.
  box.addEventListener('change', function (ev) {
    if (!ev.target || ev.target.type !== 'checkbox') { return; }
    if (ev.target.value === 'ai_assistant') { return; }
    for (var i = 0; i < sel.options.length; i++) {
      if (sel.options[i].value === 'custom') { sel.selectedIndex = i; break; }
    }
  });
})();

// Pages of ten for any table marked data-paginate (owner rule: lists show 10 per page with a 10/25/50/All picker).
// Display only: the rows are all in the page; this hides the ones outside the page. Without script every row shows.
(function () {
  var tables = document.querySelectorAll('table[data-paginate]');
  if (!tables.length) { return; }
  var KEY = 'msp-rows-per-page';
  function savedPer() {
    try {
      var v = window.sessionStorage.getItem(KEY);
      return v === 'all' || v === '25' || v === '50' ? v : '10';
    } catch (e) { return '10'; }
  }
  function savePer(v) { try { window.sessionStorage.setItem(KEY, v); } catch (e) { /* private mode: keep the default */ } }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }
  for (var t = 0; t < tables.length; t++) {
    (function (table) {
      var body = table.tBodies[0];
      if (!body) { return; }
      var rows = [].slice.call(body.rows);
      if (rows.length <= 10) { return; }
      var per = savedPer();
      var page = 1;
      var bar = el('div', 'pager js-pager');
      var label = el('label', '', 'Show ');
      var sel = el('select');
      var opts = [['10', '10'], ['25', '25'], ['50', '50'], ['all', 'All']];
      for (var o = 0; o < opts.length; o++) {
        var op = el('option', '', opts[o][1]);
        op.value = opts[o][0];
        sel.appendChild(op);
      }
      sel.value = per;
      sel.setAttribute('aria-label', 'Rows per page');
      label.appendChild(sel);
      label.appendChild(document.createTextNode(' per page'));
      var count = el('span', 'muted');
      var nav = el('span', 'pager-nav');
      var prev = el('button', 'secondary', 'Previous');
      prev.type = 'button';
      var pos = el('span', 'muted');
      var next = el('button', 'secondary', 'Next');
      next.type = 'button';
      nav.appendChild(prev); nav.appendChild(pos); nav.appendChild(next);
      bar.appendChild(label); bar.appendChild(count); bar.appendChild(nav);
      var host = table.closest ? table.closest('.scroll') : null;
      host = host || table;
      host.parentNode.insertBefore(bar, host.nextSibling);
      function draw() {
        var size = per === 'all' ? rows.length : parseInt(per, 10);
        var pages = Math.max(1, Math.ceil(rows.length / size));
        if (page > pages) { page = pages; }
        if (page < 1) { page = 1; }
        var from = (page - 1) * size;
        for (var i = 0; i < rows.length; i++) { rows[i].hidden = !(i >= from && i < from + size); }
        count.textContent = (from + 1) + '-' + Math.min(rows.length, from + size) + ' of ' + rows.length;
        pos.textContent = 'Page ' + page + ' of ' + pages;
        prev.disabled = page <= 1;
        next.disabled = page >= pages;
        nav.hidden = pages <= 1;
      }
      sel.addEventListener('change', function () { per = sel.value; savePer(per); page = 1; draw(); });
      prev.addEventListener('click', function () { page--; draw(); });
      next.addEventListener('click', function () { page++; draw(); });
      draw();
    })(tables[t]);
  }
})();

// Command bar (owner 2026-12-03): Ctrl+K / Cmd+K, or "/" when no field has focus, opens a short list of the pages in the
// sidebar. Type to filter, arrow keys to move, Enter to go, Esc to close. Navigation only: it reads the sidebar links
// already on the page and sends nothing anywhere.
(function () {
  var side = document.querySelector('.sidebar');
  if (!side || !document.createElement('dialog').showModal) { return; }
  var links = side.querySelectorAll('a.side-link');
  if (!links.length) { return; }
  var items = [];
  for (var i = 0; i < links.length; i++) {
    var a = links[i];
    var lab = a.querySelector('.side-label');
    var grp = a.closest ? a.closest('.side-group') : null;
    var head = grp ? grp.querySelector('.side-h') : null;
    items.push({
      href: a.getAttribute('href') || '',
      label: (lab ? lab.textContent : a.textContent).replace(/\s+/g, ' ').trim(),
      group: head ? head.textContent.trim() : '',
      icon: a.querySelector('svg')
    });
  }
  function el(tag, cls, text) {
    var n = document.createElement(tag);
    if (cls) { n.className = cls; }
    if (text !== undefined) { n.textContent = text; }
    return n;
  }
  // Mac keyboards: show the Command key instead of Ctrl.
  if (/Mac|iPhone|iPad/.test(navigator.platform || '')) {
    var keys = document.querySelectorAll('.kbd-keys kbd:first-child');
    for (var k = 0; k < keys.length; k++) { keys[k].textContent = '⌘'; }
  }
  var dlg = el('dialog', 'cmdk');
  dlg.setAttribute('aria-label', 'Jump to a page');
  var top = el('div', 'cmdk-top');
  var input = el('input');
  input.type = 'text';
  input.setAttribute('role', 'combobox');
  input.setAttribute('aria-expanded', 'true');
  input.setAttribute('aria-controls', 'cmdk-list');
  input.setAttribute('aria-autocomplete', 'list');
  input.setAttribute('aria-label', 'Jump to a page');
  input.setAttribute('placeholder', 'Jump to a page');
  input.setAttribute('autocomplete', 'off');
  input.setAttribute('spellcheck', 'false');
  var mag = document.querySelector('[data-cmdk] svg');   // the same magnifier the opening button shows
  if (mag) { top.appendChild(mag.cloneNode(true)); }
  top.appendChild(input);
  var list = el('ul', 'cmdk-list');
  list.id = 'cmdk-list';
  list.setAttribute('role', 'listbox');
  var empty = el('p', 'cmdk-empty', 'No page matches that.');
  empty.hidden = true;
  var foot = el('div', 'cmdk-foot');
  var hints = [['↑↓', 'move'], ['Enter', 'open'], ['Esc', 'close']];
  for (var h = 0; h < hints.length; h++) {
    var s = el('span');
    s.appendChild(el('kbd', '', hints[h][0]));
    s.appendChild(document.createTextNode(hints[h][1]));
    foot.appendChild(s);
  }
  dlg.appendChild(top); dlg.appendChild(list); dlg.appendChild(empty); dlg.appendChild(foot);
  document.body.appendChild(dlg);

  var shown = [];   // the links currently in the list, as anchors
  var sel = 0;
  var opener = null;
  function mark(n) {
    if (!shown.length) { sel = 0; input.removeAttribute('aria-activedescendant'); return; }
    sel = (n + shown.length) % shown.length;
    for (var j = 0; j < shown.length; j++) {
      var on = j === sel;
      shown[j].setAttribute('aria-selected', on ? 'true' : 'false');
      if (on) {
        input.setAttribute('aria-activedescendant', shown[j].id);
        if (shown[j].scrollIntoView) { shown[j].scrollIntoView({ block: 'nearest' }); }
      }
    }
  }
  function render() {
    var words = input.value.toLowerCase().split(/\s+/).filter(Boolean);
    var hit = [];
    for (var j = 0; j < items.length; j++) {
      var hay = (items[j].label + ' ' + items[j].group).toLowerCase();
      var ok = true;
      for (var w = 0; w < words.length; w++) { if (hay.indexOf(words[w]) === -1) { ok = false; break; } }
      if (ok) { hit.push(items[j]); }
    }
    if (words.length) {   // names that start with what was typed come first
      hit.sort(function (x, y) {
        var a1 = x.label.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1;
        var b1 = y.label.toLowerCase().indexOf(words[0]) === 0 ? 0 : 1;
        return a1 - b1;
      });
    }
    while (list.firstChild) { list.removeChild(list.firstChild); }
    shown = [];
    for (var m = 0; m < hit.length; m++) {
      var li = el('li');
      li.setAttribute('role', 'presentation');
      var an = el('a');
      an.href = hit[m].href;
      an.id = 'cmdk-opt-' + m;
      an.setAttribute('role', 'option');
      if (hit[m].icon) { an.appendChild(hit[m].icon.cloneNode(true)); }
      an.appendChild(el('span', '', hit[m].label));
      if (hit[m].group) { an.appendChild(el('span', 'cmdk-group', hit[m].group)); }
      li.appendChild(an);
      list.appendChild(li);
      shown.push(an);
    }
    empty.hidden = hit.length > 0;
    list.hidden = hit.length === 0;
    mark(0);
  }
  function open() {
    if (dlg.open) { return; }
    opener = document.activeElement;
    input.value = '';
    render();
    dlg.showModal();
    input.focus();
  }
  function close() { if (dlg.open) { dlg.close(); } }
  dlg.addEventListener('close', function () {
    if (opener && opener.focus && document.contains(opener)) { opener.focus(); }
    opener = null;
  });
  dlg.addEventListener('click', function (ev) { if (ev.target === dlg) { close(); } });   // a click on the dimmed area
  list.addEventListener('mousemove', function (ev) {
    var t = ev.target && ev.target.closest ? ev.target.closest('a') : null;
    var at = shown.indexOf(t);
    if (at !== -1 && at !== sel) { mark(at); }
  });
  input.addEventListener('input', render);
  input.addEventListener('keydown', function (ev) {
    if (ev.key === 'ArrowDown') { ev.preventDefault(); mark(sel + 1); }
    else if (ev.key === 'ArrowUp') { ev.preventDefault(); mark(sel - 1); }
    else if (ev.key === 'Enter') {
      ev.preventDefault();
      if (shown[sel]) { window.location.href = shown[sel].getAttribute('href'); }
    }
  });
  var openers = document.querySelectorAll('[data-cmdk]');
  for (var b = 0; b < openers.length; b++) { openers[b].addEventListener('click', open); }
  document.addEventListener('keydown', function (ev) {
    var key = (ev.key || '').toLowerCase();
    if ((ev.ctrlKey || ev.metaKey) && !ev.altKey && !ev.shiftKey && key === 'k') {
      ev.preventDefault();   // the browser would otherwise take Ctrl+K for its own search box
      if (dlg.open) { close(); } else { open(); }
      return;
    }
    if (key === '/' && !ev.ctrlKey && !ev.metaKey && !ev.altKey && !dlg.open) {
      var t = ev.target;
      var tag = t && t.tagName ? t.tagName.toLowerCase() : '';
      if (tag === 'input' || tag === 'select' || tag === 'textarea' || (t && t.isContentEditable)) { return; }
      ev.preventDefault();
      open();
    }
  });
})();

// Tabs on one page. Markup: <div data-tabs> with <button data-tab="NAME"> tabs and <section data-tab-panel="NAME"> panels.
// Opens the tab that holds, in this order: the element the URL #hash points at; a .flash (not an info note, not a standing note
// marked data-tab-ignore), .error or [aria-invalid] element; an element marked data-tab-open; otherwise the last tab used on
// this page and query (sessionStorage, so each business remembers its own); otherwise the first.
// Without script every panel stays visible. Display only: no field, form or link is changed.
(function () {
  var groups = document.querySelectorAll('[data-tabs]');
  if (!groups.length) { return; }
  function save(key, name) { try { window.sessionStorage.setItem(key, name); } catch (e) { /* private mode: not remembered */ } }
  function load(key) { try { return window.sessionStorage.getItem(key); } catch (e) { return null; } }
  for (var g = 0; g < groups.length; g++) {
    (function (group, index) {
      var tabs = [].slice.call(group.querySelectorAll('[data-tab]'));
      var panels = [].slice.call(group.querySelectorAll('[data-tab-panel]'));
      if (!tabs.length || !panels.length) { return; }
      var key = 'msp-tab:' + window.location.pathname + window.location.search + ':' + index;
      function panelOf(name) {
        for (var p = 0; p < panels.length; p++) { if (panels[p].getAttribute('data-tab-panel') === name) { return panels[p]; } }
        return null;
      }
      function holding(node) {   // the panel of this group that holds (or is) the node
        for (var p = 0; p < panels.length; p++) { if (panels[p] === node || panels[p].contains(node)) { return panels[p]; } }
        return null;
      }
      var list = tabs[0].parentNode;
      if (list && !list.getAttribute('role')) { list.setAttribute('role', 'tablist'); }
      for (var t = 0; t < tabs.length; t++) {
        var pn = panelOf(tabs[t].getAttribute('data-tab'));
        tabs[t].setAttribute('role', 'tab');
        if (!tabs[t].id) { tabs[t].id = 'tab-' + index + '-' + t; }
        if (pn) {
          if (!pn.id) { pn.id = 'tabpanel-' + index + '-' + t; }
          tabs[t].setAttribute('aria-controls', pn.id);
          pn.setAttribute('role', 'tabpanel');
          pn.setAttribute('aria-labelledby', tabs[t].id);
        }
      }
      function select(name) {
        for (var t2 = 0; t2 < tabs.length; t2++) {
          var on = tabs[t2].getAttribute('data-tab') === name;
          tabs[t2].setAttribute('aria-selected', on ? 'true' : 'false');
          tabs[t2].tabIndex = on ? 0 : -1;
        }
        for (var p = 0; p < panels.length; p++) { panels[p].hidden = panels[p].getAttribute('data-tab-panel') !== name; }
      }
      function fromHash() {
        var id = '';
        try { id = window.location.hash ? decodeURIComponent(window.location.hash.slice(1)) : ''; } catch (e) { return null; }   // a malformed % in the hash
        if (!id) { return null; }
        var target = document.getElementById(id);
        var panel = target ? holding(target) : null;
        if (panel) { return { name: panel.getAttribute('data-tab-panel'), target: target }; }
        return panelOf(id) ? { name: id, target: null } : null;
      }
      var hash = fromHash();
      var chosen = hash ? hash.name : null;
      for (var p = 0; p < panels.length && !chosen; p++) {
        if (panels[p].querySelector('.flash:not(.flash-info):not([data-tab-ignore]), .error, [aria-invalid]:not([aria-invalid="false"])')) { chosen = panels[p].getAttribute('data-tab-panel'); }
      }
      for (var q = 0; q < panels.length && !chosen; q++) {
        if (panels[q].hasAttribute('data-tab-open') || panels[q].querySelector('[data-tab-open]')) { chosen = panels[q].getAttribute('data-tab-panel'); }
      }
      if (!chosen) {
        var saved = load(key);
        if (saved && panelOf(saved)) { chosen = saved; }
      }
      select(chosen || tabs[0].getAttribute('data-tab'));
      if (hash && hash.target && hash.target.scrollIntoView) { hash.target.scrollIntoView(); }   // it was hidden when the browser first tried
      for (var c = 0; c < tabs.length; c++) {
        (function (tab, at) {
          tab.addEventListener('click', function (ev) {
            if (tab.tagName.toLowerCase() === 'a') { ev.preventDefault(); }
            var name = tab.getAttribute('data-tab');
            select(name);
            save(key, name);
          });
          tab.addEventListener('keydown', function (ev) {
            var to = -1;
            if (ev.key === 'ArrowRight') { to = (at + 1) % tabs.length; }
            else if (ev.key === 'ArrowLeft') { to = (at - 1 + tabs.length) % tabs.length; }
            else if (ev.key === 'Home') { to = 0; }
            else if (ev.key === 'End') { to = tabs.length - 1; }
            if (to === -1) { return; }
            ev.preventDefault();
            tabs[to].focus();
            var name = tabs[to].getAttribute('data-tab');
            select(name);
            save(key, name);
          });
        })(tabs[c], c);
      }
      window.addEventListener('hashchange', function () {   // an in-page link to something inside another tab
        var h = fromHash();
        if (h) { select(h.name); if (h.target && h.target.scrollIntoView) { h.target.scrollIntoView(); } }
      });
    })(groups[g], g);
  }
})();

// "More" menus (<details class="menu">): a click anywhere else, or Escape, closes the open one. Display only.
(function () {
  var menus = document.querySelectorAll('details.menu');
  if (!menus.length) { return; }
  document.addEventListener('click', function (ev) {
    for (var i = 0; i < menus.length; i++) {
      if (menus[i].open && !menus[i].contains(ev.target)) { menus[i].open = false; }
    }
  });
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== 'Escape') { return; }
    for (var i = 0; i < menus.length; i++) {
      if (menus[i].open) { menus[i].open = false; var s = menus[i].querySelector('summary'); if (s) { s.focus(); } }
    }
  });
})();

// Table headers over figures: a column whose every cell is a number (td.num) gets its header right-aligned too, so the name sits
// over its figures. Display only.
(function () {
  var tables = document.querySelectorAll('table');
  for (var t = 0; t < tables.length; t++) {
    var head = tables[t].tHead, body = tables[t].tBodies[0];
    if (!head || !head.rows.length || !body || !body.rows.length) { continue; }
    var ths = head.rows[head.rows.length - 1].cells;
    for (var i = 0; i < ths.length; i++) {
      var all = true, seen = 0;
      for (var r = 0; r < body.rows.length; r++) {
        var cell = body.rows[r].cells[i];
        if (!cell || cell.colSpan > 1) { continue; }
        seen++;
        if (!cell.classList.contains('num')) { all = false; break; }
      }
      if (all && seen) { ths[i].classList.add('num'); }
    }
  }
})();
