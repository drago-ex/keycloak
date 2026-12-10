<?php declare(strict_types=1);

namespace Drago\Keycloak\Admin;

use RuntimeException;


/**
 * Keycloak could not be reached or refused the request of the Admin REST API; the code is the HTTP status
 * (0 when there was no answer), the cause stays as the previous exception for logs.
 */
class AdminException extends RuntimeException
{
}
