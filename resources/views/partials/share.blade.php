{{-- Opens WhatsApp (or the device's share sheet) with a text summary; the user still presses send. --}}
<a class="btn share" target="_blank" rel="noopener" title="{{ $title }}"
   href="{{ \App\Services\Slips::whatsAppUrl($phone, $text) }}">Share on WhatsApp</a>
