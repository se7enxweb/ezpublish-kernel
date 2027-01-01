<?php

/**
 * @copyright Copyright (C) 7x. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Bundle\EzPublishCoreBundle\Tests;

use eZ\Bundle\EzPublishCoreBundle\HttpCache;
use eZ\Publish\Core\MVC\Symfony\Cache\Http\LocationAwareStore;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\KernelInterface;

class HttpCacheTest extends TestCase
{
    protected function setUp()
    {
        parent::setUp();
        $this->trust([], 'X-Forwarded-For');
    }

    protected function tearDown()
    {
        $this->trust([], 'X-Forwarded-For');
        parent::tearDown();
    }

    /**
     * @dataProvider providerForAllowedRequests
     */
    public function testInvalidationIsAllowed($method, $remoteAddress, array $headers, array $trustedProxies = [], $trustedHeader = 'X-Forwarded-For')
    {
        $this->trust($trustedProxies, $trustedHeader);

        $store = $this->getMockBuilder(LocationAwareStore::class)->disableOriginalConstructor()->getMock();
        $store->expects($this->once())->method('purgeByRequest')->willReturn(true);

        $this->assertSame(200, $this->invalidate($store, $method, $remoteAddress, $headers)->getStatusCode());
    }

    public function providerForAllowedRequests()
    {
        foreach (['PURGE', 'BAN'] as $method) {
            yield "$method direct, IPv4" => [$method, '127.0.0.1', []];
            yield "$method direct, IPv6" => [$method, '::1', []];
            yield "$method direct, link-local address" => [$method, 'fe80::1', []];
            yield "$method direct, a proxy is trusted" => [$method, '127.0.0.1', [], ['127.0.0.1']];
            yield "$method forwarded for this host by a trusted proxy" => [$method, '192.0.2.10', ['X-Forwarded-For' => '127.0.0.1'], ['192.0.2.10']];
            yield "$method forwarded for this host by a trusted proxy on this host" => [$method, '127.0.0.1', ['X-Forwarded-For' => '127.0.0.1'], ['127.0.0.1']];
            yield "$method forwarded for this host, Forwarded header" => [$method, '192.0.2.10', ['Forwarded' => 'for=127.0.0.1'], ['192.0.2.10'], 'Forwarded'];
        }
    }

    /**
     * @dataProvider providerForRefusedRequests
     */
    public function testInvalidationIsRefused($method, $remoteAddress, array $headers, array $trustedProxies = [], $trustedHeader = 'X-Forwarded-For')
    {
        $this->trust($trustedProxies, $trustedHeader);

        $store = $this->getMockBuilder(LocationAwareStore::class)->disableOriginalConstructor()->getMock();
        $store->expects($this->never())->method('purgeByRequest');
        $store->expects($this->never())->method('purge');

        $this->assertSame(405, $this->invalidate($store, $method, $remoteAddress, $headers)->getStatusCode());
    }

    public function providerForRefusedRequests()
    {
        foreach (['PURGE', 'BAN'] as $method) {
            yield "$method direct from another host" => [$method, '203.0.113.5', []];
            yield "$method forwarded, no trusted proxy" => [$method, '127.0.0.1', ['X-Forwarded-For' => '203.0.113.5']];
            yield "$method forwarded, no trusted proxy, Forwarded header" => [$method, '127.0.0.1', ['Forwarded' => 'for=203.0.113.5']];
            yield "$method forwarded for this host, no trusted proxy" => [$method, '127.0.0.1', ['X-Forwarded-For' => '127.0.0.1']];
            yield "$method forwarded, another proxy is trusted" => [$method, '127.0.0.1', ['X-Forwarded-For' => '203.0.113.5'], ['192.0.2.10']];
            yield "$method forwarded for another host by a trusted proxy" => [$method, '127.0.0.1', ['X-Forwarded-For' => '203.0.113.5'], ['127.0.0.1']];
            yield "$method forwarded, the client names this host itself" => [$method, '127.0.0.1', ['X-Forwarded-For' => '127.0.0.1, 203.0.113.5'], ['127.0.0.1']];
            yield "$method forwarded by a trusted proxy with a header that is not trusted" => [$method, '127.0.0.1', ['Forwarded' => 'for=203.0.113.5'], ['127.0.0.1']];
        }
    }

    private function invalidate(LocationAwareStore $store, $method, $remoteAddress, array $headers)
    {
        $kernel = $this->getMockBuilder(KernelInterface::class)->disableOriginalConstructor()->getMock();
        $kernel->method('isDebug')->willReturn(true);
        $kernel->expects($this->never())->method('handle');

        $request = Request::create('http://localhost/', $method, [], [], [], ['REMOTE_ADDR' => $remoteAddress]);
        $request->headers->add($headers);

        return (new HttpCacheWithStore($kernel, $store))->handle($request);
    }

    private function trust(array $proxies, $header)
    {
        // Symfony 3.3 and later
        if (method_exists(Request::class, 'getTrustedHeaderSet')) {
            Request::setTrustedProxies($proxies, $header === 'Forwarded' ? Request::HEADER_FORWARDED : Request::HEADER_X_FORWARDED_ALL);

            return;
        }

        Request::setTrustedProxies($proxies);
        Request::setTrustedHeaderName(Request::HEADER_FORWARDED, $header === 'Forwarded' ? 'FORWARDED' : null);
        Request::setTrustedHeaderName(Request::HEADER_CLIENT_IP, $header === 'Forwarded' ? null : 'X_FORWARDED_FOR');
    }
}

class HttpCacheWithStore extends HttpCache
{
    private $testStore;

    public function __construct(KernelInterface $kernel, LocationAwareStore $store)
    {
        // The parent constructor calls createStore()
        $this->testStore = $store;
        parent::__construct($kernel);
    }

    protected function createStore()
    {
        return $this->testStore;
    }
}
