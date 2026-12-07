{{-- Shown only while "Cash" is chosen in the #method list. --}}
<div id="till">
  <input type="hidden" name="from_till" value="0">
  <label class="inline"><input type="checkbox" name="from_till" value="1" @checked(old('from_till', '1'))><span>{{ $label }}</span></label>
</div>
<script>
(function () {
  var method = document.getElementById('method'), till = document.getElementById('till');
  function show() { till.hidden = method.value !== 'Cash'; }
  method.addEventListener('change', show);
  show();
})();
</script>
