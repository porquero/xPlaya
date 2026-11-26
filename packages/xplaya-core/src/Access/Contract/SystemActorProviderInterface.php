<?php

declare(strict_types=1);

namespace Xplaya\Core\Access\Contract;

use Xplaya\Core\Access\UserContext;

/**
 * Who the automation engine acts as.
 *
 * Rules run when someone saves a record, but what a rule does is decided by
 * the administrator who wrote it, not by the person who happened to trigger
 * it. A salesperson who may create a sale but not edit a product must still
 * trigger the rule that lowers the product's stock. So rules do not borrow
 * the triggering user's permissions: they run as one fixed actor, "Sistema".
 *
 * That actor is an ordinary user of type 'service' with an ordinary role: its
 * permissions are rows like any other, and DataAccess applies them like any
 * other. Nothing here bypasses the permission engine; it only gives the engine
 * an actor whose role grants everything.
 */
interface SystemActorProviderInterface
{
    public function actor(): UserContext;
}
