<?php

namespace Featurevisor\Tests;

use PHPUnit\Framework\TestCase;

class FeaturevisorCliOptionsTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('FEATUREVISOR_CLI_TEST')) define('FEATUREVISOR_CLI_TEST', true);
        require_once dirname(__DIR__).'/featurevisor';
    }

    public function testAliasesAndValueFormsAreEquivalent(): void
    {
        foreach ([
            ['keyPattern', 'key-pattern', 'flag with spaces'],
            ['assertionPattern', 'assertion-pattern', 'country: nl'],
            ['entityType', 'entity-type', 'scenario'],
            ['projectDirectoryPath', 'project-directory-path', "a project's directory"],
            ['projectDirectoryPath', 'root-directory-path', "a project's directory"],
            ['projectDirectoryPath', 'rootDirectoryPath', "a project's directory"],
            ['populateUuid', 'populate-uuid', 'user id'],
        ] as [$canonical, $alias, $value]) {
            $expected = \parseCliArguments(['featurevisor', 'test', '--'.$canonical.'='.$value]);
            foreach ([$canonical, $alias] as $spelling) {
                self::assertSame($expected, \parseCliArguments(['featurevisor', 'test', '--'.$spelling, $value]));
                self::assertSame($expected, \parseCliArguments(['featurevisor', 'test', '--'.$spelling.'='.$value]));
            }
            if ($canonical === 'projectDirectoryPath') self::assertSame($value, $expected['rootDirectoryPath']);
        }
        foreach ([['onlyFailures', 'only-failures'], ['showDatafile', 'show-datafile']] as [$canonical, $alias]) {
            foreach ([$canonical, $alias] as $spelling) {
                self::assertTrue(\parseCliArguments(['featurevisor', 'test', '--'.$spelling])[$canonical]);
                self::assertTrue(\parseCliArguments(['featurevisor', 'test', '--'.$spelling, 'true'])[$canonical]);
                self::assertFalse(\parseCliArguments(['featurevisor', 'test', '--'.$spelling.'=false'])[$canonical]);
            }
        }
        foreach (['--n', '-n'] as $option) {
            foreach ([[$option, '2'], [$option.'=2']] as $arguments) {
                $options = \parseCliArguments(array_merge(['featurevisor', 'benchmark'], $arguments));
                self::assertSame('2', $options['n']);
                \validateCliArguments($options);
            }
        }
    }

    public function testRepeatedSelectorsAndQuotedJson(): void
    {
        $context = '{"name":"O\'Reilly; $(echo unsafe) 東京", "active":true}';
        $options = \parseCliArguments(['featurevisor', 'assess-distribution',
            '--context', $context, '--target=web one', '--target', 'mobile', '--target=web one',
            '--populate-uuid=userId', '--populateUuid', 'device id']);
        self::assertSame(['web one', 'mobile'], $options['targets']);
        self::assertSame(['userId', 'device id'], $options['populateUuid']);
        self::assertSame($context, $options['context']);
        \validateCliArguments($options);
    }

    public function testLegacyIgnoredOptionsRemainAccepted(): void
    {
        $options = \parseCliArguments(['featurevisor', 'test', '--with-scopes', '--with-tags', '--schema-version=2']);
        self::assertTrue($options['withScopes']);
        self::assertTrue($options['withTags']);
        self::assertSame('2', $options['schemaVersion']);
    }

    public function testUsageErrorsAndHelpNeverDelegate(): void
    {
        $directory = sys_get_temp_dir().'/featurevisor options '.bin2hex(random_bytes(6));
        mkdir($directory);
        file_put_contents($directory.'/npx', "#!/bin/sh\nprintf called > '".str_replace("'", "'\\''", $directory)."/called'\nexit 19\n");
        chmod($directory.'/npx', 0755);
        $oldPath = getenv('PATH');
        putenv('PATH='.$directory.PATH_SEPARATOR.$oldPath);
        $run = static function (array $arguments): array {
            $process = proc_open(array_merge([PHP_BINARY, dirname(__DIR__).'/featurevisor'], $arguments),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            return [proc_close($process), $stdout, $stderr];
        };
        try {
            foreach (['test', 'benchmark', 'assess-distribution'] as $command) {
                foreach ([
                    ['--unknown'], ['extra'], ['--n=0'], ['-n', '-2'], ['--n=1.5'],
                    ['--inflate=0'], ['--entity-type=unknown'], ['--context=[]'],
                    ['--context={'], ['--context=null'], ['--context={} trailing'],
                    ['--target='], ['--populate-uuid='], ['--root-directory-path='],
                    ['--only-failures=invalid'], ['--target'], ['--populate-uuid'],
                    ['--key-pattern'], ['--key-pattern=a', '--keyPattern=b'],
                    ['--target=web', 'extra'], ['--populate-uuid=userId', 'extra'], ['---n=2'],
                ] as $options) {
                    [$code, $stdout, $stderr] = $run(array_merge([$command, '--json'], $options));
                    self::assertNotSame(0, $code, json_encode($options));
                    self::assertSame('', $stdout);
                    self::assertNotSame('', $stderr);
                    self::assertFileDoesNotExist($directory.'/called');
                }
            }
            foreach ([[], ['unknown'], ['benchmark'], ['assess-distribution'],
                ['benchmark', '--feature=ready', '--variation', '--variable=text']] as $options) {
                [$code, $stdout, $stderr] = $run($options);
                self::assertNotSame(0, $code);
                self::assertSame('', $stdout);
                self::assertNotSame('', $stderr);
                self::assertFileDoesNotExist($directory.'/called');
            }
            foreach ([['--help'], ['test', '-h'], ['benchmark', '--help'], ['assess-distribution', '--help']] as $options) {
                [$code, $stdout, $stderr] = $run($options);
                self::assertSame(0, $code);
                self::assertSame('', $stderr);
                foreach (['--root-directory-path', '--key-pattern', '--populate-uuid', '--show-datafile'] as $option) {
                    self::assertStringContainsString($option, $stdout);
                }
                self::assertFileDoesNotExist($directory.'/called');
            }
        } finally {
            putenv('PATH='.$oldPath);
            foreach (glob($directory.'/*') as $file) unlink($file);
            rmdir($directory);
        }
    }
}
