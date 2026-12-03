<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Print;

/** A template reached further than the limits allow (depth or number of related rows); never prints an incomplete document. */
final class PrintLimitExceededException extends PrintException
{
}
