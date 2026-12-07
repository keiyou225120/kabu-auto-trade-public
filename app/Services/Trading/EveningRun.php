<?php

namespace App\Services\Trading;

use App\Models\DailyRun;
use App\Models\FetchDate;
use App\Models\FetchRun;
use App\Models\MetricsRun;
use App\Models\Notification;
use App\Models\Portfolio;
use App\Services\Broker\Brokers;
use App\Services\Broker\FakeBrokerClient;
use App\Services\MarketData\FetchCoordinator;
use App\Services\MarketData\FetchStartException;
use App\Services\MarketData\MetricsCoordinator;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 夕方の流れ（docs/06 §8・§9）：① 日足の取得 → ② 事前計算 → ③ 運用ごとの判定 → ④ ログイン中なら送信。
 * スケジューラから 5 分ごとに呼ばれ、呼ばれるたびに「今どの段か」を daily_runs で見て、次の段を始めるか、終わるのを待つ。
 * 取得・事前計算は今と同じキューのジョブで動かす（画面から動かしたときと同じ二重起動の防ぎが効く）。
 * ルール生成の段は 2026-11-24 に外した（売買ルールで運用するため。git のタグ rule-generation-last）。
 * その日の日足が届かないまま終わりの時刻を過ぎたら、その日は判定しない（古いデータで注文を出さないため）
 */
final class EveningRun
{
    public const STEP_FETCH = 'fetch';

    public const STEP_METRICS = 'metrics';

    /** 判定と送信の段（ルール生成があったころの段の名前 rules をそのまま使う。途中の記録と食い違わないように） */
    public const STEP_DECIDE = 'rules';

    public const STEP_DONE = 'done';

    public const STEP_LABELS = [self::STEP_FETCH => '日足の取得', self::STEP_METRICS => '事前計算', self::STEP_DECIDE => '判定と送信', self::STEP_DONE => '判定と送信'];

    /** 段の表示名 */
    public static function stepLabel(string $step): string
    {
        return self::STEP_LABELS[$step] ?? '';
    }

    public function __construct(
        private readonly Brokers $brokers,
        private readonly FetchCoordinator $fetch,
        private readonly MetricsCoordinator $metrics,
        private readonly MonthlyReport $monthly,
        private readonly PortfolioWatch $watch = new PortfolioWatch,
    ) {}

    /** 1 段進める。戻り値は画面・コマンドに出す今の様子 */
    public function advance(CarbonInterface $now): string
    {
        $date = $now->toDateString();
        $run = DailyRun::firstOrCreate(['run_date' => $date, 'kind' => DailyRun::KIND_EVENING],
            ['status' => 'running', 'started_at' => $now, 'summary' => ['step' => self::STEP_FETCH]]);
        if ($run->status !== 'running') {
            return "今日の夕方の処理は終わっています（{$run->message}）";
        }
        $summary = $run->summary ?? ['step' => self::STEP_FETCH];
        // 止まったまま「実行中」で残っている取得・事前計算を片付ける（ワーカーが落ちたときなど）。
        // 片付けないと、ほかの処理が「実行中」とみなされて、毎晩はじかれ続ける（2026-11-13〜17 に起きた）
        $this->fetch->recoverStaleRuns();
        $this->metrics->recoverStaleRuns();

        try {
            $message = match ($summary['step']) {
                self::STEP_FETCH => $this->stepFetch($run, $summary, $date, $now),
                self::STEP_METRICS => $this->stepMetrics($run, $summary, $date),
                self::STEP_DECIDE => $this->stepDecide($run, $summary, $date, $now),
                default => '判定は済んでいます',
            };
        } catch (\Throwable $e) {
            Log::error('夕方の処理に失敗しました', ['date' => $date, 'step' => $summary['step'], 'exception' => $e]);

            return $this->fail($run, $date, self::stepLabel($summary['step']).'で失敗しました（詳しくは storage/logs）');
        }

        $run->refresh();
        if ($run->status === 'running' && $now->format('H:i') >= config('trading.evening_end')) {
            return $this->fail($run, $date, config('trading.evening_end').' までに判定できませんでした（'.self::stepLabel($run->summary['step']).'の途中）');
        }

        return $message;
    }

