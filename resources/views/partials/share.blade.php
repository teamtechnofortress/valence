{{-- Opens WhatsApp (or the device's share sheet) with a text summary; the user still presses send. --}}
@php $to = ltrim((string) $phone, '+'); @endphp
<a class="btn share" target="_blank" rel="noopener" data-title="{{ $title }}" data-text="{{ $text }}"
   href="https://wa.me/{{ ctype_digit($to) ? $to : '' }}?text={{ rawurlencode($text) }}"
   onclick="if (navigator.share) { event.preventDefault(); navigator.share({ title: this.dataset.title, text: this.dataset.text }).catch(function () {}); }">Share</a>
