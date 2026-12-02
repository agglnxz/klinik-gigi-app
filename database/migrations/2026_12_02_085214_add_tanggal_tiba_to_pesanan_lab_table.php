<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('pesanan_lab', 'tanggal_tiba')) {
            Schema::table('pesanan_lab', function (Blueprint $table) {
                $table->date('tanggal_tiba')
                    ->nullable()
                    ->after('estimasi_selesai');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('pesanan_lab', 'tanggal_tiba')) {
            Schema::table('pesanan_lab', function (Blueprint $table) {
                $table->dropColumn('tanggal_tiba');
            });
        }
    }
};