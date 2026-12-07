<?php

namespace App\Services\MarketData;

use App\Services\JQuants\Exceptions\FetchCancelledException;
use App\Services\JQuants\JQuantsClientInterface;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * TOPIX の日足と財務情報のサマリーを取り込む（2026-11-20、データをためておくため。まだバックテスト・事前計算には使わない）。
 * 毎晩のデータ取得では増えた分だけ（importRecent）、初回はコマンドで全期間（reference:fetch --full）。
 * 同じ日・同じ開示は一意制約で 1 行のまま（取り直したら値を上書き）。訂正開示は別の開示番号なので別の行で残る
 */
final class ReferenceDataImporter
{
    /** 財務サマリーは最後の開示日の何日前から取り直すか（夜遅くの開示や、翌日に届く分を取りこぼさないため） */
    public const FINS_OVERLAP_DAYS = 3;

    public function __construct(private readonly JQuantsClientInterface $client) {}

    /**
     * 毎晩の分：TOPIX と財務サマリーの増えた分。失敗してもログに残すだけで、日足の取得は止めない
     * （次の晩に「最後の日から」取り直すので自然に追いつく）。データ取得の中止だけはそのまま伝える
     */
    public function importRecent(?CarbonImmutable $today = null): void
    {
        $today ??= CarbonImmutable::today('Asia/Tokyo');
        try {
            $this->importTopix($today);
        } catch (FetchCancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('TOPIX の取り込みに失敗しました', ['exception' => $e]);
        }
        try {
            $last = DB::table('fins_summaries')->max('disc_date');
            $from = $last === null ? $today->subDays(self::FINS_OVERLAP_DAYS) : CarbonImmutable::parse($last)->subDays(self::FINS_OVERLAP_DAYS);
            $this->importFins($from, $today);
        } catch (FetchCancelledException $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::error('財務サマリーの取り込みに失敗しました', ['exception' => $e]);
        }
    }

    /** TOPIX：表の最後の日から今日まで（表が空なら取れる一番古い日から）を 1 回で取る。戻り値は取り込んだ日数 */
    public function importTopix(CarbonImmutable $today): int
    {
        $last = DB::table('topix_daily')->max('date');
        $from = $last === null ? $this->earliest($today) : CarbonImmutable::parse($last);
        $rows = $this->client->topixDaily($from->toDateString(), $today->toDateString());

        $now = now();
        $rows = array_map(fn (array $r) => $r + ['created_at' => $now, 'updated_at' => $now], $rows);
        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('topix_daily')->upsert($chunk, ['date'], ['open', 'high', 'low', 'close', 'updated_at']);
        }

        return count($rows);
    }

    /**
     * 財務サマリー：開示日ごとに 1 回ずつ取る（休みの日も、まれに開示があるので取る）
     *
     * @param  (callable(string): void)|null  $afterDay  1 日取り終わるたびに呼ぶ（コマンドの進み具合の表示）
     * @return int 取り込んだ開示の件数
     */
    public function importFins(CarbonImmutable $from, CarbonImmutable $to, ?callable $afterDay = null): int
    {
        $count = 0;
        for ($d = $from; $d->lte($to); $d = $d->addDay()) {
            $count += $this->importFinsDay($d->toDateString());
            if ($afterDay !== null) {
                $afterDay($d->toDateString());
            }
        }

        return $count;
    }

    public function importFinsDay(string $date): int
    {
        $now = now();
        $rows = array_map(fn (array $r) => ['raw' => json_encode($r['raw'], JSON_UNESCAPED_UNICODE), 'created_at' => $now, 'updated_at' => $now] + $r,
            $this->client->finsSummary($date));
        foreach (array_chunk($rows, 200) as $chunk) {
            DB::table('fins_summaries')->upsert($chunk, ['code', 'disc_no'],
                ['disc_date', 'disc_time', 'doc_type', 'cur_per_type', 'cur_fy_st', 'cur_fy_en', 'raw', 'updated_at']);
        }

        return count($rows);
    }

    /** 取れる一番古い日（今日から services.jquants.history_years 年前。ライトプランは 5 年） */
    public function earliest(CarbonImmutable $today): CarbonImmutable
    {
        return $today->subYears((int) config('services.jquants.history_years'));
    }
}
