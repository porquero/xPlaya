<?php

declare(strict_types=1);

namespace Xplaya\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\UserInterface;
use Xplaya\Core\Access\Permission\UserType;
use Xplaya\Core\Http\Controller\UpsertEntityByExternalIdController;
use Xplaya\Core\Security\UserContextFactory;
use Xplaya\Core\Security\XplayaUserInterface;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeDataAccess;
use Xplaya\Tests\Unit\Access\Automation\Support\FakeEntityMetas;

final class UpsertEntityByExternalIdControllerTest extends TestCase
{
    private FakeDataAccess $data;

    private UpsertEntityByExternalIdController $controller;

    protected function setUp(): void
    {
        $this->data = new FakeDataAccess();
        $user = new class implements UserInterface, XplayaUserInterface {
            public function getRoles(): array
            {
                return [];
            }

            public function eraseCredentials(): void
            {
            }

            public function getUserIdentifier(): string
            {
                return 'svc';
            }

            public function getXplayaUserId(): string
            {
                return 'svc';
            }

            public function getXplayaRoleIds(): array
            {
                return [];
            }

            public function getXplayaTeamIds(): array
            {
                return [];
            }

            public function getXplayaUserType(): UserType
            {
                return UserType::Service;
            }

            public function isXplayaPlatformAdmin(): bool
            {
                return false;
            }
        };
        $tokens = new TokenStorage();
        $tokens->setToken(new UsernamePasswordToken($user, 'api'));

        $this->controller = new UpsertEntityByExternalIdController($this->data, FakeEntityMetas::standard(), new UserContextFactory(), $tokens);
    }

    private function put(string $type, string $field, string $value, array $body): \Symfony\Component\HttpFoundation\JsonResponse
    {
        return ($this->controller)($type, $field, $value, Request::create('/x', 'PUT', content: json_encode($body, JSON_THROW_ON_ERROR)));
    }

    public function test_the_first_push_creates_and_the_second_updates_the_same_record(): void
    {
        $first = $this->put('Producto', 'name', 'EXT-1', ['stock' => 5]);
        self::assertSame(201, $first->getStatusCode());
        self::assertSame(['stock' => 5, 'name' => 'EXT-1'], $this->data->callsOf('create')[0]['data']);

        $second = $this->put('Producto', 'name', 'EXT-1', ['stock' => 9]);
        self::assertSame(200, $second->getStatusCode());
        self::assertCount(1, $this->data->rows['Producto']);
        self::assertSame(['stock' => 9], $this->data->callsOf('update')[0]['data']);
        self::assertFalse(json_decode((string) $second->getContent(), true)['created']);
    }

    public function test_a_different_identifier_in_the_body_is_refused(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->put('Producto', 'name', 'EXT-1', ['name' => 'OTRO']);
    }

    public function test_an_unknown_field_or_entity_is_refused(): void
    {
        try {
            $this->put('Producto', 'inventado', 'x', []);
            self::fail('unknown field');
        } catch (BadRequestHttpException) {
            self::addToAssertionCount(1);
        }
        $this->expectException(NotFoundHttpException::class);
        $this->put('NoExiste', 'name', 'x', []);
    }

    public function test_two_matches_are_a_conflict_not_a_guess(): void
    {
        $this->data->rows['Producto'] = [
            'a' => ['id' => 'a', 'name' => 'DUP'],
            'b' => ['id' => 'b', 'name' => 'DUP'],
        ];

        $this->expectException(ConflictHttpException::class);
        $this->put('Producto', 'name', 'DUP', ['stock' => 1]);
    }
}
