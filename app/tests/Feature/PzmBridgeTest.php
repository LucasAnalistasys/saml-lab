<?php

namespace Tests\Feature;

use App\Services\SamlService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class PzmBridgeTest extends TestCase
{
    private const PREFIX = 'testing-bridge-';

    private const CALLBACK = 'http://localhost:9090/grupopzm/saml/callback';

    private string $previousPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();

        $bridge = file_exists('/var/www/sp-bridge/bridge.php')
            ? '/var/www/sp-bridge/bridge.php'
            : dirname(__DIR__, 3).'/sp-bridge/public/bridge.php';
        require_once $bridge;

        $current = getenv('SAML_BRIDGE_REDIS_PREFIX');
        $this->previousPrefix = is_string($current) ? $current : '';
        $this->setEnv('SAML_BRIDGE_REDIS_PREFIX', self::PREFIX);
        $this->setEnv('SAML_REDEEM_CLIENT', 'pzm');
        $this->setEnv('SAML_AUTHSOURCE', 'mock-sp');
        $this->setEnv('PZM_SAML_CALLBACK_URL', self::CALLBACK);
        $this->setEnv('BRIDGE_PUBLIC_URL', 'http://localhost:8088');

        config([
            'saml.bridge_redis_prefix' => self::PREFIX,
            'saml.redeem_secret' => 'test-redeem-secret',
            'saml.redeem_client' => 'pzm',
            'saml.bridge_code_ttl' => 60,
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->string('password');
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $redis = $this->redis();
        $keys = $redis->keys(self::PREFIX.'saml_bridge:*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
        $redis->close();
        $this->setEnv('SAML_BRIDGE_REDIS_PREFIX', $this->previousPrefix);

        parent::tearDown();
    }

    public function test_invalid_state_is_refused_before_simplesaml(): void
    {
        $this->assertFalse(bridge_state_valid('curto'));

        $response = $this->bridgeRequest('/sp-bridge/pzm-login.php?state=curto&callback=http://evil.example/steal&authsource=admin');

        $this->assertSame(400, $response['status']);
        $this->assertSame('state invalido', $response['body']);
        $this->assertFalse($response['redirect']);
    }

    public function test_client_callback_and_authsource_are_not_accepted(): void
    {
        $_GET['callback'] = 'http://evil.example/steal';
        $_GET['authsource'] = 'admin';

        $code = str_repeat('a', 64);
        $location = bridge_pzm_location($code);

        $this->assertSame('mock-sp', bridge_authsource());
        $this->assertSame(self::CALLBACK.'?code='.$code, $location);
        $this->assertStringNotContainsString('evil.example', $location);
        $this->assertStringNotContainsString('email', $location);
    }

    public function test_pzm_record_keeps_state_client_attributes_and_ttl_and_can_be_redeemed(): void
    {
        $state = str_repeat('b', 40);
        $this->assertTrue(bridge_state_valid($state));
        $code = bin2hex(random_bytes(32));
        $attributes = [
            'email' => ['ada@lab.local'],
            'firstName' => ['Ada'],
            'lastName' => ['Lovelace'],
        ];

        bridge_store($code, [
            'state' => $state,
            'client' => bridge_client(),
            'attributes' => $attributes,
            'iat' => time(),
        ]);

        $stored = json_decode((string) $this->redis()->get(self::PREFIX.'saml_bridge:'.$code), true);
        $ttl = $this->redis()->ttl(self::PREFIX.'saml_bridge:'.$code);

        $this->assertSame($state, $stored['state']);
        $this->assertSame('pzm', $stored['client']);
        $this->assertSame($attributes, $stored['attributes']);
        $this->assertIsInt($stored['iat']);
        $this->assertGreaterThan(0, $ttl);
        $this->assertLessThanOrEqual(60, $ttl);

        $this->assertNull(app(SamlService::class)->pull($code));
        $this->assertNotFalse($this->redis()->get(self::PREFIX.'saml_bridge:'.$code));

        $response = $this->postJson('/saml/redeem', [
            'code' => $code,
            'state' => $state,
            'client' => 'pzm',
        ], ['Authorization' => 'Bearer test-redeem-secret']);

        $response->assertOk();
        $response->assertExactJson(['attributes' => $attributes]);
        $response->assertDontSee('test-redeem-secret', false);
        $this->assertFalse($this->redis()->get(self::PREFIX.'saml_bridge:'.$code));
        $this->assertGuest();
        $this->assertSame(0, \App\Models\User::query()->count());
    }

    public function test_legacy_record_without_client_is_still_consumed_by_the_lab_callback(): void
    {
        $state = str_repeat('c', 40);
        $code = bin2hex(random_bytes(32));
        bridge_store($code, [
            'state' => $state,
            'attributes' => ['email' => ['lab@lab.local']],
            'iat' => time(),
        ]);

        $payload = app(SamlService::class)->pull($code);

        $this->assertSame($state, $payload['state']);
        $this->assertFalse($this->redis()->get(self::PREFIX.'saml_bridge:'.$code));
    }

    public function test_valid_state_starts_mock_sp_and_ignores_a_client_callback(): void
    {
        $state = str_repeat('d', 40);
        $response = $this->bridgeRequest(
            '/sp-bridge/pzm-login.php?state='.$state.'&callback=http://evil.example/steal&authsource=admin',
        );

        $this->assertSame(303, $response['status']);
        $this->assertNotFalse($response['redirect']);
        $this->assertStringContainsString('http://localhost:4000/api/saml/sso', $response['redirect']);
        $this->assertStringNotContainsString('evil.example', $response['redirect']);
        $this->assertStringNotContainsString('authsource=admin', $response['redirect']);
        $this->assertStringNotContainsString(self::CALLBACK, $response['redirect']);
    }

    public function test_legacy_login_still_starts_simplesaml_for_the_lab_callback(): void
    {
        $laravel = $this->get('/saml/login');
        $laravel->assertRedirect();
        $this->assertMatchesRegularExpression(
            '#/sp-bridge/login\.php\?state=([A-Za-z0-9]{40})\z#',
            (string) $laravel->headers->get('Location'),
        );

        $state = str_repeat('e', 40);
        $response = $this->bridgeRequest('/sp-bridge/login.php?state='.$state.'&callback=http://evil.example/steal');

        $this->assertSame(303, $response['status']);
        $this->assertNotFalse($response['redirect']);
        $this->assertStringContainsString('http://localhost:4000/api/saml/sso', $response['redirect']);
        $this->assertStringNotContainsString(self::CALLBACK, $response['redirect']);
        $this->assertStringNotContainsString('evil.example', $response['redirect']);
    }

    private function setEnv(string $name, string $value): void
    {
        putenv($name.'='.$value);
        $_ENV[$name] = $value;
        $_SERVER[$name] = $value;
    }

    /**
     * @return array{status: int, body: string, redirect: string|false}
     */
    private function bridgeRequest(string $path): array
    {
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 5,
            ],
        ]);
        $body = file_get_contents('http://saml-lab-nginx'.$path, false, $context);
        $status = 0;
        $redirect = false;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('/\AHTTP\/\S+\s+(\d+)/', $header, $matches) === 1) {
                $status = (int) $matches[1];
            }
            if (str_starts_with($header, 'Location: ')) {
                $redirect = substr($header, 10);
            }
        }

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'redirect' => $redirect,
        ];
    }

    private function redis(): \Redis
    {
        $redis = new \Redis();
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'), 1.5);
        $redis->select((int) getenv('REDIS_DB'));

        return $redis;
    }
}
