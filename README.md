# df-alerts

Real-time alerts for DreamFactory. df-alerts listens for platform events (role,
service, user and agent changes) and watches the request log and the change log.
For every active rule that matches, it sends a message to a channel: e-mail,
Slack, Microsoft Teams, PagerDuty or any HTTP endpoint that accepts a JSON POST.
What happened for each rule is recorded in the alert log.

Rules, channels and the log are managed on the **Alerts** screen of the admin
console.

## Access

The alerts API under `/_internal/alerts` is available to system administrators.
Send the administrator's session token in the `X-DreamFactory-Session-Token`
header, as the admin console does.

Tests that an administrator makes in the admin interface are recognised by a mark
the server issues (df-core). They start no alert; every other call counts.

| Caller | Response |
| --- | --- |
| System administrator | The requested data or change |
| No session token, or only an API key | `401` |
| Session token that has expired or cannot be read | `401` with the reason |
| Session token that has ended (signed out) | `403` with the reason |
| Signed-in user who is not a system administrator, or an administrator with an app role | `403` |

The Alerts screen and its API are for system administrators without an app
role. Administrators with an app role see the `403` message on that screen.

| Method | Path | Purpose |
| --- | --- | --- |
| GET | `/_internal/alerts/log` | Latest 100 deliveries. `is_test`: a test message; `skipped`: why nothing was sent, `nobody` (no address yet) or `channel_off` |
| GET | `/_internal/alerts/channels` | Channels |
| GET | `/_internal/alerts/rules` | Rules |
| GET | `/_internal/alerts/events` | Events that rules can match |
| POST | `/_internal/alerts/rules` | Add a rule |
| PUT | `/_internal/alerts/rules/{id}` | Change a rule |
| DELETE | `/_internal/alerts/rules/{id}` | Remove a rule |
| GET | `/_internal/alerts/rules/presets` | Ready rules; with `?channel_id=` also which of them the channel has (`rule_id`); `failing_now` names the APIs that are failing at this moment |
| POST | `/_internal/alerts/rules/presets` | Add the ready rules a channel does not have yet: `{"channel_id": 3}`, or some of them with `"events": [...]` |
| POST | `/_internal/alerts/channels` | Add a channel |
| PUT | `/_internal/alerts/channels/{id}` | Change a channel; what is left out stays |
| DELETE | `/_internal/alerts/channels/{id}` | Remove a channel. `409` while rules send to it, unless `?with_rules=true` removes them too |
| POST | `/_internal/alerts/channels/{id}/test` | Send a test message to a channel; it says what the channel will tell |

## Channels

| `type` | Settings | Format |
| --- | --- | --- |
| `email` | `recipients` (up to 20), optional `service_id` and `from` | Subject and plain text |
| `slack` | `url` of an incoming webhook | `{"text": ...}` |
| `teams` | `url` of a Workflows webhook | Message with an Adaptive Card 1.2 |
| `pagerduty` | `routing_key`, the 32 character integration key of an Events API v2 integration; optional `url`, for example of the EU service region | Events API v2 `trigger` |
| `webhook` | `url` | `{"text": ...}` |

Every channel can have a `timezone`, for example `Europe/Berlin`.

E-mail goes through an email service of this server: the one in `service_id`,
else the one chosen for password e-mails, else the first one that is set up. The
sender is `from`, else `from_email` in the parameters of the email service, else
`MAIL_FROM_ADDRESS`. `mail` in the list of channels says whether e-mail is set up
(`ready`, `service`, `from`, `reason`).

Each channel shows how its last delivery went: `last_ok`, `last_error` (one
sentence) and `last_test_at` (UTC). They are empty until something was sent, and
again after the address changes.

`state` of a channel says it in one word: `untried` (nothing was sent yet), `delivers` (the
last message arrived), `partly` (some recipients were refused) or `fails`. `last_delivered_at`,
`last_failed_at` and `failing_since` are the times, `last_server` the mail server tried last
(`service`, `label`, `host`, `port`), and `waiting` the number of rules whose message is tried
again. The answer of `POST channels/{id}/test` has the same in `channel`.

