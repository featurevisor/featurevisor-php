<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use PHPUnit\Framework\TestCase;

final class RuntimeIngressTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('FEATUREVISOR_CLI_TEST')) define('FEATUREVISOR_CLI_TEST', true);
        require_once dirname(__DIR__).'/featurevisor';
    }

    public function testEnvelopeKeepsRuntimeMapsAndNestedJsonContainersDistinct(): void
    {
        $runtime = (object) ['permissions' => (object) [], 'items' => [(object) [], [], null],
            'profile' => (object) ['permissions' => [], 'numeric' => (object) ['0' => 'owner']]];
        $sticky = (object) ['source' => null, 'object' => (object) [], 'array' => [],
            'nested' => (object) ['items' => [(object) [], []]]];
        $featureSticky = (object) ['sourceFeature' => (object) ['enabled' => true, 'variables' => $sticky]];
        $assertion = (object) ['context' => $runtime, 'stickyVariables' => $sticky, 'stickyFeatures' => $featureSticky,
            'children' => [(object) ['context' => $runtime, 'stickyVariables' => $sticky, 'stickyFeatures' => $featureSticky]]];
        $envelope = ['kind' => 'featurevisor.test-execution', 'schemaVersion' => 1,
            'tests' => [['scenario' => 'runtime', 'assertions' => [$assertion]]]];
        $tests = \decodeTestExecutionEnvelope(json_encode($envelope, JSON_THROW_ON_ERROR));
        foreach ([$tests[0]['assertions'][0], $tests[0]['assertions'][0]['children'][0]] as $decoded) {
            self::assertIsArray($decoded['context']);
            self::assertIsArray($decoded['stickyVariables']);
            self::assertIsArray($decoded['stickyFeatures']);
            self::assertIsArray($decoded['stickyFeatures']['sourceFeature']);
            self::assertIsArray($decoded['stickyFeatures']['sourceFeature']['variables']);
            self::assertSame(json_encode($runtime), json_encode((object) $decoded['context']));
            self::assertSame(json_encode($sticky), json_encode((object) $decoded['stickyVariables']));
            self::assertSame(json_encode($sticky), json_encode((object) $decoded['stickyFeatures']['sourceFeature']['variables']));
            self::assertInstanceOf(\stdClass::class, $decoded['context']['permissions']);
            self::assertInstanceOf(\stdClass::class, $decoded['context']['items'][0]);
            self::assertSame([], $decoded['context']['items'][1]);
            self::assertNull($decoded['stickyVariables']['source']);
            self::assertInstanceOf(\stdClass::class, $decoded['stickyVariables']['object']);
            self::assertSame([], $decoded['stickyVariables']['array']);
        }
        self::assertSame([], \runtimeMapToArray((object) []));
        $featureAssertion = (object) ['stickyFeatures' => $featureSticky, 'children' => [(object) ['stickyFeatures' => $featureSticky]]];
        $envelope['tests'] = [['feature' => 'subject', 'assertions' => [$featureAssertion]]];
        $tests = \decodeTestExecutionEnvelope(json_encode($envelope, JSON_THROW_ON_ERROR));
        foreach ([$tests[0]['assertions'][0], $tests[0]['assertions'][0]['children'][0]] as $decoded) {
            self::assertIsArray($decoded['stickyFeatures']['sourceFeature']['variables']);
            self::assertSame(json_encode($sticky), json_encode((object) $decoded['stickyFeatures']['sourceFeature']['variables']));
        }
    }

    public function testNativeNestedObjectContextLookupRetainsPresenceAndBucketing(): void
    {
        $context = ['profile' => (object) ['id' => 'member', 'permissions' => [], 'null' => null,
            'items' => [(object) ['permissions' => []]], 'numeric' => (object) ['0' => 'owner']]];
        self::assertSame('member', Conditions::getValueFromContext($context, 'profile.id'));
        self::assertSame('member.subject', \Featurevisor\Bucketer::getBucketKey(['featureKey' => 'subject', 'bucketBy' => 'profile.id', 'context' => $context]));
        self::assertTrue(Conditions::pathExists($context, 'profile.null'));
        self::assertFalse(Conditions::pathExists($context, 'profile.missing'));
        self::assertSame('owner', Conditions::getValueFromContext($context, 'profile.numeric.0'));
        foreach (['profile.permissions', 'profile.items.0.permissions'] as $path) {
            self::assertTrue(Conditions::conditionIsMatched(['attribute' => $path, 'operator' => 'notIncludesAny', 'value' => ['owner']], $context, static fn() => 'unused'));
        }
    }

    public function testRealCliPreservesInvalidContextAndStickyRuntimeOperands(): void
    {
        $nodeModules = dirname(__DIR__, 2).'/featurevisor/node_modules';
        if (!is_file($nodeModules.'/.bin/featurevisor')) {
            $this->markTestSkipped('Requires the already built sibling Node CLI. This test does not install or build it.');
        }
        $directory = sys_get_temp_dir().'/featurevisor runtime ingress '.bin2hex(random_bytes(6));
        mkdir($directory);
        $write = static function (string $path, $value) use ($directory): void {
            $parent = dirname($directory.'/'.$path);
            if (!is_dir($parent)) mkdir($parent, 0777, true);
            file_put_contents($directory.'/'.$path, is_string($value) ? $value : json_encode($value, JSON_THROW_ON_ERROR));
        };
        try {
            symlink($nodeModules, $directory.'/node_modules');
            $write('featurevisor.config.js', 'module.exports = { parser: "json", sets: false };');
            $write('attributes/permissions.json', ['description' => 'Permissions', 'type' => 'array', 'items' => ['type' => 'string']]);
            $write('attributes/profile.json', ['description' => 'Nested profile', 'type' => 'object', 'properties' => ['permissions' => ['type' => 'array', 'items' => ['type' => 'string']]]]);
            $write('variables/source.json', ['description' => 'Sticky array', 'type' => 'array', 'defaultValue' => []]);
            $write('variables/nestedSource.json', ['description' => 'Sticky nested array', 'type' => 'object', 'defaultValue' => ['permissions' => []],
                'properties' => ['permissions' => ['type' => 'array', 'items' => ['type' => 'string']]]]);
            $write('features/sourceFeature.json', ['description' => 'Sticky feature variable source', 'bucketBy' => 'userId',
                'variablesSchema' => ['source' => ['type' => 'array', 'defaultValue' => []],
                    'nestedSource' => ['type' => 'object', 'defaultValue' => ['permissions' => []]]],
                'rules' => [['key' => 'all', 'percentage' => 100, 'conditions' => '*']]]);
            $assertions = [];
            $cases = [[null, false, false], [(object) [], false, false], [[], false, true],
                [[(object) []], false, true], [[[]], false, true], [['owner'], true, false]];
            foreach (['includesAny', 'notIncludesAny'] as $operator) {
                $positive = $operator === 'includesAny';
                foreach (['direct' => 'permissions', 'nested' => 'profile.permissions'] as $label => $path) {
                    $key = $label.$operator;
                    $write('segments/'.$key.'.json', ['description' => 'Context membership', 'conditions' => [['attribute' => $path, 'operator' => $operator, 'value' => ['owner']]]]);
                    $write('features/'.$key.'.json', ['description' => 'Context membership', 'bucketBy' => 'userId',
                        'rules' => [['key' => 'membership', 'percentage' => 100, 'conditions' => [$key]]]]);
                    $featureAssertions = [];
                    foreach ($cases as $index => [$actual, $includes, $notIncludes]) {
                        $context = $label === 'direct' ? (object) ['permissions' => $actual] : (object) ['profile' => (object) ['permissions' => $actual]];
                        $featureAssertions[] = ['at' => 50, 'description' => $key.' '.$index, 'context' => $context,
                            'expectedToBeEnabled' => $positive ? $includes : $notIncludes,
                            'children' => [['context' => $context, 'expectedToBeEnabled' => $positive ? $includes : $notIncludes]]];
                    }
                    $write('tests/'.$key.'.spec.json', ['feature' => $key, 'assertions' => $featureAssertions]);
                }
                foreach (['source', 'nestedSource', 'featureSource', 'featureNestedSource'] as $reference) {
                    $featureSource = strpos($reference, 'feature') === 0;
                    $source = $reference === 'nestedSource' || $reference === 'featureNestedSource' ? 'nestedSource' : 'source';
                    $requirement = ['variable' => $source, 'operator' => $operator, 'value' => ['owner']];
                    if ($featureSource) $requirement['feature'] = 'sourceFeature';
                    if ($source === 'nestedSource') $requirement['path'] = 'permissions';
                    $key = $reference.$operator;
                    $write('features/'.$key.'.json', ['description' => 'Sticky prerequisite', 'bucketBy' => 'userId',
                        'conditions' => [$requirement], 'rules' => [['key' => 'all', 'percentage' => 100, 'conditions' => '*']]]);
                    $featureAssertions = [];
                    foreach ($cases as $index => [$actual, $includes, $notIncludes]) {
                        $stickyValue = $source === 'source' ? $actual : (object) ['permissions' => $actual];
                        $check = ['feature' => $key, 'enabled' => $positive ? $includes : $notIncludes];
                        $state = $featureSource ? ['stickyFeatures' => (object) ['sourceFeature' => (object) ['enabled' => true, 'variables' => (object) [$source => $stickyValue]]]]
                            : ['stickyVariables' => (object) [$source => $stickyValue]];
                        $assertions[] = array_merge($state, ['description' => $key.' '.$index,
                            'checks' => [$check], 'children' => [array_merge($state, ['checks' => [$check]])]]);
                        $featureState = $state;
                        $featureAssertions[] = array_merge($featureState, ['at' => 50, 'expectedToBeEnabled' => $positive ? $includes : $notIncludes,
                            'children' => [array_merge($featureState, ['expectedToBeEnabled' => $positive ? $includes : $notIncludes])]]);
                    }
                    $write('tests/'.$key.'.spec.json', ['feature' => $key, 'assertions' => $featureAssertions]);
                }
            }
            foreach ($assertions as $index => $assertion) $write('tests/sticky'.$index.'.spec.json', $assertion);
            $process = proc_open([PHP_BINARY, dirname(__DIR__).'/featurevisor', 'test', '--projectDirectoryPath='.$directory, '--json'],
                [1 => ['pipe', 'w'], 2 => ['file', $directory.'/stderr', 'w']], $pipes);
            self::assertIsResource($process);
            $output = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            $status = proc_close($process);
            self::assertJson($output, $output.' '.file_get_contents($directory.'/stderr'));
            $report = json_decode($output, false, 512, JSON_THROW_ON_ERROR);
            self::assertSame(0, $status, $output.' '.file_get_contents($directory.'/stderr'));
            self::assertTrue($report->passed);
            self::assertSame(120, $report->summary->assertions->passed);
            self::assertSame(0, $report->summary->assertions->failed);
            $contexts = [];
            foreach ($report->results as $spec) {
                foreach ($spec->cases as $case) $contexts[] = $case->context;
            }
            self::assertTrue(count(array_filter($contexts, static fn($context) => isset($context->permissions) && $context->permissions instanceof \stdClass)) > 0);
            self::assertTrue(count(array_filter($contexts, static fn($context) => isset($context->permissions) && is_array($context->permissions) && isset($context->permissions[0]) && $context->permissions[0] instanceof \stdClass)) > 0);
            foreach (['benchmark', 'assess-distribution'] as $command) {
                foreach (['direct', 'nested'] as $location) {
                    foreach ([(object) [], []] as $permissions) {
                        $context = $location === 'direct' ? (object) ['permissions' => $permissions]
                            : (object) ['profile' => (object) ['permissions' => $permissions]];
                        $json = json_encode($context, JSON_THROW_ON_ERROR);
                        $process = proc_open([PHP_BINARY, dirname(__DIR__).'/featurevisor', $command,
                            '--projectDirectoryPath='.$directory, '--feature='.$location.'notIncludesAny', '--n=1', '--context='.$json],
                            [1 => ['pipe', 'w'], 2 => ['file', $directory.'/stderr', 'w']], $pipes);
                        self::assertIsResource($process);
                        $output = stream_get_contents($pipes[1]);
                        fclose($pipes[1]);
                        self::assertSame(0, proc_close($process), $output.' '.file_get_contents($directory.'/stderr'));
                        self::assertStringContainsString('Against context: '.$json, $output);
                        $expected = is_array($permissions) ? 'true' : 'false';
                        self::assertStringContainsString($command === 'benchmark' ? 'Evaluated value: '.$expected : (is_array($permissions) ? '1' : '0').': 1', $output);
                    }
                }
            }
        } finally {
            $remove = static function (string $path) use (&$remove): void {
                if (is_link($path) || !is_dir($path)) { unlink($path); return; }
                foreach (scandir($path) as $entry) {
                    if ($entry !== '.' && $entry !== '..') $remove($path.'/'.$entry);
                }
                rmdir($path);
            };
            $remove($directory);
        }
    }
}
