<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * 401: no token, or one that is unknown, revoked or expired.
 */
final class UnauthorizedException extends ApiException {}
