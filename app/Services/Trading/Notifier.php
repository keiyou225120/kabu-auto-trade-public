<?php

namespace App\Services\Trading;

use App\Models\Notification;
use App\Models\Portfolio;

/**
 * お知らせを作る（docs/06 §7）。同じ鍵のお知らせは 1 回だけ（DB の一意制約でも担保する）。
 * 作り物の証券会社を相手にする運用（試運転・確かめ）のお知らせは、題名に「【テスト】」を付ける（2026-11-24）
 */
final class Notifier
{
    public const TEST_MARK = '【テスト】';

    /**
     * もしもの時の決まりのレベル（業務仕様書。2026-11-25 利用者決定）：お知らせの題名の頭に付ける。
     * 1＝調べるだけ（売買は変えない）、2＝見直しの合図（調べて PDCA で検討）、3＝アプリが新規買いを止める
     */
    public static function level(int $n): string
    {
        return "【レベル{$n}】";
    }

    /** @return bool 新しく作ったら true */
    public function notify(string $key, string $kind, string $level, string $title, ?string $body = null, ?Portfolio $portfolio = null, ?string $date = null, bool $test = false): bool
    {
        if ($test || $portfolio?->isTest()) {
            $title = self::TEST_MARK.$title;
        }

        return Notification::insertOrIgnore([
            'dedupe_key' => $key, 'kind' => $kind, 'level' => $level, 'title' => $title, 'body' => $body,
            'portfolio_id' => $portfolio?->id, 'date' => $date, 'created_at' => now(), 'updated_at' => now(),
        ]) > 0;
    }
}
