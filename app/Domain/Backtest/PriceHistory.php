<?php

namespace App\Domain\Backtest;


/**
 * 1 銘柄の終値の履歴と、MA を計算するための移動合計（docs/03 §7）。
 *
 * MA(N) はその銘柄の直近 N 本の終値（データがある日）の単純平均。
 * 日ごとに終値を 1 つ追加し、各期間の合計を「入ってきた値を足し、抜けた値を引く」で更新するので、
 * 1 日あたりの計算量は MA の本数分だけで済む（毎回 N 個を足し直さない）。
 */
final class PriceHistory
{
    /** @var list<string> 直近の終値（古い順）。最大 maxPeriod + 1 本 */
    private array $closes = [];

    /** @var array<int, string> 期間 => 直近 N 本の合計 */
    private array $sums = [];

    /** @var list<bool|null> 抜け条件ごとの、前日に X ＞ Y だったか（計算できなければ null） */
    private array $wasAbove = [];

    /** @var list<int|null> 抜け条件ごとの、抜けた日から数えて何日目か（抜けた日＝1）。抜けた状態でなければ null */
    private array $crossAges = [];

    /** @var list<array{0: int, 1: string}> 高値更新：直近 N 本の終値のうち「最高値の候補」だけを [通し番号, 終値] で並べたもの（先頭が最高値） */
    private array $highs = [];

    /** 積んだ終値の本数（通し番号） */
    private int $pushed = 0;

    /** 高値更新：前日に更新していたか（前の N 本がそろっていなければ null） */
    private ?bool $wasBreakout = null;

    /** 高値更新：初めて更新した日から数えて何日目か（その日＝1）。まだ初めての更新を見ていなければ null */
    private ?int $breakoutAge = null;

    /** @var list<string|null> 直近の出来高（古い順）。最大 M + 1 本 */
    private array $volumes = [];

    /** @var list<string> 値動き・前日比：直近の前日比（%、古い順）。最大 changeWindow 本 */
    private array $changes = [];

    /** 当日の売買代金（分割の調整をしない値）。なければ null */
    private ?string $turnover = null;

    /** @var array<int, float> 市場の営業日の番号 => 終値（調整後）。「○営業日前」を市場全体の営業日で数える値に使う（2026-11-19） */
    private array $dayCloses = [];

    /** @var array<int, float> 市場の営業日の番号 => 売買代金 */
    private array $dayTurnovers = [];

    /** いちばん新しく積んだ日の番号 */
    private ?int $lastDay = null;

    /**
     * @param  list<int>  $periods
     * @param  list<array{x: int|string, y: int|string, days: int}>  $crosses  「X が Y を上に抜けてから○日以内」（docs/02 §3.2.1）
     * @param  int|null  $breakoutPeriod  「高値を初めて更新してから○日以内」の期間 N（使わなければ null。docs/02 §3.2.2）
     * @param  int|null  $volumePeriod  出来高倍率の期間 M（使わなければ null。docs/02 §3.2.3）
     * @param  int  $changeWindow  直近何日分の前日比を持つか（値動きの大きさ・前日比で使う最大の日数。使わなければ 0。docs/02 §3.2.4・§3.4）
     */
    public function __construct(
        private readonly array $periods,
        private readonly array $crosses = [],
        private readonly ?int $breakoutPeriod = null,
        private readonly ?int $volumePeriod = null,
        private readonly int $changeWindow = 0,
        private readonly int $dayWindow = 0,
    ) {
    }

