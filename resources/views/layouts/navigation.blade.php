@php
    $actor = request()->user();
    $staffSections = app(\App\Services\CurrentAdministrativeAccess::class)->staffSections($actor);
    $primaryLinks = [
        ['dashboard', 'Dashboard', 'dashboard'],
        ['availability.rooms', 'Room availability', 'availability.rooms'],
        ['availability.equipment', 'Equipment availability', 'availability.equipment'],
    ];
    if (! $staffSections || $actor->canStartReservation() || $actor->ownedReservationGroups()->exists()) {
        $primaryLinks[] = ['reservations.index', 'My reservations', 'reservations.*'];
    }
    $navAction = 'inline-flex min-h-11 items-center gap-2 rounded-sm px-2 text-sm font-semibold hover:bg-indigo-50 hover:text-indigo-800';
    $activeLink = 'text-indigo-700 underline decoration-2 underline-offset-4';
    $panel = 'absolute top-full z-50 max-h-[60vh] overflow-y-auto overscroll-contain rounded-lg border border-[#d8d8cf] bg-[#faf9f6] p-3 shadow-lg';
    $panelAction = 'flex w-full min-h-11 items-center rounded px-3 py-2 text-left text-sm hover:bg-indigo-50 hover:text-indigo-800';
@endphp
<nav aria-label="{{ __('Main navigation') }}" x-data class="border-b border-[#d8d8cf] bg-[#faf9f6] text-[#232421] [&_:focus-visible]:outline [&_:focus-visible]:outline-[3px] [&_:focus-visible]:outline-offset-2 [&_:focus-visible]:outline-indigo-700">
    <div class="relative mx-auto grid w-[min(70rem,calc(100%_-_clamp(2.25rem,10vw,8rem)))] grid-cols-[minmax(0,1fr)_auto] items-center gap-x-2 py-2.5 xl:flex xl:min-h-[5.25rem] xl:gap-x-5">
        <a href="{{ route('dashboard') }}" aria-label="{{ __('CICS Laan dashboard') }}" class="inline-flex min-h-11 w-fit items-center gap-[.55rem] whitespace-nowrap rounded-sm text-[clamp(1.125rem,2vw,1.4rem)] font-bold tracking-[-.05em]">
            <x-application-logo class="h-auto w-[clamp(1.5rem,3vw,2rem)] shrink-0 text-indigo-700" />
            <span>CICS Laan</span>
        </a>

        <div class="col-span-2 row-start-2 flex flex-wrap items-center gap-x-1 xl:gap-x-2">
            @foreach ($primaryLinks as [$routeName, $label, $activePattern])
                <a href="{{ route($routeName) }}" class="{{ $navAction }} {{ request()->routeIs($activePattern) ? $activeLink : '' }}"
                    @if (request()->routeIs($activePattern)) aria-current="{{ request()->routeIs($routeName) ? 'page' : 'location' }}" @endif>
                    {{ __($label) }}
                </a>
            @endforeach
            @if ($staffSections)
                <details name="masthead-menu" @click.outside="$el.open = false" @keydown.escape.stop="$el.open = false; $el.querySelector('summary').focus()">
                    <summary class="{{ $navAction }} cursor-pointer list-none [&::-webkit-details-marker]:hidden">
                        {{ __('Staff') }} <span aria-hidden="true">▾</span>
                    </summary>
                    <div class="{{ $panel }} inset-x-0 grid gap-3 sm:grid-cols-[repeat(auto-fit,minmax(10rem,1fr))] sm:left-auto sm:w-[min(100%,36rem)]">
                        @foreach ($staffSections as $title => $links)
                            <div>
                                <p class="px-3 py-1.5 text-sm font-bold">{{ __($title) }}</p>
                                <ul>
                                    @foreach ($links as $routeName => $label)
                                        <li>
                                            <a href="{{ route($routeName) }}" class="{{ $panelAction }} {{ request()->routeIs($routeName) ? $activeLink : '' }}"
                                                @if (request()->routeIs($routeName)) aria-current="page" @endif>{{ __($label) }}</a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </details>
            @endif
        </div>

        <details name="masthead-menu" class="col-start-2 row-start-1 min-w-0 justify-self-end xl:relative xl:ms-auto" @click.outside="$el.open = false" @keydown.escape.stop="$el.open = false; $el.querySelector('summary').focus()">
            <summary class="{{ $navAction }} max-w-[9rem] cursor-pointer list-none text-indigo-800 sm:max-w-[13rem] [&::-webkit-details-marker]:hidden">
                <span class="truncate">{{ $actor->name }}</span> <span aria-hidden="true">▾</span>
            </summary>
            <div class="{{ $panel }} right-0 w-48">
                <a class="{{ $panelAction }}" href="{{ route('profile.edit') }}">{{ __('Profile') }}</a>
                <form method="POST" action="{{ route('logout') }}">
                    @csrf
                    <button type="submit" class="{{ $panelAction }}">{{ __('Log Out') }}</button>
                </form>
            </div>
        </details>
    </div>
</nav>
