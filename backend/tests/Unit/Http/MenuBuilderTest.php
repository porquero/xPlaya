<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Xplaya\Core\Access\Contract\LabelGatewayInterface;
use Xplaya\Core\Access\Contract\MenuGatewayInterface;
use Xplaya\Core\Access\LabelResolver;
use Xplaya\Core\Http\Labels;
use Xplaya\Core\Http\LocaleContext;
use Xplaya\Core\Http\MenuBuilder;

/**
 * PHP puro, sin base: MenuBuilder solo compone MenuGatewayInterface,
 * Http\Labels, el Router y AuthorizationCheckerInterface, asi que fakes
 * alcanzan (docs/28) - el foco de estos tests es SU logica propia
 * (filtrar por requiresAdmin, esconder un grupo que se quedo sin hijos
 * visibles para este usuario, calcular "activo"), no la resolucion de
 * etiquetas en si (eso ya lo cubre LabelResolverTest/LabelResolutionTest,
 * docs/27).
 *
 * Http\Labels es una clase concreta `final` - en vez de intentar mockearla
 * (PHPUnit no puede extender una clase final para su doble), se construye
 * una real con un LabelGatewayInterface fake que nunca tiene la clave
 * pedida, asi Labels::resolve()/entityPlural() siempre devuelven el
 * $default que cada test controla. LocaleContext con un RequestStack
 * vacio hace lo mismo del lado del locale (RequestStack::getSession() con
 * la pila vacia siempre tira SessionNotFoundException - ver su propio
 * codigo fuente - que LocaleContext ya atrapa).
 */
final class MenuBuilderTest extends TestCase
{
    public function test_admin_only_items_are_hidden_from_a_non_admin(): void
    {
        $builder = $this->builder(
            rows: [
                $this->routeRow('inicio', requiresAdmin: false),
                $this->routeRow('solo-admin', requiresAdmin: true),
            ],
            isAdmin: false,
        );

        $labels = array_map(static fn ($node) => $node->label, $builder->build());

        self::assertSame(['inicio'], $labels);
    }

    public function test_admin_only_items_are_kept_for_an_admin(): void
    {
        $builder = $this->builder(
            rows: [
                $this->routeRow('inicio', requiresAdmin: false),
                $this->routeRow('solo-admin', requiresAdmin: true),
            ],
            isAdmin: true,
        );

        $labels = array_map(static fn ($node) => $node->label, $builder->build());

        self::assertSame(['inicio', 'solo-admin'], $labels);
    }

    public function test_a_group_disappears_when_every_child_requires_admin_and_the_user_is_not_one(): void
    {
        $group = $this->groupRow('administracion', requiresAdmin: false, children: [
            $this->routeRow('entidades', requiresAdmin: true),
            $this->routeRow('roles', requiresAdmin: true),
        ]);

        $builder = $this->builder(rows: [$group], isAdmin: false);

        self::assertSame([], $builder->build());
    }

    public function test_a_group_keeps_only_the_children_this_user_can_see(): void
    {
        $group = $this->groupRow('administracion', requiresAdmin: false, children: [
            $this->routeRow('publico-en-el-grupo', requiresAdmin: false),
            $this->routeRow('solo-admin', requiresAdmin: true),
        ]);

        $builder = $this->builder(rows: [$group], isAdmin: false);
        $nodes = $builder->build();

        self::assertCount(1, $nodes);
        self::assertSame('administracion', $nodes[0]->label);
        self::assertCount(1, $nodes[0]->children);
        self::assertSame('publico-en-el-grupo', $nodes[0]->children[0]->label);
    }

    public function test_an_entity_item_is_active_only_when_the_request_type_matches(): void
    {
        $request = Request::create('/entities/Account');
        $request->attributes->set('type', 'Account');

        $builder = $this->builder(
            rows: [
                $this->entityRow('cuentas', 'Account'),
                $this->entityRow('contactos', 'Contact'),
            ],
            isAdmin: false,
            currentRequest: $request,
        );

        $nodes = $builder->build();

        self::assertTrue($nodes[0]->active);
        self::assertFalse($nodes[1]->active);
    }

