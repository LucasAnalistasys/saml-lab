<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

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

        $raw = $this->take($code);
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

    /**
     * phpredis próprio, sem OPT_PREFIX. O prefixo do Laravel não entra na chave.
     */
    private function take(string $code): mixed
    {
        $prefix = config('saml.bridge_redis_prefix');
        if (! is_string($prefix) || $prefix === '') {
            throw new RuntimeException('SAML_BRIDGE_REDIS_PREFIX ausente.');
        }

        $redis = new \Redis();
        $redis->connect(
            (string) config('database.redis.default.host'),
            (int) config('database.redis.default.port'),
            1.5,
        );
        $password = config('database.redis.default.password');
        if (is_string($password) && $password !== '' && $password !== 'null') {
            $redis->auth($password);
        }
        $redis->select((int) config('database.redis.default.database'));

        try {
            return $redis->eval(
                <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
  return false
end
local ok, payload = pcall(cjson.decode, raw)
if ok and type(payload) == 'table' and type(payload['client']) == 'string' and payload['client'] ~= '' then
  return false
end
redis.call('DEL', KEYS[1])
return raw
LUA,
                [$prefix.'saml_bridge:'.$code],
                1,
            );
        } finally {
            $redis->close();
        }
    }

    /**
     * Consome o código só quando state, cliente e prazo conferem.
     * State ou cliente divergentes deixam a chave intacta.
     */
    public function redeem(string $code, string $state, string $client): SamlRedeemOutcome
    {
        $prefix = config('saml.bridge_redis_prefix');
        $ttl = config('saml.bridge_code_ttl');
        if (! is_string($prefix) || $prefix === '' || ! is_int($ttl) || $ttl < 1) {
            throw new RuntimeException('Configuracao de resgate SAML ausente.');
        }

        $redis = $this->bridgeRedis();

        try {
            $result = $redis->eval(
                self::REDEEM_SCRIPT,
                [$prefix.'saml_bridge:'.$code, $state, $client, (string) time(), (string) $ttl],
                1,
            );
        } finally {
            $redis->close();
        }

        if (! is_array($result) || ! is_string($result[0] ?? null)) {
            throw new RuntimeException('Resposta Redis do resgate SAML invalida.');
        }

        if ($result[0] !== SamlRedeemOutcome::OK) {
            return SamlRedeemOutcome::rejected($result[0]);
        }

        $payload = json_decode(is_string($result[1] ?? null) ? $result[1] : '', true);
        if (! is_array($payload) || ! is_array($payload['attributes'] ?? null)) {
            throw new RuntimeException('Atributos SAML do resgate invalidos.');
        }

        return SamlRedeemOutcome::ok($payload['attributes']);
    }

    private function bridgeRedis(): \Redis
    {
        $redis = new \Redis();
        $redis->connect(
            (string) config('database.redis.default.host'),
            (int) config('database.redis.default.port'),
            1.5,
        );
        $password = config('database.redis.default.password');
        if (is_string($password) && $password !== '' && $password !== 'null') {
            $redis->auth($password);
        }
        $redis->select((int) config('database.redis.default.database'));

        return $redis;
    }

    private const REDEEM_SCRIPT = <<<'LUA'
local raw = redis.call('GET', KEYS[1])
if not raw then
  return {'not_found'}
end

local ok, payload = pcall(cjson.decode, raw)
if not ok or type(payload) ~= 'table' then
  return {'invalid_payload'}
end

local state = payload['state']
local client = payload['client']
local iat = tonumber(payload['iat'])
if type(state) ~= 'string' or type(client) ~= 'string' or iat == nil or type(payload['attributes']) ~= 'table' then
  return {'invalid_payload'}
end

if state ~= ARGV[1] then
  return {'state_mismatch'}
end

if client ~= ARGV[2] then
  return {'client_mismatch'}
end

local now = tonumber(ARGV[3])
local ttl = tonumber(ARGV[4])
if now == nil or ttl == nil or (now - iat) >= ttl then
  return {'expired'}
end

redis.call('DEL', KEYS[1])
return {'ok', raw}
LUA;
}
