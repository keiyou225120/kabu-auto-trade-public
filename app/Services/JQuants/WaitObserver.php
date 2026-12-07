<?php

namespace App\Services\JQuants;

/**
 * 通信の待ち時間中に呼ばれる通知先。
 * 取得ジョブがこれを実装し、ハートビートの更新や中止要求の確認を行う。
 */
interface WaitObserver
{
    /** 待機中に一定間隔で呼ばれる。中止要求があれば FetchCancelledException を投げてよい */
    public function onWait(): void;

    /** 再試行に入るときに呼ばれる（画面表示用のメッセージ） */
    public function onRetry(string $message): void;

    /** 再試行が終わり通常に戻ったときに呼ばれる */
    public function onRecovered(): void;
}
