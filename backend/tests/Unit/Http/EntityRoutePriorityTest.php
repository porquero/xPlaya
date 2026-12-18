<?php

declare(strict_types=1);

namespace App\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Routing\Attribute\Route;
use Xplaya\Core\Http\Controller\EntityCreatePageController;
use Xplaya\Core\Http\Controller\EntityExportController;
use Xplaya\Core\Http\Controller\EntityImportPageController;
use Xplaya\Core\Http\Controller\EntityImportTemplateController;

/**
 * "/entities/{type}/{id}" would swallow any fixed word in the id position,
 * so every fixed "/entities/{type}/<word>" route must outrank it.
 */
final class EntityRoutePriorityTest extends TestCase
{
    /** @return iterable<string, array{class-string}> */
    public static function fixedRoutes(): iterable
    {
        yield 'new' => [EntityCreatePageController::class];
        yield 'export' => [EntityExportController::class];
        yield 'import' => [EntityImportPageController::class];
        yield 'import template' => [EntityImportTemplateController::class];
    }

    /** @param class-string $class */
    #[\PHPUnit\Framework\Attributes\DataProvider('fixedRoutes')]
    public function test_a_fixed_word_route_outranks_the_detail_route(string $class): void
    {
        $attributes = (new \ReflectionMethod($class, '__invoke'))->getAttributes(Route::class);
        self::assertNotEmpty($attributes);
        self::assertGreaterThan(0, $attributes[0]->newInstance()->getPriority());
    }
}
