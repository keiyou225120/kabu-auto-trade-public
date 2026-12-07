<?php

namespace App\Jobs;

/**
 * 営業日なのに日足が 0 件だった
 */
class EmptyDayException extends \RuntimeException {}
