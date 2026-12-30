<!doctype html>
<html lang="{{ config('wholesale.html_lang') }}">
<head>
  <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <title>{{ $till['load'] ? 'Complete Sale' : 'New Sale' }} · {{ config('wholesale.brand') }}</title>
  <link rel="stylesheet" href="{{ asset('css/app.css') }}?v={{ filemtime(public_path('css/app.css')) }}">
  <link rel="stylesheet" href="{{ asset('css/pos.css') }}?v={{ filemtime(public_path('css/pos.css')) }}">
</head>
<body class="pos-body">
<header class="pos-top">
  <a class="btn sm" href="{{ $till['load'] ? route('sales.waiting') : route('home') }}">← Back</a>
  <b>{{ $store?->name }}</b>
  <span class="muted" id="clock"></span>
  <span style="flex:1"></span>
  <span class="muted small">{{ auth()->user()->name }} — {{ auth()->user()->role->name }}</span>
  @can('sales.view')<a class="btn sm" href="{{ route('sales.index') }}">View Sales</a>@endcan
</header>

<main class="pos{{ $till['locked'] ? ' locked' : '' }}">
  <section class="pos-picker" aria-label="Products">
    <span class="badge ok" id="scan-status" role="status" hidden>Ready</span>
    <div class="pos-row">
      <select id="category" aria-label="Category" style="max-width:220px"></select>
      <input type="text" id="search" placeholder="Search by name or SKU" autocomplete="off" autofocus>
    </div>
    <div id="tiles" class="tiles"></div>
  </section>

  <section class="pos-cart" aria-label="Cart">
    <div class="pos-row">
      <select id="customer" aria-label="Salesman"></select>
      <button type="button" class="btn sm" id="customer-new" hidden>+ New</button>
    </div>
    <input type="text" id="customer-search" placeholder="Search salesmen" autocomplete="off">
    <div class="pos-row" id="customer-form" hidden>
      <input type="text" id="customer-name" placeholder="Name">
      <input type="text" id="customer-phone" placeholder="Phone (optional)">
      <button type="button" class="btn sm" id="customer-save">Save</button>
    </div>

    <div class="pos-row between cart-head">
      <b>Cart <span class="badge off" id="loaded" hidden>Saved sale</span></b>
      <span class="cart-actions">
        <button type="button" class="btn sm" id="save">💾 Save</button>
        <button type="button" class="btn sm" id="load">📂 Load <span id="saved-count"></span></button>
        <button type="button" class="btn sm" id="preview" aria-label="Preview cart" title="Preview cart">👁</button>
        <button type="button" class="btn sm" id="docket" aria-label="Save and print docket" title="Save and print docket" hidden>🧾 Docket</button>
        <button type="button" class="btn sm" id="empty" aria-label="Delete cart" title="Delete cart">🗑</button>
      </span>
    </div>
    <div id="lines"></div>

    <div class="pos-row">
      <label for="discount" class="pos-label">Discount</label>
      <select id="discount-type" style="width:80px"><option value="percent">%</option><option value="amount">₦</option></select>
      <input type="text" id="discount" inputmode="decimal" placeholder="0">
    </div>
    <div class="help" id="discount-help"></div>
    <input type="text" id="note" placeholder="Sale note (optional)" maxlength="1000">
    <input type="text" id="accountant-note" placeholder="Accountant's note (optional) — managers and the owner can read it" maxlength="1000" hidden>

    <dl class="totals">
      <dt><b>Total items</b></dt><dd><b id="t-items"></b></dd>
      <dt>Subtotal</dt><dd id="t-sub"></dd>
      <dt>Discount</dt><dd id="t-disc"></dd>
      <dt id="t-taxlabel">Tax</dt><dd id="t-tax"></dd>
      <dt class="grand">Total</dt><dd class="grand" id="t-total"></dd>
    </dl>

    <div id="pay">
    <div class="pos-row"><label for="method" class="pos-label">Payment</label><select id="method"></select></div>
    <div class="pos-row" id="deposit-row" hidden><label class="pos-label" for="deposit-method">Paid by</label><select id="deposit-method"></select></div>
    <div class="pos-row" id="paid-row"><label class="pos-label" for="paid">Amount paid</label><input type="text" id="paid" inputmode="decimal" placeholder="Exact amount"></div>
    <div id="split" hidden><div id="split-rows"></div><button type="button" class="btn sm" id="split-add">+ Add method</button></div>
    <div class="pos-row between"><span id="balance-label">Change</span><b id="balance"></b></div>

    <label class="inline" id="store-credit-wrap" hidden><input type="checkbox" id="store-credit"> <span id="store-credit-label"></span></label>
    <label class="inline" id="owing-wrap"><input type="checkbox" id="owing"> Mark as owing / Credit Sale</label>
    <div class="pos-row" id="due-row" hidden><label class="pos-label" for="due">Due date</label><input type="date" id="due"></div>
    <div class="pos-row" id="code-row" hidden><button type="button" class="btn sm" id="code-send">Email me a code</button><input type="text" id="code" maxlength="6" placeholder="6-digit code"></div>

    <div id="backdate-wrap" hidden>
      <label class="inline"><input type="checkbox" id="backdate"> Back-date this sale</label>
      <input type="date" id="sale-date" hidden>
    </div>

    </div>

    <p class="banner info" id="save-note" hidden>Press Save. The Accountant opens it under Saved Sales, takes payment and completes it.</p>
    <div class="banner error" id="error" role="alert" hidden></div>
    <button type="button" class="btn primary pos-complete" id="complete">Complete Sale</button>
  </section>
</main>

<div class="pos-modal" id="modal" hidden>
  <div class="card" role="dialog" aria-modal="true" aria-labelledby="m-name">
    <h2 id="m-name"></h2>
    <div id="m-variant-wrap"><label for="m-variant">Colour / size</label><select id="m-variant"></select></div>
    <div id="m-unit-wrap"><label for="m-unit">Sell as</label><select id="m-unit"></select></div>
    <label for="m-qty">Quantity</label>
    <div class="pos-row"><button type="button" class="btn" id="m-minus">−</button><input type="text" id="m-qty" inputmode="decimal"><button type="button" class="btn" id="m-plus">+</button></div>
    <p><b id="m-price"></b> <span class="muted small" id="m-stock"></span></p>
    <div class="actions"><button type="button" class="btn primary" id="m-add">Add to Cart</button><button type="button" class="btn" id="m-cancel">Cancel</button></div>
  </div>
</div>

<div class="pos-modal" id="saved-modal" hidden>
  <div class="card wide" role="dialog" aria-modal="true" aria-labelledby="s-title">
    <h2 id="s-title">Saved sales</h2>
    <div class="pos-row" id="code-find" hidden><input type="text" id="saved-code" placeholder="Code, e.g. PS-7K2QM" aria-label="Saved sale code" autocomplete="off"><button type="button" class="btn sm" id="saved-find">Load code</button></div>
    <div id="saved-list"></div>
    <div class="actions"><button type="button" class="btn" data-close="saved-modal">Close</button></div>
  </div>
</div>

<div class="pos-modal" id="preview-modal" hidden>
  <div class="card wide" role="dialog" aria-modal="true" aria-labelledby="p-title">
    <h2 id="p-title">Cart preview</h2>
    <p class="muted" id="p-who"></p>
    <div id="preview-body"></div>
    <div class="actions"><button type="button" class="btn" data-close="preview-modal">Close</button></div>
  </div>
</div>

<script>window.TILL = @json($till);</script>
<script src="{{ asset('js/pos.js') }}?v={{ filemtime(public_path('js/pos.js')) }}"></script>
</body>
</html>
