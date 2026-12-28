<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mastergaji', function (Blueprint $table) {
            $table->decimal('pek_tambahan', 18, 2)->default(0);
            $table->decimal('zakat', 18, 2)->default(0);
            $table->string('nomor_spk', 100)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('mastergaji', function (Blueprint $table) {
            $table->dropColumn(['pek_tambahan', 'zakat', 'nomor_spk']);
        });
    }
};
