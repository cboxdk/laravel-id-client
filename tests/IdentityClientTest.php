<?php

declare(strict_types=1);

use Cbox\Id\Client\Exceptions\AuthenticationFailed;
use Cbox\Id\Client\Exceptions\ClientConfigurationException;
use Cbox\Id\Client\Exceptions\InvalidState;
use Cbox\Id\Client\IdentityClient;
use Cbox\Id\Client\ValueObjects\CboxUser;
use Cbox\Id\Client\ValueObjects\LogoutForm;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function (): void {
    config([
        'cbox-id-client.issuer' => 'https://id.test',
        'cbox-id-client.client_id' => 'client_1',
        'cbox-id-client.client_secret' => 'secret_1',
        'cbox-id-client.redirect' => 'https://app.test/callback',
    ]);
    Cache::flush();
});

it('builds a PKCE authorize redirect and stashes state/verifier/nonce', function (): void {
    fakeCbox();

    $response = app(IdentityClient::class)->redirect();
    $url = $response->getTargetUrl();

    expect($url)->toStartWith('https://id.test/oauth/authorize?')
        ->and($url)->toContain('code_challenge_method=S256')
        ->and($url)->toContain('client_id=client_1')
        ->and(session('cbox-id-client.verifier'))->toBeString()
        ->and(session('cbox-id-client.state'))->toBeString();
});

it('completes login: verifies the id_token and returns the user', function (): void {
    session([
        'cbox-id-client.state' => 'st_1',
        'cbox-id-client.verifier' => 'ver_1',
        'cbox-id-client.nonce' => 'nonce_1',
    ]);
    fakeCbox(idToken([
        'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
    ]));

    $request = Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']);
    $user = app(IdentityClient::class)->authenticate($request);

    expect($user->id)->toBe('user-1')
        ->and($user->email)->toBe('ada@id.test')
        ->and($user->organizationId)->toBe('org_1')
        ->and($user->accessToken)->toBe('at_1')
        ->and($user->refreshToken)->toBe('rt_1');
});

it('rejects a mismatched state (CSRF)', function (): void {
    session(['cbox-id-client.state' => 'st_1']);
    fakeCbox();

    $request = Request::create('https://app.test/callback', 'GET', ['state' => 'forged', 'code' => 'code_1']);
    app(IdentityClient::class)->authenticate($request);
})->throws(InvalidState::class);

it('rejects an id_token with the wrong nonce (replay)', function (): void {
    session(['cbox-id-client.state' => 'st_1', 'cbox-id-client.verifier' => 'ver_1', 'cbox-id-client.nonce' => 'nonce_1']);
    fakeCbox(idToken([
        'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'DIFFERENT', 'iat' => time(), 'exp' => time() + 900,
    ]));

    $request = Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']);
    app(IdentityClient::class)->authenticate($request);
})->throws(AuthenticationFailed::class);

it('rejects an id_token from the wrong issuer', function (): void {
    session(['cbox-id-client.state' => 'st_1', 'cbox-id-client.verifier' => 'ver_1', 'cbox-id-client.nonce' => 'n']);
    fakeCbox(idToken([
        'iss' => 'https://evil.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'n', 'iat' => time(), 'exp' => time() + 900,
    ]));

    $request = Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']);
    app(IdentityClient::class)->authenticate($request);
})->throws(AuthenticationFailed::class);

it('builds a hosted profile URL with a return link', function (): void {
    fakeCbox();

    $url = app(IdentityClient::class)->profileUrl('https://app.test/account');

    // `/account` is the person's own area; `/settings` on Cbox ID is the ORGANIZATION's.
    expect($url)->toBe('https://id.test/account?return_to='.urlencode('https://app.test/account'));
});

