<?php

namespace Tests\Feature;

use App\Models\JenisGigi;
use App\Models\Laboratorium;
use App\Models\Pemesanan;
use App\Models\PemesananItem;
use App\Models\PesananLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PesananLabWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => 'Admin']);
    }

    private function direktur(): User
    {
        return User::factory()->create(['role' => 'Direktur']);
    }

    private function marketing(): User
    {
        return User::factory()->create(['role' => 'Marketing']);
    }

    #[Test]
    public function kg07_prevents_reverting_to_pending_and_creating_duplicate_pesanan_lab(): void
    {
        $admin = $this->admin();
        $lab1 = Laboratorium::factory()->create(['nama_lab' => 'LabQA1']);
        $lab2 = Laboratorium::factory()->create(['nama_lab' => 'LabQA2']);

        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-101',
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'id_lab'       => $lab1->id,
            'biaya_lab'    => 150000,
        ]);

        // Attempt 1: revert status_booking back to pending -> rejected
        $revertRes = $this->actingAs($admin)->patch("/pemesanan/{$pemesanan->id}/update-status", [
            'status_booking' => 'pending',
        ]);
        $revertRes->assertSessionHasErrors('status_booking');
        $this->assertDatabaseHas('pemesanan', [
            'id'             => $pemesanan->id,
            'status_booking' => 'proses_lab',
        ]);

        // Attempt 2: post second PesananLab for the same booking -> rejected
        $dupRes = $this->actingAs($admin)->post('/pesanan-lab', [
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab2->id,
            'tanggal_dikirim'  => '2026-12-10',
            'estimasi_selesai' => '2026-12-15',
            'biaya_lab'        => '200000',
        ]);
        $dupRes->assertSessionHasErrors('id_pemesanan');
        $this->assertSame(1, PesananLab::where('id_pemesanan', $pemesanan->id)->count());
        $this->assertDatabaseHas('pesanan_lab', [
            'id_pemesanan' => $pemesanan->id,
            'id_lab'       => $lab1->id,
        ]);

        // Attempt 3: GET /pesanan-lab/create/{id} for booking that already has PesananLab -> redirected
        $createRes = $this->actingAs($admin)->get("/pesanan-lab/create/{$pemesanan->id}");
        $createRes->assertRedirect(route('pemesanan.index'));
    }

    #[Test]
    public function kg07_regression_allows_creating_single_pesanan_lab_for_new_pending_booking(): void
    {
        $admin = $this->admin();
        $lab = Laboratorium::factory()->create(['nama_lab' => 'LabQA1']);
        $pemesanan = Pemesanan::factory()->create(['status_booking' => 'pending']);

        $response = $this->actingAs($admin)->post('/pesanan-lab', [
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-10',
            'estimasi_selesai' => '2026-12-15',
            'biaya_lab'        => '150.000',
        ]);

        $response->assertRedirect(route('pesanan-lab.index'));
        $this->assertSame(1, PesananLab::where('id_pemesanan', $pemesanan->id)->count());
        $this->assertDatabaseHas('pemesanan', [
            'id'             => $pemesanan->id,
            'status_booking' => 'proses_lab',
        ]);
    }

    #[Test]
    public function kg08_direktur_cannot_clear_tanggal_tiba_when_booking_is_selesai(): void
    {
        $direktur = $this->direktur();
        $lab = Laboratorium::factory()->create();
        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'        => 'QA-103',
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
            'tanggal_pelunasan'   => '2026-12-15',
        ]);
        $pesananLab = PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-10',
            'estimasi_selesai' => '2026-12-15',
            'tanggal_tiba'     => '2026-12-14',
            'biaya_lab'        => 150000,
        ]);

        // Clearing tanggal_tiba -> rejected
        $failRes = $this->actingAs($direktur)->put("/pesanan-lab/{$pesananLab->id}", [
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-10',
            'estimasi_selesai' => '2026-12-15',
            'tanggal_tiba'     => '',
            'biaya_lab'        => '150000',
            'status_bayar_lab' => 'sudah_lunas',
        ]);
        $failRes->assertSessionHasErrors('tanggal_tiba');

        $pesananLab->refresh();
        $pemesanan->refresh();
        $this->assertSame('2026-12-14', $pesananLab->tanggal_tiba->toDateString());
        $this->assertSame('selesai', $pemesanan->status_booking);

        // Regression: updating biaya_lab while keeping tanggal_tiba succeeds
        $okRes = $this->actingAs($direktur)->put("/pesanan-lab/{$pesananLab->id}", [
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-10',
            'estimasi_selesai' => '2026-12-15',
            'tanggal_tiba'     => '2026-12-14',
            'biaya_lab'        => '180.000',
            'status_bayar_lab' => 'sudah_lunas',
        ]);
        $okRes->assertRedirect(route('pesanan-lab.index'));
        $pesananLab->refresh();
        $this->assertEquals(180000.0, (float) $pesananLab->biaya_lab);
        $this->assertSame('2026-12-14', $pesananLab->tanggal_tiba->toDateString());
        $this->assertSame('selesai', $pemesanan->fresh()->status_booking);
    }

    #[Test]
    public function kg09_cannot_set_proses_lab_without_pesanan_lab(): void
    {
        $admin = $this->admin();
        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-444',
            'status_booking' => 'pending',
        ]);

        $response = $this->actingAs($admin)->patch("/pemesanan/{$pemesanan->id}/update-status", [
            'status_booking' => 'proses_lab',
        ]);

        $response->assertSessionHasErrors('status_booking');
        $this->assertDatabaseHas('pemesanan', [
            'id'             => $pemesanan->id,
            'status_booking' => 'pending',
        ]);
    }

    #[Test]
    public function kg10_validates_tanggal_tiba_after_or_equal_tanggal_dikirim(): void
    {
        $direktur = $this->direktur();
        $lab = Laboratorium::factory()->create();
        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-101',
            'status_booking' => 'proses_lab',
        ]);
        $pesananLab = PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-11',
            'estimasi_selesai' => '2026-12-16',
            'tanggal_tiba'     => null,
        ]);

        // Date before tanggal_dikirim -> rejected
        $failRes = $this->actingAs($direktur)->put("/pesanan-lab/{$pesananLab->id}", [
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-11',
            'estimasi_selesai' => '2026-12-16',
            'tanggal_tiba'     => '2026-12-09',
            'biaya_lab'        => '150000',
            'status_bayar_lab' => 'belum_lunas',
        ]);
        $failRes->assertSessionHasErrors('tanggal_tiba');
        $this->assertNull($pesananLab->fresh()->tanggal_tiba);
        $this->assertSame('proses_lab', $pemesanan->fresh()->status_booking);

        // Date equal to tanggal_dikirim -> succeeds and transitions to siap_pasang
        $okRes = $this->actingAs($direktur)->put("/pesanan-lab/{$pesananLab->id}", [
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-12-11',
            'estimasi_selesai' => '2026-12-16',
            'tanggal_tiba'     => '2026-12-11',
            'biaya_lab'        => '150000',
            'status_bayar_lab' => 'belum_lunas',
        ]);
        $okRes->assertRedirect(route('pesanan-lab.index'));
        $this->assertSame('2026-12-11', $pesananLab->fresh()->tanggal_tiba->toDateString());
        $this->assertSame('siap_pasang', $pemesanan->fresh()->status_booking);
    }

    #[Test]
    public function kg11_invoice_discount_nominal_reconciles_with_stored_total_without_rounding_drift(): void
    {
        $admin = $this->admin();
        $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 450005]);
        $pemesanan = Pemesanan::factory()->create([
            'biaya_pemasangan' => 50000,
            'diskon'           => 10,
            'harga_pasien'     => 450005, // round(500005 * 0.9) = 450005
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 450005,
        ]);

        $response = $this->actingAs($admin)->get("/pemesanan/{$pemesanan->id}/invoice");

        $response->assertOk();
        $response->assertSee('- Rp 50.000');
        $response->assertDontSee('- Rp 50.001');
        $response->assertSee('Rp 450.005');
    }

    #[Test]
    public function bug04_dashboard_shows_total_pasien_card_only_for_admin(): void
    {
        $adminRes = $this->actingAs($this->admin())->get('/dashboard');
        $adminRes->assertOk();
        $adminRes->assertSee('Total Pasien');
        $adminRes->assertSee(route('pasien.index'), false);

        $mktRes = $this->actingAs($this->marketing())->get('/dashboard');
        $mktRes->assertOk();
        $mktRes->assertDontSee('Total Pasien');
        $mktRes->assertDontSee(route('pasien.index'), false);

        $dirRes = $this->actingAs($this->direktur())->get('/dashboard');
        $dirRes->assertOk();
        $dirRes->assertDontSee('Total Pasien');
        $dirRes->assertDontSee(route('pasien.index'), false);
    }
}
