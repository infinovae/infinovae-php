<?php

declare(strict_types=1);

namespace Infinovae\Exception;

/**
 * 403 Forbidden: the token lacks the permission (`detail` names it), or the module is off.
 */
class PermissionException extends InfinovaeException
{
}
