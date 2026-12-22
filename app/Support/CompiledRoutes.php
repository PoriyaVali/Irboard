<?php

namespace App\Support;

use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Router;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\RequestContext;

/**
 * Laravel's compiled routes without the detour it takes for a request that
 * none of them answers. To learn whether the address exists for another verb,
 * Laravel builds all four hundred routes again for each of the six others,
 * which made a CORS preflight and an unknown address slower than with no
 * compiled routes at all. The compiled table already lists the verbs.
 */
final class CompiledRoutes extends CompiledRouteCollection
{
    /** Called by the file BootCache writes; Router::setCompiledRoutes() with this class. */
    public static function install(Router $router, array $routes): void
    {
        $collection = new self($routes['compiled'], $routes['attributes']);
        (function () use ($collection) {
            $this->routes = $collection->setRouter($this)->setContainer($this->container);
            $this->container->instance('routes', $this->routes);
        })->call($router);
    }

    protected function checkForAlternateVerbs($request)
    {
        if (count($this->routes) > 0) {
            // Routes registered after the compiled ones are not in the table.
            return parent::checkForAlternateVerbs($request);
        }
        $request = $this->requestWithoutTrailingSlash($request);
        try {
            (new CompiledUrlMatcher($this->compiled, (new RequestContext)->fromRequest($request)))->matchRequest($request);
        } catch (MethodNotAllowedException $e) {
            return array_values(array_intersect(Router::$verbs, $e->getAllowedMethods()));
        } catch (ResourceNotFoundException $e) {
            // No verb has it.
        }
        return [];
    }
}
