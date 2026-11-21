<?php

declare(strict_types=1);

namespace App\EventListener;

use App\ApiResource\LoginResource;
use App\ApiResource\RefreshResource;
use App\ApiResource\RegisterResource;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

#[AsEventListener(event: KernelEvents::RESPONSE)]
final class AuthResponseListener
{
    public function __invoke(ResponseEvent $event): void
    {
        if (in_array($event->getRequest()->attributes->get('_api_resource_class'), [LoginResource::class, RegisterResource::class, RefreshResource::class], true)) {
            $event->getResponse()->headers->set('Cache-Control', 'no-store, private');
            $event->getResponse()->headers->set('Pragma', 'no-cache');
        }
    }
}
