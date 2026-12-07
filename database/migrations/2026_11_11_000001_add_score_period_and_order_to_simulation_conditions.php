<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 並べ方を広げる（2026-11-11、docs/02 §3.4）。
        // score_period：並べ方が「MA の上昇率（1 本）」なら MA の期間、「値動きの大きさ」なら日数。それ以外は null。
        // score_order：desc（高い順）/ asc（低い順）。今までの条件は高い順なので、既定は desc
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->unsignedSmallInteger('score_period')->nullable()->after('score_source');
            $table->string('score_order', 4)->default('desc')->after('score_period');
        });
    }

    public function down(): void
    {
        Schema::table('simulation_conditions', function (Blueprint $table) {
            $table->dropColumn(['score_period', 'score_order']);
        });
    }
};
