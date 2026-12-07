<?php

namespace App\Console\Commands;

use App\Domain\Backtest\Num;
use App\Models\BacktestRun;
use App\Models\SimulationCondition;
use App\Services\Backtest\BacktestResultPresenter;
use Database\Seeders\SimulationConditionSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * 名前が接頭辞で始まる条件の結果を、検証の記録表と同じ列の CSV にする（1 行＝1 条件）。
 *
 * - 組み合わせの列（MA_A など）は、条件を作ったシーダーのデータファイル（database/seeders/data/）の columns・params を使う
 * - 結果の値は、結果詳細の画面と同じ計算（BacktestResultPresenter::stats()）を使う
 * - 結果は「その条件・その期間で、最後に完了した実行」。まだ結果がない条件は、結果の列を空欄にする
 * - 期間は複数指定できる。条件ごとに、指定した期間のどれかで最後に完了した実行を使う（前半用・後半用の条件を 1 つの表にするとき）
 */
class ResultsCsvCommand extends Command
{
    protected $signature = 'backtest:results-csv
        {--prefix= : 売買ルール名の接頭辞（例 T1GC）}
        {--period=* : 期間「開始日:終了日」（複数可）。省略すると 2025-02-20:2026-08-04}
        {--output= : 出力先のファイル（省略すると storage/app/results/接頭辞_日時.csv）}';

    protected $description = '接頭辞で始まる条件のバックテスト結果を、記録表と同じ列の CSV にする';

    /** 結果の列（組み合わせの列の後ろ） */
    private const RESULT_COLUMNS = [
        '結果ID', '対象', '累積損益(円)', '使ったお金(円)', '利回り(%)', 'プライム平均との差(%)', '上位5回除外の損益(円)',
        '取引回数', '勝率(%)', '平均利益(円)', '平均損失(円)', '平均勝ち÷平均負け', 'PF', '最大ドローダウン(円)',
        '勝ちの平均保有日数', '負けの平均保有日数', '最大連敗数', '枠がいっぱいで買えなかった件数',
        // 比べる相手（2026-11-11）：対象 × 期間の等金額平均と、開始日の終値が条件の株価の範囲に入る銘柄だけの平均。前の列の並びは変えない
        '対象の平均(%)', '対象の平均との差(%)', '対象の平均・株価範囲(%)', '対象の平均・株価範囲との差(%)',
        // 月あたり（＝ 値 ÷ 営業日数 × 20。2026-11-11）
        '営業日数', '月あたり利回り(%)', '対象の平均との差・月あたり(%)',
    ];

    /** あとで検証担当と利用者が書く列（空欄のまま出す） */
    private const BLANK_COLUMNS = ['台地の判定', '候補', '前半の利回り(%)', '後半の利回り(%)', 'メモ'];

