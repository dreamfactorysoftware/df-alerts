<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Http\Middleware\RequireSysAdmin;
use DreamFactory\Core\Alerts\ServiceProvider;
use Illuminate\Container\Container;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Every alerts endpoint is for system administrators: other callers get the
 * standard DreamFactory error response and the endpoint does not run.
 */
class RequireSysAdminTest extends TestCase
{
    private function send(array $session): array
    {
        $this->bootHarness([], $session);
        $ran = false;
        $response = (new RequireSysAdmin())->handle(
            Request::create('/_internal/alerts/rules'),
            function () use (&$ran) {
                $ran = true;

                return new JsonResponse(['resource' => []]);
            }
        );

        return [$response->getStatusCode(), json_decode((string) $response->getContent(), true), $ran];
    }

    public function testSystemAdministratorReachesTheEndpoint(): void
    {
        [$status, $body, $ran] = $this->send(['user.id' => 1, 'user.is_sys_admin' => true, 'has_role' => false]);

        $this->assertSame(200, $status);
        $this->assertSame(['resource' => []], $body);
        $this->assertTrue($ran);
    }

    #[DataProvider('refusedSessions')]
    public function testOtherCallersAreRefused(array $session, int $expectedStatus, string $expectedMessage): void
    {
        [$status, $body, $ran] = $this->send($session);

        $this->assertSame($expectedStatus, $status);
        $this->assertSame($expectedStatus, $body['error']['code']);
        $this->assertSame($expectedMessage, $body['error']['message']);
        $this->assertFalse($ran);
    }

    public static function refusedSessions(): array
    {
        return [
            'no credentials'          => [[], 401, RequireSysAdmin::SIGN_IN],
            'app api key only'        => [['app.id' => 1], 401, RequireSysAdmin::SIGN_IN],
            'non-admin user'          => [['user.id' => 5, 'user.is_sys_admin' => false, 'role.id' => 3], 403, RequireSysAdmin::ADMINS_ONLY],
            'admin with an app role'  => [['user.id' => 2, 'user.is_sys_admin' => true, 'has_role' => true], 403, RequireSysAdmin::ADMINS_ONLY],
            'expired session token'   => [['token_expired' => true, 'token_expired_msg' => 'Session expired.'], 401, 'Session expired.'],
            'ended session token'     => [['token_blacklisted' => true, 'token_blacklisted_msg' => 'Session ended.'], 403, 'Session ended.'],
            'unreadable session token' => [['token_invalid' => true, 'token_invalid_msg' => 'Invalid token.'], 401, 'Invalid token.'],
        ];
    }

    public function testEveryAlertsRouteRequiresAnAdministrator(): void
    {
        $app = new Container();
        $router = new Router(new Dispatcher($app), $app);
        $app->instance('router', $router);
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $this->app = $app;

        $register = new \ReflectionMethod(ServiceProvider::class, 'registerInternalRoutes');
        $register->invoke(new ServiceProvider($app));

        $routes = array_filter(
            $router->getRoutes()->getRoutes(),
            fn($route) => str_starts_with($route->uri(), '_internal/alerts')
        );
        $this->assertCount(13, $routes);
        foreach ($routes as $route) {
            $this->assertSame(
                ['df.auth_check', RequireSysAdmin::class],
                $route->middleware(),
                implode('|', $route->methods()) . ' ' . $route->uri()
            );
        }
    }
}
