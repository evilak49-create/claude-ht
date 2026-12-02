<?php

namespace Tests\Feature;

use App\Filament\Pages\AdminLogin;
use App\Models\Administrator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminUsernameLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_administrator_can_log_in_with_a_username(): void
    {
        $administrator = Administrator::create([
            'name' => 'Example administrator',
            'email' => 'test-admin@example.invalid',
            'username' => 'admin',
            'password' => 'test-password-123',
        ]);

        Livewire::test(AdminLogin::class)
            ->set('data.email', 'admin')
            ->set('data.password', 'test-password-123')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($administrator, 'admin');
    }

    public function test_an_administrator_can_still_log_in_with_an_email(): void
    {
        $administrator = Administrator::create([
            'name' => 'Another administrator',
            'email' => 'other-admin@example.invalid',
            'password' => 'other-test-password',
        ]);

        Livewire::test(AdminLogin::class)
            ->set('data.email', $administrator->email)
            ->set('data.password', 'other-test-password')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($administrator, 'admin');
    }
}
