// Billing pages (invoice / quotation editor, recurring schedule editor, confirm buttons). External file because the CSP
// forbids inline script. The server recalculates every total on save; the figures here are only a live preview.
(function () {
  // Forms that ask before doing something final (void, convert, mark sent).
  var confirms = document.querySelectorAll('form[data-confirm]');
  for (var i = 0; i < confirms.length; i++) {
    confirms[i].addEventListener('submit', function (ev) {
      if (!window.confirm(this.getAttribute('data-confirm'))) { ev.preventDefault(); }
    });
  }
  // Forms sent once (record payment, save): the button is disabled after the first click. The server also refuses a
  // repeat (one-time token), this only spares the owner the message.
  var onceForms = document.querySelectorAll('form.js-once');
  for (var o = 0; o < onceForms.length; o++) {
    onceForms[o].addEventListener('submit', function (ev) {
      if (ev.defaultPrevented) { return; }
      var f = this;
      if (f.getAttribute('data-sent') === '1') { ev.preventDefault(); return; }
      f.setAttribute('data-sent', '1');
      window.setTimeout(function () {
        var b = f.querySelectorAll('button[type=submit]');
        for (var j = 0; j < b.length; j++) { b[j].disabled = true; }
      }, 0);
    });
  }

  var form = document.getElementById('doc-form');
  var body = document.getElementById('lines');
  var tpl = document.getElementById('line-template');
  if (!form || !body || !tpl) { return; }
  // A field the browser refuses (for example a mistyped email) inside folded details: open them so it can be seen.
  form.addEventListener('invalid', function (ev) {
    var d = ev.target && ev.target.closest ? ev.target.closest('details') : null;
    if (d) { d.open = true; }
  }, true);

  function num(v) {
    v = String(v || '').replace(/,/g, '').trim();
    var n = parseFloat(v);
    return isNaN(n) ? 0 : n;
  }
  function r2(n) { return Math.round((n + (n >= 0 ? 1e-9 : -1e-9)) * 100) / 100; }
  function currency() {
    var c = document.getElementById('currency');
    return (c && c.value ? c.value : form.getAttribute('data-currency') || '').toUpperCase();
  }
  function money(n) {
    n = r2(n);
    var neg = n < 0;
    var parts = Math.abs(n).toFixed(2).split('.');
    parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    return (neg ? '-' : '') + currency() + parts.join('.');
  }
  function setText(id, text) {
    var el = document.getElementById(id);
    if (el) { el.textContent = text; }
  }

  function recalc() {
    var rows = body.querySelectorAll('tr.line');
    var sub = 0;
    var cost = 0;
    var revKnown = 0;
    var known = 0;
    var unknown = 0;
    for (var i = 0; i < rows.length; i++) {
      var q = rows[i].querySelector('.in-qty');
      var p = rows[i].querySelector('.in-price');
      var c = rows[i].querySelector('.in-cost');
      var it = rows[i].querySelector('.in-item');
      var lt = r2(num(q && q.value) * num(p && p.value));
      sub = r2(sub + lt);
      var cell = rows[i].querySelector('.line-total');
      if (cell) { cell.textContent = money(lt); }
      if (!it || !it.value) { continue; }
      if (c && String(c.value).trim() !== '') {
        known++;
        cost = r2(cost + r2(num(q && q.value) * num(c.value)));
        revKnown = r2(revKnown + lt);
      } else {
        unknown++;
      }
    }
    var discEl = document.getElementById('discount');
    var rateEl = document.getElementById('tax_rate');
    var disc = r2(num(discEl && discEl.value));
    var rate = num(rateEl && rateEl.value);
    var tax = r2((sub - disc) * rate / 100);
    setText('t-sub', money(sub));
    setText('t-disc', money(disc));
    setText('t-tax', money(tax));
    setText('t-total', money(r2(sub - disc + tax)));
    // Same rule as billing_profit(): complete = every line has a cost; otherwise only the lines with one.
    if (known === 0) {
      setText('t-profit', 'add cost prices');
    } else if (unknown === 0) {
      setText('t-profit', money(r2(sub - disc - cost)));
    } else {
      setText('t-profit', money(r2(revKnown - cost)) + ' (lines with a cost)');
    }
  }

  // Recurring schedules: a line whose price follows the Catalog / the monthly fee / the discount cannot be typed over.
  function setFollow(row, follow) {
    var f = row ? row.querySelector('.in-follow') : null;
    if (!f) { return; }
    if (follow !== undefined) { f.value = follow; }
    var pr = row.querySelector('.in-price');
    var ce = row.querySelector('.in-cost');
    if (pr) { pr.readOnly = f.value !== ''; }
    if (ce) { ce.readOnly = f.value === 'plan'; }
  }

  function addLine(qty, item, desc, price, cost, catId, follow) {
    var frag = tpl.content ? tpl.content.cloneNode(true) : null;
    var row;
    if (frag) {
      row = frag.querySelector('tr');
    } else { // very old browsers without <template>
      var tmp = document.createElement('tbody');
      tmp.innerHTML = tpl.innerHTML;
      row = tmp.querySelector('tr');
    }
    if (!row) { return; }
    // Replace a single empty starting line instead of leaving it blank above the new one.
    var rows = body.querySelectorAll('tr.line');
    if (rows.length === 1 && item) {
      var only = rows[0];
      var it = only.querySelector('.in-item');
      var pr = only.querySelector('.in-price');
      var de = only.querySelector('.in-desc');
      if (it && !it.value && (!pr || !pr.value) && (!de || !de.value)) { body.removeChild(only); }
    }
    if (qty !== undefined) { row.querySelector('.in-qty').value = qty; }
    if (item !== undefined) { row.querySelector('.in-item').value = item; }
    if (desc !== undefined) { row.querySelector('.in-desc').value = desc; }
    if (price !== undefined) { row.querySelector('.in-price').value = price; }
    var ce = row.querySelector('.in-cost');
    if (ce && cost !== undefined) { ce.value = cost; }
    var ci = row.querySelector('.in-cat');
    if (ci && catId !== undefined) { ci.value = catId; }
    setFollow(row, follow === undefined ? '' : follow);
    body.appendChild(row);
    recalc();
    var focus = row.querySelector(item ? '.in-qty' : '.in-item');
    if (focus) { focus.focus(); }
  }

  body.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('.js-remove-line') : null;
    if (!btn) { return; }
    var row = btn.closest('tr');
    if (row && row.parentNode === body) { body.removeChild(row); }
    if (!body.querySelector('tr.line')) { addLine(); }
    recalc();
  });
  form.addEventListener('input', function (ev) {
    var t = ev.target;
    if (!t || !t.classList) { return; }
    if (t.classList.contains('in-item')) {
      // A renamed line is no longer the saved item it came from.
      var row = t.closest('tr');
      var ci = row ? row.querySelector('.in-cat') : null;
      if (ci && ci.value && t.getAttribute('data-picked') && t.value !== t.getAttribute('data-picked')) {
        ci.value = '';
        var fo = row.querySelector('.in-follow');
        if (fo && fo.value === 'plan') { setFollow(row, ''); }
      }
    }
    if (t.classList.contains('in-qty') || t.classList.contains('in-price') || t.classList.contains('in-cost') || t.classList.contains('in-item')
        || t.id === 'discount' || t.id === 'tax_rate' || t.id === 'currency') {
      recalc();
    }
  });

  form.addEventListener('change', function (ev) {
    var t = ev.target;
    if (t && t.classList && t.classList.contains('in-follow')) {
      var row = t.closest('tr');
      var ci = row ? row.querySelector('.in-cat') : null;
      if (t.value === 'plan' && ci && !ci.value) {
        t.value = ''; // only a line added from a saved item can follow the Catalog
        t.setCustomValidity && t.setCustomValidity('');
      }
      setFollow(row);
    }
  });

  var addBtn = document.getElementById('add-line');
  if (addBtn) { addBtn.addEventListener('click', function () { addLine(); }); }

  var clientSel = document.getElementById('client-pick');
  var pick = document.getElementById('catalog-pick');

  // Lifetime licence box: one or the other with "extend by months"; only for a hosted business (the server checks both).
  var lifeBox = document.getElementById('lifetime');
  var lifeWrap = document.getElementById('lifetime-wrap');
  var extBox = document.getElementById('extend_months');
  function setLifetime(on) {
    if (!lifeBox || lifeBox.disabled) { return; }
    lifeBox.checked = !!on;
    if (on && extBox && !extBox.disabled) { extBox.value = '0'; }
  }
  function lifetimeFollowClient() {
    if (!lifeWrap || !clientSel || clientSel.disabled) { return; }
    var o = clientSel.options[clientSel.selectedIndex];
    var hosted = !!(o && o.value && o.getAttribute('data-hosted') === '1');
    lifeWrap.hidden = !hosted;
    if (!hosted) { setLifetime(false); }
  }
  if (lifeBox) {
    lifeBox.addEventListener('change', function () { if (lifeBox.checked) { setLifetime(true); } });
  }
  if (extBox) {
    extBox.addEventListener('input', function () { if ((parseInt(extBox.value, 10) || 0) > 0) { setLifetime(false); } });
  }
  lifetimeFollowClient();
  // Licence parts show only for a hosted business: "Add licence subscription" and the Licence block. The block stays
  // shown while it holds a value (months or lifetime), so nothing the server would refuse is ever out of sight.
  var subWrap = document.getElementById('sub-wrap');
  var licWrap = document.getElementById('licence-wrap');
  function licenceFollowClient() {
    if (!clientSel) { return; }
    var o = clientSel.options[clientSel.selectedIndex];
    var hosted = !!(o && o.value && o.getAttribute('data-hosted') === '1');
    if (subWrap) { subWrap.hidden = !hosted; }
    if (licWrap) {
      var held = (extBox && (parseInt(extBox.value, 10) || 0) > 0) || (lifeBox && lifeBox.checked);
      licWrap.hidden = !hosted && !held;
    }
  }
  licenceFollowClient();
  var addCat = document.getElementById('add-catalog');
  if (pick && addCat) {
    addCat.addEventListener('click', function () {
      var opt = pick.options[pick.selectedIndex];
      if (!opt || !opt.value) { pick.focus(); return; }
      var desc = opt.getAttribute('data-desc') || '';
      var copt = clientSel ? clientSel.options[clientSel.selectedIndex] : null;
      // "<domain>" in a saved description is filled with the hosted business's website when the client has one.
      if (copt && copt.value && desc.indexOf('<domain>') !== -1) {
        var dm = copt.getAttribute('data-domain') || '';
        if (dm) { desc = desc.replace('<domain>', dm); }
      }
      // A saved item with no price (owner 2026-12-04): the unit price stays empty for the owner to type, and on a
      // schedule the line is a fixed price (it never follows a price of 0). The server refuses an empty price on save.
      var price = opt.getAttribute('data-price') || '';
      var noPrice = price === '' || !(num(price) > 0);
      addLine('1', opt.getAttribute('data-item') || '', desc, noPrice ? '' : price, opt.getAttribute('data-cost') || '', opt.value, noPrice ? '' : 'plan');
      if (opt.getAttribute('data-lifetime') === '1') { setLifetime(true); } // a lifetime saved item: the licence becomes lifetime, not months
      var rows = body.querySelectorAll('tr.line');
      var lastRow = rows.length ? rows[rows.length - 1] : null;
      var last = lastRow ? lastRow.querySelector('.in-item') : null;
      if (last) { last.setAttribute('data-picked', last.value); }
      if (noPrice && lastRow) {
        var pIn = lastRow.querySelector('.in-price');
        if (pIn) { pIn.placeholder = 'Type the price'; pIn.focus(); }
      }
      pick.selectedIndex = 0;
    });
  }

  var subBtn = document.getElementById('add-sub');
  var subMsg = document.getElementById('sub-msg');
  if (subBtn && clientSel) {
    var subMsgText = subMsg ? subMsg.textContent : '';
    subBtn.addEventListener('click', function () {
      var opt = clientSel.options[clientSel.selectedIndex];
      if (!opt || !opt.value || opt.getAttribute('data-hosted') !== '1') {
        if (subMsg) { subMsg.textContent = subMsgText; subMsg.hidden = false; }
        clientSel.focus();
        return;
      }
      // The monthly fee is in the business's currency; refuse it on a document in another currency.
      var feeCur = (opt.getAttribute('data-sub-currency') || '').toUpperCase();
      if (feeCur && currency() && feeCur !== currency()) {
        if (subMsg) {
          subMsg.textContent = 'The monthly fee is in ' + feeCur + ' but this document is in ' + currency()
            + '. Change the currency, or the business\'s currency on its page, first.';
          subMsg.hidden = false;
        }
        return;
      }
      // No monthly fee set: never a 0.00 licence line (owner 2026-12-04); the fee is set on the business's page.
      if (!(num(opt.getAttribute('data-sub-price')) > 0)) {
        if (subMsg) {
          subMsg.textContent = 'This business has no monthly fee yet. Set it on the business\'s page first, or add a line and type the price.';
          subMsg.hidden = false;
        }
        return;
      }
      if (subMsg) { subMsg.hidden = true; }
      var mEl = document.getElementById('sub-months');
      var months = Math.max(1, Math.min(60, parseInt(mEl && mEl.value, 10) || 1));
      var desc = (opt.getAttribute('data-sub-desc') || '').replace(/\n1 month at the monthly fee\.$/, '\n' + months + ' month' + (months === 1 ? '' : 's') + ' at the monthly fee.');
      addLine(String(months), opt.getAttribute('data-sub-item') || 'Licence', desc, opt.getAttribute('data-sub-price') || '0', '', '', 'monthly_fee');
      var ext = document.getElementById('extend_months');
      setLifetime(false); // a monthly licence line is never a lifetime licence
      if (ext && !ext.disabled && (!ext.value || ext.value === '0')) { ext.value = String(months); }
    });
  }

  // Choosing a client fills the printed customer fields that are still empty (or still hold the previous client's
  // details); "New client" shows the new-client fields.
  var newBox = document.getElementById('new-client');
  if (clientSel && !clientSel.disabled) {
    var lastOpt = clientSel.options[clientSel.selectedIndex];
    clientSel.addEventListener('change', function () {
      var opt = clientSel.options[clientSel.selectedIndex];
      var isNew = opt && opt.value === 'new';
      if (newBox) { newBox.hidden = !isNew; }
      if (isNew) {
        var nn = document.getElementById('nc_name');
        if (nn) { nn.focus(); }
      }
      var map = { customer_name: 'data-name', customer_contact: 'data-contact', customer_email: 'data-email', customer_address: 'data-address', currency: 'data-currency' };
      for (var id in map) {
        if (!Object.prototype.hasOwnProperty.call(map, id)) { continue; }
        var el = document.getElementById(id);
        if (!el) { continue; }
        var prev = lastOpt && lastOpt.value && lastOpt.value !== 'new' ? (lastOpt.getAttribute(map[id]) || '') : '';
        if (opt && opt.value && !isNew && (el.value === '' || el.value === prev)) {
          el.value = opt.getAttribute(map[id]) || el.value;
        } else if (isNew && id !== 'currency' && el.value === prev) {
          el.value = '';
        }
      }
      lastOpt = opt;
      if (subMsg) { subMsg.hidden = true; }
      // The printed details fold away only when they match the chosen client (or are empty for a new client); any
      // value that differs, kept from before, opens them so it is seen. Back to "Choose…": open when anything is filled.
      var printed = document.getElementById('printed');
      if (printed) {
        var same = true; // a new client: the fields are empty (they fill from it on save)
        for (var pid in map) {
          if (pid === 'currency' || !Object.prototype.hasOwnProperty.call(map, pid)) { continue; }
          var pe = document.getElementById(pid);
          if (pe && pe.value !== (opt && opt.value && !isNew ? (opt.getAttribute(map[pid]) || '') : '')) { same = false; }
        }
        printed.open = !same;
      }
      lifetimeFollowClient();
      licenceFollowClient();
      recalc();
    });
  }

  recalc();
})();
