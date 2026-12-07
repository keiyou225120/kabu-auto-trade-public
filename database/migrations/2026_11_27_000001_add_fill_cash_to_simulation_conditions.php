<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 余ったお金で株数を足す（2026-11-27、第5弾のルール G）。既定は今までの動き（足さない）
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->boolean('fill_cash')->default(false)->after('price_filter');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn('fill_cash');
        });
    }
};
