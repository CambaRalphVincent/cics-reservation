<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @hasSection('description')
        <meta name="description" content="@yield('description')">
    @endif
    <title>CICS Laan · @yield('title')</title>
    <style>
        :root {
            color-scheme: light;
            font-family: Figtree, "Segoe UI", system-ui, sans-serif;
            --paper: #faf9f6;
            --ink: #232421;
            --muted: #595a54;
            --line: #d8d8cf;
            --accent: #4338ca;
            --accent-hover: #342aa1;
            --display: Baskervville, Georgia, "Times New Roman", serif;
            background: var(--paper);
            color: var(--ink);
        }
        * { box-sizing: border-box; }
        body, h1, p { margin: 0; }
        body { line-height: 1.5; }
        a { color: inherit; text-decoration: none; }
        :is(a, button, input):focus-visible { outline: 3px solid var(--accent); outline-offset: 3px; }
        .skip { position: absolute; top: .5rem; left: .75rem; z-index: 1; padding: .5rem 1rem; background: white; transform: translateY(-180%); }
        .skip:focus { transform: translateY(0); }
        .wrap { width: min(70rem, calc(100% - clamp(2.25rem, 10vw, 8rem))); margin-inline: auto; }
        header { border-bottom: 1px solid var(--line); }
        .masthead, .brand, .account, .button, .primary { display: flex; align-items: center; }
        .masthead { min-height: clamp(4rem, 7vw, 5.25rem); justify-content: space-between; flex-wrap: wrap; gap: .5rem; padding-block: .625rem; }
        .brand { gap: .55rem; min-height: 44px; font-size: clamp(1.125rem, 2vw, 1.4rem); font-weight: 700; letter-spacing: -.05em; white-space: nowrap; }
        .brand-mark { flex: none; width: clamp(1.5rem, 3vw, 2rem); height: auto; color: var(--accent); }
        .account { flex-wrap: wrap; gap: .5rem; }
        .button, .primary, .submit-button {
            justify-content: center; min-height: 44px; padding: .55rem clamp(.7rem, 1.5vw, 1.25rem);
            border: 1px solid var(--accent); border-radius: .4rem;
            font: inherit; font-size: .925rem; font-weight: 650; line-height: 1.3; white-space: nowrap;
            color: var(--accent); background: transparent;
        }
        .button:hover { background: #eeedf8; }
        .button-login, .primary, .submit-button { background: var(--accent); color: white; }
        :is(.button-login, .primary, .submit-button):hover { background: var(--accent-hover); border-color: var(--accent-hover); }
        main { padding-block: clamp(3rem, 9vh, 7rem) 3rem; }
        .college { font-size: .78rem; font-weight: 650; letter-spacing: .09em; text-transform: uppercase; color: var(--muted); text-wrap: balance; }
        h1 { font-family: var(--display); font-weight: 400; letter-spacing: -.055em; line-height: 1.04; text-wrap: balance; }
        .auth-panel { max-width: 32rem; margin-inline: auto; }
        .auth-heading { margin-bottom: 1.75rem; }
        .auth-heading h1 { margin-top: .7rem; font-size: clamp(2.75rem, 5.8vw, 5.2rem); }
        .auth-intro { margin-top: 1.2rem; color: var(--muted); line-height: 1.65; max-width: 45ch; }
        .auth-form { display: grid; gap: 1.1rem; border-top: 1px solid var(--line); padding-top: 1.5rem; }
        .field label { display: block; margin-bottom: .4rem; font-size: .925rem; font-weight: 600; }
        .field input {
            display: block; width: 100%; min-height: 48px; padding: .6rem .9rem; border: 1px solid #898a82;
            border-radius: .4rem; color: var(--ink); background: #fff; font: inherit; font-size: 1rem;
        }
        .field input:focus-visible { border-color: var(--accent); }
        .field input[aria-invalid="true"] { border-color: #a22318; }
        .field-error { list-style: none; padding: 0; margin: .4rem 0 0; color: #98241b; font-size: .9rem; overflow-wrap: anywhere; }
        .status { color: #176038; }
        .form-options { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: .15rem 1rem; }
        .remember, .text-link { display: inline-flex; align-items: center; min-height: 44px; font-size: .925rem; }
        .remember { gap: .5rem; cursor: pointer; }
        .remember input { width: 1.1rem; height: 1.1rem; margin: 0; accent-color: var(--accent); }
        .text-link { color: var(--accent); text-decoration: underline; text-underline-offset: .2em; }
        .submit-button { width: 100%; min-height: 48px; cursor: pointer; }
        .password-control { position: relative; }
        .password-control:has(.password-toggle:not([hidden])) input { padding-inline-end: 4.5rem; }
        .password-control:has(.password-toggle:not([hidden])) input::-ms-reveal { display: none; }
        .password-toggle {
            position: absolute; inset-block: 2px; inset-inline-end: 2px; min-width: 3.6rem;
            border: 0; border-radius: .3rem; color: var(--accent); background: transparent;
            font: inherit; font-size: .875rem; font-weight: 650; cursor: pointer;
        }
        .password-toggle:hover { background: #eeedf8; }
        .password-toggle:focus-visible { outline-offset: -3px; }
        .field-hint, .account-prompt { color: var(--muted); font-size: .9rem; }
        .field-hint { margin-top: .35rem; }
        [data-account-form] .submit-button:disabled { background: #554f79; border-color: #554f79; cursor: progress; }
        .account-prompt { margin-top: .75rem; text-align: center; }
        .account-prompt .text-link { margin-inline-start: .25rem; font-weight: 600; }
        @media (min-width: 56rem) {
            .auth-panel {
                display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 27rem); align-items: start;
                gap: clamp(2rem, 5vw, 5rem); max-width: none;
            }
            .auth-heading { margin: 0; }
            .auth-form { padding-top: 1.35rem; }
        }
    </style>
    @stack('page-styles')
</head>
<body>
    <a class="skip" href="#main">Skip to content</a>
    <header>
        <div class="wrap masthead">
            <a class="brand" href="{{ url('/') }}" aria-label="CICS Laan home">
                <svg class="brand-mark" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 32 32" width="32" height="32" fill="currentColor" aria-hidden="true" focusable="false">
                    <path d="M0 0h32v32H18.8v-5.2h7.9V5.4C13.4 7 3.2 18.3 3.2 32H0Z"/>
                </svg>
                <span>CICS Laan</span>
            </a>
            @unless (request()->routeIs('verification.notice'))
                <nav class="account" aria-label="Account">
                    @auth
                        <a class="primary" href="{{ route('dashboard') }}">Dashboard</a>
                    @else
                        @if (Route::has('register') && ! request()->routeIs('register'))
                            <a class="button" href="{{ route('register') }}">Register</a>
                        @endif
                        @unless (request()->routeIs('login'))
                            <a @class(['button', 'button-login' => ! request()->routeIs('register')]) href="{{ route('login') }}">Log in</a>
                        @endunless
                    @endauth
                </nav>
            @endunless
        </div>
    </header>
    <main class="wrap" id="main">
        @yield('content')
    </main>
    @yield('footer')
    @if (request()->routeIs('login', 'register'))
        <script type="module">
            const form = document.querySelector('[data-account-form]');
            const password = form.elements.namedItem('password');
            const toggle = form.querySelector('.password-toggle');
            const action = document.getElementById('visibility-action');
            const showLabel = action.textContent;
            const submit = form.querySelector('[type="submit"]');
            const readyLabel = submit.textContent;

            function revealPassword(visible) {
                password.type = visible ? 'text' : 'password';
                action.textContent = visible ? toggle.dataset.hide : showLabel;
            }

            toggle.addEventListener('click', () => revealPassword(password.type === 'password'));
            toggle.hidden = false;

            form.addEventListener('submit', event => {
                if (submit.disabled) {
                    event.preventDefault();
                    return;
                }
                if (event.defaultPrevented) return;

                revealPassword(false);
                submit.disabled = true;
                submit.textContent = submit.dataset.pending;
                form.setAttribute('aria-busy', 'true');
            });

            window.addEventListener('pageshow', () => {
                revealPassword(false);
                submit.disabled = false;
                submit.textContent = readyLabel;
                form.removeAttribute('aria-busy');
            });
        </script>
    @endif
</body>
</html>
