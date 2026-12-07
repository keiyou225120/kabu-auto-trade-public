<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // V2 フェーズ 3（docs/06 §7）：アプリ内のお知らせ。同じ合図を何度も出さないよう、重複を防ぐ鍵を一意にする
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 20);                       // dd_stop / review / reconcile / fixed / order_error / not_sent / skipped / api_usage
            $table->foreignId('portfolio_id')->nullable()->constrained()->cascadeOnDelete(); // 口座全体のものは空
            $table->string('level', 10);                      // info（知らせ）/ warn（注意）/ danger（重い）
            $table->string('title');
            $table->text('body')->nullable();
            $table->date('date')->nullable();                 // 関係する日（判断の日・取り込みの日など）
            $table->string('dedupe_key', 120)->unique();
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['read_at', 'created_at']);
        });

        // 口座全体の設定（キーと値）。最初は「手で約定した日」（API の利用条件の見張り）だけ
        Schema::create('app_settings', function (Blueprint $table) {
            $table->string('key', 50)->primary();
            $table->text('value')->nullable();
            $table->timestamps();
        });

        // 突き合わせの写しが本番のものか、作り物の証券会社で試したものか（画面には本番のものだけ出す）
        Schema::table('broker_snapshots', function (Blueprint $table) {
            $table->string('scope', 10)->default('live')->after('date');
        });

        // 切り替えの日の印（見直しの合図の区切りに使う）
        Schema::table('portfolio_daily', function (Blueprint $table) {
            $table->boolean('switched')->default(false)->after('rule_name');
        });
    }

    public function down(): void
    {
        Schema::table('portfolio_daily', fn (Blueprint $table) => $table->dropColumn('switched'));
        Schema::table('broker_snapshots', fn (Blueprint $table) => $table->dropColumn('scope'));
        Schema::dropIfExists('app_settings');
        Schema::dropIfExists('notifications');
    }
};
