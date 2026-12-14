<?php

namespace Tests\Feature;

use Tests\TestCase;

class BridgeLogoutTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $bridge = file_exists('/var/www/sp-bridge/bridge.php')
            ? '/var/www/sp-bridge/bridge.php'
            : dirname(__DIR__, 3).'/sp-bridge/public/bridge.php';
        require_once $bridge;
    }

    public function test_only_the_configured_grupopzm_callback_maps_to_the_pzm_login(): void
    {
        $login = bridge_logout_return_for('http://localhost:9090/grupopzm/saml/callback');

        $this->assertSame('http://localhost:9090/grupopzm/login.php', $login);
        $this->assertStringNotContainsString('logout.php', (string) $login);
        $this->assertNull(bridge_logout_return_for('http://localhost:9090/outro/saml/callback'));
        $this->assertNull(bridge_logout_return_for('http://evil.example/grupopzm/saml/callback'));
        $this->assertNull(bridge_logout_return_for('http://localhost:9090/grupopzm/login.php'));
        $this->assertNull(bridge_logout_return_for('http://localhost:9090/grupopzm/logout.php'));
    }

    public function test_live_logout_ignores_a_browser_return_and_uses_the_simplesaml_api(): void
    {
        $plain = $this->bridgeLogout('/sp-bridge/logout.php');
        $forged = $this->bridgeLogout('/sp-bridge/logout.php?ReturnTo='.rawurlencode('http://evil.example/phish'));

        $this->assertSame(303, $plain['status']);
        $this->assertSame('http://localhost:9090/grupopzm/login.php', $plain['redirect']);
        $this->assertSame(303, $forged['status']);
        $this->assertSame('http://localhost:9090/grupopzm/login.php', $forged['redirect']);
        $this->assertStringNotContainsString('evil.example', $forged['redirect'].$forged['body']);
        $this->assertStringNotContainsString('logout.php', (string) $plain['redirect']);
    }

    public function test_disallowed_callback_is_refused_before_a_redirect(): void
    {
        $runner = tempnam(sys_get_temp_dir(), 'bridge-logout-');
        $bridge = file_exists('/var/www/sp-bridge/bridge.php')
            ? '/var/www/sp-bridge/bridge.php'
            : dirname(__DIR__, 3).'/sp-bridge/public/bridge.php';
        file_put_contents($runner, <<<PHP
<?php
putenv('PZM_SAML_CALLBACK_URL=http://evil.example/grupopzm/saml/callback');
\$_ENV['PZM_SAML_CALLBACK_URL'] = 'http://evil.example/grupopzm/saml/callback';
require '{$bridge}';
bridge_logout_return();
echo 'redirecionou';
PHP);
        $process = proc_open([PHP_BINARY, $runner], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $stdout = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        @unlink($runner);

        $this->assertSame('retorno de logout indisponivel', $stdout);
        $this->assertStringNotContainsString('redirecionou', $stdout);
        $this->assertStringNotContainsString('evil.example', $stdout);
    }

    public function test_an_active_mock_sp_session_is_cleared_by_the_simplesaml_logout_api(): void
    {
        $autoload = '/var/www/simplesamlphp/src/_autoload.php';
        $logout = file_exists('/var/www/sp-bridge/logout.php')
            ? '/var/www/sp-bridge/logout.php'
            : dirname(__DIR__, 3).'/sp-bridge/public/logout.php';
        if (! is_file($autoload) || ! is_file($logout)) {
            $this->markTestSkipped('SimpleSAMLphp ou a bridge ausente neste processo.');
        }

        $marker = tempnam(sys_get_temp_dir(), 'ssp-logout-state-');
        $router = tempnam(sys_get_temp_dir(), 'ssp-logout-router-');
        file_put_contents($router, <<<PHP
<?php
require '{$autoload}';
\$_SERVER['HTTP_HOST'] = '127.0.0.1:18089';
\$_SERVER['REQUEST_URI'] = \$_SERVER['REQUEST_URI'] ?? '/';
\$path = parse_url(\$_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (\$path === '/prime') {
    \$session = SimpleSAML\Session::getSessionFromRequest();
    \$session->doLogin('mock-sp', [
        'Attributes' => [],
        'LogoutState' => [
            'saml:logout:Type' => 'saml2',
            'saml:logout:IdP' => 'https://saml.example.com/entityid',
            'saml:logout:NameID' => 'lab',
            'saml:logout:SessionIndex' => '1',
        ],
    ]);
    http_response_code(204);
    return true;
}
if (\$path === '/check') {
    \$auth = new SimpleSAML\Auth\Simple('mock-sp');
    echo \$auth->isAuthenticated() ? 'sim' : 'nao';
    return true;
}
register_shutdown_function(function () {
    \$auth = new SimpleSAML\Auth\Simple('mock-sp');
    file_put_contents('{$marker}', \$auth->isAuthenticated() ? 'sim' : 'nao');
});
require '{$logout}';
return true;
PHP);

        $process = proc_open(
            [PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:18089', $router],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        $this->assertIsResource($process);

        try {
            $primed = $this->waitForSsp('http://127.0.0.1:18089/prime');
            $cookie = $this->cookieHeader($primed['headers']);
            $before = $this->sspRequest('http://127.0.0.1:18089/check', $cookie);
            $after = $this->sspRequest('http://127.0.0.1:18089/logout', $cookie);
            $cleared = is_file($marker) ? (string) file_get_contents($marker) : '';

            $this->assertSame(204, $primed['status']);
            $this->assertSame('sim', $before['body']);
            $this->assertSame(303, $after['status']);
            $this->assertSame('http://localhost:9090/grupopzm/login.php', $after['redirect']);
            $this->assertStringNotContainsString('logout.php', (string) $after['redirect']);
            $this->assertSame('nao', $cleared);
        } finally {
            proc_terminate($process);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            @unlink($router);
            @unlink($marker);
        }
    }

    /**
     * @return array{status: int, body: string, redirect: string|false, headers: list<string>}
     */
    private function waitForSsp(string $url): array
    {
        for ($attempt = 0; $attempt < 30; $attempt++) {
            $response = $this->sspRequest($url, '');
            if ($response['status'] !== 0) {
                return $response;
            }
            usleep(100000);
        }

        $this->fail('servidor SimpleSAMLphp de teste nao respondeu');
    }

    /**
     * @return array{status: int, body: string, redirect: string|false, headers: list<string>}
     */
    private function sspRequest(string $url, string $cookie): array
    {
        $header = "User-Agent: BridgeLogoutTest\r\n";
        if ($cookie !== '') {
            $header .= 'Cookie: '.$cookie."\r\n";
        }
        $context = stream_context_create([
            'http' => [
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 0,
                'timeout' => 5,
                'header' => $header,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        $redirect = false;
        $headers = $http_response_header ?? [];
        foreach ($headers as $line) {
            if (preg_match('/\AHTTP\/\S+\s+(\d+)/', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
            if (str_starts_with($line, 'Location: ')) {
                $redirect = substr($line, 10);
            }
        }

        return [
            'status' => $status,
            'body' => is_string($body) ? $body : '',
            'redirect' => $redirect,
            'headers' => $headers,
        ];
    }

    /**
     * @param  list<string>  $headers
     */
    private function cookieHeader(array $headers): string
    {
        $pairs = [];
        foreach ($headers as $header) {
            if (! str_starts_with($header, 'Set-Cookie: ')) {
                continue;
            }
            $pairs[] = trim(explode(';', substr($header, 12), 2)[0]);
        }

        return implode('; ', $pairs);
    }

    /**
     * @return array{status: int, body: string, redirect: string|false}
     */
    private function bridgeLogout(string $path): array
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
}
