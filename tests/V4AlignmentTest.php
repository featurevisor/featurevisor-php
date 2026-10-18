<?php

namespace Featurevisor\Tests;

use Featurevisor\EvaluationSession;
use Featurevisor\Featurevisor;
use Featurevisor\Internal\Normalize;
use PHPUnit\Framework\TestCase;

final class V4AlignmentTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        if (!defined('FEATUREVISOR_CLI_TEST')) define('FEATUREVISOR_CLI_TEST', true);
        require_once dirname(__DIR__).'/featurevisor';
    }

    private function datafile(array $values = []): array
    {
        return array_replace(['schemaVersion' => '4', 'revision' => 'alignment', 'features' => [], 'segments' => [], 'variables' => []], $values);
    }

    private function feature(array $values = []): array
    {
        return array_replace(['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]]], $values);
    }

    public function testParseFailuresAtEverySelectorSiteHaveExactTimingAndDetails(): void
    {
        foreach (['2', '4'] as $schema) foreach (['{bad', '[{"feature":', '"unterminated', " \n {bad"] as $raw) {
            foreach (['feature', 'variable', 'segment', 'force', 'traffic', 'ruleOverride', 'variationOverride', 'overrides', 'overrideProgram'] as $site) {
                $d = $this->datafile(['schemaVersion' => $schema, 'features' => ['healthy' => $this->feature()],
                    'variables' => ['healthy' => ['type' => 'integer', 'defaultValue' => 9]]]);
                $subject = $this->feature(['variablesSchema' => ['copy' => ['type' => 'string', 'defaultValue' => 'fallback']]]);
                $kind = 'feature';
                $key = 'subject';
                $expected = 'fallback';
                $read = static fn($f) => $f->getVariable('subject', 'copy');
                if ($site === 'feature') {
                    $subject['conditions'] = $raw;
                    $read = static fn($f) => $f->evaluateFlag('subject')['reason'];
                    $expected = 'conditions_unmet';
                } elseif ($site === 'segment') {
                    $kind = 'segment'; $key = 'broken';
                    $d['segments'] = ['broken' => ['conditions' => $raw], 'alias' => ['conditions' => ['not' => ['broken']]]];
                    $subject['conditions'] = ['not' => ['alias']];
                    $read = static fn($f) => $f->evaluateFlag('subject')['reason'];
                    $expected = 'conditions_unmet';
                } elseif (in_array($site, ['variable', 'overrides', 'overrideProgram'], true)) {
                    $kind = 'variable';
                    $variable = ['type' => 'string', 'defaultValue' => 'fallback', 'disabledValue' => 'disabled'];
                    if ($site === 'variable') { $variable['conditions'] = $raw; $expected = 'disabled'; }
                    elseif ($site === 'overrides') $variable['overrides'] = [['conditions' => $raw, 'value' => 'bad']];
                    else $variable['overrideProgram'] = [['key' => 'bad', 'conditions' => $raw,
                        'operations' => [['op' => 'set', 'path' => [], 'value' => 'bad']], 'onMatch' => 1, 'onMiss' => 1]];
                    $d['variables']['subject'] = $variable;
                    $read = static fn($f) => $f->getVariable('subject');
                } elseif ($site === 'force') $subject['force'] = [['conditions' => $raw, 'variables' => ['copy' => 'bad']]];
                elseif ($site === 'traffic') array_unshift($subject['traffic'], ['key' => 'bad', 'conditions' => $raw, 'percentage' => 100000, 'variables' => ['copy' => 'bad']]);
                elseif ($site === 'ruleOverride') $subject['traffic'][0]['variableOverrides'] = ['copy' => [['conditions' => $raw, 'value' => 'bad']]];
                else {
                    $subject['variations'] = [['value' => 'on', 'variableOverrides' => ['copy' => [['conditions' => $raw, 'value' => 'bad']]]]];
                    $subject['traffic'][0]['variation'] = 'on';
                }
                $d['features']['subject'] = $subject;
                $before = serialize($d);
                $diagnostics = [];
                $f = Featurevisor::createFeaturevisor(['logLevel' => 'error', 'onDiagnostic' => static function ($item) use (&$diagnostics): void { $diagnostics[] = $item; }]);
                try {
                    self::assertTrue($f->setDatafile($d, true));
                    $errors = static function () use (&$diagnostics): array { return array_values(array_filter($diagnostics, static fn($item) => $item['code'] === 'conditions_parse_error')); };
                    self::assertCount($schema === '2' ? 1 : 0, $errors(), $site);
                    self::assertTrue($f->isEnabled('healthy'));
                    self::assertSame(9, $f->getVariable('healthy'));
                    for ($run = 0; $run < 2; $run++) self::assertSame($expected, $read($f), $site);
                    self::assertCount(1, $errors(), $site);
                    self::assertSame(['conditions' => $raw, 'entityType' => $kind, 'entityKey' => $key], $errors()[0]['details']);
                    $f->setDatafile($this->datafile(['revision' => 'unrelated']));
                    self::assertSame($expected, $read($f));
                    self::assertCount(1, $errors());
                    $f->setDatafile($d, true);
                    self::assertSame($expected, $read($f));
                    self::assertCount(2, $errors());
                    self::assertSame($before, serialize($d));
                } finally { $f->close(); }
            }
        }
    }

    public function testEagerStorageAndLazyCachePrecedeReentrantDiagnosticCallbacks(): void
    {
        foreach (['2', '4'] as $schema) foreach (['feature', 'segment', 'variable'] as $kind) {
            $f = null;
            $observed = [];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'error', 'onDiagnostic' => static function ($item) use (&$f, &$observed, $kind): void {
                if ($item['code'] !== 'conditions_parse_error') return;
                $evaluation = $kind === 'variable' ? $f->evaluateVariable('bad') : $f->evaluateFlag('bad');
                $observed[] = [$f->getRevision(), $evaluation['reason']];
            }]);
            $d = $this->datafile(['schemaVersion' => $schema, 'revision' => 'accepted']);
            if ($kind === 'feature') $d['features']['bad'] = $this->feature(['conditions' => '{']);
            elseif ($kind === 'segment') {
                $d['segments']['bad'] = ['conditions' => '{'];
                $d['features']['bad'] = $this->feature(['conditions' => ['not' => ['bad']]]);
            } else $d['variables']['bad'] = ['type' => 'object', 'conditions' => '{'];
            try {
                self::assertTrue($f->setDatafile($d));
                $evaluation = $kind === 'variable' ? $f->evaluateVariable('bad') : $f->evaluateFlag('bad');
                self::assertSame('conditions_unmet', $evaluation['reason']);
                self::assertSame([['accepted', 'conditions_unmet']], $observed);
            } finally { $f->close(); }
        }
    }

    public function testMixedVersionsPublicConditionShapesAndIgnoredFields(): void
    {
        $country = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];
        $d = $this->datafile(['schemaVersion' => '2', 'segments' => ['empty' => ['conditions' => ['and' => []]]],
            'features' => ['legacy' => $this->feature(['force' => [['conditions' => [], 'enabled' => true]]]),
                'root' => $this->feature(['conditions' => []]), 'segment' => $this->feature(['conditions' => 'empty'])]]);
        $f = Featurevisor::createFeaturevisor(['datafile' => $d, 'logLevel' => 'fatal']);
        try {
            $f->setDatafile($this->datafile());
            self::assertTrue($f->isEnabled('legacy'));
            self::assertTrue($f->isEnabled('segment'));
            self::assertFalse($f->isEnabled('root'));
            $f->setDatafile($this->datafile(['features' => [
                'mixed' => $this->feature(['conditions' => [$country], 'segments' => ['missing'], 'requiredFeatures' => ['gate']]),
                'empty' => $this->feature(['conditions' => [], 'segments' => '*']),
                'broken' => $this->feature(['conditions' => '{']),
                'ignored' => $this->feature(['required' => ['missing'], 'requiredVariables' => [['variable' => 'missing', 'operator' => 'notNull']]]),
            ]]));
            self::assertSame([$country, 'missing', ['feature' => 'gate']], $f->evaluateFlag('mixed')['conditions']);
            self::assertSame([['and' => []], '*'], $f->evaluateFlag('empty')['conditions']);
            self::assertSame(['or' => []], $f->evaluateFlag('broken')['conditions']);
            self::assertTrue($f->isEnabled('ignored'));
            self::assertSame('4', $f->getSchemaVersion());
        } finally { $f->close(); }
    }

    public function testMemoSeparatesPurposesAndBorrowsCompositionValuesWithoutCopying(): void
    {
        $source = (object) ['items' => range(0, 10000)];
        $session = new EvaluationSession();
        $reads = 0;
        $session->run(['type' => 'variable', 'variableKey' => 'root'], false, function () use ($session, $source, &$reads): array {
            $options = ['type' => 'variable', 'variableKey' => 'source', 'context' => [], 'dependencyPurpose' => 'composition'];
            $evaluate = static function () use ($source, &$reads): array { $reads++; return ['type' => 'variable', 'variableValue' => $source]; };
            self::assertSame($source, $session->run($options, true, $evaluate)['variableValue']);
            self::assertSame($source, $session->run($options, true, $evaluate)['variableValue']);
            $options['dependencyPurpose'] = 'condition';
            $session->run($options, true, $evaluate);
            self::assertNotSame($source, $session->run($options, true, $evaluate)['variableValue']);
            $getterReads = 0;
            $getValue = static function () use ($source, &$getterReads) { $getterReads++; return $source; };
            $options['dependencyPurpose'] = 'composition';
            self::assertSame($source, $session->memoizeGetter($options, $getValue));
            self::assertSame($source, $session->memoizeGetter($options, $getValue));
            $options['dependencyPurpose'] = 'condition';
            self::assertSame($source, $session->memoizeGetter($options, $getValue));
            $snapshot = $session->memoizeGetter($options, $getValue);
            self::assertNotSame($source, $snapshot);
            $snapshot->items[] = 'changed';
            self::assertCount(10001, $session->memoizeGetter($options, $getValue)->items);
            self::assertCount(10001, $source->items);
            self::assertSame(2, $getterReads);
            return ['type' => 'variable'];
        });
        self::assertSame(2, $reads);
    }

    public function testInternalFlagKeepsOriginalVariableAndVariationRequester(): void
    {
        $seen = [];
        $subject = $this->feature(['conditions' => [['feature' => 'gate'], ['variable' => 'source', 'operator' => 'notNull']],
            'variablesSchema' => ['value' => ['type' => 'string', 'defaultValue' => 'present']],
            'variations' => [['value' => 'on']]]);
        $subject['traffic'][0]['variation'] = 'on';
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile([
            'features' => ['subject' => $subject, 'gate' => $this->feature()],
            'variables' => ['source' => ['type' => 'string', 'defaultValue' => 'source']],
        ]), 'modules' => [['beforeEvaluation' => static function ($options) use (&$seen): array {
            $seen[] = array_intersect_key($options, array_flip(['type', 'featureKey', 'variableKey', 'dependencyOf', 'dependencyPurpose']));
            return $options;
        }]]]);
        try {
            foreach (['variable', 'variation'] as $type) {
                $requester = ['type' => $type, 'featureKey' => 'subject'];
                if ($type === 'variable') $requester['variableKey'] = 'value';
                for ($run = 0; $run < 2; $run++) {
                    $seen = [];
                    self::assertSame($type === 'variable' ? 'present' : 'on',
                        $type === 'variable' ? $f->getVariable('subject', 'value') : $f->getVariation('subject'));
                    self::assertEquals([
                        $requester,
                        ['type' => 'flag', 'featureKey' => 'gate', 'dependencyOf' => $requester, 'dependencyPurpose' => 'condition'],
                        ['type' => 'variable', 'variableKey' => 'source', 'dependencyOf' => $requester, 'dependencyPurpose' => 'condition'],
                    ], $seen);
                }
            }
        } finally { $f->close(); }
    }

    public function testConditionMemoStoresOrdinaryJsonGetterFallbackAndSeparatesComposition(): void
    {
        foreach ([false, true] as $featureSource) foreach ([false, true] as $composition) {
            $seen = [];
            $diagnostics = [];
            $source = ['type' => 'json', 'defaultValue' => '{oops'];
            $leaf = ['variable' => $featureSource ? 'value' : 'source', 'operator' => 'isNull'];
            if ($featureSource) $leaf['feature'] = 'source';
            $member = ['variable' => $leaf['variable']];
            if ($featureSource) $member['feature'] = 'source';
            $subject = ['type' => 'object', 'conditions' => [$leaf, $leaf], 'defaultValue' => 'matched'];
            if ($composition) $subject['compose'] = [array_merge(['key' => 'a'], $member), array_merge(['key' => 'b'], $member)];
            $d = $this->datafile(['variables' => ['subject' => $subject]]);
            if ($featureSource) $d['features']['source'] = $this->feature(['variablesSchema' => ['value' => $source]]);
            else $d['variables']['source'] = $source;
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'error', 'datafile' => $d,
                'onDiagnostic' => static function ($item) use (&$diagnostics): void {
                    if ($item['message'] === 'getVariable failed') $diagnostics[] = $item;
                }, 'modules' => [['beforeEvaluation' => static function ($options) use (&$seen): array {
                    $seen[] = array_intersect_key($options, array_flip(['type', 'featureKey', 'variableKey', 'dependencyOf', 'dependencyPurpose']));
                    return $options;
                }]]]);
            try {
                for ($run = 1; $run <= 2; $run++) {
                    $seen = [];
                    self::assertSame($composition ? ['a' => null, 'b' => null] : 'matched', $f->getVariable('subject'));
                    self::assertCount($run * ($composition ? 2 : 1), $diagnostics);
                    $identity = ['type' => 'variable'];
                    if ($featureSource) $identity['featureKey'] = 'source';
                    $identity['variableKey'] = $leaf['variable'];
                    $expected = [['type' => 'variable', 'variableKey' => 'subject'], array_merge($identity, [
                        'dependencyOf' => ['type' => 'variable', 'variableKey' => 'subject'], 'dependencyPurpose' => 'condition'])];
                    if ($composition) $expected[] = array_merge($identity, [
                        'dependencyOf' => ['type' => 'variable', 'variableKey' => 'subject'], 'dependencyPurpose' => 'composition']);
                    self::assertEquals($expected, $seen);
                }
            } finally { $f->close(); }
        }
    }

    public function testMemoizedJsonStringsDecodeOnceAndNotCannotInvertComparisonErrors(): void
    {
        $leaf = ['variable' => 'source', 'operator' => 'equals', 'value' => 'null'];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile(['variables' => [
            'source' => ['type' => 'json', 'defaultValue' => '"null"'],
            'alias' => ['type' => 'json', 'compose' => 'source'],
            'subject' => ['type' => 'object', 'conditions' => [$leaf, $leaf], 'compose' => [
                ['key' => 'a', 'variable' => 'alias'], ['key' => 'b', 'variable' => 'alias']]],
            'unsafe' => ['type' => 'string', 'conditions' => ['not' => [[
                'variable' => 'source', 'path' => ['__proto__'], 'operator' => 'isNull']]], 'defaultValue' => 'wrong'],
            'badRegex' => ['type' => 'string', 'conditions' => ['not' => [[
                'variable' => 'source', 'operator' => 'matches', 'value' => '[']]], 'defaultValue' => 'wrong'],
        ]])]);
        try {
            for ($run = 0; $run < 2; $run++) {
                self::assertSame(['a' => 'null', 'b' => 'null'], $f->getVariable('subject'));
                self::assertSame('error', $f->evaluateVariable('unsafe')['reason']);
                self::assertSame('error', $f->evaluateVariable('badRegex')['reason']);
            }
        } finally { $f->close(); }
    }

    public function testCompositionRetainsRuntimeContainersJsonOnceAndImmutability(): void
    {
        $source = (object) ['0' => (object) [], 'items' => [(object) [], [], null]];
        $d = $this->datafile(['variables' => [
            'source' => ['type' => 'object', 'defaultValue' => $source],
            'text' => ['type' => 'json', 'defaultValue' => '"null"'],
            'alias' => ['type' => 'json', 'compose' => 'text'],
            'root' => ['type' => 'object', 'compose' => [['key' => 'a', 'variable' => 'source'], ['key' => 'b', 'variable' => 'source'],
                ['key' => 'text1', 'variable' => 'alias'], ['key' => 'text2', 'variable' => 'alias']],
                'overrideProgram' => [['key' => 'add', 'conditions' => '*',
                    'operations' => [['op' => 'append', 'path' => ['a', 'items'], 'value' => 'extra']], 'onMatch' => 1, 'onMiss' => 1]]],
        ]]);
        $before = serialize($d);
        $f = Featurevisor::createFeaturevisor(['datafile' => $d, 'logLevel' => 'fatal']);
        try {
            for ($run = 0; $run < 2; $run++) {
                $evaluation = $f->evaluateVariable('root');
                $value = $evaluation['variableValue'];
                self::assertInstanceOf(\stdClass::class, $value);
                self::assertInstanceOf(\stdClass::class, $value->a->{'0'});
                self::assertInstanceOf(\stdClass::class, $value->a->items[0]);
                self::assertSame([], $value->a->items[1]);
                self::assertSame('extra', $value->a->items[3]);
                self::assertCount(3, $value->b->items);
                self::assertSame('null', $value->text1);
                self::assertSame('null', $value->text2);
                self::assertSame('variable_override_rule', $evaluation['reason']);
            }
            self::assertSame($before, serialize($d));
        } finally { $f->close(); }
    }

    public function testCompositionUsesEffectiveChildStateAndImmediateRequester(): void
    {
        $seen = [];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'context' => ['stored' => true],
            'datafile' => $this->datafile(['variables' => ['source' => ['type' => 'integer', 'defaultValue' => 1],
                'root' => ['type' => 'object', 'compose' => [['key' => 'a', 'variable' => 'source'], ['key' => 'b', 'variable' => 'source']]]]]),
            'modules' => [['beforeEvaluation' => static function ($options) use (&$seen): array {
                if (!isset($options['dependencyOf'])) return array_merge($options, ['context' => ['country' => 'effective']]);
                $seen[] = [$options['context'], $options['dependencyPurpose'], $options['dependencyOf']];
                self::assertSame([], array_filter(array_keys($options), static fn($key) => str_starts_with($key, '__featurevisor')));
                return $options;
            }]]]);
        $child = $f->spawn(['country' => 'nl'], ['stickyVariables' => ['source' => 2]]);
        try {
            self::assertSame(['a' => 2, 'b' => 2], $child->getVariable('root', [], ['defaultVariableValue' => 'outer']));
            self::assertSame([[['country' => 'effective'], 'composition', ['type' => 'variable', 'variableKey' => 'root']]], $seen);
            $seen = [];
            $child->setStickyVariables(['root' => ['whole' => true]]);
            self::assertSame(['whole' => true], $child->getVariable('root'));
            self::assertSame([], $seen);
        } finally { $child->close(); $f->close(); }
    }

    public function testCombinedDepthLimitCyclesAndIndependentRecovery(): void
    {
        foreach ([256, 257] as $depth) {
            $variables = [];
            for ($i = 0; $i < $depth; $i++) $variables['v'.$i] = ['type' => 'integer', 'compose' => 'v'.($i + 1)];
            $variables['v'.$depth] = ['type' => 'integer', 'defaultValue' => 7];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile(['variables' => $variables])]);
            try {
                self::assertSame($depth === 256 ? 'variable_composed' : 'error', $f->evaluateVariable('v0')['reason']);
                self::assertSame($depth === 256 ? 7 : null, $f->getVariable('v0'));
                self::assertSame(7, $f->getVariable('v'.$depth));
            } finally { $f->close(); }
        }
        $segments = [];
        for ($i = 0; $i < 200; $i++) $segments['s'.$i] = ['conditions' => 's'.($i + 1)];
        $segments['s200'] = ['conditions' => ['variable' => 'v0', 'operator' => 'notNull']];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile(['variables' => $variables,
            'segments' => $segments, 'features' => ['subject' => $this->feature(['conditions' => 's0'])]])]);
        try {
            self::assertSame('error', $f->evaluateFlag('subject')['reason']);
            $f->setDatafile($this->datafile(['segments' => ['s200' => ['conditions' => '*']]]));
            self::assertTrue($f->isEnabled('subject'));
            $f->setDatafile($this->datafile(['segments' => ['s200' => ['conditions' => ['not' => [['feature' => 'subject']]]]]]));
            self::assertSame('error', $f->evaluateFlag('subject')['reason']);
        } finally { $f->close(); }
    }

    public function testDependencyEventsReadRawSelectorsWithoutWarmingCaches(): void
    {
        $diagnostics = [];
        $d = $this->datafile(['segments' => ['source' => ['conditions' => '{"variable":"source","operator":"notNull"}'],
            'alias' => ['conditions' => 'source'], 'bad' => ['conditions' => '{']],
            'features' => ['gate' => $this->feature(['hash' => 'gate', 'conditions' => 'alias'])],
            'variables' => ['source' => ['type' => 'integer', 'defaultValue' => 1, 'hash' => 'one'],
                'map' => ['type' => 'object', 'compose' => [['key' => 'enabled', 'feature' => 'gate']], 'hash' => 'same'],
                'alias' => ['type' => 'object', 'compose' => 'map', 'hash' => 'same']]]);
        $f = Featurevisor::createFeaturevisor(['datafile' => $d, 'logLevel' => 'error', 'onDiagnostic' => static function ($item) use (&$diagnostics): void { $diagnostics[] = $item; }]);
        $events = [];
        $f->on('datafile_set', static function ($event) use (&$events): void { $events[] = $event; });
        try {
            $f->setDatafile($this->datafile(['variables' => ['source' => ['type' => 'integer', 'defaultValue' => 2, 'hash' => 'two']]]));
            self::assertEqualsCanonicalizing(['source', 'map', 'alias'], $events[0]['variables']);
            self::assertSame(['gate'], $events[0]['features']);
            $cache = new \ReflectionProperty($f, 'entityCache'); $cache->setAccessible(true);
            self::assertSame([], $cache->getValue($f));
            self::assertSame([], $diagnostics);
            unset($d['variables']['source']);
            $f->setDatafile($d, true);
            self::assertContains('alias', $events[1]['variables']);
            self::assertContains('gate', $events[1]['features']);
        } finally { $f->close(); }
    }

    public function testSegmentOwnersAndChecksUseSdkStateAndPreserveTargetSpecialization(): void
    {
        $segments = ['audience' => ['conditions' => [['variable' => 'limit', 'path' => ['value'], 'operator' => 'equals', 'value' => 50], ['feature' => 'gate']]]];
        $d = $this->datafile(['features' => ['gate' => $this->feature(['traffic' => [['key' => 'limited', 'conditions' => '*', 'percentage' => 25000]]])],
            'variables' => ['limit' => ['type' => 'object', 'defaultValue' => (object) ['value' => 50]]]]);
        $target = array_replace($d, ['segments' => ['audience' => ['conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'de']]]]);
        $datafiles = [\getBaseDatafileKey('production') => $d, \getTargetDatafileKey('production', 'web') => $target];
        $test = ['key' => 'audience', 'segment' => 'audience', '_segments' => $segments];
        $options = \parseCliArguments(['featurevisor', 'test', '--json', '--coverage']);
        $coverage = [];
        foreach ([['environment' => 'production', 'at' => 0, 'expectedToMatch' => true],
            ['environment' => 'production', 'at' => 50, 'expectedToMatch' => false],
            ['environment' => 'production', 'target' => 'web', 'context' => ['country' => 'nl'], 'expectedToMatch' => false],
            ['environment' => 'production', 'stickyFeatures' => ['gate' => ['enabled' => false]], 'expectedToMatch' => false]] as $assertion) {
            $result = \executeTestAssertion($test, $assertion, $datafiles, [], $options, null, $coverage);
            self::assertFalse($result['hasError'], json_encode($result['errors']));
        }
        $check = ['scenario' => 'audience', '_segments' => $segments];
        $result = \executeTestAssertion($check, ['environment' => 'production', 'target' => 'web', 'context' => ['country' => 'nl'],
            'checks' => [['segment' => 'audience', 'matches' => false]]], $datafiles, [], $options, null, $coverage);
        self::assertFalse($result['hasError'], json_encode($result['errors']));
        foreach ($coverage as $selection) self::assertFalse(str_starts_with($selection['featureKey'] ?? '', '__featurevisor_segment_test__'));
        $result = \executeTestAssertion($test, ['expectedToMatch' => false], $datafiles, [], $options, null, $coverage);
        self::assertTrue($result['hasError']);
        self::assertStringContainsString('limit', $result['errors'][0]['message']);
    }

    public function testPreflightUsesProtocolReferencesAndTraversesFeatureAndCompositionDependencies(): void
    {
        $d = $this->datafile(['segments' => ['audience' => ['conditions' => '*']],
            'features' => ['gate' => $this->feature(['variablesSchema' => ['copy' => ['type' => 'string', 'defaultValue' => 'ok']]])],
            'variables' => ['alias' => ['type' => 'object', 'compose' => 'missing']]]);
        $segments = ['audience' => ['conditions' => ['variable' => 'alias', 'operator' => 'isNull']],
            'flag' => ['conditions' => ['feature' => 'gate']], 'copy' => ['conditions' => ['feature' => 'gate', 'variable' => 'copy', 'operator' => 'notNull']]];
        try {
            \FeaturevisorCLI\Segments::preflight('audience', $d, $segments);
            self::fail('Specialized Target conditions hid a transitive authored reference');
        } catch (\RuntimeException $error) { self::assertStringContainsString('missing', $error->getMessage()); }
        $d['features']['gate']['traffic'][0]['variableOverrides']['copy'] = [['conditions' => ['variable' => 'missing', 'operator' => 'notNull'], 'value' => 'bad']];
        \FeaturevisorCLI\Segments::preflight('flag', $d, $segments);
        $this->expectExceptionMessage('missing');
        \FeaturevisorCLI\Segments::preflight('copy', $d, $segments);
    }
}
