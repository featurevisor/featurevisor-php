<?php

namespace Featurevisor\Tests;

use PHPUnit\Framework\TestCase;

class FeaturevisorCliProcessTest extends TestCase
{
    public function testDelegatedFiltersAndProjectPathsAreNotShellSplit(): void
    {
        $directory = sys_get_temp_dir()."/featurevisor project's path ".bin2hex(random_bytes(6));
        mkdir($directory);
        $oldPath = getenv('PATH');
        $script = <<<'PHP'
#!/usr/bin/env php
<?php
file_put_contents(__DIR__.'/calls', json_encode(['cwd' => getcwd(), 'args' => array_slice($argv, 1)])."\n", FILE_APPEND);
echo '{"kind":"featurevisor.test-execution","schemaVersion":1,"tests":[]}';
PHP;
        file_put_contents($directory.'/npx', $script);
        chmod($directory.'/npx', 0755);
        putenv('PATH='.$directory.PATH_SEPARATOR.$oldPath);
        try {
            $case = '[null,"scenario","quoted spec",0,null]';
            $pattern = "O'Reilly; \$(echo unsafe) 東京";
            $options = \parseCliArguments(['featurevisor', 'test', '--key-pattern', $pattern,
                '--assertion-pattern', 'country: nl', '--case', $case]);
            self::assertSame([], \getTests($directory, $options, "web team's set"));
            $options['keyPattern'] = '0';
            $options['assertionPattern'] = '';
            self::assertSame([], \getTests($directory, $options));
            $calls = array_map(static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR),
                file($directory.'/calls', FILE_IGNORE_NEW_LINES));
            self::assertSame(realpath($directory), $calls[0]['cwd']);
            foreach (['--keyPattern='.$pattern, '--assertionPattern=country: nl', '--case='.$case, "--set=web team's set"] as $argument) {
                self::assertContains($argument, $calls[0]['args']);
            }
            self::assertContains('--keyPattern=0', $calls[1]['args']);
            self::assertContains('--assertionPattern=', $calls[1]['args']);
        } finally {
            putenv('PATH='.$oldPath);
            foreach (glob($directory.'/*') as $file) unlink($file);
            rmdir($directory);
        }
    }

    public function testBuiltBaseAndTargetCacheEntriesCannotOverwriteEachOther(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor-cache-'.bin2hex(random_bytes(6));
        mkdir($directory);
        $oldPath = getenv('PATH');
        $script = <<<'PHP'
#!/usr/bin/env php
<?php
$environment = null;
$target = null;
foreach ($argv as $argument) {
    if (strpos($argument, '--environment=') === 0) $environment = substr($argument, 14);
    if (strpos($argument, '--target=') === 0) $target = substr($argument, 9);
}
echo json_encode(['schemaVersion' => '2', 'revision' => json_encode([$environment, $target]), 'features' => (object) [], 'segments' => (object) [], 'variables' => (object) []]);
PHP;
        file_put_contents($directory.'/npx', $script);
        chmod($directory.'/npx', 0755);
        putenv('PATH='.$directory.PATH_SEPARATOR.$oldPath);
        ob_start();
        try {
            $environments = [false, 'false', 'prod', 'prod-target-web', 'prod-target-a', "café\"\\\n東京"];
            $targets = ['web', 'a-target-b', 'b', "web\"\\\n東京"];
            $cache = \buildDatafiles($directory, ['environments' => $environments], $targets);
            self::assertCount(count($environments) * (count($targets) + 1), $cache);
            foreach ($environments as $environment) {
                foreach (array_merge([null], $targets) as $target) {
                    $datafile = \getDatafileForAssertion(['environment' => $environment, 'target' => $target], $cache);
                    self::assertIsString($datafile);
                    $decoded = json_decode($datafile, true, 512, JSON_THROW_ON_ERROR);
                    self::assertSame([$environment === false ? null : $environment, $target], json_decode($decoded['revision'], true, 512, JSON_THROW_ON_ERROR));
                }
            }
        } finally {
            ob_end_clean();
            putenv('PATH='.$oldPath);
            unlink($directory.'/npx');
            rmdir($directory);
        }
    }

    public function testRuntimeProjectSelectionsAndExitStatuses(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor cli '.bin2hex(random_bytes(6));
        mkdir($directory);
        $oldPath = getenv('PATH');
        $script = <<<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 2);
