<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\MetricsKernel;

use Symfony\Component\HttpFoundation\Response;

final class UserController
{
    public function __invoke(string $id): Response
    {
        return new Response('user ' . $id);
    }
}
