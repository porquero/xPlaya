<?php

declare(strict_types=1);

namespace Xplaya\Core\Infrastructure\Trial;

use Xplaya\Core\Access\Contract\DailyQuotaInterface;

/** Daily counters in one small file, locked while it changes. */
final class FileDailyQuota implements DailyQuotaInterface
{
    public function __construct(private readonly string $directory)
    {
    }

    public function take(string $name, int $limit): bool
    {
        if (!is_dir($this->directory)) {
            @mkdir($this->directory, 0775, true);
        }
        $handle = @fopen($this->directory . '/trial-quota.json', 'c+');
        // Without a counter there is no way to honour the limit.
        if ($handle === false) {
            return false;
        }

        try {
            flock($handle, LOCK_EX);
            $data = json_decode((string) stream_get_contents($handle), true);
            $today = date('Y-m-d');
            if (!is_array($data) || ($data['day'] ?? null) !== $today) {
                $data = ['day' => $today, 'used' => []];
            }
            $used = (int) ($data['used'][$name] ?? 0);
            if ($used >= $limit) {
                return false;
            }
            $data['used'][$name] = $used + 1;
            ftruncate($handle, 0);
            rewind($handle);
            fwrite($handle, (string) json_encode($data));

            return true;
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }
}
