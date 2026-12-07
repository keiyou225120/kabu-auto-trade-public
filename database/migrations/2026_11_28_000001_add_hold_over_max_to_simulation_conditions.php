<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 持っている株は株価の上限を超えても持ち続ける（2026-11-28、ルール G2）。既定は今までの動き（上限を超えたら並びから外れる）
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->boolean('hold_over_max')->default(false)->after('price_filter');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn('hold_over_max');
        });
    }
};
