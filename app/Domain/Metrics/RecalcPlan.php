<?php

namespace App\Domain\Metrics;

/**
 * 事前計算を「必要な行だけ」計算し直すときの、銘柄ごとの「計算し直す日」（docs/03 §14、2026-11-18）。
 * 前回の事前計算のあとに日足が入った・直された銘柄だけを対象に、次のいちばん古い日を返す
 * - 日足が入った・直された日（株式分割で過去の調整後の株価が直されたときは、その銘柄の最初の日）
 * - 結果の列がまだ決まっていない行（空・トレーリングで未決済）の日。古い日が決まっていなければ、新しい日も決まっていないので、いちばん古い行を見れば足りる
 * 新しい日足が入らなかった銘柄（上場廃止など）は、結果が埋まることはないので対象にしない
 */
final class RecalcPlan
{
    /**
     * @param  array<string, string>  $changed  銘柄コード => 日足が入った・直されたいちばん古い日
     * @param  array<string, string>  $unfinished  銘柄コード => 結果の列が決まっていないいちばん古い日
     * @return array<string, string> 銘柄コード => 計算し直す日
     */
    public static function from(array $changed, array $unfinished): array
    {
        $plan = [];
        foreach ($changed as $code => $date) {
            $plan[$code] = isset($unfinished[$code]) ? min($date, $unfinished[$code]) : $date;
        }
        ksort($plan);

        return $plan;
    }
}
