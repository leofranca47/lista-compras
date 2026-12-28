<?php

it('renders the offline PWA page for guests without Blade errors', function () {
    $response = $this->get('/offline/');

    $response->assertOk();
    expect($response->getContent())
        ->not->toContain('Attempt to read property')
        ->not->toContain('Undefined variable $slot');
});

it('renders the login page for guests', function () {
    $response = $this->get('/login');

    $response->assertOk();
});
