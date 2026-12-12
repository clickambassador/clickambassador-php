<?php

declare(strict_types=1);

namespace ClickAmbassador\Exception;

/**
 * The request never got an HTTP answer (DNS, refused connection, TLS, reset).
 */
class ConnectionException extends ClickAmbassadorException {}