    public function test_a_route_item_is_active_by_prefix_when_one_is_set(): void
    {
        $request = Request::create('/admin/schema/entities/Account');
        $request->attributes->set('_route', 'xplaya_admin_schema_entity_detail');

        $row = $this->routeRow('entidades', requiresAdmin: false);
        $row['routeName'] = 'xplaya_admin_schema_list';
        $row['activeRoutePrefix'] = 'xplaya_admin_schema';

        $builder = $this->builder(rows: [$row], isAdmin: false, currentRequest: $request);

        self::assertTrue($builder->build()[0]->active);
    }

    public function test_a_group_is_active_when_any_child_is_active(): void
    {
        $request = Request::create('/entities/Role');
        $request->attributes->set('type', 'Role');

        $group = $this->groupRow('administracion', requiresAdmin: false, children: [
            $this->entityRow('roles', 'Role'),
            $this->entityRow('etiquetas', 'Label'),
        ]);

        $builder = $this->builder(rows: [$group], isAdmin: false, currentRequest: $request);
        $nodes = $builder->build();

        self::assertTrue($nodes[0]->active);
        self::assertTrue($nodes[0]->children[0]->active);
        self::assertFalse($nodes[0]->children[1]->active);
    }

    /** @return array<string, mixed> */
    private function routeRow(string $label, bool $requiresAdmin): array
    {
        return [
            'id' => $label,
            'parentId' => null,
            'kind' => 'route',
            'entityType' => null,
            'routeName' => 'xplaya_dashboard',
            'activeRoutePrefix' => null,
            'labelKey' => $label,
            'labelDefault' => $label,
            'icon' => 'home',
            'requiresAdmin' => $requiresAdmin,
            'visible' => true,
            'sortOrder' => 0,
            'children' => [],
        ];
    }

    /** @return array<string, mixed> */
    private function entityRow(string $label, string $entityType): array
    {
        return [
            'id' => $label,
            'parentId' => null,
            'kind' => 'entity',
            'entityType' => $entityType,
            'routeName' => null,
            'activeRoutePrefix' => null,
            'labelKey' => $label,
            'labelDefault' => $label,
            'icon' => 'building',
            'requiresAdmin' => false,
            'visible' => true,
            'sortOrder' => 0,
            'children' => [],
        ];
    }

    /**
     * @param list<array<string, mixed>> $children
     * @return array<string, mixed>
     */
    private function groupRow(string $label, bool $requiresAdmin, array $children): array
    {
        return [
            'id' => $label,
            'parentId' => null,
            'kind' => 'group',
            'entityType' => null,
            'routeName' => null,
            'activeRoutePrefix' => null,
            'labelKey' => $label,
            'labelDefault' => $label,
            'icon' => 'settings',
            'requiresAdmin' => $requiresAdmin,
            'visible' => true,
            'sortOrder' => 0,
            'children' => $children,
        ];
    }

    /** @param list<array<string, mixed>> $rows */
    private function builder(array $rows, bool $isAdmin, ?Request $currentRequest = null): MenuBuilder
    {
        $gateway = new class ($rows) implements MenuGatewayInterface {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(private readonly array $rows)
            {
            }

            public function findTree(bool $includeHidden): array
            {
                return $this->rows;
            }

            public function findById(string $id): ?array
            {
                return null;
            }

            public function setVisible(string $id, bool $visible): void
            {
            }

            public function reorder(?string $parentId, array $orderedIds): void
            {
            }

            public function appendEntityItem(string $entityType): void
            {
            }
        };

        $labelGateway = new class implements LabelGatewayInterface {
            public function findAll(string $locale): array
            {
                return [];
            }
        };
        $labels = new Labels(new LabelResolver($labelGateway), new LocaleContext(new RequestStack(), 'es_ES', ['es_ES']));

        $router = new class implements UrlGeneratorInterface {
            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return '/' . $name . (isset($parameters['type']) ? '/' . $parameters['type'] : '');
            }

            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }
        };

        $menuRequestStack = new RequestStack();
        if ($currentRequest !== null) {
            $menuRequestStack->push($currentRequest);
        }

        $authChecker = new class ($isAdmin) implements AuthorizationCheckerInterface {
            public function __construct(private readonly bool $isAdmin)
            {
            }

            public function isGranted(mixed $attribute, mixed $subject = null): bool
            {
                return $attribute === 'ROLE_ADMIN' ? $this->isAdmin : true;
            }
        };

        return new MenuBuilder($gateway, $labels, $router, $menuRequestStack, $authChecker);
    }
}