Changes of channels and rules are in `system/change_log` of df-system, as `alert_channel` and
`alert_rule`. Of a URL and a routing key it says only that they changed.

When the mail server refuses some of the recipients, the others still get the
message, and `last_error` names the refused ones.

The test message lists in plain words what the active rules of the channel tell,
for example "a key is refused 5 times within 10 minutes".

A `pagerduty` channel without `routing_key` whose URL belongs to another
integration gets `{"text": ...}`.

## One message for one event

When several rules match the same event, an address gets one message, also when
they send through different channels. An address is one e-mail address, one
webhook URL or one PagerDuty integration. The rule with the higher `severity`
speaks first, then a rule for all keys or APIs before one for a single key or
API. Recipients who are only in the channel of another rule still get their
message.

For conditions this holds for an hour: a rule that finds what another rule has
told the same address less than an hour ago does not repeat it, unless its
severity is higher or the other rule was removed.

The alert log has an entry for each rule. For a rule whose message was not
needed it is `sent` with a sentence in `error_message`, such as `In the message
of the rule "All keys".`, and `with_rule_ids` in `payload_sent`. When an address
could not be reached, the other rules for it are logged as `failed` too and the
message is tried again as one.

## Links

Messages about a key or an API end with a link to its page in the admin
interface when the public address of the server is known. Messages about roles,
people, agents and things that were deleted link to the page where they are found.
An administrator enters the address in the interface, which stores it as
`ui_server_address` in `system/custom`; `APP_URL` is used until then. Without
either, or when it is an address of the server itself such as `localhost`,
messages have no links.

The last line of a message says what to do next: `Next: free some space on the disk of
the server.` Messages about roles, services, people and agents have it where they
are sent as plain words: e-mail, Teams and PagerDuty.

## Server and time

The subject and the last line of an e-mail name the server: `DF_ALERTS_INSTANCE`,
else `name` in `ui_server_address`, else the host of its address.

Times are written with their zone, `2026-12-25 20:00 UTC`, and in another zone
`2026-12-25 21:00 CET (20:00 UTC)`. The zone is `timezone` of the channel, else
`DF_ALERTS_TIMEZONE`, else `timezone` in `ui_server_address`, else the one of the
application. `server` in the list of channels says which address, name and zone
messages use.

## Templates

A rule can have a text of its own (`template_message`) with these variables:
`{{event}}`, `{{entity}}`, `{{detail}}`, `{{actor}}`, `{{time}}`, `{{severity}}`,
`{{link}}`, `{{label}}` (what the interface calls it), `{{instance}}`,
`{{local_time}}` (`{{time}}` is always UTC), `{{next}}` (what to do), and for calls `{{address}}`, the address of the caller.

## Conditions

Besides events, a rule can watch what the logs say. Its `event_pattern` is one of:

| `event_pattern` | Tells when | `conditions` |
| --- | --- | --- |
| `key.stopped_called` | a key that was stopped, replaced or deleted is used | `app_id` |
| `key.refused_repeatedly` | a working key is refused | `count` (5), `minutes` (10), `app_id` |
| `api.failing` | calls to an API end with a server error (5xx) and none is answered, or the API does not answer DreamFactory (see below) | `count` (5), `minutes` (10), `service_id` |
| `key.changed` | a key is stopped, started, replaced or deleted | `app_id` |
| `server.problem` | the database, the cache, the disk or the scheduler of the server has a problem (see below) | none |

`app_id` and `service_id` limit a rule to one key or API. The first three need
the request log of df-agents, `key.changed` the change log and `server.problem` the health
checks of df-system; without
its log a condition is not offered. What is tried in the admin interface is a test and never counts for the two
rules about calls with a key. Messages about calls name the last one with
its time and, where the request log keeps it, the address of the caller.

The scheduler evaluates them every minute with `php artisan alerts:check`, through
the `schedule:run` entry DreamFactory already uses. Minutes that were missed are
caught up on, up to a day. A rule tells once about a key or an API, and again
after an hour of quiet; for `key.changed` a different change is always told. What
one rule finds in one run goes into one message. When it cannot be delivered, it
is tried again after 1, 2, 4 ... minutes, at most an hour apart, and at once after
the channel was changed or tested successfully. `checked_at` in the list of
rules is the time up to which the logs were looked at.

