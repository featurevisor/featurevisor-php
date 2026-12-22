<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FieldConstraints;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\SchemaOption;
use Featurevisor\Schemas\Schemas;
use PHPUnit\Framework\TestCase;

/**
 * Runs conformance/schemas-agreement.json, random schemas and values with the answers of the JavaScript package.
 * Point FEATUREVISOR_SCHEMAS_AGREEMENT at a longer file, from scripts/generate-schemas-agreement-conformance.mjs
 * in the monorepo, to run it instead.
 */
final class SchemasAgreementConformanceTest extends TestCase
{
    /**
     * JSON text with keys sorted and numbers by value. An empty list and an empty object differ, so use
     * `loose` first for what PHP cannot tell apart, such as an issue's params.
     *
     * @param mixed $value
     */
    private static function loose($value)
    {
        if ($value instanceof \JsonSerializable) $value = $value->jsonSerialize();
        if ($value instanceof \stdClass) $value = get_object_vars($value);
        return is_array($value) ? array_map([self::class, 'loose'], $value) : $value;
    }

    /** @param mixed $value */
    private static function canonical($value): string
    {
        if ($value instanceof \JsonSerializable) $value = $value->jsonSerialize();
        if ($value instanceof \stdClass) {
            // An empty object is not an empty list, where PHP tells them apart.
            if (get_object_vars($value) === []) return '{}';
            $value = get_object_vars($value);
        }
        if (is_array($value) && ($value === [] || array_keys($value) === range(0, count($value) - 1))) {
            return '['.implode(',', array_map([self::class, 'canonical'], $value)).']';
        }
        if (is_array($value)) {
            $entries = [];
            foreach ($value as $key => $item) $entries[(string) $key] = self::canonical($item);
            ksort($entries, SORT_STRING);
            $parts = [];
            foreach ($entries as $key => $item) $parts[] = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES).':'.$item;
            return '{'.implode(',', $parts).'}';
        }
        if (is_int($value) || is_float($value)) return var_export((float) $value, true);
        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** @return array<int, string> */
    private static function sorted(array $texts): array
    {
        sort($texts);
        return $texts;
    }

    private static function constraintsOf(FieldConstraints $value): array
    {
        return array_filter([
            'required' => $value->required ?: null, 'minLength' => $value->minLength, 'maxLength' => $value->maxLength,
            'min' => $value->min, 'max' => $value->max, 'step' => $value->step, 'multiple' => $value->multiple ?: null,
        ], static fn($item): bool => $item !== null);
    }

    /**
     * The cases of an agreement file, one at a time, since the generator writes each on a line of its own and
     * a file of thousands decoded whole would not fit in PHP's default memory.
     *
     * @return \Generator<int, \stdClass>
     */
    private static function cases(string $file): \Generator
    {
        self::assertFileExists($file);
        $handle = fopen($file, 'rb');
        self::assertIsResource($handle);
        $header = '';
        while (($line = fgets($handle)) !== false && !str_contains($line, '"cases": [')) $header .= $line;
        $kind = json_decode(rtrim($header, ", \n").'}', false);
        self::assertSame('featurevisor.schemas-agreement', $kind->kind ?? null);
        self::assertSame(1, $kind->schemaVersion ?? null);
        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, ", \r\n");
            if (ltrim($line) === ']') break;
            yield json_decode($line, false, 512, JSON_THROW_ON_ERROR);
        }
        fclose($handle);
    }

    public function testAgreesWithJavaScript(): void
    {
        $file = getenv('FEATUREVISOR_SCHEMAS_AGREEMENT') ?: __DIR__.'/../conformance/schemas-agreement.json';
        $seen = 0;
        foreach (self::cases($file) as $index => $case) {
            $seen++;
            $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => new \stdClass(), 'features' => new \stdClass(),
                'variables' => new \stdClass(), 'schemas' => $case->schemas];
            $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 'logLevel' => 'fatal']);
            $handle = Schemas::create($f)->get('form');
            $texts = static fn(array $found): string => self::canonical(self::sorted($found));
            self::assertSame($texts($case->reads), $texts($handle->reads()), "case $index reads");
            foreach ($case->values as $position => $expected) {
                $label = "case $index value $position\n".json_encode($case->schemas)."\n".json_encode($expected->value);
                $given = json_encode($expected->value);
                $result = $handle->validate($expected->value);
                // The value given is never changed.
                self::assertSame($given, json_encode($expected->value), "$label\nthe value given");
                $actual = array_map(static fn(SchemaIssue $issue): string => self::canonical(self::loose(['message' => $issue->message, 'path' => $issue->path,
                    'code' => $issue->code, 'params' => $issue->params, 'mutation' => $issue->mutation, 'schema' => $issue->schema])), $result->issues);
                $wanted = array_map(static function (\stdClass $issue): string {
                    $issue->schema = 'form';
                    $issue->mutation ??= null;
                    return self::canonical(self::loose($issue));
                }, $expected->issues);
                self::assertSame(self::sorted($wanted), self::sorted($actual), "$label\nissues");
                if ($result->issues === []) self::assertSame(self::canonical($expected->validated ?? $expected->payload), self::canonical($result->value), "$label\nvalidated");
                $view = $handle->withInput($expected->value);
                self::assertSame(self::canonical($expected->payload), self::canonical($view->payload()), "$label\npayload");
                // In the order the rules ask for the fields.
                self::assertSame(self::canonical($expected->progress), self::canonical($view->progress()), "$label\nprogress");
                self::assertSame(self::canonical($expected->startingValues), self::canonical($handle->startingValues($expected->value)), "$label\nstarting values");
                foreach ($expected->fields as $path => $wantedField) {
                    $field = $view->field((string) $path);
                    $isObject = $field->renderAs() === 'object';
                    $constraints = $isObject ? array_map([self::class, 'constraintsOf'], $field->fieldConstraints()) : self::constraintsOf($field->constraints());
                    $options = $isObject
                        ? array_map(static fn(array $list): array => array_map(static fn(SchemaOption $option): array => $option->fields, $list), $field->fieldOptions())
                        : array_map(static fn(SchemaOption $option): array => $option->fields, $field->options());
                    $got = ['constraints' => $constraints, 'options' => $options, 'renderAs' => $field->renderAs(), 'excluded' => $field->excluded()];
                    foreach ($got as $name => $item) {
                        self::assertSame(self::canonical(self::loose($wantedField->{$name})), self::canonical(self::loose($item)), "$label\nfield $path $name");
                    }
                    self::assertSame($texts($wantedField->dependents), $texts($view->dependents((string) $path)), "$label\nfield $path dependents");
                }
            }
            $f->close();
        }
        self::assertGreaterThan(0, $seen);
    }
}
