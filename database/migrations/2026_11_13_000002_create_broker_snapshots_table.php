<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 証券会社から取り込んだ持ち株・現金と、帳簿との突き合わせの結果（docs/06 §6）
        Schema::create('broker_snapshots', function (Blueprint $table) {
            $table->id();
            $table->date('date');
            $table->timestamp('taken_at');
            $table->json('positions');                        // 4 桁の銘柄コード => 株数（特定口座の現物）
            $table->decimal('cash', 16, 2)->nullable();       // 現物買付可能額
            $table->json('reconciliation');                   // 突き合わせの結果（合わなかった銘柄と、帳簿に記録した直し）
            $table->boolean('matched');
            $table->timestamps();
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('broker_snapshots');
    }
};
