# df-alerts

Real-time alerts for DreamFactory. df-alerts listens for platform events (role,
service, user and agent changes) and sends a message to a channel, such as a
Slack incoming webhook or any HTTP endpoint that accepts a JSON POST, for every
active rule that matches the event. Each delivery is recorded in the alert log.

Rules, channels and the log are managed on the **Alerts** screen of the admin
console.

## Access

The alerts API under `/_internal/alerts` is available to system administrators.
Send the administrator's session token in the `X-DreamFactory-Session-Token`
header, as the admin console does.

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
| GET | `/_internal/alerts/log` | Latest 100 deliveries |
| GET | `/_internal/alerts/channels` | Channels |
| GET | `/_internal/alerts/rules` | Rules |
| GET | `/_internal/alerts/events` | Events that rules can match |
| POST | `/_internal/alerts/rules` | Add a rule |
| PUT | `/_internal/alerts/rules/{id}` | Change a rule |
| DELETE | `/_internal/alerts/rules/{id}` | Remove a rule |
| POST | `/_internal/alerts/channels` | Add a channel |
| POST | `/_internal/alerts/channels/{id}/test` | Send a test message to a channel |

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
| `DF_ALERTS_WEBHOOK_URL` | empty | URL of the default channel created on first use. |
| `DF_OUTBOUND_ALLOWED_HOSTS` | empty | Hosts on your own network that channel URLs may use (see above). |

## Tests

```bash
phpunit tests
```

The tests need the DreamFactory application's vendor directory (df-core,
df-system and Laravel) on the autoload path.
