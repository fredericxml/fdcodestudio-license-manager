# Winter Glow License Manager

The server-side licensing system developed by FD Code Studio for the commercial Winter Glow WordPress theme, originally implemented in 2022. This repository contains two complementary WordPress plugins: the custom FCoS License Manager extension and a customized distribution of Software License Manager 4.5.3.

The licensing engine provides license persistence, administration, activation and verification. The custom extension uses WordPress actions and filters to synchronize changes with client installations, coordinate registered-domain removal, and generate readable license keys.

## Features

- Create, edit, search and manage licenses and domain registrations through the engine’s administration interface.
- Support the existing license creation, activation, deactivation and verification API and upstream commerce integrations.
- Push license status, expiry, key, email and registered-domain changes to client installations after an administrative license edit succeeds.
- Propagate license expiration from the licensing engine's scheduled expiration hook.
- Coordinate individual registered-domain removal with the affected client, then synchronize remaining registrations.
- Keep registration keys aligned with the server's license record when a key changes, through the compatible licensing engine.
- Generate 20 random, unambiguous characters in five groups of four, using PHP's cryptographically secure random-number generator.
- Authenticate callbacks using externally configured credentials; restrict requests to explicitly trusted HTTPS client sites.
- Validate callback responses and report failed synchronization without exposing credentials or raw response data.

## Architecture

```mermaid
flowchart TD
    subgraph Server[WordPress licensing server]
        S[Software License Manager - customized engine]
        D[(License and registration tables)]
        E[FCoS License Manager extension]
        S <--> D
        S <-->|Actions and filters| E
        E -->|Read committed records| D
    end
    subgraph Client[Client WordPress installation]
        W[Winter Glow Theme]
        O[(Local license option)]
        W <--> O
    end
    W -->|Legacy activation and verification API| S
    E -->|Authenticated HTTPS JSON callbacks| W
```

The licensing engine owns its administrative interface, database schema, activation and verification API, and base license lifecycle. The custom extension adds event-driven coordination between that engine and the theme. The compatible customized engine exposes the required extension points and coordinates local database changes.

### Related repositories

