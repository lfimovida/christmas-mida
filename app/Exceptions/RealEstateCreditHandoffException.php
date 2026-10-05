<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * A business reason why the credit process cannot be opened from a
 * real-estate process (LF-100244) — the message is written for the consultant.
 *
 * Its own class so the controller can show exactly these messages and nothing
 * else: a `QueryException` is also a `RuntimeException`, and catching that
 * parent put raw SQL in front of the consultant and kept it out of the log.
 */
class RealEstateCreditHandoffException extends RuntimeException
{
}
