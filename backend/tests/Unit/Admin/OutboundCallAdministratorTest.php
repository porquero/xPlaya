<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use Xplaya\Core\Access\Connector\OutboundCallRow;
use Xplaya\Core\Access\Contract\OutboundCallGatewayInterface;
use Xplaya\Core\Admin\OutboundCallAdministrator;

final class OutboundCallAdministratorTest extends TestCase
{
    private function row(string $status, bool $purged = false): OutboundCallRow
    {
        return new OutboundCallRow('c1', 'k1', 'op', 'Venta', 'v1', $status, 1, '2026-01-01 00:00:00', null, null, null, '/x', null, '2026-01-01 00:00:00', null, $purged);
    }

    public function test_an_unknown_status_filter_shows_everything_and_the_page_reports_whether_there_is_more(): void
    {
        $gateway = $this->createMock(OutboundCallGatewayInterface::class);
        $gateway->expects(self::once())->method('search')
            ->with(null, null, OutboundCallAdministrator::PAGE_SIZE + 1, OutboundCallAdministrator::PAGE_SIZE)
            ->willReturn(array_fill(0, OutboundCallAdministrator::PAGE_SIZE + 1, $this->row('done')));

        $page = (new OutboundCallAdministrator($gateway))->page('inventado', '', 2);

        self::assertCount(OutboundCallAdministrator::PAGE_SIZE, $page['rows']);
        self::assertTrue($page['hasMore']);
    }

    public function test_retry_and_discard_refuse_a_call_in_the_wrong_state(): void
    {
        $gateway = $this->createStub(OutboundCallGatewayInterface::class);
        $gateway->method('requeue')->willReturn(false);
        $gateway->method('discard')->willReturn(false);
        $admin = new OutboundCallAdministrator($gateway);

        try {
            $admin->retry('c1');
            self::fail('retry should be refused');
        } catch (\LogicException) {
            $this->expectException(\LogicException::class);
            $admin->discard('c1');
        }
    }

    public function test_only_failed_or_dead_calls_with_their_content_can_be_retried(): void
    {
        self::assertTrue($this->row('dead')->canRetry());
        self::assertTrue($this->row('failed')->canRetry());
        self::assertFalse($this->row('dead', purged: true)->canRetry());
        self::assertFalse($this->row('done')->canRetry());
        self::assertTrue($this->row('pending')->canDiscard());
        self::assertFalse($this->row('dead')->canDiscard());
    }

    public function test_the_retention_must_be_at_least_one_day(): void
    {
        $gateway = $this->createMock(OutboundCallGatewayInterface::class);
        $gateway->expects(self::once())->method('purgeContent')->with(90)->willReturn(4);
        $admin = new OutboundCallAdministrator($gateway);

        self::assertSame(4, $admin->purge());

        $this->expectException(\InvalidArgumentException::class);
        $admin->purge(0);
    }
}