    /**
     * @param  int|null  $day  市場の営業日の番号（バックテストの期間の最初の日を 0 とする通し番号）。$dayWindow が 0 なら使わない
     */
    public function push(string $close, ?string $volume = null, ?string $turnover = null, ?int $day = null): void
    {
        $this->turnover = $turnover;
        if ($this->dayWindow > 0 && $day !== null) {
            $this->dayCloses[$day] = (float) $close;
            if ($turnover !== null) {
                $this->dayTurnovers[$day] = (float) $turnover;
            }
            $this->lastDay = $day;
            // 窓より古い日は捨てる（連想配列は古い順に並んでいる）
            foreach ($this->dayCloses as $d => $_) {
                if ($d > $day - $this->dayWindow) {
                    break;
                }
                unset($this->dayCloses[$d], $this->dayTurnovers[$d]);
            }
        }
        if ($this->breakoutPeriod !== null) {
            $this->updateBreakout($close);
        }
        if ($this->volumePeriod !== null) {
            $this->volumes[] = $volume;
            if (count($this->volumes) > $this->volumePeriod + 1) {
                array_shift($this->volumes);
            }
        }

        if ($this->changeWindow > 0 && $this->closes !== []) {
            // 前日比（%）＝ (当日の終値 − 前日の終値) ÷ 前日の終値 × 100。前日の終値が 0 なら計算しない
            $previous = end($this->closes);
            if (bccomp($previous, '0', Num::SCALE) !== 0) {
                $this->changes[] = bcdiv(bcmul(bcsub($close, $previous, Num::SCALE), '100', Num::SCALE), $previous, Num::SCALE);
                if (count($this->changes) > $this->changeWindow) {
                    array_shift($this->changes);
                }
            } else {
                $this->changes = []; // 計算できない日をまたいだら数え直す
            }
        }

        $this->closes[] = $close;
        $count = count($this->closes);

        foreach ($this->periods as $n) {
            if (isset($this->sums[$n])) {
                // 窓から抜ける値（N 本前）を引き、新しい値を足す
                $this->sums[$n] = bcadd(bcsub($this->sums[$n], $this->closes[$count - 1 - $n], Num::SCALE), $close, Num::SCALE);
            } elseif ($count >= $n) {
                // 初めて N 本そろった日だけ、まとめて足す
                $sum = '0';
                for ($i = $count - $n; $i < $count; $i++) {
                    $sum = bcadd($sum, $this->closes[$i], Num::SCALE);
                }
                $this->sums[$n] = $sum;
            }
        }

        // 前日の MA を出すために N + 1 本あれば足りる（MA を使わない条件では前日の 1 本だけ持つ）
        if ($count > max([1, ...$this->periods]) + 1) {
            array_shift($this->closes);
        }

        $this->updateCrosses();
    }

    /**
     * 抜け条件ごとに、抜けてから何日目かを 1 日分進める。
     * 毎日 1 回だけ「今日 X ＞ Y か」を調べて前日と比べるので、過去の MA を計算し直さなくてよい
     */
    private function updateCrosses(): void
    {
        foreach ($this->crosses as $i => $cross) {
            $x = $this->value($cross['x']);
            $y = $this->value($cross['y']);
            $above = ($x === null || $y === null) ? null : Num::compare($x, $y) > 0;
            $wasAbove = $this->wasAbove[$i] ?? null;

            $this->crossAges[$i] = match (true) {
                // 抜けた日：前日は X ≦ Y、今日は X ＞ Y（前日の値が計算できない日は抜けた日に数えない）
                $above === true && $wasAbove === false => 1,
                // 抜けた後も X ＞ Y のまま：日数を 1 つ進める
                $above === true && ($this->crossAges[$i] ?? null) !== null => $this->crossAges[$i] + 1,
                // X ≦ Y に戻った、計算できない、または抜けた日を見ていない
                default => null,
            };
            $this->wasAbove[$i] = $above;
        }
    }

    /**
     * 高値更新を 1 日分進める。今日の終値を積む前に、「その前の N 本の最高値」と比べる。
     * 最高値は「後から来た、より高い終値があれば、それより前の終値はもう最高値にならない」ことを使い、
     * 候補だけを残した列で持つ（毎日 N 本を見直さなくてよい）
     */
    private function updateBreakout(string $close): void
    {
        $n = $this->breakoutPeriod;
        // 窓（今日より前の N 本）から外れた候補を捨てる
        while ($this->highs !== [] && $this->highs[0][0] < $this->pushed - $n) {
            array_shift($this->highs);
        }

        $breakout = $this->pushed >= $n ? Num::compare($close, $this->highs[0][1]) > 0 : null;
        $this->breakoutAge = match (true) {
            // 初めて更新した日：前日は更新していない（前日の判定ができない日は数えない）
            $breakout === true && $this->wasBreakout === false => 1,
            // それ以外の日は、初めて更新した日からの日数を進める（株価が下がっても外れない）
            $this->breakoutAge !== null => $this->breakoutAge + 1,
            default => null,
        };
        $this->wasBreakout = $breakout;

        // 今日の終値を候補に加える。今日以下の古い候補は、もう最高値にならないので捨てる
        while ($this->highs !== [] && Num::compare(end($this->highs)[1], $close) <= 0) {
            array_pop($this->highs);
        }
        $this->highs[] = [$this->pushed, $close];
        $this->pushed++;
    }

