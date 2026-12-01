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
