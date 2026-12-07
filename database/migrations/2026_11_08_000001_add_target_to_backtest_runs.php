<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** 市場コード => 表示名（この時点の SimulationCondition::MARKETS と同じ。あとでモデルが変わっても、このマイグレーションの結果は変えない） */
    private const MARKETS = ['0111' => 'プライム', '0112' => 'スタンダード', '0113' => 'グロース', '0109' => 'その他（ETF など）'];

    public function up(): void
    {
        // バックテストの対象（2026-11-08、docs/03 §13）：条件の外で、実行するときに市場か銘柄セットを選ぶ。
        // target は {type: markets, markets: [...]} か {type: set, set_id, set_name, codes: [...]}（セットはあとで消しても分かるよう銘柄コードを写す）。
        // target_label は一覧に出す文字（並べ替え・検索用）
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->json('target')->nullable()->after('condition_snapshot');
            $table->string('target_label')->nullable()->after('target');
        });

        // 今までの結果は、条件の写しにある対象市場で実行していたので、それを対象として埋める
        DB::table('backtest_runs')->orderBy('id')->select(['id', 'condition_snapshot'])->chunkById(500, function ($runs) {
            foreach ($runs as $run) {
                $markets = json_decode($run->condition_snapshot, true)['target_markets'] ?? array_keys(self::MARKETS);
                $markets = array_values(array_intersect(array_keys(self::MARKETS), $markets));
                DB::table('backtest_runs')->where('id', $run->id)->update([
                    'target' => json_encode(['type' => 'markets', 'markets' => $markets]),
                    'target_label' => implode('・', array_map(fn ($m) => self::MARKETS[$m], $markets)),
                ]);
            }
        });
    }

    public function down(): void
    {
        Schema::table('backtest_runs', function (Blueprint $table) {
            $table->dropColumn(['target', 'target_label']);
        });
    }
};
