<?php

namespace Tests\Support;

use App\Domain\Backtest\PriceSource;

/**
 * テスト用の日足。銘柄ごとに日ごとの値を配列で持つ。
 *   - 終値だけを渡した日は、始値 ＝ 終値 − 0.5 とする（始値・終値の約定を見分けやすくするため）
 *   - [始値, 終値] または [始値, 終値, 高値, 安値, 出来高, 売買代金, 調整前の終値] で渡せる（調整前の終値を省いた日は終値と同じ）
 *   - 高値・安値を省いた日は、始値と終値の高いほう・低いほうにする。出来高を省いた日は null
 */
final class ArrayPriceSource implements PriceSource
{
    /** @var array<string, array<string, array{open: ?string, close: ?string}>> */
    private array $byDate = [];

    /**
     * @param  list<string>  $days
     * @param  array<string, list<int|float|string|array<int, int|float|string|null>|null>>  $series  銘柄コード => 日ごとの値（null はデータなし）
     */
    public function __construct(public readonly array $days, array $series)
    {
        foreach ($series as $code => $values) {
            foreach ($values as $i => $value) {
                if ($value === null) {
                    continue;
                }
                $value = is_array($value) ? $value : [$value - 0.5, $value];
                [$open, $close] = $value;
                $known = array_filter([$open, $close], fn ($v) => $v !== null);
                $high = array_key_exists(2, $value) ? $value[2] : ($known === [] ? null : max($known));
                $low = array_key_exists(3, $value) ? $value[3] : ($known === [] ? null : min($known));
                $volume = $value[4] ?? null;
                $turnover = $value[5] ?? null;
                $raw = array_key_exists(6, $value) ? $value[6] : $close;
                $this->byDate[$days[$i]][(string) $code] = array_map(fn ($v) => $v === null ? null : (string) $v, [
                    'open' => $open, 'high' => $high, 'low' => $low, 'close' => $close, 'volume' => $volume, 'turnover' => $turnover, 'raw_close' => $raw,
                ]);
            }
        }
    }

    public function quotesOn(string $date): array
    {
        return $this->byDate[$date] ?? [];
    }

    /** @return array<string, string> 銘柄コード => 最終データ日 */
    public function lastDataDates(): array
    {
        $last = [];
        foreach ($this->byDate as $date => $quotes) {
            foreach (array_keys($quotes) as $code) {
                $last[$code] = max($last[$code] ?? '', $date);
            }
        }

        return $last;
    }

    public function latestDataDate(): string
    {
        return max(array_keys($this->byDate));
    }
}
