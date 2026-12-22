<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Featurevisor;
use Featurevisor\Internal\Supported;
use PHPUnit\Framework\TestCase;

/** Conditions this SDK does not know fail closed, in definitions and in a package's conditions. */
final class UnsupportedConditionsTest extends TestCase
{
    private const UNKNOWN_OPERATOR = ['attribute' => 'country', 'operator' => 'equalsIgnoringCase', 'value' => 'NL'];
    private const DUTCH = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];

    /** @param mixed $rule @return array<string, mixed> */
    private static function flag($rule): array
    {
        return ['bucketBy' => 'userId', 'traffic' => [
            ['key' => 'subject', 'conditions' => $rule, 'percentage' => 100000],
            ['key' => 'fallback', 'conditions' => '*', 'percentage' => 0],
        ]];
    }

    /** @param array<string, mixed> $features @return array<string, mixed> */
    private static function datafile(array $features, string $schema = '4'): array
    {
        return ['schemaVersion' => $schema, 'revision' => '1', 'featurevisorVersion' => '4.99.0', 'segments' => [
            'future' => ['conditions' => json_encode([self::UNKNOWN_OPERATOR])],
            'dutch' => ['conditions' => [self::DUTCH]],
        ], 'features' => $features, 'variables' => []];
    }

    /**
     * @param array<string, mixed>|string $datafile
     * @param array<int, array<string, mixed>> $diagnostics
     */
    private static function instance($datafile, array &$diagnostics): Featurevisor
    {
        return Featurevisor::createFeaturevisor([
            'datafile' => $datafile,
            'logLevel' => 'warn',
            'onDiagnostic' => static function (array $diagnostic) use (&$diagnostics): void { $diagnostics[] = $diagnostic; },
        ]);
    }

    /** @param array<int, array<string, mixed>> $diagnostics @return array<int, string> */
    private static function codes(array $diagnostics): array
    {
        return array_column($diagnostics, 'code');
    }

    public function testKnownShapesAreKnown(): void
    {
        $known = [
            '*', 'dutch', null, 5, true, [], ['and' => []],
            self::DUTCH,
            ['attribute' => 'email', 'operator' => 'matches', 'value' => '^a', 'regexFlags' => 'i'],
            ['attribute' => 'total', 'operator' => 'lessThan', 'valueFrom' => ['attribute' => 'limit']],
            ['variable' => 'limit', 'operator' => 'exists'],
            ['variable' => 'v', 'feature' => 'f', 'path' => ['a', 0], 'operator' => 'equals', 'value' => 1],
            ['attribute' => 'total', 'operator' => 'lessThan', 'valueFrom' => ['variable' => 'limit', 'path' => ['a']]],
            ['attribute' => 'total', 'operator' => 'lessThan', 'valueFrom' => ['feature' => 'f', 'variable' => 'v', 'path' => []]],
            ['feature' => 'f'], ['feature' => 'f', 'enabled' => false, 'variation' => 'b'],
            ['not' => [['or' => [self::DUTCH, 'dutch', ['and' => [['feature' => 'f']]]]]]],
            // An operator that is not text is answered as before, never matching.
            ['attribute' => 'country', 'operator' => 5, 'value' => 'nl'],
            // A value is never read as conditions, whatever it holds.
            ['attribute' => 'country', 'operator' => 'equals', 'value' => ['anything' => true]],
        ];
        foreach ($known as $conditions) {
            self::assertNull(Supported::find($conditions), json_encode($conditions));
        }
    }

    public function testUnknownConstructsNameTheFirstFound(): void
    {
        $cases = [
            [self::UNKNOWN_OPERATOR, 'operator equalsIgnoringCase'],
            [['session' => 'pages', 'operator' => 'greaterThan', 'value' => 3], 'comparison operator,session,value'],
            [self::DUTCH + ['caseInsensitive' => true], 'key caseInsensitive'],
            // The first key it does not know is named in order of code points, whatever order they were written in.
            [self::DUTCH + ['z' => 1, 'b' => 2], 'key b'],
            // A comparison is found before a group, so the group's key is the one named.
            [['and' => [self::DUTCH], 'attribute' => 'x'], 'key and'],
            [['and' => [self::DUTCH], 'or' => [self::DUTCH]], 'key or'],
            [['not' => [self::DUTCH], 'and' => []], 'key not'],
            [['feature' => 'f', 'operator' => 'equals'], 'key operator'],
            [['feature' => 'f', 'valueFrom' => ['attribute' => 'x']], 'key valueFrom'],
            [self::DUTCH + ['valueFrom' => ['session' => 'x']], 'valueFrom session'],
            [self::DUTCH + ['valueFrom' => ['attribute' => 'x', 'path' => ['a']]], 'valueFrom attribute,path'],
            [self::DUTCH + ['valueFrom' => ['variable' => 'v', 'scale' => 2]], 'valueFrom scale,variable'],
            // A feature's source always names its variable, as text.
            [self::DUTCH + ['valueFrom' => ['feature' => 'f']], 'valueFrom feature'],
            [self::DUTCH + ['valueFrom' => ['feature' => 'f', 'variable' => 1]], 'valueFrom feature,variable'],
            [self::DUTCH + ['valueFrom' => ['attribute' => 5]], 'valueFrom attribute'],
            [self::DUTCH + ['valueFrom' => null], 'valueFrom '],
            [self::DUTCH + ['valueFrom' => 'country'], 'valueFrom '],
            [[self::DUTCH, ['not' => [self::UNKNOWN_OPERATOR]]], 'operator equalsIgnoringCase'],
            // A reader's key is unknown without that reader.
            [['input' => 'a', 'operator' => 'equals', 'value' => 1], 'comparison input,operator,value'],
            // An object is never a list, even an empty one, as JSON decodes it.
            [['not' => [new \stdClass()]], 'comparison '],
            [['and' => (object) ['attribute' => 'x', 'operator' => 'nearly']], 'operator nearly'],
        ];
        foreach ($cases as [$conditions, $construct]) {
            self::assertSame($construct, Supported::find($conditions), json_encode($conditions));
        }
    }

    public function testReadersMakeTheirKeysKnown(): void
    {
        $readers = ['input' => static fn(string $path) => Conditions::missingValue()];
        self::assertNull(Supported::find(['input' => 'a', 'operator' => 'equals', 'valueFrom' => ['input' => 'b']], $readers));
        self::assertNull(Supported::find(['attribute' => 'a', 'operator' => 'equals', 'valueFrom' => ['input' => 'b']], $readers));
        self::assertNull(Supported::find(['input' => 'a', 'operator' => 'lessThan', 'valueFrom' => ['variable' => 'v']], $readers));
        self::assertSame('key path', Supported::find(['input' => 'a', 'path' => ['x'], 'operator' => 'equals'], $readers));
        self::assertSame('valueFrom input,path', Supported::find(['input' => 'a', 'operator' => 'equals', 'valueFrom' => ['input' => 'b', 'path' => []]], $readers));
        self::assertSame('valueFrom input', Supported::find(['input' => 'a', 'operator' => 'equals', 'valueFrom' => ['input' => 1]], $readers));
    }

    public function testObjectsWhereConditionsNestAreReadAsTheyNest(): void
    {
        self::assertNull(Supported::find([(object) self::DUTCH]));
        self::assertNull(Supported::find((object) ['or' => [(object) self::DUTCH, 'dutch']]));
        self::assertNull(Supported::find([['attribute' => 'a', 'operator' => 'equals', 'valueFrom' => (object) ['attribute' => 'b']]]));
        self::assertSame('valueFrom attribute,path', Supported::find([(object) ['attribute' => 'a', 'operator' => 'equals',
            'valueFrom' => (object) ['attribute' => 'b', 'path' => []]]]));
        self::assertSame('operator nearly', Supported::find([(object) ['attribute' => 'a', 'operator' => 'nearly', 'value' => 1]]));
    }

    public function testReportedOncePerDefinitionOnFirstReadAndAgainAfterANewDatafile(): void
    {
        $diagnostics = [];
        $datafile = self::datafile(['subject' => self::flag([self::UNKNOWN_OPERATOR, self::DUTCH + ['z' => 1]])]);
        $f = self::instance($datafile, $diagnostics);
        self::assertSame([], $diagnostics);
        for ($round = 0; $round < 3; $round++) {
            self::assertFalse($f->isEnabled('subject', ['country' => 'nl', 'userId' => 'user-1']));
        }
        self::assertSame([[
            'level' => 'warn',
            'code' => 'condition_unsupported',
            'message' => 'Conditions with operator equalsIgnoringCase are newer than this SDK, so they do not match',
            'details' => ['entityType' => 'feature', 'entityKey' => 'subject', 'construct' => 'operator equalsIgnoringCase',
                'featurevisorVersion' => '4.99.0'],
        ]], $diagnostics);
        self::assertTrue($f->setDatafile(array_merge($datafile, ['revision' => '2']), true));
        self::assertFalse($f->isEnabled('subject', ['country' => 'nl', 'userId' => 'user-1']));
        self::assertSame(['condition_unsupported', 'condition_unsupported'], self::codes($diagnostics));
    }

    public function testARetainedEntityDoesNotReportAgainAfterAPartialMerge(): void
    {
        foreach (['4', '2'] as $schema) {
            $partial = static fn(string $revision, array $features): array => ['schemaVersion' => $schema, 'revision' => $revision,
                'featurevisorVersion' => '4.99.0', 'segments' => [], 'features' => $features];
            $diagnostics = [];
            $f = self::instance($partial('1', ['subject' => self::flag([self::UNKNOWN_OPERATOR]), 'other' => self::flag([self::DUTCH])]), $diagnostics);
            $context = ['country' => 'nl', 'userId' => 'user-1'];
            self::assertFalse($f->isEnabled('subject', $context), $schema);
            self::assertSame(['condition_unsupported'], self::codes($diagnostics), $schema);
            // Another entity merged in leaves this one as it was read, so it says nothing again.
            self::assertTrue($f->setDatafile($partial('2', ['other' => self::flag([self::DUTCH])])));
            self::assertFalse($f->isEnabled('subject', $context), $schema);
            self::assertTrue($f->isEnabled('other', $context), $schema);
            self::assertSame(['condition_unsupported'], self::codes($diagnostics), $schema);
            // Replacing it in a partial merge lets it report again.
            self::assertTrue($f->setDatafile($partial('3', ['subject' => self::flag([['value' => 'BE'] + self::UNKNOWN_OPERATOR])])));
            self::assertFalse($f->isEnabled('subject', $context), $schema);
            self::assertSame(['condition_unsupported', 'condition_unsupported'], self::codes($diagnostics), $schema);
        }
    }

    public function testSchema2IsCheckedOnLoading(): void
    {
        $datafile = self::datafile(['subject' => self::flag(json_encode([self::UNKNOWN_OPERATOR]))], '2');
        $datafile['features']['subject']['traffic'][0]['segments'] = '*';
        $diagnostics = [];
        $f = self::instance($datafile, $diagnostics);
        self::assertSame([['condition_unsupported', 'feature', 'subject'], ['condition_unsupported', 'segment', 'future']], array_map(
            static fn(array $item): array => [$item['code'], $item['details']['entityType'], $item['details']['entityKey']],
            $diagnostics
        ));
        self::assertFalse($f->isEnabled('subject', ['country' => 'nl', 'userId' => 'user-1']));
        self::assertCount(2, $diagnostics);
    }

    public function testWithoutAFeaturevisorVersionTheDetailIsLeftOut(): void
    {
        $datafile = self::datafile(['subject' => self::flag([self::UNKNOWN_OPERATOR])]);
        unset($datafile['featurevisorVersion']);
        $diagnostics = [];
        $f = self::instance($datafile, $diagnostics);
        $f->isEnabled('subject', ['userId' => 'user-1']);
        self::assertSame(['entityType', 'entityKey', 'construct'], array_keys($diagnostics[0]['details']));
    }

    public function testASegmentWithAnUnknownConstructFailsWhereverItIsUsedEvenUnderNot(): void
    {
        $diagnostics = [];
        $f = self::instance(self::datafile([
            'subject' => self::flag(['not' => ['future']]),
            'alongside' => self::flag(['or' => ['future', 'dutch']]),
            'other' => self::flag('dutch'),
        ]), $diagnostics);
        $context = ['country' => 'be', 'userId' => 'user-1'];
        self::assertFalse($f->isEnabled('subject', $context));
        self::assertSame('fallback', $f->evaluateFlag('subject', $context)['ruleKey']);
        // The segment fails the whole block it is read in, so or finds no other way to match.
        self::assertFalse($f->isEnabled('alongside', ['country' => 'nl', 'userId' => 'user-1']));
        self::assertTrue($f->isEnabled('other', ['country' => 'nl', 'userId' => 'user-1']));
        self::assertSame([['segment', 'future']], array_map(
            static fn(array $item): array => [$item['details']['entityType'], $item['details']['entityKey']],
            $diagnostics
        ));
    }

    public function testARootGateWithAnUnknownConstructIsUnmet(): void
    {
        $diagnostics = [];
        $feature = self::flag('*');
        $feature['conditions'] = ['not' => [self::UNKNOWN_OPERATOR]];
        $f = self::instance(self::datafile(['subject' => $feature]), $diagnostics);
        $evaluation = $f->evaluateFlag('subject', ['country' => 'be', 'userId' => 'user-1']);
        self::assertSame('conditions_unmet', $evaluation['reason']);
        self::assertSame(['or' => []], $evaluation['conditions']);
    }

    public function testAnEmptyObjectIsAConstructThisSdkDoesNotKnowWhereverJsonDecodesIt(): void
    {
        $context = ['userId' => 'user-1'];
        $rule = static fn($conditions): array => self::datafile(['subject' => self::flag($conditions)]);
        $datafiles = [
            'stringified in a rule' => $rule('{"not":[{}]}'),
            'an object in a datafile given as JSON' => json_encode($rule(json_decode('{"not":[{}]}'))),
            'alone, stringified' => $rule('{}'),
        ];
        foreach ($datafiles as $name => $datafile) {
            $diagnostics = [];
            $f = self::instance($datafile, $diagnostics);
            self::assertFalse($f->isEnabled('subject', $context), $name);
            self::assertSame(['condition_unsupported'], self::codes($diagnostics), $name);
            self::assertSame('comparison ', $diagnostics[0]['details']['construct'], $name);
        }
        // A schema "2" force entry of one empty object forced the flag on for everyone, as an empty list does.
        $legacy = ['schemaVersion' => '2', 'revision' => '1', 'segments' => [], 'features' => ['subject' => [
            'bucketBy' => 'userId', 'traffic' => [], 'force' => [['conditions' => '[{}]', 'enabled' => true]],
        ]]];
        foreach (['stringified' => $legacy, 'in a datafile given as JSON' => json_encode(array_replace_recursive($legacy,
            ['features' => ['subject' => ['force' => [['conditions' => [new \stdClass()]]]]]]))] as $name => $datafile) {
            $diagnostics = [];
            $f = self::instance($datafile, $diagnostics);
            self::assertFalse($f->isEnabled('subject', $context), $name);
            self::assertSame(['condition_unsupported'], self::codes($diagnostics), $name);
        }
        // Arrays cannot tell an empty object from an empty list, so a datafile given as arrays reads one as a list.
        $diagnostics = [];
        self::assertTrue(self::instance($rule(['not' => [[]]]), $diagnostics)->isEnabled('subject', $context));
        self::assertSame([], $diagnostics);
    }

    /** @param array<int, array<string, mixed>> $diagnostics @return array<string, callable> */
    private static function packageApi(array &$diagnostics): array
    {
        $f = self::instance(self::datafile(['paid' => self::flag('*')]), $diagnostics);
        $api = null;
        $f->addModule(['name' => 'package', 'setup' => static function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        return $api;
    }

    public function testAPackageReportsOncePerEntryAndSetOfReaders(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        $text = json_encode(['not' => [self::UNKNOWN_OPERATOR]]);
        for ($round = 0; $round < 3; $round++) {
            self::assertFalse($match($text, ['country' => 'be'], ['type' => 'schema', 'key' => 'signUp']));
        }
        self::assertCount(1, $diagnostics);
        // Another entry with the same conditions reports its own.
        self::assertFalse($match($text, [], ['type' => 'schema', 'key' => 'checkout']));
        // Without a key the detail is left out, and the module's name is the type.
        self::assertFalse($match($text));
        self::assertSame(['level' => 'warn', 'code' => 'condition_unsupported',
            'message' => 'Conditions with operator equalsIgnoringCase are newer than this SDK, so they do not match',
            'details' => ['entityType' => 'schema', 'entityKey' => 'signUp', 'construct' => 'operator equalsIgnoringCase',
                'featurevisorVersion' => '4.99.0']], $diagnostics[0]);
        self::assertSame([
            ['entityType' => 'schema', 'entityKey' => 'checkout'],
            ['entityType' => 'package'],
        ], array_map(static fn(array $item): array => array_intersect_key($item['details'], ['entityType' => 0, 'entityKey' => 0]), array_slice($diagnostics, 1)));
    }

    public function testAPackageReaderMakesItsLeavesKnownWhateverTheReadersOrder(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        $input = static fn(string $path) => $path === 'accountType' ? 'business' : Conditions::missingValue();
        $other = static fn(string $path) => Conditions::missingValue();
        $text = '{"input":"accountType","operator":"equals","value":"business"}';
        // Without a reader for its kind, the leaf is a construct this SDK does not know.
        self::assertFalse($match($text, [], ['key' => 'a']));
        self::assertSame(['condition_unsupported'], self::codes($diagnostics));
        self::assertTrue($match($text, [], ['key' => 'a', 'readers' => ['input' => $input]]));
        self::assertTrue($match($text, [], ['key' => 'a', 'readers' => ['input' => $input, 'other' => $other]]));
        self::assertTrue($match($text, [], ['key' => 'a', 'readers' => ['other' => $other, 'input' => $input]]));
        self::assertFalse($match($text, [], ['key' => 'a']));
        self::assertSame(['condition_unsupported'], self::codes($diagnostics));
    }

    public function testConditionsGivenAsArraysOrObjectsAreCheckedAndReportedOnce(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        $conditions = ['not' => [self::UNKNOWN_OPERATOR]];
        $object = json_decode((string) json_encode($conditions));
        for ($round = 0; $round < 3; $round++) {
            self::assertFalse($match($conditions, ['country' => 'be'], ['key' => 'a']));
            self::assertFalse($match($object, ['country' => 'be'], ['key' => 'a']));
        }
        self::assertSame(['condition_unsupported'], self::codes($diagnostics));
        // Objects as JSON decodes them nest in the engine's shape.
        self::assertTrue($match(json_decode('{"or":[{"attribute":"country","operator":"equals","valueFrom":{"attribute":"home"}}]}'),
            ['country' => 'nl', 'home' => 'nl']));
    }

    public function testAnArrayAnEntryGivesAgainIsCheckedAgainWhenItDiffers(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        $known = [self::DUTCH, ['not' => [['attribute' => 'plan', 'operator' => 'equals', 'value' => 'free']]]];
        $unknown = $known;
        $unknown[1]['not'][0]['operator'] = 'nearly';
        $context = ['country' => 'nl', 'plan' => 'pro'];
        foreach ([[$known, true], [$unknown, false], [$known, true], [json_decode((string) json_encode($known), true), true],
            [$unknown, false]] as $index => [$conditions, $expected]) {
            self::assertSame($expected, $match($conditions, $context, ['key' => 'a']), "call $index");
        }
        // Values are read from the array given, which an equal array kept for the entry never stands in for.
        $german = $known;
        $german[0]['value'] = 'de';
        self::assertFalse($match($german, $context, ['key' => 'a']));
        self::assertTrue($match($german, ['country' => 'de', 'plan' => 'pro'], ['key' => 'a']));
        // Another entry keeps its own.
        self::assertFalse($match($unknown, $context, ['key' => 'b']));
        self::assertSame([['type' => 'package', 'key' => 'a'], ['type' => 'package', 'key' => 'b']], array_map(
            static fn(array $item): array => ['type' => $item['details']['entityType'], 'key' => $item['details']['entityKey']],
            $diagnostics
        ));
    }

    public function testPackageMemoriesStartOverAtTheirBound(): void
    {
        $diagnostics = [];
        $f = self::instance(self::datafile([]), $diagnostics);
        $api = null;
        $f->addModule(['name' => 'package', 'setup' => static function (array $moduleApi) use (&$api): void { $api = $moduleApi; }]);
        $match = $api['matchConditions'];
        $sizes = static fn(): array => (fn(): array => [count($this->packageTexts), count($this->packageObjects),
            count($this->packageArrays), count($this->packageReports)])->call($f);
        $construct = static fn(int $index): string => json_encode([['attribute' => 'a', 'operator' => 'nearly'.$index]]);
        // Every construct not seen before reports, past the bound too, and no memory holds more than the bound.
        $bound = 4096;
        for ($index = 0; $index < $bound + 2; $index++) self::assertFalse($match($construct($index), [], ['key' => 'a']));
        self::assertCount($bound + 2, $diagnostics);
        self::assertSame([2, 0, 0, 2], $sizes());
        // A construct from before the reports started over reports again, once.
        $diagnostics = [];
        for ($round = 0; $round < 3; $round++) {
            self::assertFalse($match($construct(0), [], ['key' => 'a']));
            self::assertFalse($match($construct($bound + 1), [], ['key' => 'a']));
        }
        self::assertSame(['operator nearly0'], array_map(static fn(array $item): string => $item['details']['construct'], $diagnostics));
        // Objects and arrays start over too, and keep answering.
        $objects = [];
        for ($index = 0; $index < $bound + 2; $index++) {
            $objects[] = $object = (object) ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];
            self::assertTrue($match($object, ['country' => 'nl'], ['key' => 'a']));
            self::assertTrue($match([self::DUTCH], ['country' => 'nl'], ['key' => 'entry '.$index]));
        }
        [, $kept, $arrays] = $sizes();
        self::assertSame([2, 2], [$kept, $arrays]);
    }

    public function testAnEmptyObjectInAPackagesConditionsFailsClosed(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        foreach (['{"not":[{}]}', '{}', ' [{}]'] as $text) {
            self::assertFalse($match($text, [], ['key' => 'a']), $text);
            self::assertFalse($match(json_decode($text), [], ['key' => 'b']), $text);
        }
        self::assertSame(['condition_unsupported', 'condition_unsupported'], self::codes($diagnostics));
    }

    public function testAnObjectIsAnsweredAsItIsWhenMatched(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        $leaf = json_decode('{"attribute":"country","operator":"equals","value":"nl"}');
        $group = json_decode('{"or":[{"attribute":"country","operator":"equals","value":"nl"}]}');
        foreach ([$leaf, $group] as $conditions) {
            self::assertTrue($match($conditions, ['country' => 'nl']));
        }
        $leaf->value = 'de';
        $group->or[0]->value = 'de';
        foreach ([$leaf, $group] as $conditions) {
            self::assertFalse($match($conditions, ['country' => 'nl']));
            self::assertTrue($match($conditions, ['country' => 'de']));
        }
        self::assertSame([], $diagnostics);
    }

    public function testReportsHoldPastTheBoundOfTheChecksKept(): void
    {
        $diagnostics = [];
        $match = self::packageApi($diagnostics)['matchConditions'];
        // More texts than the checks kept, each holding the same construct.
        for ($index = 0; $index <= 4100; $index++) {
            self::assertFalse($match(json_encode([array_merge(self::UNKNOWN_OPERATOR, ['value' => 'NL'.$index])]), [], ['key' => 'a']));
        }
        self::assertFalse($match(json_encode([self::UNKNOWN_OPERATOR]), [], ['key' => 'a']));
        self::assertSame(['condition_unsupported'], self::codes($diagnostics));
        // Known conditions past the bound still match.
        self::assertTrue($match(json_encode([self::DUTCH]), ['country' => 'nl'], ['key' => 'a']));
    }
}
