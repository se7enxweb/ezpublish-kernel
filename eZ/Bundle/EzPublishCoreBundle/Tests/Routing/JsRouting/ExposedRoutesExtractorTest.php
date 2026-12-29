<?php

/**
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
declare(strict_types=1);

namespace eZ\Bundle\EzPublishCoreBundle\Tests\Routing\JsRouting;

use eZ\Bundle\EzPublishCoreBundle\Routing\JsRouting\ExposedRoutesExtractor;
use eZ\Publish\Core\MVC\Symfony\SiteAccess;
use FOS\JsRoutingBundle\Extractor\ExposedRoutesExtractorInterface;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;

/**
 * @covers \eZ\Bundle\EzPublishCoreBundle\Routing\JsRouting\ExposedRoutesExtractor
 *
 * @internal
 */
final class ExposedRoutesExtractorTest extends TestCase
{
    private const BASE_URL = '/foo';

    public function getDataForTestGetBaseUrl(): iterable
    {
        yield 'CLI' => [
            // no master request in a stack
            null,
            self::BASE_URL,
        ];

        yield 'No SiteAccess' => [
            new Request(),
            self::BASE_URL,
        ];

        $siteAccess = new SiteAccess(
            'test',
            SiteAccess\Matcher\HostText::class,
            new SiteAccess\Matcher\HostText([])
        );
        yield 'SiteAccess w/o URI Lexer matcher' => [
            new Request([], [], ['siteaccess' => $siteAccess]),
            self::BASE_URL,
        ];

        $siteAccess = new SiteAccess(
            'test',
            SiteAccess\Matcher\URIText::class,
            new SiteAccess\Matcher\URIText(['prefix' => 'bar'])
        );
        yield 'SiteAccess with URI Lexer matcher' => [
            new Request([], [], ['siteaccess' => $siteAccess]),
            self::BASE_URL . '/bar/',
        ];
    }

    /**
     * @dataProvider getDataForTestGetBaseUrl
     */
    public function testGetBaseUrl(?Request $masterRequest, string $expectedBaseUrl): void
    {
        $innerExtractor = $this->createMock(ExposedRoutesExtractorInterface::class);
        $requestStack = $this->createMock(RequestStack::class);

        $innerExtractor->method('getBaseUrl')->willReturn(self::BASE_URL);
        $requestStack->method('getMasterRequest')->willReturn($masterRequest);

        $extractor = new ExposedRoutesExtractor($innerExtractor, $requestStack);

        self::assertSame($expectedBaseUrl, $extractor->getBaseUrl());
    }

    public function testPortAndExposedRoutesComeFromTheInnerExtractor(): void
    {
        if (!method_exists(ExposedRoutesExtractorInterface::class, 'getPort')) {
            self::markTestSkipped('Version 1 of the bundle does not ask for the port');
        }

        $route = new Route('/foo');
        $innerExtractor = $this->createMock(ExposedRoutesExtractorInterface::class);
        $innerExtractor->method('getPort')->willReturn('8080');
        $innerExtractor->expects(self::once())->method('isRouteExposed')->with($route, 'foo')->willReturn(true);

        $extractor = new ExposedRoutesExtractor($innerExtractor, new RequestStack());

        self::assertSame('8080', $extractor->getPort());
        self::assertTrue($extractor->isRouteExposed($route, 'foo'));
    }
}
