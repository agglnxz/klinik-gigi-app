<?php

namespace Tests\Unit\Controllers;

use App\Exports\LaporanPemesananExport;
use App\Http\Controllers\Web\LaporanWebController;
use App\Models\Dokter;
use App\Models\Pasien;
use App\Models\Pemeriksaan;
use App\Models\Pemesanan;
use App\Models\PesananLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Tests\TestCase;

class LaporanWebControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test index displays report rows and order counts.
     */
    public function test_index_returns_view_with_report_rows(): void
    {
        // Arrange
        $p1 = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        $p2 = Pemesanan::factory()->create(['status_booking' => 'selesai']);
        PesananLab::factory()->create(['id_pemesanan' => $p1->id]);
        PesananLab::factory()->create(['id_pemesanan' => $p2->id, 'tanggal_tiba' => now()->toDateString()]);

        $controller = new LaporanWebController();

        // Act
        $response = $controller->index();

        // Assert
        self::assertInstanceOf(View::class, $response);
        self::assertSame('laporan.index', $response->name());

        $data = $response->getData();
        self::assertArrayHasKey('pesanan', $data);
        self::assertArrayHasKey('reportRows', $data);
        self::assertSame(1, $data['pesananBelumTiba']);
        self::assertSame(1, $data['pesananSudahTiba']);
    }

    /**
     * Test export triggers Excel::download with LaporanPemesananExport.
     */
    public function test_export_triggers_excel_download(): void
    {
        // Arrange
        Excel::fake();

        $request = Request::create('/laporan/export', 'GET', [
            'search' => 'Budi',
            'dari'   => '2026-10-01',
            'sampai' => '2026-10-31',
            'status' => 'selesai',
        ]);

        $controller = new LaporanWebController();

        // Act
        $controller->export($request);

        // Assert
        Excel::assertDownloaded('laporan_pemesanan_gigi_palsu.xlsx', function (LaporanPemesananExport $export) {
            $reflection = new \ReflectionClass($export);
            $searchProp = $reflection->getProperty('search');
            $dariProp = $reflection->getProperty('dari');
            $sampaiProp = $reflection->getProperty('sampai');
            $statusProp = $reflection->getProperty('status');

            return $searchProp->getValue($export) === 'Budi'
                && $dariProp->getValue($export) === '2026-10-01'
                && $sampaiProp->getValue($export) === '2026-10-31'
                && $statusProp->getValue($export) === 'selesai';
        });
    }

    /**
     * KG-05 & KG-06: Verify reportRows includes dokter name and rendered view counts only 'selesai' in sumSelesai.
     */
    public function test_index_includes_dokter_in_report_rows_and_view_separates_siap_pasang_from_selesai(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        $dokter = Dokter::factory()->create(['nama' => 'drg. Zafira1']);
        $pasien = Pasien::factory()->create(['nama' => 'Pasien Uji 1']);
        $pemeriksaan = Pemeriksaan::factory()->create([
            'id_pasien' => $pasien->id,
            'id_dokter' => $dokter->id,
        ]);

        $o1 = Pemesanan::factory()->create([
            'id_pemeriksaan' => $pemeriksaan->id,
            'no_pemesanan'   => 'QA-101',
            'status_booking' => 'proses_lab',
        ]);
        $o2 = Pemesanan::factory()->create(['status_booking' => 'siap_pasang']);
        $o3 = Pemesanan::factory()->create(['status_booking' => 'selesai']);
        PesananLab::factory()->create(['id_pemesanan' => $o1->id]);
        PesananLab::factory()->create(['id_pemesanan' => $o2->id, 'tanggal_tiba' => now()->toDateString()]);
        PesananLab::factory()->create(['id_pemesanan' => $o3->id, 'tanggal_tiba' => now()->toDateString()]);

        $response = $this->actingAs($admin)->get('/laporan');

        $response->assertOk();
        $rows = $response->viewData('reportRows');
        $qa101 = $rows->firstWhere('no', 'QA-101');
        self::assertNotNull($qa101);
        self::assertSame('drg. Zafira1', $qa101['dokter']);

        // Ensure JS counts only status === "selesai" for sumSelesai and filters on row.dokter
        $response->assertSee('r.status === "selesai"', false);
        $response->assertSee('(row.dokter || \'\').toLowerCase().includes(cari)', false);
    }

    /**
     * KG-09: LaporanWebController::index must exclude bookings without PesananLab so it matches LaporanPemesananExport.
     */
    public function test_index_excludes_orders_without_pesanan_lab_to_match_export(): void
    {
        $valid = Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-101',
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create(['id_pemesanan' => $valid->id]);

        // Orphan booking without PesananLab record (e.g. QA-444)
        Pemesanan::factory()->create([
            'no_pemesanan'   => 'QA-444',
            'status_booking' => 'proses_lab',
        ]);

        $viewData = (new LaporanWebController())->index()->getData();
        $webNos = $viewData['reportRows']->pluck('no')->all();
        $exportNos = (new LaporanPemesananExport())->collection()->pluck('no_pemesanan')->all();

        self::assertSame(['QA-101'], $webNos);
        self::assertSame($exportNos, $webNos);
    }
}
