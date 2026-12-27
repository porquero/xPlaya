<?php

declare(strict_types=1);

namespace Xplaya\Core\Http\EventListener;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Xplaya\Core\Access\Exception\AccessDeniedException;
use Xplaya\Core\Access\Exception\ProtectedRecordException;
use Xplaya\Core\Access\Exception\UnknownEntityException;

/**
 * The web twin of ApiExceptionListener: a screen opened by address without the
 * permission it needs answers 403 (or 404), never a server error. Controllers
 * that catch these themselves (to show a message on a form) are not affected.
 */
final class WebExceptionListener implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        // Before the error page is logged and rendered.
        return [KernelEvents::EXCEPTION => ['onKernelException', 8]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (str_starts_with($event->getRequest()->getPathInfo(), '/api/')) {
            return;
        }

        $e = $event->getThrowable();

        if ($e instanceof AccessDeniedException || $e instanceof ProtectedRecordException) {
            $event->setThrowable(new AccessDeniedHttpException($e->getMessage(), $e));
        } elseif ($e instanceof UnknownEntityException) {
            $event->setThrowable(new NotFoundHttpException($e->getMessage(), $e));
        }
    }
}
