<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dendas', function (Blueprint $table) {
            if (! Schema::hasColumn('dendas', 'metode_pembayaran_id')) {
                $table->foreignId('metode_pembayaran_id')
                    ->nullable()
                    ->constrained('metode_pembayarans')
                    ->nullOnDelete();
            }
        });
    }

    public function down(): void
    {
        Schema::table('dendas', function (Blueprint $table) {
            if (Schema::hasColumn('dendas', 'metode_pembayaran_id')) {
                $table->dropConstrainedForeignId('metode_pembayaran_id');
            }
        });
    }
};