// Cbox ID validates post_logout_redirect_uri against the requesting client's
// registered allow-list, so a logout URL without client_id can never redirect —
// it strands the user on a bare "signed out" page.
it('always carries client_id on the RP-initiated logout URL', function (): void {
    fakeCbox();

    $url = app(IdentityClient::class)->logoutUrl('https://app.test/bye');

    expect($url)->toBeString();

    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    expect(strtok((string) $url, '?'))->toBe('https://id.test/oauth/logout')
        ->and($query['client_id'])->toBe('client_1')
        ->and($query['post_logout_redirect_uri'])->toBe('https://app.test/bye')
        ->and($query)->not->toHaveKey('id_token_hint');

    parse_str((string) parse_url((string) app(IdentityClient::class)->logoutUrl(), PHP_URL_QUERY), $bare);

    expect($bare['client_id'])->toBe('client_1')
        ->and($bare)->not->toHaveKey('post_logout_redirect_uri');
});

it('leaves a hint it cannot read out of the logout URL', function (): void {
    fakeCbox();

    parse_str((string) parse_url((string) app(IdentityClient::class)->logoutUrl('https://app.test/bye', 'header.payload.sig'), PHP_URL_QUERY), $query);

    expect($query)->not->toHaveKey('id_token_hint')
        ->and($query['client_id'])->toBe('client_1');
});

/** An unsigned token with $claims as its payload: what is in it is all these tests read. */
function logoutHint(array $claims): string
{
    $part = static fn (array $data): string => rtrim(strtr(base64_encode((string) json_encode($data)), '+/', '-_'), '=');

    return $part(['alg' => 'RS256', 'typ' => 'JWT']).'.'.$part($claims).'.sig';
}

it('never puts an id_token that names the person in the logout URL', function (array $identity): void {
    fakeCbox();

    $url = app(IdentityClient::class)->logoutUrl('https://app.test/bye', logoutHint(['sub' => 'user_1', 'org' => 'org_1', ...$identity]));

    parse_str((string) parse_url((string) $url, PHP_URL_QUERY), $query);

    // A URL reaches access logs, browser history and Referer. The browser is still signed
    // out, by client_id; the hint goes by POST (logoutForm()).
    expect($query)->not->toHaveKey('id_token_hint')
        ->and($query['client_id'])->toBe('client_1')
        ->and($query['post_logout_redirect_uri'])->toBe('https://app.test/bye');
})->with([
    'email' => [['email' => 'ada@example.com']],
    'name' => [['name' => 'Ada']],
    'organizations' => [['organizations' => []]],
    'roles' => [['roles' => ['admin']]],
    'permissions' => [['permissions' => ['invoices:read']]],
    'groups' => [['groups' => ['admin']]],
    // Not minted by Cbox ID today. A token from any OpenID provider that carries one of
    // the standard claims about a person (OIDC Core §5.1) is kept out of the URL too.
    'email_verified' => [['email_verified' => true]],
    'given_name' => [['given_name' => 'Ada']],
    'family_name' => [['family_name' => 'Lovelace']],
    'preferred_username' => [['preferred_username' => 'ada']],
    'nickname' => [['nickname' => 'ada']],
    'picture' => [['picture' => 'https://img.example/ada.png']],
    'phone_number' => [['phone_number' => '+4512345678']],
    'birthdate' => [['birthdate' => '1815-12-10']],
    'address' => [['address' => ['country' => 'GB']]],
]);

it('leaves out a hint that carries a claim it does not know: the list is of what may travel, not of what may not', function (): void {
    fakeCbox();
    $hint = logoutHint(['sub' => 'user_1', 'org' => 'org_1', 'added_next_year' => 'anything']);

    parse_str((string) parse_url((string) app(IdentityClient::class)->logoutUrl('https://app.test/bye', $hint), PHP_URL_QUERY), $query);

    expect($query)->not->toHaveKey('id_token_hint')
        ->and($query['client_id'])->toBe('client_1');
});

