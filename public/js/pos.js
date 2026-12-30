// POS till. Everything shown here is a preview: the server recalculates and re-checks every sale.
(function () {
  'use strict';
  var T = window.TILL;
  var $ = function (id) { return document.getElementById(id); };
  var cart = [], tab = 'product', picked = null, token = T.token, busy = false, savedId = null;

  // ---- money and maths (integer kobo, same rounding as the server) ----
  function money(k) {
    var s = (Math.abs(k) / 100).toLocaleString('en-NG', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    return (k < 0 ? '-₦' : '₦') + s;
  }
  function clean(v) { return String(v || '').replace(/[₦,\s]/g, ''); }
  function kobo(v) {
    var m = clean(v).match(/^(\d+)(?:\.(\d+))?$/);
    return m ? parseInt(m[1], 10) * 100 + parseInt(((m[2] || '') + '00').slice(0, 2), 10) : 0;
  }
  function milli(v) { var n = Number(clean(v)); return isFinite(n) ? Math.round(n * 1000) : 0; }
  function divRound(a, b) { return Math.floor((2 * a + b) / (2 * b)); }
  function lineTotal(l) { return Math.floor((l.price * milli(l.qty) + 500) / 1000); }
  // Quantities added up: 10 packs and 25 packs are 35 items.
  function itemCount() { return cart.reduce(function (s, l) { return s + milli(l.qty); }, 0) / 1000; }
  function totals() {
    var sub = cart.reduce(function (s, l) { return s + lineTotal(l); }, 0);
    var v = $('discount').value, disc = $('discount-type').value === 'percent'
      ? Math.floor(sub * Math.round((Number(clean(v)) || 0) * 100) / 10000) : kobo(v);
    disc = Math.min(disc, sub);
    var net = sub - disc, rate = Math.round(Number(T.tax.rate) * 1000), tax, total;
    if (T.tax.mode === 'inclusive') { tax = net - divRound(net * 100000, 100000 + rate); total = net; }
    else { tax = divRound(net * rate, 100000); total = net + tax; }
    return { sub: sub, disc: disc, tax: tax, total: total };
  }

  function el(tag, attrs, children) {
    var n = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') n.textContent = attrs[k];
      else if (k.slice(0, 2) === 'on') n.addEventListener(k.slice(2), attrs[k]);
      else n.setAttribute(k, attrs[k]);
    });
    (children || []).forEach(function (c) { n.appendChild(c); });
    return n;
  }
  function option(value, label) { return el('option', { value: value, text: label }); }
  function status(text, bad) { $('scan-status').hidden = !text; $('scan-status').textContent = text; $('scan-status').className = 'badge ' + (bad ? 'bad' : 'ok'); }
  function showError(text) { $('error').textContent = text || ''; $('error').hidden = !text; }

  // ---- product picker ----
  function fillCategories() {
    var sel = $('category');
    sel.innerHTML = '';
    sel.appendChild(option('', 'All Categories'));
    T.categories.filter(function (c) { return c.type === tab; }).forEach(function (c) { sel.appendChild(option(c.id, c.name)); });
  }
  function codes(p) {
    return [p.sku, p.barcode].concat((p.variants || []).reduce(function (a, v) { return a.concat([v.sku, v.barcode]); }, []))
      .filter(Boolean).map(function (c) { return String(c).toLowerCase(); });
  }
  function soldOut(p) { return p.type === 'product' && !T.negativeStock && p.stock <= 0; }
  function renderTiles() {
    var q = $('search').value.trim().toLowerCase(), cat = $('category').value;
    var list = (tab === 'product' ? T.products : T.services).filter(function (p) {
      if (cat && String(p.category) !== cat) return false;
      return !q || p.name.toLowerCase().indexOf(q) > -1 || codes(p).some(function (c) { return c.indexOf(q) > -1; });
    });
    var box = $('tiles');
    box.innerHTML = '';
    box.className = 'tiles' + (T.layout === 'classic' ? ' classic' : '');
    list.slice(0, 500).forEach(function (p) {
      var kids = [];
      if (p.image) kids.push(el('img', { src: p.image, alt: '' }));
      kids.push(el('b', { text: p.name }));
      var c = T.categories.find(function (x) { return x.id === p.category; });
      kids.push(el('span', { class: 'muted small', text: c ? c.name : '' }));
      kids.push(el('span', { class: 'price', text: money(p.price) }));
      if (p.type === 'product') kids.push(el('span', { class: 'small', text: soldOut(p) ? 'Out of stock' : 'Stock: ' + p.stock }));
      var tile = el('button', { type: 'button', class: 'tile', onclick: function () { openModal(p); } }, kids);
      if (soldOut(p)) tile.disabled = true;
      box.appendChild(tile);
    });
    if (!list.length) box.appendChild(el('p', { class: 'muted', text: 'Nothing matches.' }));
    if (list.length > 500) box.appendChild(el('p', { class: 'muted small', text: 'Showing 500 of ' + list.length + ' — search to narrow.' }));
  }

  // ---- add to cart ----
  // "Single Bottle", but a product counted in Cases is just "Cases".
  function single(unit) { return unit === 'Cases' ? unit : 'Single' + (unit ? ' ' + unit : ''); }
  function addLine(p, variant, tier, qty) {
    var key = [p.type, p.id, variant ? variant.id : '', tier ? tier.id : ''].join(':');
    var line = cart.find(function (l) { return l.key === key; });
    if (line) {
      line.qty = String((milli(line.qty) + milli(qty)) / 1000);
    } else {
      var list = tier ? tier.price : variant ? variant.price : p.price;
      cart.push({ key: key, type: p.type, id: p.id, variant_id: variant ? variant.id : null, bulk_id: tier ? tier.id : null,
        name: p.name + (variant ? ' (' + variant.label + ')' : ''),
        detail: tier ? tier.unit + ' of ' + tier.per : (p.type === 'service' ? 'Service' : single(p.unit)),
        list: list, price: list, priceText: null, qty: String(qty),
        isCase: !!tier || T.caseUnits.indexOf(p.unit) > -1 });
    }
    showError('');
    renderCart();
  }
  function openModal(p, variantId) {
    picked = p;
    $('m-name').textContent = p.name;
    var v = $('m-variant'); v.innerHTML = '';
    (p.variants || []).forEach(function (x) { v.appendChild(option(x.id, x.label + ' — stock ' + x.stock)); });
    if (variantId) v.value = variantId;
    $('m-variant-wrap').hidden = !(p.variants || []).length;
    var u = $('m-unit'); u.innerHTML = '';
    u.appendChild(option('', single(p.unit)));
    (p.bulk || []).forEach(function (t) { u.appendChild(option(t.id, t.unit + ' of ' + t.per + ' — ' + money(t.price))); });
    $('m-unit-wrap').hidden = !(p.bulk || []).length;
    $('m-qty').value = '1';
    modalPrice();
    $('modal').hidden = false;
    $('m-qty').focus();
  }
  function modalChoice() {
    var variant = (picked.variants || []).find(function (x) { return String(x.id) === $('m-variant').value; }) || null;
    var tier = (picked.bulk || []).find(function (x) { return String(x.id) === $('m-unit').value; }) || null;
    return { variant: variant, tier: tier };
  }
  function modalPrice() {
    var c = modalChoice();
    $('m-price').textContent = money(c.tier ? c.tier.price : c.variant ? c.variant.price : picked.price);
    $('m-stock').textContent = picked.type === 'product' ? 'Stock: ' + (c.variant ? c.variant.stock : picked.stock) + ' ' + picked.unit : '';
  }
  function closeModal() { $('modal').hidden = true; $('search').focus(); }

  // ---- cart ----
  function renderCart() {
    var box = $('lines');
    box.innerHTML = '';
    if (!cart.length) box.appendChild(el('p', { class: 'muted', text: 'Cart is empty' }));
    cart.forEach(function (l, i) {
      var total = el('b', { class: 'line-total', text: money(lineTotal(l)) });
      var qty = el('input', { type: 'text', inputmode: 'decimal', value: l.qty, 'aria-label': 'Quantity',
        oninput: function () { l.qty = this.value; total.textContent = money(lineTotal(l)); renderTotals(); } });
      var price = el('input', { type: 'text', inputmode: 'decimal', 'aria-label': 'Unit price',
        value: l.priceText !== null ? l.priceText : (l.price / 100).toFixed(2),
        oninput: function () { l.priceText = this.value; l.price = kobo(this.value); total.textContent = money(lineTotal(l)); renderTotals(); } });
      if (!T.canPrice || T.locked) price.readOnly = true;
      qty.readOnly = T.locked;
      var remove = el('button', { type: 'button', class: 'btn sm danger', text: '✕', 'aria-label': 'Remove ' + l.name,
        onclick: function () { cart.splice(i, 1); renderCart(); } });
      if (T.locked) remove.style.visibility = 'hidden';
      box.appendChild(el('div', { class: 'line' }, [
        el('div', { class: 'line-name' }, [el('b', { text: l.name }), el('span', { class: 'muted small', text: l.detail })]),
        qty, price, total, remove
      ]));
    });
    renderTotals();
  }
  function renderTotals() {
    var t = totals();
    $('t-items').textContent = itemCount();
    $('t-sub').textContent = money(t.sub);
    $('t-disc').textContent = money(-t.disc);
    $('t-taxlabel').textContent = (T.tax.name || 'Tax') + ' ' + Number(T.tax.rate) + '%' + (T.tax.mode === 'inclusive' ? ' (included)' : '');
    $('t-tax').textContent = money(t.tax);
    $('t-taxlabel').hidden = $('t-tax').hidden = !Number(T.tax.rate);
    $('t-total').textContent = money(t.total);
    renderDiscountHelp(t);
    renderBalance(t);
    $('complete').disabled = !cart.length || !T.canComplete || busy;
    $('save').disabled = $('preview').disabled = $('docket').disabled = !cart.length || busy;
    $('empty').disabled = (!cart.length && !savedId) || busy;
    $('loaded').hidden = !savedId;
  }

  // The highest discount for this cart and buyer. The server checks it again.
  function discountLimit() {
    if (!T.wholesale.length) return { percent: T.maxDiscount, text: 'Your limit: ' + T.maxDiscount + '%' };
    var b = buyer();
    if (b && b.price_group === 'retail') return { percent: 0, text: 'Retail customer: company price, no discount' };
    var cases = cart.reduce(function (s, l) { return s + (l.isCase ? milli(l.qty) : 0); }, 0) / 1000;
    var percent = T.wholesale.reduce(function (p, step) { return step.from <= cases ? step.percent : p; }, 0);
    return { percent: percent, offer: percent > 0, text: cases + ' crates/packs: discount up to ' + percent + '%' };
  }
  function renderDiscountHelp(t) {
    var limit = discountLimit(), box = $('discount-help');
    var over = t.sub && t.disc * 10000 > t.sub * Math.round(limit.percent * 100);
    box.textContent = limit.text + (over ? ' — this discount will be refused' : '');
    box.className = over ? 'err' : 'help';
    if (limit.offer) {
      box.appendChild(el('button', { type: 'button', class: 'btn sm', style: 'margin-left:8px', text: 'Apply ' + limit.percent + '%',
        onclick: function () { $('discount-type').value = 'percent'; $('discount').value = limit.percent; renderTotals(); } }));
    }
  }

  // ---- payment ----
  function isCredit() { return $('owing').checked || $('method').value === 'Credit Sale'; }
  function splitRows() {
    return Array.prototype.map.call($('split-rows').children, function (r) {
      return { method: r.querySelector('select').value, amount: r.querySelector('input').value };
    });
  }
  function addSplitRow() {
    var sel = el('select', {}, T.tenders.map(function (m) { return option(m, m); }));
    sel.selectedIndex = Math.min($('split-rows').children.length, T.tenders.length - 1);
    var row = el('div', { class: 'pos-row' }, [sel,
      el('input', { type: 'text', inputmode: 'decimal', placeholder: '0.00', oninput: renderTotals }),
      el('button', { type: 'button', class: 'btn sm', text: '✕', 'aria-label': 'Remove method', onclick: function () { row.remove(); renderTotals(); } })]);
    sel.addEventListener('change', renderTotals);
    $('split-rows').appendChild(row);
  }
  function buyer() {
    var id = $('customer').value;
    return T.customers.find(function (c) { return String(c.id) === id; }) || null;
  }
  // Store credit the buyer holds that this sale would use up.
  function creditUsed(total) {
    var b = buyer();
    return b && $('store-credit').checked ? Math.min(b.store_credit, total) : 0;
  }
  function syncStoreCredit() {
    var b = buyer(), has = !!(b && b.store_credit > 0);
    $('store-credit-wrap').hidden = !has;
    if (!has) $('store-credit').checked = false;
    $('store-credit-label').textContent = has ? 'Use store credit (' + money(b.store_credit) + ' available)' : '';
  }
  function renderBalance(t) {
    var due = t.total - creditUsed(t.total);
    var split = $('method').value === 'Split Payment';
    var raw = split ? null : $('paid').value.trim();
    var paid = split ? splitRows().reduce(function (s, r) { return s + kobo(r.amount); }, 0)
      : raw === '' ? (isCredit() ? 0 : due) : kobo(raw);
    var diff = paid - due;
    $('balance-label').textContent = diff < 0 ? (isCredit() ? 'Will be owed' : 'Balance due') : 'Change';
    $('balance').textContent = money(Math.abs(diff));
  }
  function syncPayment() {
    var m = $('method').value, credit = isCredit();
    $('split').hidden = m !== 'Split Payment';
    $('paid-row').hidden = m === 'Split Payment';
    $('deposit-row').hidden = m !== 'Credit Sale';
    $('owing-wrap').hidden = m === 'Credit Sale' || T.methods.indexOf('Credit Sale') < 0;
    $('paid').placeholder = credit ? 'Paid now (0 if nothing)' : 'Exact amount';
    $('due-row').hidden = !credit;
    $('code-row').hidden = !(credit && T.needsCode);
    if (m === 'Split Payment' && !$('split-rows').children.length) { addSplitRow(); addSplitRow(); }
    renderTotals();
  }

  // ---- customers ----
  function renderCustomers(selected) {
    var q = $('customer-search').value.trim().toLowerCase(), sel = $('customer');
    var keep = selected !== undefined ? String(selected) : sel.value;
    sel.innerHTML = '';
    sel.appendChild(option('', 'Select a salesman'));
    T.customers.forEach(function (c) {
      if (q && String(c.id) !== keep && (c.name + ' ' + (c.phone || '')).toLowerCase().indexOf(q) < 0) return;
      sel.appendChild(option(c.id, c.name + (c.phone ? ' · ' + c.phone : '') + (c.status === 'blocked' ? ' (blocked)' : '')));
    });
    sel.value = keep;
    if (sel.selectedIndex < 0) sel.value = '';
    syncStoreCredit();
  }

  // ---- server ----
  function post(url, body, method) {
    return fetch(url, {
      method: method || 'POST', credentials: 'same-origin', body: method === 'GET' ? undefined : JSON.stringify(body),
      headers: { 'Content-Type': 'application/json', 'Accept': 'application/json',
        'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }
    }).then(function (res) {
      return res.json().catch(function () { return {}; }).then(function (data) {
        if (res.ok) return data;
        if (res.status === 419) throw new Error('Your session expired. Reload the page and sign in again.');
        var first = data.errors && Object.keys(data.errors)[0];
        throw new Error(first ? data.errors[first][0] : data.message || 'Something went wrong. Check Sales before trying again.');
      });
    });
  }
  function items() {
    return cart.map(function (l) {
      return { type: l.type, id: l.id, variant_id: l.variant_id, bulk_id: l.bulk_id, qty: l.qty,
        price: l.priceText !== null ? l.priceText : null };
    });
  }

  // ---- save, load, preview, delete ----
  function reset() {
    cart = []; savedId = null;
    ['discount', 'note', 'accountant-note', 'paid', 'code', 'customer-search'].forEach(function (id) { $(id).value = ''; });
    $('owing').checked = false; $('method').selectedIndex = 0;
    $('split-rows').innerHTML = '';
    showError(''); renderCustomers(''); renderCart(); syncPayment();
  }
  function showCount(n) { $('saved-count').textContent = n ? '(' + n + ')' : ''; }
  // A docket is a saved cart with its slip printed, so the code on it can be loaded.
  function save(docket) {
    if (busy || !cart.length) return;
    if (!$('customer').value) return showError('Choose a salesman first.');
    busy = true; showError(''); renderTotals();
    post(T.urls.saved, { saved_id: savedId, items: items(), customer_id: $('customer').value || null,
      discount_type: $('discount-type').value, discount_value: $('discount').value, note: $('note').value
    }).then(function (res) {
      busy = false; reset(); showCount(res.waiting); status('Sale saved' + (T.codes ? ' — ' + res.code : ''));
      if (docket === true) window.location.href = res.docket;
    }).catch(function (e) {
      busy = false; showError(e.message); renderTotals();
    });
  }
  // A saved line becomes a cart line at today's price, unless a price was typed for it.
  function rebuild(item) {
    var p = (item.type === 'service' ? T.services : T.products).find(function (x) { return x.id === Number(item.id); });
    if (!p) return null;
    var variant = (p.variants || []).find(function (x) { return x.id === Number(item.variant_id); }) || null;
    var tier = (p.bulk || []).find(function (x) { return x.id === Number(item.bulk_id); }) || null;
    if (((p.variants || []).length && !variant) || (item.bulk_id && !tier)) return null;
    cart = [];
    addLine(p, variant, tier, item.qty);
    var line = cart[0];
    if (item.price !== null && item.price !== undefined) { line.priceText = String(item.price); line.price = kobo(item.price); }
    return line;
  }
  function loadSaved(saved) {
    if (cart.length && saved.id !== savedId && !window.confirm('Replace the cart on screen with this saved sale?')) return;
    var before = cart, lines = saved.cart.items.map(rebuild);
    if (lines.indexOf(null) > -1) {
      cart = before; renderCart(); $('saved-modal').hidden = true;
      return showError(T.locked ? 'An item in this sale can no longer be sold. Ask the Store Keeper to save the sale again.'
        : 'An item in that saved sale is not on this screen. Reload the page and load it again.');
    }
    reset();
    cart = lines; savedId = saved.id;
    var c = saved.customer;
    if (c) {
      if (!T.customers.some(function (x) { return x.id === c.id; })) T.customers.push(c);
      renderCustomers(c.id);
    }
    $('discount-type').value = saved.cart.discount_type || 'percent';
    $('discount').value = saved.cart.discount_value || '';
    $('note').value = saved.cart.note || '';
    $('saved-modal').hidden = true;
    renderCart(); syncPayment();
  }
  function findByCode() {
    var code = $('saved-code').value.trim();
    if (!code) return;
    post(T.urls.saved + '?code=' + encodeURIComponent(code), null, 'GET').then(function (list) {
      if (!list.length) return status('No saved sale has that code', true), $('saved-code').select();
      loadSaved(list[0]);
    }).catch(function (e) { showError(e.message); });
  }
  function openSaved() {
    var box = $('saved-list');
    $('saved-code').value = '';
    box.innerHTML = '';
    box.appendChild(el('p', { class: 'muted', text: 'Loading…' }));
    $('saved-modal').hidden = false;
    post(T.urls.saved, null, 'GET').then(function (list) {
      box.innerHTML = '';
      showCount(list.length);
      if (!list.length) box.appendChild(el('p', { class: 'muted', text: 'No saved sales.' }));
      list.forEach(function (s) {
        box.appendChild(el('div', { class: 'saved-row' }, [
          el('div', {}, [el('b', { text: (s.customer ? s.customer.name : 'No salesman') + ' · ' + money(s.total) }),
            el('div', { class: 'muted small', text: (T.codes ? s.code + ' · ' : '') + 'Saved by ' + s.by + ' · ' + s.at })]),
          el('button', { type: 'button', class: 'btn sm primary', text: 'Load', onclick: function () { loadSaved(s); } })
        ]));
      });
    }).catch(function (e) { box.innerHTML = ''; box.appendChild(el('p', { class: 'err', text: e.message })); });
  }
  function preview() {
    var t = totals(), box = $('preview-body'), b = buyer();
    var row = function (label, value, extra) {
      box.appendChild(el('div', { class: 'saved-row' + (extra || '') }, [el('div', { text: label }), el('b', { text: value })]));
    };
    box.innerHTML = '';
    $('p-who').textContent = b ? b.name : 'No salesman';
    cart.forEach(function (l) { row(l.name + ' — ' + l.detail + ' · ' + l.qty + ' × ' + money(l.price), money(lineTotal(l))); });
    row('Total items', itemCount());
    row('Subtotal', money(t.sub));
    if (t.disc) row('Discount', money(-t.disc));
    if (t.tax) row(T.tax.name || 'Tax', money(t.tax));
    row('Total', money(t.total), ' total');
    $('preview-modal').hidden = false;
  }
  function deleteCart() {
    var forGood = savedId && T.canDelete;
    if (busy || !window.confirm(forGood ? 'Delete this saved sale for good?'
      : savedId ? 'Clear the screen? The saved sale stays in the list.' : 'Delete everything in the cart?')) return;
    if (!forGood) return reset();
    post(T.urls.saved + '/' + savedId, {}, 'DELETE').then(function (res) { reset(); showCount(res.waiting); })
      .catch(function (e) { showError(e.message); });
  }

  function complete() {
    if (busy || !cart.length) return;
    if (!$('customer').value) return showError('Choose a salesman first.');
    var t = totals(), m = $('method').value;
    var body = {
      token: token,
      saved_id: savedId,
      items: items(),
      expected_total: t.total,
      customer_id: $('customer').value || null,
      use_store_credit: $('store-credit').checked,
      discount_type: $('discount-type').value,
      discount_value: $('discount').value,
      method: m,
      amount_paid: m === 'Split Payment' ? null : $('paid').value,
      deposit_method: $('deposit-method').value,
      payments: m === 'Split Payment' ? splitRows() : [],
      on_credit: isCredit(),
      due_date: isCredit() ? $('due').value || null : null,
      sale_date: $('backdate').checked ? $('sale-date').value || null : null,
      auth_code: $('code').value,
      note: $('note').value,
      accountant_note: $('accountant-note').value
    };
    busy = true; showError(''); renderTotals();
    post(T.urls.complete, body).then(function (sale) {
      window.location.href = sale.receipt;
    }).catch(function (e) {
      busy = false; showError(e.message); renderTotals();
    });
  }

  // ---- wiring ----
  T.methods.forEach(function (m) { $('method').appendChild(option(m, m)); });
  if (T.methods.indexOf('Cash') > -1) $('method').value = 'Cash';
  T.tenders.forEach(function (m) { $('deposit-method').appendChild(option(m, m)); });
  $('customer-new').hidden = !T.canAddCustomer;
  $('backdate-wrap').hidden = !T.canBackdate;
  // Someone who does not take payment only builds the cart and saves it.
  $('pay').hidden = $('complete').hidden = !T.canComplete;
  $('save-note').hidden = T.canComplete;
  $('accountant-note').hidden = !T.canComplete;
  showCount(T.savedCount);
  $('sale-date').max = T.today; $('sale-date').value = T.today;

  Array.prototype.forEach.call(document.querySelectorAll('.tab'), function (b) {
    b.addEventListener('click', function () {
      tab = b.dataset.tab;
      Array.prototype.forEach.call(document.querySelectorAll('.tab'), function (x) { x.classList.toggle('active', x === b); });
      fillCategories(); renderTiles();
    });
  });
  $('search').addEventListener('input', renderTiles);
  $('category').addEventListener('change', renderTiles);
  $('m-variant').addEventListener('change', modalPrice);
  $('m-unit').addEventListener('change', modalPrice);
  $('m-minus').addEventListener('click', function () { $('m-qty').value = Math.max(1, (Number($('m-qty').value) || 1) - 1); });
  $('m-plus').addEventListener('click', function () { $('m-qty').value = (Number($('m-qty').value) || 0) + 1; });
  $('m-cancel').addEventListener('click', closeModal);
  $('m-add').addEventListener('click', function () {
    var qty = clean($('m-qty').value), n = milli(qty);
    if (n <= 0 || (!T.decimals && n % 1000 !== 0)) return $('m-qty').focus();
    var c = modalChoice();
    addLine(picked, c.variant, c.tier, qty);
    closeModal();
  });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && !$('modal').hidden) closeModal(); });
  $('empty').addEventListener('click', deleteCart);
  $('save').addEventListener('click', save);
  $('docket').hidden = !T.dockets;
  $('docket').addEventListener('click', function () { save(true); });
  $('code-find').hidden = !T.codes;
  $('saved-find').addEventListener('click', findByCode);
  $('saved-code').addEventListener('keydown', function (e) { if (e.key === 'Enter') { e.preventDefault(); findByCode(); } });
  $('load').addEventListener('click', openSaved);
  $('preview').addEventListener('click', preview);
  Array.prototype.forEach.call(document.querySelectorAll('[data-close]'), function (b) {
    b.addEventListener('click', function () { $(b.dataset.close).hidden = true; });
  });
  $('discount').addEventListener('input', renderTotals);
  $('discount-type').addEventListener('change', renderTotals);
  $('paid').addEventListener('input', renderTotals);
  $('method').addEventListener('change', syncPayment);
  $('owing').addEventListener('change', syncPayment);
  $('split-add').addEventListener('click', addSplitRow);
  $('backdate').addEventListener('change', function () { $('sale-date').hidden = !this.checked; });
  $('customer-search').addEventListener('input', function () { renderCustomers(); renderTotals(); });
  $('customer').addEventListener('change', function () { syncStoreCredit(); renderTotals(); });
  $('store-credit').addEventListener('change', renderTotals);
  $('customer-new').addEventListener('click', function () { $('customer-form').hidden = !$('customer-form').hidden; });
  $('customer-save').addEventListener('click', function () {
    post(T.urls.customer, { name: $('customer-name').value, phone: $('customer-phone').value }).then(function (c) {
      T.customers.push(c); $('customer-search').value = ''; renderCustomers(c.id); renderTotals();
      $('customer-form').hidden = true; $('customer-name').value = $('customer-phone').value = ''; showError('');
    }).catch(function (e) { showError(e.message); });
  });
  $('code-send').addEventListener('click', function () {
    post(T.urls.code, {}).then(function () { status('Code emailed'); }).catch(function (e) { showError(e.message); });
  });
  $('complete').addEventListener('click', complete);

  function tick() { $('clock').textContent = new Date().toLocaleString('en-GB', { timeZone: T.timezone }); }
  tick(); setInterval(tick, 1000);
  // Returning with the browser's Back button must not replay a finished cart.
  window.addEventListener('pageshow', function (e) { if (e.persisted) window.location.reload(); });

  fillCategories(); renderTiles(); renderCustomers(); renderCart(); syncPayment();

  // Paying for a saved sale: the cart is there to be read, not changed.
  if (T.locked) {
    ['customer-search', 'customer-new', 'save', 'load', 'docket', 'empty'].forEach(function (id) { $(id).hidden = true; });
    $('customer').disabled = true;
    $('note').readOnly = true;
  }
  if (T.load) loadSaved(T.load);
})();
