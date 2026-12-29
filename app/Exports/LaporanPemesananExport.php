<?php

namespace App\Exports;

use App\Models\Pemesanan;
use App\Models\PesananLab;
use Illuminate\Support\Collection;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithCustomStartCell;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\PageSetup;
use PhpOffice\PhpSpreadsheet\Worksheet\Drawing;

class LaporanPemesananExport implements
    FromCollection,
    WithHeadings,
    WithMapping,
    WithCustomStartCell,
    WithStrictNullComparison,
    WithEvents
{
    private ?Collection $data = null;
    private int $nomor = 0;

    public function __construct(
        private readonly ?string $search = null,
        private readonly ?string $dari = null,
        private readonly ?string $sampai = null,
        private readonly ?string $status = null,
    ) {
    }

    // =====================================================
    // DATA PEMESANAN
    // =====================================================

    public function collection(): Collection
    {
        if ($this->data !== null) {
            return $this->data;
        }

        $query = Pemesanan::with([
            'pemeriksaan.pasien',
            'pemeriksaan.dokter',
            'pesananLab.lab',
            'items.jenisGigi',
        ])
            ->whereIn('status_booking', [
                'proses_lab',
                'siap_pasang',
                'selesai',
            ])
            ->whereHas('pesananLab', function ($q) {
                $q->when($this->dari !== null && $this->dari !== '', function ($query) {
                    $query->whereDate('tanggal_dikirim', '>=', $this->dari);
                });

                $q->when($this->sampai !== null && $this->sampai !== '', function ($query) {
                    $query->whereDate('tanggal_dikirim', '<=', $this->sampai);
                });
            });

        $query->when($this->status !== null && $this->status !== '', function ($q) {
            $q->where('status_booking', $this->status);
        });

        $query->when($this->search !== null && $this->search !== '', function ($q) {
            $search = '%' . $this->search . '%';

            $q->where(function ($query) use ($search) {
                $query->whereHas('pemeriksaan.pasien', function ($q) use ($search) {
                    $q->where('nama', 'like', $search);
                })
                ->orWhereHas('pemeriksaan.dokter', function ($q) use ($search) {
                    $q->where('nama', 'like', $search);
                })
                ->orWhereHas('pesananLab.lab', function ($q) use ($search) {
                    $q->where('nama_lab', 'like', $search);
                })
                ->orWhereHas('items.jenisGigi', function ($q) use ($search) {
                    $q->where('nama_jenis', 'like', $search);
                })
                ->orWhere('no_pemesanan', 'like', $search);
            });
        });

        $query->orderByDesc(
            PesananLab::select('tanggal_dikirim')
                ->whereColumn('pesanan_lab.id_pemesanan', 'pemesanan.id')
                ->limit(1)
        );

        return $this->data = $query->get();
    }

    public function startCell(): string
    {
        return 'A9';
    }

    // =====================================================
    // HEADER TABEL
    // =====================================================

    public function headings(): array
    {
        return [
            'No',
            'No Pemesanan',
            'Tanggal Pesan',
            'Nama Pasien',
            'Rincian Jenis Gigi dan Jumlah',
            'Tanggal Dikirim ke Lab',
            'Estimasi Selesai Lab',
            'Tanggal Tiba di Klinik',
            'Laboratorium',
            'Harga Gigi',
            'Biaya Pemasangan',
            'Diskon (%)',
            'Total Harga Pasien',
            'Biaya Laboratorium',
            'Status Pembayaran',
            'Tanggal Pelunasan',
            'Status Pemesanan',
        ];
    }

    // =====================================================
    // FORMAT TANGGAL
    // =====================================================

    private function formatTanggal($tanggal): string
    {
        if (empty($tanggal)) {
            return '-';
        }

        try {
            return Carbon::parse($tanggal)->format('d/m/Y');
        } catch (\Throwable $e) {
            return '-';
        }
    }

    // =====================================================
    // PERHITUNGAN KEUANGAN
    // =====================================================

    private function hitungKeuangan($pemesanan): array
    {
        $hargaGigi = (float) $pemesanan->items->sum('harga_jual_pasien');

        $biayaPemasangan = (float) ($pemesanan->biaya_pemasangan ?? 0);

        // Diskon di database merupakan persentase
        $diskonPersen = (float) ($pemesanan->diskon ?? 0);

        $subtotal = $hargaGigi + $biayaPemasangan;

        // Gunakan harga_pasien bersih tersimpan; jika null, hitung dengan pembulatan identik PemesananWebController
        $totalHarga = $pemesanan->harga_pasien !== null
            ? (float) $pemesanan->harga_pasien
            : max(0, round($subtotal - ($subtotal * ($diskonPersen / 100))));

        $nominalDiskon = max(0, $subtotal - $totalHarga);

        return [
            'harga_gigi'       => $hargaGigi,
            'biaya_pemasangan' => $biayaPemasangan,
            'diskon_persen'    => $diskonPersen,
            'nominal_diskon'   => $nominalDiskon,
            'total_harga'      => $totalHarga,
        ];
    }

    // =====================================================
    // RINCIAN JENIS GIGI
    // =====================================================

    private function formatRincianGigi($items): string
    {
        if ($items->isEmpty()) {
            return '-';
        }

        return $items
            ->groupBy(function ($item) {
                return $item->jenisGigi?->nama_jenis
                    ?? 'Jenis tidak diketahui';
            })
            ->map(function ($kelompok, $namaJenis) {
                $jumlah = $kelompok->count();

                $subtotal = $kelompok->sum(function ($item) {
                    return (float) $item->harga_jual_pasien;
                });

                return $namaJenis
                    . ': ' . $jumlah . ' gigi'
                    . ' (Rp ' . number_format($subtotal, 0, ',', '.') . ')';
            })
            ->values()
            ->implode("\n");
    }

    // =====================================================
    // MAPPING DATA EXCEL
    // =====================================================

    public function map($pemesanan): array
    {
        $this->nomor++;

        $pesananLab = $pemesanan->pesananLab;

        $keuangan = $this->hitungKeuangan($pemesanan);

        $biayaLab = (float) ($pesananLab?->biaya_lab ?? 0);

        $statusPembayaran = match ($pemesanan->status_bayar_pasien) {
            'sudah_lunas' => 'Sudah Lunas',
            'belum_lunas' => 'Belum Lunas',
            default => '-',
        };

        $statusPemesanan = match ($pemesanan->status_booking) {
            'proses_lab'  => 'Proses Lab',
            'siap_pasang' => 'Tiba di Klinik',
            'selesai'     => 'Selesai',
            'pending'     => 'Pending',
            default       => '-',
        };

        return [
            $this->nomor,
            $pemesanan->no_pemesanan ?? '-',

            $this->formatTanggal($pemesanan->created_at),

            $pemesanan->pemeriksaan?->pasien?->nama
                ?? 'Pasien Terhapus',

            $this->formatRincianGigi($pemesanan->items),

            $this->formatTanggal($pesananLab?->tanggal_dikirim),
            $this->formatTanggal($pesananLab?->estimasi_selesai),
            $this->formatTanggal($pesananLab?->tanggal_tiba),

            $pesananLab?->lab?->nama_lab ?? '-',

            $keuangan['harga_gigi'],
            $keuangan['biaya_pemasangan'],

            // DISKON DITAMPILKAN DALAM PERSEN
            $keuangan['diskon_persen'],

            $keuangan['total_harga'],

            $biayaLab,

            $statusPembayaran,

            $this->formatTanggal($pemesanan->tanggal_pelunasan),

            $statusPemesanan,
        ];
    }

    // =====================================================
    // DESAIN EXCEL
    // =====================================================

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {

                $sheet = $event->sheet->getDelegate();

                $data = $this->collection();

                $headerRow = 9;
                $dataStartRow = 10;

                $lastDataRow = $dataStartRow + $data->count() - 1;

                $totalRow = $data->count() > 0
                    ? $lastDataRow + 2
                    : $dataStartRow + 1;

                // WARNA
                $blueDark  = '174A7E';
                $blue      = '1769AA';
                $blueLight = 'EAF4FC';
                $blueSoft  = 'F5F9FD';
                $border    = 'C7D6E5';
                $white     = 'FFFFFF';
                $text      = '263F55';

                $sheet->getDefaultRowDimension()->setRowHeight(21);

                $sheet->getStyle("A1:Q{$totalRow}")
                    ->getFont()
                    ->setName('Calibri')
                    ->setSize(10);

                // =================================================
                // KOP KLINIK
                // =================================================

                $sheet->mergeCells('A1:B3');
                $sheet->mergeCells('C1:Q1');
                $sheet->mergeCells('C2:Q2');
                $sheet->mergeCells('C3:Q3');
                $sheet->mergeCells('A4:Q4');

                $sheet->setCellValue('C1', 'KLINIK GIGI WINARDI');

                $sheet->setCellValue(
                    'C2',
                    'Alamat: Jl. KH Hasyim Asyari No. 88, Pancoran Kulon, Rogojampi, Banyuwangi, Jawa Timur 68462'
                );

                $sheet->setCellValue('C3', 'Telepon: 082131797341');

                // LOGO
                $lokasiLogo = [
                    public_path('images/logo-winardi.png'),
                    public_path('logo-winardi.png'),
                ];

                foreach ($lokasiLogo as $pathLogo) {
                    if (file_exists($pathLogo)) {
                        $drawing = new Drawing();
                        $drawing->setName('Logo Klinik');
                        $drawing->setDescription('Logo Klinik Gigi Winardi');
                        $drawing->setPath($pathLogo);
                        $drawing->setCoordinates('A1');
                        $drawing->setHeight(75);
                        $drawing->setOffsetX(20);
                        $drawing->setOffsetY(3);
                        $drawing->setWorksheet($sheet);
                        break;
                    }
                }

                $sheet->getStyle('A1:B3')->applyFromArray([
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                $sheet->getStyle('C1:Q1')->applyFromArray([
                    'font' => [
                        'bold'  => true,
                        'size'  => 19,
                        'color' => ['rgb' => $blueDark],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                $sheet->getStyle('C2:Q3')->applyFromArray([
                    'font' => [
                        'size'  => 10,
                        'color' => ['rgb' => $text],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_LEFT,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                        'wrapText'   => true,
                    ],
                ]);

                $sheet->getRowDimension(1)->setRowHeight(32);
                $sheet->getRowDimension(2)->setRowHeight(23);
                $sheet->getRowDimension(3)->setRowHeight(23);
                $sheet->getRowDimension(4)->setRowHeight(12);

                $sheet->getStyle('A4:Q4')->applyFromArray([
                    'borders' => [
                        'bottom' => [
                            'borderStyle' => Border::BORDER_MEDIUM,
                            'color' => ['rgb' => $blueDark],
                        ],
                    ],
                ]);

                // =================================================
                // JUDUL LAPORAN
                // =================================================

                $judul = match ($this->status) {
                    'proses_lab'  => 'LAPORAN PEMESANAN GIGI PALSU - PROSES LAB',
                    'siap_pasang' => 'LAPORAN PEMESANAN GIGI PALSU - TIBA DI KLINIK',
                    'selesai'     => 'LAPORAN PEMESANAN GIGI PALSU - SELESAI',
                    default       => 'LAPORAN PEMESANAN GIGI PALSU KLINIK GIGI WINARDI',
                };

                $sheet->mergeCells('A5:Q5');
                $sheet->setCellValue('A5', $judul);

                $sheet->getStyle('A5:Q5')->applyFromArray([
                    'font' => [
                        'bold'  => true,
                        'size'  => 15,
                        'color' => ['rgb' => $blueDark],
                    ],
                    'alignment' => [
                        'horizontal' => Alignment::HORIZONTAL_CENTER,
                        'vertical'   => Alignment::VERTICAL_CENTER,
                    ],
                ]);

                $sheet->getRowDimension(5)->setRowHeight(34);
                $sheet->getRowDimension(6)->setRowHeight(10);

                // =================================================
                // INFORMASI LAPORAN
                // =================================================

                $periodeDari = $this->dari
                    ? date('d/m/Y', strtotime($this->dari))
                    : 'Semua tanggal';

                $periodeSampai = $this->sampai
                    ? date('d/m/Y', strtotime($this->sampai))
                    : 'Semua tanggal';

                $statusText = match ($this->status) {
                    'proses_lab'  => 'Proses Lab',
                    'siap_pasang' => 'Tiba di Klinik',
                    'selesai'     => 'Selesai',
                    default       => 'Semua Status',
                };

                $sheet->setCellValue('A7', 'Jenis Laporan');
                $sheet->setCellValue('B7', 'Pemesanan Gigi Palsu');

                $sheet->setCellValue('A8', 'Status');
                $sheet->setCellValue('B8', $statusText);

                $sheet->setCellValue('D7', 'Periode Laporan');
                $sheet->setCellValue('E7', "{$periodeDari} s.d. {$periodeSampai}");

                $sheet->setCellValue('D8', 'Tanggal Cetak');
                $sheet->setCellValue('E8', date('d/m/Y'));

                $sheet->getStyle('A7:E8')->applyFromArray([
                    'font' => [
                        'size'  => 10,
                        'color' => ['rgb' => $text],
                    ],
                    'alignment' => [
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'wrapText' => true,
                    ],
                ]);

                $sheet->getStyle('A7:A8')->getFont()->setBold(true);
                $sheet->getStyle('D7:D8')->getFont()->setBold(true);
                $sheet->getStyle('B7:B8')->getFont()->setBold(true);
                $sheet->getStyle('E7:E8')->getFont()->setBold(true);

                $sheet->getRowDimension(7)->setRowHeight(24);
                $sheet->getRowDimension(8)->setRowHeight(24);

                // =================================================
                // HEADER TABEL
                // =================================================

                $sheet->getStyle("A{$headerRow}:Q{$headerRow}")
                    ->applyFromArray([
                        'font' => [
                            'bold'  => true,
                            'size'  => 9,
                            'color' => ['rgb' => $white],
                        ],
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => $blue],
                        ],
                        'alignment' => [
                            'horizontal' => Alignment::HORIZONTAL_CENTER,
                            'vertical'   => Alignment::VERTICAL_CENTER,
                            'wrapText'   => true,
                        ],
                        'borders' => [
                            'allBorders' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => $blueDark],
                            ],
                        ],
                    ]);

                $sheet->getRowDimension(9)->setRowHeight(42);

                // =================================================
                // DATA TABEL
                // =================================================

                if ($data->count() > 0) {

                    $sheet->getStyle("A{$dataStartRow}:Q{$lastDataRow}")
                        ->applyFromArray([
                            'font' => [
                                'size'  => 9,
                                'color' => ['rgb' => $text],
                            ],
                            'alignment' => [
                                'vertical' => Alignment::VERTICAL_CENTER,
                                'wrapText' => true,
                            ],
                            'borders' => [
                                'allBorders' => [
                                    'borderStyle' => Border::BORDER_THIN,
                                    'color' => ['rgb' => $border],
                                ],
                            ],
                        ]);

                    // WARNA SELANG-SELING
                    for ($row = $dataStartRow; $row <= $lastDataRow; $row++) {

                        if (($row - $dataStartRow) % 2 === 1) {
                            $sheet->getStyle("A{$row}:Q{$row}")
                                ->getFill()
                                ->setFillType(Fill::FILL_SOLID);

                            $sheet->getStyle("A{$row}:Q{$row}")
                                ->getFill()
                                ->getStartColor()
                                ->setRGB($blueSoft);
                        }

                        $sheet->getRowDimension($row)->setRowHeight(-1);
                    }

                    // FORMAT RUPIAH
                    foreach (['J', 'K', 'M', 'N'] as $column) {
                        $sheet->getStyle("{$column}{$dataStartRow}:{$column}{$lastDataRow}")
                            ->getNumberFormat()
                            ->setFormatCode('"Rp" #,##0;-"Rp" #,##0;"Rp" 0');
                    }

                    // FORMAT DISKON PERSEN
                    $sheet->getStyle("L{$dataStartRow}:L{$lastDataRow}")
                        ->getNumberFormat()
                        ->setFormatCode('0.##"%"');

                    // RATA KANAN KOLOM KEUANGAN
                    foreach (['J', 'K', 'L', 'M', 'N'] as $column) {
                        $sheet->getStyle("{$column}{$dataStartRow}:{$column}{$lastDataRow}")
                            ->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_RIGHT);
                    }

                    // KOLOM TENGAH
                    foreach (['A', 'B', 'C', 'F', 'G', 'H', 'O', 'P', 'Q'] as $column) {
                        $sheet->getStyle("{$column}{$dataStartRow}:{$column}{$lastDataRow}")
                            ->getAlignment()
                            ->setHorizontal(Alignment::HORIZONTAL_CENTER);
                    }

                    // RINCIAN GIGI
                    $sheet->getStyle("E{$dataStartRow}:E{$lastDataRow}")
                        ->getAlignment()
                        ->setHorizontal(Alignment::HORIZONTAL_LEFT);
                }

                // =================================================
                // TOTAL KESELURUHAN
                // =================================================

                $totalHargaGigi = $data->sum(function ($item) {
                    return (float) $item->items->sum('harga_jual_pasien');
                });

                $totalPemasangan = $data->sum(function ($item) {
                    return (float) ($item->biaya_pemasangan ?? 0);
                });

                // Total nominal diskon untuk perhitungan harga
                $totalNominalDiskon = $data->sum(function ($item) {
                    $subtotal = (float) $item->items->sum('harga_jual_pasien')
                        + (float) ($item->biaya_pemasangan ?? 0);

                    return round($subtotal * ((float) ($item->diskon ?? 0) / 100));
                });

                $totalHarga = $data->sum(function ($item) {
                    return $this->hitungKeuangan($item)['total_harga'];
                });

                $totalBiayaLab = $data->sum(function ($item) {
                    return (float) ($item->pesananLab?->biaya_lab ?? 0);
                });

                // RATA-RATA PERSENTASE DISKON
                $rataDiskonPersen = $data->count() > 0
                    ? $data->avg(function ($item) {
                        return (float) ($item->diskon ?? 0);
                    })
                    : 0;

                // MERGE LABEL TOTAL
                $sheet->mergeCells("A{$totalRow}:I{$totalRow}");

                // MERGE AREA KOSONG DI KANAN
                $sheet->mergeCells("O{$totalRow}:Q{$totalRow}");

                $sheet->setCellValue("A{$totalRow}", 'TOTAL KESELURUHAN');

                $sheet->setCellValue("J{$totalRow}", $totalHargaGigi);
                $sheet->setCellValue("K{$totalRow}", $totalPemasangan);

                // TOTAL DISKON DITAMPILKAN SEBAGAI RATA-RATA PERSEN
                $sheet->setCellValue("L{$totalRow}", $rataDiskonPersen);

                $sheet->setCellValue("M{$totalRow}", $totalHarga);
                $sheet->setCellValue("N{$totalRow}", $totalBiayaLab);

                // STYLE BARIS TOTAL
                $sheet->getStyle("A{$totalRow}:Q{$totalRow}")
                    ->applyFromArray([
                        'fill' => [
                            'fillType' => Fill::FILL_SOLID,
                            'startColor' => ['rgb' => $blueLight],
                        ],
                        'font' => [
                            'bold'  => true,
                            'size'  => 10,
                            'color' => ['rgb' => $blueDark],
                        ],
                        'alignment' => [
                            'vertical' => Alignment::VERTICAL_CENTER,
                        ],
                        'borders' => [
                            'top' => [
                                'borderStyle' => Border::BORDER_MEDIUM,
                                'color' => ['rgb' => $blueDark],
                            ],
                            'bottom' => [
                                'borderStyle' => Border::BORDER_MEDIUM,
                                'color' => ['rgb' => $blueDark],
                            ],
                            'left' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => $blueDark],
                            ],
                            'right' => [
                                'borderStyle' => Border::BORDER_THIN,
                                'color' => ['rgb' => $blueDark],
                            ],
                        ],
                    ]);

                // LABEL TOTAL
                $sheet->getStyle("A{$totalRow}:I{$totalRow}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_LEFT)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                // FORMAT RUPIAH TOTAL
                foreach (['J', 'K', 'M', 'N'] as $column) {
                    $sheet->getStyle("{$column}{$totalRow}")
                        ->getNumberFormat()
                        ->setFormatCode('"Rp" #,##0;-"Rp" #,##0;"Rp" 0');
                }

                // FORMAT PERSENTASE TOTAL
                $sheet->getStyle("L{$totalRow}")
                    ->getNumberFormat()
                    ->setFormatCode('0.##"%"');

                // ANGKA TOTAL
                $sheet->getStyle("J{$totalRow}:N{$totalRow}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_RIGHT)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                // AREA KOSONG KANAN
                $sheet->getStyle("O{$totalRow}:Q{$totalRow}")
                    ->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                    ->setVertical(Alignment::VERTICAL_CENTER);

                $sheet->getRowDimension($totalRow)->setRowHeight(32);

                // =================================================
                // LEBAR KOLOM
                // =================================================

                $widths = [
                    'A' => 6,
                    'B' => 19,
                    'C' => 14,
                    'D' => 25,
                    'E' => 34,
                    'F' => 19,
                    'G' => 19,
                    'H' => 19,
                    'I' => 22,
                    'J' => 18,
                    'K' => 20,
                    'L' => 15,
                    'M' => 20,
                    'N' => 20,
                    'O' => 19,
                    'P' => 18,
                    'Q' => 19,
                ];

                foreach ($widths as $column => $width) {
                    $sheet->getColumnDimension($column)->setWidth($width);
                }

                // =================================================
                // FREEZE HEADER
                // =================================================

                $sheet->freezePane('A10');

                // =================================================
                // PENGATURAN CETAK
                // =================================================

                $sheet->getPageSetup()
                    ->setOrientation(PageSetup::ORIENTATION_LANDSCAPE)
                    ->setPaperSize(PageSetup::PAPERSIZE_A3)
                    ->setFitToWidth(1)
                    ->setFitToHeight(0);

                $sheet->getPageSetup()->setFitToPage(true);
                $sheet->getPageSetup()->setHorizontalCentered(true);

                $sheet->getPageSetup()->setPrintArea("A1:Q{$totalRow}");

                $sheet->getPageMargins()
                    ->setTop(0.35)
                    ->setRight(0.25)
                    ->setLeft(0.25)
                    ->setBottom(0.35)
                    ->setHeader(0.1)
                    ->setFooter(0.1);

                // HEADER DIULANG SAAT PRINT
                $sheet->getPageSetup()
                    ->setRowsToRepeatAtTopByStartAndEnd(9, 9);

                // FOOTER HALAMAN
                $sheet->getHeaderFooter()
                    ->setOddFooter('&CHalaman &P dari &N');

                $sheet->getProtection()->setSheet(false);
            },
        ];
    }
}