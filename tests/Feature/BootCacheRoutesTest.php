<?php

namespace Tests\Feature;

use App\Support\CompiledRoutes;
use Illuminate\Http\Request;
use Illuminate\Routing\CompiledRouteCollection;
use Illuminate\Routing\Route;
use Tests\TestCase;

/**
 * php-fpm serves requests from compiled routes (App\Support\BootCache). They
 * have to answer every address exactly as the registered ones do.
 */
class BootCacheRoutesTest extends TestCase
{
    private function outcome($routes, string $method, string $uri): array
    {
        try {
            $route = $routes->match(Request::create('http://panel.test' . $uri, $method));
        } catch (\Throwable $e) {
            return [get_class($e), $e->getMessage()];
        }
        $action = $route->getAction();
        // A closure's action is its serialized form in a compiled route.
        $uses = $action['uses'] instanceof \Closure || strpos($action['uses'], 'C:') === 0 || strpos($action['uses'], 'O:') === 0 ? 'closure' : $action['uses'];
        return [
            $route->uri(), $route->methods(), $uses, $route->parameters(), $route->defaults, $route->wheres,
            $action['middleware'] ?? [], trim((string)($action['prefix'] ?? ''), '/'), strpos((string)$route->getName(), 'generated::') === 0 ? null : $route->getName(),
        ];
    }

    public function testCompiledRoutesAnswerEveryAddressLikeTheRegisteredOnes(): void
    {
        $registered = $this->app['router']->getRoutes();
        $this->assertNotInstanceOf(CompiledRouteCollection::class, $registered);

        $addresses = ['/', '/nothing-here', '/api', '/api/v1', '/api/v1/', '/api/v1/user', '/api/v1/server/UniProxy', '/api/v1/server/UniProxy/user/extra', '//api/v1/user/info'];
        foreach ($registered as $route) {
            $uri = '/' . ltrim(preg_replace_callback('/\{(\w+)\??\}/', static function ($m) { return $m[1] . '-1.x'; }, $route->uri()), '/');
            $addresses[] = $uri;
            $addresses[] = $uri . '/';
            $addresses[] = $uri . '/more';
            $addresses[] = strtoupper($uri);
        }
        $expected = [];
        foreach (array_unique($addresses) as $uri) {
            foreach (['GET', 'HEAD', 'POST', 'OPTIONS', 'DELETE', 'TRACE'] as $method) {
                $expected[$method . ' ' . $uri] = $this->outcome($registered, $method, $uri);
            }
        }

        // As BootCache writes and Laravel reads them.
        foreach ($registered as $route) $route->prepareForSerialization();
        $written = var_export($registered->compile(), true);
        CompiledRoutes::install($this->app['router'], eval('return ' . $written . ';'));
        $cached = $this->app['router']->getRoutes();
        $this->assertInstanceOf(CompiledRoutes::class, $cached);
        $this->assertSame($cached, $this->app['routes']);
        $this->assertSame(count($registered), count($cached));
        foreach ($expected as $request => $outcome) {
            [$method, $uri] = explode(' ', $request, 2);
            $this->assertSame($outcome, $this->outcome($cached, $method, $uri), $request);
        }
        $this->assertGreaterThan(5000, count($expected));
    }

    public function testNoAddressIsRegisteredTwice(): void
    {
        // The last registration wins in a registered collection, the first in
        // a compiled one: a duplicate would behave differently under php-fpm.
        $seen = [];
        foreach ($this->app['router']->getRoutes() as $route) {
            /** @var Route $route */
            foreach ($route->methods() as $method) {
                $key = $method . ' ' . $route->getDomain() . '/' . preg_replace('/\{\w+(\??)\}/', '{}$1', $route->uri());
                $this->assertArrayNotHasKey($key, $seen, $key . ' is registered twice');
                $seen[$key] = true;
            }
        }
        $this->assertNotEmpty($seen);
    }
}
