<?php

declare(strict_types=1);

namespace Cbox\Id\Client\Authz;

use Cbox\Id\Client\Exceptions\ClientConfigurationException;
use Cbox\Id\Client\Support\ApiUrl;
use Cbox\Id\Client\Support\Claims;
use Cbox\Id\Client\Support\Discovery;
use Cbox\Id\Client\Support\HttpTimeouts;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Publishes this app's authorization manifest (its declared roles + permissions) to
 * Cbox ID over the PUSH transport. It mints a client-credentials token with the
 * `apps.manifest` scope, then POSTs the manifest to `{issuer}/api/v1/apps/manifest` (or `{api_url}/v1/apps/manifest`
 * with `CBOX_ID_API_URL` set).
 * The app owns what roles mean; Cbox ID owns who holds them.
 */
class ManifestPublisher
{
    /**
     * @param  list<array<string, mixed>>  $permissions
     * @param  list<array<string, mixed>>  $roles
     */
    public function __construct(
        private readonly Discovery $discovery,
        private readonly string $issuer,
        private readonly string $clientId,
        private readonly string $clientSecret,
        private readonly array $permissions,
        private readonly array $roles,
        private readonly int $timeout = 10,
        /**
         * The app's `cbox-id-scopes.json` (cbox-id ADR 0004): its API and every scope a token
         * for it may carry. Sent as the manifest's `resource` when the file exists, so Cbox ID
         * serves the API's scopes from the app's release. Null or a missing file: not sent.
         */
        private readonly ?string $scopesFile = null,
    ) {}

    /**
     * The manifest as it will be sent — roles + permissions as declared, plus a
     * `version` that is the first 16 hex characters of {@see checksum()}.
     *
     * @return array<string, mixed>
     */
    public function manifest(): array
    {
        $manifest = [
            'permissions' => $this->permissions,
            'roles' => $this->roles,
            'version' => substr($this->checksum(), 0, 16),
        ];

        $resource = $this->resource();
        if ($resource !== null) {
            $manifest['resource'] = $resource;
        }

        return $manifest;
    }

    /**
     * The API this app declares, read from {@see $scopesFile}: `{identifier, scopes, name?}`,
     * or null when the app keeps no such file.
     *
     * @return array{identifier: string, scopes: list<string>, name?: string}|null
     *
     * @throws ClientConfigurationException when the file exists but is not a valid declaration:
     *                                      a deploy must fail rather than publish without it
     */
    public function resource(): ?array
    {
        if ($this->scopesFile === null || $this->scopesFile === '' || ! is_file($this->scopesFile)) {
            return null;
        }

        $invalid = fn (string $reason): ClientConfigurationException => ClientConfigurationException::because(basename($this->scopesFile).": {$reason}");
        $data = json_decode((string) file_get_contents($this->scopesFile), true);

        if (! is_array($data)) {
            throw $invalid('not a JSON object.');
        }

        $identifier = $data['resource'] ?? null;
        if (! is_string($identifier) || ! str_starts_with($identifier, 'https://')) {
            throw $invalid('"resource" must be the API\'s https URL.');
        }

        $scopes = $data['scopes'] ?? null;
        if (! is_array($scopes) || $scopes === [] || ! array_is_list($scopes) || array_filter($scopes, 'is_string') !== $scopes) {
            throw $invalid('"scopes" must be a non-empty list of strings.');
        }
        /** @var list<string> $scopes */
        $resource = ['identifier' => $identifier, 'scopes' => $scopes];

        if (is_string($data['name'] ?? null) && $data['name'] !== '') {
            $resource['name'] = $data['name'];
        }

        return $resource;
    }