it('passes the hint of an ordinary Cbox ID sign-in, with every claim such a token carries', function (): void {
    fakeCbox();
    // The claim names of an ID token minted without `identity_claims` (laravel-id 2.7),
    // plus `nonce` and `feature_flags`.
    $hint = logoutHint([
        'iss' => 'https://id.test', 'sub' => 'user_1', 'aud' => 'client_1', 'exp' => 2, 'iat' => 1, 'jti' => 'j',
        'auth_time' => 1, 'acr' => 'urn:cbox-id:aal1', 'amr' => ['pwd'], 'at_hash' => 'h', 'nonce' => 'n', 'sid' => 's1',
        'org' => 'org_1', 'org_name' => 'Acme', 'org_role' => 'owner', 'feature_flags' => ['beta'],
    ]);

    parse_str((string) parse_url((string) app(IdentityClient::class)->logoutUrl('https://app.test/bye', $hint), PHP_URL_QUERY), $query);

    expect($query['id_token_hint'])->toBe($hint);
});

it('still passes a hint that names nobody on the logout URL', function (): void {
    fakeCbox();
    $hint = logoutHint(['sub' => 'user_1', 'org' => 'org_1', 'org_name' => 'Acme', 'org_role' => 'owner', 'sid' => 's1']);

    parse_str((string) parse_url((string) app(IdentityClient::class)->logoutUrl('https://app.test/bye', $hint), PHP_URL_QUERY), $query);

    expect($query['id_token_hint'])->toBe($hint);
});

it('gives a logout form that carries the hint in the body, whatever the token says', function (): void {
    fakeCbox();
    $hint = logoutHint(['sub' => 'user_1', 'email' => 'ada@example.com', 'roles' => ['admin']]);

    $form = app(IdentityClient::class)->logoutForm('https://app.test/bye', $hint);

    expect($form)->not->toBeNull()
        ->and($form->action)->toBe('https://id.test/oauth/logout')
        ->and($form->action)->not->toContain('?')
        ->and($form->fields)->toBe([
            'client_id' => 'client_1',
            'post_logout_redirect_uri' => 'https://app.test/bye',
            'id_token_hint' => $hint,
        ]);
});

it('escapes what it writes into the logout page', function (): void {
    $form = new LogoutForm('https://id.test/oauth/logout?a=1&b="2"', [
        'post_logout_redirect_uri' => 'https://app.test/bye?x="><script>alert(1)</script>',
    ], 'n"once');

    $html = (string) $form->toResponse(request())->getContent();

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('action="https://id.test/oauth/logout?a=1&amp;b=&quot;2&quot;"')
        ->and($html)->toContain('value="https://app.test/bye?x=&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;"')
        ->and($html)->toContain('nonce="n&quot;once"')
        // The token must not leave the page any other way either.
        ->and($form->toResponse(request())->headers->get('Referrer-Policy'))->toBe('no-referrer');
});

it('renders the logout form as a page that posts itself and shows a button without scripts', function (): void {
    fakeCbox();
    $hint = logoutHint(['sub' => 'user_1', 'email' => 'ada@example.com']);

    $response = app(IdentityClient::class)->logoutForm('https://app.test/bye', $hint)?->toResponse(request());
    $html = (string) $response?->getContent();

    expect($response?->getStatusCode())->toBe(200)
        ->and($response?->headers->get('Cache-Control'))->toContain('no-store')
        ->and($html)->toContain('<form method="post" action="https://id.test/oauth/logout"')
        ->and($html)->toContain('name="id_token_hint" value="'.$hint.'"')
        ->and($html)->toContain('<button type="submit"')
        ->and($html)->not->toContain('?id_token_hint');
});

it('mints a machine (client-credentials) token', function (): void {
    fakeCbox();

    expect(app(IdentityClient::class)->machineToken(['api.read']))->toBe('at_1');
});

it('revokes a token with confidential-client auth and the type hint (RFC 7009)', function (): void {
    fakeCbox();

    app(IdentityClient::class)->revoke('rt_1', 'refresh_token');

    Http::assertSent(function ($request): bool {
        if ($request->url() !== 'https://id.test/oauth/revoke') {
            return false;
        }

        return $request['token'] === 'rt_1'
            && $request['token_type_hint'] === 'refresh_token'
            && $request->hasHeader('Authorization', 'Basic '.base64_encode('client_1:secret_1'));
    });
});

