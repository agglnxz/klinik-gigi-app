<?php

namespace Tests\Unit\Models;

use App\Models\Laboratorium;
use App\Models\Pemeriksaan;
use App\Models\Pemesanan;
use App\Models\PemesananItem;
use App\Models\PesananLab;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PemesananTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test create pemesanan with relations.
     */
    public function test_pemesanan_can_be_created_with_fillable_and_relations(): void
    {
        // Arrange
        $pemeriksaan = Pemeriksaan::factory()->create();
        $lab = Laboratorium::factory()->create();

        // Act
        $pemesanan = Pemesanan::create([
            'no_pemesanan'        => 'PSN-20261025-001',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'harga_pasien'        => 600000,
            'diskon'              => 10,
            'biaya_pemasangan'    => 50000,
            'status_bayar_pasien' => 'belum_lunas',
            'status_booking'      => 'proses_lab',
        ]);

        $pesananLab = PesananLab::create([
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-10-25',
            'estimasi_selesai' => '2026-10-30',
            'biaya_lab'        => 200000,
            'status_bayar_lab' => 'belum_lunas',
        ]);

        // Assert
        self::assertInstanceOf(Pemesanan::class, $pemesanan);
        self::assertSame('pemesanan', $pemesanan->getTable());
        self::assertTrue($pemesanan->pemeriksaan->is($pemeriksaan));
        self::assertTrue($pemesanan->lab->is($lab));
        self::assertTrue($pemesanan->pesananLab->is($pesananLab));
        self::assertInstanceOf(Carbon::class, $pemesanan->pesananLab->tanggal_dikirim);
        self::assertInstanceOf(Carbon::class, $pemesanan->pesananLab->estimasi_selesai);
    }

    /**
     * Test items relationship (hasMany PemesananItem).
     */
    public function test_pemesanan_has_many_items(): void
    {
        // Arrange
        /** @var Pemesanan $pemesanan */
        $pemesanan = Pemesanan::factory()->create();
        $gigi1 = \App\Models\JenisGigi::factory()->create();
        $gigi2 = \App\Models\JenisGigi::factory()->create();

        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi1->id,
            'harga_jual_pasien' => 500000,
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi2->id,
            'harga_jual_pasien' => 600000,
        ]);

        // Act
        /** @var Collection<int, PemesananItem> $items */
        $items = $pemesanan->items;

        // Assert
        self::assertCount(2, $items);
        self::assertInstanceOf(PemesananItem::class, $items->first());
    }

    /**
     * DataProvider untuk pengujian accessor is_terlambat.
     *
     * @return array<string, array{string, int, ?int, bool}>
     */
    public static function dataStatusTerlambat(): array
    {
        return [
            'proses_lab_dan_lewat_deadline'    => ['proses_lab', -1, null, true],
            'proses_lab_dan_hari_ini'          => ['proses_lab', 0, null, false],
            'proses_lab_dan_masih_ada_waktu'   => ['proses_lab', 2, null, false],
            'selesai_meskipun_lewat_deadline'  => ['selesai', -2, -2, false],
            'siap_pasang_lewat_deadline'       => ['siap_pasang', -3, -1, false],
        ];
    }

    /**
     * Test accessor is_terlambat menggunakan DataProvider.
     */
    #[DataProvider('dataStatusTerlambat')]
    public function test_accessor_is_terlambat(string $status, int $offsetDays, ?int $tibaOffset, bool $expected): void
    {
        // Arrange
        $estimasi = Carbon::today()->addDays($offsetDays)->toDateString();
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => $status,
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'estimasi_selesai' => $estimasi,
            'tanggal_tiba'     => $tibaOffset !== null ? Carbon::today()->addDays($tibaOffset)->toDateString() : null,
        ]);

        // Act
        $actual = $pemesanan->is_terlambat;

        // Assert
        self::assertSame($expected, $actual);
    }

    /**
     * Test scopeHampirJatuhTempo filters records correctly.
     */
    public function test_scope_hampir_jatuh_tempo(): void
    {
        // Arrange
        // 1. Termasuk: belum tiba dan estimasi H+2
        $p1 = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $p1->id,
            'estimasi_selesai' => Carbon::today()->addDays(2),
            'tanggal_tiba'     => null,
        ]);
        // 2. Termasuk: belum tiba dan estimasi hari ini
        $p2 = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $p2->id,
            'estimasi_selesai' => Carbon::today(),
            'tanggal_tiba'     => null,
        ]);
        // 3. Tidak Termasuk: belum tiba tapi estimasi H+5 (> H+3)
        $p3 = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $p3->id,
            'estimasi_selesai' => Carbon::today()->addDays(5),
            'tanggal_tiba'     => null,
        ]);
        // 4. Tidak Termasuk: estimasi H+1 tapi sudah tiba (tanggal_tiba tidak null)
        $p4 = Pemesanan::factory()->create(['status_booking' => 'selesai']);
        PesananLab::factory()->create([
            'id_pemesanan'     => $p4->id,
            'estimasi_selesai' => Carbon::today()->addDays(1),
            'tanggal_tiba'     => Carbon::today(),
        ]);

        // Act
        $hasil = Pemesanan::hampirJatuhTempo()->pluck('id')->all();

        // Assert
        self::assertContains($p1->id, $hasil);
        self::assertContains($p2->id, $hasil);
        self::assertNotContains($p3->id, $hasil);
        self::assertNotContains($p4->id, $hasil);
    }

    /**
     * Test soft delete on Pemesanan model.
     */
    public function test_pemesanan_supports_soft_deletes(): void
    {
        // Arrange
        /** @var Pemesanan $pemesanan */
        $pemesanan = Pemesanan::factory()->create();
        $id = $pemesanan->id;

        // Act
        $pemesanan->delete();

        // Assert
        self::assertSoftDeleted('pemesanan', ['id' => $id]);
        self::assertNull(Pemesanan::find($id));
        self::assertNotNull(Pemesanan::withTrashed()->find($id));
    }

    /**
     * KG-04 Retesting & Regression: Accessor total_tagihan_pasien returns stored net harga_pasien without recalculating.
     */
    public function test_accessor_total_tagihan_pasien_returns_stored_net_amount(): void
    {
        // Case 1: With installation fee & 10% discount (KG-04 exact scenario)
        $orderDiscounted = Pemesanan::factory()->create([
            'harga_pasien'     => 450005,
            'biaya_pemasangan' => 50000,
            'diskon'           => 10,
        ]);
        self::assertEquals(450005.0, $orderDiscounted->total_tagihan_pasien);

        // Case 2: Regression without installation fee and without discount
        $orderPlain = Pemesanan::factory()->create([
            'harga_pasien'     => 500000,
            'biaya_pemasangan' => 0,
            'diskon'           => 0,
        ]);
        self::assertEquals(500000.0, $orderPlain->total_tagihan_pasien);

        // Case 3: Regression with 100% discount
        $orderFree = Pemesanan::factory()->create([
            'harga_pasien'     => 0,
            'biaya_pemasangan' => 100000,
            'diskon'           => 100,
        ]);
        self::assertEquals(0.0, $orderFree->total_tagihan_pasien);
    }
}
