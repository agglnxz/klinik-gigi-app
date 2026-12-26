<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Pemeriksaan;
use App\Models\JenisGigi;
use App\Models\Pemesanan;
use App\Models\PesananLab;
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
        $gigi1 = JenisGigi::factory()->create(['estimasi_biaya' => 100000, 'is_aktif' => true]);
        $gigi2 = JenisGigi::factory()->create(['estimasi_biaya' => 200000, 'is_aktif' => true]);

        $response = $this->actingAs($admin)->post('/pemesanan', [
            'no_pemesanan'        => 'PSN-TEST-001',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '50.000',
            'diskon'              => 10,
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi1->id, $gigi2->id],
        ]);

        $response->assertRedirect(route('pemesanan.index'));

        // total gigi 300000 + biaya pemasangan 50000 = 350000; diskon 10% = 35000; harga_pasien = 315000
        $this->assertDatabaseHas('pemesanan', [
            'no_pemesanan'     => 'PSN-TEST-001',
            'harga_pasien'     => 315000,
            'biaya_pemasangan' => 50000,
            'status_booking'   => 'pending',
        ]);
        $this->assertDatabaseCount('pemesanan_items', 2);
    }

    #[Test]
    public function store_pemesanan_requires_items(): void
    {
        $admin = $this->admin();
        $pemeriksaan = Pemeriksaan::factory()->create();

        $response = $this->actingAs($admin)->post('/pemesanan', [
            'no_pemesanan'        => 'PSN-TEST-002',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => 0,
            'status_bayar_pasien' => 'belum_lunas',
        ]);

        $response->assertSessionHasErrors('items');
    }

    #[Test]
    public function admin_can_update_status_pemesanan(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => now()->toDateString(),
        ]);

        $response = $this->actingAs($admin)->patch("/pemesanan/{$pemesanan->id}/update-status", [
            'status_booking' => 'siap_pasang',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('pemesanan', ['id' => $pemesanan->id, 'status_booking' => 'siap_pasang']);
    }

    #[Test]
    public function non_direktur_cannot_edit_pemesanan(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create();

        $response = $this->actingAs($admin)->get("/pemesanan/{$pemesanan->id}/edit");

        $response->assertStatus(403);
    }

    #[Test]
    public function admin_cannot_revert_payment_to_unpaid_when_order_is_selesai(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create([
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
            'tanggal_pelunasan'   => '2026-12-20',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => '2026-12-19',
        ]);

        $response = $this->actingAs($admin)->patch("/pemesanan/{$pemesanan->id}/update-status", [
            'status_bayar_pasien' => 'belum_lunas',
        ]);

        $response->assertSessionHasErrors('status_bayar_pasien');
        $this->assertDatabaseHas('pemesanan', [
            'id'                  => $pemesanan->id,
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
        ]);
    }

    #[Test]
    public function pemesanan_index_renders_validation_error_banner_when_status_update_is_rejected(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create([
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
            'tanggal_pelunasan'   => '2026-12-20',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => '2026-12-19',
        ]);

        $response = $this->actingAs($admin)
            ->from('/pemesanan')
            ->followingRedirects()
            ->patch("/pemesanan/{$pemesanan->id}/update-status", [
                'status_bayar_pasien' => 'belum_lunas',
            ]);

        $response->assertOk();
        $response->assertSee('Perubahan Status Ditolak');
        $response->assertSee('Pembayaran pasien belum lunas. Pesanan berstatus Selesai tidak dapat menggunakan status Belum Lunas.');
    }
}