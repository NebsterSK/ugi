<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('does not register a user because registration is disabled', function () {
    $this->post(route('register'), [
        'name' => 'New User',
        'email' => 'new@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ])->assertNotFound();

    expect(User::query()->where('email', 'new@example.com')->exists())->toBeFalse()
        ->and(auth()->check())->toBeFalse();
});
