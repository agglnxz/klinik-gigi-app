<?php

namespace Tests\Unit\Exports;

use App\Exports\LaporanPemesananExport;
use App\Models\Dokter;
use App\Models\JenisGigi;
use App\Models\Laboratorium;
use App\Models\Pasien;
use App\Models\Pemeriksaan;
use App\Models\Pemesanan;
use App\Models\PemesananItem;
use App\Models\PesananLab;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Maatwebsite\Excel\Events\AfterSheet;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LaporanPemesananExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test startCell returns 'A9'.
     */
    public function test_start_cell_returns_a9(): void
    {
        $export = new LaporanPemesananExport();
        self::assertSame('A9', $export->startCell());
    }

    /**
     * Test headings contains exactly 17 columns with expected titles.
     */
    public function test_headings_returns_expected_columns(): void
    {
        $export = new LaporanPemesananExport();
        $headings = $export->headings();

        self::assertCount(17, $headings);
        self::assertSame('No', $headings[0]);
        self::assertSame('No Pemesanan', $headings[1]);
        self::assertSame('Nama Pasien', $headings[3]);
        self::assertSame('Total Harga Pasien', $headings[12]);
        self::assertSame('Biaya Laboratorium', $headings[13]);
        self::assertSame('Status Pemesanan', $headings[16]);
    }

    /**
     * Data provider untuk pemetaan status booking ke teks laporan.
     *
     * @return array<string, array{string, string}>
     */
    public static function dataStatusLaporan(): array
    {
        return [
            'status_proses_lab'  => ['proses_lab', 'Proses Lab'],
            'status_siap_pasang' => ['siap_pasang', 'Tiba di Klinik'],
            'status_selesai'     => ['selesai', 'Selesai'],
        ];
    }

    /**
     * Test map method formats values, items, financials, and status text accurately.
     */
    #[DataProvider('dataStatusLaporan')]
    public function test_map_formats_row_accurately(string $dbStatus, string $expectedStatusText): void
    {
        // Arrange
        $pasien = Pasien::factory()->create(['nama' => 'Budi Santoso']);
        $pemeriksaan = Pemeriksaan::factory()->create(['id_pasien' => $pasien->id]);
        $lab = Laboratorium::factory()->create(['nama_lab' => 'Lab Mahkota']);
        $gigi1 = JenisGigi::factory()->create(['nama_jenis' => 'Gigi Tiruan Sebagian', 'estimasi_biaya' => 500000]);
        $gigi2 = JenisGigi::factory()->create(['nama_jenis' => 'Gigi Tiruan Lengkap', 'estimasi_biaya' => 600000]);

        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'        => 'PSN-20261025-099',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'harga_pasien'        => 1200000,
            'biaya_pemasangan'    => 100000,
            'diskon'              => 0,
            'status_bayar_pasien' => 'belum_lunas',
            'status_booking'      => $dbStatus,
            'created_at'          => Carbon::create(2026, 10, 25, 10, 0, 0),
        ]);

        PesananLab::factory()->create([
            'id_pemesanan'     => $pemesanan->id,
            'id_lab'           => $lab->id,
            'tanggal_dikirim'  => '2026-10-25',
            'estimasi_selesai' => '2026-10-30',
            'biaya_lab'        => 350000,
        ]);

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

        // Eager load relations for map
        $pemesanan->load(['pemeriksaan.pasien', 'pesananLab.lab', 'items.jenisGigi']);

        $export = new LaporanPemesananExport();

        // Act
        $row = $export->map($pemesanan);

        // Assert
        self::assertCount(17, $row);
        self::assertSame(1, $row[0]); // nomor urut
        self::assertSame('PSN-20261025-099', $row[1]);
        self::assertSame('25/10/2026', $row[2]);
        self::assertSame('Budi Santoso', $row[3]);
        self::assertStringContainsString('Gigi Tiruan Sebagian', $row[4]);
        self::assertStringContainsString('Gigi Tiruan Lengkap', $row[4]);
        self::assertSame('25/10/2026', $row[5]);
        self::assertSame('30/10/2026', $row[6]);
        self::assertSame('Lab Mahkota', $row[8]);
        self::assertEquals(1100000.0, $row[9]); // harga gigi
        self::assertEquals(100000.0, $row[10]); // biaya pemasangan
        self::assertEquals(0.0, $row[11]); // diskon %
        self::assertEquals(1200000.0, $row[12]); // total harga pasien
        self::assertEquals(350000.0, $row[13]); // biaya lab
        self::assertSame('Belum Lunas', $row[14]);
        self::assertSame($expectedStatusText, $row[16]);
    }

    /**
     * Test map handles null relationships safely without throwing exceptions.
     */
    public function test_map_handles_null_relations(): void
    {
        // Arrange
        $pemesanan = new Pemesanan([
            'no_pemesanan'        => null,
            'status_booking'      => 'proses_lab',
            'status_bayar_pasien' => 'belum_lunas',
            'biaya_pemasangan'    => 0,
            'diskon'              => 0,
        ]);
        $export = new LaporanPemesananExport();

        // Act
        $row = $export->map($pemesanan);

        // Assert
        self::assertSame('-', $row[1]);
        self::assertSame('Pasien Terhapus', $row[3]);
        self::assertSame('-', $row[4]); // items
        self::assertSame('-', $row[5]); // tgl kirim
        self::assertSame('-', $row[6]); // estimasi
        self::assertSame('-', $row[8]); // lab
        self::assertEquals(0.0, $row[9]);  // harga gigi
        self::assertEquals(0.0, $row[10]); // biaya pemasangan
        self::assertEquals(0.0, $row[12]); // total harga
        self::assertEquals(0.0, $row[13]); // biaya lab
        self::assertSame('Proses Lab', $row[16]);
    }

    /**
     * Test collection filters by date range, status, and search query.
     */
    public function test_collection_filters_records_correctly(): void
    {
        // Arrange
        $pasienA = Pasien::factory()->create(['nama' => 'Citra Kirana']);
        $pasienB = Pasien::factory()->create(['nama' => 'Doni Salman']);

        $pem1 = Pemesanan::factory()->create([
            'id_pemeriksaan' => Pemeriksaan::factory()->create(['id_pasien' => $pasienA->id])->id,
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'    => $pem1->id,
            'tanggal_dikirim' => '2026-10-01',
        ]);

        $pem2 = Pemesanan::factory()->create([
            'id_pemeriksaan' => Pemeriksaan::factory()->create(['id_pasien' => $pasienB->id])->id,
            'status_booking' => 'selesai',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'    => $pem2->id,
            'tanggal_dikirim' => '2026-10-15',
        ]);

        // Act 1: Filter by search
        $exportSearch = new LaporanPemesananExport(search: 'Citra');
        $resultSearch = $exportSearch->collection();
        self::assertTrue($resultSearch->contains('id', $pem1->id));
        self::assertFalse($resultSearch->contains('id', $pem2->id));

        // Act 2: Filter by status
        $exportStatus = new LaporanPemesananExport(status: 'selesai');
        $resultStatus = $exportStatus->collection();
        self::assertFalse($resultStatus->contains('id', $pem1->id));
        self::assertTrue($resultStatus->contains('id', $pem2->id));

        // Act 3: Filter by date range
        $exportDate = new LaporanPemesananExport(dari: '2026-10-10', sampai: '2026-10-20');
        $resultDate = $exportDate->collection();
        self::assertFalse($resultDate->contains('id', $pem1->id));
        self::assertTrue($resultDate->contains('id', $pem2->id));
    }

    /**
     * Test registerEvents returns AfterSheet event listener.
     */
    public function test_register_events_returns_after_sheet(): void
    {
        $export = new LaporanPemesananExport();
        $events = $export->registerEvents();

        self::assertArrayHasKey(AfterSheet::class, $events);
        self::assertIsCallable($events[AfterSheet::class]);
    }

    /**
     * Test collection filters by boundary dates (dari == sampai).
     */
    public function test_collection_filters_with_boundary_dates(): void
    {
        // Arrange
        $pemYesterday = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create(['id_pemesanan' => $pemYesterday->id, 'tanggal_dikirim' => '2026-10-14']);

        $pemTargetDay = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create(['id_pemesanan' => $pemTargetDay->id, 'tanggal_dikirim' => '2026-10-15']);

        $pemTomorrow = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create(['id_pemesanan' => $pemTomorrow->id, 'tanggal_dikirim' => '2026-10-16']);

        // Act: dari == sampai on 2026-10-15
        $export = new LaporanPemesananExport(dari: '2026-10-15', sampai: '2026-10-15');
        $collection = $export->collection();

        // Assert: only pemTargetDay should be included
        self::assertFalse($collection->contains('id', $pemYesterday->id));
        self::assertTrue($collection->contains('id', $pemTargetDay->id));
        self::assertFalse($collection->contains('id', $pemTomorrow->id));
        self::assertSame(1, $collection->count());
    }

    /**
     * Test collection returns empty collection when filters match no data.
     */
    public function test_collection_returns_empty_when_no_match(): void
    {
        $pem = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create(['id_pemesanan' => $pem->id, 'tanggal_dikirim' => '2026-10-15']);

        $export = new LaporanPemesananExport(search: 'KataKunciYangPastiTidakAdaDiDatabase999');
        $collection = $export->collection();

        self::assertTrue($collection->isEmpty());
        self::assertSame(0, $collection->count());
    }

    /**
     * Test export collection verifies exact row counts, nominal mapping, and total sums.
     */
    public function test_export_verifies_exact_rows_and_financial_totals(): void
    {
        // Arrange
        $gigi1 = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);
        $gigi2 = JenisGigi::factory()->create(['estimasi_biaya' => 800000]);

        $pem1 = Pemesanan::factory()->create([
            'biaya_pemasangan' => 100000,
            'diskon'           => 0,
            'harga_pasien'     => 600000,
            'status_booking'   => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'    => $pem1->id,
            'tanggal_dikirim' => '2026-10-20',
            'biaya_lab'       => 150000,
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pem1->id,
            'id_jenis_gigi'     => $gigi1->id,
            'harga_jual_pasien' => 500000,
        ]);

        $pem2 = Pemesanan::factory()->create([
            'biaya_pemasangan' => 100000,
            'diskon'           => 0,
            'harga_pasien'     => 900000,
            'status_booking'   => 'selesai',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'    => $pem2->id,
            'tanggal_dikirim' => '2026-10-21',
            'biaya_lab'       => 250000,
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pem2->id,
            'id_jenis_gigi'     => $gigi2->id,
            'harga_jual_pasien' => 800000,
        ]);

        $export = new LaporanPemesananExport(dari: '2026-10-20', sampai: '2026-10-21');
        $collection = $export->collection();

        // Assert count and financial sums
        self::assertCount(2, $collection);

        // Map rows and assert each column matches
        $row1 = $export->map($collection->firstWhere('id', $pem1->id));
        self::assertEquals(500000.0, $row1[9]);  // harga gigi
        self::assertEquals(100000.0, $row1[10]); // biaya pemasangan
        self::assertEquals(600000.0, $row1[12]); // total harga pasien
        self::assertEquals(150000.0, $row1[13]); // biaya lab
        self::assertSame('Proses Lab', $row1[16]); // status label

        $row2 = $export->map($collection->firstWhere('id', $pem2->id));
        self::assertEquals(800000.0, $row2[9]);
        self::assertEquals(100000.0, $row2[10]);
        self::assertEquals(900000.0, $row2[12]);
        self::assertEquals(250000.0, $row2[13]);
        self::assertSame('Selesai', $row2[16]);

        self::assertEquals(1500000.0, $row1[12] + $row2[12]);
    }

    /**
     * KG-03 Retesting & KG-02 Verification: Excel column M matches stored half-up rounded net price & column P shows tanggal_pelunasan.
     */
    public function test_export_matches_stored_half_up_rounding_and_includes_tanggal_pelunasan(): void
    {
        $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 450005]);

        // Subtotal 450.005 + 50.000 = 500.005; diskon 10% = 50.000,5 -> 500.005 - 50.000,5 = 450.004,5 -> round = 450.005
        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'        => 'QA-102',
            'biaya_pemasangan'    => 50000,
            'diskon'              => 10,
            'harga_pasien'        => 450005,
            'status_bayar_pasien' => 'sudah_lunas',
            'tanggal_pelunasan'   => '2026-12-02',
            'status_booking'      => 'siap_pasang',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan'    => $pemesanan->id,
            'tanggal_dikirim' => '2026-12-02',
            'tanggal_tiba'    => '2026-12-04',
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 450005,
        ]);

        $pemesanan->load(['pemeriksaan.pasien', 'pesananLab.lab', 'items.jenisGigi']);
        $export = new LaporanPemesananExport();
        $row = $export->map($pemesanan);

        self::assertEquals(450005.0, $row[12]); // Kolom M: harus tepat 450005 (bukan 450004)
        self::assertSame('Sudah Lunas', $row[14]); // Kolom O
        self::assertSame('02/12/2026', $row[15]);  // Kolom P: Tanggal Pelunasan
    }

    /**
     * KG-06 Retesting & Regression: Search filters by doctor name as well as patient and lab names.
     */
    public function test_collection_search_filters_by_dokter_name(): void
    {
        $dokter = Dokter::factory()->create(['nama' => 'drg. Zafira1']);
        $pasien = Pasien::factory()->create(['nama' => 'Pasien Uji 1']);
        $lab1 = Laboratorium::factory()->create(['nama_lab' => 'Lab Uji 1']);
        $lab2 = Laboratorium::factory()->create(['nama_lab' => 'Lab Uji 2']);

        $pem1 = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-101',
            'id_pemeriksaan' => Pemeriksaan::factory()->create(['id_pasien' => $pasien->id, 'id_dokter' => $dokter->id])->id,
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create(['id_pemesanan' => $pem1->id, 'id_lab' => $lab1->id]);

        $pem2 = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-102',
            'status_booking' => 'siap_pasang',
        ]);
        PesananLab::factory()->create(['id_pemesanan' => $pem2->id, 'id_lab' => $lab2->id]);

        // Search by doctor name
        $resDokter = (new LaporanPemesananExport(search: 'Zafira1'))->collection();
        self::assertCount(1, $resDokter);
        self::assertTrue($resDokter->contains('id', $pem1->id));

        // Search by lab name
        $resLab = (new LaporanPemesananExport(search: 'Lab Uji 2'))->collection();
        self::assertCount(1, $resLab);
        self::assertTrue($resLab->contains('id', $pem2->id));
    }

    /**
     * KG-15: Search query "0" must not be treated as empty/falsy on screen or Excel export.
     */
    public function test_kg15_export_preserves_zero_search_query_and_matches_screen(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $pasienWithZero = Pasien::factory()->create(['nama' => 'Pasien 0 Khusus']);
        $pasienWithoutZero = Pasien::factory()->create(['nama' => 'Pasien Beta Tanpa Angka']);

        $pemZero = Pemesanan::factory()->create([
            'no_pemesanan'   => 'KG-099',
            'id_pemeriksaan' => Pemeriksaan::factory()->create(['id_pasien' => $pasienWithZero->id])->id,
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create(['id_pemesanan' => $pemZero->id]);

        $pemOther = Pemesanan::factory()->create([
            'no_pemesanan'   => 'KG-111',
            'id_pemeriksaan' => Pemeriksaan::factory()->create(['id_pasien' => $pasienWithoutZero->id])->id,
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create(['id_pemesanan' => $pemOther->id]);

        // Direct export collection with search = "0"
        $collection = (new LaporanPemesananExport(search: '0'))->collection();
        self::assertCount(1, $collection);
        self::assertTrue($collection->contains('id', $pemZero->id));
        self::assertFalse($collection->contains('id', $pemOther->id));

        // Controller web screen loads full JSON reportRows (client-side Alpine/JS getFiltered preserves "0")
        $screenRes = $this->actingAs($admin)->get('/laporan');
        $screenRes->assertOk();
        $screenRes->assertViewHas('reportRows', function ($rows) {
            return $rows->pluck('pasien')->contains('Pasien 0 Khusus');
        });

        // Controller Excel export with ?search=0 passes exact '0' string
        Excel::fake();
        $exportRes = $this->actingAs($admin)->get('/laporan/export?search=0');
        $exportRes->assertOk();
        Excel::assertDownloaded('laporan_pemesanan_gigi_palsu.xlsx', function (LaporanPemesananExport $export) use ($pemZero) {
            $cols = $export->collection();
            return $cols->count() === 1 && (int) $cols->first()->id === (int) $pemZero->id;
        });
    }

    /**
     * KG-16: Real .xlsx cells must preserve numeric 0 instead of writing blank cells for 0% discount or Rp0 total.
     */
    public function test_kg16_export_writes_numeric_zero_in_xlsx_for_zero_discount_and_zero_total(): void
    {
        $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);

        // 0% discount, non-zero total
        $pemZeroDiskon = Pemesanan::factory()->create([
            'no_pemesanan'     => 'KG16-DISKON0',
            'biaya_pemasangan' => 100000,
            'diskon'           => 0,
            'harga_pasien'     => 600000,
            'status_booking'   => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemZeroDiskon->id,
            'biaya_lab'    => 150000,
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pemZeroDiskon->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 500000,
        ]);

        // 100% discount -> Tagihan Pasien (col M) = 0, Biaya Lab (col N) = 0
        $pemZeroTotal = Pemesanan::factory()->create([
            'no_pemesanan'     => 'KG16-TOTAL0',
            'biaya_pemasangan' => 100000,
            'diskon'           => 100,
            'harga_pasien'     => 0,
            'status_booking'   => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemZeroTotal->id,
            'biaya_lab'    => 0,
        ]);
        PemesananItem::create([
            'id_pemesanan'      => $pemZeroTotal->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 500000,
        ]);

        $rawBytes = Excel::raw(new LaporanPemesananExport(), \Maatwebsite\Excel\Excel::XLSX);
        $tempFile = tempnam(sys_get_temp_dir(), 'kg16_') . '.xlsx';
        file_put_contents($tempFile, $rawBytes);

        try {
            $spreadsheet = IOFactory::load($tempFile);
            $sheet = $spreadsheet->getActiveSheet();

            // Headings start at A9 so data rows begin at row 10+
            $rowsByNo = [];
            for ($rowIdx = 9; $rowIdx <= $sheet->getHighestRow(); $rowIdx++) {
                $no = trim((string) $sheet->getCell("B{$rowIdx}")->getValue());
                if ($no !== '') {
                    $rowsByNo[$no] = $rowIdx;
                }
            }

            self::assertArrayHasKey('KG16-DISKON0', $rowsByNo);
            self::assertArrayHasKey('KG16-TOTAL0', $rowsByNo);

            $rowDiskon0 = $rowsByNo['KG16-DISKON0'];
            $cellL = $sheet->getCell("L{$rowDiskon0}");
            self::assertNotNull($cellL->getValue());
            self::assertSame(DataType::TYPE_NUMERIC, $cellL->getDataType());
            self::assertSame(0.0, (float) $cellL->getValue());

            $rowTotal0 = $rowsByNo['KG16-TOTAL0'];
            $cellM = $sheet->getCell("M{$rowTotal0}");
            $cellN = $sheet->getCell("N{$rowTotal0}");
            self::assertNotNull($cellM->getValue());
            self::assertSame(DataType::TYPE_NUMERIC, $cellM->getDataType());
            self::assertSame(0.0, (float) $cellM->getValue());
            self::assertNotNull($cellN->getValue());
            self::assertSame(DataType::TYPE_NUMERIC, $cellN->getDataType());
            self::assertSame(0.0, (float) $cellN->getValue());
        } finally {
            @unlink($tempFile);
        }
    }
}
