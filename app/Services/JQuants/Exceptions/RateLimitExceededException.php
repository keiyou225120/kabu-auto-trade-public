<?php

namespace App\Services\JQuants\Exceptions;

/**
 * 429 が再試行の上限を超えて続いた
 */
class RateLimitExceededException extends JQuantsException {}
