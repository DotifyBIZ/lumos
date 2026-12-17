<?php

declare(strict_types=1);

namespace Dotify\Lumos\Tests\Unit;

use Dotify\Lumos\Http\Router;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    public function testMatchesStaticAndParameterisedPaths(): void
    {
        $router = new Router();
        $router->get('/admin', static fn () => null);
        $router->get('/admin/pages/{id:\d+}', static fn () => null, ['area' => 'admin']);

        $match = $router->match('GET', '/admin/pages/42');
        self::assertNotNull($match->route);
        self::assertSame(['id' => '42'], $match->params);
        self::assertSame('admin', $match->route->area());

        self::assertNull($router->match('GET', '/admin/pages/abc')->route);
    }

    public function testCatchAllTakesTheRestOfThePath(): void
    {
        $router = new Router();
        $router->get('/{path:.*}', static fn () => null);

        $match = $router->match('GET', '/dla-klientow/krajowy-system-efaktur');
        self::assertSame(['path' => 'dla-klientow/krajowy-system-efaktur'], $match->params);
    }

    public function testReportsAllowedMethodsWhenOnlyTheMethodDiffers(): void
    {
        $router = new Router();
        $router->post('/admin/pages', static fn () => null);

        $match = $router->match('GET', '/admin/pages');
        self::assertNull($match->route);
        self::assertSame(['POST'], $match->allowedMethods);
    }

    public function testAFallbackGivesWayToA405(): void
    {
        $router = new Router();
        $router->post('/kontakt/wyslij', static fn () => null);
        $router->get('/{path:.+}', static fn () => null, ['fallback' => true]);

        $match = $router->match('GET', '/kontakt/wyslij');
        self::assertNull($match->route);
        self::assertSame(['POST'], $match->allowedMethods);
        self::assertNotNull($router->match('GET', '/o-nas')->route, 'Any other path still reaches the fallback.');
    }

    public function testFirstRegisteredRouteWins(): void
    {
        $router = new Router();
        $router->get('/feed', static fn () => null, ['name' => 'feed']);
        $router->get('/{path:.*}', static fn () => null, ['name' => 'page']);

        self::assertSame('feed', $router->match('GET', '/feed')->route?->option('name'));
        self::assertSame('page', $router->match('GET', '/about')->route?->option('name'));
    }

    public function testParametersAreReadByNameAndLiteralsMatchOnlyThemselves(): void
    {
        $router = new Router();
        $router->get('/sitemap.xml', static fn () => null);
        $router->get('/admin', static fn () => null);
        $router->get('/{lang:(pl|en)}/{slug}', static fn () => null);

        // A group inside a custom pattern does not shift the parameters after it.
        self::assertSame(['lang' => 'pl', 'slug' => 'o-nas'], $router->match('GET', '/pl/o-nas')->params);
        // The dot is a dot, and a trailing newline is not ignored.
        self::assertNull($router->match('GET', '/sitemapXxml')->route);
        self::assertNull($router->match('GET', "/sitemap.xml\n")->route);
        self::assertNull($router->match('GET', "/admin\n")->route);
    }

    public function testGetRoutesAnswerHead(): void
    {
        $router = new Router();
        $router->get('/sitemap.xml', static fn () => null);

        self::assertNotNull($router->match('HEAD', '/sitemap.xml')->route);
    }
}
