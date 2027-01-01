<?php

/**
 * @copyright Copyright (C) Ibexa AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace Ibexa\Tests\Integration\SharedDatabase;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * What the KernelTestCase of later Symfony versions does by itself.
 */
abstract class TestCase extends KernelTestCase
{
    protected static function bootKernel(array $options = [])
    {
        // Every test class can have a kernel of its own
        static::$class = null;

        return parent::bootKernel($options);
    }

    protected static function getContainer(): ContainerInterface
    {
        if (self::$kernel === null || self::$kernel->getContainer() === null) {
            self::bootKernel();
        }

        return self::$kernel->getContainer();
    }
}
