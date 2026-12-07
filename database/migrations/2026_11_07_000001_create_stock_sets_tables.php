<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 銘柄セット（2026-11-07、docs/01 §10）：バックテストの対象にする銘柄を自由に絞った「銘柄コードの一覧」。株価はコピーしない
        Schema::create('stock_sets', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->text('memo')->nullable();
            $table->string('method');                              // 作り方：manual（手で選んだ）／random（無作為に○件）／mixed（無作為＋手で選んだ）／split（K 組に分けた 1 組）
            $table->unsignedBigInteger('seed')->nullable();        // 無作為に使った乱数の種（同じ種と同じ候補なら同じ結果になる）
            $table->unsignedInteger('random_count')->nullable();   // random・mixed のとき：無作為に選んだ件数
            $table->unsignedInteger('group_no')->nullable();       // split のとき：何組目か
            $table->unsignedInteger('group_count')->nullable();    // split のとき：全部で何組か
            $table->unsignedInteger('stock_count');
            $table->timestamps();
        });

        // セットに入っている銘柄。作った後は変えない（変えるときは複製して別のセットにする）
        Schema::create('stock_set_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_set_id')->constrained()->cascadeOnDelete();
            $table->string('code');
            $table->unique(['stock_set_id', 'code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_set_items');
        Schema::dropIfExists('stock_sets');
    }
};
