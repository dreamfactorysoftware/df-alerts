<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Check;
use DreamFactory\Core\Alerts\Support\Conditions;
use DreamFactory\Core\Alerts\Support\State;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Rules that watch the request log and the change log, as the scheduler evaluates them. */
class CheckTest extends TestCase
{
    use LogFixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
        Carbon::setTestNow(Carbon::parse('2026-12-25 20:00:30', 'UTC'));
        $this->createLogs();
        $this->createKeysAndApis();
        $this->receiver();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        ChannelWebhook::$handler = null;
        parent::tearDown();
    }

    // ---- a stopped or replaced key is used

    public function testStoppedKeyThatIsUsed(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off', [], 2);
        $this->refusedCall(15, 'not_allowed');
        $this->call(10, ['app_id' => 5]);

        $this->assertSame(1, Check::run());
        $this->assertSame(['The stopped key "Claims dashboard" is still used' . "\n"
            . '"Claims dashboard" (stopped): 2 calls refused, the last GET claims/members at 2026-12-25 20:00 UTC.'], $this->texts());
        $log = AlertLog::query()->sole();
        $this->assertSame([Conditions::STOPPED_CALLED, 'sent'], [$log->event_name, $log->status]);
        $this->assertSame('Claims dashboard', json_decode($log->payload_sent, true)['key_name']);
    }

    public function testTriesFromTheInterfaceAreNoNews(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::REFUSED, ['count' => 3, 'minutes' => 10]);
        $this->refusedCall(20, 'key_off', ['console' => true], 2);
        $this->refusedCall(20, 'old_key', ['console' => true, 'app_id' => 77]);
        $this->refusedCall(20, 'not_allowed', ['console' => true], 9);
        Check::run();
        $this->assertSame([], $this->texts());

        // The calls of others count, and they alone.
        Carbon::setTestNow(Carbon::now()->addMinute());
        $this->refusedCall(15, 'key_off');
        $this->refusedCall(15, 'key_off', ['console' => true], 4);
        Check::run();
        $this->assertCount(1, $this->texts());
        $this->assertStringContainsString('"Claims dashboard" (stopped): 1 call refused', $this->texts()[0]);
    }

    public function testAMessageEndsWithWhatToDo(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::REFUSED, ['count' => 1, 'minutes' => 10]);
        $this->refusedCall(20, 'key_off');
        $this->refusedCall(20, 'role_off', ['app_id' => 5]);
        Check::run();
        $this->assertSame([
            'start the key again if it is still needed, or tell whoever uses it.',
            'switch the role on again, or tell whoever uses the key that it stays off.',
        ], $this->advice());
        Carbon::setTestNow(Carbon::now()->addMinutes(2));
        $this->refusedCall(20, 'old_key', ['app_id' => 77]);
        Check::run();
        $this->assertStringStartsWith('give whoever still uses it the new key', $this->advice()[2]);
    }

    public function testReplacedAndDeletedKeysGoByTheNameTheyHad(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'old_key', ['app_id' => 77, 'caller' => 'Old portal']);

        Check::run();
        $this->assertStringStartsWith('A replaced or deleted key of "Old portal" is still used', $this->texts()[0]);
    }

    /** Key 4 was made $ago seconds before now; one that had the number before was deleted a minute earlier. */
    private function numberGivenAgain(int $ago): void
    {
        $at = fn (int $seconds) => Carbon::now()->subSeconds($seconds)->format('Y-m-d H:i:s');
        Schema::table('app', fn ($t) => $t->dateTime('created_date')->nullable());
        Schema::table('app_old_key', fn ($t) => $t->dateTime('retired_at')->nullable());
        DB::table('app')->where('id', 4)->update(['created_date' => $at($ago)]);
        DB::table('app_old_key')->insert(['digest' => str_repeat('a', 64), 'app_id' => 4, 'name' => 'Old portal', 'retired_at' => $at($ago + 60)]);
    }

    public function testADeletedKeyKeepsItsNameWhenAnotherOneHasItsNumber(): void
    {
        $this->serverAddress('https://api.example.org/dreamfactory/dist/');
        $this->numberGivenAgain(3600);
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'old_key', ['caller' => 'Old portal']);

        Check::run();
        $this->assertStringStartsWith('A replaced or deleted key of "Old portal" is still used', $this->texts()[0]);
        $this->assertStringContainsString('#/activity?outcome=refused', $this->texts()[0]);
        $this->assertStringNotContainsString('Claims dashboard', $this->texts()[0]);
    }

    public function testCallsFromBeforeAKeyWasMadeAreNotItsOwn(): void
    {
        $this->numberGivenAgain(60);
        $this->rule(Conditions::REFUSED, ['count' => 3, 'minutes' => 5]);
        $this->refusedCall(90, 'not_allowed', ['caller' => 'Old portal'], 3);

        Check::run();
        $this->assertSame('The key "Old portal" is refused repeatedly', strtok($this->texts()[0], "\n"));
    }

    public function testAKeyThatWasReplacedKeepsItsNameAndPage(): void
    {
        $this->serverAddress('https://api.example.org/dreamfactory/dist/');
        $this->numberGivenAgain(3600);
        DB::table('app_old_key')->insert(['digest' => str_repeat('b', 64), 'app_id' => 4, 'name' => 'Claims', 'retired_at' => Carbon::now()->subMinutes(5)->format('Y-m-d H:i:s')]);
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'old_key', ['caller' => 'Claims']);

        Check::run();
        $this->assertStringStartsWith('A replaced or deleted key of "Claims dashboard" is still used', $this->texts()[0]);
        $this->assertStringContainsString('#/api-connections/api-keys/4', $this->texts()[0]);
    }

    public function testKeyOfAnAgentGoesByTheNameOfTheAgent(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off', ['app_id' => 9, 'caller' => 'Loan agent']);

        Check::run();
        $this->assertStringContainsString('"Loan agent"', $this->texts()[0]);
    }

    public function testToldOnceUntilQuietForAnHour(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        // a call every ten minutes for two hours
        for ($i = 0; $i < 12; $i++) {
            $this->refusedCall(5, 'key_off');
            Check::run();
            $this->later(600);
        }
        $this->assertCount(1, $this->sent);

        $this->later(3600);
        Check::run();
        $this->assertCount(1, $this->sent, 'nothing to tell while it is quiet');
        $this->refusedCall(5, 'key_off');
        Check::run();
        $this->assertCount(2, $this->sent);
    }

    public function testRunningTwiceInAMinuteTellsOnce(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off');
        Check::run();
        Check::run();
        $this->later(60);
        Check::run();

        $this->assertCount(1, $this->sent);
    }

    public function testMissedMinutesAreCaughtUpOn(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::REFUSED);
        $this->rule(Conditions::FAILING);
        $this->rule(Conditions::CHANGED);
        Check::run();
        // three hours without the scheduler; everything happened in the first
        $this->later(3 * 3600);
        $this->refusedCall(9000, 'key_off');
        $this->refusedCall(9000, 'not_allowed', ['app_id' => 5], 5);
        $this->failedCall(9000, ['service_name' => 'lending'], 5);
        $this->change(9000, [['field' => 'is_active', 'old' => true, 'new' => false]]);

        $this->assertSame(4, Check::run());
        $this->assertSame(0, Check::run());
        $this->assertCount(4, $this->sent);
    }

    public function testEntryWrittenLateIsNotMissed(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        Check::run();
        // its time is before the run, it was stored after it
        $this->refusedCall(10, 'key_off');
        $this->later(60);

        $this->assertSame(1, Check::run());
    }

    public function testCallsFromBeforeTheRuleAreNotNews(): void
    {
        $this->refusedCall(50, 'key_off');
        $this->change(50, [['field' => 'is_active', 'old' => true, 'new' => false]]);
        $this->rule(Conditions::STOPPED_CALLED, [], 10);
        $this->rule(Conditions::CHANGED, [], 10);

        $this->assertSame(0, Check::run());
    }

    public function testRuleForOneKey(): void
    {
        $this->rule(Conditions::STOPPED_CALLED, ['app_id' => 5]);
        $this->refusedCall(20, 'key_off');
        $this->assertSame(0, Check::run());

        $this->refusedCall(20, 'key_off', ['app_id' => 5]);
        $this->assertSame(1, Check::run());
        $this->assertStringContainsString('"Night batch"', $this->texts()[0]);
    }

    public function testManyKeysGoIntoOneMessage(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        for ($id = 100; $id < 115; $id++) {
            $this->refusedCall(20, 'old_key', ['app_id' => $id, 'caller' => "Key $id"]);
        }

        $this->assertSame(1, Check::run());
        $this->assertStringStartsWith('15 keys that were stopped or replaced are still used', $this->texts()[0]);
        $this->assertStringEndsWith('and 5 more', $this->texts()[0]);
        $this->assertCount(1, $this->sent);
    }

    // ---- a working key is refused repeatedly

    public function testRefusedRepeatedly(): void
    {
        $this->rule(Conditions::REFUSED);
        $this->refusedCall(500, 'not_allowed', [], 2);
        $this->refusedCall(20, 'not_allowed', [], 2);
        $this->refusedCall(20, 'key_off', [], 9);
        $this->assertSame(0, Check::run(), 'four are not enough');

        $this->refusedCall(10, 'not_allowed');
        $this->assertSame(1, Check::run());
        $this->assertSame('The key "Claims dashboard" is refused repeatedly' . "\n"
            . '"Claims dashboard": 5 calls refused within 10 minutes, the last GET claims/members at 2026-12-25 20:00 UTC: its role does not allow it.', $this->texts()[0]);
    }

    public function testCallsSpreadOverMoreThanTheWindow(): void
    {
        $this->rule(Conditions::REFUSED);
        foreach ([10, 200, 400, 610, 800] as $ago) {
            $this->refusedCall($ago, 'not_allowed');
        }
        $this->assertSame(0, Check::run());
    }

    public function testCountAndMinutesOfTheRule(): void
    {
        $this->rule(Conditions::REFUSED, ['count' => 2, 'minutes' => 1]);
        $this->refusedCall(70, 'no_role');
        $this->refusedCall(10, 'no_role');
        $this->assertSame(0, Check::run());
        $this->refusedCall(5, 'no_role');
        $this->later(5);
        $this->assertSame(1, Check::run());
        $this->assertStringContainsString('2 calls refused within 1 minute,', $this->texts()[0]);
        $this->assertStringContainsString('it has no role', $this->texts()[0]);
    }

    public function testKeyOfTheAdminInterfaceIsLeftOut(): void
    {
        $this->rule(Conditions::REFUSED);
        $this->refusedCall(20, 'not_allowed', ['app_id' => 1], 9);
        $this->refusedCall(20, 'unknown_key', ['app_id' => null], 9);

        $this->assertSame(0, Check::run());
    }

    // ---- an API fails

    public function testFailingApi(): void
    {
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, [], 4);
        $this->failedCall(20, ['status_code' => 503]);

        $this->assertSame(1, Check::run());
        $this->assertSame('The API "Claims" is failing' . "\n"
            . 'Claims: 5 calls failed within 10 minutes and none was answered, the last GET claims/members at 2026-12-25 20:00 UTC with status 503.', $this->texts()[0]);
        $this->assertSame('Claims', json_decode(AlertLog::query()->sole()->payload_sent, true)['service']);
    }

    public function testApiThatAnswersIsNotFailing(): void
    {
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, [], 9);
        $this->call(300, []);
        $this->assertSame(0, Check::run());

        // no answer for ten minutes and still failing
        $this->later(310);
        $this->assertSame(1, Check::run());
    }

    public function testCallsWithAMistakeAreNotAFailingApi(): void
    {
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, ['status_code' => 404], 9);
        $this->failedCall(30, ['status_code' => 400], 9);
        $this->failedCall(30, [], 4);
        $this->assertSame(0, Check::run());

        $this->failedCall(20);
        $this->assertSame(1, Check::run());
        $this->assertStringContainsString('5 calls failed', $this->texts()[0]);
    }

    public function testNamesThatAreNoApiAreLeftOut(): void
    {
        $this->rule(Conditions::FAILING);
        $this->failedCall(30, ['service_name' => 'nothing-here'], 9);

        $this->assertSame(0, Check::run());
    }

    public function testRuleForOneApi(): void
    {
        $this->rule(Conditions::FAILING, ['service_id' => 11]);
        $this->failedCall(30, [], 9);
        $this->assertSame(0, Check::run());
        $this->failedCall(1, ['service_name' => 'lending'], 9);
        $this->assertSame(1, Check::run());
    }

    // ---- a key is changed

    public function testChangesOfAKey(): void
    {
        $this->rule(Conditions::CHANGED);
        $off = [['field' => 'is_active', 'old' => true, 'new' => false]];
        $on = [['field' => 'is_active', 'old' => false, 'new' => true]];
        foreach ([[$off, 'stopped'], [$on, 'started'], [$off, 'stopped'], [[['field' => 'api_key', 'secret' => true]], 'replaced']] as [$changes, $word]) {
            $this->receiver();
            $this->change(5, $changes);
            $this->assertSame(1, Check::run(), $word);
            $this->assertSame("The key \"Claims dashboard\" was $word\n\"Claims dashboard\" was $word by Test Admin at "
                . Carbon::now()->subSeconds(5)->format('Y-m-d H:i') . ' UTC.' . ($word === 'replaced' ? ' The old key does not work any more.' : ''), $this->texts()[0]);
            $this->assertSame(0, Check::run());
            $this->later(60);
        }

        $this->change(5, [], ['action' => 'deleted']);
        Check::run();
        $this->assertStringContainsString('was deleted', $this->texts()[1]);
    }

    public function testOtherChangesAreNoNews(): void
    {
        $this->rule(Conditions::CHANGED);
        $this->change(5, [['field' => 'description', 'old' => 'a', 'new' => 'b']]);
        $this->change(5, [['field' => 'is_active', 'old' => null, 'new' => true], ['field' => 'api_key', 'secret' => true]], ['action' => 'created']);
        $this->change(5, [['field' => 'is_active', 'old' => true, 'new' => false]], ['record_type' => 'role']);

        $this->assertSame(0, Check::run());
    }

    // ---- the run itself

    public function testSwitchedOffRulesAndPackage(): void
    {
        $rule = $this->rule(Conditions::STOPPED_CALLED);
        $rule->update(['is_active' => false]);
        $this->refusedCall(20, 'key_off');
        $this->assertFalse(Check::isDue());
        $this->assertSame('2026-12-25 20:00:30', State::checkedAt(), 'the time goes on without rules');

        $rule->update(['is_active' => true]);
        $this->assertTrue(Check::isDue());
        $this->app['config']->set('alerts.enabled', false);
        $this->assertFalse(Check::isDue());
        $this->assertNull(Check::run());
        $this->assertCount(0, $this->sent);
    }

    public function testOneRunAtATime(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off');
        $now = Carbon::now()->getTimestamp();
        $this->assertNotNull(State::begin($now), 'another server is at work');
        $this->assertNull(Check::run());

        $this->later(301);
        $this->assertSame(1, Check::run(), 'it did not finish: the next run takes over from where it began');
    }

    public function testFailedDeliveryIsNotedOnTheChannel(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->receiver(new Response(500, [], '<html>A long page</html>'));
        $this->refusedCall(20, 'key_off');
        Check::run();

        $channel = AlertChannel::query()->sole();
        $this->assertFalse($channel->last_ok);
        $this->assertSame('The receiver has a problem of its own (HTTP 500). Try again later.', $channel->last_error);
        $this->assertSame($channel->last_error, AlertLog::query()->sole()->error_message);
        $this->assertNull($channel->last_test_at);
    }

    public function testWhatCouldNotBeDeliveredIsToldLater(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->rule(Conditions::CHANGED);
        // the first rule meets a receiver that is down twice
        $this->receiver(new Response(503), new Response(200), new Response(503), new Response(200));
        $this->refusedCall(20, 'key_off');
        $this->change(20, [['field' => 'is_active', 'old' => true, 'new' => false]]);
        $this->assertSame(1, Check::run(), 'the other rule is not held up');

        $this->later(60);
        $this->assertSame(0, Check::run(), 'second try');
        $this->later(60);
        Check::run();
        $this->assertCount(3, $this->sent, 'the third try waits two minutes');
        $this->later(60);
        $this->assertSame(1, Check::run());
        $this->assertStringContainsString('"Claims dashboard" (stopped): 1 call refused', $this->texts()[3]);

        $this->later(60);
        Check::run();
        $this->assertCount(4, $this->sent);
    }

    public function testNextTryComesAtOnceWhenTheChannelIsChanged(): void
    {
        $rule = $this->rule(Conditions::STOPPED_CALLED);
        $this->receiver(...array_fill(0, 6, new Response(404)), ...[new Response(200)]);
        $this->refusedCall(20, 'key_off');
        for ($i = 0; $i < 6; $i++) {
            Check::run();
            $this->later(60 * 2 ** $i);
        }
        $this->assertCount(6, $this->sent);
        $this->later(-60 * 30);
        $this->assertSame(0, Check::run());
        $this->assertCount(6, $this->sent, 'not yet');

        State::retryNow([(int) $rule->id]);
        $this->assertSame(1, Check::run());
    }

    public function testARuleThatCannotBeCheckedDoesNotHoldUpTheTime(): void
    {
        $this->rule(Conditions::CHANGED);
        $this->rule(Conditions::STOPPED_CALLED);
        $broken = true;
        DB::listen(function ($query) use (&$broken) {
            if ($broken && str_contains($query->sql, 'record_type')) {
                throw new \RuntimeException('not readable');
            }
        });
        $this->refusedCall(20, 'key_off');
        $broken = false;
        $this->change(20, [['field' => 'is_active', 'old' => true, 'new' => false]]);
        $broken = true;
        $this->assertSame(1, Check::run());
        $this->assertSame('2026-12-25 20:00:30', State::checkedAt());

        $broken = false;
        $this->later(600);
        $this->assertSame(1, Check::run(), 'told when it can be read again');
        $this->assertStringContainsString('was stopped', $this->texts()[1]);
    }

    public function testClaimIsKeptWhileARunGoesOn(): void
    {
        $now = Carbon::now()->getTimestamp();
        State::begin($now);
        State::stillBusy($now + 290);
        $this->assertNull(State::begin($now + 400));
        $this->assertNotNull(State::begin($now + 600));
    }

    public function testRuleTemplate(): void
    {
        $this->rule(Conditions::STOPPED_CALLED)->update(['template' => ['message' => '{{severity}}: {{event}}, {{entity}}']]);
        $this->refusedCall(20, 'key_off');
        Check::run();

        $this->assertSame(['warning: Stopped or replaced key used, Claims dashboard'], $this->texts());
    }

    public function testWithoutTheLogsNothingIsChecked(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        Schema::drop('agent_activity_ledger');
        $this->assertSame(0, Check::run());
        $this->assertSame([Conditions::CHANGED, Conditions::SERVER], Conditions::available());

        Schema::drop('alert_state');
        $this->assertFalse(Check::isDue());
        $this->assertNull(Check::run());
    }

    public function testTextTypedByACallerIsLeftOut(): void
    {
        $this->rule(Conditions::STOPPED_CALLED);
        $this->refusedCall(20, 'key_off', ['service_name' => 'come to example.org', 'table_name' => '4111111111111111']);
        $this->refusedCall(19, 'key_off', ['app_id' => 5, 'table_name' => '4111111111111111']);
        Check::run();

        $this->assertStringContainsString('the last GET an unknown API at', $this->texts()[0]);
        $this->assertStringContainsString('the last GET claims at', $this->texts()[0]);
        $this->assertStringNotContainsString('4111', $this->texts()[0]);
    }

    public function testMigrationsCanRunAgain(): void
    {
        foreach (glob(dirname(__DIR__) . '/database/migrations/*.php') as $file) {
            (require $file)->up();
        }
        $this->assertTrue(Schema::hasColumns('alert_channels', ['last_test_at', 'last_ok', 'last_error']));
        $second = require dirname(__DIR__) . '/database/migrations/2026_12_26_000001_add_conditions_to_df_alerts.php';
        $second->down();
        $this->assertFalse(Schema::hasTable('alert_state'));
        $this->assertFalse(Schema::hasColumn('alert_channels', 'last_ok'));
        $second->up();
        $this->assertTrue(State::exists());
    }

    /** Set DF_ALERTS_TEST_ROWS to a large number to measure. */
    public function testManyRows(): void
    {
        $count = (int) (getenv('DF_ALERTS_TEST_ROWS') ?: 2000);
        foreach (Conditions::names() as $name) {
            $this->rule($name);
        }
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $refused = $i % 5 === 0;
            $rows[] = ['app_id' => 100 + $i % 40, 'service_name' => $i % 7 ? 'claims' : 'lending', 'table_name' => 'members', 'verb' => 'GET',
                'status_code' => $refused ? 403 : ($i % 7 ? 200 : 500), 'outcome' => $refused ? 'refused' : ($i % 7 ? 'ok' : 'failed'),
                'reason' => $refused ? ($i % 2 ? 'key_off' : 'not_allowed') : null,
                'occurred_at' => Carbon::now()->subSeconds((int) (600 * ($count - $i) / $count))->format('Y-m-d H:i:s'), 'console' => false];
            if (count($rows) === 200 || $i === $count - 1) {
                DB::table('agent_activity_ledger')->insert($rows);
                $rows = [];
            }
        }
        $times = [];
        for ($run = 0; $run < 3; $run++) {
            $start = microtime(true);
            $sent = Check::run();
            $times[] = (int) round((microtime(true) - $start) * 1000);
            $this->assertSame($run ? 0 : 3, $sent);
        }
        if (getenv('DF_ALERTS_TEST_ROWS')) {
            fwrite(STDERR, "\n$count rows in 10 minutes, ms per run: " . implode(', ', $times) . "\n");
        }
    }
}
