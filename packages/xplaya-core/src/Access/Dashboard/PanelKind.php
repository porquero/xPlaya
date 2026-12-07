<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Dashboard;

use Xplaya\Core\Access\UserContext;

/**
 * A type of panel a dashboard can hold. The dashboard and its administration
 * only know panels by `kind`; each kind validates its own configuration,
 * resolves what to show for an actor and names the template that draws it.
 * Adding a kind (quick actions, a short list of records, ...) means
 * registering one more implementation - nothing in the dashboard changes.
 *
 * A kind decides what is offered, never what is allowed: every read still
 * goes through DataAccess with the viewer's own permissions.
 *
 * @api
 */
interface PanelKind
{
    /** The value stored in `kind`. */
    public function kind(): string;

    /** Name shown to the administrator when picking the kind of a new panel. */
    public function label(): string;

    /**
     * @param array<string, mixed> $config
     * @return list<string> Every problem found, empty when the configuration is valid.
     */
    public function validate(array $config): array;

    /**
     * What the panel shows this actor, as plain data for its template or for
     * the JSON endpoint.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     * @throws \Xplaya\Core\Access\Exception\AccessException When the actor may not read what the panel needs.
     */
    public function resolve(array $config, UserContext $actor, PanelRequest $request): array;

    /** Twig template that draws the panel. */
    public function template(): string;
}
