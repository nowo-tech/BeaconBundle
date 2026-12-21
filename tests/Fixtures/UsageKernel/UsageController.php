<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\UsageKernel;

use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class UsageController
{
    public function __construct(private readonly HttpKernelInterface $kernel)
    {
    }

    public function show(string $id): Response
    {
        return new Response('invoice ' . $id);
    }

    public function boom(): Response
    {
        throw new RuntimeException('controller failed');
    }

    public function forward(): Response
    {
        return $this->kernel->handle(Request::create('/invoices/1'), HttpKernelInterface::SUB_REQUEST);
    }
}
