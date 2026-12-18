<?php

namespace DreamFactory\Core\Alerts\Tests;

use DreamFactory\Core\Alerts\Support\ChannelWebhook;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Channel webhook URLs: public http(s) hosts are accepted, other hosts only
 * when the operator lists them in DF_OUTBOUND_ALLOWED_HOSTS. Literal
 * addresses and "localhost" keep the tests free of outside DNS lookups.
 */
class ChannelWebhookTest extends TestCase
{
    #[DataProvider('refusedUrls')]
    public function testUrlIsRefused(mixed $url, string $expected): void
    {
        $this->bootHarness();

        $this->assertSame($expected, ChannelWebhook::rejection($url));
    }

    public static function refusedUrls(): array
    {
        return [
            'ftp scheme'            => ['ftp://93.184.216.34/hook', ChannelWebhook::NOT_A_URL],
            'file scheme'           => ['file:///etc/hosts', ChannelWebhook::NOT_A_URL],
            'no scheme'             => ['93.184.216.34/hook', ChannelWebhook::NOT_A_URL],
            'not a string'          => [['https://93.184.216.34/hook'], ChannelWebhook::NOT_A_URL],
            'backslash'             => ['http://93.184.216.34\\@127.0.0.1/hook', ChannelWebhook::NOT_A_URL],
            'space'                 => ['http://93.184.216.34 /hook', ChannelWebhook::NOT_A_URL],
            'user name'             => ['https://name@93.184.216.34/hook', ChannelWebhook::HAS_CREDENTIALS],
            'user name and password' => ['https://name:word@93.184.216.34/hook', ChannelWebhook::HAS_CREDENTIALS],
            'loopback'              => ['http://127.0.0.1:9/hook', ChannelWebhook::NOT_PUBLIC],
            'localhost'             => ['http://localhost/hook', ChannelWebhook::NOT_PUBLIC],
            'decimal loopback'      => ['http://2130706433/hook', ChannelWebhook::NOT_PUBLIC],
            'private range'         => ['http://10.1.2.3/hook', ChannelWebhook::NOT_PUBLIC],
            'link local'            => ['http://169.254.169.254/latest', ChannelWebhook::NOT_PUBLIC],
            'ipv6 loopback'         => ['http://[::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv4 mapped loopback'  => ['http://[::ffff:127.0.0.1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv4 compatible private' => ['http://[::a00:1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv4 translated loopback' => ['http://[::ffff:0:7f00:1]/hook', ChannelWebhook::NOT_PUBLIC],
            'nat64 loopback'        => ['http://[64:ff9b::7f00:1]/hook', ChannelWebhook::NOT_PUBLIC],
            'nat64 link local'      => ['http://[64:ff9b::a9fe:a9fe]/latest', ChannelWebhook::NOT_PUBLIC],
            'nat64 local use'       => ['http://[64:ff9b:1::a00:1]/hook', ChannelWebhook::NOT_PUBLIC],
            '6to4 loopback'         => ['http://[2002:7f00:1::]/hook', ChannelWebhook::NOT_PUBLIC],
            'teredo'                => ['http://[2001::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv6 documentation'    => ['http://[2001:db8::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv6 unique local'     => ['http://[fd00::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv6 site local'       => ['http://[fec0::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv6 multicast'        => ['http://[ff02::1]/hook', ChannelWebhook::NOT_PUBLIC],
            'ipv4 benchmarking'     => ['http://198.18.0.1/hook', ChannelWebhook::NOT_PUBLIC],
        ];
    }

    #[DataProvider('publicUrls')]
    public function testPublicAddressLiteralIsAccepted(string $url): void
    {
        $this->bootHarness();

        $this->assertNull(ChannelWebhook::rejection($url));
    }

    public static function publicUrls(): array
    {
        return [
            'ipv4'               => ['https://93.184.216.34/hook'],
            'ipv6 global'        => ['https://[2606:4700:4700::1111]/hook'],
            'ipv4 mapped public' => ['https://[::ffff:93.184.216.34]/hook'],
            'nat64 public'       => ['https://[64:ff9b::5db8:d822]/hook'],
        ];
    }

    public function testListedIpv6RangeIsAccepted(): void
    {
        $this->bootHarness(['df' => ['outbound_allowed_hosts' => 'fd00:1234::/32']]);

        $this->assertNull(ChannelWebhook::rejection('http://[fd00:1234::5]/hook'));
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, ChannelWebhook::rejection('http://[fd00:1235::5]/hook'));
    }

    public function testRefusalNamesTheOperatorSetting(): void
    {
        $this->assertStringContainsString('DF_OUTBOUND_ALLOWED_HOSTS', ChannelWebhook::NOT_PUBLIC);
    }

    public function testPublicAddressIsAccepted(): void
    {
        $this->bootHarness();

        $this->assertNull(ChannelWebhook::rejection('https://93.184.216.34/services/T000/B000/XXXX'));
        $this->assertSame(
            ['allow_redirects' => false],
            ChannelWebhook::requestOptions(' https://93.184.216.34/services/T000/B000/XXXX ')
        );
    }

    public function testListedHostIsAcceptedAndPinnedToTheCheckedAddress(): void
    {
        $this->bootHarness(['df' => ['outbound_allowed_hosts' => 'localhost']]);

        $this->assertNull(ChannelWebhook::rejection('http://localhost:8065/hooks/team'));
        $this->assertSame(
            ['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => ['localhost:8065:127.0.0.1']]],
            ChannelWebhook::requestOptions('http://localhost:8065/hooks/team')
        );
        // Listing one host does not open other internal hosts.
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, ChannelWebhook::rejection('http://127.0.0.2/hook'));
    }

    public function testListedRangeIsAccepted(): void
    {
        $this->bootHarness(['df' => ['outbound_allowed_hosts' => '10.20.0.0/16']]);

        $this->assertNull(ChannelWebhook::rejection('http://10.20.30.40/hook'));
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, ChannelWebhook::rejection('http://10.21.0.1/hook'));
    }

    public function testConfiguredWebhookUrlIsAcceptedAsIs(): void
    {
        $this->bootHarness(['alerts' => ['webhook_url' => 'http://127.0.0.1:9/configured']]);

        $this->assertNull(ChannelWebhook::rejection('http://127.0.0.1:9/configured'));
        $this->assertSame(['allow_redirects' => false], ChannelWebhook::requestOptions('http://127.0.0.1:9/configured'));
        // Only that URL: another path on the same host follows the usual rules.
        $this->assertSame(ChannelWebhook::NOT_PUBLIC, ChannelWebhook::rejection('http://127.0.0.1:9/other'));
    }

    public function testPostToAUrlThatIsNotAStringSendsNothing(): void
    {
        $this->bootHarness();

        try {
            ChannelWebhook::post(['https://93.184.216.34/hook'], ['text' => 'marker']);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame(\RuntimeException::class, get_class($e));
            $this->assertSame(ChannelWebhook::NOT_A_URL, $e->getMessage());
        }
    }

    public function testPostToARefusedUrlSendsNothing(): void
    {
        $this->bootHarness();

        try {
            ChannelWebhook::post('http://127.0.0.1:9/hook', ['text' => 'marker']);
            $this->fail('expected a refusal');
        } catch (\RuntimeException $e) {
            // A refusal, not a connection error from the HTTP client.
            $this->assertSame(\RuntimeException::class, get_class($e));
            $this->assertSame(ChannelWebhook::NOT_PUBLIC, $e->getMessage());
        }
    }
}
