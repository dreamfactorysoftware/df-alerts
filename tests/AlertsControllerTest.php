<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Http\Controllers\AlertsController;
use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use Illuminate\Http\Request;

/**
 * Channel URLs are checked when a channel is saved, when it is tested and
 * before each delivery, whichever way the channel row was written.
 */
class AlertsControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness([], [], true);
    }

    private static function json(string $method, string $uri, array $body): Request
    {
        return Request::create($uri, $method, [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    }

    public function testChannelWithAPublicUrlIsSaved(): void
    {
        $response = (new AlertsController())->storeChannel(self::json('POST', '/_internal/alerts/channels', [
            'name' => 'Ops', 'type' => 'slack', 'url' => 'https://93.184.216.34/services/T000/B000/XXXX',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $channel = AlertChannel::find(json_decode($response->getContent(), true)['id']);
        $this->assertSame('https://93.184.216.34/services/T000/B000/XXXX', $channel->config['url']);
    }

    public function testChannelWithoutAUrlIsSaved(): void
    {
        $response = (new AlertsController())->storeChannel(self::json('POST', '/_internal/alerts/channels', [
            'name' => 'Later', 'type' => 'webhook',
        ]));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(1, AlertChannel::count());
    }

    public function testChannelWithAPrivateUrlIsRefused(): void
    {
        $response = (new AlertsController())->storeChannel(self::json('POST', '/_internal/alerts/channels', [
            'name' => 'Internal', 'type' => 'webhook', 'url' => 'http://127.0.0.1:9/marker',
        ]));

        $this->assertSame(400, $response->getStatusCode());
        $body = json_decode($response->getContent(), true);
        $this->assertSame(400, $body['error']['code']);
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, $body['error']['message']);
        $this->assertSame(0, AlertChannel::count());
    }

    public function testChannelWithAListedPrivateHostIsSaved(): void
    {
        $this->bootHarness(['df' => ['outbound_allowed_hosts' => '127.0.0.1']], [], true);

        $response = (new AlertsController())->storeChannel(self::json('POST', '/_internal/alerts/channels', [
            'name' => 'Internal', 'type' => 'webhook', 'url' => 'http://127.0.0.1:9/marker',
        ]));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testTestingAChannelWithAPrivateUrlReportsTheRule(): void
    {
        // A stored channel whose URL is not accepted, e.g. a row written outside this API.
        $channel = AlertChannel::create(['name' => 'Old', 'type' => 'webhook', 'config' => ['url' => 'http://127.0.0.1:9/marker'], 'is_active' => true]);

        $response = (new AlertsController())->testChannel(self::json('POST', "/_internal/alerts/channels/{$channel->id}/test", []), $channel->id);

        $this->assertSame(['status' => 'failed', 'message' => ChannelWebhook::NOT_PUBLIC], array_diff_key(json_decode($response->getContent(), true), ['channel' => 1]));
    }

    public function testStoredUrlThatIsNotAStringIsReportedAsNotAUrl(): void
    {
        $channel = AlertChannel::create(['name' => 'Odd', 'type' => 'webhook', 'config' => ['url' => ['https://93.184.216.34/hook']], 'is_active' => true]);
        $rule = AlertRule::create(['name' => 'Agents', 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id, 'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);
        $controller = new AlertsController();

        $listed = json_decode($controller->channels()->getContent(), true)['resource'];
        $this->assertSame('not configured', $listed[0]['target']);

        $tested = $controller->testChannel(self::json('POST', "/_internal/alerts/channels/{$channel->id}/test", []), $channel->id);
        $this->assertSame(['status' => 'failed', 'message' => ChannelWebhook::NOT_A_URL], array_diff_key(json_decode($tested->getContent(), true), ['channel' => 1]));

        AlertEventHandler::fire('system.agent.check', 'marker');
        $log = AlertLog::where('rule_id', $rule->id)->sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame(ChannelWebhook::NOT_A_URL, $log->error_message);
    }

    public function testDeliveryToAPrivateUrlIsLoggedAsFailed(): void
    {
        $channel = AlertChannel::create(['name' => 'Old', 'type' => 'webhook', 'config' => ['url' => 'http://127.0.0.1:9/marker'], 'is_active' => true]);
        $rule = AlertRule::create(['name' => 'Agents', 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id, 'severity' => 'info', 'rate_limit_seconds' => 0, 'is_active' => true]);

        AlertEventHandler::fire('system.agent.check', 'marker');

        $log = AlertLog::where('rule_id', $rule->id)->sole();
        $this->assertSame('failed', $log->status);
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, $log->error_message);
        $this->assertNull($log->response_code);
    }
}
