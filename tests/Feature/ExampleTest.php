<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;

it('shows reservation availability and account links on the CICS Laan homepage', function () {
    $this->withoutVite();

    $guest = $this->get('/')->assertOk()
        ->assertSeeText('Log in')->assertSee('href="'.route('login').'"', false)
        ->assertSeeText('Register')->assertSee('href="'.route('register').'"', false)
        ->assertDontSee('href="'.route('dashboard').'"', false)
        ->assertSeeTextInOrder(['Check room availability', 'Sign in to browse availability.'])
        ->assertDontSeeText('No rooms listed')->assertDontSeeText('No equipment types listed');

    $member = $this->actingAs(User::factory()->make(['id' => 1]))->get('/')->assertOk()
        ->assertSeeText('Dashboard')->assertSee('href="'.route('dashboard').'"', false)
        ->assertDontSee('href="'.route('login').'"', false)
        ->assertDontSee('href="'.route('register').'"', false)
        ->assertDontSeeText('Sign in to browse availability.')
        ->assertSeeText('No rooms listed')->assertSeeText('No equipment types listed');

    foreach ([$guest, $member] as $page) {
        $page->assertSeeText('CICS Laan')
            ->assertSeeText('College of Informatics and Computing Sciences')
            ->assertSeeText('How it works')
            ->assertSeeText('Rules and contact');
        $document = new DOMDocument;
        $this->assertTrue($document->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
        $links = new DOMXPath($document);
        $this->assertSame('Reserve a room or borrow equipment', $links->evaluate('normalize-space(//main//h1)'));
        $hero = '//main//a[not(ancestor::nav) and @href="'.route('availability.rooms').'"]';
        $this->assertStringContainsString('Check room availability', $links->evaluate('normalize-space('.$hero.')'));

        foreach (['availability.rooms' => 'room', 'availability.equipment' => 'equipment'] as $route => $kind) {
            $row = '//nav[@aria-label="Check availability"]//a[@href="'.route($route).'"]';
            $this->assertSame(1, $links->query($row)->length);
            $this->assertStringContainsStringIgnoringCase($kind, $links->evaluate('normalize-space('.$row.')'));
        }
    }
});

it('shows active room and equipment type counts only to signed-in visitors', function () {
    $this->withoutVite();
    $room = ['kind' => 'room', 'total_qty' => null, 'unavailable_on_hand' => null];
    $equipment = ['kind' => 'equipment', 'total_qty' => 5, 'unavailable_on_hand' => 1];
    $retiredAt = '2026-12-01 00:00:00';
    DB::table('resources')->insert([
        [...$room, 'label' => 'Active room', 'retired_at' => null],
        [...$room, 'label' => 'Retired room', 'retired_at' => $retiredAt],
        [...$equipment, 'label' => 'Projectors', 'retired_at' => null],
        [...$equipment, 'label' => 'Microphones', 'retired_at' => null],
        [...$equipment, 'label' => 'Retired speakers', 'retired_at' => $retiredAt],
    ]);

    $this->get('/')->assertOk()
        ->assertDontSeeText('1 room listed')->assertDontSeeText('2 equipment types listed');

    $this->actingAs(User::factory()->make(['id' => 1]))->get('/')->assertOk()
        ->assertSeeText('1 room listed')->assertSeeText('2 equipment types listed');
});
