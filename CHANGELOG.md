# Changelog

All notable changes to `cboxdk/laravel-id-client`. Earlier releases are described on
their GitHub release pages.

## [Unreleased]

## 0.20.1 — 2026-12-29

### Added

- `cbox-id:publish-manifest` sends the app's API from `cbox-id-scopes.json` (cbox-id ADR 0004) as the manifest's `resource`: its identifier and every scope a token for it may carry. Cbox ID (laravel-id 2.14) then serves those scopes for the API, so a new scope ships with the app's release. The publish fails when the file is malformed or when Cbox ID does not acknowledge the API. Config: `authz.scopes_file` (`CBOX_ID_SCOPES_FILE`), default `cbox-id-scopes.json` in the app's root; without the file nothing changes.

## 0.20.0 — 2026-12-29

### Added

- `Native\NativeLogin`: sign-in for NativePHP Mobile apps, moved here from Minder med liv, Foderplan and Hverdag, which each had a copy. Several people, each in several organizations, kept in one secure-store item (`Native\NativeAccountVault`, with `Native\NativePhpSecureStore` for NativePHP's Keychain and Keystore). A switch to another organization refreshes the person's token into it without the browser, and `overview()` lists per person the organizations they own that the app is not shown (Cbox ID's `addable_organizations`, laravel-id 2.13), for "use an organization you already have". Config: `native.vault` (keep the app's old name, `minder`, `foderplan` or `hverdag`, and nobody signs in again) and `native.resource`. Messages are `cbox-id-client::native.*` (da, en), overridable under `lang/vendor`. `Events\NativeAccountRemoved` tells the app to delete what it kept for a removed person.

### Changed (against the apps' copies)

- A scope the app asks for after the person signed in is added on the next refresh when Cbox ID supports it (`supportsScopeUpgrade()`). The copies sent everyone to a new login instead. Only against a Cbox ID without the upgrade does the person sign in again.
- A renewal Cbox ID fails with a 5xx, and a switch it fails unexpectedly, is reported (`report()`); a refusal is logged.
- The stored state is read defensively: a grant missing its subject or access token is left out (signed out), never half-used.

## 0.19.17 — 2026-12-28

### Added

- `refresh(scopes: […])` names the scopes the app wants now. A first-party app gains a scope it was registered for after the person signed in, with no new login, when Cbox ID advertises `refresh_token_scope_upgrade_supported` (laravel-id 2.12); `supportsScopeUpgrade()` reads it. Against a server that does not, `scope` is not sent and `RefreshedTokens::$scope` says what the tokens hold. An omitted `scope` in the answer is read as the scopes asked for (RFC 6749 §5.1).

## 0.19.16 — 2026-12-22

### Fixed

- Back-channel logout now signs a session out before `auth` runs. Laravel's middleware priority ran `auth` ahead of `EnforceBackchannelLogout` in the `web` group, so a session Cbox ID had ended still passed `auth` and reached the route with no user. The provider now adds the middleware to the priority list before `AuthenticatesRequests`.

## 0.19.15 — 2026-12-04

### Fixed

- `authenticate()` signs in a public client (PKCE, no secret): the code exchange sent `client_secret` from a required config value and threw `NotConfigured` before the request left. It now sends a secret only when one is configured, as `refresh()` and `revoke()` already did.

## 0.19.14 — 2026-12-04

### Added

- `IdentityClient::refresh(..., organization: '<org id>')` switches a first-party app's tokens to another of the person's organizations without a browser, and `supportsOrganizationSwitch()` reads the server's `refresh_token_organization_switch_supported`. The client refuses before sending anything when the server does not advertise switching, so an older server cannot answer with tokens for the organization being left. It also refuses a returned id_token that names another organization. Server refusals (`invalid_grant`, `unauthorized_client`, `invalid_request`) leave the presented refresh token usable. The fake mints a token for the requested organization and adds `assertSwitchedTo()`. Requires an ID server with laravel-id's organization switch enabled.

## 0.19.13 — 2026-12-03

### Changed

- `ResourceAuthorizationClient::redirect()` accepts `null` for `$organizationId`: no `organization` is sent, and the callback accepts the organization Cbox ID bound the grant to, or none. `ResourceAuthorizationResult::$organizationId` is now `?string` and carries the bound one. A named organization is still required to match exactly. For an app acting as a person who may not be in an organization yet (an unconfirmed sign-up sending its own confirmation email on the account plane). The app catalog ignores a grant bound to no organization.

## 0.19.12 — 2026-11-28

### Added

- Separate `ProvisionsServiceConnections::provision()` capability for operator-authorized first-party machine connections, with explicit organization binding and no person-token or legacy fallback. The existing service-connection fake supports the capability using queued grants and exceptions. Requires the corresponding ID server endpoint and machine scope; existing `ServiceConnections` implementations are unchanged.

### Fixed

- Service-connection provisioning, leasing and status checks now translate machine-token/discovery/transport failures into sanitized `ServiceConnectionFailed` exceptions, preserving HTTP refusals without exposing or chaining upstream error payloads.

## 0.19.11 — 2026-11-27

### Added

- Opt-in organization-bound CIBA starts through `OrganizationBoundBackchannelAuthentication::startForOrganization()`. The client normalizes the organization id and requires the server to confirm the same binding; it never falls back to an unbound request. Pending requests and the testing fake preserve the binding. Existing `start()` callers remain unchanged. Requires an ID server with organization-bound CIBA and an explicit host policy.

## 0.19.10 — 2026-11-26

### Fixed

- Normalize Cbox ID's new `idapr_` approval ids to bare ULIDs in management responses, including approval polling and retries. Continue accepting `apr_` responses during the overlap.

## 0.19.9 — 2026-11-26

### Fixed

- Normalize nested objects in verified ID-token claims to arrays, matching UserInfo responses. With `identity_claims`, organization entries now reach consumers before session serialization instead of being silently discarded by array-based readers.

## 0.19.8 — 2026-11-12

Sign-out no longer puts an id_token that says who the person is in a URL. An app gets it by
upgrading; nothing in its code changes.

### Security

- **An id_token that names the person is never put in the logout URL.** `logoutUrl($returnTo, $idTokenHint)` passes the hint only when every claim in it is a protocol claim (`iss`, `sub`, `aud`, `exp`, `iat`, `auth_time`, `nonce`, `acr`, `amr`, `at_hash`, `sid`, …), the bound organization (`org`, `org_name`, `org_role`) or `feature_flags`. Any other claim (`email`, `name`, `roles`, `permissions`, `organizations`, `groups`, a standard profile claim, one added later) or a token that cannot be read leaves the hint out: a URL is written to access logs, kept in browser history and sent on as `Referer`. The browser is still signed out, by `client_id`.

### Added

- `logoutForm($returnTo, $idTokenHint)` and `ValueObjects\LogoutForm`: RP-initiated logout by POST (OIDC RP-Initiated Logout 1.0 §2), with the hint in the request body. Return it from the logout route and it renders a page that posts itself (`withNonce()` for a Content-Security-Policy that refuses inline scripts; without scripts it shows a button). The app's `form-action` policy has to allow the issuer. From another site the provider does not receive its own session cookie with a POST (`SameSite=Lax`), so what ends there is what the provider ends on the hint alone: see "When the id_token names the person" in `docs/cookbook/log-in-users.md` before choosing it over `logoutUrl()`.
- The `identity_claims` scope (Cbox ID with laravel-id 2.7): add it to `scopes` (`CBOX_ID_SCOPES`) once an operator has granted it to the app's client, and the id_token carries what UserInfo answers, so sign-in skips the UserInfo call. Without it nothing changes. Ask for it only after the grant: Cbox ID answers `invalid_scope` to an app that asks for a scope its client does not hold.

## 0.19.7 — 2026-11-12

A page or a sign-in reads what the app already holds; Cbox ID is asked again in the
background. An app gets all of it by upgrading. New page: "What a request waits for".

### Added

- `cbox-id:refresh`, scheduled by the package every five minutes (`background.schedule`, `CBOX_ID_BACKGROUND_SCHEDULE`). It fetches the discovery document and the JWKS again when older than `cache_ttl` and renews the machine tokens in use that have less than `token_cache.refresh_ahead` (600 s) left. `IdentityClient::refreshKept()` and `refreshMachineTokens()` do the same from code. An app with no scheduler loses nothing: requests refresh after their response.
- `UserProperties\KeptUserProperties`: `read($user, $namespace)` returns the kept copy of a person's properties and refreshes it in the background (`RefreshKeptUserProperties`); the `user.preferences.updated` / `user.metadata.updated` webhooks refresh it on the webhook worker. Also `refresh()`, `remember()`, `forget()`, `changed()`. Config `user_properties`.
- `InternalRoutes::publicRoute()`: headers that keep one request on the public path while `CBOX_INTERNAL_ROUTES` routes the rest of that host in-cluster, for uptime probes of public URLs. The marker header is removed before the request is sent.
- `KeptDecisions::revokeSubject()`, `revokeOrganization()` and `revokedBy(WebhookEvent)`. The package registers webhook handlers for the events that change a person's or an organization's access (`KeptDecisions::SUBJECT_EVENTS`, `ORGANIZATION_EVENTS`) and listens for back-channel logout: answers kept before such an event are ignored and the next check asks Cbox ID.
- `AppCatalog\WarmAppCatalog` and `MachineAppCatalog::warm()` / `refresh()`. `authenticate()` queues the first read of the person's catalog (`app_catalog.warm`, `CBOX_APP_CATALOG_WARM`).
- Config: `userinfo` (`CBOX_ID_USERINFO`), `cache_keep` (`CBOX_ID_CACHE_KEEP`), `token_cache.refresh_ahead`, `token_cache.keep_warm_for`, `background.queue_connection`, `background.queue`.

### Changed

- `authenticate()` no longer calls UserInfo when the verified id_token carries what the requested scopes promise: `email` for the `email` scope, `name` for `profile`, `organizations` for `organizations`, and at least one of `email`, `name`, `organizations`, `roles`, `permissions`. Otherwise it calls UserInfo as before. `refresh(remember: true)` decides the same way. The subject still comes from the signature, a UserInfo `sub` must still match, and an `openid` sign-in without an id_token is still refused. `CBOX_ID_USERINFO=always` restores a call on every sign-in.
- The discovery document and the JWKS are fetched in a request once. A copy older than `cache_ttl` is still used and fetched again after the response; it is used for at most `cache_keep` (seven days). A `kid` the kept JWKS lacks still forces a fetch at once.
- A machine token in its last two minutes is returned and renewed after the response instead of expiring into the next request.
- Kept permission decisions: `decisions.max_age` defaults to thirty days (was one day). On the `sync` queue driver a stale page view's refresh runs after the response, no longer inside the request.
- The machine-mode app catalog is kept for thirty days (was one day). A stale catalog is served at once and read again in the background, where it was read in the request before. A person who left the organization sees the kept catalog once more before the route answers `401`.
- Refresh jobs use `background.queue_connection` / `background.queue` when their own setting is empty.

### Upgrade notes

- An app with a published `config/cbox-id-client.php` keeps the `decisions.max_age` written there (`86400` in files published before this release).
- The package now registers webhook handlers for the access-changing events, so those deliveries are queued (`ProcessCboxIdWebhook`) even in an app that registered none itself.
- Tests that relied on a stale kept decision or catalog being refreshed inside the request need `Illuminate\Support\defer()->invoke()` (or a queue worker) between the two reads.

## 0.19.6 — 2026-11-11

### Added

- Redirect mode for sign-in: `cbox-id-client.sign_in.mode` (`CBOX_ID_SIGN_IN_MODE`), `embedded` (the default, nothing changes) or `redirect`. In redirect mode `CboxId::signInRoutes()` registers the entry points of an app with no sign-in page: `/login` (named `login`), `/signup`, `/login/launch` and `/login/invitation` answer with a redirect to Cbox ID (authorization code + PKCE, `state`, `nonce`), and `/login/error` and `/login/signed-out` are the only pages. A link may carry `return_to` (a path in the app, kept as the intended URL), `organization`, `login_hint`/`email`, and on `/login` `prompt` and `idp_hint`. An Inertia visit gets `409` with `X-Inertia-Location`. A path set to `null` leaves that route to the app. `SignIn\SignInRoutes`, `SignIn\SignInMode`. Cookbook: "Sign in by redirect".
- `CboxId::signInFailed($e)` for the callback: redirects to the error page with only the error code, so a failed sign-in is never sent back to `/login`. A state mismatch starts over at `/login`.
- `/login` in redirect mode stops after three sign-ins came back to the callback within a minute (`sign_in.max_round_trips`) and shows the error page, so no callback can loop against a live Cbox ID session.
- `CboxId::signUp()` (`prompt=create`, never with an organization) and `CboxId::offersSignUp()` (from `prompt_values_supported`); `signUp()` is an ordinary sign-in when the instance does not offer sign-up. `Prompt::Create`.
- The notice view `cbox-id-client::sign-in.notice` (publish with the tag `cbox-id-client-views`, or set `sign_in.view`).

## 0.19.5 — 2026-11-11

### Changed

- With `CBOX_ID_API_URL` set, the management clients move to `{api_url}/v1` too: `CboxIdApi` (the generated environment, organization, account and platform clients, `request()` included) and `CboxIdManagement`. Each call goes to its `/v1` route (children addressed directly, `/organizations/{o}/members/{u}` as `/organization-memberships/{u}?organization_id={o}`), and the answer is read back into the `/api/v1` shape: list envelope, RFC 9457 problems and held approvals as before, and every `id`, `*_id` and `*_ids` as the bare ULID, so ids still match token claims and stored ids. Ids are accepted prefixed or bare. Calls whose `/v1` answer drops something stay on `/api/v1`; `Management\Transport\V1RouteTable::STAYS` names them. Without `CBOX_ID_API_URL`, nothing changes.

### Fixed

- With `CBOX_ID_API_URL` set, the ids the SDK hands to app code are the raw ones, as on `{issuer}/api/v1` and in tokens: `PipeToken::$userId` (the `/v1` API answers `usr_01J…`; it is the person's `sub`) and `$connectionId`, and the `ServiceConnection::$id` that `connect()` returns. An app that compares or stores them sees the same value whichever API answered.

## 0.19.4 — 2026-11-11

Cbox ID v3, additive: an app bumps without changing anything, and keeps working while
Cbox ID moves to `api.cboxid.com/v1`, `id.*` event names, prefixed ids and the new scope
names.

### Added

- `CBOX_ID_API_URL` (`cbox-id-client.api_url`). Empty (the default), nothing changes. Set (`https://api.cboxid.com`), the app catalog, manifest push, service connections and pipe leases go to `{api_url}/v1` with the `/v1` paths: `/v1/pipe-leases` (provider in the body), service connections created with `PUT`, checked with `/inspect` instead of `/status` and leased from `/lease`. A person's catalog grant is still only sent to the origin it was issued for. Sign-in and every `/oauth` endpoint stay on the issuer. `Support\ApiUrl`.
- `CBOX_ID_ORGANIZATION_KEY` (`management.organization_key`), read before `CBOX_ID_WORKSPACE_KEY`. `CboxIdApi::organization()` / `organizationAs()` and `Management\OrganizationClient` (a `WorkspaceClient`, bound in the container).
- Webhooks: the old event names and the `id.*` names (`id.organization.member_added`; `user.login` is `id.user.signed_in`) are one event. A handler registered for either runs for both, once. `WebhookEvent::is()`, `eventType()` and the user-properties events read both. `Webhooks\EventNames`, `EventType::idName()`, `EventType::fromName()`.
- The receiver is also mounted at `/webhooks/cbox-id` next to `/cbox-id/webhooks` (named `cbox-id.webhooks.alias`), when the configured path is either of them.
- The catalog reads the `/v1` list envelope (`object: "list"`, top-level `revision` and `refresh_after`) and today's (`meta.*`), an `unavailable` list in either, and `available` as the name of `enabled`. `hue` may be a cbox-ui hue token (`violet`).
- Prefixed ids (`org_01J…`) are read wherever the SDK compares ids: service connections, the catalog grant. `WebhookEvent::$organizationId` is always the raw id (the token's `org_id`); `WebhookEvent::id($key)` reads any id that way. `Support\PublicId`.
- Scopes in either spelling (`account:apps:read` or `id:my-apps:read`) satisfy each other where the SDK checks them, including `VerifiedToken::hasScope()` and required scopes in `AccessTokenVerifier`. The SDK still requests the old names. `Support\Scopes`.

### Deprecated

- `CboxIdApi::workspace()`, `workspaceAs()`, `WorkspaceClient` and `CBOX_ID_WORKSPACE_KEY`: use the organization names. They return the same client.

## v0.19.3 — 2026-11-10

### Added

- The shared shell's Organization level, `Shell\OrganizationLevel`, when `cboxdk/laravel-console-kit` is installed (suggested, not required; the binding is guarded with `interface_exists`). It reads the person's organizations from the app's local `Contracts\OrganizationDirectory`, never from Cbox ID on a page. "New organization" creates it through the management API with the person as Owner and answers `{id, detailsUrl}`. It is offered only with a management key and outside a support session; otherwise the menu has no "New organization" and the endpoint answers `403`.
- `Contracts\OrganizationDirectory`, bound to `Shell\SessionOrganizationDirectory` (the `organizations` claim of the sign-in). That default is for local work and tests and logs a warning elsewhere; production apps bind one over their webhook mirror.
- `HttpManagementClient::isConfigured()`.
- `cbox-id.org-url` middleware (`Http\BindOrganizationFromUrl`): the URL's `/orgs/{slug}` decides the organization. A slug the directory does not know refreshes the sign-in once, then is a `404`; another organization of theirs re-binds the session through `switchOrganization()` and returns to the same URL (`409` + `X-Inertia-Location` for Inertia). Only GET and HEAD page loads make a round trip; anything else gets `409 {error: "organization_rebind", location}` and the session is left alone. A support session, or a re-bind that came back still bound elsewhere within a minute, is a `403`.
- `cbox-id-client.shell` config: `route_parameter`, `organizations_path`, `details_path`.
- The app catalog exposes `purpose`, `hue`, `admission_url` and `enabled` per app, and, with `?include=available`, apps the organization does not have yet (`enabled: false`, with `admission_url` instead of `launch_url`). Without it the answer holds only enabled apps, as before.

### Changed

- An app's `launch_url` in the catalog is now `?string`: `null` only for an app that is not enabled, which is sent only with `?include=available`. A catalog an older version cached is read again.

## [0.19.2] - 2026-11-10

### Changed

- The app catalog reads the person's catalog with the app's own machine token by default (`app_catalog.mode`, `CBOX_APP_CATALOG_MODE=machine`): `GET {issuer}/api/v1/app-catalog/for-user?user_id=…&organization_id=…` with the cached `client_credentials` token for `app_catalog:resolve`, through `CBOX_INTERNAL_ROUTES` when set, with a 1 s connect and 2 s total timeout. The switcher no longer needs a sign-in hop or a reconnect: nothing per person is kept in the session. The 0.19.0 grant flow failed in production when a login callback was aborted, and for sessions from before 0.19 that had no token to renew with.
- Answers are cached per issuer, client, person and organization in the catalog's cache store, fresh for `refresh_after` (at least 60 s). The last good answer is kept for 24 h and served (`200`, `refresh_after` 30) when Cbox ID errors, rate-limits or times out. With no earlier answer the route answers `503 {error: "catalog_unavailable"}`. A `404` from Cbox ID (the person is no longer an active member) answers `401 {signin_url}`. A refused machine token is dropped and asked for again once.
- In machine mode, logins no longer ask for `account:apps:read`, and `authenticate()` keeps no login or refresh token for the catalog. `rememberAppCatalogSignIn()` returns `false`.
- While Cbox ID has not given the client `app_catalog:resolve` (the token request is refused with `invalid_scope` or `unauthorized_client`, or the endpoint answers `403` `insufficient_scope`/`invalid_scope`), a read falls back to the grant flow. The warning is logged at most once an hour, and the machine read is retried after five minutes. While the fallback has been used within the hour, sign-ins prepare a grant again, so the fallback can actually get one.
- `CBOX_APP_CATALOG_MODE=grant` keeps the 0.19.0 behaviour.

### Fixed

- The app catalog's sign-in loop guard was set when the catalog answered `401`, not when a sign-in happened, so a poll the page did not follow left the person on `503` for five minutes. It is now set when `/apps/signin` is opened, or when a grant-mode sign-in completes, which covers an app's own launch route. Inside five minutes of that the route answers `503`; after that it answers `401` again.
- `CboxId::appCatalogRoutes()` no longer builds the identity client while routes load, so a test that sets the Cbox ID config after the routes are loaded gets that config.

## [0.19.1] - 2026-11-10

### Added

- CIBA ping mode: `BackchannelAuthentication::start()` takes an optional `clientNotificationToken`, sent as `client_notification_token` (at most 1024 characters, refused locally beyond that). Cbox ID requires it from a client an operator registered for ping (laravel-id 2.3), and sends it as `Authorization: Bearer …` with `{"auth_req_id": "…"}` to the client's notification endpoint when the person answers. Poll-mode callers are unchanged. `FakeBackchannelAuthentication` records it.

## [0.19.0] - 2026-11-10

### Added

- App catalog module (`Cbox\Id\Client\AppCatalog`), replacing the copy every Cbox app kept in `app/Chrome`. `CboxId::appCatalogRoutes()` registers `GET /apps/catalog` (JSON `{apps, revision, refresh_after}` in Cbox ID's order), `/apps/authorize`, `/apps/callback` and `/apps/signin`.
- With `app_catalog.enabled` (`CBOX_APP_CATALOG_ENABLED`), logins also ask for `account:apps:read`, and `authenticate()` seals the login access token (until it expires) and the refresh token (when there is one) into the session. No extra call to Cbox ID: the callback stays an SSO hop. `CboxId::rememberAppCatalogSignIn($user)` does the same for a `CboxUser` built another way.
- The catalog route gets a grant on the server when it is missing or within five minutes of expiry: exchange the login token while it is valid (RFC 8693, DPoP-bound) and drop it; otherwise refresh the person's tokens, store the rotated refresh token, and exchange the new access token. It runs under a cache lock per session, and reads the newest rotated token from the cache, so a spent refresh token is never presented. When only a sign-in can help it answers `401 {signin_url}` (your app's sign-in with `return_to` and `organization`), at most once per five minutes; when Cbox ID is down, `503 {error: catalog_unavailable}`.
- `Contracts\ResolvesAppCatalogContext` decides whose catalog a request reads. The default is the session's signed-in identity; bind your own when the URL names the organization.
- Grants are kept only when signed for exactly this person, organization and client, with no `act`, exactly `account:apps:read`, audience `{issuer}/mcp` and our DPoP key. The cookie session driver is refused. `Logout` forgets the grant and the refresh token.
- `offline_access` is not added for you. Without it Cbox ID issues no refresh token: the first grant still comes from the login token, but an expired grant means one trip through sign-in instead of a server-side renewal.

## [0.18.2] - 2026-11-10

### Added

- `PersonalAppCatalog` passes each app's `icon_dark_url` through next to `icon_url`, with the same check that it is an HTTPS URL on the issuer. `null` when the app has no dark icon. Cbox ID's catalog is the one source of every app's light and dark icon; apps render those instead of keeping their own copy.

## [0.18.1] - 2026-11-10

### Added

- `internal_routes` (`CBOX_INTERNAL_ROUTES`): `public-host=internal-base-url` pairs. An HTTPS request on port 443 to a listed host goes to its in-cluster address instead, with the same path and query, the public `Host`, and `X-Forwarded-Proto: https`, `X-Forwarded-Host` and `X-Forwarded-Port: 443`. It is a global request middleware on Laravel's HTTP client, so it covers this package's calls and the application's own `Http::` calls. The issuer, discovery and token `iss`/`aud` checks keep using the public URL. Internal hosts must end in `.svc` or `.svc.cluster.local`; other entries are ignored with a logged warning. Empty (the default) changes nothing.

## [0.18.0] - 2026-11-09

### Added

- `Contracts\KeptPermissionDecisions` (bound to `Decisions\KeptDecisions`): Cbox ID's permission decisions, kept in the cache so pages render from local data and keep rendering while Cbox ID is down. A page view (GET, HEAD) gets the kept answer at once, even a stale one, and a queued `Decisions\RefreshKeptDecision` asks again. A change (POST, PUT, PATCH, DELETE), a call with `acting: true`, and a call outside an HTTP request ask Cbox ID now when the answer is stale. Yes and no are both kept, as plain arrays checked on read. It fetches its own `decisions:read` machine token and asks once more with a new one after a 401. `refresh()` and `forget()` for asking now and dropping an answer.
- `decisions.fresh_for` (30 s), `decisions.max_age` (one day), `decisions.store`, `decisions.queue_connection` and `decisions.queue` config.
- `http_connect_timeout` (`CBOX_ID_HTTP_CONNECT_TIMEOUT`, default 3 s): every HTTP call the package makes now has a connect timeout as well as its overall timeout. The management clients take an optional `connectTimeout` constructor argument.

### Changed

- A machine token that lives under two minutes is kept for half its life instead of not at all.
- A 401 from a pipe lease or a service-connection call drops the kept machine token, so the next call asks for a new one.
- `PermissionDecisions::check()` is unchanged: it still asks Cbox ID on every call.

## [0.17.1] - 2026-11-09

### Fixed

- `machineToken()` no longer asks Cbox ID for a new token on every call. It keeps each token in the app's cache, encrypted with the app key, until 60 seconds before it expires (from the token's `exp`, else `expires_in`, else 240 seconds; at most an hour), and fetches under a cache lock so concurrent workers ask once. Cbox ID throttles token requests per source address, so per-request tokens from one app caused 429s for every app behind the same address. Entries that cannot be decrypted are dropped and fetched again.

### Added

- `forgetMachineToken($scopes, $resource)` drops a cached token, for when an API refuses it.
- `token_cache.enabled` (`CBOX_ID_TOKEN_CACHE`, default on) and `token_cache.store` (`CBOX_ID_TOKEN_CACHE_STORE`, default store) config.
- `IdentityClient` takes an optional fourth constructor argument, a `Support\MachineTokenCache`. A client built by hand without one caches nothing, as before.

## [0.17.0] - 2026-11-08

### Added

- `BackchannelAuthentication` (OpenID CIBA, poll mode) and `DeviceAuthorization` (RFC 8628) start a request, poll the token endpoint and wait for tokens. They discover endpoints from the RFC 8414 metadata, honour `interval` and `slow_down`, carry `resource` (RFC 8707) through to the token request, and return a typed `TokenResult`.
- Typed exceptions for each refusal: `AuthorizationDenied`, `AuthorizationExpired`, `InvalidGrant`, `InvalidTarget`, `InvalidClient`, `UnknownUser`, `InvalidBindingMessage`, `GrantRateLimited` (429 with `retryAfter`) and `GrantTimedOut`, all under `GrantFailed`.
- `ClientAuthentication` for `client_secret_basic`, `client_secret_post`, `private_key_jwt` (RS256 or ES256, a fresh assertion per request) and public clients, configured under `client_authentication`.
- `Testing\FakeTimer`, so tests of the blocking wait finish at once.
- `CboxId::fake()->backchannelAuthentication()` and `->deviceAuthorization()` return scripted fakes (`pending()`, `approve()`, `deny()`, `expire()`, `throttle()`) with `assertStarted()` and `assertPolled()`. Unscripted, they never grant.

## [0.16.1] - 2026-11-07

### Fixed

- Regenerate the production SBOM from the canonical PHP 8.4 / Testbench 11 dependency resolution, including `symfony/polyfill-time`. Runtime APIs and authorization behavior are unchanged. The published 0.16.0 tag remains immutable.

## [0.16.0] - 2026-11-07

### Upgrade

Workspace team.remove now requires a body with roles_version. Send role arrays and current versions for member writes; refresh on conflict. Environment access writes require environment_access_version. Custom Management implementations must implement invitation and replaceAppRoles. No ownership transfer through ordinary role assignment.

### Added

- Atomically replace one app's manually assigned member roles with an optimistic version check. Other app assignments and organization membership remain unchanged.
- Read an invitation's accepted subject and timestamp from the management API so apps can bind local resource grants to verified acceptance.
- Service connection management and leasing, with typed failures and an offline test fake.
- Generated management resources for staged role definitions, app-role replacement and user property namespaces.

### Changed

- Workspace `team.remove()` now requires a body containing `roles_version` and removes native ID app roles only. Role edits require multiple `roles` plus `roles_version`; environment grants use an independent `environment_access_version`.
- Custom implementations of `Management` must implement the new `invitation()` and `replaceAppRoles()` methods.
- Manifest receipts must match the submitted client, version and full checksum, with valid change flags and non-negative publication counts.
- Manifest publication validates complete permission and role definitions before sending them, and refuses redirects or an insecure production endpoint.
- Permission gates require a current app-scoped decision instead of relying on stored token claims.

## [0.15.4] - 2026-11-05

### Added

- Versioned shared user property reads and patches through `UserProperties`, with typed documents, sanitized errors and a test fake.
- Verified preference and metadata webhooks dispatch `UserPropertiesUpdated` on the webhook worker for app-owned cache sync and private broadcasts. Invalid property payloads are rejected before queuing; existing handlers remain supported.
- Personal app catalog reads and server-held DPoP keys for delegated resource authorization, plus directory revision metadata.
- Integration recipes for private browser sync, duplicate delivery, version reconciliation and reconnect recovery.

## [0.15.3] - 2026-11-04

### Added

- `PermissionDecisions` queries current app-scoped RBAC through Cbox ID's decision endpoint. The client binds responses to the requested subject, organization, configured app and exact permission set, refuses malformed responses and redirects, and makes no local authorization cache.
- `PermissionDecision` exposes explicit per-permission results and current organization membership. `CboxId::fake()->permissionDecisions()` supplies default-denying outcomes and records only token hashes for consumer tests. Authentication and resource ownership remain the consuming application's responsibility.

## [0.15.2] - 2026-11-04

### Added

- `ResourceAuthorizationClient` acquires a dedicated API bearer for an already authenticated person, separately from the existing OIDC login. It uses PKCE S256 and independent ten-minute session transactions, checks the expected subject and organization plus exact resource audience, client, scopes, signature and expiry, and never calls issuer-only UserInfo.
- `ResourceAuthorizationResult` exposes expiry, organization, subject and server-bound context with a private bearer accessor. State is JSON-session-compatible; server-side sessions and blocked authorize/callback routes are required. Browser-visible callbacks never carry API credentials.
- Integration documentation and tests for simultaneous tabs, replay, stale state, malformed URLs, cookie-session refusal, signature failures and cross-identity tokens. Existing `IdentityClient` methods are unchanged.

## [0.15.1] - 2026-10-28

### Added

- `IdentityClient::redirect()` takes a trailing optional `idpHint` (`google`, `github`), sent as `idp_hint`. Cbox ID then skips its sign-in page and sends a signed-out person straight to that provider, for an app that draws its own social buttons. An instance without it, or a provider the page would not offer, shows the sign-in page as before.

## [0.15.0] - 2026-10-10

Needs laravel-id 1.24 / the Cbox ID release with feature flags, fine-grained
authorization, Pipes and SMS as a second factor. Against an older instance the new claim
reads as absent (every feature off) and the new endpoints answer 404.

### Added

- **Feature flags.** `featureFlags()` and `hasFeature($key)` on `CboxUser`,
  `VerifiedToken` and the session `Identity` (new `Contracts\HasFeatureFlags`, with
  `HasFeatureFlags::SCOPE`), read from the `feature_flags` claim — `null` when the scope was
  not requested, `[]` when nothing is on, and never on for a malformed claim. The session
  identity now remembers `feature_flags`.
- `cbox-id.feature:key[,key…]` route middleware (all must be on; a flag that is off answers
  404), with a short `feature:key` alias, and a `@feature('key')` … `@else` … `@endfeature`
  Blade directive. Both short names are configurable under `feature_flags` (or `null` to
  skip — Laravel Pennant also registers `@feature`); an alias the application already has
  is never replaced.
- `CboxId::fake()->actingAs(featureFlags: […])` and `signIn(featureFlags: […])`.
- **Pipes.** `CboxId::leasePipeToken($provider, $purpose, $userId, $accessToken)` leases a
  fresh token for a person's connected account (as the app with a `vault.lease` machine
  token, or with a token you hold) and returns a `PipeToken`. Refusals are typed under
  `PipeLeaseFailed`: `PipeNotConnected` and `PipeReauthorizationRequired` carry
  `connectUrl` (and `connectUrlWith($clientId, $returnTo)`), `PipeTemporarilyUnavailable`
  carries `retryAfter`, `PipeLeaseDenied` is the 403. `CboxId::pipeConnectUrl()` and
  `redirectToPipeConnect()` build the hosted connect page.
- `FrontendClient::config($organization)`: the sign-in document for one organization (by
  id or slug), whose `social` list is exactly what that organization's hosted page offers.
  Each organization is cached on its own. `FrontendConfig::$methods` and `offers()` say
  whether passkeys and magic links are switched on.
- Management clients regenerated from the current specs (Cbox ID wave 10): `featureFlags`
  (including `evaluate(['user_id' => …, 'organization_id' => …])`), `fga` (`check`,
  `checkBatch`, tuples write/delete/list, resources and subjects lists, schema
  get/update/validate, with `consistency_token` on every read), `pipes` (setup, grants,
  connections), `radar`, `signin->sms`, the environment sign-in methods (`signin->social`
  update, enable, disable, inherit and offered; `environment_wide` / `organization_id` on
  social set; the auth policy's method fields), `branding->appearance->set()` taking the
  logo and favicon as base64 data URIs, `users->mfa->sms->remove()`, the HRIS directory
  routes, and on the account plane `mfa->sms->remove()` and `pipes->disconnect()`.
  `Fga\FgaTuple::format()` / `check()` write the tuple notation the batch check takes.

### Changed

- The generator reads an action's own `202 Accepted` body (documented as `oneOf` it and the
  approval body), so `$env->directories->sync()` now returns the `Directory`.

## [0.14.0] - 2026-10-08

### Added

- **Typed management clients, generated from the server's OpenAPI documents** —
  `Management\EnvironmentClient`, `WorkspaceClient`, `PlatformClient` and `AccountClient`,
  the PHP twin of id-js's management client. Methods are the server's action names
  (`$env->apps->secrets->rotate($id, [...])`), path parameters first, then a body or query
  array with a PHPStan-checked shape, then `CallOptions`. Results are readonly schema
  objects in an `ApiResponse`; paged lists return a `Page` and have a lazy `…All()`
  generator. Each plane's `Operations` table lists every action's method, path, scope and
  danger.
- The runtime under them (`Management\Transport`): management-key (plane-checked) or
  access-token / token-provider auth; `Cbox-Environment` for a root-host token; an
  `Idempotency-Key` on every write, reused on safe retries (network, 5xx, 429,
  `409 idempotency_in_progress`; `Retry-After` honoured) and a `replayed` flag; the approval
  flow (`202 approval_required` → `onApprovalRequired` → poll on the same origin only →
  repeat with `Cbox-Approval`), with `ApprovalDenied` / `ApprovalExpired` and
  `CallOptions::returnPendingApproval()`.
- `Exceptions\CboxIdApiException` (status, error, message, errors, requestId — the body's
  `request_id`, else `X-Request-Id` — and retryAfter), `ManagementNetworkException`,
  `UnexpectedResponse`.
- **Audit Logs helpers**: a buffered `AuditLogger` (batches of up to 100, one idempotency key
  per batch, flushed when the app terminates), `AuditLogs::export()` that waits for a CSV
  export, and `AuditChain::verify()` — byte-compatible with the server's canonical JSON,
  proven against the shared cross-SDK fixture.
- **Laravel**: the `CboxIdApi` facade (`environment()`, `workspace()`, `environmentAs()`,
  `workspaceAs()`, `platform()`, `account()`, `auditLogs()`, `auditLogger()`),
  `EnvironmentClient` / `WorkspaceClient` / `AuditLogger` container bindings, the
  `ManagementApprovalRequired` event, and `management.workspace_key`, `root_url`, `retries`,
  `timeout`, `approval_poll_interval` config (`CBOX_ID_WORKSPACE_KEY`, `CBOX_ID_ROOT_URL`, …).
- **Standard Webhooks verification**: `CboxId::verifyStandardWebhook()` and
  `Webhooks\StandardWebhookSignature` (`verify()`, `sign()`, `secretFor()`), tested against
  the specification's vector. The webhook receiver accepts deliveries signed either way with
  the one configured secret (a hex Cbox secret is converted as Cbox ID converts it).
- `composer generate` (`bin/generate-management`, with `--check` and `--fetch plane=url`)
  and the four specs vendored in `openapi/` from cbox-id `integration/wave-7`. The suite fails
  when the generated code is stale, and snapshots the generated surface.

### Changed

- The existing environment management client's contract test now reads the vendored
  `openapi/environment.yaml` (wave-7) instead of its own older copy.

## [0.13.0] - 2026-09-24

The tenancy and authorization layer: what every consuming app was writing by hand.

### Added

- **Tenancy on every principal.** `CboxUser`, `VerifiedToken`, the new `VerifiedApiKey`
  and the session `Identity` implement `Contracts\Principal`: `organization()` (id,
  name and the `org_role` tier as `Enums\OrganizationRole`), `roles()`, `permissions()`,
  `hasPermission()`, `hasRole()`, `actor()` / `isSupportSession()` (RFC 8693 `act`), and
  `organizations()` from the `organizations` scope.
- **Session identity.** `authenticate()` remembers an allow-listed claim subset (never
  tokens) in the session, bound to the local user your callback logs in and forgotten on
  logout or a different login. `CboxId::principal()`, `CboxId::currentOrganization()`,
  `rememberIdentity()`, `forgetIdentity()`.
- **Middleware**: `cbox-id.org[:tier]`, `cbox-id.permission:a,b`, `cbox-id.api-key[:perm]`,
  `cbox-id.configured[:keys]`.
- **Permission gate** (opt-in, `CBOX_ID_GATE=true`): `feature:action` abilities answered
  from Cbox ID permissions for `@can`, `can()` and `authorize()`. Only ever grants.
- **Organization selection**: `redirect(organization:, organizationHint:)`, the
  `select_organization` / `create_organization` prompts (`Enums\Prompt`),
  `switchOrganization()`, `selectOrganization()`, `createOrganization()`. A switch that
  comes back bound to another organization is refused.
- **`refresh()`** — the refresh-token grant, with the JavaScript SDK's behaviour.
- **Environment management client** (`Contracts\Management`, `CboxIdManagement`):
  organizations, members, ownership transfer, invitations with roles and `return_to`,
  role assignments (by id, or manifest key + client id), environment (staff) roles, apps
  and blueprints, APIs, API keys and support sessions — typed request and response
  objects, typed errors (`ManagementApiException`, `ResourceNotFound`,
  `ValidationFailed`), and a contract test against cbox-id's OpenAPI document.
- **Customer API keys**: `CboxId::verifyApiKey()` against `POST /oauth/api-keys/verify`,
  briefly cached (`CBOX_ID_API_KEY_CACHE_TTL`), and the `cbox-id.api-key` middleware.
- **`CboxId::fake()`**: `actingAs()`, `signIn()`, real signed `token()`s, an in-memory
  management API with assertions, and in-memory API keys.
- **Webhooks**: `WebhookEvent::$sequence`, and `Webhooks\EventType` with the full event
  catalogue; `on()` accepts it.
- **Config**: `CBOX_ID_SCOPES`, `session.remember`, `authorization.gate`,
  `organizations.picker`, `management.key` / `management.url`, `api_keys.cache_ttl`.
- `Exceptions\CboxIdException`, the base of everything the SDK throws.
- `CboxId::apiKeysUrl()` / `redirectToApiKeys()` — the hosted page where a person makes
  API keys for your app (`/account/api-keys`, this app preselected, a link back).
- **Back-channel logout** (OIDC Back-Channel Logout 1.0, opt-in with
  `CBOX_ID_BACKCHANNEL_LOGOUT=true`): a receiver that validates logout tokens strictly
  (§2.6) and ends the matching local sessions — destroyed at once on database/redis/
  cache-backed drivers, signed out on the next request everywhere else — plus the
  `cbox-id.session` middleware and the `BackchannelLogoutReceived` event.
- **Staff roles** in the manifest: `'tenant_assignable' => false` on a role.
- `ManifestPublisher::checksum()` — the canonical checksum Cbox ID computes, asserted
  against the shared cross-SDK fixture.

### Fixed

- `account_path` defaulted to `/settings`, the organization's settings page on Cbox ID;
  it is now `/account`, the person's own area (`CBOX_ID_ACCOUNT_PATH`).

- An empty issuer surfaced as Guzzle's "URI must include a scheme" 500. It is now
  `NotConfigured` — naming the key and its environment variable — rendered as a 503.
- The callback dropped `error_description`; `AuthenticationFailed` now carries it.
- The manifest `version` was a hash of the config as written, so it changed when the
  config was reordered and matched no other SDK. It is now the canonical checksum's first
  16 characters, the same as every other SDK.
- `VerifiedToken::organizationOrFail()` threw a bare `RuntimeException` (a 500); it now
  throws `OrganizationRequired`, a 403 with a reason.

See [UPGRADING.md](UPGRADING.md).
