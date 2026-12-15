<?php

namespace Tests\Unit;

use App\Models\Pemesanan;
use App\Models\PesananLab;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PemesananModelTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function is_terlambat_true_when_status_dalam_proses_and_past_date(): void
    {
        // Arrange
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'estimasi_selesai' => Carbon::now()->subDays(1)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        // Act
        $result = $pemesanan->is_terlambat;

        // Assert
        $this->assertTrue($result);
    }

    #[Test]
    public function is_terlambat_false_when_status_selesai(): void
    {
        // Arrange
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => 'selesai',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'estimasi_selesai' => Carbon::now()->subDays(1)->toDateString(),
            'tanggal_tiba'     => Carbon::now()->subDays(1)->toDateString(),
        ]);

        // Act
        $result = $pemesanan->is_terlambat;

        // Assert
        $this->assertFalse($result);
    }

    #[Test]
    public function is_terlambat_false_when_estimasi_future(): void
    {
        // Arrange
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'estimasi_selesai' => Carbon::now()->addDays(5)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        // Act
        $result = $pemesanan->is_terlambat;

        // Assert
        $this->assertFalse($result);
    }

    #[Test]
    public function scope_hampir_jatuh_tempo_returns_only_dalam_proses_within_3_days(): void
    {
        // Arrange
        $within = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $within->id,
            'estimasi_selesai' => Carbon::now()->addDays(2)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $far = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $far->id,
            'estimasi_selesai' => Carbon::now()->addDays(10)->toDateString(),
            'tanggal_tiba'     => null,
        ]);

        $done = Pemesanan::factory()->create(['status_booking' => 'selesai']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $done->id,
            'estimasi_selesai' => Carbon::now()->addDays(1)->toDateString(),
            'tanggal_tiba'     => Carbon::now()->toDateString(),
        ]);

        // Act
        $results = Pemesanan::hampirJatuhTempo()->get();

        // Assert
        $this->assertTrue($results->contains($within));
        $this->assertFalse($results->contains($far));
        $this->assertFalse($results->contains($done));
    }

    #[Test]
    #[DataProvider('terlambatProvider')]
    public function is_terlambat_data_provider(bool $expected, string $status, int $daysOffset, ?int $tibaOffset): void
    {
        // Arrange
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => $status,
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'estimasi_selesai' => Carbon::now()->addDays($daysOffset)->toDateString(),
            'tanggal_tiba'     => $tibaOffset !== null ? Carbon::now()->addDays($tibaOffset)->toDateString() : null,
        ]);

        // Act
        $result = $pemesanan->is_terlambat;

        // Assert
        $this->assertSame($expected, $result);
    }

    public static function terlambatProvider(): array
    {
        return [
            'terlambat'   => [true, 'proses_lab', -2, null],
            'belum mulai' => [false, 'proses_lab', 5, null],
            'selesai'     => [false, 'selesai', -2, -1],
        ];
    }
}