<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\Twig;

use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;
use Xplaya\Core\Access\Contract\DataAccessInterface;
use Xplaya\Core\Access\Contract\EntityMetaProviderInterface;
use Xplaya\Core\Access\Meta\FieldType;
use Xplaya\Core\Security\UserContextFactory;

/**
 * `bool_icon(entity, field)` - the icon of a yes/no field, or null for a
 * checkbox. `bool_toggle(entity, id, field)` - set when it can be clicked.
 */
final class BoolIconExtension extends AbstractExtension
{
    /** @var array<string, array<int, string>> */
    private array $editable = [];

    public function __construct(
        private readonly EntityMetaProviderInterface $entities,
        private readonly DataAccessInterface $dataAccess,
        private readonly UserContextFactory $userContexts,
        private readonly TokenStorageInterface $tokenStorage,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('bool_icon', $this->iconOf(...)),
            new TwigFunction('bool_toggle', $this->toggleOf(...)),
        ];
    }

    /**
     * What the icon needs to be clickable, or null when the user cannot edit
     * that field of that record. Asked once per record shown.
     *
     * @return array{type: string, id: string, field: string}|null
     */
    public function toggleOf(string $entity, string $id, string $field): ?array
    {
        $token = $this->tokenStorage->getToken();
        if ($token === null || $this->iconOf($entity, $field) === null) {
            return null;
        }
        $key = $entity . '/' . $id;
        if (!array_key_exists($key, $this->editable)) {
            $actor = $this->userContexts->fromToken($token);
            $this->editable[$key] = $this->dataAccess->isLocked($entity, $id, $actor)
                ? []
                : $this->dataAccess->editableFieldNames($entity, $id, $actor);
        }

        return in_array($field, $this->editable[$key], true) ? ['type' => $entity, 'id' => $id, 'field' => $field] : null;
    }

    public function iconOf(string $entity, string $field): ?string
    {
        if (!$this->entities->has($entity)) {
            return null;
        }
        $definition = $this->entities->get($entity)->fieldByLogicalName($field);

        return $definition?->type === FieldType::Bool ? $definition->boolIcon?->value : null;
    }
}
