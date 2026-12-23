<?php

namespace App\Service;

use App\Models\McpGrant;
use App\Models\Shops;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/** Sign-in and tokens for the Claude merchant connector. */
class McpGrantService
{
    /** A refresh answer can get lost on the way, so the old token may be retried briefly. */
    private const REFRESH_RETRY_SECONDS = 60;

    public static function resourceUrl(): string
    {
        return config('merchant_mcp.base_url') . '/api/mcp';
    }

    public function isAllowedRedirect(?string $uri): bool
    {
        if (!$uri) {
            return false;
        }

        return in_array($uri, config('merchant_mcp.redirect_uris'), true) || $this->isLoopback($uri);
    }

    /** Claude Code receives its code on this computer, on a port that changes. */
    public function isLoopback(string $uri): bool
    {
        return (bool) preg_match('#^http://(localhost|127\.0\.0\.1):\d{1,5}/callback$#D', $uri);
    }

    public function findSeller(string $login, string $password): ?User
    {
        $login = trim($login);
        $query = User::where('user_type', 'seller');

        if (str_contains($login, '@')) {
            $query->where('email', $login);
        } else {
            $digits = preg_replace('/\D+/', '', $login);
            $local = $this->loginKey($login);
            if ($local === '') {
                return null;
            }
            $query->whereIn('phone', array_unique([
                $login, $digits, '+880' . $local, '+88' . $local, '880' . $local, '88' . $local, '0' . $local, $local,
            ]));
        }

        $user = $query->orderBy('id')->first();

        return $user && $user->password && Hash::check($password, $user->password) ? $user : null;
    }

    /** One form of a login, however the number is written. Also used to count wrong attempts. */
    public function loginKey(string $login): string
    {
        return str_contains($login, '@')
            ? mb_strtolower(trim($login))
            : preg_replace('/^0/', '', preg_replace('/^88/', '', preg_replace('/\D+/', '', $login)));
    }

    public function isActiveMerchant(?User $user): bool
    {
        return $user
            && $user->user_type === 'seller'
            && !$user->banned
            && Shops::where('user_id', $user->id)->where('status', 'active')->exists();
    }

    public function createCode(User $user, string $clientId, string $redirectUri, string $challenge): string
    {
        // Sign-ins that were started but never finished.
        McpGrant::whereNull('code_used_at')->where('code_expires_at', '<', now()->subDay())->delete();

        $code = Str::random(64);
        McpGrant::create([
            'user_id' => $user->id,
            'client_id' => $clientId,
            'redirect_uri' => $redirectUri,
            'code_challenge' => $challenge,
            'password_fingerprint' => $this->fingerprint($user),
            'code_hash' => hash('sha256', $code),
            'code_expires_at' => now()->addMinutes(config('merchant_mcp.code_minutes')),
        ]);

        return $code;
    }

    /** Returns the token response, or null when the code is not valid. */
    public function exchangeCode(string $code, string $verifier, string $clientId, string $redirectUri): ?array
    {
        return DB::transaction(function () use ($code, $verifier, $clientId, $redirectUri) {
            $grant = McpGrant::where('code_hash', hash('sha256', $code))->lockForUpdate()->first();

            if (!$grant || $grant->client_id !== $clientId) {
                return null;
            }

            if ($grant->code_used_at) {
                // A code used twice may have been stolen, so end the connection.
                $grant->update(['revoked_at' => $grant->revoked_at ?? now()]);
                return null;
            }

            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

            if ($grant->code_expires_at->isPast()
                || $grant->redirect_uri !== $redirectUri
                || !hash_equals($grant->code_challenge, $challenge)
                || !$this->isUsable($grant)) {
                return null;
            }

            $grant->code_used_at = now();

            return $this->issueTokens($grant);
        });
    }

    public function refresh(string $token, string $clientId): ?array
    {
        return DB::transaction(function () use ($token, $clientId) {
            $hash = hash('sha256', $token);
            $grant = McpGrant::where('client_id', $clientId)
                ->where(fn ($q) => $q->where('refresh_hash', $hash)->orWhere('previous_refresh_hash', $hash))
                ->lockForUpdate()
                ->first();

            if (!$grant || !$this->isUsable($grant) || $grant->refresh_expires_at?->isPast()) {
                return null;
            }

            if ($grant->refresh_hash !== $hash
                && $grant->refreshed_at?->lt(now()->subSeconds(self::REFRESH_RETRY_SECONDS))) {
                $grant->update(['revoked_at' => now()]);
                return null;
            }

            if ($grant->refresh_hash === $hash) {
                $grant->previous_refresh_hash = $hash;
                $grant->refreshed_at = now();
            }

            return $this->issueTokens($grant);
        });
    }

    public function userForAccessToken(?string $token): ?User
    {
        if (!$token) {
            return null;
        }

        $grant = McpGrant::with('user')->where('access_hash', hash('sha256', $token))->first();

        if (!$grant || $grant->access_expires_at?->isPast() || !$this->isUsable($grant)) {
            return null;
        }

        if (!$grant->last_used_at || $grant->last_used_at->lt(now()->subMinute())) {
            $grant->update(['last_used_at' => now()]);
        }

        return $grant->user;
    }

    /** Changing the password, a ban or a closed shop ends the connection. */
    private function isUsable(McpGrant $grant): bool
    {
        return !$grant->revoked_at
            && $this->isActiveMerchant($grant->user)
            && hash_equals($grant->password_fingerprint, $this->fingerprint($grant->user));
    }

    private function fingerprint(User $user): string
    {
        return hash('sha256', 'mcp|' . $user->id . '|' . $user->password);
    }

    private function issueTokens(McpGrant $grant): array
    {
        $access = Str::random(64);
        $refresh = Str::random(64);
        $minutes = config('merchant_mcp.access_minutes');

        $grant->fill([
            'access_hash' => hash('sha256', $access),
            'access_expires_at' => now()->addMinutes($minutes),
            'refresh_hash' => hash('sha256', $refresh),
            'refresh_expires_at' => now()->addDays(config('merchant_mcp.refresh_days')),
        ])->save();

        return [
            'access_token' => $access,
            'token_type' => 'Bearer',
            'expires_in' => $minutes * 60,
            'refresh_token' => $refresh,
            'scope' => 'merchant:read',
        ];
    }
}
