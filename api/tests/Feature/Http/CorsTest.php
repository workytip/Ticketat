<?php

it('lets the web app call the API from the browser', function () {
    $this->withHeaders(['Origin' => 'http://localhost:5173', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/v1/auth/login')
        ->assertNoContent()
        ->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
});

it('never allows other origins', function () {
    // With one allowed origin the header always names it; the browser then blocks any
    // other site because the origins do not match.
    $response = $this->withHeaders(['Origin' => 'https://evil.example', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/v1/auth/login');

    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://evil.example')
        ->and($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('*');
});
