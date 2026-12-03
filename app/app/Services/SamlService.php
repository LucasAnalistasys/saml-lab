<?php

namespace App\Services;

use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class SamlService
{
    public const STATE_KEY = 'saml_state';

    public function issueState(): string
    {
        $state = Str::random(40);
        session([self::STATE_KEY => $state]);

        return $state;
    }

    public function loginUrl(string $state): string
    {
        return url('/sp-bridge/login.php?'.http_build_query(['state' => $state]));
    }

    public function logoutUrl(): string
    {
        return url('/sp-bridge/logout.php');
    }

    /**
     * @return array{state: string, attributes: array<string, list<string>>, iat: int}|null
     */
    public function pull(string $code): ?array
    {
        if (preg_match('/\A[a-f0-9]{64}\z/', $code) !== 1) {
            return null;
        }

        $raw = Redis::connection()->command('getdel', ['saml_bridge:'.$code]);
        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);
        if (
            ! is_array($payload)
            || ! is_string($payload['state'] ?? null)
            || ! is_array($payload['attributes'] ?? null)
        ) {
            return null;
        }

        /** @var array{state: string, attributes: array<string, list<string>>, iat: int} $payload */
        return $payload;
    }
}