it('omits token_type_hint when none is given', function (): void {
    fakeCbox();

    app(IdentityClient::class)->revoke('at_1');

    Http::assertSent(fn ($request): bool => $request->url() === 'https://id.test/oauth/revoke'
        && ! array_key_exists('token_type_hint', (array) $request->data()));
});

it('fails a rejected revocation', function (): void {
    // Registered first so it wins over fakeCbox()'s 200 for the same URL — stubs are
    // matched in registration order.
    Http::fake(['*/oauth/revoke' => Http::response(['error' => 'invalid_client'], 401)]);
    fakeCbox();

    app(IdentityClient::class)->revoke('rt_1');
})->throws(AuthenticationFailed::class);

it('verifies an id_token whose JWKS key omits the optional alg member', function (): void {
    // RFC 7517 §4.4 makes `alg` optional; verification must supply its own default
    // rather than depend on the instance emitting it on every key.
    fakeCbox(idToken([
        'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
    ]), rsaKeypair('test-1', declareAlg: false)['jwks']);

    expect(app(IdentityClient::class)->authenticate(loginCallback())->id)->toBe('user-1');
});

it('refetches the JWKS when the instance rotates its signing key mid-TTL', function (): void {
    $rotated = false;
    $claims = ['iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1', 'nonce' => 'nonce_1'];

    fakeCbox(
        idToken: function () use (&$rotated, $claims): string {
            $claims += ['iat' => time(), 'exp' => time() + 900];

            return idToken($claims, $rotated ? 'test-2' : 'test-1');
        },
        // Bound by reference: an arrow function would capture $rotated by value and
        // keep serving the pre-rotation key set.
        jwks: function () use (&$rotated) {
            return Http::response(rsaKeypair($rotated ? 'test-2' : 'test-1')['jwks']);
        },
    );

    // Warm the JWKS cache with the pre-rotation key set.
    expect(app(IdentityClient::class)->authenticate(loginCallback())->id)->toBe('user-1');
    $fetchesBefore = jwksRequestCount();

    $rotated = true;

    // Without the kid-miss refetch this throws "kid invalid" until the TTL lapses.
    expect(app(IdentityClient::class)->authenticate(loginCallback())->id)->toBe('user-1');
    expect(jwksRequestCount())->toBe($fetchesBefore + 1);
});

/**
 * An `openid` request whose response carries no id_token must fail, not fall back.
 *
 * It used to fall back. `is_string($idToken) ? verify() : []` meant a response without one
 * skipped verification entirely and took the subject from UserInfo — the login succeeded,
 * the signature was never checked, and the nonce pulled from the session was never used.
 * An OIDC login degraded into an OAuth one with nothing to show for it.
 *
 * Found while chasing a different bug: three attempts to test outage behaviour all passed
 * without ever fetching a JWKS, because `fakeCbox()` with no idToken argument returns
 * `id_token => null` and the client was happy to proceed. The vacuous test and the missing
 * guard had the same root.
 */
it('refuses an OpenID Connect login whose response carries no id_token', function (): void {
    fakeCbox(idToken: null);

    expect(fn () => app(IdentityClient::class)->authenticate(loginCallback()))
        ->toThrow(AuthenticationFailed::class);
});

/**
 * THE OUTAGE PROMISE, with an id_token so the verification path actually runs.
 *
 * The control-plane argument is that a relying party does not phone home per request:
 * tokens verify locally against a cached JWKS, so the issuer being unreachable is invisible
 * to traffic that is already authenticated. This pins where that stops being true — the
 * cache TTL — by taking the issuer away and clearing the cache under it.
 *
 * `Http::fake()` ACCUMULATES stubs and the first match wins, so a second `fake()` call
 * cannot make an endpoint start failing. The flag flipped by reference inside the original
 * closure is the only way, and it is the idiom the key-rotation test above already uses.
 */
