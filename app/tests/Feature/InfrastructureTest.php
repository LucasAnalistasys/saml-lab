<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\SamlService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('integration')]
class InfrastructureTest extends TestCase
{
    public function test_bridge_login_redirects_to_mocksaml(): void
    {
        $state = str_repeat('a', 40);
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);
        $body = file_get_contents(
            'http://saml-lab-nginx/sp-bridge/login.php?state='.$state,
            false,
            $context,
        );

        $metadata = [];
        require '/var/www/simplesamlphp/metadata/saml20-idp-remote.php';
        $sso = $metadata['https://saml.example.com/entityid']['SingleSignOnService'][0]['Location'];

        $headers = $http_response_header ?? [];
        $this->assertNotFalse($body);
        $this->assertTrue(
            collect($headers)->contains(fn (string $header): bool => str_starts_with($header, 'HTTP/') && str_contains($header, ' 303 ')),
        );
        $this->assertTrue(
            collect($headers)->contains(fn (string $header): bool => str_starts_with($header, 'Location: '.$sso)),
        );
        $this->assertTrue(
            collect($headers)->contains(fn (string $header): bool => str_starts_with($header, 'Set-Cookie: SimpleSAML=')),
        );
    }

    public function test_oracle_answers_dual(): void
    {
        $row = DB::connection('oracle')->selectOne('select 1 as ok from dual');

        $this->assertSame(1, (int) $row->ok);
    }

    public function test_redis_answers_ping(): void
    {
        $pong = Redis::connection()->ping();

        $this->assertTrue($pong === true || $pong === 'PONG' || $pong === '+PONG');
    }

    public function test_user_is_stored_on_oracle_and_removed(): void
    {
        $email = 'integration+'.Str::uuid().'@lab.local';

        try {
            $user = User::on('oracle')->firstOrCreate(
                ['email' => $email],
                ['name' => 'Integration', 'password' => Str::password(32)],
            );

            $this->assertSame('oracle', $user->getConnectionName());
            $stored = User::on('oracle')->where('email', $email)->first();
            $this->assertNotNull($stored);
            $this->assertSame($email, $stored->email);
            $this->assertNotNull($stored->id);
        } finally {
            User::on('oracle')->where('email', $email)->delete();
        }

        $this->assertNull(User::on('oracle')->where('email', $email)->first());
    }

    public function test_bridge_code_ignores_the_laravel_redis_prefix(): void
    {
        $previousPrefix = getenv('REDIS_PREFIX');
        $previousName = getenv('APP_NAME');
        $code = bin2hex(random_bytes(32));
        $state = str_repeat('b', 40);

        putenv('REDIS_PREFIX=prefixo-alheio-');
        putenv('APP_NAME=OutroAplicativo');
        config([
            'app.name' => 'OutroAplicativo',
            'database.redis.options.prefix' => 'prefixo-alheio-',
        ]);

        try {
            require_once '/var/www/sp-bridge/bridge.php';
            bridge_store($code, [
                'state' => $state,
                'attributes' => [
                    'email' => ['bridge@lab.local'],
                    'firstName' => ['bridge'],
                    'lastName' => ['bridge'],
                ],
                'iat' => time(),
            ]);

            $payload = app(SamlService::class)->pull($code);

            $this->assertIsArray($payload);
            $this->assertSame($state, $payload['state']);
            $this->assertSame('bridge@lab.local', $payload['attributes']['email'][0]);
            $this->assertNull(app(SamlService::class)->pull($code));
        } finally {
            $this->deleteBridgeCode($code);
            putenv('REDIS_PREFIX='.(is_string($previousPrefix) ? $previousPrefix : ''));
            putenv('APP_NAME='.(is_string($previousName) ? $previousName : ''));
        }
    }

    public function test_bridge_fails_when_its_prefix_is_missing(): void
    {
        $environment = getenv();
        unset($environment['SAML_BRIDGE_REDIS_PREFIX']);
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, '-r', "require '/var/www/sp-bridge/bridge.php'; bridge_redis();"],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );

        $this->assertIsResource($process);
        $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        $this->assertStringContainsString('SAML_BRIDGE_REDIS_PREFIX ausente', $output);
    }

    private function deleteBridgeCode(string $code): void
    {
        $prefix = getenv('SAML_BRIDGE_REDIS_PREFIX');
        if (! is_string($prefix) || $prefix === '') {
            return;
        }

        $redis = new \Redis();
        $redis->connect((string) config('database.redis.default.host'), (int) config('database.redis.default.port'), 1.5);
        $redis->select((int) config('database.redis.default.database'));
        $redis->del($prefix.'saml_bridge:'.$code);
        $redis->close();
    }
}