file_put_contents(__DIR__.'/calls', json_encode($args)."\n", FILE_APPEND);
if ($args[0] === 'config') echo file_get_contents(__DIR__.'/config');
elseif ((json_decode(file_get_contents(__DIR__.'/config'), true)['sets'] ?? null) === false && array_filter($args, static fn(string $arg): bool => strpos($arg, '--set=') === 0)) { fwrite(STDERR, 'This project does not configure sets. Omit --set.'); exit(17); }
elseif (in_array('--set=missing', $args, true)) { fwrite(STDERR, 'Unknown set'); exit(17); }
elseif ($args[0] === 'list' && in_array('--tests', $args, true)) echo '{"kind":"featurevisor.test-execution","schemaVersion":1,"tests":[{"key":"ready","feature":"ready","assertions":[{"at":50,"expectedToBeEnabled":true}]}]}';
elseif ($args[0] === 'list') echo in_array('--targets', $args, true) ? '["all","web"]' : '[]';
else echo '{"schemaVersion":"2","revision":"test","segments":{},"features":{"ready":{"bucketBy":"userId","traffic":[{"key":"everyone","segments":"*","percentage":100000}]}},"variables":{}}';
PHP;
        file_put_contents($directory.'/npx', $script);
        chmod($directory.'/npx', 0755);
        putenv('PATH='.$directory.PATH_SEPARATOR.$oldPath);
        $run = static function (string $command, array $args) use ($directory): array {
            $process = proc_open(array_merge([PHP_BINARY, dirname(__DIR__).'/featurevisor', $command, '--projectDirectoryPath='.$directory, '--feature=ready', '--n=2'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]).stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($process), $output];
        };
        try {
            foreach (['test', 'benchmark', 'assess-distribution'] as $command) {
                foreach (['--inflate=0', '--inflate=-5', '--inflate=1.5', '--inflate=invalid', '--inflate=', '--inflate=1foo', '--inflate'] as $option) {
                    [$code, $output] = $run($command, [$option]);
                    self::assertNotSame(0, $code, $output);
                    self::assertStringContainsString('--inflate', $output);
                    self::assertFileDoesNotExist($directory.'/calls', 'Invalid inflation delegated to Node');
                }
            }
            file_put_contents($directory.'/config', '{"environments":false,"sets":false}');
            foreach (['test', 'benchmark', 'assess-distribution'] as $command) {
                foreach ([[], ['--set=blue'], ['--set='], ['--set=0']] as $options) {
                    file_put_contents($directory.'/calls', '');
                    [$code, $output] = $run($command, $options);
                    self::assertSame($options === [], $code === 0, $output);
                    $calls = array_map(static fn(string $line): array => json_decode($line, true), file($directory.'/calls', FILE_IGNORE_NEW_LINES));
                    if ($options === ['--set=']) {
                        self::assertSame([], $calls);
                        self::assertStringContainsString('nonempty value', $output);
                        continue;
                    }
                    $delegated = array_filter($calls, static fn(array $args): bool => $args[0] !== 'config');
                    self::assertNotEmpty($delegated);
                    foreach ($delegated as $args) {
                        self::assertSame($options, array_values(array_filter($args, static fn(string $arg): bool => strpos($arg, '--set=') === 0)));
                    }
                    if ($options !== []) self::assertStringContainsString('Omit --set', $output);
                }
            }
            foreach (['benchmark', 'assess-distribution'] as $command) {
                file_put_contents($directory.'/config', '{"environments":false}');
                [$code, $output] = $run($command, ['--set=blue', '--target=all', '--target=web']);
                self::assertSame(0, $code, $output);
                self::assertStringContainsString('Target: all', $output);
                self::assertStringContainsString('Target: web', $output);
                self::assertNotSame(0, $run($command, ['--environment=production'])[0]);
                self::assertNotSame(0, $run($command, ['--set=missing'])[0]);
                self::assertNotSame(0, $run($command, ['--target=missing'])[0]);
                file_put_contents($directory.'/config', '{"environments":["production"]}');
                self::assertNotSame(0, $run($command, [])[0]);
                self::assertNotSame(0, $run($command, ['--environment=missing'])[0]);
                [$code, $output] = $run($command, ['--environment=production']);
                self::assertSame(0, $code, $output);
            }
            $calls = array_map(static fn(string $line): array => json_decode($line, true), file($directory.'/calls', FILE_IGNORE_NEW_LINES));
            $selected = array_values(array_filter($calls, static fn(array $args): bool => $args[0] === 'build' && in_array('--set=blue', $args, true)));
            self::assertCount(4, $selected);
            foreach ($selected as $args) {
                self::assertFalse((bool) array_filter($args, static fn(string $arg): bool => strpos($arg, '--environment=') === 0));
            }
            file_put_contents($directory.'/config', '{"environments":false}');
            foreach (['test', 'benchmark', 'assess-distribution'] as $command) {
                foreach ([[], ['--inflate=1']] as $options) {
                    file_put_contents($directory.'/calls', '');
                    [$code, $output] = $run($command, $options);
                    self::assertSame(0, $code, $output);
                    $calls = array_map(static fn(string $line): array => json_decode($line, true), file($directory.'/calls', FILE_IGNORE_NEW_LINES));
                    $builds = array_filter($calls, static fn(array $args): bool => $args[0] === 'build');
                    self::assertNotEmpty($builds);
                    foreach ($builds as $args) {
                        self::assertSame($options, array_values(array_filter($args, static fn(string $arg): bool => strpos($arg, '--inflate=') === 0)));
                    }
                }
            }
        } finally {
            putenv('PATH='.$oldPath);
            foreach (glob($directory.'/*') as $file) unlink($file);
            rmdir($directory);
        }
    }

    public function testASpecLintRefusesFailsEveryCaseWithOneErrorPerRefusalAndTheOthersRun(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor refused '.bin2hex(random_bytes(6));
        mkdir($directory);
        $oldPath = getenv('PATH');
        $script = <<<'PHP'
#!/usr/bin/env php
<?php
$args = array_slice($argv, 2);
if ($args[0] === 'config') echo '{"environments":false,"sets":false}';
elseif ($args[0] === 'list' && in_array('--tests', $args, true)) echo json_encode(['kind' => 'featurevisor.test-execution', 'schemaVersion' => 1, 'tests' => [
    ['feature' => 'ready', 'assertions' => [['description' => 'The ${{ row.plan }} plan', 'at' => 50, 'expectedToBeEnabled' => true, '_case' => ['id' => 'a', 'assertionIndex' => 0, 'refusal' => [['path' => ['assertions', 0, 'description'], 'message' => 'Unknown matrix value "row.plan"']]]], ['at' => 60, 'expectedToBeEnabled' => true, '_case' => ['id' => 'b', 'assertionIndex' => 1, 'refusal' => [['path' => ['assertions', 1], 'message' => 'Not run, since lint refuses this spec at assertions.0.description']]]]],
        '_test' => ['source' => 'tests/features/ready.spec.yml', 'set' => null, 'entityType' => 'feature', 'refusal' => [
            ['path' => ['assertions', 0, 'description'], 'message' => 'Unknown matrix value "row.plan"'], ['path' => [], 'message' => 'Not a spec']]]],
    ['feature' => 'other', 'assertions' => [['at' => 50, 'expectedToBeEnabled' => true, '_case' => ['id' => 'c', 'assertionIndex' => 0]]], '_test' => ['source' => 'tests/features/other.spec.yml', 'set' => null, 'entityType' => 'feature']],
]]);
elseif ($args[0] === 'list') echo '[]';
else echo '{"schemaVersion":"2","revision":"test","segments":{},"features":{"other":{"bucketBy":"userId","traffic":[{"key":"everyone","segments":"*","percentage":100000}]}},"variables":{}}';
PHP;
        file_put_contents($directory.'/npx', $script);
        chmod($directory.'/npx', 0755);
        putenv('PATH='.$directory.PATH_SEPARATOR.$oldPath);
        try {
            $process = proc_open([PHP_BINARY, dirname(__DIR__).'/featurevisor', 'test', '--projectDirectoryPath='.$directory, '--json'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            self::assertNotSame(0, $code, $output);
            $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
            self::assertFalse($report['passed']);
            [$refused, $other] = $report['results'];
            self::assertFalse($refused['passed']);
            self::assertCount(2, $refused['cases']);
            [$first, $second] = $refused['cases'];
            // Each case carries the refusals of its own, and one with none falls back to the spec's.
            self::assertFalse($first['passed']);
            self::assertSame(['tests/features/ready.spec.yml, assertions.0.description: Unknown matrix value "row.plan"'], array_map(static fn(array $error): string => $error['message'], $first['errors']));
            self::assertSame('invalid_test_spec', $first['errors'][0]['details']['code']);
            self::assertFalse($second['passed']);
            self::assertSame(['tests/features/ready.spec.yml, assertions.1: Not run, since lint refuses this spec at assertions.0.description'], array_map(static fn(array $error): string => $error['message'], $second['errors']));
            self::assertTrue($other['passed'], $output);
        } finally {
            putenv('PATH='.$oldPath);
            foreach (glob($directory.'/*') as $file) unlink($file);
            rmdir($directory);
        }
    }

    public static function setUpBeforeClass(): void
    {
        if (!defined('FEATUREVISOR_CLI_TEST')) define('FEATUREVISOR_CLI_TEST', true);
        require_once dirname(__DIR__).'/featurevisor';
    }

    public function testNodeCommandPrefersTheNearestLocalCliEntry(): void
    {
        $root = realpath(sys_get_temp_dir()).'/featurevisor-node-cli-'.bin2hex(random_bytes(6));
        $project = $root.'/packages/flags';
        mkdir($project, 0777, true);
        self::assertSame([PHP_OS_FAMILY === 'Windows' ? 'npx.cmd' : 'npx', 'featurevisor', 'config'], \nodeCommand($project, ['config']));
        mkdir($root.'/node_modules/@featurevisor/cli', 0777, true);
        $entry = $root.'/node_modules/@featurevisor/cli/bin.js';
        touch($entry);
        try {
            self::assertSame(['node', $entry, 'list', '--set=a b'], \nodeCommand($project, ['list', '--set=a b']));
        } finally {
            unlink($entry);
            rmdir($root.'/node_modules/@featurevisor/cli');
            rmdir($root.'/node_modules/@featurevisor');
            rmdir($root.'/node_modules');
            rmdir($project);
            rmdir($root.'/packages');
            rmdir($root);
        }
    }

    public function testArgumentListsRunWithoutAShellInTheGivenDirectory(): void
    {
        $directory = realpath(sys_get_temp_dir());
        $output = \executeCommand([PHP_BINARY, '-r', 'echo json_encode([getcwd(), $argv[1]]);', "it's \"quoted\" \$(x)"], $directory);
        self::assertSame([$directory, "it's \"quoted\" \$(x)"], json_decode($output, true, 512, JSON_THROW_ON_ERROR));
    }

    public function testWarningOnSuccessDoesNotCorruptJson(): void
    {
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg(
            'fwrite(STDERR, "mutation warning\n"); echo "{\"ok\":true}\n";'
        );
        self::assertSame(['ok' => true], json_decode(\executeCommand($command), true, 512, JSON_THROW_ON_ERROR));
    }

    public function testLargeStderrOnFailureRetainsExitCodeAndDiagnostics(): void
    {
        $command = escapeshellarg(PHP_BINARY).' -r '.escapeshellarg(
            'fwrite(STDERR, str_repeat("W", 262144)."\nsyntax error at build staging\n"); exit(17);'
        );
        try {
            \executeCommand($command);
            self::fail('A failing command was accepted');
        } catch (\RuntimeException $error) {
            self::assertStringContainsString('exit code 17', $error->getMessage());
            self::assertStringContainsString('syntax error at build staging', $error->getMessage());
            self::assertGreaterThan(262144, strlen($error->getMessage()));
        }
    }
}
