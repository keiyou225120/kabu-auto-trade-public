<?php

namespace App\Services\Trading;

use App\Models\FetchDate;
use App\Services\JQuants\Exceptions\FetchCancelledException;
use App\Services\JQuants\JQuantsClientInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * 次の営業日（docs/06 §9）。判断の日が「月末だけ・週末だけ」のとき、今日がその月・週の最後の営業日かを決めるのに使う。
 * 過去の日は日足のある日、今日より先は取引カレンダー（market_calendar。データ取得の準備で先 2 週間分を取り込む）で決める
 */
final class TradingCalendar
{
    /** 先の何日分を取り込むか */
    public const AHEAD_DAYS = 14;

    /** 取引カレンダーの先の日を取り込む（データ取得の準備で呼ぶ。失敗しても取得は止めない） */
    public static function syncAhead(JQuantsClientInterface $client, ?CarbonImmutable $today = null): void
    {
        $today ??= CarbonImmutable::today('Asia/Tokyo');
        try {
            $now = now();
            $rows = [];
            foreach ($client->tradingCalendar($today->toDateString(), $today->addDays(self::AHEAD_DAYS)->toDateString()) as $date => $isBusinessDay) {
                $rows[] = ['date' => $date, 'is_business_day' => $isBusinessDay, 'created_at' => $now, 'updated_at' => $now];
            }
            DB::table('market_calendar')->upsert($rows, ['date'], ['is_business_day', 'updated_at']);
        } catch (FetchCancelledException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('取引カレンダー（先の日）の取り込みに失敗しました', ['exception' => $e]);
        }
    }

    /**
     * $date の次の営業日。日足があればそれ、なければ取引カレンダー、どちらもなければ平日（休場日を除く）で見当を付ける
     */
    public static function nextBusinessDay(string $date): string
    {
        $next = DB::table('daily_quotes')->where('date', '>', $date)->min('date');
        if ($next !== null) {
            return (string) $next;
        }
        $next = DB::table('market_calendar')->where('date', '>', $date)->where('is_business_day', true)->min('date');
        if ($next !== null) {
            return (string) $next;
        }
        $known = DB::table('market_calendar')->where('date', '>', $date)->pluck('date')->all();
        Log::warning('次の営業日が取引カレンダーにないので、平日で見当を付けます', ['date' => $date, 'known' => count($known)]);
        $holidays = FetchDate::where('status', FetchDate::STATUS_HOLIDAY)->where('date', '>', $date)->pluck('date')->flip();
        for ($d = CarbonImmutable::parse($date)->addDay(); ; $d = $d->addDay()) {
            if (! $d->isWeekend() && ! isset($holidays[$d->toDateString()])) {
                return $d->toDateString();
            }
        }
    }
}