    /**
     * The manifest's content checksum, byte-for-byte the one Cbox ID computes.
     *
     * The canonical form is a cross-SDK contract (the `manifest_hash.json` fixture every
     * SDK asserts): permissions `{key, description}` sorted by key; roles `{key, name,
     * description, permissions}` sorted by key with their permissions de-duplicated and
     * sorted; an empty description is null; PHP's default JSON encoding. A staff-only
     * role adds `"tenant_assignable": false` and a tenant self-serve permission adds
     * `"tenant_assignable": true` — each ONLY in its non-default state, so every manifest
     * that declares neither hashes exactly as it always has and no app re-syncs for
     * nothing. It used to be a hash of the config as written, which changed with the
     * ORDER of the config and matched no other SDK.
     *
     * @throws ClientConfigurationException for a role whose `tenant_assignable` is not a
     *                                      boolean — Cbox ID refuses those, and a staff role
     *                                      declared as the string "false" must fail here,
     *                                      at deploy, not become assignable by every tenant.
     */
    public function checksum(): string
    {
        $permissions = [];

        foreach ($this->permissions as $permission) {
            $canonical = [
                'key' => Claims::requiredString($permission, 'key'),
                'description' => Claims::string($permission, 'description'),
            ];

            // Permissions are deny-by-default: only a literal `true` makes one tenant
            // self-serve, exactly as Cbox ID parses it, and only then is it marked.
            if (($permission['tenant_assignable'] ?? false) === true) {
                $canonical['tenant_assignable'] = true;
            }

            $permissions[] = $canonical;
        }

        usort($permissions, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        $roles = [];

        foreach ($this->roles as $role) {
            $key = Claims::requiredString($role, 'key');
            $granted = Claims::strings($role, 'permissions');
            sort($granted);

            $canonical = [
                'key' => $key,
                'name' => Claims::requiredString($role, 'name'),
                'description' => Claims::string($role, 'description'),
                'permissions' => $granted,
            ];

            if (array_key_exists('tenant_assignable', $role)) {
                if (! is_bool($role['tenant_assignable'])) {
                    throw ClientConfigurationException::because("Manifest role \"{$key}\": tenant_assignable must be true or false.");
                }

                if ($role['tenant_assignable'] === false) {
                    $canonical['tenant_assignable'] = false;
                }
            }

            $roles[] = $canonical;
        }

        usort($roles, static fn (array $a, array $b): int => strcmp($a['key'], $b['key']));

        return hash('sha256', (string) json_encode(['permissions' => $permissions, 'roles' => $roles]));
    }

    /**
     * Push the manifest. Returns the server's sync summary.
     *
     * @return array<string, mixed>
     */
    public function publish(): array
    {
        if ($this->issuer === '' || $this->clientId === '' || $this->clientSecret === '') {
            throw ClientConfigurationException::because('Publishing a manifest needs issuer, client_id and client_secret.');
        }

        if (! filter_var($this->issuer, FILTER_VALIDATE_URL)
            || parse_url($this->issuer, PHP_URL_USER) !== null
            || parse_url($this->issuer, PHP_URL_QUERY) !== null
            || parse_url($this->issuer, PHP_URL_FRAGMENT) !== null) {
            throw ClientConfigurationException::because('The manifest issuer must be a URL without credentials, a query or a fragment.');
        }

        $manifest = $this->manifest();
        try {
            $response = Http::withToken($this->accessToken())
                ->withoutRedirecting()
                ->timeout($this->timeout)->connectTimeout(HttpTimeouts::connect())
                ->acceptJson()
                ->post(ApiUrl::for($this->issuer)->to('/apps/manifest'), $manifest);
        } catch (ClientConfigurationException $exception) {
            throw $exception;
        } catch (Throwable) {
            throw ClientConfigurationException::because('Could not reach Cbox ID to publish the authorization manifest.');
        }

        if (! $response->successful()) {
            throw ClientConfigurationException::because('Manifest push failed: HTTP '.$response->status());
        }

        $json = $response->json();

        if (! is_array($json) || ($json['client_id'] ?? null) !== $this->clientId
            || ($json['version'] ?? null) !== $manifest['version']
            || ($json['checksum'] ?? null) !== $this->checksum()
            || ! is_bool($json['unchanged'] ?? null)
            || ! is_int($json['roles_declared'] ?? null)
            || ! is_int($json['permissions_declared'] ?? null)
            || $json['roles_declared'] < 0 || $json['permissions_declared'] < 0
            || (! $json['unchanged'] && ($json['roles_declared'] !== count($this->roles)
                || $json['permissions_declared'] !== count($this->permissions)))) {
            throw ClientConfigurationException::because('Cbox ID did not acknowledge this app and its complete authorization manifest.');
        }

        // A Cbox ID older than laravel-id 2.14 ignores `resource` and answers 200; the app
        // would then believe its scopes are served when they are not.
        $resource = $manifest['resource'] ?? null;
        if (is_array($resource) && ($json['resource'] ?? null) !== $resource['identifier']) {
            throw ClientConfigurationException::because('Cbox ID did not acknowledge the API declared in '.basename((string) $this->scopesFile).'.');
        }

        $summary = [];
        foreach ($json as $key => $value) {
            if (is_string($key)) {
                $summary[$key] = $value;
            }
        }

        return $summary;
    }

    private function accessToken(): string
    {
        $endpoint = $this->discovery->endpoint('token_endpoint');
        $scheme = parse_url($endpoint, PHP_URL_SCHEME);
        $host = parse_url($endpoint, PHP_URL_HOST);
        if (! filter_var($endpoint, FILTER_VALIDATE_URL)
            || ($scheme !== 'https' && ! ($scheme === 'http' && in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)))
            || parse_url($endpoint, PHP_URL_USER) !== null || parse_url($endpoint, PHP_URL_FRAGMENT) !== null) {
            throw ClientConfigurationException::because('The manifest token endpoint must be a secure URL without credentials or a fragment.');
        }
        $response = Http::asForm()
            ->withoutRedirecting()
            ->timeout($this->timeout)->connectTimeout(HttpTimeouts::connect())
            ->post($endpoint, [
                'grant_type' => 'client_credentials',
                'client_id' => $this->clientId,
                'client_secret' => $this->clientSecret,
                'scope' => 'apps.manifest',
            ]);

        $token = $response->json('access_token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw ClientConfigurationException::because('Could not obtain an apps.manifest access token — check the client credentials and that the client holds the apps.manifest scope.');
        }

        return $token;
    }
}
