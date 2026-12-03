<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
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

        $headers = $http_response_header ?? [];
        $this->assertNotFalse($body);
        $this->assertTrue(
            collect($headers)->contains(fn (string $header): bool => str_starts_with($header, 'HTTP/') && str_contains($header, ' 303 ')),
        );
        $this->assertTrue(
            collect($headers)->contains(fn (string $header): bool => str_starts_with($header, 'Location: http://localhost:4000/api/saml/sso')),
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
}
