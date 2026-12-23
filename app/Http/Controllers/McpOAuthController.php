<?php

namespace App\Http\Controllers;

use App\Service\McpGrantService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** OAuth 2.1 sign-in (public client + PKCE) for the Claude merchant connector. */
class McpOAuthController extends Controller
{
    /** Every client is Claude, a public client without a secret, so all share one id. */
    private const CLIENT_ID = 'myzoo-merchant-claude';

    public function __construct(private McpGrantService $grants)
    {
    }

    public function resourceMetadata()
    {
        return response()->json([
            'resource' => McpGrantService::resourceUrl(),
            'resource_name' => 'MyZoo Merchant',
            'authorization_servers' => [config('merchant_mcp.base_url')],
            'scopes_supported' => ['merchant:read'],
            'bearer_methods_supported' => ['header'],
        ]);
    }

    public function serverMetadata()
    {
        $url = McpGrantService::resourceUrl();

        return response()->json([
            'issuer' => config('merchant_mcp.base_url'),
            'authorization_endpoint' => $url . '/authorize',
            'token_endpoint' => $url . '/token',
            'registration_endpoint' => $url . '/register',
            'response_types_supported' => ['code'],
            'response_modes_supported' => ['query'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            'code_challenge_methods_supported' => ['S256'],
            'token_endpoint_auth_methods_supported' => ['none'],
            'scopes_supported' => ['merchant:read'],
            'authorization_response_iss_parameter_supported' => true,
        ]);
    }

    public function register(Request $request)
    {
        $uris = $request->input('redirect_uris');

        if (!is_array($uris) || $uris === []
            || collect($uris)->contains(fn ($uri) => !is_string($uri) || !$this->grants->isAllowedRedirect($uri))) {
            return $this->oauthError('invalid_redirect_uri', 'Only Claude can connect to this server.');
        }

        return $this->noStore(response()->json([
            'client_id' => self::CLIENT_ID,
            'client_id_issued_at' => now()->timestamp,
            'client_name' => 'Claude',
            'redirect_uris' => array_values($uris),
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'merchant:read',
        ], 201));
    }

    public function showAuthorize(Request $request)
    {
        return $this->checkAuthorize($request) ?? $this->page($request);
    }

    public function authorizeMerchant(Request $request)
    {
        if ($stop = $this->checkAuthorize($request)) {
            return $stop;
        }

        if ($request->input('action') === 'cancel') {
            return $this->backToClaude($request, ['error' => 'access_denied']);
        }

        $login = $this->text($request, 'login');
        $password = $this->text($request, 'password');

        if ($login === '' || $password === '') {
            return $this->page($request, 'মোবাইল নম্বর/ইমেইল ও পাসওয়ার্ড দিন। Enter your phone or email and password.', 422);
        }

        $keys = [
            'mcp-login:' . hash('sha256', $this->grants->loginKey($login)) => 5,
            'mcp-login-ip:' . $request->ip() => 30,
        ];
        foreach ($keys as $key => $max) {
            if (RateLimiter::tooManyAttempts($key, $max)) {
                return $this->page($request, 'অনেকবার চেষ্টা হয়েছে। ১৫ মিনিট পরে আবার চেষ্টা করুন। Too many attempts. Try again in 15 minutes.', 429);
            }
        }

        $user = $this->grants->findSeller($login, $password);

        if (!$user) {
            foreach (array_keys($keys) as $key) {
                RateLimiter::hit($key, 900);
            }
            return $this->page($request, 'নম্বর/ইমেইল বা পাসওয়ার্ড ভুল। Wrong phone, email or password.', 401);
        }

        if (!$this->grants->isActiveMerchant($user)) {
            return $this->page($request, 'এই অ্যাকাউন্টে কোনো সক্রিয় দোকান নেই। This account has no active shop.', 403);
        }

        RateLimiter::clear(array_key_first($keys));

        return $this->backToClaude($request, [
            'code' => $this->grants->createCode(
                $user,
                self::CLIENT_ID,
                $this->text($request, 'redirect_uri'),
                $this->text($request, 'code_challenge')
            ),
        ]);
    }

    public function token(Request $request)
    {
        if ($this->text($request, 'client_id') !== self::CLIENT_ID) {
            return $this->oauthError('invalid_client', 'Unknown client.', 401);
        }

        if (!$this->isOurResource($request)) {
            return $this->oauthError('invalid_target', 'Unknown resource.');
        }

        $tokens = match ($this->text($request, 'grant_type')) {
            'authorization_code' => $this->grants->exchangeCode(
                $this->text($request, 'code'),
                $this->text($request, 'code_verifier'),
                self::CLIENT_ID,
                $this->text($request, 'redirect_uri')
            ),
            'refresh_token' => $this->grants->refresh($this->text($request, 'refresh_token'), self::CLIENT_ID),
            default => false,
        };

        if ($tokens === false) {
            return $this->oauthError('unsupported_grant_type', 'Use authorization_code or refresh_token.');
        }

        return $tokens
            ? $this->noStore(response()->json($tokens))
            : $this->oauthError('invalid_grant', 'This sign-in is no longer valid. Connect again.');
    }

    /** Null when the request is fine. Never redirects to an address we do not know. */
    private function checkAuthorize(Request $request)
    {
        if ($this->text($request, 'client_id') !== self::CLIENT_ID
            || !$this->grants->isAllowedRedirect($this->text($request, 'redirect_uri'))) {
            return $this->secure(response()->view('mcp.authorize', ['invalid' => true], 400));
        }

        if ($this->text($request, 'response_type') !== 'code') {
            return $this->backToClaude($request, ['error' => 'unsupported_response_type']);
        }

        if ($this->text($request, 'code_challenge_method') !== 'S256'
            || !preg_match('/^[A-Za-z0-9_-]{43}$/D', $this->text($request, 'code_challenge'))) {
            return $this->backToClaude($request, ['error' => 'invalid_request', 'error_description' => 'PKCE S256 is required']);
        }

        return $this->isOurResource($request) ? null : $this->backToClaude($request, ['error' => 'invalid_target']);
    }

    private function isOurResource(Request $request): bool
    {
        $resource = $request->input('resource');

        return $resource === null
            || (is_string($resource) && rtrim($resource, '/') === McpGrantService::resourceUrl());
    }

    private function backToClaude(Request $request, array $params)
    {
        $params['iss'] = config('merchant_mcp.base_url');
        if (($state = $this->text($request, 'state')) !== '') {
            $params['state'] = $state;
        }

        return $this->secure(redirect()->away($this->text($request, 'redirect_uri') . '?' . http_build_query($params)));
    }

    private function page(Request $request, ?string $error = null, int $status = 200)
    {
        $fields = ['client_id', 'redirect_uri', 'response_type', 'code_challenge', 'code_challenge_method', 'state', 'resource', 'scope'];

        return $this->secure(response()->view('mcp.authorize', [
            'invalid' => false,
            'action' => McpGrantService::resourceUrl() . '/authorize',
            'fields' => collect($fields)
                ->mapWithKeys(fn ($name) => [$name => $this->text($request, $name)])
                ->filter(fn ($value) => $value !== ''),
            'login' => $this->text($request, 'login'),
            'isLoopback' => $this->grants->isLoopback($this->text($request, 'redirect_uri')),
            'error' => $error,
        ], $status));
    }

    private function text(Request $request, string $name): string
    {
        $value = $request->input($name);

        return is_string($value) ? $value : '';
    }

    private function oauthError(string $error, string $description, int $status = 400)
    {
        return $this->noStore(response()->json(['error' => $error, 'error_description' => $description], $status));
    }

    private function noStore($response)
    {
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    private function secure($response)
    {
        $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; base-uri 'none'; frame-ancestors 'none'");
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'no-referrer');
        return $this->noStore($response);
    }
}
