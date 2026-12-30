<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\System\Components\SsrfValidator;
use DreamFactory\Core\Utility\OutboundAddress;
use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * Sends alert messages to a channel's webhook URL.
 *
 * A URL is checked when a channel is saved and again before every delivery:
 *   - it must be a full http or https URL without a user name or password;
 *   - its host must resolve to a public address, or be listed by the operator
 *     in DF_OUTBOUND_ALLOWED_HOSTS, the remote URL setting DreamFactory also
 *     uses for imports and other outbound requests. A public IPv6 address is
 *     a global unicast address (2000::/3); one that carries an IPv4 address
 *     (IPv4-mapped, IPv4-compatible or NAT64 64:ff9b::/96) is judged by that
 *     IPv4 address.
 * The URL set in DF_ALERTS_WEBHOOK_URL is always accepted as configured.
 * Deliveries go to the address that was checked and do not follow redirects.
 */
class ChannelWebhook
{
    const NOT_A_URL = 'The channel URL must be a full http or https URL.';

    const HAS_CREDENTIALS = 'The channel URL must not contain a user name or password.';

    const NOT_RESOLVED = 'The channel URL host does not resolve to an address.';

    const NOT_PUBLIC = 'The channel URL host resolves to a private or reserved address. '
        . 'An operator can allow it by adding the host to DF_OUTBOUND_ALLOWED_HOSTS.';

    /** Seconds a receiver has to answer. */
    const TIMEOUT = 5;

    /** Guzzle handler for deliveries, null for the default one (tests set it). */
    public static mixed $handler = null;

    /** Reason the URL may not be used for a channel, or null when it may. */
    public static function rejection(mixed $url): ?string
    {
        return is_string($url) ? static::inspect($url)['error'] : self::NOT_A_URL;
    }

    /**
     * POST a JSON payload to the URL.
     *
     * @throws \RuntimeException when the URL may not be used; no request is sent
     * @throws \GuzzleHttp\Exception\GuzzleException
     */
    public static function post(mixed $url, array $payload): ResponseInterface
    {
        $options = static::requestOptions($url);

        return (new Client(['timeout' => self::TIMEOUT] + (static::$handler ? ['handler' => static::$handler] : [])))
            ->post(trim($url), $options + ['json' => $payload]);
    }

    /**
     * Guzzle options for a delivery to the URL.
     *
     * @return array<string, mixed>
     * @throws \RuntimeException when the URL may not be used
     */
    public static function requestOptions(mixed $url): array
    {
        if (!is_string($url)) {
            throw new \RuntimeException(self::NOT_A_URL);
        }
        $result = static::inspect($url);
        if ($result['error'] !== null) {
            throw new \RuntimeException($result['error']);
        }

        return ['allow_redirects' => false] + $result['options'];
    }

    /** @return array{error: ?string, options: array<string, mixed>} */
    protected static function inspect(string $url): array
    {
        $url = trim($url);
        $configured = trim((string) config('alerts.webhook_url'));
        if ($url !== '' && $url === $configured) {
            return ['error' => null, 'options' => []];
        }

        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if ($parts === false || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])
            || preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url)) {
            return ['error' => self::NOT_A_URL, 'options' => []];
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return ['error' => self::HAS_CREDENTIALS, 'options' => []];
        }

        try {
            $address = OutboundAddress::resolve($url);
        } catch (\Exception $e) {
            $reason = method_exists($e, 'getReason') ? $e->getReason() : null;

            return ['error' => match ($reason) {
                'url'     => self::NOT_A_URL,
                'resolve' => self::NOT_RESOLVED,
                default   => self::NOT_PUBLIC,
            }, 'options' => []];
        }

        $host = OutboundAddress::hostOf($url);
        if (!static::isPublicAddress($address) && !OutboundAddress::isListed($host, $address)) {
            return ['error' => self::NOT_PUBLIC, 'options' => []];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return ['error' => null, 'options' => []];
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

        return ['error' => null, 'options' => ['curl' => [CURLOPT_RESOLVE => ["{$host}:{$port}:{$address}"]]]];
    }

    /**
     * True for an address on the public internet: outside the ranges the remote URL settings refuse and outside
     * every private, reserved or other non-global range. An IPv6 address must also be a global unicast address
     * (2000::/3). An IPv6 address that carries an IPv4 address is judged by that IPv4 address.
     */
    protected static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        $packed = inet_pton($address);
        if (strlen($packed) === 16) {
            $mapped = str_repeat("\0", 10) . "\xff\xff";
            $compatible = str_repeat("\0", 12);
            $nat64 = "\x00\x64\xff\x9b" . str_repeat("\0", 8);
            if (in_array(substr($packed, 0, 12), [$mapped, $compatible, $nat64], true)) {
                return static::isPublicAddress(inet_ntop(substr($packed, 12)));
            }
            if ((ord($packed[0]) & 0xE0) !== 0x20) {
                return false;
            }
        }

        return !SsrfValidator::isPrivateOrReservedIp($address)
            && filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE | FILTER_FLAG_GLOBAL_RANGE
            ) !== false;
    }
}