it('stops verifying once the JWKS cache lapses while the issuer is unreachable', function (): void {
    $down = false;

    fakeCbox(
        idToken: fn (): string => idToken([
            'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
            'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
        ]),
        // BY REFERENCE. An arrow function captures `$down` by value and keeps serving
        // good keys however the flag is flipped — the trap the rotation test above warns
        // about, and the one that made three earlier attempts at this test pass without
        // ever reaching an outage.
        jwks: function () use (&$down) {
            return $down ? Http::response('', 503) : Http::response(rsaKeypair()['jwks']);
        },
    );

    // Warm the cache, and prove the issuer being reachable is not what carries the login.
    expect(app(IdentityClient::class)->authenticate(loginCallback())->id)->toBe('user-1');

    // Inside the TTL the issuer can vanish and nothing notices: no fetch is attempted.
    $down = true;
    $before = jwksRequestCount();

    expect(app(IdentityClient::class)->authenticate(loginCallback())->id)->toBe('user-1');
    expect(jwksRequestCount())->toBe($before);

    // Past the TTL it is a hard failure. The token is still valid and the cached keys would
    // still verify it — what broke is only the ability to REFILL a cache the client had a
    // good copy of. There is no stale-on-error grace, and this is where a claim about
    // surviving an outage has to stop.
    Cache::flush();

    expect(fn () => app(IdentityClient::class)->authenticate(loginCallback()))
        ->toThrow(ClientConfigurationException::class);
});

/**
 * USERINFO MUST NOT BE ABLE TO REPLACE THE VERIFIED IDENTITY.
 *
 * OIDC Core §5.3.2: "The sub Claim in the UserInfo Response MUST be verified to exactly
 * match the sub Claim in the ID Token; if they do not match, the UserInfo Response values
 * MUST NOT be used."
 *
 * `array_merge($claims, $this->userinfo(...))` put UserInfo SECOND, so its `sub` overwrote
 * the one that arrived inside a signature — and `$sub` was read after the merge. The whole
 * point of verifying the id_token is that its claims are bound to a key; an unsigned,
 * bearer-authenticated response overriding them gives that away. The refusal message even
 * said "The verified token carried no subject", which by then was not what had happened.
 */
it('refuses a UserInfo response whose subject differs from the verified id_token', function (): void {
    // ONE fake, not fakeCbox() plus an override: `Http::fake()` accumulates stubs and the
    // first match wins, so a later call cannot change an endpoint fakeCbox() already
    // stubbed. (That trap produced four vacuous green tests earlier in this session.)
    Http::fake([
        '*/.well-known/openid-configuration' => Http::response([
            'issuer' => 'https://id.test',
            'token_endpoint' => 'https://id.test/oauth/token',
            'userinfo_endpoint' => 'https://id.test/oauth/userinfo',
            'jwks_uri' => 'https://id.test/.well-known/jwks.json',
        ]),
        '*/.well-known/jwks.json' => Http::response(rsaKeypair()['jwks']),
        '*/oauth/token' => Http::response([
            'access_token' => 'at_1',
            'id_token' => idToken([
                'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
                'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
            ]),
            'expires_in' => 900,
        ]),
        // The signature says user-1; UserInfo answers for somebody else entirely.
        '*/oauth/userinfo' => Http::response(['sub' => 'user-2', 'email' => 'mallory@id.test']),
    ]);

    expect(fn () => app(IdentityClient::class)->authenticate(loginCallback()))
        ->toThrow(AuthenticationFailed::class);
})->group('security');

it('refetches at most once per cooldown when the kid is unknown', function (): void {
    // A kid the instance never advertised: refetch once, then back off, so a bogus
    // kid cannot turn every login into a JWKS request.
    fakeCbox(fn (): string => idToken([
        'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
    ], 'no-such-key'));

    foreach (range(1, 3) as $ignored) {
        expect(fn () => app(IdentityClient::class)->authenticate(loginCallback()))
            ->toThrow(AuthenticationFailed::class);
    }

    expect(jwksRequestCount())->toBe(2); // the initial fetch plus one refetch
});

