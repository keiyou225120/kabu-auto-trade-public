<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 結果一覧のお気に入り。お気に入りは並び替えに関係なく上にまとめて表示する
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->boolean('is_favorite')->default(false)->index()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->dropIndex(['is_favorite']);
            $table->dropColumn('is_favorite');
        });
    }
};
