<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * 403: missing scope, wrong audience, role too low, or the daily spending cap is reached.
 */
final class ForbiddenException extends ApiException {}
