<?php

namespace DreamFactory\Core\Alerts\Support;

/**
 * One alert, in the format of the channel it goes to:
 *
 *   slack      {"text": ...} with Slack's markup
 *   teams      a message with an Adaptive Card, for the Workflows webhooks of Microsoft Teams
 *   pagerduty  an Events API v2 trigger, when the channel has an integration key
 *   email      a subject and plain text
 *   others     {"text": ...}
 */
final class Message
{
    private const MAX_TITLE = 200;

    /** PagerDuty: "The maximum permitted length of this property is 1024 characters." */
    private const MAX_SUMMARY = 1024;

    /** Teams takes messages of up to 28 KB; each line is sent twice (see line()). */
    private const MAX_CARD_BYTES = 9000;

    private function __construct(
        public readonly string $title,
        /** without markup */
        public readonly string $plain,
        private readonly string $slack,
        /** what is recorded in the alert log and sent to channels without a format of their own */
        public readonly string $text,
        public readonly string $severity,
        private readonly ?string $dedupKey = null,
    ) {
    }

    /**
     * From text that uses Slack's markup, as the messages about events and the templates of rules do.
     *
     * @param string|null $plain the same in plain words, for channels without markup; made from the text when left out
     */
    public static function marked(string $title, string $text, string $severity = 'info', ?string $plain = null): self
    {
        $plain ??= self::withoutMarkup($text);
        $title = self::line(trim($title, ' :')) ?: self::line(strtok($plain, "\n") ?: 'Alert');

        return new self($title, $plain, $text, $text, $severity);
    }

    /**
     * From a title and plain lines, which may hold any character.
     *
     * @param string[] $lines
     */
    public static function plain(string $title, array $lines, string $severity = 'info', ?string $dedupKey = null): self
    {
        $title = self::line($title);
        $body = implode("\n", array_map(fn ($l) => self::line($l, 1000), $lines));
        $plain = $title . ($body === '' ? '' : "\n" . $body);
        // https://docs.slack.dev/messaging/formatting-message-text: these three characters are escaped
        $slack = str_replace(['&', '<', '>'], ['&amp;', '&lt;', '&gt;'], $plain);

        return new self($title, $plain, $slack, $plain, $severity, $dedupKey);
    }

    /** The JSON to send to a channel of this type. */
    public function payload(string $type, array $config = []): array
    {
        return match (true) {
            $type === 'teams'                                      => $this->card(),
            $type === 'pagerduty' && !empty($config['routing_key']) => $this->event((string) $config['routing_key']),
            $type === 'slack'                                      => ['text' => $this->slack],
            default                                                => ['text' => $this->text],
        };
    }

    private function card(): array
    {
        $title = self::textRun($this->title, true);
        $body = [$title];
        $size = strlen($this->title);
        foreach (explode("\n", $this->plain) as $line) {
            if (trim($line) === '' || $line === $this->title) {
                continue;
            }
            $size += strlen($line) + 100;
            if ($size > self::MAX_CARD_BYTES) {
                $body[] = self::textRun('…');
                break;
            }
            $body[] = self::textRun($line);
        }

        return [
            'type'        => 'message',
            'attachments' => [[
                'contentType' => 'application/vnd.microsoft.card.adaptive',
                'contentUrl'  => null,
                'content'     => [
                    '$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json',
                    'type'    => 'AdaptiveCard',
                    'version' => '1.2',
                    'body'    => $body,
                ],
            ]],
        ];
    }

    /** A TextBlock reads Markdown, so names like _table/* go into a RichTextBlock; clients without it use the fallback. */
    private static function textRun(string $text, bool $bold = false): array
    {
        $weight = $bold ? ['weight' => 'Bolder'] : [];

        return [
            'type'     => 'RichTextBlock',
            'inlines'  => [['type' => 'TextRun', 'text' => $text] + $weight],
            'fallback' => ['type' => 'TextBlock', 'text' => $text, 'wrap' => true] + $weight,
        ];
    }

    private function event(string $routingKey): array
    {
        $severity = in_array($this->severity, ['critical', 'error', 'warning', 'info'], true) ? $this->severity : 'info';

        return [
            'routing_key'  => $routingKey,
            'event_action' => 'trigger',
            'payload'      => [
                'summary'        => mb_substr($this->title, 0, self::MAX_SUMMARY),
                'source'         => self::source(),
                'severity'       => $severity,
                'custom_details' => ['message' => $this->plain],
            ],
        ] + ($this->dedupKey === null ? [] : ['dedup_key' => mb_substr($this->dedupKey, 0, 255)]);
    }

    /** The host name of this server, as set in APP_URL. */
    private static function source(): string
    {
        return parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'DreamFactory';
    }

    /** Slack's *bold*, _italic_, `code` and :emoji: as plain text; what is between backticks stays as it is. */
    private static function withoutMarkup(string $text): string
    {
        $parts = preg_split('/`([^`\n]*)`/', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
        foreach ($parts as $i => $part) {
            if ($i % 2 === 0) {
                $part = preg_replace('/(?<![\w:]):[a-z][a-z0-9_+-]*:\s?/', '', $part) ?? $part;
                foreach (['\*', '_'] as $mark) {
                    $part = preg_replace("/(?<![\w*])$mark(?=\S)([^\n*]*?\S)$mark(?![\w*])/", '$1', $part) ?? $part;
                }
                $parts[$i] = $part;
            }
        }

        return trim(implode('', $parts));
    }

    private static function line(string $text, int $length = self::MAX_TITLE): string
    {
        $text = trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($text)) ?? '');

        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }
}
