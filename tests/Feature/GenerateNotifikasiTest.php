<?php

namespace Tests\Feature;

use App\Models\Pemesanan;
use App\Models\PesananLab;
use App\Models\Notifikasi;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GenerateNotifikasiTest extends TestCase
{
    use RefreshDatabase;

    // Perintah berhasil membuat notifikasi otomatis untuk pesanan yang sudah terlambat

    #[\PHPUnit\Framework\Attributes\Test]
    public function command_creates_notification_for_overdue_order(): void
    {
        $overdue = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $overdue->id,
            'estimasi_selesai' => Carbon::today()->subDays(2)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $this->artisan('notifikasi:generate')->assertSuccessful();

        $this->assertDatabaseHas('notifikasi', [
            'pemesanan_id' => $overdue->id,
            'status'       => 'terlambat',
        ]);
    }


    // Perintah berhasil membuat notifikasi untuk pesanan yang akan segera jatuh tempo
    #[\PHPUnit\Framework\Attributes\Test]
    public function command_creates_notification_for_due_soon_order(): void
    {
        $soon = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $soon->id,
            'estimasi_selesai' => Carbon::today()->addDays(2)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $this->artisan('notifikasi:generate')->assertSuccessful();

        $this->assertDatabaseHas('notifikasi', [
            'pemesanan_id' => $soon->id,
            'status'       => 'segera_tiba',
        ]);
    }

    // Perintah berhasil membuat notifikasi untuk pesanan yang jatuh tempo pada hari ini.
    #[\PHPUnit\Framework\Attributes\Test]
    public function command_creates_notification_for_today_order(): void
    {
        $today = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $today->id,
            'estimasi_selesai' => Carbon::today()->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $this->artisan('notifikasi:generate')->assertSuccessful();

        $this->assertDatabaseHas('notifikasi', [
            'pemesanan_id' => $today->id,
            'status'       => 'segera_tiba',
        ]);
    }

    // Perintah melewatkan pesanan yang sudah selesai
    #[\PHPUnit\Framework\Attributes\Test]
    public function command_skips_completed_orders(): void
    {
        $selesai = Pemesanan::factory()->create([
            'status_booking' => 'selesai',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $selesai->id,
            'estimasi_selesai' => Carbon::today()->subDays(1)->toDateString(),
            'tanggal_tiba'     => Carbon::today()->subDays(1)->toDateString(),
        ]);

        $this->artisan('notifikasi:generate')->assertSuccessful();

        $this->assertDatabaseCount('notifikasi', 0);
    }

    // Perintah tidak menduplikasi notifikasi untuk pesanan yang sama pada hari yang sama
    #[\PHPUnit\Framework\Attributes\Test]
    public function command_does_not_duplicate_notification_same_day(): void
    {
        $p = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $p->id,
            'estimasi_selesai' => Carbon::today()->subDays(1)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $this->artisan('notifikasi:generate')->assertSuccessful();
        $this->artisan('notifikasi:generate')->assertSuccessful();

        $this->assertSame(1, Notifikasi::where('pemesanan_id', $p->id)->count());
    }
}
