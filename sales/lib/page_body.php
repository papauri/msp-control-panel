<?php
/**
 * The body of every sales screen (SALES_MERGE_PLAN.md S7): the one tab or view the request asks for, split from the page shell so the shell can
 * be the panel's (lib/page.php) or, standalone, the sales app's own (in the sales front controller). Required by that file at GLOBAL scope: it reads
 * $tab, $vb, $settings, $tpl, $csrf, $section, $d, $v, $history, $cur and the helper functions defined above the shell in the front controller.
 */
declare(strict_types=1);
?>
<?php if (defined('PM_PANEL') && in_array($tab, ['proposal', 'history', 'template'], true)): // S10: inside the panel, proposals and quotations live in Billing ?>
  <?= pm_ui_head('Proposals', 'Quotations and agreements.') ?>
  <?= pm_page_billing_note() ?>
<?php elseif (in_array($tab, ['proposal', 'history', 'template'], true) && empty(pm_brand_profile($vb)['proposals'])): ?>
  <?= pm_ui_head('Proposals', 'Quotations and agreements with online signing.') ?>
  <div class="card empty nofold"><b><?= pm_h(pm_brand_title($settings, $vb)) ?> has no price list or agreement wording yet.</b><br>
    <span class="muted">Proposals use the price list and terms written for ProManaged IT and Travel Malawi, so they are switched off for a business you added. Leads, messages and posts work as usual.</span>
    <div class="btns" style="justify-content:center"><a class="btn primary" href="?tab=proposal&amp;brand=promanaged">Open ProManaged IT proposals</a><a class="btn" href="?tab=proposal&amp;brand=travel">Open Travel Malawi proposals</a></div></div>
