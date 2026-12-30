{!! $forum['headerHtml'] !!}

<div id="app" @class(['App', 'App--phoneHeaderLogo' => $forum['phoneHeaderLogo'] ?? false])>

    <a href="#content" class="sr-only sr-only-focusable-custom">@lang('core.views.layout.skip_to_content')</a>

    <div id="app-navigation" class="App-navigation"></div>

    <div id="drawer" class="App-drawer">

        <header id="header" class="App-header">
            <div id="header-navigation" class="Header-navigation"></div>
            <div class="container">
                <div class="Header-title">
                    @include('flarum.forum::frontend.logo', ['id' => 'home-link'])
                </div>
                <div id="header-primary" class="Header-primary"></div>
                <div id="header-secondary" class="Header-secondary"></div>
            </div>
        </header>

    </div>

    {{-- After the header: extensions expect its logo to be the first on the page. --}}
    @if ($forum['phoneHeaderLogo'] ?? false)
        <div class="App-phoneLogo">
            @include('flarum.forum::frontend.logo')
        </div>
    @endif

    <main class="App-content">
        <div id="notices"></div>

        <div id="content"></div>

        {!! $content !!}

        <div class="App-composer">
            <div class="container">
                <div id="composer"></div>
            </div>
        </div>
    </main>

    <footer class="App-footer" id="footer"></footer>

</div>

{!! $forum['footerHtml'] !!}
