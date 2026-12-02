<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pemesanan', 'tanggal_pelunasan')) {
            Schema::table('pemesanan', function (Blueprint $table) {
                $table->date('tanggal_pelunasan')
                    ->nullable()
                    ->after('status_bayar_pasien');
            });
        }
    }

    public function down(): void
    {
        // Tidak menghapus kolom karena mungkin sudah digunakan
    }
};