    private function stepFetch(DailyRun $run, array $summary, string $date, CarbonInterface $now): string
    {
        if (FetchDate::where('date', $date)->where('status', FetchDate::STATUS_HOLIDAY)->exists()) {
            $run->forceFill(['status' => 'completed', 'message' => '休みの日なので判定しません', 'finished_at' => $now])->save();

            return '休みの日なので判定しません';
        }
        if (DB::table('daily_quotes')->where('date', $date)->exists()) {
            $this->save($run, ['step' => self::STEP_METRICS] + $summary);

            return '日足が届きました。事前計算を待ちます';
        }
        if (FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
            return '日足を取得しています';
        }
        $last = $summary['fetch_started_at'] ?? null;
        if ($last !== null && $now->diffInMinutes($last, true) < config('trading.fetch_retry_minutes')) {
            return 'その日の日足はまだ配信されていません。'.config('trading.fetch_retry_minutes').' 分ごとに取得し直します';
        }
        try {
            $fetch = $this->fetch->start();
        } catch (FetchStartException $e) {
            return '取得を始められません：'.$e->getMessage();
        }
        $this->save($run, ['fetch_run_id' => $fetch->id, 'fetch_started_at' => $now->toDateTimeString()] + $summary);

        return '日足の取得を始めました';
    }

    private function stepMetrics(DailyRun $run, array $summary, string $date): string
    {
        if (MetricsRun::where('status', MetricsRun::STATUS_RUNNING)->exists() || FetchRun::where('status', FetchRun::STATUS_RUNNING)->exists()) {
            return '事前計算をしています';
        }
        if (DB::table('daily_metrics')->where('date', $date)->exists()) {
            $this->save($run, ['step' => self::STEP_DECIDE] + $summary);

            return '事前計算が終わりました。判定に進みます';
        }
        try {
            $this->metrics->startChanged(); // 取得のあとに自動で始まらなかったとき
        } catch (FetchStartException $e) {
            return '事前計算を始められません：'.$e->getMessage();
        }

        return '事前計算を始めました';
    }

    /**
     * ③ 判定 → ④ 送信。判定の前に、試運転の作り物の証券会社でその日の寄付を再現し、約定の取り込みと突き合わせをする（2026-11-24）
     */
    private function stepDecide(DailyRun $run, array $summary, string $date, CarbonInterface $now): string
    {
        $portfolios = Portfolio::whereIn('kind', Portfolio::SCHEDULED_KINDS)
            ->whereIn('status', [Portfolio::STATUS_ACTIVE, Portfolio::STATUS_STOPPED])->orderBy('id')->get();

        // 試運転：作り物の証券会社で、その日の寄付（昨夜送った注文を今日の始値で約定）→ 取り込み → 突き合わせ
        $trials = $portfolios->where('kind', Portfolio::KIND_TRIAL);
        if ($trials->isNotEmpty()) {
            $fake = $this->brokers->fake(FakeBrokerClient::ACCOUNT_TRIAL);
            $fake->settle($date);
            $importer = new OrderImporter($fake);
            foreach ($trials as $p) {
                $importer->importOrders($p, $date);
            }
            $this->watch->afterReconcile($importer->reconcile($date, [Portfolio::KIND_TRIAL], Portfolio::KIND_TRIAL));
        }

        // ③ 判定 → ④ 送信
        $results = [];
        $conditionDecision = new ConditionDecision;
        foreach ($portfolios as $p) {
            $decision = $conditionDecision->run($p, $date);
            $this->watch->afterConditionDecision($p->refresh(), $date);
            $sent = (new OrderSender($this->brokers->for($p)))->send($p->refresh(), $now);
            $this->watch->afterSend($p->refresh(), $sent);
            $results[$p->id] = ['decision' => $decision, 'sent' => $sent];
        }
        // 月の最後の営業日：月ごとの成績・見直しの合図、判断の日：CSV の書き出し
        $this->monthly->afterEvening($portfolios, $date);
        // 相場の合図のお知らせ（レベル 1：TOPIX の前日比 −3% 以下・レベル 2：直近 40 営業日のうち 30 日以上 200 日線より下。売買は変えない。もしもの時の決まり）
        (new MarketAlert)->afterEvening($date);

        $this->save($run, ['step' => self::STEP_DONE, 'results' => $results] + $summary);
        $run->forceFill(['status' => 'completed', 'message' => count($portfolios).' 本の運用を判定しました', 'finished_at' => $now])->save();

        return count($portfolios).' 本の運用を判定しました';
    }

    private function save(DailyRun $run, array $summary): void
    {
        $run->forceFill(['summary' => $summary])->save();
    }

    private function fail(DailyRun $run, string $date, string $message): string
    {
        $run->forceFill(['status' => 'failed', 'message' => $message, 'finished_at' => now()])->save();
        (new Notifier)->notify("daily_run:evening:{$date}", 'daily_run', Notification::LEVEL_DANGER,
            "夕方の処理が止まりました（{$date}）", $message.'。この日は判定していないので、注文は出ません。', null, $date);

        return $message;
    }
}
