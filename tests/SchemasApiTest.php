<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FlattenedIssues;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\IssueCode;
use Featurevisor\Schemas\RenderAs;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/** The API round of 18 December 2026: the wire shape, flattening any issues, constants and names. */
final class SchemasApiTest extends TestCase
{
    private const SCHEMAS = <<<'JSON'
    {
      "signUp": {"hash": "s1", "type": "object",
        "properties": {
          "username": {"type": "string", "minLength": 3, "maxLength": 20, "annotations": {"title": "Username"}},
          "password": {"type": "string", "minLength": 8},
          "age": {"type": "number", "minimum": 1, "multipleOf": 0.5},
          "count": {"type": "integer", "multipleOf": 0.5, "minimum": 0},
          "country": {"type": "string", "enum": ["nl", "de"]},
          "tags": {"type": "array", "items": {"type": "string"}}
        },
        "required": ["username", "password"]}
    }
    JSON;

    private static function schemas(): Schemas
    {
        $datafile = '{"schemaVersion":"4","revision":"1","segments":{},"features":{},"variables":{},"schemas":'.self::SCHEMAS.'}';
        return Schemas::create(Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']));
    }

    public function testFailingResultSerialisesAsJavaScriptDoes(): void
    {
        $result = self::schemas()->get('signUp')->validate(['username' => 'ad', 'country' => 'fr']);
        self::assertSame(
            '{"formErrors":[],"fieldErrors":{"password":["Value at \"password\" is required."],"username":["Username must be at least 3 characters long."],"country":["Value at \"country\" must be one of nl, de."]}}',
            json_encode($result->flattened()),
        );
        $issue = json_decode((string) json_encode($result->issues[1]), true);
        self::assertSame(['message', 'path', 'code', 'params', 'schema'], array_keys($issue));
        self::assertSame(['username'], $issue['path']);
        self::assertSame('minLength', $issue['code']);
        self::assertSame('signUp', $issue['schema']);
        self::assertSame(3, $issue['params']['minLength']);
        self::assertSame(2, $issue['params']['length']);
        self::assertStringContainsString('"params":{}', (string) json_encode(new SchemaIssue('x', [], 'custom')));
        self::assertSame('{"formErrors":[],"fieldErrors":{}}', json_encode(Schemas::flattenIssues([])));
    }

    public function testConstraintsAndProgressSerialiseWithJavaScriptNames(): void
    {
        $form = self::schemas()->get('signUp')->withInput([]);
        $username = $form->field('username')->constraints();
        self::assertSame('{"required":true,"minLength":3,"maxLength":20}', json_encode($username));
        self::assertSame('{}', json_encode($form->field('country')->constraints()));
        self::assertSame('{"multiple":true}', json_encode($form->field('tags')->constraints()));
        self::assertSame('{"min":1}', json_encode($form->field('age')->constraints()));
        self::assertSame('{"required":["username","password"],"missing":["username","password"]}', json_encode($form->progress()));
        $options = $form->field('country')->options();
        self::assertSame('[{"value":"nl"},{"value":"de"}]', json_encode($options));
    }

    public function testAnyListOfIssuesFlattensAndOrders(): void
    {
        $handle = self::schemas()->get('signUp');
        $result = $handle->validate(['username' => 'ad', 'password' => 'long enough', 'country' => 'fr']);
        $taken = new SchemaIssue('That username is taken', ['username'], 'taken');
        self::assertSame([], $taken->params);
        self::assertSame('', $taken->schema);
        $all = Schemas::orderIssues([$result->issues[1], $taken, $result->issues[0], ['path' => [], 'message' => 'Whole form']], $handle);
        $flat = Schemas::flattenIssues($all);
        self::assertSame(['Whole form'], $flat->formErrors);
        self::assertSame(['country', 'username'], array_keys($flat->fieldErrors));
        self::assertSame(['That username is taken', 'Username must be at least 3 characters long.'], $flat->fieldErrors['username']);
    }

    public function testConstantsAreTheWireStrings(): void
    {
        $result = self::schemas()->get('signUp')->validate(['username' => 'ad', 'country' => 'fr']);
        $codes = array_map(fn(SchemaIssue $issue): string => $issue->code, $result->issues);
        self::assertContains(IssueCode::MIN_LENGTH, $codes);
        self::assertContains(IssueCode::REQUIRED, $codes);
        self::assertContains(IssueCode::ENUM, $codes);
        self::assertSame('const', IssueCode::CONST);
        self::assertSame('schemaNotFound', IssueCode::SCHEMA_NOT_FOUND);
        $form = self::schemas()->get('signUp');
        self::assertSame(RenderAs::OBJECT, $form->renderAs());
        self::assertSame(RenderAs::TEXT, $form->field('username')->renderAs());
        self::assertSame(RenderAs::SELECT, $form->field('country')->renderAs());
        self::assertSame(RenderAs::NUMBER, $form->field('age')->renderAs());
        self::assertSame(RenderAs::LIST, $form->field('tags')->renderAs());
        self::assertSame('date-time', RenderAs::DATE_TIME);
    }

    public function testAStepIsNeverTruncated(): void
    {
        $form = self::schemas()->get('signUp')->withInput([]);
        self::assertSame(0.5, $form->field('count')->constraints()->step);
        self::assertSame('{"min":0,"step":0.5}', json_encode($form->field('count')->constraints()));
        self::assertSame(['min' => 0, 'step' => 0.5], $form->field('count')->constraints()->attributes());
    }

    public function testAnUnknownKeyLeavesNothingBehind(): void
    {
        $schemas = self::schemas();
        $store = $schemas->store();
        $sizes = static function () use ($schemas, $store): array {
            $out = [];
            foreach ([$schemas, $store] as $holder) {
                foreach ((new \ReflectionObject($holder))->getProperties() as $property) {
                    $property->setAccessible(true);
                    $value = $property->getValue($holder);
                    if (is_array($value)) $out[$property->getName()] = count($value, COUNT_RECURSIVE);
                    if ($value instanceof \WeakMap) $out[$property->getName()] = count($value);
                }
            }
            return $out;
        };
        $before = $sizes();
        for ($i = 0; $i < 3000; $i++) {
            $handle = $schemas->get('missing'.$i);
            $handle->validate(['a' => 1]);
            $handle->isValid('x');
            $handle->withInput([])->field('a');
            $handle->constraints();
            $handle->progress();
            $handle->startingValues();
        }
        $after = $sizes();
        foreach ($after as $name => $size) {
            self::assertLessThanOrEqual(($before[$name] ?? 0) + 1100, $size, $name);
        }
        // What is bounded stays at the bound, and nothing else grows at all.
        foreach (['handles', 'nodes', 'facts', 'shapes', 'starts', 'compiled', 'resolved'] as $name) {
            self::assertSame($before[$name] ?? 0, $after[$name] ?? 0, $name);
        }
    }

    private static function segmentDatafile(string $revision, string $country): string
    {
        $conditions = json_encode([['attribute' => 'country', 'operator' => 'equals', 'value' => $country]]);
        return json_encode([
            'schemaVersion' => '4', 'revision' => $revision,
            'segments' => ['isNl' => ['conditions' => $conditions]],
            'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => ['form' => [
                'hash' => 'form', 'type' => 'object',
                'properties' => ['vat' => ['type' => 'string', 'minLength' => 2], 'n' => ['type' => 'string']], 'required' => [],
                'mutations' => [['key' => 'm', 'conditions' => 'isNl', 'operations' => [['op' => 'appendUnique', 'path' => ['required'], 'value' => 'vat']]]],
            ]],
        ]);
    }

    public function testADatafileSetWithTheSameRevisionIsNotStale(): void
    {
        $f = Featurevisor::createFeaturevisor(['datafile' => self::segmentDatafile('1', 'nl'), 'logLevel' => 'fatal', 'context' => ['country' => 'nl']]);
        $form = Schemas::create($f)->get('form');
        $view = $form->withInput(['n' => 'x']);
        self::assertSame(['vat'], $view->progress()->required);
        self::assertTrue($view->field('vat')->constraints()->required);
        $f->setDatafile(self::segmentDatafile('1', 'de'));
        self::assertTrue($form->validate(['n' => 'x'])->isValid());
        self::assertSame([], $view->progress()->required);
        self::assertFalse($view->field('vat')->constraints()->required);
    }

    public function testInvalidUtf8InFormDataReadsAsTheReplacementCharacter(): void
    {
        $form = self::schemas()->get('signUp');
        $read = $form->fromFormData('username=%C3%28&password=ab%FFcd&%C3%28=1');
        self::assertSame("\u{FFFD}(", $read['username']);
        self::assertSame("ab\u{FFFD}cd", $read['password']);
        self::assertNotFalse(json_encode($read));
        $pairs = $form->fromFormData([['username', "a\xC3("]]);
        self::assertNotFalse(json_encode($pairs));
    }

    public function testWhatAReferencedSchemaSaysIsDecidedPerCall(): void
    {
        $file = static fn(string $revision, array $c2): string => json_encode([
            'schemaVersion' => '4', 'revision' => $revision, 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => [
                'pick' => ['hash' => 'pick', 'oneOf' => [['schema' => 'c1'], ['schema' => 'c2']]],
                'c1' => ['hash' => 'c1', 'const' => 'a'],
                'c2' => ['hash' => 'c2'] + $c2,
            ],
        ]);
        $f = Featurevisor::createFeaturevisor(['datafile' => $file('1', ['const' => 'b']), 'logLevel' => 'fatal']);
        $pick = Schemas::create($f)->get('pick');
        self::assertSame('enum', $pick->validate('z')->issues[0]->code);
        // A partial update that changes only the referenced schema keeps the entry that references it.
        $partial = json_decode($file('2', ['type' => 'string']));
        unset($partial->schemas->pick, $partial->schemas->c1);
        $f->setDatafile(json_encode($partial));
        self::assertTrue($pick->validate('z')->isValid());
        self::assertSame('oneOf', $pick->validate(5)->issues[0]->code);
        self::assertSame('oneOf', $pick->validate('a')->issues[0]->code);
    }

    public function testAFarIndexInAFieldPathCostsNothing(): void
    {
        $datafile = json_encode([
            'schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => ['f' => ['hash' => 'f', 'type' => 'object', 'properties' => ['items' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['name' => ['type' => 'string', 'minLength' => 3]]]]]]],
        ]);
        $view = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']))->get('f')->withInput(['items' => [['name' => 'abc']]]);
        $before = memory_get_peak_usage();
        $result = $view->field('items.399999999.name')->validate('x');
        self::assertSame(['minLength'], array_map(fn($issue) => $issue->code, $result->issues));
        self::assertLessThan(8 * 1024 * 1024, memory_get_peak_usage() - $before);
        self::assertSame([], $view->field('items.0.name')->validate('abcd')->issues);
        self::assertSame(['minLength'], array_map(fn($issue) => $issue->code, $view->field('items.1000.name')->validate('x')->issues));
    }

    public function testAFormsMessagesAreWrittenOutOrNested(): void
    {
        $schemas = self::schemas();
        $flat = $schemas->get('signUp', ['username' => ['minLength' => 'Too short {minLength}']]);
        // A message at the top is for the value itself, and never for the fields inside it.
        $both = $schemas->get('signUp', ['required' => 'Fill this in', 'username' => ['required' => 'Pick a name']]);
        self::assertSame('Too short 3', $flat->validate(['username' => 'ab', 'password' => 'long enough'])->issues[0]->message);
        $messages = array_map(fn($issue) => $issue->message, $both->validate([])->issues);
        sort($messages);
        self::assertSame(['Pick a name', 'Value at "password" is required.'], $messages);

        $datafile = json_encode([
            'schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => ['order' => ['hash' => 'o', 'type' => 'object', 'properties' => [
                'address' => ['type' => 'object', 'properties' => ['city' => ['type' => 'string', 'minLength' => 3]]],
                'invites' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['email' => ['type' => 'string', 'minLength' => 5]]]],
            ]]],
        ]);
        $s = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']));
        $value = ['address' => ['city' => 'a'], 'invites' => [['email' => 'a'], ['email' => 'b']]];
        $written = $s->get('order', ['address.city' => ['minLength' => 'City?'], 'invites[].email' => ['minLength' => 'Email?']]);
        $inside = $s->get('order', ['address' => ['city' => ['minLength' => 'City?']], 'invites' => ['[]' => ['email' => ['minLength' => 'Email?']]]]);
        foreach ([$written, $inside] as $handle) {
            $found = array_map(fn($issue) => $issue->message, $handle->validate($value)->issues);
            sort($found);
            self::assertSame(['City?', 'Email?', 'Email?'], $found);
        }
    }

    public function testFormDataReadsTheArrayAFrameworkHandsOver(): void
    {
        $handle = self::schemas()->get('signUp');
        $fromBody = $handle->fromFormData('username=ada&tags=a&tags=b');
        self::assertEquals($fromBody, $handle->fromFormData(['username' => 'ada', 'tags' => ['a', 'b']]));
        self::assertEquals($fromBody, $handle->fromFormData([['username', 'ada'], ['tags', 'a'], ['tags', 'b']]));
        $this->expectException(\InvalidArgumentException::class);
        $handle->fromFormData(['not', 'pairs', 'at all']);
    }

    public function testAResultSerializesToOneShape(): void
    {
        $handle = self::schemas()->get('signUp');
        self::assertSame('{"value":{"username":"ada","password":"long enough"}}', json_encode($handle->validate(['username' => 'ada', 'password' => 'long enough'])));
        $failed = json_decode((string) json_encode($handle->validate([])), true);
        self::assertSame(['issues'], array_keys($failed));
        $own = SchemaIssue::of(['email'], 'taken', 'That email is registered');
        self::assertSame(['email'], $own->path);
        self::assertSame('taken', $own->code);
        self::assertSame('That email is registered', $own->message);
        self::assertSame([], $own->params);
        self::assertSame('', $own->schema);
    }

    public function testKeysAreInCodePointOrder(): void
    {
        $datafile = json_encode([
            'schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(), 'variables' => new \stdClass(),
            'schemas' => ['zeta' => ['hash' => 'z', 'type' => 'string'], 'Alpha' => ['hash' => 'a', 'type' => 'string'], '2' => ['hash' => 't', 'type' => 'string'], "\u{e9}t\u{e9}" => ['hash' => 'e', 'type' => 'string'], 'beta' => ['hash' => 'b', 'type' => 'string']],
        ]);
        $s = Schemas::create(Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']));
        self::assertSame(['2', 'Alpha', 'beta', 'zeta', "\u{e9}t\u{e9}"], $s->keys());
    }
}
