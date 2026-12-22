<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\Refinement;
use Featurevisor\Schemas\SchemaHandle;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** What a request can make a validation do, what the fields of a view share, and when a change is seen. */
final class SchemasLimitsTest extends TestCase
{
    private const BETA = ['key' => 'beta', 'bucketBy' => 'userId', 'traffic' => [['key' => 'all', 'segments' => '*', 'percentage' => 0, 'allocation' => []]]];

    private static function datafile(array $schemas, string $revision = '1'): string
    {
        return (string) json_encode([
            'schemaVersion' => '4', 'revision' => $revision, 'segments' => new \stdClass(),
            'features' => ['beta' => self::BETA], 'variables' => new \stdClass(), 'schemas' => $schemas,
        ], JSON_THROW_ON_ERROR);
    }

    private static function instance(array $schemas, array $options = []): Featurevisor
    {
        return Featurevisor::createFeaturevisor($options + ['datafile' => self::datafile($schemas), 'logLevel' => 'fatal']);
    }

    private static function schemas(array $schemas, array $options = []): Schemas
    {
        return Schemas::create(self::instance($schemas, $options));
    }

    /** @return array<int, array<int, string|int>> */
    private static function paths(array $issues): array
    {
        return array_map(static fn($issue) => $issue->path, $issues);
    }

    private static function branch(array $properties, array $required = []): array
    {
        return ['type' => 'object', 'properties' => $properties, 'required' => $required];
    }

    public function testBranchesThatLeadToTheSameSchemaTryEachValueOnce(): void
    {
        // Without that, forty levels would take 2 to the 40th tries.
        $s = self::schemas(['rule' => ['hash' => 'r', 'oneOf' => [
            self::branch(['not' => ['schema' => 'rule'], 'a' => ['type' => 'string']]),
            self::branch(['not' => ['schema' => 'rule'], 'b' => ['type' => 'string', 'trim' => true]], ['b']),
        ]]]);
        $nest = static function (array $value): array {
            for ($level = 0; $level < 40; $level++) $value = ['not' => $value, 'a' => 'x'];
            return $value;
        };
        self::assertSame([], $s->validate('rule', $nest(['a' => 'x']))->issues);
        self::assertSame($nest(['b' => 'y']), $s->validate('rule', $nest(['b' => ' y ']))->value);
        self::assertSame(['oneOf'], array_column($s->validate('rule', $nest(['c' => 1]))->issues, 'code'));
    }

    public function testListsThatLeadToTheSameSchemaTryEachValueOnce(): void
    {
        $items = ['type' => 'array', 'items' => ['schema' => 'list']];
        $s = self::schemas(['list' => ['hash' => 'l', 'oneOf' => [$items, $items + ['maxItems' => 5], ['type' => 'string', 'trim' => true]]]]);
        $value = ' leaf ';
        for ($level = 0; $level < 40; $level++) $value = [$value];
        self::assertSame(['oneOf'], array_column($s->validate('list', $value)->issues, 'code'));
    }

    public function testABranchTriedAgainBesideAnotherValueReadsWhatIsBesideItThere(): void
    {
        // The size a list's items look up is trimmed by one branch around it and not by the other, while the list is the same.
        $bySize = static fn(int $small): array => ['lookup' => ['table' => ['small' => $small, 'large' => 9]], 'key' => ['input' => 'size']];
        $integers = ['type' => 'array', 'items' => ['type' => 'integer']];
        // Through a reference, as a branch that can lead back to its own schema has one.
        $tags = ['oneOf' => [['type' => 'array', 'items' => ['schema' => 'name']], $integers]];
        $limited = ['oneOf' => [['type' => 'array', 'items' => ['schema' => 'text'], 'maxItems' => $bySize(0)], $integers]];
        foreach ([[$tags, ['a']], [$limited, []]] as [$schema, $taken]) {
            $s = self::schemas(['text' => ['hash' => 's', 'type' => 'string'], 'name' => ['hash' => 'n', 'type' => 'string', 'maxLength' => $bySize(1)], 'tags' => ['hash' => 't'] + $schema, 'form' => ['hash' => 'f', 'oneOf' => [
                self::branch(['size' => ['type' => 'string'], 'tags' => ['schema' => 'tags']]),
                self::branch(['size' => ['type' => 'string', 'trim' => true], 'tags' => ['schema' => 'tags']]),
            ]]]);
            // The first branch waits for a size its table lacks, so only the one that trims takes the value.
            self::assertSame([], $s->validate('form', ['size' => ' small ', 'tags' => $taken])->issues);
        }
    }

