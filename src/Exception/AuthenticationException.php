<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * 401 Unauthorized: the token is unknown, expired or revoked.
 */
class AuthenticationException extends InfinovaeException
{
}