    /** 高値を初めて更新した日から数えて何日目か（その日＝1）。まだ見ていなければ null */
    public function breakoutAge(): ?int
    {
        return $this->breakoutAge;
    }

    /**
     * 値動きの大きさ（%）＝ 直近 N 営業日（判断日を含む）の前日比の標準偏差（標本：N − 1 で割る）。
     * daily_metrics.volatility20・60 と同じ式（docs/03 §14）。N 日分の前日比がそろっていなければ null
     */
    public function volatility(int $n): ?string
    {
        if ($n < 2 || $n > $this->changeWindow || count($this->changes) < $n) {
            return null;
        }

        $values = array_slice($this->changes, -$n);
        $mean = bcdiv(array_reduce($values, fn ($s, $v) => bcadd($s, $v, Num::SCALE), '0'), (string) $n, Num::SCALE);
        $squares = '0';
        foreach ($values as $v) {
            $d = bcsub($v, $mean, Num::SCALE);
            $squares = bcadd($squares, bcmul($d, $d, Num::SCALE), Num::SCALE);
        }

        return bcsqrt(bcdiv($squares, (string) ($n - 1), Num::SCALE), Num::SCALE);
    }

    /**
     * 前日比（%）＝ (当日の終値 − 前日の終値) ÷ 前日の終値 × 100（daily_metrics.change_rate と同じ式）。
     * 前日の終値がない・0 なら null
     */
    public function changeRate(): ?string
    {
        // 前日比は push のたびに 1 つ足し、計算できない日には空にするので、最後の 1 つが当日の分
        return $this->changeWindow > 0 && $this->changes !== [] ? end($this->changes) : null;
    }

    /** 当日の売買代金（daily_quotes.turnover_value）。なければ null */
    public function turnover(): ?string
    {
        return $this->turnover;
    }

    /**
     * 出来高倍率 ＝ 当日の出来高 ÷ その前の M 本の平均出来高。
     * 本数が足りない、出来高がない日がある、平均が 0 のときは計算できないので null
     */
    public function volumeRatio(): ?string
    {
        $m = $this->volumePeriod;
        if ($m === null || count($this->volumes) < $m + 1 || in_array(null, $this->volumes, true)) {
            return null;
        }

        $today = end($this->volumes);
        $sum = array_reduce(array_slice($this->volumes, 0, $m), fn ($s, $v) => bcadd($s, $v, Num::SCALE), '0');
        if (bccomp($sum, '0', Num::SCALE) <= 0) {
            return null;
        }

        // 平均 ＝ 合計 ÷ M なので、倍率 ＝ 当日 × M ÷ 合計
        return bcdiv(bcmul($today, (string) $m, Num::SCALE), $sum, Num::SCALE);
    }

    /** 当日の株価（調整後終値）。まだ 1 本もなければ null */
    public function close(): ?string
    {
        return $this->closes === [] ? null : $this->closes[count($this->closes) - 1];
    }

    /** 株価（'price'）または MA(N)（期間の数字）の当日の値 */
    public function value(int|string $line): ?string
    {
        return $line === BacktestCondition::PRICE ? $this->close() : $this->ma((int) $line);
    }

    /**
     * 抜け条件（コンストラクタに渡した順の番号）について、抜けた日から数えて何日目か（抜けた日＝1）。
     * 抜けた後ずっと X ＞ Y が続いていなければ null
     */
    public function crossAge(int $index): ?int
    {
        return $this->crossAges[$index] ?? null;
    }

    /** 当日の MA(N)。N 本そろっていなければ null */
    public function ma(int $n): ?string
    {
        return isset($this->sums[$n]) ? bcdiv($this->sums[$n], (string) $n, Num::SCALE) : null;
    }

