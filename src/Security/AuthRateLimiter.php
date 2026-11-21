<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class AuthRateLimiter
{
    public function __construct(
        private RequestStack $requestStack,
        #[Autowire(service: 'limiter.auth_login_ip')]
        private RateLimiterFactoryInterface $loginIp,
        #[Autowire(service: 'limiter.auth_login_identity')]
        private RateLimiterFactoryInterface $loginIdentity,
        #[Autowire(service: 'limiter.auth_register_ip')]
        private RateLimiterFactoryInterface $registerIp,
        #[Autowire(service: 'limiter.auth_refresh_ip')]
        private RateLimiterFactoryInterface $refreshIp,
    ) {
    }

    public function login(string $email): void
    {
        $ip = $this->getIp();
        $this->consume($this->loginIp, $ip);
        $this->consume($this->loginIdentity, $ip.'|'.mb_strtolower(trim($email)));
    }

    public function register(): void
    {
        $this->consume($this->registerIp, $this->getIp());
    }

    public function refresh(): void
    {
        $this->consume($this->refreshIp, $this->getIp());
    }

    private function getIp(): string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (null === $request) {
            throw new \LogicException('Authentication requires an HTTP request.');
        }

        return $request->getClientIp() ?? 'unknown';
    }

    private function consume(RateLimiterFactoryInterface $factory, string $key): void
    {
        $limit = $factory->create(hash('sha256', $key))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many attempts. Please try again later.');
        }
    }
}
