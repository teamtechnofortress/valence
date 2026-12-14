{{-- Share on WhatsApp: the page as a PDF, sent through the phone's share sheet. Where a device cannot attach a file, the PDF is saved and the chat opens to attach it. Needs: $pdf (address of the PDF), $name, $text (the message used when the chat has to be opened without the file), $phone. --}}
@php
  // wa.me wants the number with its country code and nothing else: 0803… becomes 234803….
  $to = preg_replace('/\D+/', '', (string) ($phone ?? ''));
  if (strlen($to) === 11 && $to[0] === '0') { $to = '234'.substr($to, 1); }
@endphp
<a class="btn share" href="https://wa.me/{{ $to }}?text={{ rawurlencode($text) }}" target="_blank" rel="noopener"
   data-pdf="{{ $pdf }}" data-name="{{ $name }}" data-caption="{{ \Illuminate\Support\Str::beforeLast($name, '.pdf') }}">Share on WhatsApp</a>
@once
<script>
document.addEventListener('click', async function (e) {
  var link = e.target.closest('a.share[data-pdf]');
  if (!link) return;
  e.preventDefault();
  var label = link.textContent;
  link.textContent = 'Preparing PDF…';
  try {
    var res = await fetch(link.dataset.pdf, { credentials: 'same-origin' });
    if (!res.ok) throw new Error('PDF');
    var blob = await res.blob();
    var file = new File([blob], link.dataset.name, { type: 'application/pdf' });
    if (navigator.canShare && navigator.canShare({ files: [file] })) {
      await navigator.share({ files: [file], title: link.dataset.name, text: link.dataset.caption });
    } else {
      var save = document.createElement('a');
      save.href = URL.createObjectURL(blob);
      save.download = link.dataset.name;
      document.body.appendChild(save); save.click(); save.remove();
      window.open(link.href, '_blank');
      alert('The PDF was saved in your Downloads. In WhatsApp, press the paperclip and choose it.');
    }
  } catch (err) {
    if (!err || err.name !== 'AbortError') alert('The PDF could not be made. Please try again.');
  }
  link.textContent = label;
});
</script>
@endonce
