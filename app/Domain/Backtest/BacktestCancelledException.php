<?php

namespace App\Domain\Backtest;

/** 進捗の確認で中止が求められたときに投げる。途中までの結果は返さない */
final class BacktestCancelledException extends \RuntimeException {}
