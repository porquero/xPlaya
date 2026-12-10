<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Exception;

/** The file storage (disk or S3) is not configured or did not answer. */
final class StorageUnavailableException extends \RuntimeException
{
}
