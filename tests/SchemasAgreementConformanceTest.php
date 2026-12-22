<?php

namespace Featurevisor\Tests;

use Featurevisor\Featurevisor;
use Featurevisor\Schemas\FieldConstraints;
use Featurevisor\Schemas\SchemaIssue;
use Featurevisor\Schemas\SchemaHandle;
use Featurevisor\Schemas\SchemaOption;
use Featurevisor\Schemas\Internal\Values;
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

    private static function constraintsOf(FieldConstraints $value): array
    {
        return array_filter([
            'required' => $value->required ?: null, 'minLength' => $value->minLength, 'maxLength' => $value->maxLength,
            'min' => $value->min, 'max' => $value->max, 'step' => $value->step, 'multiple' => $value->multiple ?: null,
            'minItems' => $value->minItems, 'maxItems' => $value->maxItems,
        ], static fn($item): bool => $item !== null);
    }

    /**
     * The header of an agreement file, then its cases one at a time, since the generator writes each on a line of its
     * own and a file of thousands decoded whole would not fit in PHP's default memory.
     *
     * @return \Generator<int, \stdClass>
     */
    private static function lines(string $file): \Generator
    {
        self::assertFileExists($file);
        $handle = fopen($file, 'rb');
        self::assertIsResource($handle);
        $header = '';
        while (($line = fgets($handle)) !== false && !str_contains($line, '"cases": [')) $header .= $line;
        yield json_decode(rtrim($header, ", \n").'}', false, 512, JSON_THROW_ON_ERROR);
        while (($line = fgets($handle)) !== false) {
            $line = rtrim($line, ", \r\n");
            if (ltrim($line) === ']') break;
            yield json_decode($line, false, 512, JSON_THROW_ON_ERROR);
        }
        fclose($handle);
    }

    /**
     * A list in the order of its items' canonical text.
     *
     * @param mixed $list
     * @return array<int, mixed>
     */
    private static function sorted($list): array
    {
        $list = array_values((array) $list);
        usort($list, static fn($first, $second): int => strcmp(self::canonical($first), self::canonical($second)));
        return $list;
    }

    /**
     * Issues as the fixture records them, without their schema, in a fixed order.
     *
     * @param array<int, SchemaIssue> $issues
     * @return array<int, mixed>
     */
    private static function recorded(array $issues): array
    {
        return self::sorted(array_map(static function (SchemaIssue $issue) {
            $written = self::loose(json_decode((string) json_encode($issue), false, 512, JSON_THROW_ON_ERROR));
            unset($written['schema']);
            return $written;
        }, $issues));
    }

    /** @param mixed $flat */
    private static function sortedMessages($flat): array
    {
        $flat = self::loose($flat);
        return ['formErrors' => self::sorted($flat['formErrors']), 'fieldErrors' => array_map([self::class, 'sorted'], $flat['fieldErrors'])];
    }

    /**
     * What a field tells a form, without what is empty, false or without an answer, which the fixture leaves out.
     *
     * @param mixed $value the value the whole form holds
     * @return array<string, mixed>
     */
    private static function told(SchemaHandle $handle, SchemaHandle $view, string $path, $value): array
    {
        $field = $view->field($path);
        if ($field->renderAs() === 'object') {
            $constraints = array_map([self::class, 'constraintsOf'], $field->fieldConstraints());
            $options = array_map(static fn(array $list): array => array_map(static fn(SchemaOption $option): array => $option->fields, $list), $field->fieldOptions());
        } else {
            $constraints = self::constraintsOf($field->constraints());
            $options = array_map(static fn(SchemaOption $option): array => $option->fields, $field->options());
        }
        $present = true;
        foreach (explode('.', $path) as $part) {
            $held = $value instanceof \stdClass ? get_object_vars($value) : (is_array($value) ? $value : []);
            $present = $present && array_key_exists($part, $held);
            $value = $present ? $held[$part] : null;
        }
        // PHP has no undefined, so a field the value does not hold is asked with the marker the package reads a missing key
        // as, which an application cannot pass where null is a value.
        $issues = self::recorded($field->validate($present ? $value : Values::absent())->issues);
        $told = [
            'annotations' => $field->annotations(), 'constraints' => $constraints, 'options' => $options,
            'renderAs' => $field->renderAs(), 'excluded' => $field->excluded(),
            'dependents' => self::sorted($handle->dependents($path)), 'issues' => $issues,
        ];
        return array_filter($told, static fn($item): bool => !in_array(self::canonical(self::loose($item)), ['{}', '[]', 'false', '""', 'null'], true));
    }

    public function testAgreesWithJavaScript(): void
    {
        $file = getenv('FEATUREVISOR_SCHEMAS_AGREEMENT') ?: __DIR__.'/../conformance/schemas-agreement.json';
        $lines = self::lines($file);
        $header = $lines->current();
        self::assertSame('featurevisor.schemas-agreement', $header->kind ?? null);
        self::assertSame(2, $header->schemaVersion ?? null);
        $seen = 0;
        for ($lines->next(); $lines->valid(); $lines->next()) {
            $case = $lines->current();
            $index = $seen++;
            $datafile = ['schemaVersion' => '4', 'revision' => '1', 'segments' => $header->segments, 'features' => new \stdClass(),
                'variables' => $header->variables, 'schemas' => $case->schemas];
            $f = Featurevisor::createFeaturevisor(['datafile' => json_encode($datafile, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'context' => (array) $case->context, 'logLevel' => 'fatal']);
            $handle = Schemas::create($f)->get('form');
            self::assertSame(self::canonical(self::sorted($case->reads)), self::canonical(self::sorted($handle->reads())), "case $index reads");
            foreach ($case->values as $position => $expected) {
                $label = "case $index value $position\n".json_encode($case->schemas)."\n".json_encode($case->context)."\n".json_encode($expected->value);
                $check = static function (string $what, $wanted, $actual) use ($label): void {
                    self::assertSame(self::canonical($wanted), self::canonical($actual), "$label\n$what");
                };
                $given = json_encode($expected->value);
                $result = $handle->validate($expected->value);
                $view = $handle->withInput($expected->value);
                self::assertSame($given, json_encode($expected->value), "$label\nthe value given");
                $check('issues', self::sorted(self::loose($expected->issues ?? [])), self::recorded($result->issues));
                if ($result->issues === []) {
                    $check('validated', $expected->validated, $result->value);
                } else {
                    $check('flat', self::sortedMessages($expected->flat), self::sortedMessages(json_decode((string) json_encode($result->flattened()))));
                    $paths = array_map(static fn(SchemaIssue $issue): array => $issue->path, Schemas::orderIssues($result->issues, $view));
                    $once = [];
                    foreach ($paths as $p) if ($once === [] || $once[count($once) - 1] !== $p) $once[] = $p;
                    $check('ordered', $expected->ordered, $once);
                }
                $check('payload', $expected->payload, $view->payload());
                // In the order the rules ask for the fields.
                $check('progress', $expected->progress, $view->progress());
                $check('starting values', $expected->startingValues, $handle->startingValues($expected->value));
                $check('posted', $expected->posted, $handle->fromFormData($expected->post));
                foreach ($expected->fields as $path => $wanted) {
                    $wanted = self::loose($wanted);
                    foreach (['issues', 'dependents'] as $unordered) {
                        if (isset($wanted[$unordered])) $wanted[$unordered] = self::sorted($wanted[$unordered]);
                    }
                    $told = self::told($handle, $view, (string) $path, $expected->value);
                    $check("field $path", $wanted, self::loose($told));
                }
            }
            $f->close();
        }
        self::assertGreaterThan(0, $seen);
    }
}
