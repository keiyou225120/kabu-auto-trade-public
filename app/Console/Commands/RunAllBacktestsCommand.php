<?php

namespace App\Console\Commands;

use App\Models\BacktestRun;
use App\Models\FetchRun;
use App\Models\SimulationCondition;
use App\Models\StockSet;
use App\Services\Backtest\BacktestCoordinator;
use App\Services\Backtest\BacktestStartException;
use App\Services\Backtest\BacktestTarget;
use App\Support\Format;
use Illuminate\Console\Command;

/**
 * 条件と期間の組み合わせを、1 件ずつ順番にバックテストする。
 * 開始は画面と同じ BacktestCoordinator::start() を使うので、データ欠損のチェックや排他は画面と同じ。
 * キューを使わずこの場で実行するので、ワーカーを起動していなくても動く。
 */
class RunAllBacktestsCommand extends Command
{
    protected $signature = 'backtest:run-all
        {--condition=* : 条件の ID（複数可）。指定すると --prefix より優先する}
        {--prefix=R : 名前がこの文字で始まる条件すべてを対象にする（例 --prefix=S）}
        {--period=* : 期間「開始日:終了日」（例 2025-02-20:2025-11-28、複数可）。省略すると全体・前半・後半の 3 つ}
        {--markets= : 対象の市場コードをカンマ区切りで（例 --markets=0111、--markets=0111,0109）。省略するとプライム・スタンダード・グロース}
        {--set= : 対象の銘柄セットの ID（指定すると --markets より優先する）}
        {--dry-run : 実行せず、実行する組み合わせだけ表示する}';

    protected $description = '条件と期間の組み合わせを順番にバックテストし、結果を一覧表示する';

    /** 既定の期間（トレード相談スレッドで決めた検証期間。2026-10-27） */
    private const DEFAULT_PERIODS = [
        '全体' => ['2025-02-20', '2026-08-04'],
        '前半' => ['2025-02-20', '2025-11-28'],
        '後半' => ['2025-12-01', '2026-08-04'],
    ];

    public function handle(BacktestCoordinator $coordinator): int
    {
        $conditions = $this->conditions();
        $periods = $this->periods();
        $target = $this->target();
        if ($conditions === null || $periods === null || $target === null) {
            return self::FAILURE;
        }
        if ($conditions->isEmpty()) {
            $this->error('対象の条件がありません。--condition=ID で指定するか、名前が「'.$this->option('prefix').'」で始まる条件を登録してください');

            return self::FAILURE;
        }

        $total = $conditions->count() * count($periods);
        $this->info("{$conditions->count()} 条件 × ".count($periods)." 期間 ＝ {$total} 件を順番に実行します（対象：".BacktestTarget::label($target).'）');

        if ($this->option('dry-run')) {
            $this->table(['#', '条件', '期間'], $this->combinations($conditions, $periods)->map(
                fn ($c, $i) => [$i + 1, $c['condition']->name, $c['label']],
            )->all());

            return self::SUCCESS;
        }

        $rows = [];
        foreach ($this->combinations($conditions, $periods) as $i => $c) {
            $prefix = sprintf('[%d/%d] %s／%s', $i + 1, $total, $c['condition']->name, $c['label']);

            // データ取得中・ほかのバックテストが実行中なら、続けても全部断られるので止める
            if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()
                || BacktestRun::whereIn('status', BacktestRun::ACTIVE_STATUSES)->exists()) {
                $this->error("{$prefix}：データ取得中、または実行中のバックテストがあるため、ここで止めます");
                break;
            }

            try {
                $run = $coordinator->start($c['condition'], $c['from'], $c['to'], sync: true, target: $target);
            } catch (BacktestStartException $e) {
                // データ不足などで実行できない組み合わせは飛ばして次へ
                $this->warn("{$prefix}：実行できないため飛ばします（{$e->getMessage()}）");
                $rows[] = [$c['condition']->name, $c['label'], '実行不可', '-', '-', '-', '-'];

                continue;
            }

            if ($run->isCompleted()) {
                $this->line("{$prefix}：完了 ".Format::yen($run->final_cumulative_pnl, true)."（取引 {$run->trade_count} 回）");
            } else {
                $this->warn("{$prefix}：{$run->statusLabel()}".($run->error_message ? "（{$run->error_message}）" : ''));
            }

            $rows[] = [
                $c['condition']->name,
                $c['label'],
                $run->statusLabel(),
                $run->isCompleted() ? Format::yen($run->final_cumulative_pnl, true) : '-',
                $run->isCompleted() ? $run->trade_count : '-',
                $run->isCompleted() ? "{$run->win_count}/{$run->loss_count}" : '-',
                route('backtests.show', $run),
            ];
        }

