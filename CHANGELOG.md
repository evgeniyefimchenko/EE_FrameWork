# Changelog

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-intent record registration guarantees and upgrade requirements -->

## v6.4.0 - 2027-01-01

- Local registration commits the account, settings, password credential, required consents and activation challenge together. Mail, session creation and the welcome message run after commit. No schema migration is required.
- A form key lasts 30 minutes. Replaying a committed operation in the same context returns a receipt without a user ID, a new session or another initial email. Pending accounts can request another activation email once per minute.
- **Custom forms posting to `/register` must send a route-specific `csrf` token and an `operation_key`.** Update the controller, templates, translations and browser script together. The three-argument PHP call remains available without replay protection. [Registration contract and integration example](custom/docs/06_Auth.md).

## v6.3.1 - 2027-01-01

- Added optional same-origin server frame v1 for sites that verify access and consent on the server. It requires a storage adapter. Existing isolated srcdoc remains the default.
- Read back server-confirmed grants and expiration. Added synchronous veto for legacy withdrawal signals and revalidation without a new write. Late promises cannot restore a revoked choice.
- Added intercepted frame, cookie and withdrawal tests and sequential upgrade checks. [Integration guide and SHA-256](custom/docs/20_AnalyticsChoice.md).

## v6.3.0 - 2027-01-01

- Added optional AnalyticsChoice v1 for an existing settings panel, with RU/EN controls, a storage adapter and a standalone local JS build. No default loading, database migration or registration changes.
- Isolated the counter, limited page views and goals to explicit mappings, and added withdrawal across tabs. A server-backed grant requires confirmation.
- Added intercepted browser tests and an upgrade check from 6.2.2. See [integration, limits and checksum](custom/docs/20_AnalyticsChoice.md).

## v6.2.2 - 2026-12-30

- Removed source annotations from rendered documentation and distributed browser scripts. Original sources remain in Git. Fresh installs require no JavaScript build.
- Restricted direct access to source documents in Apache and the documented nginx configuration. Versioned the user editor script.
- Added release checks for source annotations, static responses on both web servers, authenticated pages and API responses.

## v6.2.1 - 2026-12-12

- Fixed cross-references in the GitHub documentation. The built-in documentation resolves the same Markdown links to its local routes.

## v6.2.0 - 2026-12-12

<!-- @ee-align 257 | @ee-flow 11>3>8 -->

- Added lazy module dictionaries, project overrides and a configurable fallback interface language.
- Shipped page-specific browser translation packages. Restricted packages are delivered inside authorized HTML responses.
- Moved client translation caching to content-addressed files with atomic rebuilds. Added `lang:check` and `lang:rebuild`.
- Content API collections can return one selected scalar property field per object in the requested language.
- Added localization documentation for developers and the `ee-localization` skill for AI agents.

## v6.1.0 - 2026-12-04

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-intent keep list results and applied conditions in sync -->

- Category and page lists keep their filters, content language, sorting, and page in the URL. Changing filters returns to the first page.
- Table headers remain sortable after a new sort. The lists show the active sort, applied filters, and the range of visible records.
- Lists accept zero as a filter value. Root categories, role searches, and sorting by related labels use the correct database conditions.
- The catalog filter maintenance screen shows the scope and outcome of recalculation for the selected language.

## v6.0.0 - 2026-12-04

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-cycle 5>3>6>8>5>1>0 | @ee-finance 9112 -->

- Content API uses portable set and property keys, adds typed collection search and a read-only content key.
- Model plans include the impact of extending existing property types with optional fields.
- Project modules declare their routes, capability requirements and content model package.
- The scheduler reconciles unsettled payments and pending refunds. Health checks report operations needing attention.
- Each release is distributed for fresh installation. CI also restores a snapshot into a separate database on the same release.

## v5.7.0 - 2026-12-04

<!-- @ee-align 257 | @ee-flow 11>3>8 | @ee-finance 9112 -->

### Added

- Core payment operations with YooKassa and T-Bank adapters, gateway settings, refunds, and a reconciliation journal.
- Sign-in through VK ID and Yandex ID alongside Google, with individual provider settings.
- Administrator-defined category groups and a separate read-only manager workspace.
- Framework skills for integrations with payment and identity providers.

### Upgrade

- Apply the database revision with `php inc/cli.php ops:upgrade --apply` before using the payment module.

## v5.6.0 - 2026-12-03

<!-- @ee-align 257 | @ee-flow 11>3>8 -->

### Added

- Property inventory, private storage categories and language-specific field bindings for shared site values.
- CLI commands to export, preview and apply content models across installations with different database IDs.
- Repository skills for property modeling, Content API updates and model transfer.
- Independently revocable API keys with a schema-only scope.
- Resumable schema upgrades, snapshot verification and upload path relocation after restore.

### Changed

- The minimum PHP version is 8.5 for web and CLI. Existing installations report the deployed core version while keeping their site configuration.
- Release checks cover installation, upgrade from 5.5.0, model transfer, API authorization and restoration into a separate database.

### Fixed

- Partial property writes preserve sibling fields. Unknown or repeated field UIDs reject the entire API request.
- Health checks return a failure status for critical conditions or a missing health model.
- Project backups include the distribution's `backups/` directory, exclude managed snapshots from recursive archiving and detect archive failures.

## v5.5.0 - 2026-07-14

### Added

- AI settings section in the admin panel:
  - AI profiles list;
  - AI profile card;
  - provider-specific AJAX settings;
  - model search;
  - saved connection test status;
  - basic AI statistics page.
- AI provider support for OpenRouter, OpenAI, Yandex Cloud AI Studio, SberCloud / GigaChat, and VK Cloud.
- Encrypted AI API key storage in `ee_ai_profiles`.
- User properties through role-assigned property sets:
  - new `user` property entity type;
  - new `ee_user_role_to_property_set` table;
  - properties tab in the user card;
  - property set assignment in the user role card.
- Public documentation page for server setup with Nginx and Apache2 examples.
- Public documentation page for AI settings.

### Changed

- Cron scheduler logging no longer writes a file log entry only because run history was pruned when all agents returned `noop`.
- User edit form now submits through `FormData`, allowing property fields with file/image values.
- Documentation now covers user properties, AI profiles, model cache, provider-specific settings, security rules for API keys, and cron logging behavior.
- Runtime debug output is now controlled by `ENV_DEBUG` instead of a hardcoded flag in `index.php`.

### Fixed

- Installer-generated configuration fallback version now matches the release version.
- New installations include the `user` entity type for properties and property values.
