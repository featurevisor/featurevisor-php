<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Internal\Normalize;
use PHPUnit\Framework\TestCase;

final class ReviewGapsTest extends TestCase
{
    public function testSegmentReadsUseDatafileAcceptedByPreviousDependencyCallback(): void
    {
        foreach ([false, true] as $globalRoot) {
            $gate = [['variable' => 'mutator', 'operator' => 'notNull'], 'audience'];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile([
                'segments' => ['audience' => ['conditions' => ['or' => []]]],
                'features' => ['root' => $this->feature(['conditions' => $gate]), 'probe' => $this->feature(['conditions' => 'audience'])],
                'variables' => ['root' => ['type' => 'string', 'conditions' => $gate, 'defaultValue' => 'yes'], 'mutator' => ['type' => 'integer', 'defaultValue' => 1]],
            ])]);
            $f->addModule(['afterEvaluation' => function ($evaluation, $options) use ($f): array {
                if (($options['variableKey'] ?? null) === 'mutator') $f->setDatafile($this->datafile(['revision' => 'updated', 'segments' => ['audience' => ['conditions' => '*']]]));
                return $evaluation;
            }]);
            try {
                self::assertFalse($f->isEnabled('probe'));
                self::assertSame($globalRoot ? 'yes' : true, $globalRoot ? $f->getVariable('root') : $f->isEnabled('root'));
                self::assertTrue($f->isEnabled('probe'));
            } finally { $f->close(); }
        }
    }

    public function testTerminalSegmentFastPredicatesPreserveTheActiveDepthBoundary(): void
    {
        $country = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];
        foreach (['*', $country, ['and' => [$country, ['not' => [array_merge($country, ['value' => 'de'])]]]]] as $terminal) foreach ([256, 257, 258] as $count) {
            $segments = [];
            for ($i = 0; $i < $count; $i++) $segments[(string) $i] = ['conditions' => $i + 1 < $count ? (string) ($i + 1) : $terminal];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile([
                'features' => ['root' => $this->feature(['conditions' => '0']), 'independent' => $this->feature()], 'segments' => $segments,
            ])]);
            try {
                $allowed = $count <= ($terminal === '*' ? 256 : 257);
                for ($run = 0; $run < 2; $run++) {
                    self::assertSame($allowed ? 'rule' : 'error', $f->evaluateFlag('root', ['country' => 'nl'])['reason']);
                    self::assertSame($allowed, $f->isEnabled('root', ['country' => 'nl']));
                    if ($allowed && $terminal !== '*') self::assertSame('conditions_unmet', $f->evaluateFlag('root', ['country' => 'de'])['reason']);
                    self::assertTrue($f->isEnabled('independent'));
                }
            } finally { $f->close(); }
        }
    }

    public function testMixedGetterAndSegmentDepthPreservesTerminalFastPredicates(): void
    {
        $country = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];
        foreach ([1, 8] as $getters) foreach (['*', $country] as $terminal) foreach ([256, 257] as $activeDepth) {
            $count = $activeDepth - $getters + ($terminal === '*' ? 0 : 1);
            $segments = [];
            for ($i = 0; $i < $count; $i++) $segments[(string) $i] = ['conditions' => $i + 1 < $count ? (string) ($i + 1) : $terminal];
            $variables = [];
            for ($i = 0; $i < $getters; $i++) $variables['v'.$i] = ['type' => 'integer', 'compose' => 'v'.($i + 1)];
            $variables['v'.$getters] = ['type' => 'integer', 'conditions' => '0', 'defaultValue' => 7];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile(['segments' => $segments, 'variables' => $variables])]);
            try {
                for ($run = 0; $run < 2; $run++) {
                    self::assertSame($activeDepth === 256 ? 'variable_composed' : 'error', $f->evaluateVariable('v0', ['country' => 'nl'])['reason']);
                    self::assertSame($activeDepth === 256 ? 7 : null, $f->getVariable('v0', ['country' => 'nl']));
                    self::assertSame(7, $f->getVariable('v'.$getters, ['country' => 'nl']));
                }
            } finally { $f->close(); }
        }
    }

    public function testNotOperandsAndExplicitNullGatesAtEachRootAndSegment(): void
    {
        $expressions = [[null, false], [['not' => null], false], [['not' => '*'], false],
            [['not' => (object) []], false], [['not' => (object) ['0' => null]], false],
            [['not' => ['attribute' => 'missing', 'operator' => 'exists']], false],
            [['not' => 1], false], [['not' => false], false], [['not' => []], false], [['not' => [null]], true]];
        foreach ($expressions as [$expression, $expected]) foreach (['native', 'selector', 'datafile'] as $encoding) {
            $selector = $encoding === 'selector' && $expression !== null ? json_encode($expression, JSON_THROW_ON_ERROR) : $expression;
            $d = $this->datafile(['segments' => ['selected' => ['conditions' => $selector]],
                'features' => ['direct' => $this->feature(['conditions' => $selector]), 'segment' => $this->feature(['conditions' => 'selected']), 'absent' => $this->feature()],
                'variables' => ['direct' => ['type' => 'string', 'conditions' => $selector, 'defaultValue' => 'yes', 'disabledValue' => 'no']]]);
            $diagnostics = [];
            $f = Featurevisor::createFeaturevisor(['datafile' => $encoding === 'datafile' ? json_encode($d, JSON_THROW_ON_ERROR) : $d,
                'logLevel' => 'error', 'onDiagnostic' => static function ($item) use (&$diagnostics): void { $diagnostics[] = $item; }]);
            try {
                for ($run = 0; $run < 2; $run++) {
                    self::assertSame($expected, $f->isEnabled('direct'));
                    self::assertSame($expected, $f->isEnabled('segment'));
                    if ($expression === null || Normalize::isList($expression['not'] ?? null)) {
                        self::assertSame($expected ? 'yes' : 'no', $f->getVariable('direct'));
                    } else self::assertNotSame('yes', $f->getVariable('direct'));
                    self::assertTrue($f->isEnabled('absent'));
                }
                self::assertSame([], array_values(array_filter($diagnostics, static fn($item) => $item['code'] === 'conditions_parse_error')));
                if ($expression === null) {
                    $evaluation = $f->evaluateFlag('direct');
                    self::assertSame('conditions_unmet', $evaluation['reason']);
                    self::assertArrayHasKey('conditions', $evaluation);
                    self::assertNull($evaluation['conditions']);
                }
            } finally { $f->close(); }
        }
    }

    public function testCompositionGateIgnoresExplicitCallerAndModuleDefaults(): void
    {
        foreach ([false, true] as $alias) foreach ([[], ['disabledValue' => null], ['disabledValue' => false], ['disabledValue' => 0], ['disabledValue' => 'null']] as $disabled) {
            $seen = [];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'modules' => [['beforeEvaluation' => static function ($options) use (&$seen): array {
                $seen[] = $options['variableKey'];
                $options['defaultVariableValue'] = 'module';
                return $options;
            }]], 'datafile' => $this->datafile(['variables' => [
                'root' => array_merge(['type' => $alias ? 'json' : 'object', 'conditions' => null,
                    'compose' => $alias ? 'source' : [['key' => 'source', 'variable' => 'source']],
                    'overrides' => [['conditions' => '*', 'value' => 'override']]], $disabled),
                'source' => ['type' => 'integer', 'defaultValue' => 1],
            ]])]);
            try {
                for ($run = 0; $run < 2; $run++) {
                    self::assertSame($disabled['disabledValue'] ?? null, $f->getVariable('root', [], ['defaultVariableValue' => 'caller']));
                    $evaluation = $f->evaluateVariable('root', [], ['defaultVariableValue' => 'caller']);
                    self::assertSame('conditions_unmet', $evaluation['reason']);
                    self::assertSame($disabled['disabledValue'] ?? null, $evaluation['variableValue']);
                }
                self::assertSame(['root', 'root', 'root', 'root'], $seen);
            } finally { $f->close(); }
        }
    }

    public function testModuleStickyReplacementsSurviveLaterOwnerSetters(): void
    {
        $f = null;
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'modules' => [[
            'beforeEvaluation' => static function ($options): array {
                if (($options['variableKey'] ?? null) === 'root') {
                    $options['stickyVariables'] = ['source' => 2];
                    $options['stickyFeatures'] = ['source' => ['enabled' => true, 'variables' => ['value' => 3]]];
                }
                return $options;
            },
            'afterEvaluation' => static function ($evaluation, $options) use (&$f): array {
                if (($options['variableKey'] ?? null) === 'mutator') {
                    $f->setStickyVariables(['source' => 9]);
                    $f->setStickyFeatures(['source' => ['enabled' => true, 'variables' => ['value' => 9]]]);
                }
                return $evaluation;
            },
        ]], 'datafile' => $this->datafile([
            'features' => ['source' => $this->feature(['variablesSchema' => ['value' => ['type' => 'integer', 'defaultValue' => 1]]])],
            'variables' => ['source' => ['type' => 'integer', 'defaultValue' => 1], 'mutator' => ['type' => 'integer', 'defaultValue' => 0],
                'root' => ['type' => 'object', 'compose' => [['key' => 'before', 'variable' => 'source'],
                    ['key' => 'mutator', 'variable' => 'mutator'], ['key' => 'after', 'variable' => 'source'],
                    ['key' => 'feature', 'feature' => 'source', 'variable' => 'value']]]],
        ])]);
        try {
            for ($run = 0; $run < 2; $run++) self::assertSame(['before' => 2, 'mutator' => 0, 'after' => 2, 'feature' => 3], $f->getVariable('root'));
            self::assertSame(9, $f->getVariable('source'));
            self::assertSame(9, $f->getVariable('source', 'value'));
        } finally { $f->close(); }
    }

    public function testCallbackSettersRefreshCurrentReadAndWholeCompositionSticky(): void
    {
        foreach ([false, true] as $globalRoot) {
            $seen = [];
            $f = null;
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'modules' => [['beforeEvaluation' => static function ($options) use (&$f, &$seen, $globalRoot): array {
                $seen[] = $options['variableKey'] ?? $options['featureKey'];
                if (($options['variableKey'] ?? null) === 'root' || ($options['featureKey'] ?? null) === 'root') {
                    if ($globalRoot) $f->setStickyVariables(['root' => 'whole']);
                    else $f->setStickyFeatures(['root' => ['enabled' => true, 'variables' => ['value' => 'whole']]]);
                }
                return $options;
            }]], 'datafile' => $this->datafile([
                'features' => ['root' => $this->feature(['variablesSchema' => ['value' => ['type' => 'string', 'defaultValue' => 'old']]])],
                'variables' => ['root' => ['type' => 'object', 'compose' => [['key' => 'unused', 'variable' => 'unused']]]],
            ])]);
            try {
                self::assertSame('whole', $globalRoot ? $f->getVariable('root') : $f->getVariable('root', 'value'));
                self::assertSame($globalRoot ? ['root'] : ['value'], $seen);
            } finally { $f->close(); }
        }
    }

    public function testContextChangesAndIndependentCallbackReentryKeepRequesterAndMemo(): void
    {
        $seen = [];
        $inner = [];
        $f = null;
        $leaf = ['feature' => 'source', 'variable' => 'value'];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'modules' => [[
            'beforeEvaluation' => static function ($options) use (&$f, &$seen, &$inner): array {
                if (($options['featureKey'] ?? null) === 'source') {
                    $seen[] = [$options['dependencyOf'] ?? null, $options['dependencyPurpose'] ?? null];
                    if (empty($options['context']['inner'])) $inner[] = $f->getVariable('source', 'value', ['inner' => true, 'nested' => (object) ['value' => 9]]);
                }
                return $options;
            },
            'afterEvaluation' => static function ($evaluation, $options): array {
                if (($options['featureKey'] ?? null) === 'source') $evaluation['variableValue'] = $options['context']['nested']->value;
                if (($options['variableKey'] ?? null) === 'mutator') $options['context']['nested']->value = 2;
                return $evaluation;
            },
        ]], 'datafile' => $this->datafile([
            'features' => ['source' => $this->feature(['variablesSchema' => ['value' => ['type' => 'integer', 'defaultValue' => 0]]])],
            'variables' => ['mutator' => ['type' => 'integer', 'defaultValue' => 0], 'root' => ['type' => 'object', 'compose' => [
                array_merge(['key' => 'first'], $leaf), array_merge(['key' => 'duplicate'], $leaf),
                ['key' => 'mutator', 'variable' => 'mutator'], array_merge(['key' => 'changed'], $leaf),
            ]]],
        ])]);
        try {
            for ($run = 0; $run < 2; $run++) {
                $seen = []; $inner = [];
                self::assertSame(['first' => 1, 'duplicate' => 1, 'mutator' => 0, 'changed' => 2], $f->getVariable('root', ['nested' => (object) ['value' => 1]]));
                self::assertSame([9, 9], $inner);
                $pair = [[['type' => 'variable', 'variableKey' => 'root'], 'composition'], [null, null]];
                self::assertSame(array_merge($pair, $pair), $seen);
            }
        } finally { $f->close(); }
    }

    public function testSourcesKeepExactOrdinaryFallbacksWithoutOuterDefaults(): void
    {
        $sources = ['null' => null, 'false' => false, 'zero' => 0, 'empty' => '', 'array' => [], 'object' => (object) []];
        $variables = [];
        foreach ($sources as $key => $value) $variables[$key] = ['type' => 'object', 'defaultValue' => $value];
        $variables += ['json' => ['type' => 'json', 'defaultValue' => '"null"'], 'broken' => ['type' => 'json', 'defaultValue' => '{'],
            'throws' => ['type' => 'integer', 'defaultValue' => 1],
            'gated' => ['type' => 'json', 'compose' => 'throws', 'conditions' => ['or' => []], 'disabledValue' => 'null']];
        $members = [];
        foreach (array_merge(array_keys($sources), ['json', 'broken', 'throws', 'missing', 'gated']) as $key) $members[] = ['key' => $key, 'variable' => $key];
        $members = array_merge($members, [['key' => 'flag', 'feature' => 'absent'], ['key' => 'variation', 'feature' => 'absent', 'variation' => true],
            ['key' => 'featureVariable', 'feature' => 'absent', 'variable' => 'value']]);
        $variables['root'] = ['type' => 'object', 'compose' => $members];
        $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $this->datafile(['variables' => $variables]),
            'modules' => [['beforeEvaluation' => static function ($options): array {
                if (($options['variableKey'] ?? null) === 'throws') throw new \RuntimeException('ordinary module failure');
                return $options;
            }]]]);
        try {
            for ($run = 0; $run < 2; $run++) {
                $result = $f->getVariable('root', [], ['defaultVariableValue' => 'outer', 'defaultVariationValue' => 'outer']);
                self::assertSame(['null' => null, 'false' => false, 'zero' => 0, 'empty' => '', 'array' => [], 'object' => [],
                    'json' => 'null', 'broken' => null, 'throws' => null, 'missing' => null, 'gated' => 'null',
                    'flag' => false, 'variation' => null, 'featureVariable' => null], $result);
            }
        } finally { $f->close(); }
    }

    private function feature(array $values = []): array
    {
        return array_merge(['bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'conditions' => '*', 'percentage' => 100000]]], $values);
    }

    private function datafile(array $values = []): array
    {
        return array_merge(['schemaVersion' => '4', 'revision' => 'review', 'segments' => [], 'features' => [], 'variables' => []], $values);
    }

    public function testGlobalModuleStickyReplacementsReachCompositionAndConditions(): void
    {
        foreach ([false, true] as $composed) {
            $root = ['type' => 'object', 'defaultValue' => 'matched', 'conditions' => [
                ['variable' => 'source', 'operator' => 'equals', 'value' => 2],
                ['feature' => 'source', 'variable' => 'value', 'operator' => 'equals', 'value' => 3],
            ]];
            if ($composed) $root['compose'] = [['key' => 'global', 'variable' => 'source'], ['key' => 'feature', 'feature' => 'source', 'variable' => 'value']];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'modules' => [['beforeEvaluation' => static function ($options): array {
                if (($options['variableKey'] ?? null) === 'root') {
                    $options['stickyVariables'] = ['source' => 2];
                    $options['stickyFeatures'] = ['source' => ['enabled' => true, 'variables' => ['value' => 3]]];
                }
                return $options;
            }]], 'datafile' => $this->datafile([
                'features' => ['source' => $this->feature(['variablesSchema' => ['value' => ['type' => 'integer', 'defaultValue' => 1]]])],
                'variables' => ['source' => ['type' => 'integer', 'defaultValue' => 1], 'root' => $root],
            ])]);
            try {
                for ($run = 0; $run < 2; $run++) self::assertSame($composed ? ['global' => 2, 'feature' => 3] : 'matched', $f->getVariable('root'));
                self::assertSame(1, $f->getVariable('source'));
                self::assertSame(1, $f->getVariable('source', 'value'));
            } finally { $f->close(); }
        }
    }

    public function testFeatureSourcesRefreshAfterModuleSetters(): void
    {
        foreach (['datafile', 'sticky'] as $state) foreach ([false, true] as $childMode) foreach ([false, true] as $composed) {
            $leaf = ['feature' => 'source', 'variable' => 'value'];
            $root = ['type' => 'object', 'defaultValue' => 'matched', 'conditions' => [
                array_merge($leaf, ['operator' => 'equals', 'value' => 1]),
                ['variable' => 'mutator', 'operator' => 'equals', 'value' => 0],
                array_merge($leaf, ['operator' => 'equals', 'value' => 2]),
            ]];
            if ($composed) $root = ['type' => 'object', 'compose' => [array_merge(['key' => 'before'], $leaf),
                ['key' => 'mutator', 'variable' => 'mutator'], array_merge(['key' => 'after'], $leaf)]];
            $d = $this->datafile([
                'features' => ['source' => $this->feature(['variablesSchema' => ['value' => ['type' => 'integer', 'defaultValue' => 1]]])],
                'variables' => ['mutator' => ['type' => 'integer', 'defaultValue' => 0], 'root' => $root],
            ]);
            $reads = [];
            $f = Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $d]);
            $target = $childMode ? $f->spawn() : $f;
            $f->addModule(['afterEvaluation' => static function ($evaluation, $options) use ($state, $d, $f, $target, &$reads): array {
                if (($options['variableKey'] ?? null) === 'value') $reads[] = $evaluation['variableValue'] ?? null;
                if (($options['variableKey'] ?? null) === 'mutator') {
                    if ($state === 'sticky') $target->setStickyFeatures(['source' => ['enabled' => true, 'variables' => ['value' => 2]]]);
                    else {
                        $update = $d;
                        $update['features']['source']['variablesSchema']['value']['defaultValue'] = 2;
                        $f->setDatafile($update, true);
                    }
                }
                return $evaluation;
            }]);
            try {
                self::assertSame($composed ? ['before' => 1, 'mutator' => 0, 'after' => 2] : 'matched', $target->getVariable('root'));
                self::assertSame([1, 2], $reads);
            } finally { if ($childMode) $target->close(); $f->close(); }
        }
    }
}
