<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/**
 * Common base for every exception DataAccess can throw. The future HTTP
 * layer (out of scope in this phase) maps this class to 403/422 without
 * DataAccess needing to know what HTTP is.
 */
abstract class AccessException extends \RuntimeException
{
}
