# Winter Glow License Manager

A WordPress extension developed by FD Code Studio for the commercial Winter Glow theme, originally implemented in 2022. It extends Software License Manager through action and filter hooks to synchronize license changes with client installations, coordinate registered-domain removal, and generate readable license keys.

The extension is the server-side integration layer of the Winter Glow licensing system, not a replacement for the underlying licensing engine.

## Features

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
- FD Code Studio’s customized Software License Manager, based on version 4.5.3, implementing FCoS hook API version 1 (`SLM_FLM_HOOK_API_VERSION` equal to `1`). The seven-hook historical implementation and the earlier public fork do not satisfy this contract.
- PHP 7.3 or later as a source-level baseline; use a supported PHP release and verify the legacy dependency on staging before deployment.
- MySQL or MariaDB with compatible license and registration tables. Verify the compatible engine's multi-table update on the target database; use a transactional storage engine.
- Publicly reachable HTTPS client URLs with valid certificates and working WordPress REST endpoints.

### Server setup

1. Obtain a compatible customized Software License Manager engine implementing the hook contract below. This extension-only distribution does not include that engine; the historical public fork and unmodified upstream are not compatible substitutes. Do not enable this extension on a live server until a compatible engine is installed and verified.
2. Place the compatible engine's `software-license-manager/` plugin directory in `wp-content/plugins/` and activate Software License Manager.
3. Place this repository's contents in `wp-content/plugins/fcos-license-manager/`, with `fcos-license-manager.php` and `class-flm-core.php` directly inside that directory.
4. Configure the server and client settings below, then activate **FCoS License Manager**. No Composer, Node.js or build step is required.
5. Create a test license in the licensing engine, activate it on a configured test client, edit its status or expiry, and verify the local client record. Verify individual domain removal and the scheduled expiry workflow before using real records.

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

The engine must define `SLM_FLM_HOOK_API_VERSION` as integer `1`, pass an initial `true` to both conditional filters (allowing callbacks to veto), fire the post-update and post-deletion actions only after successful persistence, and preserve database failure status in the deletion response. The extension checks the version marker at startup and does not register its licensing callbacks if it is absent.

### REST callbacks

The extension sends JSON POST requests to the client's WordPress REST API using `?rest_route=/flm/v1/...` for compatibility with installations without pretty permalinks.

| Route | JSON fields | Expected success response |
| --- | --- | --- |
| `/flm/v1/update-license` | `license_key`, `lic_status`, `date_expiry`, `email`, `registered_domains`, `secret_key` | HTTP 200 with a string `message`; if `status` exists, it must be `success`. |
| `/flm/v1/remove-domain` | `license_key`, `current_domain`, `secret_key` | HTTP 200 with `status: success` and a string `message`. |

Dates use `YYYY-MM-DD`. The supported license statuses are `pending`, `active`, `blocked` and `expired`. The extension sends only fields required by the theme, not the entire customer or transaction record.

### Consistency and recovery

License edits update server records first, then synchronize clients. A failed callback does not roll back a saved license; the administrator can correct the client configuration and save the record again. Scheduled synchronization errors are reported through the server's error log without raw credentials. Domain removal requires a successful client response before the server deletes the corresponding row. If the database deletion fails after client confirmation, resolve the database issue and reconcile the server registration with the client state before retrying. A second removal request may not be accepted by a client whose local license has already been cleared. These operations do not provide a distributed transaction or an automatic retry queue.

The extension covers the administrative edit, individual domain deletion, and scheduled expiration paths exposed by its hooks. Other engine operations, such as bulk deletion or external API changes, are not claimed to trigger the same push callbacks.

## Engineering design

- **Event-driven extensibility:** integrate with a third-party engine using explicit action/filter contracts rather than duplicating its implementation.
- **Separation of concerns:** separate license persistence, application-specific synchronization, and client-side license state into distinct components.
- **State consistency:** coordinate registration-key updates and send callbacks from committed server records.
- **Defensive integration:** use prepared database queries, dependency checks, explicit destination restrictions, minimal request payloads, validated responses, and secure random key generation.

## Project structure

```text
winterglow-license-manager/
├── class-flm-core.php          # Hook handlers, synchronization and key generation
├── fcos-license-manager.php    # WordPress plugin entry point
├── README.md
└── THIRD_PARTY_NOTICES.md
```

## Credits and licensing

Original custom extension: FD Code Studio (2022). Software License Manager is a separate project by Tips and Tricks HQ and contributors. Its licensing and attribution are described in [third-party notices](THIRD_PARTY_NOTICES.md). The extension repository does not redistribute the licensing engine. No additional license grant for the custom source is asserted here; confirm applicable distribution terms with the rights holder before redistribution.
