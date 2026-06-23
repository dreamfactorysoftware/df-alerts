<?php

namespace DreamFactory\Core\Alerts\Http\Controllers;

use DreamFactory\Core\Alerts\Models\AlertChannel;
use DreamFactory\Core\Alerts\Models\AlertLog;
use DreamFactory\Core\Alerts\Models\AlertRule;
use DreamFactory\Core\Alerts\Support\Defaults;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Read + create endpoints backing the Alerts admin UI.
 */
class AlertsController extends Controller
{
    public function log()
    {
        return response()->json(['resource' => AlertLog::orderBy('id', 'desc')->limit(50)->get()]);
    }

    public function channels()
    {
        Defaults::ensure();
        $rows = AlertChannel::orderBy('id')->get()->map(fn($c) => [
            'id'        => $c->id,
            'name'      => $c->name,
            'type'      => $c->type,
            'is_active' => (bool) $c->is_active,
            'target'    => self::mask($c->config['url'] ?? null),
        ]);
        return response()->json(['resource' => $rows]);
    }

    public function rules()
    {
        Defaults::ensure();
        $channels = AlertChannel::pluck('name', 'id');
        $rows = AlertRule::orderBy('id')->get()->map(fn($r) => [
            'id'            => $r->id,
            'name'          => $r->name,
            'event_pattern' => $r->event_pattern,
            'channel'       => $channels[$r->channel_id] ?? '—',
            'channel_id'    => $r->channel_id,
            'severity'      => $r->severity,
            'is_active'     => (bool) $r->is_active,
        ]);
        return response()->json(['resource' => $rows]);
    }

    public function storeRule(Request $request)
    {
        $d = $request->json()->all();
        $rule = AlertRule::create([
            'name'          => $d['name'] ?? 'New rule',
            'event_pattern' => $d['event_pattern'] ?? 'system.*',
            'channel_id'    => $d['channel_id'] ?? optional(AlertChannel::query()->orderBy('id')->first())->id,
            'severity'      => $d['severity'] ?? 'info',
            'is_active'     => true,
        ]);
        return response()->json(['id' => $rule->id]);
    }

    public function updateRule(Request $request, $id)
    {
        $rule = AlertRule::find($id);
        if (!$rule) {
            return response()->json(['error' => 'not found'], 404);
        }
        $d = $request->json()->all();
        $rule->fill(array_intersect_key($d, array_flip(['name', 'event_pattern', 'channel_id', 'severity', 'is_active'])));
        $rule->save();
        return response()->json(['id' => $rule->id]);
    }

    public function deleteRule($id)
    {
        AlertRule::where('id', $id)->delete();
        return response()->json(['success' => true]);
    }

    /** Friendly catalog of the events df-alerts actually emits (for the UI picker). */
    public function events()
    {
        return response()->json(['resource' => [
            ['label' => 'Role — created',       'pattern' => 'system.role.created'],
            ['label' => 'Role — edited',        'pattern' => 'system.role.modified'],
            ['label' => 'Role — deleted',       'pattern' => 'system.role.deleted'],
            ['label' => 'Role — any change',    'pattern' => 'system.role.*'],
            ['label' => 'Service — created',    'pattern' => 'system.service.created'],
            ['label' => 'Service — edited',     'pattern' => 'system.service.modified'],
            ['label' => 'Service — deleted',    'pattern' => 'system.service.deleted'],
            ['label' => 'Service — any change', 'pattern' => 'system.service.*'],
            ['label' => 'User — created',       'pattern' => 'system.user.created'],
            ['label' => 'User — deleted',       'pattern' => 'system.user.deleted'],
            ['label' => 'User — any change',    'pattern' => 'system.user.*'],
        ]]);
    }

    public function storeChannel(Request $request)
    {
        $d = $request->json()->all();
        $channel = AlertChannel::create([
            'name'      => $d['name'] ?? 'New channel',
            'type'      => $d['type'] ?? 'webhook',
            'config'    => ['url' => $d['url'] ?? null],
            'is_active' => true,
        ]);
        return response()->json(['id' => $channel->id]);
    }

    private static function mask(?string $url): string
    {
        if (!$url) {
            return 'not configured';
        }
        return preg_replace('#/services/.*$#', '/services/•••', $url);
    }
}
