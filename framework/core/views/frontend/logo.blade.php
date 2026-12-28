{{-- An extension that changes the Logo component replaces what is in the link once the app has booted. --}}
<a href="{{ $forum['baseUrl'] }}" @if ($id ?? null) id="{{ $id }}" @endif>
    @if ($forum['logoUrl'])
        <img src="{{ $forum['logoUrl'] }}" alt="{{ $forum['title'] }}" class="Header-logo" loading="eager" fetchpriority="high" decoding="async">
        @if ($forum['logoDarkModeUrl'])
            <img src="{{ $forum['logoDarkModeUrl'] }}" alt="{{ $forum['title'] }}" class="Header-logo Header-logo--dark-mode" loading="eager" fetchpriority="high" decoding="async">
        @endif
    @else
        {{ $forum['title'] }}
    @endif
</a>
