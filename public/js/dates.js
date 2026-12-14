/*
 * Dates are typed and shown as DD/MM/YYYY (the Nigerian way), whatever language the browser is set to.
 * Every <input type="date"> keeps working underneath (it still holds YYYY-MM-DD and is what gets sent),
 * with a plain box in front of it and a small calendar button that opens the browser's own picker.
 */
(function () {
  var done = new WeakSet();
  var nativeValue = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value');

  function show(iso) {
    var m = /^(\d{4})-(\d{2})-(\d{2})$/.exec(iso || '');
    return m ? m[3] + '/' + m[2] + '/' + m[1] : '';
  }

  function parse(text) {
    var m = /^(\d{2})\/(\d{2})\/(\d{4})$/.exec(text);
    if (!m) return null;
    var d = +m[1], mo = +m[2], y = +m[3], t = new Date(y, mo - 1, d);
    if (y < 1900 || t.getFullYear() !== y || t.getMonth() !== mo - 1 || t.getDate() !== d) return null;
    return m[3] + '-' + m[2] + '-' + m[1];
  }

  function mask(text) {
    var digits = text.replace(/\D/g, '').slice(0, 8), out = digits.slice(0, 2);
    if (digits.length > 2) out += '/' + digits.slice(2, 4);
    if (digits.length > 4) out += '/' + digits.slice(4);
    return out;
  }

  function upgrade(real) {
    if (done.has(real)) return;
    var parent = real.parentNode;
    // A copied row brings the old wrapper with it: take the copy apart and build it again.
    if (parent && parent.classList && parent.classList.contains('dmy')) {
      var wrap = parent;
      wrap.parentNode.insertBefore(real, wrap);
      wrap.remove();
    }
    done.add(real);

    var box = document.createElement('span');
    var text = document.createElement('input');
    var pick = document.createElement('button');
    box.className = 'dmy';
    text.type = 'text';
    text.className = 'dmy-text';
    text.inputMode = 'numeric';
    text.placeholder = 'DD/MM/YYYY';
    text.maxLength = 10;
    text.autocomplete = 'off';
    text.required = real.required;
    text.disabled = real.disabled;
    if (real.id) { text.id = real.id + '-dmy'; var label = document.querySelector('label[for="' + real.id + '"]'); if (label) label.setAttribute('for', text.id); }
    if (real.getAttribute('aria-label')) text.setAttribute('aria-label', real.getAttribute('aria-label'));
    pick.type = 'button';
    pick.className = 'dmy-pick';
    pick.setAttribute('aria-label', 'Open calendar');
    pick.tabIndex = -1;
    pick.textContent = '📅';

    real.parentNode.insertBefore(box, real);
    box.appendChild(text);
    box.appendChild(pick);
    box.appendChild(real);
    real.required = false;
    real.tabIndex = -1;
    real.classList.add('dmy-real');
    box.hidden = real.hidden;

    function refresh() { text.value = show(nativeValue.get.call(real)); check(); }

    function check() {
      var iso = nativeValue.get.call(real), msg = '';
      if (text.value && !iso) msg = 'Please enter the date as DD/MM/YYYY.';
      else if (iso && real.max && iso > real.max) msg = 'The date cannot be later than ' + show(real.max) + '.';
      else if (iso && real.min && iso < real.min) msg = 'The date cannot be earlier than ' + show(real.min) + '.';
      text.setCustomValidity(msg);
    }

    function send(iso) {
      if (nativeValue.get.call(real) === iso) return;
      nativeValue.set.call(real, iso);
      real.dispatchEvent(new Event('input', { bubbles: true }));
      real.dispatchEvent(new Event('change', { bubbles: true }));
    }

    // Code that sets the date (for example the till filling in today) keeps the visible box in step.
    Object.defineProperty(real, 'value', {
      configurable: true,
      get: function () { return nativeValue.get.call(real); },
      set: function (v) { nativeValue.set.call(real, v); refresh(); },
    });

    text.addEventListener('input', function () {
      text.value = mask(text.value);
      var iso = text.value.length === 10 ? parse(text.value) : null;
      send(iso || '');
      check();
    });
    text.addEventListener('blur', function () { if (text.value && !nativeValue.get.call(real)) check(); });
    real.addEventListener('change', function () { text.value = show(nativeValue.get.call(real)); check(); });
    pick.addEventListener('click', function () {
      if (real.showPicker) { try { real.showPicker(); return; } catch (e) { /* fall through */ } }
      real.focus();
    });
    new MutationObserver(function () { box.hidden = real.hidden; text.disabled = real.disabled; check(); })
      .observe(real, { attributes: true, attributeFilter: ['hidden', 'disabled', 'max', 'min'] });

    refresh();
  }

  function scan(root) {
    if (root.matches && root.matches('input[type="date"]')) upgrade(root);
    if (root.querySelectorAll) root.querySelectorAll('input[type="date"]').forEach(upgrade);
  }

  function start() {
    scan(document);
    new MutationObserver(function (list) {
      list.forEach(function (r) { r.addedNodes.forEach(function (n) { if (n.nodeType === 1) scan(n); }); });
    }).observe(document.body, { childList: true, subtree: true });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();