it('verifies a good webhook signature and rejects bad or stale ones', function (): void {
    $client = app(IdentityClient::class);
    $body = '{"event":"user.created"}';
    $secret = 's3cr3t';
    $ts = (string) time();
    $good = 't='.$ts.',v1='.hash_hmac('sha256', $ts.'.'.$body, $secret);

    expect($client->verifyWebhook($body, $good, $secret))->toBeTrue()
        ->and($client->verifyWebhook($body, 't='.$ts.',v1=deadbeef', $secret))->toBeFalse()
        ->and($client->verifyWebhook($body, null, $secret))->toBeFalse();

    // Stale timestamp (outside tolerance) is refused even with a correct HMAC.
    $old = (string) (time() - 4000);
    $stale = 't='.$old.',v1='.hash_hmac('sha256', $old.'.'.$body, $secret);
    expect($client->verifyWebhook($body, $stale, $secret))->toBeFalse();
});

it('reports email verification from the claim, defaulting to false', function (): void {
    $verified = new CboxUser(
        id: 'sub_1', email: 'a@b.test', name: 'A', organizationId: null,
        claims: ['email_verified' => true], accessToken: 'at', refreshToken: null, idToken: 'it', expiresIn: 3600,
    );
    $unverified = new CboxUser(
        id: 'sub_2', email: 'c@d.test', name: 'C', organizationId: null,
        claims: [], accessToken: 'at', refreshToken: null, idToken: 'it', expiresIn: 3600,
    );

    expect($verified->emailVerified())->toBeTrue()
        ->and($unverified->emailVerified())->toBeFalse();
});

/**
 * A PER-CALL SCOPE OVERRIDE IS WHAT THE REDEMPTION MUST BE JUDGED AGAINST.
 *
 * `redirect(scopes: …)` is documented, and it authorized with exactly those scopes while
 * `authenticate()` went on asking the CONFIG whether an `id_token` was owed. The two
 * disagreed the moment anyone used the override — and once the server stopped returning
 * an `id_token` to a request that never asked for `openid` (correctly: OIDC Core ties the
 * two together), that disagreement turned a documented call into an unrecoverable throw
 * on every sign-in.
 */
it('accepts a login that deliberately asked for no openid scope', function (): void {
    fakeCbox();

    // The documented override: a caller who wants a plain OAuth grant.
    app(IdentityClient::class)->redirect(scopes: ['profile', 'email']);

    expect(session('cbox-id-client.scopes'))->toBe(['profile', 'email']);

    session(['cbox-id-client.state' => 'st_1', 'cbox-id-client.verifier' => 'ver_1']);

    // No id_token in the response, because none was asked for.
    fakeCbox(null);

    $user = app(IdentityClient::class)->authenticate(
        Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']),
    );

    expect($user->accessToken)->toBe('at_1');
});

/**
 * And the refusal still stands where `openid` WAS asked for: a server that answers an
 * OIDC request with no `id_token` is a server whose identity half stopped running, and
 * failing loudly is the point.
 */
it('still refuses a missing id_token when openid was requested', function (): void {
    fakeCbox();
    app(IdentityClient::class)->redirect();

    session(['cbox-id-client.state' => 'st_1', 'cbox-id-client.verifier' => 'ver_1']);
    fakeCbox(null);

    expect(fn () => app(IdentityClient::class)->authenticate(
        Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']),
    ))->toThrow(AuthenticationFailed::class);
});

/**
 * The clients that most need revocation were the ones that could not call it.
 *
 * `clientSecret()` is `requiredString()`, so a deployment configured without one — which
 * is what a first-party app shipping no secret IS — threw `ClientConfigurationException`
 * before the request left the process. Every sign-out left the refresh token valid for
 * its whole lifetime, silently, because the throw happens inside a logout path nobody
 * watches.
 *
 * Cbox ID's revocation endpoint accepts a public client and advertises `none` among its
 * revocation auth methods. RFC 7009 §2.1 scopes each revocation to the calling client, so
 * the only capability opened is destroying a token you are already holding.
 */
