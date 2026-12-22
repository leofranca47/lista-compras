<?php

use App\Models\User;

it('authorizes the owner to subscribe to their private list channel', function () {
    $owner = User::factory()->create();

    $response = $this->actingAs($owner)->post('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-list.'.$owner->id,
    ]);

    $response->assertOk()
        ->assertJsonStructure(['auth']);
});

it('forbids another authenticated user from subscribing to the owner private list channel', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $response = $this->actingAs($other)->post('/broadcasting/auth', [
        'socket_id' => '1234.5678',
        'channel_name' => 'private-list.'.$owner->id,
    ]);

    $response->assertForbidden();
});