    public function testACheckBesideManyFailingRowsLooksAtEachIssueOnce(): void
    {
        $s = self::schemas(['team' => ['hash' => 't', 'type' => 'object', 'properties' => [
            'rows' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string', 'minLength' => 3]]]],
        ]]]);
        $asked = 0;
        $team = $s->get('team', refine: [new Refinement(key: 'free', path: 'rows[].email', check: function () use (&$asked) {
            $asked++;
            return true;
        })]);
        $rows = [];
        for ($at = 0; $at < 20000; $at++) $rows[] = ['email' => $at % 2 ? 'user' : 'x'];
        $started = microtime(true);
        $issues = $team->validate(['rows' => $rows])->issues;
        // Comparing each row with every issue took minutes.
        self::assertLessThan(8.0, microtime(true) - $started);
        self::assertCount(10000, $issues);
        self::assertSame(10000, $asked);
    }

    private static function tree(): array
    {
        return ['hash' => 't', 'type' => 'object', 'properties' => ['name' => ['type' => 'string'], 'children' => ['type' => 'array', 'items' => ['schema' => 'tree']]]];
    }

    public function testAPathAsLongAsARequestLikesPlacesNothing(): void
    {
        $handle = self::schemas(['tree' => self::tree()])->get('tree');
        $name = static fn(int $steps): string => str_repeat('children.0.', intdiv($steps - 1, 2)).'name';
        self::assertArrayHasKey('children', (array) $handle->fromFormData([[$name(255), 'leaf']]));
        self::assertSame([], (array) $handle->fromFormData([[$name(257), 'leaf']]));
        $path = str_repeat('children.0.', 20000).'name';
        $view = $handle->withInput(['name' => 'root']);
        self::assertSame('type', $view->field($path)->validate(1)->issues[0]->code);
        self::assertTrue($view->field($path)->isValid('leaf'));
        self::assertSame([], $view->dependents($path));
        self::assertSame([], $handle->dependents($path));
    }

    public function testAPathOfManyRowsDoesNotWalkToEveryListAboveIt(): void
    {
        $handle = self::schemas(['list' => ['hash' => 'l', 'type' => 'array', 'items' => ['schema' => 'list']]])->get('list');
        $path = implode('.', array_fill(0, 4000, '0'));
        $started = microtime(true);
        self::assertSame([], $handle->field($path)->validate([])->issues);
        // Walking to each list above the field takes many times this.
        self::assertLessThan(4.0, microtime(true) - $started);
    }

    /** A form of many fields, one of which is left out, so every field's validation reads the input. */
    private static function form(array $names, array $more = []): array
    {
        $fields = ['code' => ['type' => 'string', 'excluded' => true]];
        foreach ($names as $name) $fields[$name] = ['type' => 'string'];
        return ['hash' => 'f', 'type' => 'object', 'properties' => $fields] + $more;
    }