    /**
     * MA(N) の上昇率（%）＝ (当日の MA − 前日の MA) ÷ 前日の MA × 100（docs/02 §1）。
     * 前日の MA を出すには N + 1 本必要。足りなければ null
     */
    public function rate(int $n): ?string
    {
        $count = count($this->closes);
        if (! isset($this->sums[$n]) || $count < $n + 1) {
            return null;
        }

        $latest = $this->closes[$count - 1];
        $dropped = $this->closes[$count - 1 - $n];
        $previousSum = bcadd(bcsub($this->sums[$n], $latest, Num::SCALE), $dropped, Num::SCALE);
        if (bccomp($previousSum, '0', Num::SCALE) === 0) {
            return null;
        }

        // 期間 N は分子・分母で打ち消し合うので、合計どうしで計算できる
        return bcdiv(bcmul(bcsub($this->sums[$n], $previousSum, Num::SCALE), '100', Num::SCALE), $previousSum, Num::SCALE);
    }

    /**
     * 市場の営業日で数えた値（2026-11-19、第4弾）。$day はその日の番号。その日・その数え方の日に値がなければ null。
     * 小数（float）で計算する（DB 集計のスクリプトと同じ。並べる・下位を数えるためだけに使う）
     */
    private function closeOn(int $day): ?float
    {
        return $this->dayCloses[$day] ?? null;
    }

    /** 52 週高値への近さ：当日の終値 ÷ 直近 252 営業日（当日を含む）の終値の最高値 − 1。252 日のうち 240 日以上値が要る */
    public function high52(int $day): ?float
    {
        $close = $this->closeOn($day);
        if ($close === null || $day < 251) {
            return null;
        }
        $values = [];
        foreach ($this->dayCloses as $d => $c) {
            if ($d > $day - 252 && $d <= $day) {
                $values[] = $c;
            }
        }

        return count($values) >= 240 && max($values) > 0 ? $close / max($values) - 1 : null;
    }

    /** 12-1 モメンタム：21 営業日前の終値 ÷ 252 営業日前の終値 − 1 */
    public function momentum12_1(int $day): ?float
    {
        return $this->ret($day - 252, $day - 21);
    }

    /** 1 か月の上がり方：当日の終値 ÷ 21 営業日前の終値 − 1 */
    public function return1m(int $day): ?float
    {
        return $this->ret($day - 21, $day);
    }

    /**
     * 値動きの大きさ 60 日（外す物差し。2026-11-27、第5弾のルール G）：直近 60 営業日（当日を含む）の日々の騰落率
     * （終値 ÷ 前の営業日の終値 − 1。前の営業日か当日に値がなければ数えない）の標準偏差（データの数で割る）。45 個以上要る。
     * 検証用スクリプト（statistics.pstdev）と同じ答えになるよう、和は誤差の出ない足し算で出す
     */
    public function volatility60(int $day): ?float
    {
        $changes = [];
        for ($d = max(1, $day - 59); $d <= $day; $d++) {
            $today = $this->closeOn($d);
            $previous = $this->closeOn($d - 1);
            if ($today !== null && $previous !== null && $previous != 0.0) {
                $changes[] = $today / $previous - 1;
            }
        }
        $n = count($changes);
        if ($n < 45) {
            return null;
        }
        $mean = Stats::fsum($changes) / $n;

        return sqrt(Stats::fsum(array_map(fn ($x) => ($x - $mean) ** 2, $changes)) / $n);
    }

    private function ret(int $from, int $to): ?float
    {
        $a = $from >= 0 ? $this->closeOn($from) : null;
        $b = $this->closeOn($to);

        return $a === null || $b === null || $a <= 0 ? null : $b / $a - 1;
    }

    /** 売買代金の直近 N 営業日（当日を含む）の平均。値がある日だけで平均し、$min 日に満たなければ null */
    public function turnoverAverage(int $day, int $n, int $min): ?float
    {
        $values = [];
        foreach ($this->dayTurnovers as $d => $v) {
            if ($d > $day - $n && $d <= $day) {
                $values[] = $v;
            }
        }

        // 和は Python の statistics.fmean と同じ（fsum）にして、DB 集計のスクリプトと同じ値にする
        return count($values) >= $min ? Stats::fsum($values) / count($values) : null;
    }
}
