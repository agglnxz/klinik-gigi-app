<?php

namespace Tests\Unit;

use App\Models\Pemesanan;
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
            'status_pemesanan' => 'dalam_proses',
            'estimasi_selesai' => Carbon::now()->subDays(1)->toDateString(),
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
            'status_pemesanan' => 'selesai',
            'estimasi_selesai' => Carbon::now()->subDays(1)->toDateString(),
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
            'status_pemesanan' => 'dalam_proses',
            'estimasi_selesai' => Carbon::now()->addDays(5)->toDateString(),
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
        $within = Pemesanan::factory()->create([
            'status_pemesanan' => 'dalam_proses',
            'estimasi_selesai' => Carbon::now()->addDays(2)->toDateString(),
        ]);
        $far = Pemesanan::factory()->create([
            'status_pemesanan' => 'dalam_proses',
            'estimasi_selesai' => Carbon::now()->addDays(10)->toDateString(),
        ]);
        $done = Pemesanan::factory()->create([
            'status_pemesanan' => 'selesai',
            'estimasi_selesai' => Carbon::now()->addDays(1)->toDateString(),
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
    public function is_terlambat_data_provider(bool $expected, string $status, int $daysOffset): void
    {
        // Arrange
        $pemesanan = Pemesanan::factory()->create([
            'status_pemesanan' => $status,
            'estimasi_selesai' => Carbon::now()->addDays($daysOffset)->toDateString(),
        ]);

        // Act
        $result = $pemesanan->is_terlambat;

        // Assert
        $this->assertSame($expected, $result);
    }

    public static function terlambatProvider(): array
    {
        return [
            'terlambat'   => [true, 'dalam_proses', -2],
            'belum mulai' => [false, 'dalam_proses', 5],
            'selesai'     => [false, 'selesai', -2],
        ];
    }
}