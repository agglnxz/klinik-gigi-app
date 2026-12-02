<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(array $attrs = []): User
    {
        return User::factory()->create(array_merge([
            'role'      => 'Admin',
            'is_aktif'  => true,
            'password'  => bcrypt('password'),
        ], $attrs));
    }

    #[Test]
    public function guest_can_view_login_page(): void
    {
        $response = $this->get('/login');
        $response->assertStatus(200);
    }

    #[Test]
    public function guest_redirected_from_dashboard(): void
    {
        $response = $this->get('/dashboard');
        $response->assertRedirect('/login');
    }

    #[Test]
    public function user_can_login_with_valid_credentials(): void
    {
        $user = $this->makeUser(['email' => 'admin@example.com']);

        $response = $this->post('/login', [
            'email'    => 'admin@example.com',
            'password' => 'password',
        ]);

        $response->assertRedirect('dashboard');
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function user_cannot_login_with_wrong_password(): void
    {
        $this->makeUser(['email' => 'admin@example.com']);

        $response = $this->post('/login', [
            'email'    => 'admin@example.com',
            'password' => 'wrong',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    #[Test]
    public function inactive_user_cannot_login(): void
    {
        $this->makeUser(['email' => 'inactive@example.com', 'is_aktif' => false]);

        $response = $this->post('/login', [
            'email'    => 'inactive@example.com',
            'password' => 'password',
        ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();
    }

    #[Test]
    public function user_can_logout(): void
    {
        $user = $this->makeUser();
        $this->actingAs($user);

        $response = $this->post('/logout');

        $response->assertRedirect('/login');
        $this->assertGuest();
    }
}