    public function handle(BacktestResultPresenter $presenter): int
    {
        $prefix = (string) $this->option('prefix');
        if ($prefix === '') {
            $this->error('--prefix を指定してください（例 --prefix=T1GC）');

            return self::FAILURE;
        }
        $periods = [];
        foreach ($this->option('period') ?: ['2025-02-20:2026-08-04'] as $option) {
            if (! preg_match('/^(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})$/', $option, $m) || $m[1] >= $m[2]) {
                $this->error("期間の指定が正しくありません：{$option}（例 --period=2025-02-20:2026-08-04、開始日 ＜ 終了日）");

                return self::FAILURE;
            }
            $periods[] = [$m[1], $m[2]];
        }

        $conditions = SimulationCondition::where('name', 'like', $prefix.'%')->orderBy('name')->get();
        if ($conditions->isEmpty()) {
            $this->error("名前が「{$prefix}」で始まる条件がありません");

            return self::FAILURE;
        }

        // 組み合わせの列：同じ接頭辞のデータファイルから、見出しと条件ごとの値を取る
        $pattern = collect(SimulationConditionSeeder::patterns())->firstWhere('prefix', $prefix);
        $paramColumns = $pattern['columns'] ?? [];
        $params = collect($pattern['conditions'] ?? [])->mapWithKeys(fn ($c) => [$c['input']['name'] => $c['params']]);

        $rows = [['No', '条件名', ...$paramColumns, ...self::RESULT_COLUMNS, ...self::BLANK_COLUMNS]];
        $missing = 0;
        foreach ($conditions->values() as $i => $condition) {
            $run = BacktestRun::where('simulation_condition_id', $condition->id)
                ->where(function ($q) use ($periods) {
                    foreach ($periods as [$start, $end]) {
                        $q->orWhere(fn ($p) => $p->where('start_date', $start)->where('end_date', $end));
                    }
                })
                ->where('status', BacktestRun::STATUS_COMPLETED)
                ->orderByDesc('id')->first();
            if ($run === null) {
                $missing++;
            }
            $values = $params[$condition->name] ?? array_fill(0, count($paramColumns), '');
            $rows[] = [
                $i + 1, $condition->name, ...$values,
                ...($run === null ? array_fill(0, count(self::RESULT_COLUMNS), '') : $this->resultValues($run, $presenter->stats($run))),
                ...array_fill(0, count(self::BLANK_COLUMNS), ''),
            ];
        }

        $path = $this->option('output') ?: storage_path('app/results/'.$prefix.'_'.now()->format('Ymd_His').'.csv');
        File::ensureDirectoryExists(dirname($path));
        $handle = fopen($path, 'w');
        fwrite($handle, "\xEF\xBB\xBF"); // Excel で文字化けしないよう BOM を付ける
        foreach ($rows as $row) {
            fputcsv($handle, $row, escape: '');
        }
        fclose($handle);

        $this->info(($rows === [] ? 0 : count($rows) - 1)." 条件を書き出しました：{$path}");
        if ($missing > 0) {
            $this->warn("{$missing} 条件は、この期間の完了した結果がないため、結果の列を空欄にしました");
        }

        return self::SUCCESS;
    }

    /**
     * 結果の列の値（RESULT_COLUMNS の順）。金額は円未満を四捨五入、割合は小数第 2 位。計算できない値は空欄
     *
     * @param  array<string, mixed>  $stats
     * @return list<string|int>
     */
    private function resultValues(BacktestRun $run, array $stats): array
    {
        $yen = fn ($v) => $v === null ? '' : Num::round((string) $v, 0);
        $pct = fn ($v) => $v === null ? '' : Num::round((string) $v, 2);
        $winLoss = $stats['average_win'] !== null && $stats['average_loss'] !== null && bccomp($stats['average_loss'], '0', Num::SCALE) !== 0
            ? Num::round(bcdiv($stats['average_win'], ltrim($stats['average_loss'], '-'), Num::SCALE), 2)
            : '';

        return [
            $run->id,
            (string) $run->target_label, // 市場か銘柄セット（2026-11-08）
            $yen($run->final_cumulative_pnl),
            $yen($stats['capital_used']),
            $pct($stats['return_rate']),
            $pct($stats['excess_rate']),
            $yen($stats['pnl_without_top_wins']),
            $stats['closed_count'],
            $stats['win_rate'] ?? '',
            $yen($stats['average_win']),
            $yen($stats['average_loss']),
            $winLoss,
            $stats['profit_factor'] ?? '',
            // 画面と同じく、下げ幅はマイナスで出す
            bccomp($stats['max_drawdown']['amount'], '0', Num::SCALE) > 0 ? '-'.$yen($stats['max_drawdown']['amount']) : '0',
            $stats['average_holding_days_win'] ?? '',
            $stats['average_holding_days_loss'] ?? '',
            $stats['max_losing_streak'],
            $stats['missed_buy_count'] ?? '',
            $pct($stats['target_rate']),
            $pct($stats['target_excess']),
            $pct($stats['target_band_rate']),
            $pct($stats['target_band_excess']),
            $stats['business_days'],
            $pct($stats['monthly_return']),
            $pct($stats['monthly_target_excess']),
        ];
    }
}
