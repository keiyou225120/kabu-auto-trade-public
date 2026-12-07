<?php

namespace App\Services\JQuants\Exceptions;

/**
 * 401 / 403：API キーが不正、または権限がない
 */
class AuthenticationException extends JQuantsException {}
