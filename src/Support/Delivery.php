<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use Illuminate\Support\Facades\Log;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends a message to a channel and says in one plain sentence what went wrong.
 * The sentence never holds the channel's address or the page it answered with.
 */
final class Delivery
{
    public const NO_URL = 'This channel has no webhook URL.';
    public const NO_ROUTING_KEY = 'PagerDuty needs the integration key of the service. Add it to the channel.';

    /** Where Events API v2 takes events. */
    public const PAGERDUTY_URL = 'https://events.pagerduty.com/v2/enqueue';

    private const RECEIVERS = ['slack' => 'Slack', 'teams' => 'Microsoft Teams', 'pagerduty' => 'PagerDuty'];

    /** What Slack answers with, by its error string. */
    private const SLACK = [
        'channel_is_archived'               => 'The Slack channel is archived.',
        'channel_not_found'                 => 'Slack does not find the channel any more.',
        'action_prohibited'                 => 'An administrator of the Slack workspace does not allow this.',
        'posting_to_general_channel_denied' => 'Slack does not allow this webhook to post to the general channel.',
        'no_active_hooks'                   => 'The webhook is switched off in Slack.',
        'no_service'                        => 'The webhook is switched off or removed in Slack.',
        'team_disabled'                     => 'The Slack workspace is not active any more.',
    ];

    private function __construct(
        public readonly bool $ok,
        public readonly ?int $code = null,
        public readonly ?string $error = null,
        /** also true when only some of the recipients were refused */
        public readonly bool $arrived = false,
    ) {
    }

    /** Sends a test to a stored channel and notes on it how that went. */
    public static function test(AlertChannel $channel, Message $message): self
    {
        $result = self::send((string) $channel->type, $channel->config ?? [], $message);
        $result->noteOn($channel, true);

        return $result;
    }

    /**
     * One result for messages that went to different addresses of a channel.
     *
     * @param self[] $results at least one
     */
    public static function together(array $results): self
    {
        if (count($results) === 1) {
            return reset($results);
        }
        $errors = array_unique(array_filter(array_map(fn (self $r) => $r->error, $results)));

        return new self(
            !array_filter($results, fn (self $r) => !$r->ok),
            end($results)->code,
            $errors ? implode(' ', $errors) : null,
            !array_filter($results, fn (self $r) => !$r->arrived)
        );
    }

    public static function send(string $type, array $config, Message $message): self
    {
        try {
            if ($type === 'email') {
                $refused = Mail::send($config, $message->title, $message->plain);

                return new self(!$refused, null, $refused
                    ? 'Sent, but the mail server did not accept ' . implode(', ', $refused) . '.' : null, true);
            }
            $url = self::url($type, $config);
            if ($url === null) {
                return new self(false, null, self::NO_URL);
            }
            if (self::needsRoutingKey($type, $config, $url)) {
                return new self(false, null, self::NO_ROUTING_KEY);
            }

            return self::answered(ChannelWebhook::post($url, $message->payload($type, $config)), $type);
        } catch (RequestException $e) {
            $response = $e->getResponse();

            return $response
                ? self::answered($response, $type)
                : new self(false, null, 'The message could not be sent.');
        } catch (ConnectException $e) {
            return new self(false, null, self::unreachable((int) ($e->getHandlerContext()['errno'] ?? 0)));
        } catch (\RuntimeException $e) {
            // ChannelWebhook and Mail speak in sentences of their own.
            if (get_class($e) === \RuntimeException::class) {
                return new self(false, null, $e->getMessage());
            }
            Log::warning('[df-alerts] delivery failed: ' . get_class($e));
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] delivery failed: ' . get_class($e));
        }

        return new self(false, null, 'The message could not be sent.');
    }

    /** Whether the channel has an address at all; without one nothing is tried. */
    public static function hasAddress(string $type, array $config): bool
    {
        return $type === 'email' ? !empty($config['recipients']) : self::url($type, $config) !== null;
    }

    private static function url(string $type, array $config): mixed
    {
        $url = $config['url'] ?? null;
        if (empty($url)) {
            return $type === 'pagerduty' && !empty($config['routing_key']) ? self::PAGERDUTY_URL : null;
        }

        return $url;
    }

    private static function needsRoutingKey(string $type, array $config, mixed $url): bool
    {
        return $type === 'pagerduty' && empty($config['routing_key']) && is_string($url)
            && preg_match('~^https?://[^/]*pagerduty\.com/v2/enqueue~i', trim($url)) === 1;
    }

    private static function answered(ResponseInterface $response, string $type): self
    {
        $code = $response->getStatusCode();
        $who = self::RECEIVERS[$type] ?? 'The receiver';
        $body = $response->getBody()->read(2000);
        if ($code >= 200 && $code < 300) {
            // Teams may answer 200 and say in the text that it did not post the message.
            if ($type === 'teams' && stripos($body, 'delivery failed') !== false) {
                preg_match('/returned HTTP error (\d{3})/i', $body, $m);
                return new self(false, $code, self::sentence((int) ($m[1] ?? 0), $who));
            }

            return new self(true, $code, null, true);
        }
        $known = $type === 'slack' ? self::SLACK[trim($body)] ?? null : null;

        return new self(false, $code, $known ?? self::sentence($code, $who));
    }

    private static function sentence(int $code, string $who): string
    {
        $suffix = $code ? " (HTTP $code)" : '';

        return match (true) {
            $code === 429               => "$who is getting too many messages at the moment$suffix.",
            $code === 401, $code === 403 => "$who does not accept this address or its key$suffix.",
            $code === 404, $code === 410 => "$who does not know this address$suffix. Copy it again.",
            $code >= 300 && $code < 400 => "The address leads to another one$suffix. Use the final address.",
            $code >= 500                => "$who has a problem of its own$suffix. Try again later.",
            default                     => "$who did not accept the message$suffix.",
        };
    }

    private static function unreachable(int $errno): string
    {
        return match ($errno) {
            6          => 'The host of the address was not found.',
            7          => 'The host of the address refused the connection.',
            28         => 'The address did not answer within ' . ChannelWebhook::TIMEOUT . ' seconds.',
            35, 51, 60 => 'No secure connection: the certificate of the address was not accepted.',
            default    => 'The address could not be reached.',
        };
    }

    /** Keeps on the channel how its last delivery went. */
    public function noteOn(AlertChannel $channel, bool $test = false): void
    {
        // The columns arrive with this package's migrations.
        if (!array_key_exists('last_ok', $channel->getAttributes())) {
            return;
        }
        try {
            $values = ['last_ok' => $this->ok, 'last_error' => $this->ok ? null : mb_substr((string) $this->error, 0, 300)];
            $now = State::text(time());
            if ($test) {
                $values['last_test_at'] = $now;
            }
            if (array_key_exists('failing_since', $channel->getAttributes())) {
                $values += $this->arrived
                    ? ['last_delivered_at' => $now, 'failing_since' => null]
                    : ['last_failed_at' => $now, 'failing_since' => $channel->failing_since ?? $now, 'last_delivered_at' => $channel->last_delivered_at ?? ChannelState::deliveredBefore($channel)];
                $values['last_server'] = $channel->type === 'email' ? Mail::route((array) $channel->config) : null;
            }
            $channel->timestamps = false;
            $channel->fill($values)->save();
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] channel result not stored: ' . get_class($e));
        } finally {
            $channel->timestamps = true;
        }
    }
}
