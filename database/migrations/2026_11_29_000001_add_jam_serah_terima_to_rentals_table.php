<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->string('jam_ambil', 5)->nullable()->after('tanggal_selesai');
            $table->string('jam_kembali', 5)->nullable()->after('jam_ambil');
        });
    }

    public function down(): void
    {
        Schema::table('rentals', function (Blueprint $table) {
            $table->dropColumn(['jam_ambil', 'jam_kembali']);
        });
    }
};
