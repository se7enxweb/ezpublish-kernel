<?php

/**
 * File containing the HttpCache class.
 *
 * @copyright Copyright (C) eZ Systems AS. All rights reserved.
 * @license For full copyright and license information view LICENSE file distributed with this source code.
 */
namespace eZ\Bundle\EzPublishCoreBundle;

use eZ\Publish\Core\MVC\Symfony\Cache\Http\LocationAwareStore;
use eZ\Publish\Core\MVC\Symfony\Cache\Http\RequestAwarePurger;
use eZ\Publish\Core\MVC\Symfony\Cache\Http\SymfonyCache\UserContextSubscriber;
use FOS\HttpCacheBundle\SymfonyCache\EventDispatchingHttpCache;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Request;

abstract class HttpCache extends EventDispatchingHttpCache
{
    protected function createStore()
    {
        return new LocationAwareStore($this->cacheDir ?: $this->kernel->getCacheDir() . '/http_cache');
    }

    /**
     * Handle invalidation, including Http PURGE requests.
     * All non-allowed PURGE requests will receive an HTTP 405.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     * @param bool $catch
     *
     * @return \Symfony\Component\HttpFoundation\Response
     */
    protected function invalidate(Request $request, $catch = false)
    {
        if ($request->getMethod() !== 'PURGE' && $request->getMethod() !== 'BAN') {
            return parent::invalidate($request, $catch);
        }

        // Reject all non-authorized clients
        if (!$this->isInternalRequestAllowed($request)) {
            return new Response('', 405);
        }

        $response = new Response();
        $store = $this->getStore();
        if ($store instanceof RequestAwarePurger) {
            $result = $store->purgeByRequest($request);
        } else {
            $result = $store->purge($request->getUri());
        }

        if ($result === true) {
            $response->setStatusCode(200, 'Purged');
        } else {
            $response->setStatusCode(404, 'Not purged');
        }

        return $response;
    }

    /**
     * Checks if current purge request is allowed.
     * This method can be overridden to extend the allowance test.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return bool
     */
    protected function isInternalRequestAllowed(Request $request)
    {
        if (!$this->isClientAddressKnown($request) || !$this->isInternalIPAllowed($request->getClientIp())) {
            return false;
        }

        return true;
    }

    /**
     * Checks if getClientIp() is the address of the client, not that of a proxy in front of the site.
     *
     * For a forwarded request this is so when it comes from a trusted proxy (see Request::setTrustedProxies()) and
     * the header with the address of the client is a trusted one.
     *
     * @param \Symfony\Component\HttpFoundation\Request $request
     *
     * @return bool
     */
    private function isClientAddressKnown(Request $request)
    {
        $isTrustedProxy = IpUtils::checkIp((string)$request->server->get('REMOTE_ADDR'), Request::getTrustedProxies());

        foreach (['X-Forwarded-For', 'Forwarded'] as $header) {
            if ($request->headers->has($header) && !($isTrustedProxy && $this->isTrustedHeader($header))) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param string $header "X-Forwarded-For" or "Forwarded"
     *
     * @return bool
     */
    private function isTrustedHeader($header)
    {
        $isForwarded = $header === 'Forwarded';

        // Symfony 3.3 and later
        if (method_exists(Request::class, 'getTrustedHeaderSet')) {
            return (bool)(Request::getTrustedHeaderSet() & ($isForwarded ? Request::HEADER_FORWARDED : Request::HEADER_X_FORWARDED_FOR));
        }

        $name = Request::getTrustedHeaderName($isForwarded ? Request::HEADER_FORWARDED : Request::HEADER_CLIENT_IP);

        return strcasecmp(str_replace('_', '-', (string)$name), $header) === 0;
    }

    /**
     * Checks if $ip is allowed for Http PURGE requests.
     *
     * @todo Check subnets
     *
     * @param string $ip
     *
     * @return bool
     */
    protected function isInternalIPAllowed($ip)
    {
        $allowedIps = array_fill_keys($this->getInternalAllowedIPs(), true);
        if (!isset($allowedIps[$ip])) {
            return false;
        }

        return true;
    }

    /**
     * Returns an array of allowed IPs for Http PURGE requests.
     *
     * @return array
     */
    protected function getInternalAllowedIPs()
    {
        return ['127.0.0.1', '::1', 'fe80::1'];
    }

    protected function getDefaultSubscribers()
    {
        return [new UserContextSubscriber(['user_hash_header' => 'X-User-Hash', 'session_name_prefix' => 'eZSESSID'])];
    }
}
