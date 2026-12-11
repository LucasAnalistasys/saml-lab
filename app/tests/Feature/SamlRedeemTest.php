<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SamlService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SamlRedeemTest extends TestCase
{
    private const SECRET = 'test-redeem-secret';

    private const CLIENT = 'pzm';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'saml.redeem_secret' => self::SECRET,
            'saml.redeem_client' => self::CLIENT,
            'saml.bridge_redis_prefix' => 'testing-redeem-',
            'saml.bridge_code_ttl' => 60,
        ]);

        Schema::create('users', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamp('email_verified_at')->nullable();
            $table->string('password');
            $table->rememberToken();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        $redis = $this->redis();
        $keys = $redis->keys('testing-redeem-saml_bridge:*');
        if (is_array($keys) && $keys !== []) {
            $redis->del($keys);
        }
        $redis->close();

        parent::tearDown();
    }

    public function test_missing_credential_returns_401_and_keeps_the_record(): void
    {
        $code = $this->store();

        $response = $this->postJson('/saml/redeem', $this->body($code));

        $response->assertUnauthorized();
        $response->assertCookieMissing((string) config('session.cookie'));
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_wrong_credential_returns_401_and_keeps_the_record(): void
    {
        $code = $this->store();

        $response = $this->postJson('/saml/redeem', $this->body($code), [
            'Authorization' => 'Bearer '.self::SECRET.'-errado',
        ]);

        $response->assertUnauthorized();
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_missing_code_is_rejected(): void
    {
        $code = str_repeat('a', 64);

        $response = $this->redeem($code);

        $response->assertNotFound();
        $response->assertJson(['error' => 'not_found']);
        $this->assertNothingWasAuthenticated();
    }

    public function test_malformed_code_is_rejected_without_touching_another_record(): void
    {
        $code = $this->store();

        $response = $this->redeem('nao-e-hex');

        $response->assertUnprocessable();
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_expired_code_is_rejected_and_kept(): void
    {
        $code = $this->store(iat: time() - 60);

        $response = $this->redeem($code);

        $response->assertNotFound();
        $response->assertJson(['error' => 'expired']);
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_wrong_state_does_not_consume_the_record(): void
    {
        $code = $this->store(state: str_repeat('a', 40));

        $response = $this->redeem($code, state: str_repeat('b', 40));

        $response->assertStatus(409);
        $response->assertJson(['error' => 'state_mismatch']);
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_wrong_client_does_not_consume_the_record(): void
    {
        $code = $this->store(client: 'outro');

        $response = $this->redeem($code);

        $response->assertStatus(409);
        $response->assertJson(['error' => 'client_mismatch']);
        $this->assertNotNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_valid_code_returns_attributes_once(): void
    {
        $code = $this->store();

        $first = $this->redeem($code);
        $second = $this->redeem($code);

        $first->assertOk();
        $first->assertExactJson([
            'attributes' => [
                'email' => ['ada@lab.local'],
                'firstName' => ['Ada'],
                'lastName' => ['Lovelace'],
            ],
        ]);
        $first->assertDontSee(self::SECRET, false);
        $second->assertNotFound();
        $second->assertJson(['error' => 'not_found']);
        $this->assertNull($this->stored($code));
        $this->assertNothingWasAuthenticated();
    }

    public function test_concurrent_requests_consume_the_code_once(): void
    {
        $code = $this->store();
        $state = str_repeat('a', 40);
        $script = dirname(__DIR__).'/Support/redeem_once.php';
        $environment = getenv();
        $environment['SAML_REDEEM_SECRET'] = self::SECRET;
        $environment['SAML_REDEEM_CLIENT'] = self::CLIENT;
        $environment['SAML_BRIDGE_REDIS_PREFIX'] = 'testing-redeem-';
        $environment['CODE'] = $code;
        $environment['STATE'] = $state;
        $environment['CLIENT'] = self::CLIENT;

        $processes = [];
        foreach ([1, 2] as $ignored) {
            $pipes = [];
            $process = proc_open(
                [PHP_BINARY, $script],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                dirname(__DIR__, 2),
                $environment,
            );
            $this->assertIsResource($process);
            $processes[] = [$process, $pipes];
        }

        $statuses = [];
        foreach ($processes as [$process, $pipes]) {
            $output = stream_get_contents($pipes[1]);
            $error = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $this->assertSame(0, $exit, $error);
            $statuses[] = (int) substr($output, 0, 3);
        }

        sort($statuses);
        $this->assertSame([200, 404], $statuses);
        $this->assertNull($this->stored($code));
        $this->assertSame(0, User::query()->count());
    }

    public function test_existing_login_still_redirects_to_the_bridge(): void
    {
        $response = $this->get('/saml/login');

        $response->assertRedirect();
        $this->assertMatchesRegularExpression(
            '#/sp-bridge/login\.php\?state=([A-Za-z0-9]{40})\z#',
            (string) $response->headers->get('Location'),
        );
        $response->assertSessionHas(SamlService::STATE_KEY);
    }

    private function assertNothingWasAuthenticated(): void
    {
        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
        $this->assertNull(session(SamlService::STATE_KEY));
    }

    /**
     * @param  array<string, list<string>>|null  $attributes
     */
    private function store(
        ?string $state = null,
        string $client = self::CLIENT,
        ?int $iat = null,
        ?array $attributes = null,
    ): string {
        $code = bin2hex(random_bytes(32));
        $payload = json_encode([
            'state' => $state ?? str_repeat('a', 40),
            'client' => $client,
            'attributes' => $attributes ?? [
                'email' => ['ada@lab.local'],
                'firstName' => ['Ada'],
                'lastName' => ['Lovelace'],
            ],
            'iat' => $iat ?? time(),
        ], JSON_THROW_ON_ERROR);

        $stored = $this->redis()->set(
            'testing-redeem-saml_bridge:'.$code,
            $payload,
            ['ex' => 120],
        );
        $this->assertTrue($stored);

        return $code;
    }

    private function stored(string $code): ?string
    {
        $value = $this->redis()->get('testing-redeem-saml_bridge:'.$code);

        return is_string($value) ? $value : null;
    }

    /**
     * @return array{code: string, state: string, client: string}
     */
    private function body(string $code, ?string $state = null, string $client = self::CLIENT): array
    {
        return [
            'code' => $code,
            'state' => $state ?? str_repeat('a', 40),
            'client' => $client,
        ];
    }

    private function redeem(string $code, ?string $state = null, string $client = self::CLIENT): \Illuminate\Testing\TestResponse
    {
        return $this->postJson('/saml/redeem', $this->body($code, $state, $client), [
            'Authorization' => 'Bearer '.self::SECRET,
        ]);
    }

    private function redis(): \Redis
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
}
