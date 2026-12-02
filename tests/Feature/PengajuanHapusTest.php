<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Pasien;
use App\Models\PengajuanHapus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PengajuanHapusTest extends TestCase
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

    #[Test]
    public function admin_can_submit_pengajuan_hapus(): void
    {
        $admin = $this->admin();
        $pasien = Pasien::factory()->create();

        $response = $this->actingAs($admin)->post('/pengajuan-hapus', [
            'nama_tabel'   => 'pasien',
            'id_referensi' => $pasien->id,
            'nama_data'    => $pasien->nama,
            'alasan_hapus' => 'Alasan pengujian yang cukup panjang',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('pengajuan_hapus', [
            'nama_tabel'      => 'pasien',
            'id_referensi'    => $pasien->id,
            'status_approval' => 'Pending',
            'id_pemohon'      => $admin->id,
        ]);
    }

    #[Test]
    public function pengajuan_hapus_rejects_invalid_table(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post('/pengajuan-hapus', [
            'nama_tabel'   => 'users',
            'id_referensi' => 1,
            'nama_data'    => 'X',
            'alasan_hapus' => 'Alasan pengujian minimal',
        ]);

        $response->assertSessionHasErrors('nama_tabel');
    }

    #[Test]
    public function pengajuan_hapus_rejects_nonexistent_reference(): void
    {
        $admin = $this->admin();

        $response = $this->actingAs($admin)->post('/pengajuan-hapus', [
            'nama_tabel'   => 'pasien',
            'id_referensi' => 999999,
            'nama_data'    => 'X',
            'alasan_hapus' => 'Alasan pengujian minimal',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseMissing('pengajuan_hapus', ['id_referensi' => 999999]);
    }

    #[Test]
    public function direktur_can_approve_pengajuan_hapus(): void
    {
        $direktur = $this->direktur();
        $pasien = Pasien::factory()->create();
        $pengajuan = PengajuanHapus::factory()->create([
            'nama_tabel'      => 'pasien',
            'id_referensi'    => $pasien->id,
            'status_approval' => 'Pending',
            'id_pemohon'      => $direktur->id,
        ]);

        $response = $this->actingAs($direktur)->post("/pengajuan-hapus/{$pengajuan->id}/approve");

        $response->assertRedirect();
        $this->assertDatabaseHas('pengajuan_hapus', ['id' => $pengajuan->id, 'status_approval' => 'Disetujui']);
        $this->assertDatabaseMissing('pasien', ['id' => $pasien->id]);
    }

    #[Test]
    public function direktur_can_reject_pengajuan_hapus(): void
    {
        $direktur = $this->direktur();
        $pengajuan = PengajuanHapus::factory()->create([
            'status_approval' => 'Pending',
            'id_pemohon'      => $direktur->id,
        ]);

        $response = $this->actingAs($direktur)->post("/pengajuan-hapus/{$pengajuan->id}/reject");

        $response->assertRedirect();
        $this->assertDatabaseHas('pengajuan_hapus', ['id' => $pengajuan->id, 'status_approval' => 'Ditolak']);
    }

    #[Test]
    public function non_direktur_cannot_access_pengajuan_index(): void
    {
        $admin = $this->admin();
        $response = $this->actingAs($admin)->get('/pengajuan-hapus');
        $response->assertStatus(403);
    }
}