<?php

namespace App\Http\Controllers\Web;

use App\Exports\LaporanPemesananExport;
use App\Http\Controllers\Controller;
use App\Models\Pemesanan;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class LaporanWebController extends Controller
{
    public function export(Request $request)
    {
        $rawSearch = trim((string) $request->input('search', ''));
        $rawDari   = trim((string) $request->input('dari', ''));
        $rawSampai = trim((string) $request->input('sampai', ''));
        $rawStatus = trim((string) $request->input('status', ''));

        return Excel::download(
            new LaporanPemesananExport(
                $rawSearch !== '' ? $rawSearch : null,
                $rawDari !== '' ? $rawDari : null,
                $rawSampai !== '' ? $rawSampai : null,
                $rawStatus !== '' ? $rawStatus : null,
            ),
            'laporan_pemesanan_gigi_palsu.xlsx'
        );
    }

    public function index()
    {
        // Mengambil data pemesanan beserta relasinya
        $pesanan = Pemesanan::with([
            'pemeriksaan.pasien',
            'pemeriksaan.dokter',
            'pesananLab.lab',
            'items.jenisGigi'
        ])
            ->whereIn('status_booking', [
                'proses_lab',
                'siap_pasang',
                'selesai'
            ])
            ->whereHas('pesananLab')
            ->orderByDesc('created_at')
            ->get();

        // Menyiapkan data untuk laporan
        $reportRows = $pesanan->map(function ($item) {
            return [
                'id' => $item->id,
                'no' => $item->no_pemesanan,

                'pasien' => $item->pemeriksaan->pasien->nama
                    ?? 'Pasien Terhapus',

                'dokter' => $item->pemeriksaan->dokter->nama
                    ?? '-',

                'jenis' => $item->items
                    ->pluck('jenisGigi.nama_jenis')
                    ->filter()
                    ->join(', ') ?: '-',

                'tgl' => optional($item->pesananLab?->tanggal_dikirim)
                    ->format('Y-m-d'),

                'tglSelesai' => optional($item->pesananLab?->estimasi_selesai)
                    ->format('Y-m-d'),

                'laboratorium' => $item->pesananLab->lab->nama_lab
                    ?? '-',

                'biayaLab' => (float) ($item->pesananLab->biaya_lab ?? 0),

                'harga' => (float) $item->harga_pasien,

                'status' => $item->status_booking,
            ];
        })->values();

        return view('laporan.index', [
            'pesanan' => $pesanan,
            'reportRows' => $reportRows,

            // Jumlah pesanan yang masih diproses di laboratorium
            'pesananBelumTiba' => $pesanan
                ->where('status_booking', 'proses_lab')
                ->count(),

            // Jumlah pesanan yang sudah tiba atau selesai
            'pesananSudahTiba' => $pesanan
                ->whereIn('status_booking', ['siap_pasang', 'selesai'])
                ->count(),
        ]);
    }
}
