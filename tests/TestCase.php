<?php

namespace DreamFactory\Core\Alerts\Tests;

use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Illuminate\Contracts\Routing\ResponseFactory as ResponseFactoryContract;
use Illuminate\Contracts\View\Factory as ViewFactory;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Routing\Redirector;
use Illuminate\Routing\ResponseFactory;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\DateFactory;
use Illuminate\Support\Facades\Facade;
use PHPUnit\Framework\TestCase as BaseTestCase;
use Psr\Log\NullLogger;

/**
 * Base class for df-alerts unit tests that need Laravel services.
 *
 * bootHarness() builds a fresh container per test: config (df-alerts defaults plus the df remote URL
 * settings), a session store holding the given session values, a request, a JSON response factory
 * and a null logger. With $database, a database with the df-alerts tables (SQLite in memory) is
 * added. Facades and helpers (config(), session(), response()) resolve against it.
 */
abstract class TestCase extends BaseTestCase
{
    protected Container $app;

    protected function bootHarness(array $config = [], array $session = [], bool $database = false): void
    {
        $app = new Container();
        Container::setInstance($app);

        $app->instance('config', new Repository(array_replace_recursive([
            'app'    => ['debug' => false],
            'alerts' => ['enabled' => true, 'webhook_url' => null],
            'df'     => ['outbound_allowed_hosts' => '', 'default_response_type' => 'application/json'],
        ], $config)));
        $app->instance('log', new NullLogger());
        $app->instance('date', new DateFactory());
        $app->instance('events', new Dispatcher($app));
        $app->instance('request', Request::create('/_internal/alerts/rules'));

        $store = new Store('df-alerts-test', new ArraySessionHandler(10));
        foreach ($session as $key => $value) {
            $store->put($key, $value);
        }
        $app->instance('session', $store);

        $app->instance(ResponseFactoryContract::class, new ResponseFactory(
            $this->createStub(ViewFactory::class),
            $this->createStub(Redirector::class)
        ));

        if ($database) {
            $capsule = new Capsule($app);
            $capsule->addConnection(self::testConnection());
            $capsule->setEventDispatcher($app['events']);
            $capsule->setAsGlobal();
            $capsule->bootEloquent();
            $app->instance('db', $capsule->getDatabaseManager());
            $app->bind('db.connection', fn($app) => $app['db']->connection());
            $app->bind('db.schema', fn($app) => $app['db']->connection()->getSchemaBuilder());
        }

        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        // df-core calls the application's global facade aliases.
        foreach (['Session', 'Request', 'Log'] as $alias) {
            if (!class_exists($alias, false)) {
                class_alias('Illuminate\\Support\\Facades\\' . $alias, $alias);
            }
        }
        $this->app = $app;

        if ($database) {
            foreach ($app['db.schema']->getTableListing(null, false) as $table) {
                if ($table !== 'sqlite_sequence') {
                    $app['db.schema']->drop($table);
                }
            }
            foreach (glob(dirname(__DIR__) . '/database/migrations/*.php') as $file) {
                (require $file)->up();
            }
        }
    }

    /**
     * SQLite in memory, or the empty database described in DF_ALERTS_TEST_DB as JSON, for example
     * {"driver":"mysql","host":"db","database":"alerts_test","username":"root","password":"..."}.
     * Its tables are dropped before every test.
     */
    private static function testConnection(): array
    {
        $given = json_decode((string) getenv('DF_ALERTS_TEST_DB'), true);

        return is_array($given) ? $given + ['prefix' => '', 'charset' => 'utf8']
            : ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    }

    protected function tearDown(): void
    {
        if (isset($this->app)) {
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication(null);
            Container::setInstance(null);
        }
        parent::tearDown();
    }
}