### APIs that nobody calls

An API that nobody calls has no failed calls in the log. While a rule on
`api.failing` is on, the minute check therefore asks the APIs themselves, as the
start page of the admin interface does: a database for the names of its tables,
a file storage for its first folder, a remote service for its first page. An
event script on such a call runs as for any other call.

- Asked are databases, file storages and remote services that are active and have
  a call in the request log within the last 7 days. Scripts, e-mail and other
  APIs are not asked, because a call could do more than read.
- They are asked one after the other, each at most once in 5 minutes. There is
  no answer after 20 seconds (this needs the PHP extension `pcntl`, else the time
  limit of the connection counts).
- A rule tells after 2 times without an answer. `4xx` from a remote service is an
  answer. The message says what kind of problem it is and not the text of the
  error, which can hold names of hosts and accounts.

`asks_every` (minutes) in the list of events says that a server does this.
`DF_ALERTS_CHECK_APIS=false` turns it off.

A message about a failing API says since when its calls fail and which keys can call
it. An API that no key and no user can call is not told, unless somebody other than the admin
interface called it, or the rule is about this API alone.

What is failing already when a rule on `api.failing` is added or turned on, or its channel is turned on, is
in the answer to that request: `failing_now` with `service_id`, `service`, `label`, `since`, `last_at` (UTC), `why`
(when the API itself was asked) and `can_be_called`. `GET /_internal/alerts/rules` has the same list at any time, with
`rule_ids`, the rules that are on and about the API, and `known_for`, those of them that found it failing when they were
turned on. No message comes about it until the API has answered once and fails again.

### The server itself

`server.problem` reads the checks of `system/health` with every run of the
scheduler. While the scheduler does not run, or the system database cannot be
reached, no message can be sent: a pause of the scheduler is told once it runs
again.

## Channel URLs

A channel URL is checked when the channel is saved, when it is tested and
before every delivery:

- It must be a full `http` or `https` URL without a user name or password.
- Its host must resolve to a public address. Private, loopback, link-local,
  multicast and other reserved addresses are not accepted. An IPv6 address
  must be a global unicast address (`2000::/3`), and an IPv6 address that
  carries an IPv4 address (IPv4-mapped, IPv4-compatible or NAT64
  `64:ff9b::/96`) is judged by that IPv4 address.
- To send alerts to a host on your own network, list it in
  `DF_OUTBOUND_ALLOWED_HOSTS`, the remote URL setting DreamFactory also uses
  for imports and other outbound requests. Entries are host names, addresses
  or CIDR ranges, separated by commas, for example
  `DF_OUTBOUND_ALLOWED_HOSTS=mattermost.corp.local,10.20.0.0/16`.
- The URL currently set in `DF_ALERTS_WEBHOOK_URL` is accepted as configured.
  This applies to that exact URL: when the setting changes, a channel that
  still has the earlier URL is checked like any other channel.

Messages are sent to the address that was checked, and redirects are not
followed, so use the final URL of the endpoint. When a URL is not accepted,
saving the channel returns `400` with the reason, a channel test reports the
reason, and the alert log records the delivery as `failed` with the reason.

## Settings

| Setting | Default | Meaning |
| --- | --- | --- |
| `DF_ALERTS_ENABLED` | `true` | Send alerts for events. `false` turns event deliveries off. |
| `DF_ALERTS_CHECK_APIS` | `true` | Ask APIs whether they answer, for rules on `api.failing`. |
| `DF_ALERTS_WEBHOOK_URL` | empty | URL of the default channel created on first use. |
| `DF_OUTBOUND_ALLOWED_HOSTS` | empty | Hosts on your own network that channel URLs may use (see above). |

## Tests

```bash
phpunit tests
```

The tests need the DreamFactory application's vendor directory (df-core,
df-system and Laravel) on the autoload path.
