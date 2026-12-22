<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FlattenedIssues;
use Featurevisor\Schemas\Issue;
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
            json_encode($result->flatten()),
        );
        $issue = json_decode((string) json_encode($result->issues[1]), true);
        self::assertSame(['message', 'path', 'code', 'params', 'schema'], array_keys($issue));
        self::assertSame(['username'], $issue['path']);
        self::assertSame('minLength', $issue['code']);
        self::assertSame('signUp', $issue['schema']);
        self::assertSame(3, $issue['params']['minLength']);
        self::assertSame(2, $issue['params']['length']);
        self::assertStringContainsString('"params":{}', (string) json_encode(new Issue('x', [], 'custom')));
        self::assertSame('{"formErrors":[],"fieldErrors":{}}', json_encode(FlattenedIssues::of([])));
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
        $taken = new Issue('That username is taken', ['username'], 'taken');
        self::assertSame([], $taken->params);
        self::assertSame('', $taken->schema);
        $all = Schemas::orderIssues([$result->issues[1], $taken, $result->issues[0], ['path' => [], 'message' => 'Whole form']], $handle);
        $flat = FlattenedIssues::of($all);
        self::assertSame(['Whole form'], $flat->formErrors);
        self::assertSame(['country', 'username'], array_keys($flat->fieldErrors));
        self::assertSame(['That username is taken', 'Username must be at least 3 characters long.'], $flat->fieldErrors['username']);
    }

    public function testConstantsAreTheWireStrings(): void
    {
        $result = self::schemas()->get('signUp')->validate(['username' => 'ad', 'country' => 'fr']);
        $codes = array_map(fn(Issue $issue): string => $issue->code, $result->issues);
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
}
