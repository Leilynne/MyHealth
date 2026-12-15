<?php

declare(strict_types=1);

namespace App\EventListener;

use App\ApiResource\ActivityDiaryResource;
use App\ApiResource\ActivitySummaryResource;
use App\ApiResource\WatchActivityImportResource;
use App\ApiResource\WatchHeartImportResource;
use App\ApiResource\WatchHeartSummaryResource;
use App\WatchHeart\ImportValidator;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\KernelEvents;

final class WatchHeartRequestListener
{
    // After authentication, before API Platform deserializes the import body.
    #[AsEventListener(event: KernelEvents::REQUEST, priority: 6)]
    public function limitImportBody(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (
            \in_array(
                $request->attributes->get('_api_resource_class'),
                [WatchHeartImportResource::class, WatchActivityImportResource::class],
                true,
            )
            && \strlen($request->getContent()) > ImportValidator::MAX_BODY_BYTES
        ) {
            throw new HttpException(413, 'Import body exceeds 2 MiB.');
        }
    }

    #[AsEventListener(event: KernelEvents::RESPONSE)]
    public function preventCaching(ResponseEvent $event): void
    {
        if (\in_array(
            $event->getRequest()->attributes->get('_api_resource_class'),
            [
                WatchHeartImportResource::class,
                WatchHeartSummaryResource::class,
                WatchActivityImportResource::class,
                ActivityDiaryResource::class,
                ActivitySummaryResource::class,
            ],
            true,
        )) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
        }
    }
}
