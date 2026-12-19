{{-- Spec 437: the platform menu, on every platform screen (only platform admins reach them). --}}
<nav aria-label="Platform" data-platform-menu style="display:flex;gap:4px;border-bottom:1px solid #e5e7eb;margin-bottom:4px">
  @foreach ([['/platform/companies', 'Companies', 'companies'], ['/platform/page-defaults', 'Default page content', 'page-defaults']] as [$href, $text, $key])
    <a href="{{ url($href) }}" @if ($current === $key) aria-current="page" @endif
       style="padding:8px 12px;font-size:13px;font-weight:600;text-decoration:none;border-bottom:2px solid {{ $current === $key ? '#2563eb' : 'transparent' }};color:{{ $current === $key ? '#1d4ed8' : '#64748b' }};margin-bottom:-1px">{{ $text }}</a>
  @endforeach
</nav>