        $this->newLine();
        $this->table(['条件', '期間', '状態', '累積損益', '取引回数', '勝/負', '結果'], $rows);

        return self::SUCCESS;
    }

    /** 対象（docs/03 §13）。--set があれば銘柄セット、なければ --markets の市場（省略時は 3 市場） */
    private function target(): ?array
    {
        if ($this->option('set') !== null) {
            $set = StockSet::find((int) $this->option('set'));
            if ($set === null) {
                $this->error('銘柄セットが見つかりません：ID '.$this->option('set'));

                return null;
            }

            return BacktestTarget::set($set);
        }

        $markets = $this->option('markets') === null ? SimulationCondition::DEFAULT_MARKETS : array_map('trim', explode(',', (string) $this->option('markets')));
        $unknown = array_diff($markets, array_keys(SimulationCondition::MARKETS));
        if ($markets === [] || $unknown !== []) {
            $this->error('市場コードが正しくありません：'.implode(',', $unknown).'（使えるのは '.implode(',', array_keys(SimulationCondition::MARKETS)).'）');

            return null;
        }

        return BacktestTarget::markets($markets);
    }

    /** @return \Illuminate\Support\Collection<int, SimulationCondition>|null */
    private function conditions()
    {
        $ids = array_map('intval', $this->option('condition'));
        if ($ids === []) {
            return SimulationCondition::where('name', 'like', $this->option('prefix').'%')->orderBy('id')->get();
        }

        $conditions = SimulationCondition::whereIn('id', $ids)->get()->keyBy('id');
        $missing = array_diff($ids, $conditions->keys()->all());
        if ($missing !== []) {
            $this->error('見つからない条件 ID があります：'.implode(', ', $missing));

            return null;
        }

        // 指定した順に並べる
        return collect($ids)->map(fn ($id) => $conditions[$id])->values();
    }

    /** @return array<string, array{0: string, 1: string}>|null 表示名 => [開始日, 終了日] */
    private function periods(): ?array
    {
        $options = $this->option('period');
        if ($options === []) {
            return self::DEFAULT_PERIODS;
        }

        $periods = [];
        foreach ($options as $option) {
            if (! preg_match('/^(\d{4}-\d{2}-\d{2}):(\d{4}-\d{2}-\d{2})$/', $option, $m) || $m[1] >= $m[2]) {
                $this->error("期間の指定が正しくありません：{$option}（例 2025-02-20:2025-11-28、開始日 ＜ 終了日）");

                return null;
            }
            $periods[Format::date($m[1]).'〜'.Format::date($m[2])] = [$m[1], $m[2]];
        }

        return $periods;
    }

    /** 条件ごとに期間を並べた組み合わせ（R1 全体 → R1 前半 → R1 後半 → R2 全体 …） */
    private function combinations($conditions, array $periods)
    {
        return $conditions->flatMap(fn (SimulationCondition $condition) => collect($periods)->map(
            fn ($range, $label) => ['condition' => $condition, 'label' => $label, 'from' => $range[0], 'to' => $range[1]],
        )->values())->values();
    }
}
