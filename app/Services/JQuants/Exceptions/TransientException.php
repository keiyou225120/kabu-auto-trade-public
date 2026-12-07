<?php

namespace App\Services\JQuants\Exceptions;

/**
 * 通信エラー・5xx が再試行の上限を超えて続いた
 */
class TransientException extends JQuantsException {}
