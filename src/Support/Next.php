<?php

namespace DreamFactory\Core\Alerts\Support;

/**
 * What to do about an alert, in one sentence: the last line of its message, and {{next}} in a template. It uses the
 * words of the menu of the admin interface: Rules, Calls, Changes and Everything.
 */
final class Next
{
    private const REFUSED = [
        'not_allowed' => 'allow this in its role, or tell whoever uses the key that it stays closed.',
        'role_off'    => 'switch the role on again, or tell whoever uses the key that it stays off.',
        'no_role'     => 'give the key a role, or tell whoever uses it.',
        'bad_login'   => 'ask whoever uses the key to correct the login sent with it.',
    ];

    private const SERVER = [
        'database'  => 'check that the system database runs and answers this server.',
        'cache'     => 'check that the cache runs and answers this server.',
        'disk'      => 'free some space on the disk of the server.',
        'scheduler' => 'check that the scheduled task (cron) of the server runs.',
    ];

    /** @param array[] $findings what Check found, with `reason`, `old`, `check` and `gone` where they apply */
    public static function afterCheck(string $event, array $findings): string
    {
        $same = function (string $name) use ($findings): mixed {
            $values = array_unique(array_map(fn (array $f) => $f[$name] ?? null, $findings));

            return count($values) === 1 ? reset($values) : null;
        };

        return 'Next: ' . match ($event) {
            Conditions::STOPPED_CALLED => match ($same('old')) {
                true    => 'give whoever still uses it the new key, or leave it if the key was meant to end.',
                false   => 'start the key again if it is still needed, or tell whoever uses it.',
                default => 'give whoever still needs one of them a key that works.',
            },
            Conditions::REFUSED => self::REFUSED[$same('reason')] ?? 'look at the refused calls under Calls, which say why.',
            Conditions::FAILING => 'check that the system behind the API runs and that its connection settings are right.',
            Conditions::CHANGED => self::planned(),
            Conditions::SERVER  => $same('gone') === true
                ? 'nothing now, but check the server if it happens again.'
                : (count($findings) === 1 ? self::SERVER[$same('check')] ?? null : null) ?? 'see "Is everything well" under Everything in the admin interface.',
            default             => 'look at Calls in the admin interface.',
        };
    }

    public static function afterEvent(string $event): string
    {
        return 'Next: ' . match (true) {
            $event === 'system.agent.access_requested' => 'approve or deny it under AI agents.',
            str_starts_with($event, 'system.agent.')   => 'nothing if you expected this, else look at the agent under AI agents.',
            default                                    => self::planned(),
        };
    }

    private static function planned(): string
    {
        return 'nothing if this was planned, else see Changes in the admin interface.';
    }
}