it('revokes for a public client, naming itself in the body instead of a Basic header', function (): void {
    config()->set('cbox-id-client.client_secret', null);
    fakeCbox();

    app(IdentityClient::class)->revoke('rt_1', 'refresh_token');

    Http::assertSent(function ($request): bool {
        if ($request->url() !== 'https://id.test/oauth/revoke') {
            return false;
        }

        // No secret to build one from, and an empty Basic header would authenticate as a
        // confidential client with a blank password — which the server must refuse.
        return $request['token'] === 'rt_1'
            && $request['client_id'] === 'client_1'
            && ! $request->hasHeader('Authorization');
    });
});

it('signs in a public client with PKCE alone, sending no client_secret', function (): void {
    config()->set('cbox-id-client.client_secret', null);
    session([
        'cbox-id-client.state' => 'st_1',
        'cbox-id-client.verifier' => 'ver_1',
        'cbox-id-client.nonce' => 'nonce_1',
    ]);
    fakeCbox(idToken([
        'iss' => 'https://id.test', 'aud' => 'client_1', 'sub' => 'user-1',
        'nonce' => 'nonce_1', 'iat' => time(), 'exp' => time() + 900,
    ]));

    $user = app(IdentityClient::class)->authenticate(Request::create('https://app.test/callback', 'GET', ['state' => 'st_1', 'code' => 'code_1']));

    expect($user->id)->toBe('user-1');
    Http::assertSent(fn ($request): bool => $request->url() === 'https://id.test/oauth/token'
        && $request['grant_type'] === 'authorization_code'
        && $request['code_verifier'] === 'ver_1'
        && ! array_key_exists('client_secret', $request->data()));
});

/**
 * The RFC 6749 §5.2 code survives the boundary.
 *
 * Every back-channel failure collapsed into one message string, and the two that matter
 * most demand opposite responses: `invalid_grant` on a refresh means the session is over
 * and the person must sign in again; a 503 means the same token is still good shortly.
 */
it('carries the OAuth error code and description off a failed exchange', function (): void {
    Http::fake(['*/oauth/token' => Http::response(
        ['error' => 'invalid_grant', 'error_description' => 'Authorization code expired.'],
        400,
    )]);
    fakeCbox();

    $caught = null;

    try {
        app(IdentityClient::class)->machineToken(['api.read']);
    } catch (AuthenticationFailed $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->error)->toBe('invalid_grant')
        ->and($caught->errorDescription)->toBe('Authorization code expired.')
        ->and($caught->status)->toBe(400);
});

it('does not invent an error code when the body is not an OAuth error', function (): void {
    // A proxy or captive portal answering HTML. The caller still needs the exception —
    // and `$e->error === 'invalid_grant'` must stay false.
    Http::fake(['*/oauth/token' => Http::response('<html>502 Bad Gateway</html>', 502)]);
    fakeCbox();

    $caught = null;

    try {
        app(IdentityClient::class)->machineToken(['api.read']);
    } catch (AuthenticationFailed $e) {
        $caught = $e;
    }

    expect($caught)->not->toBeNull()
        ->and($caught->error)->toBeNull()
        ->and($caught->status)->toBe(502);
});

it('carries Retry-After off a 429 so a caller can back off for the stated time', function (): void {
    Http::fake(['*/oauth/token' => Http::response(
        ['message' => 'Too Many Requests'],
        429,
        ['Retry-After' => '42'],
    )]);
    fakeCbox();

    $caught = null;

    try {
        app(IdentityClient::class)->machineToken(['api.read']);
    } catch (AuthenticationFailed $e) {
        $caught = $e;
    }

    // A 429 is the only back-channel failure where the same request succeeds unchanged
    // if you wait. Dropping the header left a retry loop hammering a limiter that was
    // already telling it exactly how long to stop.
    expect($caught?->status)->toBe(429)
        ->and($caught?->retryAfter)->toBe(42)
        ->and($caught?->isRateLimited())->toBeTrue();
});

it('leaves retryAfter null when Retry-After is an HTTP-date rather than seconds', function (): void {
    Http::fake(['*/oauth/token' => Http::response(
        ['message' => 'slow down'],
        429,
        ['Retry-After' => 'Wed, 21 Oct 2026 07:28:00 GMT'],
    )]);
    fakeCbox();

    $caught = null;

    try {
        app(IdentityClient::class)->machineToken(['api.read']);
    } catch (AuthenticationFailed $e) {
        $caught = $e;
    }

    // Legal per RFC 9110 and deliberately not parsed — isRateLimited() still says back off.
    expect($caught?->retryAfter)->toBeNull()
        ->and($caught?->isRateLimited())->toBeTrue();
});

