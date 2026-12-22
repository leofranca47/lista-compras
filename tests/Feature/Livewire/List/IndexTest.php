<?php

use App\Livewire\List\Index;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Livewire;

beforeEach(function () {
    $this->auth = User::factory()->create();

    Auth::login($this->auth);
});

it('renders successfully', function () {
    Livewire::test(Index::class)
        ->assertStatus(200);
});
