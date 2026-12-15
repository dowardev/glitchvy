<?php
// SPDX-License-Identifier: AGPL-3.0-only
// SPDX-FileCopyrightText: 2026 DowarDev

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Tests\Support\StrictValidateCsrfToken;

class AdminSessionAuthTest extends \Tests\TestCase
{
    private function createUser(string $email = 'admin@glitchvy.app', string $password = 'password123'): User
    {
        return User::factory()->create([
            'email' => $email,
            'password' => Hash::make($password),
        ]);
    }

    private function postLogin(string $email, string $password, array $headers = []): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/api/auth/login', [
            'email' => $email,
            'password' => $password,
        ], $headers);
    }

    /**
     * The session cookie of a response. The name has to match exactly: a
     * looser match binds the session assertions to another cookie of the
     * response (the XSRF token one) and they pass without proving
     * anything about the session.
     */
    private function sessionCookie(\Illuminate\Testing\TestResponse $response): ?\Symfony\Component\HttpFoundation\Cookie
    {
        return $this->cookieNamed($response, (string) config('session.cookie'));
    }

    public function test_spa_login_returns_user_with_null_token_and_sets_session_cookie(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $user = $this->createUser();

        $response = $this->postLogin($user->email, 'password123', [
            'Referer' => 'http://localhost:8100/errors',
        ]);

        $response->assertStatus(200);
        $response->assertJsonStructure(['user', 'token']);
        $this->assertNull($response->json('token'), 'SPA login should return null token');
        $this->assertNotNull($response->json('user'));
        $this->assertSame($user->email, $response->json('user.email'));

        // Session cookie should be set
        $this->assertTrue(
            $response->headers->has('Set-Cookie'),
            'Response should have Set-Cookie header for session'
        );
    }

    /**
     * The session cookie lookup has to match the configured name exactly:
     * a looser match binds the session assertion to another cookie of the
     * response (the XSRF token one) and the check passes without proving
     * anything about the session.
     */
    public function test_the_session_cookie_lookup_does_not_match_another_cookie(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $response = $this->get('/api/glitchvy/csrf-cookie', [
            'Referer' => 'http://localhost:8100/',
        ]);
        $response->assertStatus(204);

        // The response carries more than one cookie, so a loose match has
        // something else to bind to.
        $this->assertNotNull($this->cookieNamed($response, 'XSRF-TOKEN'));
        $this->assertNotNull($this->cookieNamed($response, config('session.cookie')));

        // An empty configured name matches no cookie at all.
        Config::set('session.cookie', '');
        $this->assertNull($this->sessionCookie($response));
    }

    public function test_spa_subsequent_request_with_cookie_is_authenticated(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $user = $this->createUser();

        // Login and capture cookies
        $loginResponse = $this->postLogin($user->email, 'password123', [
            'Referer' => 'http://localhost:8100/errors',
        ]);
        $loginResponse->assertStatus(200);

        $sessionCookie = $this->sessionCookie($loginResponse);
        $this->assertNotNull($sessionCookie, 'Laravel session cookie should be set');

        // Make authenticated request with the session cookie
        $meResponse = $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue())
            ->getJson('/api/auth/me');

        $meResponse->assertStatus(200);
        $this->assertSame($user->email, $meResponse->json('email'));
    }

    /**
     * The admin SPA runs on a port of its own (Ionic picks a free one),
     * so the stateful domains have to cover every loopback port and not
     * only the default ones. Without that, the login answers a bearer
     * token the SPA cannot use and the next request is unauthenticated.
     */
    public function test_the_spa_login_from_any_loopback_port_creates_a_session(): void
    {
        $user = $this->createUser();

        foreach (['http://localhost:8105/', 'http://127.0.0.1:5174/', 'http://[::1]:8005/'] as $origin) {
            $response = $this->postLogin($user->email, 'password123', [
                'Referer' => $origin,
            ]);

            $response->assertStatus(200);
            $this->assertNull($response->json('token'), "SPA login from {$origin} should return null token");
            $this->assertAuthenticated('web');
            $this->app['auth']->forgetGuards();

            Auth::guard('web')->logout();
        }
    }

    /**
     * The bare loopback hosts, without a port, stay stateful too: the
     * wildcard entries cover the ports, the plain ones cover the host.
     */
    public function test_the_spa_login_from_a_bare_loopback_host_creates_a_session(): void
    {
        $user = $this->createUser();

        foreach (['http://localhost/', 'http://127.0.0.1/', 'http://[::1]/'] as $origin) {
            $response = $this->postLogin($user->email, 'password123', [
                'Referer' => $origin,
            ]);

            $response->assertStatus(200);
            $this->assertNull($response->json('token'), "SPA login from {$origin} should return null token");
            $this->assertAuthenticated('web');
            $this->app['auth']->forgetGuards();

            Auth::guard('web')->logout();
        }
    }

    /**
     * The stateful domains stay limited to the loopback interface: a
     * request from anywhere else is an API client, and it gets a bearer
     * token instead of a session.
     */
    public function test_a_login_from_a_foreign_origin_gets_a_token_instead_of_a_session(): void
    {
        $user = $this->createUser();

        $response = $this->postLogin($user->email, 'password123', [
            'Referer' => 'https://errors.example.com/admin',
        ]);

        $response->assertStatus(200);
        $this->assertIsString($response->json('token'));
        $this->assertGuest('web');
    }

    public function test_api_client_login_returns_bearer_token(): void
    {
        // No Referer header - plain API client
        $user = $this->createUser();

        $response = $this->postLogin($user->email, 'password123');

        $response->assertStatus(200);
        $response->assertJsonStructure(['user', 'token']);
        $this->assertNotNull($response->json('token'), 'API client login should return a bearer token');
        $this->assertIsString($response->json('token'));
    }

    public function test_api_client_token_authenticates_via_authorization_header(): void
    {
        $user = $this->createUser();

        $loginResponse = $this->postLogin($user->email, 'password123');
        $loginResponse->assertStatus(200);

        $token = $loginResponse->json('token');
        $this->assertNotNull($token);

        $meResponse = $this->withHeaders([
            'Authorization' => 'Bearer ' . $token,
        ])->getJson('/api/auth/me');

        $meResponse->assertStatus(200);
        $this->assertSame($user->email, $meResponse->json('email'));
    }

    public function test_csrf_cookie_endpoint_returns_204_and_sets_xsrf_token(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $response = $this->get('/api/glitchvy/csrf-cookie', [
            'Referer' => 'http://localhost:8100/',
        ]);

        $response->assertStatus(204);

        $cookies = $response->headers->getCookies();
        $xsrfCookie = null;
        foreach ($cookies as $cookie) {
            if ($cookie->getName() === 'XSRF-TOKEN') {
                $xsrfCookie = $cookie;
                break;
            }
        }
        $this->assertNotNull($xsrfCookie, 'XSRF-TOKEN cookie should be set');
    }

    /**
     * A mutating request without the XSRF token must be refused, and the
     * same request must go through when the token is echoed back. The
     * framework skips the token validation while the test suite runs, so
     * the strict middleware stands in for the production one.
     */
    public function test_mutating_request_without_the_xsrf_token_is_refused(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);
        Config::set('sanctum.middleware.validate_csrf_token', StrictValidateCsrfToken::class);

        $user = $this->createUser();

        // Bootstrap the cookie the way the SPA does before it logs in.
        $bootstrap = $this->get('/api/glitchvy/csrf-cookie', [
            'Referer' => 'http://localhost:8100/',
        ]);
        $bootstrap->assertStatus(204);

        $xsrf = $this->cookieNamed($bootstrap, 'XSRF-TOKEN');
        $session = $this->cookieNamed($bootstrap, config('session.cookie'));
        $this->assertNotNull($xsrf, 'XSRF-TOKEN cookie should be set');
        $this->assertNotNull($session, 'session cookie should be set');

        // Without the token: refused.
        $withoutToken = $this->withCookie($session->getName(), $session->getValue())
            ->withHeaders(['Referer' => 'http://localhost:8100/errors'])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password123',
            ]);
        $withoutToken->assertStatus(419);

        // With the token: the login goes through.
        $withToken = $this->withCookie($session->getName(), $session->getValue())
            ->withCookie('XSRF-TOKEN', $xsrf->getValue())
            ->withHeaders([
                'Referer' => 'http://localhost:8100/errors',
                'X-XSRF-TOKEN' => $xsrf->getValue(),
            ])
            ->postJson('/api/auth/login', [
                'email' => $user->email,
                'password' => 'password123',
            ]);
        $withToken->assertStatus(200);
        $this->assertNull($withToken->json('token'));
    }

    public function test_api_client_logout_revokes_the_token(): void
    {
        $user = $this->createUser();

        $login = $this->postLogin($user->email, 'password123');
        $login->assertStatus(200);
        $token = $login->json('token');
        $this->assertNotNull($token);
        $this->assertSame(1, $user->tokens()->count());

        $logout = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
        ])->postJson('/api/auth/logout');
        $logout->assertStatus(200);

        // The token the request authenticated with is gone.
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_bearer_logout_revokes_the_token_even_from_a_first_party_origin(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);
        // The strict middleware proves the production CSRF behaviour.
        Config::set('sanctum.middleware.validate_csrf_token', StrictValidateCsrfToken::class);

        $user = $this->createUser();

        $login = $this->postLogin($user->email, 'password123');
        $login->assertStatus(200);
        $token = $login->json('token');
        $this->assertNotNull($token);

        // The request looks like the SPA (first-party origin) but it
        // authenticated with the bearer token: the token must be revoked,
        // not just a session. It carries no XSRF token, so the logout
        // route must not depend on one.
        $logout = $this->withHeaders([
            'Authorization' => 'Bearer '.$token,
            'Referer' => 'http://localhost:8100/errors',
        ])->postJson('/api/auth/logout');
        $logout->assertStatus(200);

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_the_logout_route_is_exempt_from_the_csrf_check(): void
    {
        // The test environment does not load the application config
        // directory, so the production wiring is pinned against the file
        // itself: the middleware that leaves the logout route out is the
        // one the application configures.
        $config = require __DIR__ . '/../../config/sanctum.php';

        $this->assertSame(
            \App\Http\Middleware\SkipCsrfForLogout::class,
            $config['middleware']['validate_csrf_token']
        );
    }

    public function test_spa_login_leaves_the_api_client_tokens_alone(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $user = $this->createUser();
        // The previous SPA flow logged in without a device name, so the
        // backend named the token 'api-token'.
        $legacy = $user->createToken('api-token')->plainTextToken;
        // A client that names its device keeps its token.
        $named = $user->createToken('ci-pipeline')->plainTextToken;

        $login = $this->postLogin($user->email, 'password123', [
            'Referer' => 'http://localhost:8100/errors',
        ]);
        $login->assertStatus(200);
        $this->assertNull($login->json('token'));

        // Opening a session must not invalidate an unrelated credential.
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::findToken($legacy));
        $this->assertNotNull(\Laravel\Sanctum\PersonalAccessToken::findToken($named));
        $this->assertSame(2, $user->tokens()->count());
    }

    public function test_spa_logout_invalidates_session(): void
    {
        Config::set('sanctum.stateful', ['localhost:8100']);

        $user = $this->createUser();

        // Login
        $loginResponse = $this->postLogin($user->email, 'password123', [
            'Referer' => 'http://localhost:8100/errors',
        ]);
        $loginResponse->assertStatus(200);

        $sessionCookie = $this->cookieNamed($loginResponse, config('session.cookie'));
        $this->assertNotNull($sessionCookie);

        // Logout with session cookie (include Referer for first-party detection)
        $logoutResponse = $this->withCookie($sessionCookie->getName(), $sessionCookie->getValue())
            ->withHeaders(['Referer' => 'http://localhost:8100/errors'])
            ->postJson('/api/auth/logout');
        $logoutResponse->assertStatus(200);
        $this->assertSame('Logged out', $logoutResponse->json('message'));

        // The session no longer holds the user, and the session was
        // rotated: the response carries a new session cookie. (The
        // next request cannot be asserted here: the test application
        // instance is shared by every request of the test, so the
        // authenticated user would leak into it.)
        $this->assertNull(auth()->guard('web')->user());
        $newSession = $this->cookieNamed($logoutResponse, config('session.cookie'));
        $this->assertNotNull($newSession);
        $this->assertNotSame($sessionCookie->getValue(), $newSession->getValue());
    }
}