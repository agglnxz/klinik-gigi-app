<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Pasien;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PasienTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin', 'is_aktif' => true, 'password' => bcrypt('password')]);
    }

    private function direktur(): User
    {
        return User::factory()->create(['role' => 'Direktur', 'is_aktif' => true, 'password' => bcrypt('password')]);
    }

    private function marketing(): User
    {
        return User::factory()->create(['role' => 'Marketing', 'is_aktif' => true, 'password' => bcrypt('password')]);
    }

    #[Test]
    public function guest_cannot_access_pasien_index(): void
    {
        $this->get('/pasien')->assertRedirect('/login');
    }

    #[Test]
    public function marketing_cannot_access_pasien_index(): void
    {
        $this->actingAs($this->marketing())->get('/pasien')->assertStatus(403);
    }

    #[Test]
    public function admin_can_view_pasien_index(): void
    {
        $this->actingAs($this->admin())->get('/pasien')->assertStatus(200);
    }

    #[Test]
    public function admin_can_create_pasien(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post('/pasien', [
            'no_rm'         => 'RM-TEST-001',
            'nama'          => 'Pasien Test',
            'kontak'        => '08123456789',
            'jenis_kelamin' => 'Laki-laki',
            'alamat'        => 'Alamat Test',
        ]);

        $response->assertRedirect(route('pasien.index'));
        $this->assertDatabaseHas('pasien', ['no_rm' => 'RM-TEST-001', 'nama' => 'Pasien Test']);
    }

    #[Test]
    public function store_pasien_validation_fails_without_required_fields(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post('/pasien', []);

        $response->assertSessionHasErrors(['no_rm', 'nama', 'kontak', 'jenis_kelamin', 'alamat']);
    }

    #[Test]
    public function store_pasien_rejects_duplicate_no_rm(): void
    {
        $admin = $this->admin();
        Pasien::factory()->create(['no_rm' => 'RM-DUP']);

        $response = $this->actingAs($admin)->post('/pasien', [
            'no_rm'         => 'RM-DUP',
            'nama'          => 'Pasien Dup',
            'kontak'        => '08123456789',
            'jenis_kelamin' => 'Perempuan',
            'alamat'        => 'Alamat',
        ]);

        $response->assertSessionHasErrors('no_rm');
    }

    #[Test]
    public function admin_can_update_pasien(): void
    {
        $admin = $this->admin();
        $pasien = Pasien::factory()->create();

        $response = $this->actingAs($admin)->put("/pasien/{$pasien->id}", [
            'no_rm'         => $pasien->no_rm,
            'nama'          => 'Nama Baru',
            'kontak'        => '08999999999',
            'jenis_kelamin' => 'Perempuan',
            'alamat'        => 'Alamat Baru',
            'is_aktif'      => true,
        ]);

        $response->assertRedirect(route('pasien.index'));
        $this->assertDatabaseHas('pasien', ['id' => $pasien->id, 'nama' => 'Nama Baru']);
    }

    #[Test]
    public function non_direktur_cannot_delete_pasien(): void
    {
        $admin = $this->admin();
        $pasien = Pasien::factory()->create();

        $response = $this->actingAs($admin)->delete("/pasien/{$pasien->id}");

        $response->assertRedirect(route('pasien.index'));
        $this->assertDatabaseHas('pasien', ['id' => $pasien->id, 'deleted_at' => null]);
    }
}