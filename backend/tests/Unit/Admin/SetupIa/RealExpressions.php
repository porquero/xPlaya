<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Admin\SetupIa;

use Xplaya\Core\Infrastructure\Persistence\DbalEntityGateway;
use Xplaya\Core\Access\RowMapper;
use Xplaya\Core\Infrastructure\Formula\SymfonyFormulaEvaluator;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

/** The real expression evaluator, wired with stand-ins for the data it never touches when only validating. */
final class RealExpressions
{
    public static function make(): SymfonyFormulaEvaluator
    {
        // Only validates expressions, so the gateway is never asked for anything.
        $gateway = (new \ReflectionClass(DbalEntityGateway::class))->newInstanceWithoutConstructor();

        return new SymfonyFormulaEvaluator($gateway, FakeEntityMetas::standard(), new RowMapper());
    }
}
