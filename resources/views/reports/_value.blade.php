@php
  echo e(match (true) {
      $value === null || $value === '' => '',
      $type === 'money' => money($value),
      $type === 'int' => number_format($value),
      $type === 'number' => rtrim(rtrim(number_format((float) $value, 3), '0'), '.'),
      default => $value,
  });
@endphp
