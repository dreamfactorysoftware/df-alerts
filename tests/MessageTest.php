<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Handlers\AlertEventHandler;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use DreamFactory\Core\Alerts\Support\Delivery;
use DreamFactory\Core\Alerts\Support\Message;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;

/** One alert in the format of each kind of channel, and what is said when a receiver does not take it. */
class MessageTest extends TestCase
{
    use LogFixtures;

    private const MARKED = ":rotating_light: *df-alerts* — Role *modified*: `Claims_team` (id 4) · active\n*Access (1):*\n"
        . "• GET → `claims/_table/*`\n_by admin@example.org · 2026-12-25 20:00:00 UTC_";

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootHarness(['app' => ['url' => 'https://api.example.org/x']], [], true);
        $this->receiver();
    }

    protected function tearDown(): void
    {
        ChannelWebhook::$handler = null;
        parent::tearDown();
    }

    public function testSlackAndWebhookGetTheTextAsBefore(): void
    {
        foreach (['slack', 'webhook', 'something'] as $type) {
            $this->assertSame(['text' => self::MARKED], Message::marked('Role edited', self::MARKED)->payload($type));
        }
    }

    public function testSlackTextIsEscaped(): void
    {
        $message = Message::plain('The key "<!channel> & co" was stopped', ['a > b']);

        $this->assertSame(['text' => "The key \"&lt;!channel&gt; &amp; co\" was stopped\na &gt; b"], $message->payload('slack'));
        $this->assertSame(['text' => "The key \"<!channel> & co\" was stopped\na > b"], $message->payload('webhook'));
    }

    /** learn.microsoft.com: Create & Send Actionable Messages, "Send Adaptive Cards" */
    public function testTeamsGetsAnAdaptiveCard(): void
    {
        $payload = Message::marked('Role edited: Claims_team', self::MARKED)->payload('teams');

        $this->assertSame(['type', 'attachments'], array_keys($payload));
        $this->assertSame('message', $payload['type']);
        $this->assertCount(1, $payload['attachments']);
        $attachment = $payload['attachments'][0];
        $this->assertSame('application/vnd.microsoft.card.adaptive', $attachment['contentType']);
        $this->assertNull($attachment['contentUrl']);
        $card = $attachment['content'];
        $this->assertSame(['http://adaptivecards.io/schemas/adaptive-card.json', 'AdaptiveCard', '1.2'], [$card['$schema'], $card['type'], $card['version']]);
        foreach ($card['body'] as $block) {
            $this->assertSame('RichTextBlock', $block['type']);
            $this->assertSame('TextRun', $block['inlines'][0]['type']);
            $this->assertSame('TextBlock', $block['fallback']['type']);
            $this->assertSame($block['inlines'][0]['text'], $block['fallback']['text']);
        }
        $this->assertSame([
            'Role edited: Claims_team',
            'df-alerts — Role modified: Claims_team (id 4) · active',
            'Access (1):',
            '• GET → claims/_table/*',
            'by admin@example.org · 2026-12-25 20:00:00 UTC',
        ], array_map(fn ($b) => $b['inlines'][0]['text'], $card['body']));
    }

    public function testTeamsCardStaysBelowTheSizeLimit(): void
    {
        $lines = array_fill(0, 500, str_repeat('ä', 300));

        $this->assertLessThan(28 * 1024, strlen(json_encode(Message::plain('Long', $lines)->payload('teams'), JSON_UNESCAPED_UNICODE)));
    }

    /** docs.pagerduty.com: Send an Alert Event (Events API v2) */
    public function testPagerDutyGetsATriggerEvent(): void
    {
        $key = str_repeat('a1', 16);
        $message = Message::plain('The API "claims" is failing', ['claims: 5 calls failed'], 'critical', 'df-alerts:3:x');

        $this->assertSame([
            'routing_key'  => $key,
            'event_action' => 'trigger',
            'payload'      => [
                'summary'        => 'The API "claims" is failing',
                'source'         => 'api.example.org',
                'severity'       => 'critical',
                'custom_details' => ['message' => "The API \"claims\" is failing\nclaims: 5 calls failed"],
            ],
            'dedup_key'    => 'df-alerts:3:x',
        ], $message->payload('pagerduty', ['routing_key' => $key]));
        $odd = Message::plain(str_repeat('x', 3000), [], 'odd')->payload('pagerduty', ['routing_key' => $key]);
        $this->assertSame('info', $odd['payload']['severity'], 'critical, error, warning and info are allowed');
        $this->assertLessThanOrEqual(1024, mb_strlen($odd['payload']['summary']));
        // an address of another integration takes the text it always got
        $this->assertSame(['text' => $message->plain], $message->payload('pagerduty', ['url' => 'https://events.pagerduty.com/integration/x/enqueue']));
    }

    public function testPagerDutyWithoutAnIntegrationKeyIsNotTried(): void
    {
        $result = Delivery::send('pagerduty', ['url' => Delivery::PAGERDUTY_URL], Message::plain('x', []));

        $this->assertSame([false, Delivery::NO_ROUTING_KEY], [$result->ok, $result->error]);
        $this->assertCount(0, $this->sent);
    }

    public function testAnEventGoesToEachChannelInItsFormat(): void
    {
        foreach (['slack', 'teams', 'pagerduty'] as $type) {
            $channel = $this->channel($type, $type === 'pagerduty' ? ['routing_key' => str_repeat('b', 32)] : []);
            AlertRule::create(['name' => $type, 'event_pattern' => 'system.agent.*', 'channel_id' => $channel->id, 'severity' => 'warning', 'rate_limit_seconds' => 0, 'is_active' => true]);
        }
        AlertEventHandler::fire('system.agent.created', ':robot_face: Agent *created*: `Loans`');

        $this->assertCount(3, $this->sent);
        $this->assertSame(['text' => ':robot_face: Agent *created*: `Loans`'], $this->payload(0));
        $this->assertSame('Agent created: Loans', $this->payload(1)['attachments'][0]['content']['body'][0]['inlines'][0]['text']);
        $this->assertSame('Agent created: Loans', $this->payload(2)['payload']['summary']);
        $this->assertSame('warning', $this->payload(2)['payload']['severity']);
        $this->assertSame(['sent', 'sent', 'sent'], AlertLog::orderBy('id')->pluck('status')->all());
    }

    #[DataProvider('answers')]
    public function testWhatIsSaidAboutAnAnswer(string $type, int $code, string $body, bool $ok, ?string $error): void
    {
        $this->receiver(new Response($code, [], $body));
        $result = Delivery::send($type, ['url' => 'https://93.184.216.34/services/SECRET'], Message::plain('x', []));

        $this->assertSame([$ok, $code, $error], [$result->ok, $result->code, $result->error]);
    }

    public static function answers(): array
    {
        return [
            'slack'           => ['slack', 200, 'ok', true, null],
            'slack archived'  => ['slack', 410, 'channel_is_archived', false, 'The Slack channel is archived.'],
            'slack unknown'   => ['slack', 404, 'no_team', false, 'Slack does not know this address (HTTP 404). Copy it again.'],
            'workflow'        => ['teams', 202, '', true, null],
            'connector'       => ['teams', 200, '1', true, null],
            'connector limit' => ['teams', 200, 'Webhook message delivery failed with error: Microsoft Teams endpoint returned HTTP error 429 with ContextId', false,
                'Microsoft Teams is getting too many messages at the moment (HTTP 429).'],
            'pagerduty'       => ['pagerduty', 202, '{"status":"success"}', true, null],
            'pagerduty wrong' => ['pagerduty', 400, '{"status":"invalid event"}', false, 'PagerDuty did not accept the message (HTTP 400).'],
            'redirect'        => ['webhook', 302, '', false, 'The address leads to another one (HTTP 302). Use the final address.'],
            'refused'         => ['webhook', 403, '<html>', false, 'The receiver does not accept this address or its key (HTTP 403).'],
        ];
    }

    public function testNoAnswer(): void
    {
        $request = new Request('POST', 'https://93.184.216.34/services/SECRET');
        foreach ([28 => 'The address did not answer within 5 seconds.', 7 => 'The host of the address refused the connection.',
                  60 => 'No secure connection: the certificate of the address was not accepted.', 99 => 'The address could not be reached.'] as $errno => $sentence) {
            $this->receiver(new ConnectException('cURL error for https://93.184.216.34/services/SECRET', $request, null, ['errno' => $errno]));
            $this->assertSame($sentence, Delivery::send('slack', ['url' => 'https://93.184.216.34/services/SECRET'], Message::plain('x', []))->error);
        }
    }
}
