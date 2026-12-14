<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Admin\SystemRequirements;

final class SystemRequirementsTest extends TestCase
{
    /**
     * @param array<string, string> $ini
     * @param array<int, string> $missingExtensions
     * @param array<int, string> $notWritable
     * @param array<int, string> $disabled
     *
     * @return array<string, array<string, string>> Revisiones por id
     */
    private function checksWith(array $ini = [], array $missingExtensions = [], array $notWritable = [], array $disabled = [], string $php = '8.3.1', string $env = 'prod', bool $debug = false): array
    {
        $ini += ['max_execution_time' => '180', 'memory_limit' => '256M', 'upload_max_filesize' => '16M', 'post_max_size' => '32M'];
        $requirements = new SystemRequirements(
            $php,
            static fn (string $key): string|false => $ini[$key] ?? false,
            static fn (string $name): bool => !in_array($name, $missingExtensions, true),
            static fn (string $path): bool => !array_filter($notWritable, static fn (string $p): bool => str_ends_with($path, $p)),
            static fn (string $path): bool => true,
            $disabled,
            $env,
            $debug,
            '/srv/app',
        );

        $byId = [];
        foreach ($requirements->checks() as $check) {
            $byId[$check['id']] = $check;
        }

        return $byId;
    }

    public function test_a_healthy_server_has_no_warnings_or_errors(): void
    {
        $summary = SystemRequirements::summary(array_values($this->checksWith()));

        self::assertSame(0, $summary['warning']);
        self::assertSame(0, $summary['error']);
    }

    public function test_an_old_php_is_an_error(): void
    {
        self::assertSame('error', $this->checksWith(php: '8.1.9')['phpVersion']['status']);
    }

    public function test_a_missing_required_extension_is_an_error_and_a_recommended_one_a_warning(): void
    {
        $checks = $this->checksWith(missingExtensions: ['curl', 'gd']);

        self::assertSame('error', $checks['ext_curl']['status']);
        self::assertSame('warning', $checks['ext_gd']['status']);
        self::assertSame('ok', $checks['ext_mbstring']['status']);
    }

    public function test_a_short_execution_time_warns_but_zero_means_no_limit(): void
    {
        self::assertSame('warning', $this->checksWith(['max_execution_time' => '30'])['maxExecutionTime']['status']);
        self::assertSame('ok', $this->checksWith(['max_execution_time' => '0'])['maxExecutionTime']['status']);
        self::assertSame('ok', $this->checksWith(['max_execution_time' => '180'])['maxExecutionTime']['status']);
    }

    public function test_memory_and_upload_limits_are_compared_in_bytes(): void
    {
        $low = $this->checksWith(['memory_limit' => '128M', 'upload_max_filesize' => '2M', 'post_max_size' => '1048576']);

        self::assertSame('warning', $low['memoryLimit']['status']);
        self::assertSame('warning', $low['upload_max_filesize']['status']);
        self::assertSame('warning', $low['post_max_size']['status']);
        self::assertSame('ok', $this->checksWith(['memory_limit' => '-1', 'upload_max_filesize' => '1G'])['memoryLimit']['status']);
    }

    public function test_a_disabled_set_time_limit_warns(): void
    {
        self::assertSame('warning', $this->checksWith(disabled: ['set_time_limit'])['setTimeLimit']['status']);
        self::assertSame('ok', $this->checksWith()['setTimeLimit']['status']);
    }

    public function test_cache_and_log_folders_must_be_writable_but_files_only_warns(): void
    {
        $checks = $this->checksWith(notWritable: ['var/cache', 'var/files']);

        self::assertSame('error', $checks['folder_var_cache']['status']);
        self::assertSame('warning', $checks['folder_var_files']['status']);
        self::assertSame('ok', $checks['folder_var_log']['status']);
    }

    public function test_debug_in_production_warns_but_not_in_development(): void
    {
        self::assertSame('warning', $this->checksWith(env: 'prod', debug: true)['mode']['status']);
        self::assertSame('ok', $this->checksWith(env: 'dev', debug: true)['mode']['status']);
    }

    public function test_to_bytes(): void
    {
        self::assertSame(256 * 1024 * 1024, SystemRequirements::toBytes('256M'));
        self::assertSame(1024 * 1024 * 1024, SystemRequirements::toBytes('1G'));
        self::assertSame(512 * 1024, SystemRequirements::toBytes('512K'));
        self::assertSame(-1, SystemRequirements::toBytes('-1'));
        self::assertSame(1000, SystemRequirements::toBytes('1000'));
    }
}
