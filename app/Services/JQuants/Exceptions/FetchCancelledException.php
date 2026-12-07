<?php

namespace App\Services\JQuants\Exceptions;

/**
 * 待機中に中止要求を検知した（通信エラーではない）
 */
class FetchCancelledException extends JQuantsException {}