    public function testTheViewsOwnValuesAreReadOnceForAllOfItsFields(): void
    {
        $names = array_map(static fn(int $at): string => "f$at", range(0, 2999));
        $form = self::form($names, ['issues' => [['key' => 'same', 'path' => 'f1', 'conditions' => ['input' => 'f0', 'operator' => 'equals', 'valueFrom' => ['input' => 'f1']], 'message' => 'Not the same']]]);
        $view = self::schemas(['form' => $form])->get('form')->withInput(array_fill_keys($names, 'x') + ['code' => 'secret']);
        $started = microtime(true);
        $failing = array_values(array_filter($names, static fn(string $name): bool => !$view->field($name)->isValid('x')));
        // Reading the whole input again for each field takes several times this.
        self::assertLessThan(2.0, microtime(true) - $started);
        self::assertSame(['f1'], $failing);
        // A field with a value of its own is judged among the others as they are, and the view stays.
        self::assertTrue($view->field('f1')->isValid('y'));
        self::assertTrue($view->field('f0')->isValid('y'));
        self::assertFalse($view->field('f1')->isValid('x'));
    }

    public function testAModulesContextIsAskedForEveryTime(): void
    {
        $country = 'nl';
        $form = self::form(['f0', 'f1'], ['issues' => [['key' => 'closed', 'path' => 'f1', 'conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'be'], 'message' => 'Closed']]]);
        $s = self::schemas(['form' => $form], ['modules' => [['name' => 'country', 'beforeEvaluation' => function (array $options) use (&$country): array {
            $options['context'] = ['country' => $country] + ($options['context'] ?? []);
            return $options;
        }]]]);
        $view = $s->get('form')->withInput(['f0' => 'x', 'f1' => 'x']);
        self::assertTrue($view->field('f1')->isValid('x'));
        $country = 'be';
        self::assertFalse($view->field('f1')->isValid('x'));
        $country = 'nl';
        self::assertTrue($view->field('f1')->isValid('x'));
    }

    private const FORM = [
        'hash' => 'one', 'type' => 'object',
        'properties' => ['vat' => ['type' => 'string'], 'admin' => ['type' => 'boolean']],
        'required' => [],
        'mutations' => [
            ['key' => 'nl', 'conditions' => ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'], 'operations' => [['op' => 'append', 'path' => ['required'], 'value' => 'vat']]],
            ['key' => 'beta', 'conditions' => ['feature' => 'beta'], 'operations' => [['op' => 'set', 'path' => ['properties', 'admin', 'excluded'], 'value' => true]]],
        ],
    ];

    /**
     * What a listener registered before the schemas instance hears from handles made before the change.
     *
     * @return array{0: Featurevisor, 1: \ArrayObject<int, mixed>, 2: array, 3: SchemaHandle, 4: string}
     */
    private static function listening(string $event): array
    {
        $f = self::instance(['form' => self::FORM], ['context' => ['userId' => 'user-1']]);
        /** @var \ArrayObject<int, mixed> $heard */
        $heard = new \ArrayObject();
        $say = static fn(): array => [];
        $f->on($event, static function () use ($heard, &$say): void {
            $heard[] = $say();
        });
        $s = Schemas::create($f);
        $handle = $s->get('form');
        $view = $handle->withInput(new \stdClass());
        $read = static fn(SchemaHandle $each): array => [$each->fieldConstraints()['vat']->required, $each->field('admin')->excluded()];
        $say = static fn(): array => [
            'handle' => $read($handle),
            'view' => $read($view),
            'issues' => array_column($s->validate('form', ['admin' => 1])->issues, 'code'),
        ];
        return [$f, $heard, $say(), $handle, $handle->version()];
    }

    public function testAListenerRegisteredFirstReadsAChangedContext(): void
    {
        [$f, $heard, $before, $handle, $version] = self::listening('context_set');
        self::assertSame(['handle' => [false, false], 'view' => [false, false], 'issues' => ['type']], $before);
        $f->setContext(['country' => 'nl']);
        self::assertSame([['handle' => [true, false], 'view' => [true, false], 'issues' => ['required', 'type']]], $heard->getArrayCopy());
        self::assertNotSame($version, $handle->version());
    }

    public function testAListenerRegisteredFirstReadsAChangedStickyFeature(): void
    {
        [$f, $heard] = self::listening('sticky_features_set');
        $f->setStickyFeatures(['beta' => ['enabled' => true]]);
        self::assertSame([['handle' => [false, true], 'view' => [false, true], 'issues' => []]], $heard->getArrayCopy());
    }

    public function testAListenerRegisteredFirstReadsANewDatafile(): void
    {
        foreach (['2', '1'] as $revision) {
            [$f, $heard] = self::listening('datafile_set');
            $next = ['hash' => 'two', 'required' => ['vat']] + self::FORM;
            unset($next['mutations']);
            $f->setDatafile(self::datafile(['form' => $next], $revision), true);
            self::assertSame([['handle' => [true, false], 'view' => [true, false], 'issues' => ['required', 'type']]], $heard->getArrayCopy());
        }
    }

    public function testTheModuleApiCountsEveryChangeBeforeAListenerHearsOfIt(): void
    {
        $f = self::instance(['form' => self::FORM]);
        $generation = static fn(): int => 0;
        $heard = [];
        $events = ['datafile_set', 'context_set', 'sticky_features_set', 'sticky_variables_set'];
        foreach ($events as $event) {
            $f->on($event, static function () use (&$heard, &$generation, $event): void {
                $heard[] = [$event, $generation()];
            });
        }
        $f->addModule(['name' => 'count', 'setup' => static function (array $api) use (&$generation): void {
            $generation = $api['getGeneration'];
        }]);
        $changes = [
            static fn() => $f->setDatafile(self::datafile(['form' => self::FORM], '2')),
            static fn() => $f->setContext(['country' => 'nl']),
            static fn() => $f->setStickyFeatures(['beta' => ['enabled' => true]]),
            static fn() => $f->setStickyVariables(['title' => 'Hello']),
        ];
        $last = $generation();
        foreach ($changes as $at => $change) {
            $change();
            self::assertSame([$events[$at], $generation()], $heard[$at]);
            self::assertGreaterThan($last, $generation());
            $last = $generation();
        }
        $f->isEnabled('beta');
        self::assertSame($last, $generation());
        $f->addModule(['name' => 'another']);
        self::assertGreaterThan($last, $generation());
    }

    public function testAValueThatIsNoObjectAsJsonHasOneIsRefusedRatherThanReadAsEmpty(): void
    {
        $s = self::schemas(['o' => ['hash' => 'o', 'type' => 'object', 'properties' => ['age' => ['type' => 'integer', 'maximum' => 10]]]]);
        $bag = new class implements \IteratorAggregate {
            private array $held = ['age' => 99];
            public function getIterator(): \Traversable { return new \ArrayIterator($this->held); }
        };
        foreach ([new \ArrayObject(['age' => 99]), new \ArrayIterator(['age' => 99]), $bag, (static function () { yield 'age' => 99; })()] as $value) {
            self::assertSame([['age']], self::paths($s->validate('o', $value)->issues));
        }
        foreach ([new \SplObjectStorage(), new \Exception(), new class { private int $age = 99; public function age(): int { return $this->age; } }, static function (): void {}] as $value) {
            if ($value instanceof \Traversable) continue;
            self::assertSame(['type'], array_column($s->validate('o', $value)->issues, 'code'));
        }
        self::assertSame('closure', $s->validate('o', static function (): void {})->issues[0]->params['received']);
        // Such a value inside a list is refused too, wherever the list is compared or kept.
        $list = self::schemas(['l' => ['hash' => 'l', 'type' => 'object', 'properties' => ['rows' => ['type' => 'array', 'uniqueItems' => true, 'items' => ['type' => 'object', 'properties' => ['a' => ['type' => 'string', 'trim' => true]]]]]]]);
        $value = ['rows' => [static function (): void {}, static function (): void {}]];
        self::assertSame(['type', 'type'], array_column($list->get('l')->withInput($value)->field('rows')->validate($value['rows'])->issues, 'code'));
    }

    public function testAResultWithAKeyThatIsNoUtf8CanBeWrittenAsJson(): void
    {
        $s = self::schemas(['o' => ['hash' => 'o', 'type' => 'object', 'properties' => new \stdClass(), 'additionalProperties' => false]]);
        $result = $s->validate('o', ["bad\xff" => '1']);
        self::assertSame(["bad\xff"], $result->issues[0]->path);
        self::assertStringContainsString('"path":["bad\ufffd"]', (string) json_encode($result));
        self::assertStringContainsString('bad\ufffd', (string) json_encode(Schemas::flattenIssues($result->issues)));
    }

    public function testAKeyWithNulInAViewsPathIsValidatedAlone(): void
    {
        $handle = self::schemas(['o' => ['hash' => 'o', 'type' => 'object', 'properties' => ['a' => ['type' => 'string']]]])->get('o');
        $field = $handle->withInput([])->field("\0x");
        self::assertSame('schemaNotFound', $field->validate('a')->issues[0]->code);
        self::assertNull($field->withInput('a')->payload());
    }

    public function testAnObjectWhoseKeysCountFromZeroComesBackAsAnObject(): void
    {
        $s = self::schemas(['o' => ['hash' => 'o', 'type' => 'object', 'additionalProperties' => ['type' => 'object', 'additionalProperties' => ['type' => 'string', 'trim' => true]]]]);
        $given = '{"0":{"0":" a ","1":" b "},"x":{"1":" c "},"y":{}}';
        $want = '{"0":{"0":"a","1":"b"},"x":{"1":"c"},"y":{}}';
        $result = $s->validate('o', json_decode($given));
        self::assertSame([], $result->issues);
        self::assertSame($want, json_encode($result->value));
        self::assertSame($want, json_encode($s->get('o')->withInput(json_decode($given))->payload()));
    }

    public function testAMergedDatafileCanChangeWhatTellsVariantsApart(): void
    {
        $branch = static fn(string $kind, string $field): array => ['type' => 'object', 'properties' => ['kind' => ['schema' => $kind], $field => ['type' => 'string']], 'required' => ['kind', $field]];
        $datafile = static fn(array $schemas): string => (string) json_encode(['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'schemas' => $schemas]);
        $f = \Featurevisor\Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => $datafile([
            'pet' => ['hash' => 'p', 'oneOf' => [$branch('a', 'x'), $branch('b', 'y')]],
            'a' => ['hash' => 'a1', 'type' => 'string', 'const' => 'cat'],
            'b' => ['hash' => 'b1', 'type' => 'string', 'const' => 'dog'],
        ])]);
        $handle = \Featurevisor\Schemas\Schemas::create($f)->get('pet');
        self::assertSame([['x']], array_column($handle->validate(['kind' => 'cat'])->issues, 'path'));
        $f->setDatafile($datafile(['a' => ['hash' => 'a2', 'type' => 'string', 'const' => 'tiger']]));
        self::assertSame([['x']], array_column($handle->validate(['kind' => 'tiger'])->issues, 'path'));
    }

    public function testTextBehindAReferenceAndBesideAChoiceIsTrimmed(): void
    {
        $f = \Featurevisor\Featurevisor::createFeaturevisor(['logLevel' => 'fatal', 'datafile' => (string) json_encode([
            'schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(),
            'schemas' => [
                'guest' => ['type' => 'object', 'properties' => ['name' => ['schema' => 'name'], 'nick' => ['oneOf' => [['schema' => 'name'], ['type' => 'null']]]]],
                'name' => ['type' => 'string', 'trim' => true],
            ],
        ])]);
        $result = \Featurevisor\Schemas\Schemas::create($f)->get('guest')->validate(['name' => ' Ada ', 'nick' => ' A ']);
        self::assertSame(['name' => 'Ada', 'nick' => 'A'], (array) $result->value);
    }
}