it('refuses an issuer that is not https', function (): void {
    // Everything this package sends the issuer carries a credential: the authorization
    // code, the PKCE verifier, the client secret. Over http a network attacker reads all
    // of them — and replaces the discovery document and JWKS, after which a forged
    // id_token verifies cleanly and none of the verification below it proves anything.
    config()->set('cbox-id-client.issuer', 'http://id.test');

    expect(fn () => app(IdentityClient::class)->redirect())
        ->toThrow(ClientConfigurationException::class, 'must be https');
});

it('allows a loopback issuer over http, for local development', function (): void {
    // RFC 8252 makes loopback the native-app callback by definition, and `artisan serve`
    // against a local instance runs there.
    config()->set('cbox-id-client.issuer', 'http://127.0.0.1:8000');
    Http::fake(['*/.well-known/openid-configuration' => Http::response([
        'issuer' => 'http://127.0.0.1:8000',
        'authorization_endpoint' => 'http://127.0.0.1:8000/oauth/authorize',
    ])]);

    expect(app(IdentityClient::class)->redirect()->getTargetUrl())
        ->toStartWith('http://127.0.0.1:8000/oauth/authorize?');
});

it('refuses a discovery document that is for a different issuer', function (): void {
    // RFC 8414 §3.3. Without the check, a host answering with another tenant's document
    // redirects the whole flow — the code and client secret to that tenant's token
    // endpoint, id_token verification against its JWKS — while this application still
    // believes it is talking to the issuer it configured.
    Http::fake(['*/.well-known/openid-configuration' => Http::response([
        'issuer' => 'https://evil.test',
        'authorization_endpoint' => 'https://evil.test/oauth/authorize',
        'token_endpoint' => 'https://evil.test/oauth/token',
        'jwks_uri' => 'https://evil.test/.well-known/jwks.json',
    ])]);

    expect(fn () => app(IdentityClient::class)->redirect())
        ->toThrow(ClientConfigurationException::class, 'different issuer');
});

it('accepts a discovery issuer that differs only by a trailing slash', function (): void {
    Http::fake(['*/.well-known/openid-configuration' => Http::response([
        'issuer' => 'https://id.test/',
        'authorization_endpoint' => 'https://id.test/oauth/authorize',
    ])]);

    expect(app(IdentityClient::class)->redirect()->getTargetUrl())
        ->toStartWith('https://id.test/oauth/authorize?');
});

it('links to the hosted API-keys page for this app, coming back to where the person was', function (): void {
    $this->app->instance('request', Request::create('https://app.test/developers?tab=keys'));

    $url = app(IdentityClient::class)->apiKeysUrl();
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect(strtok($url, '?'))->toBe('https://id.test/account/api-keys')
        ->and($query)->toBe(['client_id' => 'client_1', 'return_to' => 'https://app.test/developers?tab=keys']);
});

it('passes an explicit app, return link and organization to the API-keys page', function (): void {
    $url = app(IdentityClient::class)->apiKeysUrl('cid_other', 'https://app.test/back', 'org_2');
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

    expect($query)->toBe(['client_id' => 'cid_other', 'return_to' => 'https://app.test/back', 'organization' => 'org_2'])
        ->and(app(IdentityClient::class)->redirectToApiKeys('cid_other', 'https://app.test/back')->getTargetUrl())
        ->toStartWith('https://id.test/account/api-keys?client_id=cid_other');
});

it('builds the API-keys page under a custom account path', function (): void {
    config(['cbox-id-client.account_path' => '/me/']);
    $this->app->forgetInstance(IdentityClient::class);

    expect(app(IdentityClient::class)->apiKeysUrl(returnTo: 'https://app.test'))->toStartWith('https://id.test/me/api-keys?');
});
