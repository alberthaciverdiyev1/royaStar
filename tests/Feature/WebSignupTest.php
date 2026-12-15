<?php

use App\Modules\Student\Models\Student;
use App\Modules\User\Models\User;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Role::create(['name' => 'student', 'guard_name' => 'api']);
});

it('shows a validation error instead of crashing on a duplicate phone number', function () {
    User::factory()->create([
        'phone' => '+994501234567',
        'email' => 'existing@example.com',
    ]);

    $response = $this->from('/signup')->post(route('signup.post'), [
        'name' => 'New Student',
        'phone' => '+994501234567',
        'email' => 'new@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertRedirect('/signup')->assertSessionHasErrors('phone');
    expect(User::where('email', 'new@example.com')->exists())->toBeFalse();
});

it('registers with optional city and grade omitted', function () {
    $response = $this->post(route('signup.post'), [
        'name' => 'New Student',
        'phone' => '+994501234568',
        'email' => 'new@example.com',
        'password' => 'password123',
        'password_confirmation' => 'password123',
    ]);

    $response->assertRedirect(route('pending'));
    $user = User::where('email', 'new@example.com')->firstOrFail();
    expect($user->student)->not->toBeNull()
        ->and($user->student->city_id)->toBeNull()
        ->and($user->student->grade_id)->toBeNull();
});
