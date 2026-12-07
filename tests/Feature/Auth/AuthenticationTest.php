<?php

use App\Models\User;

test('login screen can be rendered', function () {
    $this->withoutVite();

    $response = $this->get('/login')->assertOk()
        ->assertSeeText('CICS Laan')
        ->assertSee('href="'.route('password.request').'"', false);

    $document = new DOMDocument;
    $this->assertTrue($document->loadHTML($response->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
    $xpath = new DOMXPath($document);
    $this->assertSame('Log in', $xpath->evaluate('normalize-space(//h1)'));
    $form = $xpath->query('//form[@action="'.route('login').'"]')->item(0);
    $this->assertInstanceOf(DOMElement::class, $form);
    $this->assertSame('POST', strtoupper($form->getAttribute('method')));

    foreach (['_token' => 'hidden', 'email' => 'email', 'password' => 'password', 'remember' => 'checkbox'] as $name => $type) {
        $this->assertSame(1, $xpath->query('.//input[@name="'.$name.'" and @type="'.$type.'"]', $form)->length, $name);
    }

    $this->assertSame(1, $xpath->query('.//input[@name="email" and @autofocus and @autocomplete="username"]', $form)->length);
    $this->assertSame(1, $xpath->query('.//input[@name="password" and @autocomplete="current-password"]', $form)->length);
    $this->assertSame(1, $xpath->query('.//button[@type="button" and @aria-controls="password"]', $form)->length);
    $this->assertSame(1, $xpath->query('.//button[@type="submit"]/following::a[ancestor::main and @href="'.route('register').'"]', $form)->length);
});

test('users can authenticate using the login screen', function () {
    $user = User::factory()->create();

    $response = $this->post('/login', [
        'email' => $user->email,
        'password' => 'password',
    ]);

    $this->assertAuthenticated();
    $response->assertRedirect(route('dashboard', absolute: false));
});

test('invalid login retains the email and displays one associated credential error', function () {
    $this->withoutVite();
    $user = User::factory()->create();
    $wrongPassword = 'wrong-password';
    $message = trans('auth.failed');

    $redirect = $this->from(route('login'))->post(route('login'), [
        'email' => $user->email,
        'password' => $wrongPassword,
    ])->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => $message])
        ->assertSessionHasInput('email', $user->email)
        ->assertSessionMissingInput('password');

    $this->assertGuest();
    $sessionCookie = $redirect->getCookie(config('session.cookie'));
    $this->assertNotNull($sessionCookie);

    $page = $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue())
        ->get(route('login'))->assertOk()->assertDontSee($wrongPassword);
    $document = new DOMDocument;
    $this->assertTrue($document->loadHTML($page->getContent(), LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING));
    $xpath = new DOMXPath($document);
    $email = $xpath->query('//input[@name="email"]')->item(0);
    $this->assertInstanceOf(DOMElement::class, $email);
    $this->assertSame($user->email, $email->getAttribute('value'));
    $this->assertSame('true', $email->getAttribute('aria-invalid'));
    $descriptions = preg_split('/\s+/', trim($email->getAttribute('aria-describedby')));
    $this->assertContains('email-hint', $descriptions);
    $this->assertContains('email-error', $descriptions);
    $this->assertNotSame('', $xpath->evaluate('normalize-space(//*[@id="email-hint"])'));
    $this->assertSame($message, $xpath->evaluate('normalize-space(//*[@id="email-error"])'));
    $this->assertSame(1, substr_count($xpath->evaluate('string(//body)'), $message));
    $this->assertSame(1, $xpath->query('//input[@name="password" and @type="password" and not(string(@value))]')->length);
});

test('users can logout', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->post('/logout');

    $this->assertGuest();
    $response->assertRedirect('/');
});
