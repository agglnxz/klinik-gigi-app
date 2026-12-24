<?php

namespace Tests\Unit\Controllers;

use App\Http\Controllers\Web\PemesananWebController;
use App\Models\Dokter;
use App\Models\JenisGigi;
use App\Models\Notifikasi;
use App\Models\Pasien;
use App\Models\Pemeriksaan;
use App\Models\Pemesanan;
use App\Models\PemesananItem;
use App\Models\PesananLab;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PemesananWebControllerTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Test index displays view and calculates dashboard statistics.
     */
    public function test_index_displays_view_with_stats(): void
    {
        // Arrange
        Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        Pemesanan::factory()->create(['status_booking' => 'selesai']);

        $request = Request::create('/pemesanan', 'GET');
        $controller = new PemesananWebController();

        // Act
        $response = $controller->index($request);

        // Assert
        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.index', $response->name());

        $data = $response->getData();
        self::assertArrayHasKey('data', $data);
        self::assertArrayHasKey('totalPesanan', $data);
        self::assertArrayHasKey('sedangDiproses', $data);
        self::assertArrayHasKey('pesananSelesai', $data);
    }

    /**
     * Test show returns pemesanan.show view.
     */
    public function test_show_returns_view(): void
    {
        $pemesanan = Pemesanan::factory()->create();
        $controller = new PemesananWebController();

        $response = $controller->show($pemesanan->id);

        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.show', $response->name());
        self::assertTrue($response->getData()['data']->is($pemesanan));
    }

    /**
     * Test invoice groups items by dental type and returns invoice view.
     */
    public function test_invoice_returns_view_with_grouped_items(): void
    {
        $pemesanan = Pemesanan::factory()->create();
        $gigi = JenisGigi::factory()->create(['nama_jenis' => 'Akrilik Mahkota']);
        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 500000,
        ]);

        $controller = new PemesananWebController();
        $response = $controller->invoice($pemesanan->id);

        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.invoice', $response->name());

        $grouped = $response->getData()['groupedItems'];
        self::assertTrue($grouped->has('Akrilik Mahkota'));
    }

    /**
     * Test create auto-generates order number prefix PSN-YYYYMMDD-001.
     */
    public function test_create_generates_auto_numbering(): void
    {
        $controller = new PemesananWebController();
        $response = $controller->create();

        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.create', $response->name());

        $prefix = now()->format('Ymd');
        self::assertStringStartsWith('PSN-' . $prefix, $response->getData()['no_pemesanan']);
    }

    /**
     * Test store calculates subtotal, discount, and saves patient price correctly.
     */
    public function test_store_calculates_price_with_discount_and_creates_items(): void
    {
        // Arrange
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi1 = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);
        $gigi2 = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);

        // Biaya Pemasangan = 200.000, Total Gigi = 1.000.000 -> Subtotal = 1.200.000
        // Diskon 10% = 120.000 -> Harga Pasien = 1.080.000
        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-20261025-777',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '200.000', // Contains dots to test string cleaning
            'diskon'              => 10,
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi1->id, $gigi2->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->store($request);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(route('pemesanan.index'), $response->getTargetUrl());

        $pemesanan = Pemesanan::where('no_pemesanan', 'PSN-20261025-777')->first();
        self::assertNotNull($pemesanan);
        self::assertEquals(200000, (float) $pemesanan->biaya_pemasangan);
        self::assertEquals(1080000, (float) $pemesanan->harga_pasien);
        self::assertSame('pending', $pemesanan->status_booking);
        self::assertSame(2, PemesananItem::where('id_pemesanan', $pemesanan->id)->count());
    }

    /**
     * Test updateStatus modifies order status when dental work has arrived from lab.
     */
    public function test_update_status_updates_record(): void
    {
        $pemesanan = Pemesanan::factory()->create([
            'status_booking'      => 'proses_lab',
            'status_bayar_pasien' => 'belum_lunas',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => now()->toDateString(),
        ]);

        $request = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking'      => 'siap_pasang',
            'status_bayar_pasien' => 'sudah_lunas',
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();
        $response = $controller->updateStatus($request, $pemesanan->id);

        self::assertInstanceOf(RedirectResponse::class, $response);
        $pemesanan->refresh();
        self::assertSame('siap_pasang', $pemesanan->status_booking);
        self::assertSame('sudah_lunas', $pemesanan->status_bayar_pasien);
    }

    /**
     * Test updateStatus rejects ready/completed statuses when lab order has not arrived.
     */
    public function test_update_status_rejects_siap_pasang_when_not_arrived_from_lab(): void
    {
        $pemesanan = Pemesanan::factory()->create([
            'status_booking' => 'proses_lab',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => null,
        ]);

        $request = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking' => 'siap_pasang',
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        $this->expectException(ValidationException::class);
        $controller->updateStatus($request, $pemesanan->id);
    }

    /**
     * Test edit forbids non-direktur users.
     */
    public function test_edit_forbids_non_direktur(): void
    {
        $admin = User::factory()->create(['role' => 'Admin']);
        Auth::login($admin);

        $pemesanan = Pemesanan::factory()->create();
        $controller = new PemesananWebController();

        $response = $controller->edit($pemesanan->id);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(route('pemesanan.index'), $response->getTargetUrl());
        self::assertTrue(session()->has('error'));
    }

    /**
     * Test edit allows Direktur user.
     */
    public function test_edit_allows_direktur(): void
    {
        $direktur = User::factory()->create(['role' => 'Direktur']);
        Auth::login($direktur);

        $pemesanan = Pemesanan::factory()->create();
        $controller = new PemesananWebController();

        $response = $controller->edit($pemesanan->id);

        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.update', $response->name());
    }

    /**
     * Test update recalculates price, updates items, and cleans up notifications if status is completed.
     */
    public function test_update_recalculates_and_cleans_notifications(): void
    {
        // Arrange
        $direktur = User::factory()->create(['role' => 'Direktur']);
        Auth::login($direktur);

        $pemesanan = Pemesanan::factory()->create(['status_booking' => 'proses_lab']);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => now()->toDateString(),
        ]);
        Notifikasi::factory()->create(['pemesanan_id' => $pemesanan->id]);

        $gigiBaru = JenisGigi::factory()->create(['estimasi_biaya' => 800000]);

        $request = Request::create("/pemesanan/{$pemesanan->id}", 'PUT', [
            'no_pemesanan'        => $pemesanan->no_pemesanan,
            'id_pemeriksaan'      => $pemesanan->id_pemeriksaan,
            'biaya_pemasangan'    => '100000',
            'diskon'              => 0,
            'status_bayar_pasien' => 'sudah_lunas',
            'status_booking'      => 'selesai', // trigger notification cleanup
            'items'               => [$gigiBaru->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->update($request, $pemesanan->id);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(route('pemesanan.index'), $response->getTargetUrl());

        $pemesanan->refresh();
        self::assertSame('selesai', $pemesanan->status_booking);
        self::assertEquals(900000, (float) $pemesanan->harga_pasien);

        // Notifications should be deleted
        self::assertSame(0, Notifikasi::where('pemesanan_id', $pemesanan->id)->count());

        // Pivot items updated
        self::assertSame(1, PemesananItem::where('id_pemesanan', $pemesanan->id)->count());
        $savedItem = PemesananItem::where('id_pemesanan', $pemesanan->id)->first();
        self::assertSame($gigiBaru->id, $savedItem->id_jenis_gigi);
        self::assertEquals(800000.0, (float) $savedItem->harga_jual_pasien);
    }

    /**
     * Test destroy allows Direktur and rejects non-direktur.
     */
    public function test_destroy_authorization(): void
    {
        $pemesanan = Pemesanan::factory()->create();
        $controller = new PemesananWebController();

        // 1. Non-direktur rejected
        $admin = User::factory()->create(['role' => 'Admin']);
        Auth::login($admin);
        $resNonDirektur = $controller->destroy($pemesanan->id);
        self::assertInstanceOf(RedirectResponse::class, $resNonDirektur);
        self::assertNotSoftDeleted('pemesanan', ['id' => $pemesanan->id]);

        // 2. Direktur allowed
        $direktur = User::factory()->create(['role' => 'Direktur']);
        Auth::login($direktur);
        $resDirektur = $controller->destroy($pemesanan->id);
        self::assertInstanceOf(RedirectResponse::class, $resDirektur);
        self::assertSoftDeleted('pemesanan', ['id' => $pemesanan->id]);
    }

    /**
     * Test pemesananRiwayat returns view with completed and arrived orders.
     */
    public function test_pemesanan_riwayat_returns_view(): void
    {
        Pemesanan::factory()->create(['status_booking' => 'selesai']);
        Pemesanan::factory()->create(['status_booking' => 'siap_pasang']);

        $request = Request::create('/riwayat-pemesanan', 'GET');
        $controller = new PemesananWebController();

        $response = $controller->pemesananRiwayat($request);

        self::assertInstanceOf(View::class, $response);
        self::assertSame('riwayat_pemesanan.index', $response->name());

        $data = $response->getData();
        self::assertArrayHasKey('riwayat', $data);
        self::assertArrayHasKey('totalPesanan', $data);
        self::assertArrayHasKey('telahTiba', $data);
        self::assertArrayHasKey('pesananSelesai', $data);
    }

    /**
     * Test invoice view contains complete patient identity, dental items, and billing data.
     */
    public function test_invoice_provides_complete_order_data_for_print(): void
    {
        // Arrange
        $pasien = Pasien::factory()->create([
            'no_rm'  => 'RM-INV-2026',
            'nama'   => 'Ny. Siti Aminah',
            'kontak' => '081234567899',
        ]);
        $dokter = Dokter::factory()->create(['nama' => 'drg. Budi Raharjo']);
        $pemeriksaan = Pemeriksaan::factory()->create([
            'id_pasien' => $pasien->id,
            'id_dokter' => $dokter->id,
        ]);
        $gigiA = JenisGigi::factory()->create(['nama_jenis' => 'Crown Zirconia', 'estimasi_biaya' => 600000]);
        $gigiB = JenisGigi::factory()->create(['nama_jenis' => 'Inlay Porselein', 'estimasi_biaya' => 300000]);

        $pemesanan = Pemesanan::factory()->create([
            'id_pemeriksaan'      => $pemeriksaan->id,
            'no_pemesanan'        => 'PSN-INV-999',
            'biaya_pemasangan'    => 150000,
            'diskon'              => 10,
            'harga_pasien'        => 1485000,
            'status_bayar_pasien' => 'sudah_lunas',
            'status_booking'      => 'siap_pasang',
        ]);

        PemesananItem::create(['id_pemesanan' => $pemesanan->id, 'id_jenis_gigi' => $gigiA->id, 'harga_jual_pasien' => 600000]);
        PemesananItem::create(['id_pemesanan' => $pemesanan->id, 'id_jenis_gigi' => $gigiA->id, 'harga_jual_pasien' => 600000]);
        PemesananItem::create(['id_pemesanan' => $pemesanan->id, 'id_jenis_gigi' => $gigiB->id, 'harga_jual_pasien' => 300000]);

        $controller = new PemesananWebController();

        // Act
        $response = $controller->invoice($pemesanan->id);

        // Assert
        self::assertInstanceOf(View::class, $response);
        self::assertSame('pemesanan.invoice', $response->name());

        $data = $response->getData();
        self::assertArrayHasKey('data', $data);
        self::assertArrayHasKey('groupedItems', $data);
        self::assertArrayHasKey('totalItemGigi', $data);
        self::assertArrayHasKey('biayaPemasangan', $data);
        self::assertArrayHasKey('diskon', $data);
        self::assertArrayHasKey('totalTagihan', $data);

        $orderData = $data['data'];
        // Identitas pasien & dokter
        self::assertSame('RM-INV-2026', $orderData->pemeriksaan->pasien->no_rm);
        self::assertSame('Ny. Siti Aminah', $orderData->pemeriksaan->pasien->nama);
        self::assertSame('081234567899', $orderData->pemeriksaan->pasien->kontak);
        self::assertSame('drg. Budi Raharjo', $orderData->pemeriksaan->dokter->nama);

        // Rincian biaya pasien, status pembayaran & booking
        self::assertEquals(1500000.0, $data['totalItemGigi']);
        self::assertEquals(150000.0, $data['biayaPemasangan']);
        self::assertEquals(10.0, $data['diskon']);
        self::assertEquals(1485000.0, $data['totalTagihan']);
        self::assertSame('sudah_lunas', $orderData->status_bayar_pasien);
        self::assertSame('siap_pasang', $orderData->status_booking);

        // Verifikasi rincian grouped items
        $grouped = $data['groupedItems'];
        self::assertTrue($grouped->has('Crown Zirconia'));
        self::assertCount(2, $grouped->get('Crown Zirconia'));
        self::assertTrue($grouped->has('Inlay Porselein'));
        self::assertCount(1, $grouped->get('Inlay Porselein'));
    }

    /**
     * Test store fails and does not save data when pemeriksaan is missing or invalid.
     */
    public function test_store_fails_without_pemeriksaan_and_does_not_save_data(): void
    {
        $gigi = JenisGigi::factory()->create();

        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-001',
            'id_pemeriksaan'      => 99999, // non-existent
            'biaya_pemasangan'    => '100000',
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($request);
            self::fail('Expected ValidationException for non-existent id_pemeriksaan');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('id_pemeriksaan', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);
    }

    /**
     * Test store fails and does not save data when items array is missing or empty.
     */
    public function test_store_fails_without_items_and_does_not_save_data(): void
    {
        $pemeriksaan = Pemeriksaan::factory()->create();

        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-002',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '100000',
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [], // empty items
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($request);
            self::fail('Expected ValidationException for empty items array');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('items', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);
    }

    /**
     * Test store fails and does not save data when biaya_pemasangan is negative.
     */
    public function test_store_fails_with_negative_installation_fee_and_does_not_save_data(): void
    {
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi = JenisGigi::factory()->create();

        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-003',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '-50000',
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($request);
            self::fail('Expected ValidationException for negative biaya_pemasangan');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('biaya_pemasangan', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);
    }

    /**
     * Test store fails and does not save data when jenis gigi ID in items is invalid.
     */
    public function test_store_fails_with_invalid_jenis_gigi_id_and_does_not_save_data(): void
    {
        $pemeriksaan = Pemeriksaan::factory()->create();

        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-004',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '100000',
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [99999], // non-existent dental type
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($request);
            self::fail('Expected ValidationException for invalid items.*');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('items.0', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);
    }

    /**
     * Test store fails and does not save data when discount exceeds 100%.
     */
    public function test_store_fails_with_invalid_discount_and_does_not_save_data(): void
    {
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi = JenisGigi::factory()->create();

        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-005',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '100000',
            'diskon'              => 150, // exceeds max:100
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($request);
            self::fail('Expected ValidationException for invalid diskon > 100');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('diskon', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);
    }

    /**
     * Test store and updateStatus fail when status values are outside allowed list.
     */
    public function test_store_and_update_status_fail_with_invalid_status_enum(): void
    {
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi = JenisGigi::factory()->create();

        $storeRequest = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-FAIL-006',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '100000',
            'status_bayar_pasien' => 'kredit_cicilan', // invalid enum
            'items'               => [$gigi->id],
        ]);
        $storeRequest->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->store($storeRequest);
            self::fail('Expected ValidationException for invalid enum status_bayar_pasien');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status_bayar_pasien', $e->errors());
        }

        self::assertDatabaseCount('pemesanan', 0);

        $pemesanan = Pemesanan::factory()->create(['status_booking' => 'pending']);
        $statusRequest = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking' => 'tuntas_selamanya', // invalid enum
        ]);
        $statusRequest->setLaravelSession(app('session.store'));

        try {
            $controller->updateStatus($statusRequest, $pemesanan->id);
            self::fail('Expected ValidationException for invalid enum status_booking');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status_booking', $e->errors());
        }
    }

    /**
     * Test store price calculation with single item, 0% discount, and installation fee.
     */
    public function test_store_calculates_single_item_zero_discount_with_installation_fee(): void
    {
        // Arrange
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);

        // Item 500.000 + Biaya Pasang 100.000, diskon 0% -> Total 600.000
        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-CALC-SINGLE',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '100.000',
            'diskon'              => 0,
            'status_bayar_pasien' => 'belum_lunas',
            'items'               => [$gigi->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->store($request);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        $order = Pemesanan::where('no_pemesanan', 'PSN-CALC-SINGLE')->first();
        self::assertNotNull($order);
        self::assertEquals(100000.0, (float) $order->biaya_pemasangan);
        self::assertEquals(600000.0, (float) $order->harga_pasien);
    }

    /**
     * Test store price calculation with multiple items and 100% discount.
     */
    public function test_store_calculates_multiple_items_with_discount_100_percent(): void
    {
        // Arrange
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi1 = JenisGigi::factory()->create(['estimasi_biaya' => 600000]);
        $gigi2 = JenisGigi::factory()->create(['estimasi_biaya' => 400000]);

        // Total gigi 1.000.000 + Pasang 200.000 = 1.200.000, Diskon 100% -> Total 0
        $request = Request::create('/pemesanan', 'POST', [
            'no_pemesanan'        => 'PSN-CALC-FREE',
            'id_pemeriksaan'      => $pemeriksaan->id,
            'biaya_pemasangan'    => '200.000',
            'diskon'              => 100,
            'status_bayar_pasien' => 'sudah_lunas',
            'items'               => [$gigi1->id, $gigi2->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->store($request);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        $order = Pemesanan::where('no_pemesanan', 'PSN-CALC-FREE')->first();
        self::assertNotNull($order);
        self::assertEquals(200000.0, (float) $order->biaya_pemasangan);
        self::assertEquals(0.0, (float) $order->harga_pasien);
        self::assertSame(2, PemesananItem::where('id_pemesanan', $order->id)->count());
    }

    /**
     * Test updateStatus updates only order and payment statuses, leaving order details untouched.
     */
    public function test_update_status_does_not_alter_order_details(): void
    {
        // Arrange
        $pemeriksaan = Pemeriksaan::factory()->create();
        $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 600000]);

        $pemesanan = Pemesanan::factory()->create([
            'id_pemeriksaan'      => $pemeriksaan->id,
            'no_pemesanan'        => 'PSN-STATIC-001',
            'biaya_pemasangan'    => 250000,
            'harga_pasien'        => 850000,
            'status_booking'      => 'proses_lab',
            'status_bayar_pasien' => 'belum_lunas',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => now()->toDateString(),
        ]);

        PemesananItem::create([
            'id_pemesanan'      => $pemesanan->id,
            'id_jenis_gigi'     => $gigi->id,
            'harga_jual_pasien' => 600000,
        ]);

        $request = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking'      => 'siap_pasang',
            'status_bayar_pasien' => 'sudah_lunas',
            // Even if an attacker tries to pass altered amounts via status endpoint:
            'harga_pasien'        => 10000,
            'biaya_pemasangan'    => 5000,
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->updateStatus($request, $pemesanan->id);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        $pemesanan->refresh();

        // Statuses are updated
        self::assertSame('siap_pasang', $pemesanan->status_booking);
        self::assertSame('sudah_lunas', $pemesanan->status_bayar_pasien);

        // Core order details must NOT be modified
        self::assertSame('PSN-STATIC-001', $pemesanan->no_pemesanan);
        self::assertEquals(250000.0, (float) $pemesanan->biaya_pemasangan);
        self::assertEquals(850000.0, (float) $pemesanan->harga_pasien);
        self::assertSame(1, PemesananItem::where('id_pemesanan', $pemesanan->id)->count());
    }

    /**
     * Data provider untuk role non-direktur (Admin dan Marketing).
     *
     * @return array<string, array{string}>
     */
    public static function nonDirekturRoles(): array
    {
        return [
            'role_admin'     => ['Admin'],
            'role_marketing' => ['Marketing'],
        ];
    }

    /**
     * Test update action is forbidden for Admin and Marketing roles.
     */
    #[DataProvider('nonDirekturRoles')]
    public function test_update_forbids_non_direktur_roles(string $role): void
    {
        // Arrange
        $user = User::factory()->create(['role' => $role]);
        Auth::login($user);

        $pemesanan = Pemesanan::factory()->create([
            'no_pemesanan'     => 'PSN-SECURE-001',
            'biaya_pemasangan' => 200000,
            'harga_pasien'     => 700000,
        ]);

        $request = Request::create("/pemesanan/{$pemesanan->id}", 'PUT', [
            'no_pemesanan'        => 'PSN-SECURE-001',
            'id_pemeriksaan'      => $pemesanan->id_pemeriksaan,
            'biaya_pemasangan'    => '999999',
            'status_bayar_pasien' => 'sudah_lunas',
            'status_booking'      => 'selesai',
            'items'               => [JenisGigi::factory()->create()->id],
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        // Act
        $response = $controller->update($request, $pemesanan->id);

        // Assert
        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(route('pemesanan.index'), $response->getTargetUrl());
        self::assertTrue(session()->has('error'));

        // Database record remains unchanged
        $pemesanan->refresh();
        self::assertEquals(200000.0, (float) $pemesanan->biaya_pemasangan);
        self::assertEquals(700000.0, (float) $pemesanan->harga_pasien);
    }

    /**
     * Test edit action is forbidden for Marketing role.
     */
    public function test_edit_forbids_marketing_role(): void
    {
        $marketing = User::factory()->create(['role' => 'Marketing']);
        Auth::login($marketing);

        $pemesanan = Pemesanan::factory()->create();
        $controller = new PemesananWebController();

        $response = $controller->edit($pemesanan->id);

        self::assertInstanceOf(RedirectResponse::class, $response);
        self::assertSame(route('pemesanan.index'), $response->getTargetUrl());
        self::assertTrue(session()->has('error'));
    }

    /**
     * KG-01 Retesting: Completed order cannot have payment reverted to belum_lunas.
     */
    public function test_update_status_rejects_reverting_payment_to_unpaid_when_already_completed(): void
    {
        $pemesanan = Pemesanan::factory()->create([
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
            'tanggal_pelunasan'   => '2026-12-20',
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => '2026-12-19',
        ]);

        $request = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_bayar_pasien' => 'belum_lunas',
        ]);
        $request->setLaravelSession(app('session.store'));

        $controller = new PemesananWebController();

        try {
            $controller->updateStatus($request, $pemesanan->id);
            self::fail('Expected ValidationException when reverting payment on completed order');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status_bayar_pasien', $e->errors());
        }

        $pemesanan->refresh();
        self::assertSame('selesai', $pemesanan->status_booking);
        self::assertSame('sudah_lunas', $pemesanan->status_bayar_pasien);
    }

    /**
     * KG-01 Regression: Completing order when arrived but unpaid is rejected, and succeeds once arrived and paid.
     */
    public function test_update_status_enforces_paid_and_arrived_rules_for_selesai(): void
    {
        $pemesanan = Pemesanan::factory()->create([
            'status_booking'      => 'siap_pasang',
            'status_bayar_pasien' => 'belum_lunas',
            'tanggal_pelunasan'   => null,
        ]);
        PesananLab::factory()->create([
            'id_pemesanan' => $pemesanan->id,
            'tanggal_tiba' => '2026-12-19',
        ]);

        $controller = new PemesananWebController();

        // Arrived but belum_lunas -> rejected
        $failReq = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking' => 'selesai',
        ]);
        $failReq->setLaravelSession(app('session.store'));

        try {
            $controller->updateStatus($failReq, $pemesanan->id);
            self::fail('Expected ValidationException for unpaid order transitioning to selesai');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('status_bayar_pasien', $e->errors());
        }

        // Arrived AND sudah_lunas -> succeeds
        $okReq = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
            'status_booking'      => 'selesai',
            'status_bayar_pasien' => 'sudah_lunas',
        ]);
        $okReq->setLaravelSession(app('session.store'));
        $response = $controller->updateStatus($okReq, $pemesanan->id);

        self::assertInstanceOf(RedirectResponse::class, $response);
        $pemesanan->refresh();
        self::assertSame('selesai', $pemesanan->status_booking);
        self::assertSame('sudah_lunas', $pemesanan->status_bayar_pasien);
        self::assertNotNull($pemesanan->tanggal_pelunasan);
    }

    /**
     * KG-02 Retesting & Regression: Records tanggal_pelunasan on first payment and preserves it across subsequent edits.
     */
    public function test_tanggal_pelunasan_is_recorded_when_paid_and_preserved_on_later_edits(): void
    {
        try {
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-20 10:00:00'));

            // New unpaid booking -> tanggal_pelunasan null
            $pemesanan = Pemesanan::factory()->create([
                'status_booking'      => 'siap_pasang',
                'status_bayar_pasien' => 'belum_lunas',
                'tanggal_pelunasan'   => null,
            ]);
            PesananLab::factory()->create([
                'id_pemesanan' => $pemesanan->id,
                'tanggal_tiba' => '2026-12-19',
            ]);
            self::assertNull($pemesanan->tanggal_pelunasan);

            $controller = new PemesananWebController();

            // Mark paid on 2026-12-20
            $payReq = Request::create("/pemesanan/{$pemesanan->id}/update-status", 'PATCH', [
                'status_bayar_pasien' => 'sudah_lunas',
            ]);
            $payReq->setLaravelSession(app('session.store'));
            $controller->updateStatus($payReq, $pemesanan->id);

            $pemesanan->refresh();
            self::assertSame('sudah_lunas', $pemesanan->status_bayar_pasien);
            self::assertSame('2026-12-20', $pemesanan->tanggal_pelunasan->toDateString());

            // Edit other details by Direktur next day (2026-12-21) -> original tanggal_pelunasan must stay 2026-12-20
            \Carbon\Carbon::setTestNow(\Carbon\Carbon::parse('2026-12-21 14:00:00'));
            $direktur = User::factory()->create(['role' => 'Direktur']);
            Auth::login($direktur);
            $gigi = JenisGigi::factory()->create(['estimasi_biaya' => 500000]);

            $editReq = Request::create("/pemesanan/{$pemesanan->id}", 'PUT', [
                'no_pemesanan'        => $pemesanan->no_pemesanan,
                'id_pemeriksaan'      => $pemesanan->id_pemeriksaan,
                'biaya_pemasangan'    => '50000',
                'diskon'              => 0,
                'status_bayar_pasien' => 'sudah_lunas',
                'status_booking'      => 'selesai',
                'items'               => [$gigi->id],
            ]);
            $editReq->setLaravelSession(app('session.store'));
            $controller->update($editReq, $pemesanan->id);

            $pemesanan->refresh();
            self::assertSame('2026-12-20', $pemesanan->tanggal_pelunasan->toDateString());
        } finally {
            \Carbon\Carbon::setTestNow(null);
        }
    }
}
