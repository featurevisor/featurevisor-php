<?php

namespace Featurevisor\Tests;

use PHPUnit\Framework\TestCase;

final class ReadmeInitializationTest extends TestCase
{
    public function testInitializationAgainstLocalHttpFixture(): void
    {
        $root = dirname(__DIR__);
        $readme = file_get_contents($root . '/README.md');
        self::assertSame(1, preg_match('/## Create an instance\n.*?```php\n(.*?)\n```/s', $readme, $match));
        self::assertSame(1, substr_count($match[1], 'https://cdn.example.com/featurevisor-all.json'));
        self::assertStringContainsString(
            'https://github.com/featurevisor/featurevisor-example-php', $readme
        );
        self::assertStringNotContainsString('featurevisor/featurevisor-php-example', $readme);
        $directory = sys_get_temp_dir() . '/featurevisor-readme-' . bin2hex(random_bytes(8));
        mkdir($directory);
        $server = null;
        try {
            // Reserve an available loopback port before starting PHP's fixture server.
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $address = stream_socket_get_name($socket, false);
            fclose($socket);
            $router = $directory . '/router.php';
            file_put_contents($router, '<?php http_response_code((int) file_get_contents(__DIR__ . "/status"));'
                . ' echo file_get_contents(__DIR__ . "/body");');
            $server = proc_open([PHP_BINARY, '-S', $address, $router], [
                0 => ['pipe', 'r'], 1 => ['file', $directory . '/server.log', 'a'],
                2 => ['file', $directory . '/server.log', 'a'],
            ], $pipes, $directory);
            self::assertIsResource($server);
            fclose($pipes[0]);
            $ready = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $connection = @stream_socket_client('tcp://' . $address, $errno, $message, 0.05);
                if ($connection !== false) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(20000);
            }
            self::assertTrue($ready, 'Local HTTP fixture did not start');
            $source = str_replace('https://cdn.example.com/featurevisor-all.json',
                'http://' . $address . '/datafile.json', $match[1]);
            $script = $directory . '/main.php';
            file_put_contents($script, $source);
            $fixture = '{"schemaVersion":"2","revision":"readme","segments":{},"variables":{},'
                . '"features":{"checkout":{"hash":"checkout","bucketBy":"userId",'
                . '"traffic":[{"key":"all","segments":"*","percentage":100000}]}}}';
            foreach ([[200, $fixture, false, "true\n"],
                [404, $fixture, true, 'Could not load datafile:'],
                [503, $fixture, true, 'Could not load datafile:'],
                [200, '{', true, 'JsonException']] as [$status, $body, $failure, $expected]) {
                file_put_contents($directory . '/status', (string) $status);
                file_put_contents($directory . '/body', $body);
                $this->execute($script, $root, $directory, $failure, $expected);
            }
            proc_terminate($server);
            proc_close($server);
            $server = null;
            $this->execute($script, $root, $directory, true, 'Could not load datafile:');
        } finally {
            if (is_resource($server)) {
                proc_terminate($server);
                proc_close($server);
            }
            foreach (glob($directory . '/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function execute(string $script, string $root, string $directory, bool $failure, string $expected): void
    {
        $outputFile = $directory . '/output';
        $errorFile = $directory . '/errors';
        $process = proc_open([PHP_BINARY, '-d', 'allow_url_fopen=1', '-d', 'default_socket_timeout=2', $script], [
            0 => ['pipe', 'r'], 1 => ['file', $outputFile, 'w'], 2 => ['file', $errorFile, 'w'],
        ], $pipes, $root);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $exit = proc_close($process);
        $output = file_get_contents($outputFile) . file_get_contents($errorFile);
        self::assertSame($failure, $exit !== 0, $output);
        self::assertStringContainsString($expected, $output);
    }
}
