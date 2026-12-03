<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SamlService;
use RuntimeException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SamlTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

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

    public function test_login_redirects_to_the_bridge_and_stores_the_state(): void
    {
        $response = $this->get('/saml/login');

        $location = (string) $response->headers->get('Location');
        $this->assertMatchesRegularExpression(
            '#/sp-bridge/login\.php\?state=([A-Za-z0-9]{40})\z#',
            $location,
        );
        preg_match('/state=([A-Za-z0-9]{40})\z/', $location, $matches);
        $response->assertSessionHas(SamlService::STATE_KEY, $matches[1]);
    }

    public function test_callback_authenticates_and_creates_the_user(): void
    {
        $state = str_repeat('a', 40);
        $code = str_repeat('b', 64);
        $this->mockPull($code, [
            'state' => $state,
            'attributes' => [
                'id' => ['abc123'],
                'email' => ['laravel@lab.local'],
                'firstName' => ['laravel'],
                'lastName' => ['laravel'],
            ],
            'iat' => time(),
        ]);

        $response = $this->withSession([SamlService::STATE_KEY => $state])
            ->get('/saml/callback?code='.$code);

        $response->assertRedirect('/');
        $this->assertAuthenticated();
        $this->assertDatabaseHas('users', [
            'email' => 'laravel@lab.local',
            'name' => 'laravel laravel',
        ]);
        $response->assertSessionMissing(SamlService::STATE_KEY);
    }

    public function test_callback_rejects_a_missing_expired_or_reused_code(): void
    {
        $this->mockPull(str_repeat('c', 64), null);

        $response = $this->withSession([SamlService::STATE_KEY => str_repeat('a', 40)])
            ->get('/saml/callback?code='.str_repeat('c', 64));

        $response->assertForbidden();
        $this->assertGuest();
    }

    public function test_callback_rejects_a_different_state(): void
    {
        $code = str_repeat('d', 64);
        $this->mockPull($code, [
            'state' => str_repeat('b', 40),
            'attributes' => [
                'email' => ['laravel@lab.local'],
                'firstName' => ['laravel'],
                'lastName' => ['laravel'],
            ],
            'iat' => time(),
        ]);

        $response = $this->withSession([SamlService::STATE_KEY => str_repeat('a', 40)])
            ->get('/saml/callback?code='.$code);

        $response->assertForbidden();
        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'laravel@lab.local']);
    }

    public function test_pull_rejects_a_missing_bridge_prefix(): void
    {
        config(['saml.bridge_redis_prefix' => null]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SAML_BRIDGE_REDIS_PREFIX ausente.');

        app(SamlService::class)->pull(str_repeat('a', 64));
    }

    public function test_logout_ends_the_session(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get('/saml/logout');

        $response->assertRedirect(url('/sp-bridge/logout.php'));
        $this->assertGuest();
    }

    /**
     * @param  array{state: string, attributes: array<string, list<string>>, iat: int}|null  $payload
     */
    private function mockPull(string $code, ?array $payload): void
    {
        $saml = $this->mock(SamlService::class);
        $saml->shouldReceive('pull')->once()->with($code)->andReturn($payload);
    }
}
