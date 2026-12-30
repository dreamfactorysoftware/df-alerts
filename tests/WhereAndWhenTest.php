<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Clock;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\Place;
use DreamFactory\Core\Events\RoleDeletedEvent;
use DreamFactory\Core\Events\ServiceDeletedEvent;
use DreamFactory\Core\Events\ServiceModifiedEvent;
use DreamFactory\Core\Events\UserCreatingEvent;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A message says what it is about as the interface calls it, on which server, when in the reader's time zone, and where to look. */
class WhereAndWhenTest extends TestCase
{
    use LogFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
        Carbon::setTestNow(Carbon::parse('2026-12-25 23:30:30', 'UTC'));
        $this->createLogs();
        $this->createKeysAndApis();
        Schema::table('service', fn (Blueprint $t) => $t->string('label')->nullable());
        DB::table('service')->where('id', 11)->update(['label' => 'Treasury rates']);
        $this->receiver();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ChannelWebhook::$handler = null;
        parent::tearDown();
    }

    private function place(array $record): void
    {
        $this->serverAddress('https://api.example.org');
        DB::table('system_custom')->update(['value' => json_encode($record + ['origin' => 'https://api.example.org'])]);
    }

    /** The lines a Teams card of this event has, the title first; e-mails have the same. */
    private function cardOf(object $event, string $handler): array
    {
        $channel = $this->channel('teams');
        AlertRule::create(['name' => 'All', 'event_pattern' => 'system.*', 'channel_id' => $channel->id,
            'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);
        (new AlertEventHandler())->$handler($event);

        return $this->withoutAdvice(array_map(fn ($b) => $b['inlines'][0]['text'], $this->payload()['attachments'][0]['content']['body']));
    }

    /** The last line says what to do. */
    private function withoutAdvice(array $card, string $advice = 'nothing if this was planned, else see Changes in the admin interface.'): array
    {
        $this->assertSame("Next: $advice", array_pop($card));

        return $card;
    }

    private function model(string $class, array $values): object
    {
        $model = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $model->setRawAttributes($values);

        return $model;
    }

    private function event(string $class, string $field, object $model): object
    {
        $event = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $event->$field = $model;

        return $event;
    }

    public function testAnApiGoesByItsLabel(): void
    {
        $this->rule(Conditions::FAILING);
        $this->failedCall(5, ['service_name' => 'lending', 'table_name' => 'loans'], 5);

        $this->assertSame(1, Check::run());
        $this->assertSame("The API \"Treasury rates\" is failing\nTreasury rates (lending): 5 calls failed within 10 minutes and none "
            . 'was answered, the last GET lending/loans at 2026-12-25 23:30 UTC with status 500.', $this->texts()[0]);
    }

    public function testTimesAreInTheZoneOfTheChannel(): void
    {
        $rule = $this->rule(Conditions::CHANGED);
        AlertChannel::find($rule->channel_id)->update(['config' => ['url' => 'https://93.184.216.34/hook', 'timezone' => 'Europe/Berlin']]);
        $this->change(5, [['field' => 'is_active', 'old' => true, 'new' => false]]);

        Check::run();
        $this->assertStringEndsWith('at 2026-12-26 00:30 CET (2026-12-25 23:30 UTC).', $this->texts()[0]);
    }

    public function testTheZoneOfTheServerComesFromItsSettings(): void
    {
        $this->assertSame('UTC', Place::timezone());
        $this->place(['timezone' => 'America/New_York']);
        $this->assertSame('America/New_York', Place::timezone());
        $this->app['config']->set('alerts.timezone', 'Asia/Dubai');
        $this->assertSame('Asia/Dubai', Place::timezone());
        $this->assertSame('2026-12-25 22:00 UTC+4 (18:00 UTC)', Clock::of(null)->at(strtotime('2026-12-25 18:00 UTC')));
        $this->app['config']->set('alerts.timezone', 'Nowhere/Land');
        $this->assertSame('America/New_York', Place::timezone());
        $this->assertSame('2026-07-01 08:00 EDT (12:00 UTC)', Clock::of(null)->at(strtotime('2026-07-01 12:00 UTC')));
    }

    public function testTheServerHasAName(): void
    {
        $this->assertNull(Place::name());
        $this->app['config']->set('app.url', 'http://localhost:8000');
        $this->assertNull(Place::name());
        $this->app['config']->set('app.url', 'https://df.example.org/');
        $this->assertSame('df.example.org', Place::name());
        $this->place([]);
        $this->assertSame('api.example.org', Place::name());
        $this->place(['name' => "Production\nEU"]);
        $this->assertSame('Production EU', Place::name());
        $this->app['config']->set('alerts.instance', 'Site A');
        $this->assertSame('Site A', Place::name());
    }

    public function testAReplacedKeySaysHowLongTheOldOneWorks(): void
    {
        $this->rule(Conditions::CHANGED);
        $this->change(5, [['field' => 'api_key', 'secret' => true], ['field' => 'old_key_until', 'old' => null, 'new' => '2026-12-26 23:30:25']]);

        Check::run();
        $this->assertStringEndsWith('was replaced by Test Admin at 2026-12-25 23:30 UTC. The old key works until 2026-12-26 23:30 UTC.', $this->texts()[0]);
    }

    public function testEventsAboutAnApi(): void
    {
        $this->place([]);
        $api = $this->model(Service::class, ['id' => 11, 'name' => 'lending', 'label' => 'Treasury rates', 'type' => 'mysql']);
        $card = $this->cardOf($this->event(ServiceModifiedEvent::class, 'service', $api), 'onServiceModified');

        $this->assertSame('The API "Treasury rates" was changed', $card[0]);
        $this->assertSame('Name in the address: lending', $card[1]);
        $this->assertSame('At 2026-12-25 23:30 UTC', $card[2]);
        $this->assertStringStartsWith('https://api.example.org/dreamfactory/dist/#/', $card[3]);
        $this->assertCount(4, $card);
    }

    public function testEventsAboutWhatIsGoneLeadToTheChanges(): void
    {
        $this->place([]);
        $changes = 'https://api.example.org/dreamfactory/dist/#/activity?view=changes';
        $api = $this->model(Service::class, ['id' => 11, 'name' => 'lending', 'label' => 'Lending']);
        $this->assertSame(['The API "lending" was deleted', 'At 2026-12-25 23:30 UTC', $changes],
            $this->cardOf($this->event(ServiceDeletedEvent::class, 'service', $api), 'onServiceDeleted'));
        AlertRule::query()->delete();
        $this->receiver();
        $role = $this->model(Role::class, ['id' => 4, 'name' => 'Reader']);
        $this->assertSame(['The role "Reader" was deleted', 'At 2026-12-25 23:30 UTC', $changes],
            $this->cardOf($this->event(RoleDeletedEvent::class, 'role', $role), 'onRoleDeleted'));
    }

    public function testEventsAboutAPerson(): void
    {
        $this->place([]);
        $user = new class {
            public string $name = 'Sample Person';
            public string $email = 'person@example.org';
            public bool $is_sys_admin = true;
        };
        $event = $this->event(UserCreatingEvent::class, 'user', $this->model(User::class, []));
        $event->user = $user;
        $this->assertSame(['The administrator "Sample Person" was created', 'E-mail: person@example.org', 'At 2026-12-25 23:30 UTC',
            'https://api.example.org/dreamfactory/dist/#/admin-settings/admins'], $this->cardOf($event, 'onUserCreating'));
    }

    public function testAgentsLeadToTheirPage(): void
    {
        $this->place([]);
        $channel = $this->channel('teams');
        AlertRule::create(['name' => 'All', 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id,
            'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);
        AlertEventHandler::fire('system.agent.deactivated', ':octagonal_sign: *df-agents* — Agent `Loans` was *DEACTIVATED* (reason: manual)');

        $card = array_map(fn ($b) => $b['inlines'][0]['text'], $this->payload()['attachments'][0]['content']['body']);
        $this->assertSame(['Agent Loans was DEACTIVATED (reason: manual)', 'At 2026-12-25 23:30 UTC',
            'https://api.example.org/dreamfactory/dist/#/agents'], $this->withoutAdvice($card, 'nothing if you expected this, else look at the agent under AI agents.'));
    }

    public function testATemplateCanUseThem(): void
    {
        $this->place(['name' => 'Production', 'timezone' => 'Europe/Berlin']);
        $this->rule(Conditions::FAILING)->update(['template' => ['message' => '{{label}}|{{entity}}|{{instance}}|{{time}}|{{local_time}}']]);
        $this->failedCall(5, ['service_name' => 'lending'], 5);

        Check::run();
        $this->assertSame('Treasury rates|lending|Production|2026-12-25 23:30:30 UTC|2026-12-26 00:30 CET (2026-12-25 23:30 UTC)', $this->texts()[0]);
    }

    public function testTheZoneOfAChannelCanBeSet(): void
    {
        $send = fn (string $how, array $body, ...$id) => (new AlertsController())->$how(
            Request::create('/', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body)), ...$id);
        $id = json_decode($send('storeChannel', ['type' => 'email', 'recipients' => 'a@example.org', 'timezone' => 'Europe/Berlin'])->getContent(), true)['id'];
        AlertChannel::find($id)->update(['last_ok' => true]);
        $this->assertSame('Europe/Berlin', AlertChannel::find($id)->config['timezone']);

        $send('updateChannel', ['timezone' => 'Asia/Tokyo'], $id);
        $channel = AlertChannel::find($id);
        $this->assertSame([['a@example.org'], 'Asia/Tokyo', true], [$channel->config['recipients'], $channel->config['timezone'], (bool) $channel->last_ok],
            'the address and how the last delivery went stay');
        $send('updateChannel', ['timezone' => null], $id);
        $this->assertArrayNotHasKey('timezone', AlertChannel::find($id)->config);
        $this->assertSame(400, $send('updateChannel', ['timezone' => 'Mars'], $id)->getStatusCode());
    }
}
