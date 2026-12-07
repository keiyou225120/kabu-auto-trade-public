<?php

namespace App\Services\Trading;

use App\Domain\Trading\MarketSignals;
use App\Models\Notification;
use App\Services\MarketData\ReferenceDataImporter;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * 相場の合図のお知らせ（docs/06 §9、もしもの時の決まり）。夕方の処理の最後に 1 日 1 回。相場全体のお知らせで、売買は変えない
 * - レベル 1：TOPIX の前日比が −3% 以下の日（注意）
 * - レベル 2（見直しの合図）：直近 40 営業日のうち 30 日以上、TOPIX の終値が 200 日線より下。線を越えた最初の日だけ（注意）
 * レベル 3（最大 DD −25% で新規買いを止める）は運用ごとに PortfolioWatch が出す
 */
final class MarketAlert
{
    public function __construct(private readonly Notifier $notifier = new Notifier) {}

    public function afterEvening(string $date): void
    {
        try {
            $this->check($date);
        } catch (Throwable $e) {
            Log::error('相場の合図の判定に失敗しました', ['date' => $date, 'exception' => $e]);
        }
    }

    public function check(string $date): void
    {
        // その日の TOPIX がまだ入っていなければ、1 回だけ取りに行く（データ取得の準備のときに、まだ公開されていなかった場合）
        // （TOPIX をまだ一度も取り込んでいないときは取りに行かない）
        if (DB::table('topix_daily')->exists() && ! DB::table('topix_daily')->where('date', $date)->exists()) {
            app(ReferenceDataImporter::class)->importTopix(CarbonImmutable::parse($date));
        }
        $series = DB::table('topix_daily')->where('date', '<=', $date)->whereNotNull('close')->orderBy('date')->pluck('close', 'date')->map(fn ($v) => (float) $v)->all();
        if (! isset($series[$date])) {
            return;
        }
        $closes = array_values($series);
        $i = count($closes) - 1;

        $change = MarketSignals::change($closes[$i - 1] ?? null, $closes[$i]);
        if (MarketSignals::isDrop($change)) {
            $this->notifier->notify("market_drop:{$date}", 'market', Notification::LEVEL_WARN,
                Notifier::level(1).sprintf('TOPIX が前日比 %.2f%%（%s）', $change, str_replace('-', '/', substr($date, 5))),
                '売買は変えません。何が起きたかを調べてください（もしもの時の決まり：レベル 1）。線は前日比 '.MarketSignals::DROP_PCT.'% 以下です。', null, $date);
        }

        $today = MarketSignals::daysBelow($closes);
        $yesterday = MarketSignals::daysBelow(array_slice($closes, 0, -1));
        if (MarketSignals::crossedLevel2($today, $yesterday)) {
            $this->notifier->notify("market_below_ma:{$date}", 'review', Notification::LEVEL_WARN,
                Notifier::level(2).'見直しの合図：TOPIX が直近 '.MarketSignals::WINDOW_DAYS." 営業日のうち {$today} 日、200 日線より下",
                '売買は変えません。調べて、売買ルールを見直すかを PDCA で検討してください（もしもの時の決まり：レベル 2）。'
                .'線は直近 '.MarketSignals::WINDOW_DAYS.' 営業日のうち '.MarketSignals::BELOW_DAYS.' 日以上です。いったん下回ってから、また越えたら、もう一度出します。', null, $date);
        }
    }
}
