@extends('layouts.public')

@section('title', 'Room and equipment reservations')
@section('description', 'Check room schedules, equipment availability, and booking rules for the College of Informatics and Computing Sciences at Batangas State University Alangilan.')

@push('page-styles')
    <style>
        main { padding-block: clamp(2rem, 5vw, 4rem) clamp(2.25rem, 5vw, 4rem); }
        .welcome-lead h1 {
            max-width: 24ch; margin-top: .75rem;
            font-size: clamp(2.45rem, 5.1vw, 4.2rem); letter-spacing: -.023em; line-height: 1.07;
        }
        .welcome-intro { max-width: 58ch; margin-top: 1rem; color: var(--muted); line-height: 1.6; }
        .welcome-action { display: flex; flex-wrap: wrap; align-items: center; gap: .55rem 1rem; margin-top: 1.3rem; }
        .access-note, .catalog-count { font-size: .875rem; color: var(--muted); }
        .resources { margin-top: clamp(2rem, 4vw, 3.5rem); border-block: 1px solid var(--line); }
        .resource {
            display: grid; grid-template-columns: minmax(0, 1fr) auto; align-items: center;
            padding: 1rem clamp(.625rem, 1.7vw, 1.375rem); gap: .25rem 1rem;
        }
        .resource + .resource { border-top: 1px solid var(--line); }
        .resource strong { display: block; font-size: clamp(1.1rem, 2vw, 1.4rem); font-weight: 600; letter-spacing: -.018em; }
        .resource .detail { display: block; margin-top: .15rem; font-size: .95rem; color: var(--muted); }
        .catalog-count { grid-column: 1; font-variant-numeric: tabular-nums; }
        .resource .arrow {
            grid-column: -2 / -1; grid-row: 1 / span 2; align-self: center; display: grid; place-items: center;
            width: 2.125rem; height: 2.125rem; border: 1px solid #c8c6d7; border-radius: 50%; color: var(--accent);
        }
        .resource:is(:hover, :focus-visible) { background: #eeedf8; }
        .resource:is(:hover, :focus-visible) strong { color: var(--accent); text-decoration: underline; text-underline-offset: .2em; }
        .resource:is(:hover, :focus-visible) .arrow { color: white; background: var(--accent); border-color: var(--accent); }
        .booking-guide { display: grid; gap: 2rem 4rem; margin-top: clamp(2.25rem, 5vw, 4rem); }
        .booking-guide h2 {
            margin: 0 0 .85rem; font: 400 clamp(1.65rem, 2.5vw, 2rem)/1.15 var(--display); letter-spacing: -.02em;
        }
        .booking-guide ol { margin: 0; padding-inline-start: 1.6rem; }
        .booking-guide li { padding-inline-start: .35rem; }
        .booking-guide li + li, .booking-guide p + p { margin-top: .5rem; }
        .booking-guide li::marker { color: var(--accent); font-weight: 650; }
        .booking-guide p, .booking-guide li { max-width: 60ch; color: var(--muted); }
        .booking-guide strong { font-weight: 650; color: var(--ink); }
        .home-footer { border-top: 1px solid var(--line); padding-block: 1.15rem; font-size: .875rem; color: var(--muted); }
        @media (min-width: 44rem) {
            .resource { grid-template-columns: minmax(0, 1fr) auto auto; }
            .catalog-count { grid-column: 2; }
            .resource .arrow { grid-row: 1; }
            .booking-guide { grid-template-columns: 1fr 1.15fr; }
        }
    </style>
@endpush

@section('content')
    <section class="welcome-lead" aria-labelledby="welcome-heading">
        <p class="college">College of Informatics and Computing Sciences</p>
        <h1 id="welcome-heading">Reserve a room or <em>borrow equipment</em></h1>
        <p class="welcome-intro">Compare weekly room schedules or check how many equipment units you can borrow for your dates.</p>
        <div class="welcome-action">
            <a class="primary" href="{{ route('availability.rooms') }}">Check room availability</a>
            @guest
                <span class="access-note">Sign in to browse availability.</span>
            @else
                @unless (auth()->user()->hasVerifiedEmail())
                    <span class="access-note">Verify your email to open a room’s weekly schedule.</span>
                @endunless
            @endguest
        </div>
    </section>

    <nav class="resources" aria-label="Check availability">
        <a class="resource" href="{{ route('availability.rooms') }}">
            <span>
                <strong>Room availability</strong>
                <span class="detail">Choose a room to view its weekly timetable.</span>
            </span>
            @auth
                <span class="catalog-count">{{ trans_choice('{0} No rooms listed|{1} 1 room listed|[2,*] :count rooms listed', $catalogCounts['room']) }}</span>
            @endauth
            <span class="arrow" aria-hidden="true">→</span>
        </a>
        <a class="resource" href="{{ route('availability.equipment') }}">
            <span>
                <strong>Equipment availability</strong>
                <span class="detail">See how many units are available from pickup to return.</span>
            </span>
            @auth
                <span class="catalog-count">{{ trans_choice('{0} No equipment types listed|{1} 1 equipment type listed|[2,*] :count equipment types listed', $catalogCounts['equipment']) }}</span>
            @endauth
            <span class="arrow" aria-hidden="true">→</span>
        </a>
    </nav>

    <div class="booking-guide">
        <section aria-labelledby="how-heading">
            <h2 id="how-heading">How it works</h2>
            <ol>
                <li>Register with your name and email.</li>
                <li>Verify your address using the link in your email.</li>
                <li>Wait for an administrator to confirm your eligibility.</li>
                <li>Request a booking through your confirmed department or student organization membership.</li>
            </ol>
        </section>

        <section aria-labelledby="rules-heading">
            <h2 id="rules-heading">Rules and contact</h2>
            <p><strong>Plan ahead.</strong> File by 5 p.m. on the third working day before your booking. Working days are Monday to Friday, excluding holidays. All times are Manila time.</p>
            <p><strong>Rooms.</strong> Book up to eight hours in one day, Monday to Saturday, 7 a.m.–7 p.m. Ask the laboratory custodian about room use.</p>
            <p><strong>Equipment.</strong> Weekday handoffs run from 8 a.m. to 5 p.m. Pick up before closing and return within three calendar days. Ask the property custodian about pickups and returns.</p>
        </section>
    </div>
@endsection

@section('footer')
    <footer class="home-footer">
        <div class="wrap">CICS Laan · Batangas State University Alangilan</div>
    </footer>
@endsection
