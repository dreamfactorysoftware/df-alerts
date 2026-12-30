<?php

namespace DreamFactory\Core\Alerts\Support;

use Illuminate\Support\Facades\DB;
use ServiceManager;

/**
 * Links from a message into the admin interface.
 *
 * The address is the one an administrator entered there for this server, else
 * APP_URL (see Place). While neither says how others reach it, messages have no
 * links.
 */
final class Links
{
    private const INTERFACE = '/dreamfactory/dist/#';

    /** Where the interface shows an API, by the group of its type. */
    private const API_PAGES = [
        '/api-connections/api-types/database'    => ['Database', 'Big Data'],
        '/api-connections/api-types/scripting'   => ['Script'],
        '/api-connections/api-types/network'     => ['Remote Service'],
        '/api-connections/api-types/file'        => ['File', 'Excel'],
        '/api-connections/api-types/api-builder' => ['API Builder'],
        '/api-connections/api-types/utility'     => ['Cache', 'Email', 'Notification', 'Log', 'Source Control', 'IoT'],
        '/api-security/authentication'           => ['LDAP', 'SSO', 'OAuth'],
    ];

    private function __construct(private readonly string $origin)
    {
    }

    /** Null while the address is not known. */
    public static function make(): ?self
    {
        $origin = Place::origin();

        return $origin === null ? null : new self($origin);
    }

    /**
     * The page of each key; for a key that is gone, its calls.
     *
     * @param int[] $ids
     * @param int[] $deleted those that are gone although another key has their number now
     * @return array<int, string>
     */
    public function keys(array $ids, array $deleted = []): array
    {
        $names = DB::table('app')->whereIn('id', $ids)->pluck('name', 'id')->all();
        $links = [];
        foreach ($ids as $id) {
            $links[$id] = $this->to(match (true) {
                // The number stands for the other key everywhere.
                in_array($id, $deleted, true)                   => '/activity?outcome=refused',
                !isset($names[$id])                             => "/activity?key=$id",
                str_starts_with((string) $names[$id], 'agent:') => '/agents',
                default                                         => "/api-connections/api-keys/$id",
            });
        }

        return $links;
    }

    /**
     * The page of each API; for an API without one, its calls.
     *
     * @param int[] $ids
     * @return array<int, string>
     */
    public function apis(array $ids): array
    {
        $links = [];
        foreach (DB::table('service')->whereIn('id', $ids)->get(['id', 'name', 'type']) as $api) {
            $links[(int) $api->id] = $this->api((int) $api->id, (string) $api->name, (string) $api->type);
        }

        return $links;
    }

    public function api(int $id, string $name, string $type): string
    {
        try {
            $group = ServiceManager::getServiceType($type)?->getGroup();
        } catch (\Throwable $e) {
            // The type is not installed any more.
            $group = null;
        }
        foreach (self::API_PAGES as $page => $groups) {
            if (in_array($group, $groups, true)) {
                return $this->to("$page/$id");
            }
        }

        return $this->to('/activity?api=' . rawurlencode($name));
    }

    public function role(int $id): string
    {
        return $this->to("/api-connections/role-based-access/$id");
    }

    /** The list, for people who have no page yet. */
    public function people(bool $admins): string
    {
        return $this->to('/admin-settings/' . ($admins ? 'admins' : 'users'));
    }

    /** What was changed, for something that is gone. */
    public function changes(): string
    {
        return $this->to('/activity?view=changes');
    }

    public function agents(): string
    {
        return $this->to('/agents');
    }

    /** The page that says how the server is. */
    public function server(): string
    {
        return $this->to('/system-settings/health');
    }

    public function alerts(): string
    {
        return $this->to('/alerts');
    }

    private function to(string $page): string
    {
        return $this->origin . self::INTERFACE . $page;
    }
}
