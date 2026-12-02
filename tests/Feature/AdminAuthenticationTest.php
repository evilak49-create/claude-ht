<?php

namespace Tests\Feature;

use App\Models\Administrator;
use App\Models\User;
use Filament\Auth\Pages\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_guests_are_redirected_to_the_admin_login(): void
    {
        $this->get('/admin')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk();
    }

    public function test_a_provisioned_administrator_can_log_in_and_open_the_dashboard(): void
    {
        $this->artisan('make:filament-user', [
            '--panel' => 'admin',
            '--name' => 'Rental Administrator',
            '--email' => 'admin@example.com',
            '--password' => 'local-test-password',
        ])->assertSuccessful();

        $administrator = Administrator::query()->where('email', 'admin@example.com')->firstOrFail();

        Livewire::test(Login::class)
            ->set('data.email', 'admin@example.com')
            ->set('data.password', 'local-test-password')
            ->call('authenticate')
            ->assertHasNoErrors()
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($administrator, 'admin');
        $this->get('/admin')->assertOk()->assertSee('Rental Administrator');

        $this->post('/admin/logout')->assertRedirect();
        $this->assertGuest('admin');
        $this->get('/admin')->assertRedirect('/admin/login');
    }

    public function test_a_regular_user_cannot_log_in_to_the_admin_panel(): void
    {
        $user = User::factory()->create();

        Livewire::test(Login::class)
            ->set('data.email', $user->email)
            ->set('data.password', 'password')
            ->call('authenticate')
            ->assertHasErrors('data.email');

        $this->assertGuest('admin');
    }
}
