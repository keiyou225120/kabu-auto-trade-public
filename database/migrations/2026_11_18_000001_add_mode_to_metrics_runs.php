<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 事前計算の作り方：full（すべて作り直す）/ changed（必要な行だけ計算し直す。2026-11-18）
        Schema::table('metrics_runs', function (Blueprint $table) {
            $table->string('mode', 10)->default('full')->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('metrics_runs', fn (Blueprint $table) => $table->dropColumn('mode'));
    }
};
