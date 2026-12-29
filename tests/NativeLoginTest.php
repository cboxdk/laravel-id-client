<?php

declare(strict_types=1);

use Cbox\Id\Client\Events\NativeAccountRemoved;
use Cbox\Id\Client\Native\NativeAccountVault;
use Cbox\Id\Client\Native\NativeLogin;
use Cbox\Id\Client\Native\SecureStore;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * Sign-in for NativePHP apps, moved here from Minder, Foderplan and Hverdag: one vault item per app, a switch of
 * organization and new scopes on refresh without the browser, and an outage that keeps the person signed in.
 */
final class MemorySecureStore implements SecureStore
{
    /** @var array<string, string> */
    public array $items = [];

    public function get(string $key): ?string
    {
        return $this->items[$key] ?? null;
    }

    public function put(string $key, string $value): bool
    {
        $this->items[$key] = $value;

        return true;
    }
}

beforeEach(function (): void {
    config([
        'cbox-id-client.issuer' => 'https://id.test',
        'cbox-id-client.client_id' => 'app_1',
        'cbox-id-client.redirect' => 'app://auth/callback',
        'cbox-id-client.scopes' => ['openid', 'profile', 'email', 'organizations', 'offline_access'],
        'cbox-id-client.native.vault' => 'minder',
        'cbox-id-client.native.resource' => 'https://api.app.test',
    ]);
    Cache::flush();
    @mkdir(storage_path('framework'), 0777, true);
    $this->store = new MemorySecureStore;
    app()->instance(SecureStore::class, $this->store);
});

/** @param array<string, mixed> $discovery */
function fakeNativeCbox(array|Closure $token, array $discovery = [], array $userinfo = ['sub' => 'user-1', 'email' => 'ada@id.test', 'name' => 'Ada', 'org' => 'org_a']): void
{
    Http::fake([
        '*/.well-known/openid-configuration' => Http::response($discovery + [
            'issuer' => 'https://id.test',
            'authorization_endpoint' => 'https://id.test/oauth/authorize',
            'token_endpoint' => 'https://id.test/oauth/token',
            'userinfo_endpoint' => 'https://id.test/oauth/userinfo',
            'revocation_endpoint' => 'https://id.test/oauth/revoke',
            'end_session_endpoint' => 'https://id.test/oauth/logout',
            'jwks_uri' => 'https://id.test/.well-known/jwks.json',
        ]),
        '*/.well-known/jwks.json' => Http::response(rsaKeypair()['jwks']),
        '*/oauth/token' => $token instanceof Closure ? $token : Http::response($token),
        '*/oauth/userinfo' => Http::response($userinfo),
        '*/oauth/revoke' => Http::response('', 200),
    ]);
}

/** @param array<string, mixed> $claims */
function nativeIdToken(array $claims): string
{
    return idToken($claims + ['iss' => 'https://id.test', 'aud' => 'app_1', 'sub' => 'user-1', 'iat' => time(), 'exp' => time() + 900]);
}

/** A saved grant, as an app wrote it before this moved here. */
function seedGrant(MemorySecureStore $store, array $overrides = []): string
{
    $key = hash('sha256', json_encode(['user-1', 'org_a'], JSON_THROW_ON_ERROR));
    $vault = 'minder.accounts.v1.'.hash('sha256', json_encode(['https://id.test', 'app_1'], JSON_THROW_ON_ERROR));
    $store->items[$vault] = json_encode([
        'grants' => [$key => $overrides + [
            'subject' => 'user-1', 'name' => 'Ada', 'email' => 'ada@id.test', 'organization' => 'org_a',
            'organization_name' => 'Familien A', 'role' => 'owner', 'organizations' => [['id' => 'org_a', 'name' => 'Familien A', 'role' => 'owner', 'manage' => true]],
            'access' => 'at_old', 'refresh' => 'rt_old', 'expires' => time() + 900, 'needs_login' => false,
            'scopes' => ['openid', 'profile', 'email', 'organizations', 'offline_access'],
        ]],
        'active' => $key, 'pending' => null,
    ], JSON_THROW_ON_ERROR);

    return $key;
}

it('signs a person in through the browser and keeps the grant in the app\'s own vault item', function (): void {
    $login = app(NativeLogin::class);
    $nonce = null;
    fakeNativeCbox(function () use (&$nonce) {
        return Http::response([
            'access_token' => 'at_1', 'refresh_token' => 'rt_1', 'expires_in' => 900,
            'id_token' => nativeIdToken(['nonce' => $nonce, 'org' => 'org_a', 'email' => 'ada@id.test', 'name' => 'Ada']),
        ]);
    });

    $url = $login->begin();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    expect($query['resource'])->toBe('https://api.app.test');

    $vaultKey = 'minder.accounts.v1.'.hash('sha256', json_encode(['https://id.test', 'app_1'], JSON_THROW_ON_ERROR));
    $pending = json_decode($this->store->items[$vaultKey], true)['pending'];
    $nonce = $pending['session']['cbox-id-client']['nonce'];

    expect($login->complete(['code' => 'c1', 'state' => $query['state'], 'iss' => 'https://id.test']))->toBeNull();

    $key = hash('sha256', json_encode(['user-1', 'org_a'], JSON_THROW_ON_ERROR));
    expect($login->accessToken($key))->toBe('at_1')
        ->and(app(NativeAccountVault::class)->signedIn())->toBeTrue()
        ->and(Cache::get('minder.signed_in'))->toBeTrue();
});

