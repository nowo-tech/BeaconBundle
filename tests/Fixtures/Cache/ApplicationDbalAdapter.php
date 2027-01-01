<?php

declare(strict_types=1);

namespace Nowo\BeaconBundle\Tests\Fixtures\Cache;

use Symfony\Component\Cache\Adapter\DoctrineDbalAdapter;

/**
 * An application's own adapter on the database: a subclass must be recognised as well.
 */
final class ApplicationDbalAdapter extends DoctrineDbalAdapter
{
}
