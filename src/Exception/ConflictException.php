<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * 409: the state machine refuses, or an Idempotency-Key was reused for another request.
 */
final class ConflictException extends ApiException {}