<?php elseif ($tab === 'proposal'): ?>
  <?= pm_ui_head('Proposals', 'Fill in the client, choose their package, then preview, download or email the PDF. Next reference: <b>' . pm_h(pm_next_ref($settings, false)) . '</b>') ?>
  <?= pm_ui_strip('proposal') ?>
  <?php if (pm_app_url() === ''): ?><div class="flash err"><b>Clients cannot open links or be tracked until the app is hosted.</b> APP_URL is empty in .env, so proposal links, the "opened" alert and online signing do not work yet. PDFs and emails still go out.</div><?php endif; ?>
  <details class="card"><summary class="sum">Find a business by name and prepare its proposal</summary>
    <form class="mt-2" method="post"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="agents"><input type="hidden" name="do" value="lookup"><input type="hidden" name="proposal" value="1">
      <div class="row">
        <div><label>For</label><select name="brand"><?php foreach (array_filter(pm_user_brands(), fn($x) => !empty(pm_brand_profile($x)['proposals'])) as $bid): ?><option value="<?= pm_h($bid) ?>"<?= $bid === $vb ? ' selected' : '' ?>><?= pm_h(pm_brand_title($settings, $bid)) ?></option><?php endforeach; ?></select></div>
        <div><label>Business name *</label><input type="text" name="biz" required data-suggest data-web="1" autocomplete="off"></div>
        <div><label>City (helps)</label><input type="text" name="city"></div>
      </div>
      <div class="btns mt-2" style="display:flex;gap:8px"><button class="btn small primary" style="width:auto">Find it and prepare the proposal</button></div>
      <p class="hint">Searches the web for that business, works out what it needs, and fills in the form below with a tailored proposal. About two AI calls.</p>
    </form></details>


  <form method="post" id="pf">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="proposal">
    <div class="layout">
      <div>
        <div class="card"><h2>Client</h2>
          <div class="row">
            <div><label>Business name *</label><input type="text" name="business" value="<?= $v('business') ?>" required></div>
            <div><label>Location / address</label><input type="text" name="address" value="<?= $v('address') ?>" placeholder="e.g. Mangochi, Malawi"></div>
          </div><br>
          <div class="row">
            <div><label>Contact person</label><input type="text" name="contact" value="<?= $v('contact') ?>"></div>
            <div><label>Their title</label><input type="text" name="contact_title" value="<?= $v('contact_title') ?>" placeholder="e.g. General Manager"></div>
          </div><br>
          <div class="row">
            <div><label>Email</label><input type="email" name="email" value="<?= $v('email') ?>"></div>
            <div><label>Phone</label><input type="text" name="phone" value="<?= $v('phone') ?>"></div>
            <div><label>TPIN (optional)</label><input type="text" name="tpin" value="<?= $v('tpin') ?>"></div>
          </div>
        </div>

        <?php $qcCode = (string)($d['currency'] ?? ($settings['default_quote_currency'] ?? $settings['currency'])); $qc = pm_currency($settings, $qcCode); ?>
        <div class="card"><h2>Currency</h2>
          <div class="row">
            <div><label>Quote in</label><select name="currency" id="qcur">
              <?php foreach ($settings['currencies'] as $c): ?><option value="<?= pm_h($c['code']) ?>" <?= $c['code'] === $qc['code'] ? 'selected' : '' ?>><?= pm_h($c['code'] . ' · ' . $c['name']) ?></option><?php endforeach; ?>
            </select></div>
            <div id="qratebox" <?= $qc['code'] === $settings['currency'] ? 'hidden' : '' ?>><label>Rate: 1 <span id="qcode"><?= pm_h($qc['code']) ?></span> = <?= pm_h($settings['currency']) ?></label>
              <input type="number" min="0" step="any" id="qmpu" value="<?= pm_h((string)round(1 / max(0.0000001, (float)($d['rate'] ?? $qc['rate'])), 2)) ?>">
              <input type="hidden" name="rate" id="qrate" value="<?= pm_h((string)($d['rate'] ?? $qc['rate'])) ?>"></div>
          </div>
          <p class="hint">Prices are in Kwacha. Pick another currency only when a client needs it.</p>
        </div>

        <div class="card"><h2>Package</h2>
          <div class="pk">
            <?php
            $pkSel = (int)($d['package'] ?? -1);
            if ($pkSel < 0 || pm_brand_of_type((string)($tpl['packages'][$pkSel]['type'] ?? '')) !== $vb) { // default to the first package of the brand on screen
                foreach ($tpl['packages'] as $pi => $pp) { if (pm_brand_of_type((string)($pp['type'] ?? '')) === $vb) { $pkSel = $pi; break; } }
            }
            foreach ($tpl['packages'] as $i => $pk): if (pm_brand_of_type((string)($pk['type'] ?? '')) !== $vb) continue; ?>
              <label class="opt"><span><input type="radio" name="package" value="<?= $i ?>" <?= $pkSel === $i ? 'checked' : '' ?> hidden>
                <b><?= pm_h($pk['name']) ?></b><small><?= pm_h($pk['suited']) ?></small></span>
                <span class="price" data-pk="<?= $i ?>"><?php if (($pk['type'] ?? '') === 'onboarding'): ?>Free<br><span class="muted">while onboarding is free</span><?php else: ?><?= pm_h(pm_money((float)$pk['setup'], $cur)) ?> setup<br><span class="muted"><?= pm_h(pm_money((float)$pk['monthly'], $cur)) ?> / month</span><?php endif; ?></span></label>
            <?php endforeach; ?>
          </div>
          <div class="pricebox">
            <div class="row">
              <div><label>Setup fee for this client (<span class="curcode"><?= pm_h($qc['code']) ?></span>)</label><input type="number" min="0" step="any" name="price_setup" id="priceSetup" value="<?= $v('price_setup') ?>"></div>
              <div><label>Monthly fee for this client (<span class="curcode"><?= pm_h($qc['code']) ?></span>)</label><input type="number" min="0" step="any" name="price_monthly" id="priceMonthly" value="<?= $v('price_monthly') ?>"></div>
            </div>
            <div class="pricebar">
              <button class="btn small" name="do" value="save_prices" formnovalidate title="Use these two prices for this package from now on (Template and prices)">Make these the package's standard prices</button>
            </div>
            <div class="mt-2"><label>Show prices in the quotation as</label>
              <select name="price_mode"><option value="exact" <?= ($d['price_mode'] ?? 'exact') === 'exact' ? 'selected' : '' ?>>Exact amounts</option><option value="from" <?= ($d['price_mode'] ?? '') === 'from' ? 'selected' : '' ?>>"From" prices (final price confirmed before they sign)</option></select></div>
            <p class="hint">Prices fill in from the package you pick. Change them to quote this client differently; the PDF shows the price you enter here.</p>
            <?php if ($vb === 'travel'): ?><label class="check"><input type="checkbox" name="charge" value="1" <?= (array_key_exists('charge', $d) ? !empty($d['charge']) : !empty($settings['travel']['charging'])) ? 'checked' : '' ?>> Charge for onboarding <span class="muted">(unticked: the proposal says Free, no listing fee, no commission)</span></label><?php endif; ?>
          </div>
        </div>

        <details class="card"<?= array_filter((array)($d['extra_price'] ?? [])) || array_filter((array)($d['extras'] ?? [])) || (float)($d['discount_setup'] ?? 0) || (float)($d['discount_monthly'] ?? 0) ? ' open' : '' ?>><summary>Extras and discount (optional)</summary>
          <?php foreach ($tpl['extras'] as $i => $ex): if ($ex['period'] === 'note') continue; ?>
            <div class="ex"><span><?= pm_h($ex['name']) ?></span>
              <span class="fee"><input type="number" min="0" step="any" name="extra_price[<?= $i ?>]" value="<?= pm_h((string)($d['extra_price'][$i] ?? '')) ?>" title="Price"><small><?= $ex['period'] === 'month' ? 'per month' : 'once' ?></small></span>
              <input type="number" min="0" step="1" name="extras[<?= $i ?>]" value="<?= (int)($d['extras'][$i] ?? 0) ?>" title="Quantity"></div>
          <?php endforeach; ?>
          <div class="row mt-3">
            <div><label>Discount on setup (%)</label><input type="number" min="0" max="100" step="any" name="discount_setup" value="<?= $v('discount_setup', '0') ?>"></div>
            <div><label>Discount on monthly (%)</label><input type="number" min="0" max="100" step="any" name="discount_monthly" value="<?= $v('discount_monthly', '0') ?>"></div>
          </div>
        </details>

        <div class="card"><h2>Document</h2>
          <div class="seg">
            <?php foreach (['pitch' => 'Pitch only', 'contract' => 'Contract only', 'both' => 'Pitch + contract'] as $k => $l): ?>
              <label><input type="radio" name="doc_type" value="<?= $k ?>" <?= ($d['doc_type'] ?? 'both') === $k ? 'checked' : '' ?>><?= $l ?></label>
            <?php endforeach; ?>
          </div><br>
          <div class="row">
            <div><label>Proposal date</label><input type="date" name="date" value="<?= $v('date', date('Y-m-d')) ?>"></div>
            <div><label>Proposed start date</label><input type="date" name="start_date" value="<?= $v('start_date') ?>"></div>
          </div><br>
          <label>Personal note at the top of the pitch (optional)</label>
          <textarea name="personal_note" rows="2" placeholder="e.g. Following our meeting on Tuesday, here is how the system would run your lodge and bar."><?= $v('personal_note') ?></textarea>
        </div>

        <?php
        $selPk = $tpl['packages'][$pkSel] ?? [];
        $selLine = pm_apply_line($tpl, (string)($selPk['type'] ?? ''));
        $ea = $d['ai'] ?? null;
        $eaPains = $ea ? $ea['pain_points'] : array_map(fn($x) => ['pain' => $x['pain'], 'cost' => $x['cost'], 'fix' => $x['fix'], 'fact' => ''], array_slice($selLine['pain_points'] ?? [], 0, 3));
        ?>
        <details class="card" <?= $ea ? 'open' : '' ?>><summary class="sum">Edit the proposal wording before it goes out (optional)</summary>
          <p class="hint">Change anything the client will read. Tick the box to use your version; leave it unticked to use the standard wording. Use "Preview PDF" to check.</p>
          <label class="check"><input type="checkbox" name="edit_use" value="1" <?= $ea ? 'checked' : '' ?>> Use my edited wording below</label>
          <label class="mt-2">Cover line</label><input type="text" name="edit[cover_hook]" value="<?= pm_h($ea['cover_hook'] ?? $selLine['cover_hook'] ?? '') ?>">
          <label class="mt-2">Introduction</label><textarea name="edit[intro]" rows="2"><?= pm_h($ea['intro'] ?? $selLine['intro'] ?? '') ?></textarea>
          <label class="mt-2">What we understand about them (one per line)</label><textarea name="edit[what_we_know]" rows="3"><?= pm_h(implode("\n", $ea['what_we_know'] ?? [])) ?></textarea>
          <label class="mt-2">Their problems (one per line: problem | what it costs them | how we fix it | what we know that shows it)</label>
          <textarea name="edit[pain_points]" rows="5"><?= pm_h(pm_rows_to_text($eaPains, ['pain', 'cost', 'fix', 'fact'])) ?></textarea>
          <label class="mt-2">What they gain (one per line)</label><textarea name="edit[gains]" rows="3"><?= pm_h(implode("\n", $ea['gains'] ?? [])) ?></textarea>
        </details>

        <div class="card"><h2>Email</h2>
          <div class="row">
            <div><label>CC (optional)</label><input type="text" name="cc" value="<?= $v('cc') ?>" placeholder="colleague@example.com"></div>
            <?php $pkEmails = pm_apply_line($tpl, (string)($tpl['packages'][$pkSel]['type'] ?? ''))['emails']; ?>
            <div><label>Subject</label><input type="text" name="subject" value="<?= pm_h($d['subject'] ?? $pkEmails[$d['doc_type'] ?? 'both']['subject']) ?>"></div>
          </div><br>
          <label>Message</label>
          <textarea name="body" rows="14"><?= pm_h($d['body'] ?? $pkEmails[$d['doc_type'] ?? 'both']['body']) ?></textarea>
          <p class="hint">The message changes with the document type above. Words in braces fill in automatically when it is sent, e.g. {business} {contact} {monthly} {daily} {pain_title} {signature}. Edit freely for this client.</p>
        </div>
      </div>

      <div class="sticky">
        <div class="card"><h2>Quotation</h2>
          <div class="total"><span>Setup (once)</span><span id="tSetup">—</span></div>
          <div class="total"><span>Monthly</span><span id="tMonthly">—</span></div>
          <div class="total big"><span>First year</span><span id="tYear">—</span></div>
        </div>
        <div class="card">
          <button class="btn" name="do" value="polish" formnovalidate title="Rewrites the cover line, problems and email for this client, then reviews them like a sceptical buyer">Tailor with AI (pitch perfect)</button>
          <?php if (!empty($d['ai'])): ?><label class="check mt-0 mb-2"><input type="checkbox" name="clear_ai" value="1"> Remove the AI tailoring (use the standard wording)</label><?php endif; ?>
          <button class="btn" name="do" value="preview" formtarget="_blank">Preview PDF</button>
          <button class="btn" name="do" value="download">Generate and download</button>
          <button class="btn primary" name="do" value="email" onclick="return confirmSend()">Generate and email to client</button>
          <p class="hint">Preview does not use up a reference number. Download and email do, and are saved in History.</p>
        </div>
      </div>
    </div>
  </form>
  <form method="post" class="mt-0"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="clear"><button class="btn small">Clear form</button></form>
  <script>
  const PK = <?= json_encode(array_map(fn($p) => [(float)$p['setup'], (float)$p['monthly']], $tpl['packages'])) ?>;
  const PKT = <?= json_encode(array_map(fn($p) => (string)($p['type'] ?? ''), $tpl['packages'])) ?>;
  const EX = <?= json_encode(array_map(fn($e) => [(float)$e['price'], $e['period']], $tpl['extras'])) ?>;
  const CURS = <?= json_encode(array_column($settings['currencies'], null, 'code')) ?>;
  let CUR = document.getElementById('qcur').value;
  const roundTo = (v, step) => step >= 1 ? Math.round(v / step) * step : Math.round(v * 100) / 100;
  const conv = v => roundTo(v * (+document.getElementById('qrate').value || 0), +((CURS[CUR] || {}).round || 1));
  const fmt = n => CUR + ' ' + (Math.round(n) === Math.round(n * 100) / 100 ? Math.round(n).toLocaleString('en-US') : n.toLocaleString('en-US', {minimumFractionDigits: 2, maximumFractionDigits: 2}));
  function recalc() {
    const f = document.getElementById('pf');
    const i = +(f.querySelector('input[name=package]:checked') || {value: 0}).value;
    const ps = f.price_setup.value, pm = f.price_monthly.value;
    let s = ps !== '' ? +ps : (PK[i] ? conv(PK[i][0]) : 0), m = pm !== '' ? +pm : (PK[i] ? conv(PK[i][1]) : 0);
    EX.forEach((e, k) => { const el = f.querySelector(`[name="extras[${k}]"]`); if (!el) return; const q = Math.max(0, +el.value || 0);
      const pe = f.querySelector(`[name="extra_price[${k}]"]`); const unit = pe && pe.value !== '' ? +pe.value : conv(e[0]);
      if (e[1] === 'month') m += q * unit; else if (e[1] === 'once') s += q * unit; });
    s *= 1 - Math.min(100, +f.discount_setup.value || 0) / 100;
    m *= 1 - Math.min(100, +f.discount_monthly.value || 0) / 100;
    tSetup.textContent = fmt(s); tMonthly.textContent = fmt(m); tYear.textContent = fmt(s + 12 * m);
  }
  function confirmSend() {
    const e = document.getElementById('pf').email.value.trim();
    if (!e) { alert('Add the client\'s email address first.'); return false; }
    return confirm('Generate the PDF and email it to ' + e + '?');
  }
  function fillPackagePrice() {
    const f = document.getElementById('pf');
    const i = +(f.querySelector('input[name=package]:checked') || {value: 0}).value;
    if (PK[i]) { f.price_setup.value = conv(PK[i][0]); f.price_monthly.value = conv(PK[i][1]); }
  }
  function fillAllPrices(keepClientPrices) {
    const f = document.getElementById('pf');
    document.querySelectorAll('.curcode').forEach(el => el.textContent = CUR);
    document.querySelectorAll('[data-pk]').forEach(el => { const k = +el.dataset.pk;
      el.innerHTML = PKT[k] === 'onboarding' ? 'Free<br><span class="muted">while onboarding is free</span>' : fmt(conv(PK[k][0])) + ' setup<br><span class="muted">' + fmt(conv(PK[k][1])) + ' / month</span>'; });
    EX.forEach((e, k) => { const pe = f.querySelector(`[name="extra_price[${k}]"]`); if (pe && (!keepClientPrices || pe.value === '')) pe.value = conv(e[0]); });
    if (!keepClientPrices || f.price_setup.value === '') fillPackagePrice();
    recalc();
  }
  document.getElementById('qcur').addEventListener('change', e => {
    CUR = e.target.value; document.getElementById('qrate').value = (CURS[CUR] || {}).rate || 1; fillAllPrices(false); });
  document.getElementById('qrate').addEventListener('change', () => fillAllPrices(false));
  const BASE = <?= json_encode($settings['currency']) ?>, qmpu = document.getElementById('qmpu'), qbox = document.getElementById('qratebox');
  function syncRate() { const r = +document.getElementById('qrate').value || 1; qmpu.value = Math.round(100 / r) / 100; qbox.hidden = (CUR === BASE); document.getElementById('qcode').textContent = CUR; }
  document.getElementById('qcur').addEventListener('change', syncRate);
  qmpu.addEventListener('input', () => { const v = +qmpu.value; if (v > 0) { document.getElementById('qrate').value = 1 / v; fillAllPrices(false); } });
  document.querySelectorAll('#pf input[name=package]').forEach(r => r.addEventListener('change', () => { fillPackagePrice(); recalc(); }));
  fillAllPrices(true);
  const PKMAIL = <?= json_encode(array_map(fn($p) => pm_apply_line($tpl, (string)($p['type'] ?? ''))['emails'], $tpl['packages']), JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  let EMAILS = PKMAIL[+((document.querySelector('#pf input[name=package]:checked') || {value: 0}).value)] || <?= json_encode($tpl['emails'], JSON_HEX_TAG | JSON_HEX_AMP) ?>;
  document.querySelectorAll('#pf input[name=package]').forEach(r => r.addEventListener('change', () => { // new package: swap to its email unless you edited it
    const f = document.getElementById('pf'), t = (document.querySelector('#pf input[name=doc_type]:checked') || {value: 'both'}).value, old = EMAILS[t] || {}, nx = PKMAIL[+r.value] || EMAILS;
    if (f.subject.value === old.subject || f.subject.value.trim() === '') f.subject.value = nx[t].subject;
    if (f.body.value === old.body || f.body.value.trim() === '') f.body.value = nx[t].body;
    EMAILS = nx;
  }));
  let lastType = (document.querySelector('#pf input[name=doc_type]:checked') || {value: 'both'}).value;
  document.querySelectorAll('#pf input[name=doc_type]').forEach(r => r.addEventListener('change', () => {
    const f = document.getElementById('pf'), t = r.value, old = EMAILS[lastType] || {};
    // Swap to the new type's email unless you have edited the text for this client.
    if (f.subject.value === old.subject || f.subject.value.trim() === '') f.subject.value = EMAILS[t].subject;
    if (f.body.value === old.body || f.body.value.trim() === '') f.body.value = EMAILS[t].body;
    lastType = t;
  }));
  document.getElementById('pf').addEventListener('input', recalc);
  recalc();
  </script>

<?php elseif ($tab === 'template'): ?>
  <?= pm_ui_head('Proposals', 'The wording, prices and packages every proposal is built from.') ?>
  <?= pm_ui_strip('template') ?>
  <p class="sub">Everything the PDF says. Change prices, wording or terms here; every new PDF uses them straight away.</p>
  <form method="post">
    <input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="template">
    <div class="card"><h2>Packages and prices</h2>
      <?= pm_rows_hide_other_brands(pm_rows_editor('packages', ['name' => ['Package', 'text', '20%'], 'type' => ['Business type', pm_types(), '16%'], 'suited' => ['Suited to', 'text', '32%'], 'setup' => ['Setup (' . $cur . ')', 'number', '14%'], 'monthly' => ['Monthly (' . $cur . ')', 'number', '14%']], $tpl['packages'], 'Add package'), $vb) ?>
    </div>
    <div <?= $vb === 'travel' ? 'hidden' : '' ?>><?php /* the industry-system wording is ProManaged IT's: it stays in the form for Travel Malawi but is not shown */ ?>
    <div class="card"><h2>Extras</h2>
      <?= pm_rows_editor('extras', ['name' => ['Extra', 'text', '38%'], 'price' => ['Price', 'number', '12%'], 'period' => ['Charged', ['month' => 'Per month', 'once' => 'Once', 'note' => 'Text only'], '14%'], 'note' => ['Fee wording', 'text', '32%']], $tpl['extras'], 'Add extra') ?>
      <p class="hint">"Per month" and "Once" extras can be added to a quote with a quantity. "Text only" just appears in the price list.</p>
      <br><label>Note under the fees</label><textarea name="tpl[fees_note]" rows="3"><?= pm_h($tpl['fees_note']) ?></textarea>
    </div>
    <div class="card"><h2>Cover</h2>
      <div class="row"><div><label>Title</label><input type="text" name="tpl[title]" value="<?= pm_h($tpl['title']) ?>"></div>
        <div><label>Offer valid for (days)</label><input type="number" name="tpl[valid_days]" value="<?= (int)$tpl['valid_days'] ?>"></div></div><br>
      <label>Introduction</label><textarea name="tpl[intro]" rows="3"><?= pm_h($tpl['intro']) ?></textarea>
    </div>
    <div class="card"><h2>Pain points (the pitch opens with these)</h2>
      <div class="row"><div><label>Line on the cover</label><textarea name="tpl[cover_hook]" rows="2"><?= pm_h($tpl['cover_hook']) ?></textarea></div>
        <div><label>Section title</label><input type="text" name="tpl[pain_title]" value="<?= pm_h($tpl['pain_title']) ?>"><label class="mt-2">Introduction</label><textarea name="tpl[pain_intro]" rows="2"><?= pm_h($tpl['pain_intro']) ?></textarea></div></div><br>
      <?= pm_rows_editor('pain_points', ['type' => ['Shown to', ['all' => 'Everyone'] + pm_types(), '14%'], 'pain' => ['The leak', 'textarea', '22%'], 'cost' => ['What it costs them', 'textarea', '34%'], 'fix' => ['How it stops', 'textarea', '26%']], $tpl['pain_points'], 'Add pain point') ?>
      <p class="hint">The PDF shows the client's own business type first, then the "Everyone" points, up to 8 in total. The first one for their type also goes into the pitch email.</p>
      <br><label>Line under the daily cost in the quotation</label><input type="text" name="tpl[anchor_note]" value="<?= pm_h($tpl['anchor_note']) ?>">
    </div>
    <div class="card"><h2>What changes on day one</h2>
      <label>Section title</label><input type="text" name="tpl[benefits_title]" value="<?= pm_h($tpl['benefits_title'] ?? 'What changes on day one') ?>"><br><br>
      <?= pm_rows_editor('benefits', [0 => ['Heading', 'text', '26%'], 1 => ['Text', 'textarea', '54%'], 2 => ['Shown to', ['all' => 'Everyone'] + pm_types(), '16%']], $tpl['benefits'], 'Add point') ?>
    </div>
    <div class="card"><h2>What is included</h2>
      <label>Business-type columns (comma separated)</label>
      <input type="text" name="tpl[module_columns]" value="<?= pm_h(implode(', ', $tpl['module_columns'])) ?>">
      <p class="hint">After changing the columns, save once so the grid below shows the right number of columns.</p><br>
      <?php $mc = [0 => ['Area', 'text', '18%'], 1 => ['What it covers', 'textarea', '30%']];
      foreach ($tpl['module_columns'] as $ci => $cn) { $mc[2 + $ci] = [$cn, ['' => '—', 'Yes' => 'Yes', 'Optional' => 'Optional'], (int)floor(48 / max(1, count($tpl['module_columns']))) . '%']; }
      echo pm_rows_editor('modules', $mc, $tpl['modules'], 'Add area'); ?>
    </div>
    <div class="card"><h2>Getting started</h2>
      <?= pm_rows_editor('steps', [0 => ['Step', 'text', '22%'], 1 => ['When', 'text', '14%'], 2 => ['What happens', 'textarea', '60%']], $tpl['steps'], 'Add step') ?>
      <br><label>Note under the steps</label><textarea name="tpl[steps_note]" rows="2"><?= pm_h($tpl['steps_note']) ?></textarea>
    </div>
    <div class="card"><h2>Support</h2>
      <label>Introduction</label><textarea name="tpl[support_intro]" rows="2"><?= pm_h($tpl['support_intro']) ?></textarea><br><br>
      <?= pm_rows_editor('support', [0 => ['Priority', 'text', '14%'], 1 => ['Example', 'textarea', '40%'], 2 => ['First response', 'text', '20%'], 3 => ['Target fix', 'text', '20%']], $tpl['support'], 'Add level') ?>
      <br><label>Note under the table</label><textarea name="tpl[support_note]" rows="2"><?= pm_h($tpl['support_note']) ?></textarea>
    </div>
    <div class="card"><h2>Terms of service</h2>
      <?= pm_rows_editor('terms', [0 => ['Clause', 'text', '20%'], 1 => ['Wording', 'textarea', '76%']], $tpl['terms'], 'Add clause') ?>
    </div>
    <div class="card"><h2>Emails</h2>
      <p class="hint mt-0">One email per document type. Placeholders: {business} {contact} {reference} {package} {setup} {monthly} {daily} {first_year} {valid_until} {type_plural} {pain_title} {pain_cost} {or_call} {signature}</p>
      <?php foreach (['pitch' => 'Pitch only', 'contract' => 'Contract only', 'both' => 'Pitch + contract'] as $ek => $el): ?>
        <br><label><b><?= $el ?></b> &middot; subject</label><input type="text" name="tpl[emails][<?= $ek ?>][subject]" value="<?= pm_h($tpl['emails'][$ek]['subject']) ?>">
        <label class="mt-2">Message</label><textarea name="tpl[emails][<?= $ek ?>][body]" rows="12" data-chat="tpl_proposal"><?= pm_h($tpl['emails'][$ek]['body']) ?></textarea>
      <?php endforeach; ?>
    </div>
    </div>
    <button class="btn primary" style="max-width:260px">Save template</button>
  </form>

  <h1 class="mt-6"><?= $vb === 'travel' ? 'Stay onboarding wording' : 'Business lines' ?></h1>
  <p class="sub">The wording above is for the industry management system. Packages for our other lines (software, websites, hardware, IT support) use their own wording below. Review every commitment, timeline and clause before you send one.</p>
  <?php foreach (pm_line_names() as $ln => $lname): if (($ln === 'onboarding') !== ($vb === 'travel')) continue; $L = $tpl['lines'][$ln]; ?>
  <details class="card flush"><summary class="sum"><?= pm_h($lname) ?></summary>
    <form method="post" class="flush-body"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="lines"><input type="hidden" name="line" value="<?= $ln ?>">
      <?php foreach (PM_LINE_TEXT as $k => $lab): ?><label class="mt-2"><?= pm_h($lab) ?></label><textarea name="ln[<?= $k ?>]" rows="<?= in_array($k, ['intro', 'fees_note', 'steps_note', 'support_note', 'pain_intro'], true) ? 3 : 1 ?>"><?= pm_h((string)($L[$k] ?? '')) ?></textarea><?php endforeach; ?>
      <label class="check mt-2"><input type="checkbox" name="ln[show_first_year]" value="1" <?= ($L['show_first_year'] ?? true) ? 'checked' : '' ?>> Show "first-year cost" under the quotation</label>
      <?php foreach (PM_LINE_LISTS as $k => [$lab, $cols]): ?><label class="mt-2"><?= pm_h($lab) ?></label><textarea name="ln[<?= $k ?>]" rows="<?= max(3, min(9, count($L[$k] ?? []) + 1)) ?>"><?= pm_h(pm_rows_to_text($L[$k] ?? [], $cols)) ?></textarea><?php endforeach; ?>
      <?php foreach (['pitch' => 'Pitch only', 'contract' => 'Contract only', 'both' => 'Pitch + contract'] as $ek => $el): ?>
        <label class="mt-3"><b>Email: <?= $el ?></b> &middot; subject</label><input type="text" name="ln[emails][<?= $ek ?>][subject]" value="<?= pm_h($L['emails'][$ek]['subject'] ?? '') ?>">
        <textarea class="mt-1" name="ln[emails][<?= $ek ?>][body]" rows="9" data-chat="tpl_proposal"><?= pm_h($L['emails'][$ek]['body'] ?? '') ?></textarea>
      <?php endforeach; ?>
      <div class="mt-3" style="display:flex;gap:8px"><button class="btn primary" style="max-width:240px">Save <?= pm_h($lname) ?></button></div>
    </form>
    <form method="post" class="flush-body" onsubmit="return confirm('Put this line wording back to the original?')"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reset_line"><input type="hidden" name="line" value="<?= $ln ?>"><button class="btn small">Reset to original</button></form>
  </details>
  <?php endforeach; ?>

<?php elseif ($tab === 'home'): require __DIR__ . '/view_home.php'; ?>

<?php elseif ($tab === 'agents'): require __DIR__ . '/view_agents.php'; ?>

<?php elseif ($tab === 'targeting'): require __DIR__ . '/view_sales_targeting.php'; ?>

<?php elseif ($tab === 'whatsapp'): require __DIR__ . '/view_whatsapp.php'; ?>

<?php elseif ($tab === 'mailbox'): require __DIR__ . '/view_mailbox.php'; ?>

<?php elseif ($tab === 'social'): $sv = (string)($_GET['view'] ?? ''); require pm_social_view_file($sv); ?>

<?php elseif ($tab === 'settings'): require __DIR__ . '/view_settings.php'; ?>

<?php elseif ($tab === 'business'): require __DIR__ . '/view_business.php'; ?>

<?php elseif ($tab === 'audit'): require __DIR__ . '/view_audit.php'; ?>

<?php elseif ($tab === 'guide'): require __DIR__ . '/view_guide.php'; ?>

<?php elseif (defined('PM_PANEL')): // S10: any other tab would be the History list below; inside the panel it is the Billing note ?>
  <?= pm_ui_head('Proposals', 'Quotations and agreements.') ?>
  <?= pm_page_billing_note() ?>

<?php else: ?>
  <?= pm_ui_head('Proposals', 'Every proposal you downloaded or emailed. Open the PDF, or load it back into the form to send an updated version.') ?>
  <?= pm_ui_strip('history') ?>
  <div class="card">
  <?php $history = array_filter($history, fn($h) => pm_brand_of_type((string)($tpl['packages'][(int)($h['proposal']['package'] ?? -1)]['type'] ?? '')) === $vb); ?>
  <?php if (!$history): ?><p class="muted">No <?= pm_h(pm_brand_name($vb)) ?> proposals yet.</p><?php else: ?>
    <table class="grid hist"><thead><tr><th>Reference</th><th>Date</th><th>Client</th><th>Package</th><th style="text-align:right">Setup</th><th style="text-align:right">Monthly</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($history as $i => $h): ?>
      <tr><td><b><?= pm_h($h['ref']) ?></b></td><td class="muted"><?= pm_h($h['when']) ?></td>
        <td><?= pm_h($h['business']) ?><br><span class="muted"><?= pm_h($h['contact']) ?></span></td>
        <td><?= pm_h($h['package']) ?></td>
        <td style="text-align:right"><?= pm_h(pm_money((float)$h['setup'], $h['currency'] ?? $cur)) ?></td>
        <td style="text-align:right"><?= pm_h(pm_money((float)$h['monthly'], $h['currency'] ?? $cur)) ?></td>
        <td><?php $signedRow = !empty($h['signed_file']); ?><span style="<?= $signedRow ? 'color:#1d6b3a;font-weight:600' : '' ?>"><?= pm_h($h['status']) ?></span>
          <?php if (!$signedRow && !empty($h['sign_url'])): ?><br><a class="muted t-xs" href="<?= pm_h($h['sign_url']) ?>" target="_blank">Signing link</a><?php endif; ?></td>
        <td style="white-space:nowrap">
          <?php if (!empty($h['signed_file']) && is_file(PM_OUT . '/' . $h['signed_file'])): ?><a class="btn small signed" href="?file=<?= urlencode($h['signed_file']) ?>" target="_blank">Signed copy</a><?php endif; ?>
          <?php if (is_file(PM_OUT . '/' . $h['file'])): ?><a class="btn small" href="?file=<?= urlencode($h['file']) ?>" target="_blank">Open</a><?php endif; ?>
          <form method="post" style="display:inline"><input type="hidden" name="csrf" value="<?= $csrf ?>"><input type="hidden" name="action" value="reuse"><input type="hidden" name="i" value="<?= $i ?>"><button class="btn small">Use again</button></form>
          <?= pm_adm_btn($csrf, 'proposal', ['i' => $i, 'back' => 'history'], 'Remove proposal ' . $h['ref'] . ' from the history? The PDF files are kept.') ?>
        </td></tr>
    <?php endforeach; ?>
    </tbody></table>
  <?php endif; ?>
  </div>
<?php endif; ?>
