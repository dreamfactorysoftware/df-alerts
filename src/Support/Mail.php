<?php

namespace DreamFactory\Core\Alerts\Support;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ServiceManager;

/**
 * Alerts by e-mail, sent through an email service of this server (df-email):
 * the one the channel names, else the one that sends password e-mails, else the
 * first one that is set up.
 */
class Mail
{
    public const NOT_SET_UP = 'E-mail is not set up on this server. Add an email service such as SMTP.';
    public const NO_SENDER = 'The email service has no sender address. Set from_email in its parameters.';

    public const MAX_RECIPIENTS = 20;

    /** Types that can send, in order of preference; others need a type that df-email does not support any more. */
    private const TYPES = ['smtp_email', 'mailgun_email', 'local_email'];

    private const TIMEOUT = 10;

    /** Codes a mail server refuses an address with. */
    private const REFUSED = [501, 550, 551, 552, 553, 554];

    /** Laravel's value when nobody set MAIL_FROM_ADDRESS. */
    private const EXAMPLE_SENDER = 'hello@example.com';

    /** @return array{ready: bool, service_id: ?int, service: ?string, from: ?string, reason: ?string} */
    public static function status(array $config = []): array
    {
        $none = ['ready' => false, 'service_id' => null, 'service' => null, 'from' => null];
        try {
            $service = static::service($config);
            if ($service === null) {
                return $none + ['reason' => self::NOT_SET_UP];
            }
            [$from] = static::sender($config, $service);
            $reason = $from === null ? self::NO_SENDER : null;

            return ['ready' => $reason === null, 'service_id' => (int) $service->id, 'service' => $service->name,
                'from' => $from, 'reason' => $reason];
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] mail settings not read: ' . get_class($e));

            return $none + ['reason' => self::NOT_SET_UP];
        }
    }

    /**
     * The email service a channel uses and the mail server that one sends to. host and port are null where the
     * service has none: a sendmail program, or the API of Mailgun.
     *
     * @return array{service_id: int, service: string, label: ?string, type: string, host: ?string, port: ?int}|null
     */
    public static function route(array $config = []): ?array
    {
        try {
            $service = static::service($config);
        } catch (\Throwable $e) {
            return null;
        }

        return $service === null ? null : static::routeOf($service);
    }

    protected static function routeOf(Service $service): array
    {
        $settings = (array) $service->config;
        [$host, $port] = match (true) {
            $service->type === 'smtp_email' => [$settings['host'] ?? null, $settings['port'] ?? null],
            $service->type === 'local_email' && empty($settings['command']) && config('mail.driver') === 'smtp'
                => [config('mail.host'), config('mail.port')],
            default => [null, null],
        };

        return [
            'service_id' => (int) $service->id,
            'service'    => (string) $service->name,
            'label'      => ((string) $service->label) ?: null,
            'type'       => (string) $service->type,
            'host'       => is_scalar($host) && (string) $host !== '' ? (string) $host : null,
            'port'       => is_numeric($port) ? (int) $port : null,
        ];
    }

    /**
     * The subject names the server, and so does the last line.
     *
     * @return string[] recipients the mail server did not accept, when others did get the message
     * @throws \RuntimeException with a sentence for the administrator when nobody got it
     */
    public static function send(array $config, string $subject, string $text): array
    {
        $service = static::service($config);
        if ($service === null) {
            throw new \RuntimeException(self::NOT_SET_UP);
        }
        [$from, $name] = static::sender($config, $service);
        if ($from === null) {
            throw new \RuntimeException(self::NO_SENDER);
        }

        $recipients = array_values((array) ($config['recipients'] ?? []));
        $place = Place::name();
        if ($place !== null) {
            $text = rtrim($text) . "\n\nServer: $place";
        }
        $before = ini_set('default_socket_timeout', (string) self::TIMEOUT);
        try {
            $mailer = static::mailer((int) $service->id);
            // The email service fills {placeholders} and lookups in its texts. The alert is
            // passed as data, so names in it are sent as they are.
            $send = fn (array $to) => $mailer->sendEmail([
                'to'            => $to,
                'from_email'    => $from,
                'from_name'     => $name,
                'subject'       => '{alert_subject}',
                'alert_text'    => $text,
                'alert_subject' => '[DreamFactory' . ($place === null ? '' : " $place") . '] ' . $subject,
            ], '{alert_text}');
            try {
                $send($recipients);

                return [];
            } catch (\Throwable $e) {
                if (count($recipients) < 2 || !in_array($e->getCode(), self::REFUSED, true)) {
                    throw $e;
                }
            }
            // One address that is not accepted stops the message for all, so each gets its own.
            $refused = [];
            foreach ($recipients as $recipient) {
                try {
                    $send([$recipient]);
                } catch (\Throwable $e) {
                    $refused[] = $recipient;
                }
            }

            return count($refused) < count($recipients) ? $refused : throw $e;
        } catch (\Throwable $e) {
            Log::warning('[df-alerts] e-mail not sent: ' . get_class($e) . ' ' . $e->getCode());
            throw new \RuntimeException(static::explain($e, static::routeOf($service)));
        } finally {
            if ($before !== false) {
                ini_set('default_socket_timeout', $before);
            }
        }
    }

    /**
     * Addresses from a list or from text with commas.
     *
     * @return string[]
     * @throws BadRequestException
     */
    public static function recipients(mixed $given): array
    {
        $list = is_string($given) ? preg_split('/[\s,;]+/', $given) : $given;
        $found = [];
        foreach (is_array($list) ? $list : [] as $address) {
            $address = is_string($address) ? trim($address) : $address;
            if ($address === '') {
                continue;
            }
            if (!static::isAddress($address)) {
                throw new BadRequestException(is_string($address)
                    ? '"' . mb_substr($address, 0, 100) . '" is not an e-mail address.'
                    : 'The recipients must be e-mail addresses.');
            }
            $found[strtolower($address)] = $address;
        }
        if (!$found) {
            throw new BadRequestException('Enter at least one e-mail address.');
        }
        if (count($found) > self::MAX_RECIPIENTS) {
            throw new BadRequestException('A channel takes at most ' . self::MAX_RECIPIENTS . ' e-mail addresses.');
        }

        return array_values($found);
    }

    public static function isAddress(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** Whether there is an email service with this id that can be chosen. */
    public static function hasService(int $id): bool
    {
        return DB::table('service')->where('id', $id)->whereIn('type', self::TYPES)->exists();
    }

    /** @return object the email service */
    protected static function mailer(int $id)
    {
        return ServiceManager::getServiceById($id) ?? throw new \RuntimeException('No email service.');
    }

    protected static function service(array $config): ?Service
    {
        $services = Service::whereIn('type', self::TYPES)->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (Service $s) => static::isSetUp((string) $s->type, (array) $s->config));
        if (!empty($config['service_id'])) {
            return $services->firstWhere('id', (int) $config['service_id']);
        }

        return $services->firstWhere('id', static::passwordService())
            ?? $services->sortBy(fn (Service $s) => array_search($s->type, self::TYPES))->first();
    }

    protected static function isSetUp(string $type, array $config): bool
    {
        return match ($type) {
            'smtp_email'    => !empty($config['host']) && !empty($config['port']),
            'mailgun_email' => !empty($config['domain']) && !empty($config['key']),
            default         => static::localIsSetUp((string) ($config['command'] ?? '')),
        };
    }

    /** The "local" email service uses MAIL_* when MAIL_DRIVER is smtp, else a sendmail program. */
    private static function localIsSetUp(string $command): bool
    {
        if ($command === '' && config('mail.driver') === 'smtp') {
            return !empty(config('mail.host')) && !empty(config('mail.port'));
        }
        $command = trim($command) ?: trim((string) env('SENDMAIL_DEFAULT_COMMAND')) ?: '/usr/sbin/sendmail';
        $program = strtok($command, ' ');
        if (str_contains($program, '/')) {
            return is_executable($program);
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $folder) {
            if ($folder !== '' && is_executable("$folder/$program")) {
                return true;
            }
        }

        return false;
    }

    /** The service chosen for password e-mails, of users or else of administrators. */
    private static function passwordService(): int
    {
        foreach (['user_config', 'system_config'] as $table) {
            if (Schema::hasTable($table)
                && $id = DB::table($table)->whereNotNull('password_email_service_id')->value('password_email_service_id')
            ) {
                return (int) $id;
            }
        }

        return 0;
    }

    /** @return array{0: ?string, 1: string} address and name */
    protected static function sender(array $config, Service $service): array
    {
        $settings = (array) $service->config;
        $given = array_column((array) ($settings['parameters'] ?? []), 'value', 'name');
        $laravel = (string) config('mail.from.address');
        $candidates = [
            $config['from'] ?? null,
            $given['from_email'] ?? null,
            $laravel === self::EXAMPLE_SENDER ? null : $laravel,
            $settings['username'] ?? null,
        ];
        foreach ($candidates as $address) {
            if (static::isAddress($address)) {
                return [$address, (string) ($given['from_name'] ?? '') ?: 'DreamFactory'];
            }
        }
        // The sender of the e-mails this server sends already.
        $template = DB::table('email_template')->where('name', 'like', 'Password Reset%')->value('from_email');

        return [static::isAddress($template) ? $template : null, 'DreamFactory'];
    }

    /** @param array $route of routeOf() */
    private static function explain(\Throwable $e, array $route): string
    {
        $text = $e->getMessage();
        $service = "email service \"{$route['service']}\"";
        // "The mail server mail.example.org, port 587 (email service "company_mail"), could not be reached."
        $server = 'The mail server ' . ($route['host'] === null ? "of the $service"
            : $route['host'] . ($route['port'] === null ? '' : ", port {$route['port']}") . " ($service),");

        return match (true) {
            in_array($e->getCode(), [530, 534, 535], true), stripos($text, 'authenticat') !== false
                => "$server did not accept the user name or password of the email service.",
            stripos($text, 'Connection could not be established') !== false,
            stripos($text, 'timed out') !== false
                => "$server could not be reached.",
            in_array($e->getCode(), self::REFUSED, true)
                => "$server did not accept the sender or a recipient.",
            default
                => "The $service could not send the message.",
        };
    }
}
