<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\AssignmentNotAllowedException;
use Xplaya\Core\Access\Exception\FieldNotAllowedException;
use Xplaya\Core\Access\Exception\FormulaException;
use Xplaya\Core\Access\Exception\InvalidActionResponseException;
use Xplaya\Core\Access\Exception\InvalidEnumValueException;
use Xplaya\Core\Access\Exception\InvalidFileException;
use Xplaya\Core\Access\Exception\ConditionalRequiredFieldException;
use Xplaya\Core\Access\Exception\DuplicateAutonumberException;
use Xplaya\Core\Access\Exception\InvalidFieldFormatException;
use Xplaya\Core\Access\Exception\InvalidFieldValueException;
use Xplaya\Core\Access\Exception\AutomationRuleException;
use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\Exception\RecordLockedException;
use Xplaya\Core\Access\Exception\RelationLinkNotAppliedException;
use Xplaya\Core\Access\Exception\RelationLockedException;
use Xplaya\Core\Access\Exception\RequiredFieldMissingException;
use Xplaya\Core\Access\Exception\SelectionRuleException;
use Xplaya\Core\Access\Exception\TeamOutOfScopeException;
use Xplaya\Core\Access\Exception\TrialLimitException;
use Xplaya\Core\Access\Exception\UnknownEntityException;

/**
 * Translates the engine's own exceptions into HTTP codes, in one place
 * instead of a try/catch repeated in five controllers. Scoped to /api/ - it
 * must never change how errors render anywhere else the kernel might grow
 * into later (this is xPlaya's API in general, but the mapping itself is
 * API-specific).
 *
 * NotFoundHttpException (an unknown {type}, or find() returning null) and
 * authentication failures on the `api` firewall are left to Symfony's own
 * defaults - they already produce sensible 404/401 JSON on a stateless
 * API firewall, and duplicating that here would be the same mapping
 * written twice.
 */
final class ApiExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::EXCEPTION => 'onKernelException'];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $status = $this->statusFor($event->getThrowable());
        if ($status === null) {
            return;
        }

        $event->setResponse(new JsonResponse(['error' => $event->getThrowable()->getMessage()], $status));
    }

    private function statusFor(\Throwable $e): ?int
    {
        return match (true) {
            $e instanceof AccessDeniedException,
            $e instanceof ProtectedRecordException,
            $e instanceof TrialLimitException => 403,
            $e instanceof UnknownEntityException => 404,
            $e instanceof FieldNotAllowedException,
            $e instanceof AssignmentNotAllowedException,
            $e instanceof TeamOutOfScopeException,
            $e instanceof FormulaException,
            // Estas dos (Correo/Teléfono/Web con formato inválido, valor
            // fuera del catálogo de una Lista) ya se rechazaban en
            // RowMapper::toColumns() para el formulario web desde antes -
            // aquí faltaba llevarlas a la API externa, donde explotaban
            // genérico en vez de un 422 prolijo (gap encontrado al agregar
            // RequiredFieldMissingException de al lado).
            $e instanceof InvalidFieldFormatException,
            $e instanceof InvalidFieldValueException,
            $e instanceof DuplicateAutonumberException,
            $e instanceof InvalidEnumValueException,
            $e instanceof InvalidFileException,
            $e instanceof RequiredFieldMissingException,
            $e instanceof SelectionRuleException,
            $e instanceof ConditionalRequiredFieldException,
            $e instanceof InvalidActionResponseException,
            $e instanceof RelationLockedException,
            $e instanceof RelationLinkNotAppliedException,
            $e instanceof RecordLockedException,
            // An atomic rule failed: the save was undone with it.
            $e instanceof AutomationRuleException => 422,
            $e instanceof \JsonException => 400,
            // A relate() with an unknown relation name, or "teams" sent as
            // something other than an array - both DataAccess's own input
            // validation, both the caller's fault.
            $e instanceof \InvalidArgumentException => 422,
            default => null,
        };
    }
}
