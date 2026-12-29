<?php

declare(strict_types=1);

return [

    /*
     * The base URL (issuer) of the Cbox ID instance you authenticate against, e.g.
     * https://id.acme.com. The SDK discovers every endpoint (authorize, token,
     * userinfo, jwks, end-session) from `{issuer}/.well-known/openid-configuration`,
     * so this is usually the only endpoint you configure.
     */
    'issuer' => env('CBOX_ID_ISSUER'),

    /*
     * The origin of Cbox ID's `/v1` API, e.g. https://api.cboxid.com. Empty (the default),
     * the SDK's own API calls — app catalog, manifest push, service connections, pipe
     * leases — go to `{issuer}/api/v1` exactly as before. Set, they go to
     * `{api_url}/v1/…`. Sign-in and the other protocol endpoints stay on the issuer.
     */
    'api_url' => env('CBOX_ID_API_URL'),

    /*
    |---------------------------------------------------------------------------
    | Audience — this API's own resource identifier
    |---------------------------------------------------------------------------
    |
    | What an access token must be addressed to before this application will
    | accept it. Cbox ID binds every access token to a resource (RFC 8707/9068),
    | so a token minted to be spent elsewhere is refused here rather than honoured
    | because both services trust the same issuer.
    |
    | Give production and sandbox DIFFERENT values and the separation is enforced
    | by the signature instead of by a convention beside it: a sandbox token
    | simply cannot be spent against production.
    |
    | Left empty it falls back to the issuer, which is what Cbox ID stamps when no
    | resource was requested — so an application that has not thought about this
    | still verifies rather than rejecting everything.
    |
    */

    'audience' => env('CBOX_ID_AUDIENCE'),

    /*
     * Your OAuth client credentials, registered on the Cbox ID instance. The secret
     * is required for confidential clients (server-side apps) and for machine tokens,
     * introspection and revocation.
     */
    'client_id' => env('CBOX_ID_CLIENT_ID'),
    'client_secret' => env('CBOX_ID_CLIENT_SECRET'),

    /*
     * Your app's callback URL — must exactly match one registered on the client.
     */
    'redirect' => env('CBOX_ID_REDIRECT'),

    /*
     * A PUBLISHABLE key, for reading the browser-facing Frontend API — the environment's
     * public sign-in configuration and the current session. It is the opposite of the
     * secret above: public on purpose, safe in a page, and useful only from the origins
     * its owner listed against it in the console (Developers → Frontend keys).
     *
     * Optional. Set it when you render your own sign-in box and want it to carry the
     * environment's own branding and social buttons rather than hard-coding them.
     */
    'publishable_key' => env('CBOX_ID_PUBLISHABLE_KEY'),

    /*
     * How long the public sign-in configuration is cached, in seconds. It decides layout
     * and changes when somebody edits it in the console, so this is short: long enough
     * that a page render is not a network call, short enough that flipping a provider on
     * shows up while somebody is still looking at the console.
     */
    'frontend_cache_ttl' => env('CBOX_ID_FRONTEND_CACHE_TTL', 60),

    /*
    |---------------------------------------------------------------------------
    | Scopes requested at login
    |---------------------------------------------------------------------------
    |
    | Space- (or comma-) separated in CBOX_ID_SCOPES. `openid` is required for an
    | id_token. Add, when you need them — each must be allowed on your app in
    | the console, or the login comes back with `invalid_scope`:
    |
    |   organizations   every organization the person belongs to, for a switcher
    |                   (`$user->organizations()`). Not needed to act FOR one:
    |                   `org`, `org_name` and `org_role` come with every token.
    |   offline_access  a refresh token, so `CboxId::refresh()` can renew access
    |                   without sending the person back through a login.
    |   groups          your app's roles on the id_token too, for consumers that
    |                   read only the id_token.
    |
    */

    'scopes' => array_values(array_filter(preg_split('/[\s,]+/', (string) env('CBOX_ID_SCOPES', 'openid profile email')) ?: [])),

    /*
    |---------------------------------------------------------------------------
    | Where people sign in
    |---------------------------------------------------------------------------
    |
    | `mode` — `embedded` (default): your app has its own sign-in page and the SDK
    | registers nothing. `redirect`: your app has no sign-in page. With
    | `CboxId::signInRoutes()` in `routes/web.php`, `/login`, `/signup`, the launch
    | and the invitation entry answer with a redirect to Cbox ID's hosted sign-in
    | (authorization code + PKCE) and the person comes back to your callback.
    | Passwords and passkeys never reach your origin, and with a live Cbox ID
    | session the round trip shows nothing.
    |
    | A `*_path` set to null is not registered: keep your own route there. `home`
    | is where a person who is already signed in lands when they open `/login`,
    | and where a sign-in with no intended URL ends. `guard` is the auth guard
    | that says whether somebody is signed in (null: the default guard).
    |
    | `view` draws the two pages that remain: a failed sign-in and "you are signed
    | out". `max_round_trips` is how many sign-ins may come back within a minute
    | before `/login` shows the error page instead of starting another.
    |
    */

    'sign_in' => [
        'mode' => env('CBOX_ID_SIGN_IN_MODE', 'embedded'),
        'login_path' => '/login',
        'signup_path' => '/signup',
        'launch_path' => '/login/launch',
        'invitation_path' => '/login/invitation',
        'error_path' => '/login/error',
        'signed_out_path' => '/login/signed-out',
        'middleware' => ['web'],
        'guard' => null,
        'home' => '/',
        'view' => 'cbox-id-client::sign-in.notice',
        'max_round_trips' => 3,
    ],

    /*
    |---------------------------------------------------------------------------
    | Remembering who signed in
    |---------------------------------------------------------------------------
    |
    | After `authenticate()`, the SDK keeps what the rest of the session needs —
    | subject, organization and tier, roles, permissions, support actor — in the
    | Laravel session (never the tokens). That is what `CboxId::principal()`,
    | the permission gate and the `cbox-id.org` / `cbox-id.permission`
    | middleware read. It is bound to the local user your callback logs in, and
    | forgotten on logout. Turn off if you keep this yourself.
    |
    */

    'session' => [
        'remember' => (bool) env('CBOX_ID_REMEMBER_IDENTITY', true),
    ],

    /*
    |---------------------------------------------------------------------------
    | App catalog (Switch app)
    |---------------------------------------------------------------------------
    |
    | The person's apps, read from Cbox ID and served by
    | `CboxId::appCatalogRoutes()` as same-origin JSON for the app switcher.
    |
    | `mode` — `machine` (default): the app reads each person's catalog with its
    | own client-credentials token (scope `app_catalog:resolve`), cached in the
    | app's cache and served from there when Cbox ID is slow or down. Nothing
    | is kept in the session and nobody is sent to sign in for it, unless the
    | person has left the organization. While Cbox ID has not given the client
    | `app_catalog:resolve` yet, reads fall back to `grant` and a warning is
    | logged once an hour.
    |
    | `grant` — the 0.19.0 flow: sign-in also asks for `account:apps:read`, the
    | callback seals the login token (and the refresh token, with
    | `offline_access`) into the session, and the catalog route exchanges it
    | for a per-person grant and renews it on the server, or sends the page to
    | sign in. Needs a server-side session driver.
    |
    | `signin_route` — a route name of your own sign-in launch to use instead
    | of the SDK's `cbox-id.apps.signin`. It is given `return_to` and
    | `organization` query parameters.
    |
    */

    'app_catalog' => [
        'enabled' => (bool) env('CBOX_APP_CATALOG_ENABLED', false),
        'mode' => env('CBOX_APP_CATALOG_MODE', 'machine'),
        'path' => env('CBOX_APP_CATALOG_PATH', '/apps/catalog'),
        'authorize_path' => '/apps/authorize',
        'callback_path' => '/apps/callback',
        'signin_path' => '/apps/signin',
        'signin_route' => env('CBOX_APP_CATALOG_SIGNIN_ROUTE'),
        // The catalog, authorize and callback routes need a signed-in person; the
        // sign-in route must not, because it is how a person signs in again.
        'middleware' => ['web', 'auth'],
        'signin_middleware' => ['web'],
        // Grant mode: renew this many seconds before the grant expires.
        'renew_before' => 300,
        // The cache that holds the machine-mode catalog (fresh for refresh_after,
        // kept thirty days and read again in the background once stale) and, in
        // grant mode, the renewal lock and the newest rotated tokens. It must support
        // locks and be shared by every web server.
        'cache_store' => env('CBOX_APP_CATALOG_CACHE_STORE'),
        // Machine mode: a sign-in queues the first read of the person's catalog, so
        // the switcher opens from a kept copy. False leaves it to the first open.
        'warm' => (bool) env('CBOX_APP_CATALOG_WARM', true),
    ],

    /*
    |---------------------------------------------------------------------------
    | Authorization
    |---------------------------------------------------------------------------
    |
    | `gate` — answer `feature:action` abilities from the principal's Cbox ID
    | permissions, so `@can('invoices:create')`, `$user->can(…)` and
    | `$this->authorize(…)` work with no policy per permission. A missing permission
    | denies. Checks with arguments also require an application gate or policy. Off by
    | default, because it adds a before-callback to every check you make.
    |
    */

    'authorization' => [
        'gate' => (bool) env('CBOX_ID_GATE', false),
    ],

    /*
    |---------------------------------------------------------------------------
    | Feature flags
    |---------------------------------------------------------------------------
    |
    | Read from the `feature_flags` claim — add `feature_flags` to `scopes` and give
    | the app that scope on its Scopes tab. `cbox-id.feature:key` is always
    | registered; these are the SHORT names: a `feature:key` route middleware and a
    | `@feature('key')` … `@endfeature` Blade directive. Set either to another
    | name, or null to leave it out — Laravel Pennant also registers `@feature`, and
    | a middleware alias your app already has is never replaced.
    |
    */

    'feature_flags' => [
        'middleware' => 'feature',
        'blade' => 'feature',
    ],

    /*
    |---------------------------------------------------------------------------
    | Organizations
    |---------------------------------------------------------------------------
    |
    | `picker` — when a browser session reaches a `cbox-id.org` route without an
    | organization, send it to Cbox ID's hosted organization picker (and back).
    | Off, it is a plain 403 instead. JSON requests always get the 403.
    |
    */

    'organizations' => [
        'picker' => (bool) env('CBOX_ID_ORGANIZATION_PICKER', true),
    ],

    /*
    |---------------------------------------------------------------------------
    | The shared shell (with cboxdk/laravel-console-kit)
    |---------------------------------------------------------------------------
    |
    | Where the shell's Organization level points. The URL standard puts the
    | organization behind `/orgs/{slug}`; `route_parameter` is the route parameter
    | that carries the slug. "New organization" lands on `details_path`, with
    | `{slug}` replaced by the new organization's slug.
    |
    */

    'shell' => [
        'route_parameter' => 'org',
        'organizations_path' => '/orgs',
        'details_path' => '/orgs/{slug}/settings',
    ],

    /*
    |---------------------------------------------------------------------------
    | Environment management API
    |---------------------------------------------------------------------------
    |
    | `key` is an ENVIRONMENT API key (`cbid_env_…`, console → Developers → API
    | keys) with the scopes your provisioning needs — `organizations:write`,
    | `members:write`, `invitations:write`, `roles:write`, … It can provision
    | every tenant in the environment: keep it server-side and out of logs.
    | `url` defaults to `{issuer}/api/v1`; the key only works on the host of
    | the environment it was minted for.
    |
    | The typed clients (`CboxIdApi::environment()`, `CboxIdApi::organization()`,
    | or `EnvironmentClient` / `OrganizationClient` from the container) read the
    | rest: `organization_key` is an ORGANIZATION key (`cbid_org_…`, or a
    | `cbid_ws_…` workspace key from before the rename) for the organization
    | plane, served at `root_url` — the platform root, which also serves the
    | platform plane. `CBOX_ID_WORKSPACE_KEY` is still read when
    | `CBOX_ID_ORGANIZATION_KEY` is not set; `workspace()` / `WorkspaceClient`
    | still work and are deprecated. Writes are retried `retries` times with the same
    | Idempotency-Key; `timeout` is seconds per attempt; an approval is polled
    | every `approval_poll_interval` milliseconds unless the server says.
    |
    */

    'management' => [
        'key' => env('CBOX_ID_MANAGEMENT_KEY'),
        'url' => env('CBOX_ID_MANAGEMENT_URL'),
        'organization_key' => env('CBOX_ID_ORGANIZATION_KEY', env('CBOX_ID_WORKSPACE_KEY')),
        // Deprecated: read when `organization_key` is empty.
        'workspace_key' => env('CBOX_ID_WORKSPACE_KEY'),
        'root_url' => env('CBOX_ID_ROOT_URL', 'https://api.cboxid.com'),
        'retries' => (int) env('CBOX_ID_MANAGEMENT_RETRIES', 3),
        'timeout' => (int) env('CBOX_ID_MANAGEMENT_TIMEOUT', 30),
        'approval_poll_interval' => (int) env('CBOX_ID_MANAGEMENT_APPROVAL_POLL_INTERVAL', 2000),
    ],

    /*
    |---------------------------------------------------------------------------
    | Customer API keys
    |---------------------------------------------------------------------------
    |
    | Keys YOUR customers mint for YOUR API, checked with `cbox-id.api-key` or
    | `CboxId::verifyApiKey()`. A live answer is cached this many seconds (never
    | past the key's expiry) — that is how long a revoked key keeps working.
    | 0 asks Cbox ID on every request.
    |
    */

    'api_keys' => [
        'cache_ttl' => (int) env('CBOX_ID_API_KEY_CACHE_TTL', 60),
    ],

    /*
    |---------------------------------------------------------------------------
    | Back-channel logout (OpenID Connect Back-Channel Logout 1.0)
    |---------------------------------------------------------------------------
    |
    | When a person signs out of Cbox ID — or an admin ends their sessions, or
    | they lose access — Cbox ID POSTs a signed logout token to this app and the
    | SDK ends their local sessions. Turn it on, then register
    | `{app_url}{path}` as the app's back-channel logout URI in the console.
    |
    | `cache_store` must be shared by every web server (redis, database,
    | memcached): it holds the replay cache, the sid→session index and the
    | revocation list. Sessions are destroyed immediately on the database,
    | redis and cache-backed session drivers (and `file` on ONE server); with
    | the `cookie` driver they end on the browser's next request instead.
    |
    | `remember_tokens` — Laravel's remember-me cookie is per user, not per
    | session: `subject` (default) cycles it when a logout ends every session
    | of a person, `always` also for a single-session logout, `never` leaves
    | it alone.
    |
    */

    'backchannel_logout' => [
        'enabled' => (bool) env('CBOX_ID_BACKCHANNEL_LOGOUT', false),
        'path' => env('CBOX_ID_BACKCHANNEL_LOGOUT_PATH', '/cbox-id/backchannel-logout'),
        'cache_store' => env('CBOX_ID_BACKCHANNEL_LOGOUT_CACHE'),
        'max_age' => (int) env('CBOX_ID_BACKCHANNEL_LOGOUT_MAX_AGE', 300),
        'destroy_sessions' => true,
        'remember_tokens' => env('CBOX_ID_BACKCHANNEL_LOGOUT_REMEMBER_TOKENS', 'subject'),
    ],

    /*
     * The path of the hosted account / profile page on the Cbox ID instance that
     * `profileUrl()` / `redirectToProfile()` send a signed-in user to (self-service
     * password, MFA, passkeys, sessions). A `return_to` is appended so the page can
     * offer a link back to your app.
     *
     * `/account` is the person's own account area. (Before 0.13 this defaulted to
     * `/settings`, which on Cbox ID is the ORGANIZATION's settings page.)
     */
    'account_path' => env('CBOX_ID_ACCOUNT_PATH', '/account'),

    /*
     * Machine token cache. `machineToken()` keeps each client-credentials token,
     * encrypted with the app key, until 60 seconds before it expires (at most an
     * hour), and fetches under a cache lock so concurrent workers ask once. Cbox ID
     * throttles token requests per source address, so apps that share an address
     * must not ask on every request.
     *
     * `store` is a cache store from config/cache.php; empty means the default
     * store. Use one every worker shares (redis, database). Set `enabled` to false
     * to ask Cbox ID on every call.
     *
     * A token in use is renewed before it expires, so a request finds a valid one:
     * the scheduled `cbox-id:refresh` renews every token with less than
     * `refresh_ahead` seconds left, and a request that finds one in its last two
     * minutes renews it after its response. A token nothing has asked for in
     * `keep_warm_for` seconds is no longer renewed.
     */
    'token_cache' => [
        'enabled' => (bool) env('CBOX_ID_TOKEN_CACHE', true),
        'store' => env('CBOX_ID_TOKEN_CACHE_STORE'),
        'refresh_ahead' => (int) env('CBOX_ID_TOKEN_REFRESH_AHEAD', 600),
        'keep_warm_for' => (int) env('CBOX_ID_TOKEN_KEEP_WARM_FOR', 604800),
    ],

    /*
    |---------------------------------------------------------------------------
    | Background refresh
    |---------------------------------------------------------------------------
    |
    | What the app keeps of Cbox ID (discovery, signing keys, machine tokens,
    | permission decisions, the app catalog, user properties) is refreshed outside
    | the request a person is waiting on.
    |
    | `schedule` — the package adds `cbox-id:refresh` to the app's scheduler, every
    | five minutes. It needs `schedule:run` (or `schedule:work`) to be running;
    | without it nothing breaks, requests refresh after their response instead.
    |
    | `queue_connection` / `queue` — where the refresh jobs run (empty means the
    | app defaults). On the `sync` driver they run after the response, never in it.
    |
    */

    'background' => [
        'schedule' => (bool) env('CBOX_ID_BACKGROUND_SCHEDULE', true),
        'queue_connection' => env('CBOX_ID_BACKGROUND_QUEUE_CONNECTION'),
        'queue' => env('CBOX_ID_BACKGROUND_QUEUE'),
    ],

    /*
    |---------------------------------------------------------------------------
    | UserInfo at sign-in
    |---------------------------------------------------------------------------
    |
    | `auto` — the callback skips the UserInfo call when the verified id_token
    | already carries what the requested scopes promise, and makes it otherwise.
    | `always` — call UserInfo on every sign-in, as before 0.19.7.
    |
    */

    'userinfo' => env('CBOX_ID_USERINFO', 'auto'),

    /*
    |---------------------------------------------------------------------------
    | Kept user properties
    |---------------------------------------------------------------------------
    |
    | `UserProperties\KeptUserProperties` keeps a person's shared properties
    | (`preferences`). A copy older than `fresh_for` seconds is still returned and
    | read again in the background; nothing older than `keep_for` is used. `store`
    | is a cache store every web server and worker shares (empty: the default).
    |
    */

    'user_properties' => [
        'fresh_for' => (int) env('CBOX_ID_USER_PROPERTIES_FRESH_FOR', 300),
        'keep_for' => (int) env('CBOX_ID_USER_PROPERTIES_KEEP_FOR', 2592000),
        'store' => env('CBOX_ID_USER_PROPERTIES_STORE'),
    ],

    /*
    |---------------------------------------------------------------------------
    | Kept permission decisions
    |---------------------------------------------------------------------------
    |
    | `KeptPermissionDecisions` keeps Cbox ID's answers, yes and no, so a page
    | renders from local data and keeps rendering while Cbox ID is down. An
    | answer is fresh for `fresh_for` seconds. After that a page view (GET, HEAD)
    | still gets it at once and a queued job asks Cbox ID again; a change (POST,
    | PUT, PATCH, DELETE) asks now. Nothing older than `max_age` (thirty days) is
    | used. A webhook that takes access away, or a back-channel logout, ends the
    | person's kept answers at once.
    |
    | `store` is a cache store every web server and worker shares (empty means
    | the default store). `queue_connection` and `queue` say where the refresh
    | job runs (empty means `background` below, then the app defaults).
    |
    */

    'decisions' => [
        'fresh_for' => (int) env('CBOX_ID_DECISIONS_FRESH_FOR', 30),
        'max_age' => (int) env('CBOX_ID_DECISIONS_MAX_AGE', 2592000),
        'store' => env('CBOX_ID_DECISIONS_STORE'),
        'queue_connection' => env('CBOX_ID_DECISIONS_QUEUE_CONNECTION'),
        'queue' => env('CBOX_ID_DECISIONS_QUEUE'),
    ],

    /*
     * HTTP timeout (seconds) for back-channel calls.
     */
    'http_timeout' => (int) env('CBOX_ID_HTTP_TIMEOUT', 10),

    /*
     * How long (seconds) any call to Cbox ID may spend opening a connection, next to
     * the timeout above. Short, so an unreachable Cbox ID fails a call in seconds
     * instead of holding a worker for the whole timeout.
     */
    'http_connect_timeout' => (int) env('CBOX_ID_HTTP_CONNECT_TIMEOUT', 3),

    /*
     * Route HTTPS calls to known public hosts inside the cluster instead of out
     * through the internet and back. `public-host=internal-base-url` pairs, comma
     * separated, e.g.
     *
     *   cbox.cboxid.com=http://cbox-id.cbox-id.svc.cluster.local
     *
     * Applies to every call made through Laravel's HTTP client, the application's own
     * included. The request keeps the public `Host` and gets `X-Forwarded-Proto`,
     * `X-Forwarded-Host` and `X-Forwarded-Port`. Internal hosts must end in `.svc` or
     * `.svc.cluster.local`; other entries are ignored with a logged warning. Empty
     * turns it off.
     */
    'internal_routes' => env('CBOX_INTERNAL_ROUTES', ''),

    /*
     * How this client authenticates at the token, CIBA and device endpoints
     * (`BackchannelAuthentication`, `DeviceAuthorization`). `method` is one of
     * client_secret_basic, client_secret_post, private_key_jwt or none; left empty,
     * a configured private key means private_key_jwt, a client secret
     * client_secret_basic, and neither a public client. `private_key` is the PEM
     * itself or a path to it; `key_id` is the `kid` registered with Cbox ID;
     * `algorithm` is RS256 or ES256.
     */
    'client_authentication' => [
        'method' => env('CBOX_ID_CLIENT_AUTH_METHOD'),
        'private_key' => env('CBOX_ID_PRIVATE_KEY'),
        'key_id' => env('CBOX_ID_KEY_ID'),
        'algorithm' => env('CBOX_ID_KEY_ALGORITHM', 'RS256'),
    ],

    /*
     * The discovery document and the JWKS. Fetched in a request once, then read from
     * the cache. A copy older than `cache_ttl` seconds is still used and fetched again
     * in the background (after the response that noticed, and by the scheduled
     * `cbox-id:refresh`), so a changed endpoint or a retired signing key is picked up
     * about `cache_ttl` after it changed. `cache_keep` is how long a copy may be used
     * at all when no refresh got through (seven days); past it, a request fetches.
     * A token signed with a key the kept JWKS lacks always forces a fetch at once.
     */
    'cache_ttl' => (int) env('CBOX_ID_CACHE_TTL', 3600),
    'cache_keep' => (int) env('CBOX_ID_CACHE_KEEP', 604800),

    /*
     * Authorization manifest — declare this app's ROLES and PERMISSIONS in code, and
     * `php artisan cbox-id:publish-manifest` (e.g. on deploy) pushes them to Cbox ID.
     * Cbox ID owns identity + assignment; your app owns what a role means. Assigned
     * roles then arrive in the token's `roles`/`permissions` claims for you to enforce.
     * Requires the app's client to hold the `apps.manifest` scope.
     *
     * Permissions are `feature:action` keys; each role grants a subset of them.
     */
    'authz' => [
        'permissions' => [
            // ['key' => 'invoices:create', 'description' => 'Create invoices'],
            // ['key' => 'invoices:read', 'description' => 'View invoices'],
        ],
        'roles' => [
            // ['key' => 'billing-admin', 'name' => 'Billing Admin', 'description' => 'Full billing access',
            //     'permissions' => ['invoices:create', 'invoices:read']],
            //
            // A STAFF role — yours, not your customers': `tenant_assignable => false` keeps it
            // out of every organization's role picker; it can only be granted
            // environment-wide (CboxIdManagement::grantEnvironmentRole()). Strictly a
            // boolean — anything else refuses the whole manifest.
            // ['key' => 'support', 'name' => 'Support', 'tenant_assignable' => false,
            //     'permissions' => ['invoices:read', 'support:impersonate']],
        ],

        // The app's API and every scope a token for it may carry (cbox-id ADR 0004):
        // `{"resource": "https://api.example.com", "scopes": [...]}`. Published with the
        // manifest when the file exists; Cbox ID then serves those scopes for the API.
        // Null: `cbox-id-scopes.json` in the app's root.
        'scopes_file' => env('CBOX_ID_SCOPES_FILE'),
    ],

    /*
     * Inbound webhooks — the "outbound provisioning" receiver. Cbox ID pushes signed
     * events (member added/removed, role assigned/unassigned, directory user
     * provisioned, …) to this app; the SDK verifies the signature and hands each to a
     * handler you register in a service provider:
     *
     *     use Cbox\Id\Client\Facades\CboxIdWebhooks;
     *     CboxIdWebhooks::on('organization.member_added', fn ($e) => Seat::allocate($e->string('user_id')));
     *
     * Then register `{app_url}{path}` as a webhook endpoint on the Cbox ID instance
     * (Developers → Webhooks) subscribed to those event types, and copy its signing
     * secret into `CBOX_ID_WEBHOOK_SECRET`. This is the low-ceremony alternative to
     * standing up a full SCIM server — no token round-trip, react out-of-band.
     */
    /*
    |---------------------------------------------------------------------------
    | Migrating off an old login
    |---------------------------------------------------------------------------
    |
    | While you move users to Cbox ID, it can ask YOUR system whether an email and
    | password it has never seen are good — and import that person on the yes.
    | Mount the handler yourself, so the path and middleware are yours:
    |
    |     Route::post('/cbox-legacy', LegacyLogin::using(
    |         fn (string $email, string $password) => ...
    |     ));
    |
    | No route is registered for you, deliberately: unlike webhooks, this endpoint
    | receives PASSWORDS, and where it lives and what sits in front of it should be
    | a decision somebody made rather than a default they inherited.
    |
    */
    'migration' => [
        // At least 32 characters. It is the only thing proving a request came from
        // Cbox ID, and `LegacyLogin::using()` refuses to build a handler without it.
        'secret' => env('CBOX_ID_LEGACY_SECRET'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Native apps (NativePHP Mobile)
    |--------------------------------------------------------------------------
    |
    | Native\NativeLogin keeps a phone's sign-ins in its secure store. `vault`
    | names the store item (`<vault>.accounts.v1.<hash>`): keep the name the app
    | used before, or everyone signs in again. `resource` is the app's API
    | (RFC 8707); tokens are bound to it.
    |
    */
    'native' => [
        'vault' => env('CBOX_ID_NATIVE_VAULT', 'cbox-id'),
        'resource' => env('CBOX_ID_NATIVE_RESOURCE'),
    ],

    'webhooks' => [
        'secret' => env('CBOX_ID_WEBHOOK_SECRET'),

        // When true (and a secret is set), the SDK registers a POST route at `path`.
        // Turn off to mount the controller yourself (custom middleware/path).
        'route' => env('CBOX_ID_WEBHOOK_ROUTE', true),
        'path' => env('CBOX_ID_WEBHOOK_PATH', '/cbox-id/webhooks'),

        // Reject a signature whose timestamp is older/newer than this many seconds
        // (replay + clock-skew bound). Matches Cbox ID's signing window.
        'tolerance' => (int) env('CBOX_ID_WEBHOOK_TOLERANCE', 300),

        // The receiver verifies + acknowledges immediately and runs your handlers on a
        // queued job (ProcessCboxIdWebhook), so a slow handler never stalls the
        // response. Point these at a real async connection/queue for true off-thread
        // processing; null uses the app defaults. (With QUEUE_CONNECTION=sync the job
        // runs inline — set a real queue in production to avoid slow acks.)
        'connection' => env('CBOX_ID_WEBHOOK_QUEUE_CONNECTION'),
        'queue' => env('CBOX_ID_WEBHOOK_QUEUE'),
    ],

];
