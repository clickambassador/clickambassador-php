<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * 422: the input fails its schema or the domain rejects it; `details` lists the fields.
 */
final class InvalidException extends ApiException {}
