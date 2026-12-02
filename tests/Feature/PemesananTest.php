<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Pemeriksaan;
use App\Models\Laboratorium;
use App\Models\JenisGigi;
use App\Models\Pemesanan;
use App\Models\PemesananItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PemesananTest extends TestCase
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
    public function guest_cannot_access_pemesanan_index(): void
    {
        $this->get('/pemesanan')->assertRedirect('/login');
    }

    #[Test]
    public function marketing_can_view_pemesanan_index(): void
    {
        $this->actingAs($this->marketing())->get('/pemesanan')->assertStatus(200);
    }

    #[Test]
    public function admin_can_store_pemesanan_and_calculate_price(): void
    {
        $admin = $this->admin();
        $pemeriksaan = Pemeriksaan::factory()->create();
        $lab = Laboratorium::factory()->create();
        $gigi1 = JenisGigi::factory()->create(['estimasi_biaya' => 100000, 'is_aktif' => true]);
        $gigi2 = JenisGigi::factory()->create(['estimasi_biaya' => 200000, 'is_aktif' => true]);

        $response = $this->actingAs($admin)->post('/pemesanan', [
            'no_pemesanan'     => 'PSN-TEST-001',
            'id_pemeriksaan'   => $pemeriksaan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => now()->toDateString(),
            'estimasi_selesai' => now()->addDays(3)->toDateString(),
            'biaya_lab'        => '50.000',
            'diskon'           => 10,
            'status_bayar_lab' => 'belum_lunas',
            'status_pemesanan' => 'dalam_proses',
            'items'            => [$gigi1->id, $gigi2->id],
        ]);

        $response->assertRedirect(route('pemesanan.index'));

        // total gigi 300000 + biaya lab 50000 = 350000; diskon 10% = 35000; harga = 315000
        $this->assertDatabaseHas('pemesanan', [
            'no_pemesanan'  => 'PSN-TEST-001',
            'harga_pasien'  => 315000,
            'biaya_lab'     => 50000,
        ]);
        $this->assertDatabaseCount('pemesanan_items', 2);
    }

    #[Test]
    public function store_pemesanan_requires_items(): void
    {
        $admin = $this->admin();
        $pemeriksaan = Pemeriksaan::factory()->create();
        $lab = Laboratorium::factory()->create();

        $response = $this->actingAs($admin)->post('/pemesanan', [
            'no_pemesanan'     => 'PSN-TEST-002',
            'id_pemeriksaan'   => $pemeriksaan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => now()->toDateString(),
            'estimasi_selesai' => now()->addDays(3)->toDateString(),
            'biaya_lab'        => 0,
            'status_bayar_lab' => 'belum_lunas',
            'status_pemesanan' => 'dalam_proses',
        ]);

        $response->assertSessionHasErrors('items');
    }

    #[Test]
    public function admin_can_update_status_pemesanan(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create(['status_pemesanan' => 'dalam_proses']);

        $response = $this->actingAs($admin)->patch("/pemesanan/{$pemesanan->id}/update-status", [
            'status_pemesanan' => 'tiba_di_klinik',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('pemesanan', ['id' => $pemesanan->id, 'status_pemesanan' => 'tiba_di_klinik']);
    }

    #[Test]
    public function non_direktur_cannot_edit_pemesanan(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create();

        $response = $this->actingAs($admin)->get("/pemesanan/{$pemesanan->id}/edit");

        $response->assertStatus(403);
    }

}