it('refuses a callback whose state it did not send', function (): void {
    seedGrant($this->store);

    app(NativeLogin::class)->complete(['code' => 'c1', 'state' => 'forged', 'iss' => 'https://id.test']);
})->throws(RuntimeException::class, 'This sign-in is no longer active. Try again.');

it('adds a new scope on refresh instead of signing the person in again', function (): void {
    $key = seedGrant($this->store, ['scopes' => ['openid', 'profile', 'email', 'offline_access']]);
    fakeNativeCbox([
        'access_token' => 'at_new', 'refresh_token' => 'rt_new', 'expires_in' => 900,
        'id_token' => nativeIdToken(['org' => 'org_a']),
    ], ['refresh_token_scope_upgrade_supported' => true]);

    // The token has not expired: only the missing scope makes it refresh.
    expect(app(NativeLogin::class)->accessToken($key))->toBe('at_new')
        ->and(app(NativeLogin::class)->accessToken($key))->toBe('at_new');

    Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/oauth/token')
        && $r['refresh_token'] === 'rt_old'
        && in_array('organizations', explode(' ', (string) $r['scope']), true));
    Http::assertSentCount(3); // discovery, jwks, one refresh: the second call used the renewed grant
});

it('asks for a new login for a new scope only when Cbox ID cannot add it on refresh', function (): void {
    $key = seedGrant($this->store, ['scopes' => ['openid', 'profile', 'email', 'offline_access']]);
    fakeNativeCbox(['access_token' => 'unused']);
    $login = app(NativeLogin::class);

    expect(fn () => $login->accessToken($key))->toThrow(RuntimeException::class, 'Sign in again.')
        ->and($login->overview()['accounts'][0]['contexts'][0]['needs_login'])->toBeTrue();
    Http::assertNotSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/oauth/token'));
});

it('switches the person to another organization with their refresh token, without the browser', function (): void {
    $from = seedGrant($this->store);
    fakeNativeCbox([
        'access_token' => 'at_b', 'refresh_token' => 'rt_b', 'expires_in' => 900,
        'id_token' => nativeIdToken(['org' => 'org_b', 'org_name' => 'Familien B']),
    ], ['refresh_token_organization_switch_supported' => true]);
    $login = app(NativeLogin::class);

    $key = $login->switchTo('user-1', 'org_b');

    expect($key)->toBe(hash('sha256', json_encode(['user-1', 'org_b'], JSON_THROW_ON_ERROR)))
        ->and($login->accessToken($key))->toBe('at_b')
        ->and($login->overview()['active'])->toBe($key)
        // The token family moved: the old context is gone, not left with a spent refresh token.
        ->and(array_column($login->overview()['accounts'][0]['contexts'], 'key'))->toBe([$key])
        ->and($key)->not->toBe($from);
    Http::assertSent(fn (HttpRequest $r): bool => str_ends_with($r->url(), '/oauth/token') && $r['organization'] === 'org_b');
});

it('keeps the person signed in when Cbox ID is down during a refresh', function (): void {
    $key = seedGrant($this->store, ['expires' => time() - 1]);
    fakeNativeCbox(fn () => Http::response(['error' => 'temporarily_unavailable'], 503));
    $login = app(NativeLogin::class);

    expect(fn () => $login->accessToken($key))->toThrow(RuntimeException::class, 'Cbox ID is not answering right now. Try again in a moment.')
        ->and($login->overview()['accounts'][0]['contexts'][0]['needs_login'])->toBeFalse();
});

it('needs a login once Cbox ID refuses the refresh token', function (): void {
    $key = seedGrant($this->store, ['expires' => time() - 1]);
    fakeNativeCbox(fn () => Http::response(['error' => 'invalid_grant'], 400));
    $login = app(NativeLogin::class);

    expect(fn () => $login->accessToken($key))->toThrow(RuntimeException::class, 'Sign in again.')
        ->and($login->overview()['accounts'][0]['contexts'][0]['needs_login'])->toBeTrue();
});

it('tells the app a removed person\'s files can go', function (): void {
    seedGrant($this->store);
    fakeNativeCbox(['access_token' => 'unused']);
    Event::fake([NativeAccountRemoved::class]);

    expect(app(NativeLogin::class)->remove('user-1'))->toBeTrue()
        ->and(app(NativeLogin::class)->overview()['accounts'])->toBe([])
        ->and(app(NativeAccountVault::class)->signedIn())->toBeFalse();
    Event::assertDispatched(NativeAccountRemoved::class, fn (NativeAccountRemoved $e): bool => $e->subject === 'user-1');
});

it('keeps the organizations the person owns that the app could add, and drops one once it is entered', function (): void {
    seedGrant($this->store);
    fakeNativeCbox([
        'access_token' => 'at_b', 'refresh_token' => 'rt_b', 'expires_in' => 900,
        'id_token' => nativeIdToken(['org' => 'org_b', 'org_name' => 'Firmaet']),
    ], ['refresh_token_organization_switch_supported' => true], [
        'sub' => 'user-1', 'organizations' => [['id' => 'org_a', 'name' => 'Familien A', 'role' => 'owner']],
        'addable_organizations' => [['id' => 'org_b', 'name' => 'Firmaet'], ['id' => 'org_c', 'name' => 'Klubben']],
    ]);
    $login = app(NativeLogin::class);
    $key = $login->overview()['active'];

    $login->refreshOrganizations($key);
    expect(array_column($login->overview()['accounts'][0]['addable'], 'id'))->toBe(['org_b', 'org_c']);

    // The switch's token names no addable list; the one now entered is no longer offered.
    $login->switchTo('user-1', 'org_b');
    expect(array_column($login->overview()['accounts'][0]['addable'], 'id'))->toBe(['org_c']);
});