| Project | Responsibility |
| --- | --- |
| [Winter Glow Theme](https://github.com/fredericxml/winterglow-theme) | WordPress theme and licensing client |
| [Historical Software License Manager fork](https://github.com/fdavidsen/software-license-manager) | Earlier customization with additional WordPress hooks; historical reference only |
| [Original Software License Manager](https://github.com/Arsenal21/software-license-manager) | Upstream licensing engine by Tips and Tricks HQ and contributors |

## Installation

### Requirements

- A WordPress installation dedicated to the licensing server and one or more trusted Winter Glow client installations.
- Both plugin directories from this repository, installed together. The bundled customized Software License Manager implements FCoS hook API version 1 (`SLM_FLM_HOOK_API_VERSION` equal to `1`). Unmodified upstream and the earlier public fork are not drop-in substitutes.
- PHP 7.3 or later as a source-level baseline; use a supported PHP release and verify the legacy dependency on staging before deployment.
- MySQL or MariaDB with compatible license and registration tables. Verify the compatible engine's multi-table update on the target database; use a transactional storage engine.
- Publicly reachable HTTPS client URLs with valid certificates and working WordPress REST endpoints.

### Server setup

1. Back up the WordPress database and test on an isolated staging installation. This is a customized historical engine, not a current upstream release.
2. Copy `software-license-manager/` and `fcos-license-manager/` into `wp-content/plugins/` as two separate sibling directories. Do not install the repository root as a single plugin.
3. Activate **Software License Manager**, then configure the server and client settings below. Activate **FCoS License Manager**. Enable automatic expiry in the engine settings if scheduled expiration is required. No Composer, Node.js or build step is required.
4. Create a test license with a valid expiry date, activate it on a configured test client, edit its status or expiry, and verify the local client record. Verify individual domain removal, the remaining-domain list, scheduled expiry, and error handling before using real records.
5. For an existing installation, retain a database backup and verify the existing schema, storage engine, and site configuration. Do not install an additional copy of upstream Software License Manager alongside the bundled engine. Do not replace this customized engine with WordPress.org updates; the custom Update URI header protects against normal upstream replacement on WordPress versions that support it. Verify updates manually.

## Configuration

Place the following constants in the licensing server's `wp-config.php`, before WordPress loads:

```php
define( 'FLM_LICENSE_SECRET_KEY', 'replace-with-a-new-random-secret-of-at-least-32-characters' );

define( 'FLM_TRUSTED_CLIENTS', [
  'example.com' => 'https://example.com',
  'example.org/site' => 'https://example.org/site',
] );
```

The examples are placeholders. Generate a fresh high-entropy secret using a trusted secret manager. Configure the engine's **license verification secret** to match the callback secret and keep its license creation secret separate. In each trusted client's `wp-config.php`, configure the matching `WING_SPECIAL_SECRET_KEY` and set `WING_LICENSE_SERVER_URL` to the HTTPS licensing server URL.

The allowlist keys must match the stored registered-domain identifiers exactly (the theme removes the protocol, `www.` and surrounding slashes). Values are the corresponding canonical HTTPS WordPress base URLs, including subdirectories where applicable. Add a trusted site before using push synchronization or removing its registration. The extension does not trust arbitrary URLs from the registration table. Requests use verified TLS, the WordPress safe HTTP API, no redirects and a finite timeout.

Never commit real site configuration, keys, logs or database exports. Rotate any credential previously included in source history. The existing shared-secret protocol is appropriate only for mutually trusted installations: a site administrator with access to the shared verification secret also holds the callback credential. The legacy client-to-server API uses query parameters, so configure the server and proxies not to log sensitive query strings. This extension does not replace that API or introduce per-client credentials.

### Optional engine settings

File logging is disabled unless `SLM_DEBUG_LOG_DIR` points to an existing writable private directory outside both WordPress and the web document root. On POSIX systems the directory must have owner-only permissions (for example, `0700`). Enable debug logging in the engine settings only when needed. The administrator log viewer and reset controls remain available; never copy historical logs into the plugin directory or repository.

The manual deactivation tool uses the engine’s legacy GET protocol. Configure `SLM_TRUSTED_DEACTIVATION_URLS` as an array of exact approved HTTPS endpoint URLs if this tool is required. Requests use TLS verification, safe HTTP validation and no redirects. This optional tool is distinct from FCoS registered-domain removal.

## Integration contracts

### WordPress hooks

| Hook | Purpose |
| --- | --- |
| `slm_license_key_expired` | Synchronize a persisted expiry change by license ID. |
| `slm_add_edit_interface_before_update_record` | Validate the administrative edit payload (`row_id`, `key`, `fields`). |
| `slm_do_query_update_license_data` | Allow or reject the local update. |
| `slm_add_edit_interface_after_update_record` | Synchronize clients after the license and registration-key update succeeds. |
| `slm_before_registered_domain_delete` | Ask the removed client to clear its license using the domain row ID. |
| `slm_do_query_delete_registered_domain` | Allow deletion only after the client confirms removal. |
| `slm_registered_domain_delete_response` | Return the final result without masking a database failure. |
| `slm_after_registered_domain_delete` | Synchronize remaining clients by license ID. |
| `slm_generate_license_key` | Replace the generated administrative key with the grouped random format. |

The bundled engine defines `SLM_FLM_HOOK_API_VERSION` as integer `1`, passes an initial `true` to both conditional filters (allowing callbacks to veto), fires the post-update and post-deletion actions only after successful persistence, and preserves database failure status in the deletion response. The extension checks the version marker at startup and does not register its licensing callbacks if it is absent.

### REST callbacks

The extension sends JSON POST requests to the client's WordPress REST API using `?rest_route=/flm/v1/...` for compatibility with installations without pretty permalinks.

| Route | JSON fields | Expected success response |
| --- | --- | --- |
| `/flm/v1/update-license` | `license_key`, `lic_status`, `date_expiry`, `email`, `registered_domains`, `secret_key` | HTTP 200 with a string `message`; if `status` exists, it must be `success`. |
| `/flm/v1/remove-domain` | `license_key`, `current_domain`, `secret_key` | HTTP 200 with `status: success` and a string `message`. |

Dates use `YYYY-MM-DD`. The supported license statuses are `pending`, `active`, `blocked` and `expired`. The extension sends only fields required by the theme, not the entire customer or transaction record.

### Consistency and recovery

License edits update server records first, then synchronize clients. A failed callback does not roll back a saved license; the administrator can correct the client configuration and save the record again. Scheduled synchronization errors are reported through the server's error log without raw credentials. Domain removal requires a successful client response before the server deletes the corresponding row. If the database deletion fails after client confirmation, resolve the database issue and reconcile the server registration with the client state before retrying. The theme accepts removal when the local record is already absent, but verify registration and key state before retrying. These operations do not provide a distributed transaction or an automatic retry queue.

The extension covers the administrative edit, individual domain deletion, and scheduled expiration paths exposed by its hooks. Other engine operations, such as bulk deletion or external API changes, are not claimed to trigger the same push callbacks.

## Engineering design

- **Event-driven extensibility:** integrate with a third-party engine using explicit action/filter contracts rather than duplicating its implementation.
- **Separation of concerns:** separate license persistence, application-specific synchronization, and client-side license state into distinct components.
- **State consistency:** coordinate registration-key updates and send callbacks from committed server records.
- **Defensive integration:** use prepared database queries, dependency checks, explicit destination restrictions, minimal request payloads, validated responses, and secure random key generation.

## Project structure

```text
winterglow-license-manager/
├── fcos-license-manager/
│   ├── class-flm-core.php
│   └── fcos-license-manager.php
├── software-license-manager/
│   ├── css/
│   ├── includes/
│   ├── js/
│   ├── menu/
│   ├── slm_bootstrap.php
│   ├── slm_installer.php
│   ├── slm_plugin_core.php
│   ├── readme.txt
│   ├── LICENSE.txt
│   └── LICENSE-jquery-ui.txt
├── .gitignore
├── README.md
└── THIRD_PARTY_NOTICES.md
```

## Compatibility and deployment considerations

The custom integration and legacy engine have been checked with PHP syntax validation and mocked WordPress/database regression tests. The callback fixtures use the Winter Glow theme’s actual REST handlers. These checks do not establish compatibility with every WordPress, PHP or database release. A real staging test is required, including database installation under the target SQL mode, transactional table behavior, admin workflows, cron, concurrent activations, upstream commerce integrations and network failures. Legacy activation capacity checks are not serialized, and the shared-secret protocol is not a per-client authorization scheme. Use mutually trusted clients, HTTPS and restricted server access. A valid expiry date is required for theme synchronization; the engine's historical unset-date values are not supported by the theme.

## Credits and licensing

Original custom extension: FD Code Studio (2022). The bundled engine is a modified version of Software License Manager by Tips and Tricks HQ and contributors. Its original notices and historical changelog are retained. The engine is distributed under its declared GPL-2.0-or-later terms; see [GPL version 2](software-license-manager/LICENSE.txt) and [third-party notices](THIRD_PARTY_NOTICES.md). The bundled jQuery UI stylesheet retains its MIT license. This repository does not assert a separate new license grant for the custom extension; confirm its applicable distribution terms and GPL compatibility with the rights holder before redistribution.
