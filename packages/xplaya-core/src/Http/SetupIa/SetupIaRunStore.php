<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\SetupIa;

use Symfony\Component\HttpFoundation\Request;
use Xplaya\Core\Admin\SetupIa\PlanRun;

/**
 * El avance del plan en ejecución vive en la sesión del administrador: sin
 * tabla nueva y sin historial (decisión del contrato del Setup IA). Si la
 * sesión se cierra, el plan se pierde.
 */
final class SetupIaRunStore
{
    private const KEY = 'xplaya.setup_ia.run';

    public function load(Request $request): ?PlanRun
    {
        $raw = $request->getSession()->get(self::KEY);
        if (!is_array($raw)) {
            return null;
        }

        try {
            return PlanRun::fromArray($raw);
        } catch (\InvalidArgumentException|\JsonException) {
            $this->clear($request);

            return null;
        }
    }

    public function save(Request $request, PlanRun $run): void
    {
        $request->getSession()->set(self::KEY, $run->toArray());
    }

    public function clear(Request $request): void
    {
        $request->getSession()->remove(self::KEY);
    }
}
