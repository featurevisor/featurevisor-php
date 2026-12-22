<?php

namespace Featurevisor\Tests;

use Featurevisor\Conditions;
use Featurevisor\Internal\JsonValues;
use Featurevisor\Internal\Supported;
use PHPUnit\Framework\TestCase;

/**
 * The unknown check's fast paths answer as its full walk does. Every leaf below is
 * checked by Supported and by a walk that takes no shortcut, alone, in lists and in
 * groups, as arrays and as objects built in code, with several sets of readers, and
 * conditions parsed from JSON are normalized and checked in one walk as they are in
 * two.
 */
final class SupportedFastPathsTest extends TestCase
{
    private const OPERATORS = ['equals', 'notEquals', 'exists', 'notExists', 'isNull', 'notNull', 'empty', 'notEmpty',
        'greaterThan', 'greaterThanOrEquals', 'lessThan', 'lessThanOrEquals', 'contains', 'notContains', 'startsWith',
        'endsWith', 'semverEquals', 'semverNotEquals', 'semverGreaterThan', 'semverGreaterThanOrEquals', 'semverLessThan',
        'semverLessThanOrEquals', 'before', 'after', 'includes', 'notIncludes', 'includesAny', 'notIncludesAny', 'matches',
        'notMatches', 'in', 'notIn'];
    private const KEYS = [
        'attribute' => ['attribute', 'operator', 'value', 'valueFrom', 'regexFlags'],
        'variable' => ['variable', 'feature', 'path', 'operator', 'value', 'valueFrom', 'regexFlags'],
        'feature' => ['feature', 'enabled', 'variation'],
    ];
    private const SOURCES = ['attribute' => ['attribute'], 'variable' => ['variable', 'path'], 'feature' => ['feature', 'variable', 'path']];

    /** @return list<array<string|int, mixed>> Leaves of every kind, with known, unknown and odd parts, in two key orders. */
    private static function leaves(): array
    {
        $kinds = [['attribute' => 'country'], ['input' => 'email'], ['other' => 'x'], ['variable' => 'v'], ['feature' => 'f'],
            ['attribute' => null], []];
        $operators = [[], ['operator' => 'equals'], ['operator' => 'exists'], ['operator' => 'nearly'], ['operator' => 5],
            ['operator' => null]];
        $values = [[], ['value' => 'nl'], ['value' => ['a', 'b']], ['value' => ['x' => 1]], ['value' => (object) ['x' => 1]],
            ['value' => [[1]]], ['value' => null]];
        $extras = [[], ['z' => 1], ['valueFrom' => ['attribute' => 'home']], ['valueFrom' => ['input' => 'b']],
            ['valueFrom' => (object) ['variable' => 'v', 'path' => ['a']]], ['regexFlags' => 'i'], ['regexFlags' => ['i']],
            ['valueFrom' => 'home'], ['valueFrom' => null], ['path' => ['a']], ['enabled' => true], [0 => 'x']];
        $leaves = [];
        foreach ($kinds as $kind) {
            foreach ($operators as $operator) {
                foreach ($values as $value) {
                    foreach ($extras as $extra) {
                        $leaves[] = $kind + $operator + $value + $extra;
                        // The kind's key last, as some writers put it.
                        $leaves[] = $operator + $value + $extra + $kind;
                    }
                }
            }
        }
        return $leaves;
    }

    /** @param array<string|int, mixed> $leaf @return list<mixed> */
    private static function forms(array $leaf): array
    {
        $dutch = ['attribute' => 'country', 'operator' => 'equals', 'value' => 'nl'];
        $object = self::toObjects($leaf);
        return [
            $leaf, [$leaf], [$dutch, $leaf, 'segment'], ['not' => [$leaf]], ['or' => [['and' => [$leaf, 'segment']]]],
            $object, [$object], (object) ['not' => [(object) ['or' => [$object]]]],
        ];
    }

    /** @param mixed $value @return mixed Records as objects built in code, lists kept. */
    private static function toObjects($value)
    {
        if (!is_array($value)) return $value;
        $list = $value === [] || array_keys($value) === range(0, count($value) - 1);
        $mapped = array_map([self::class, 'toObjects'], $value);
        return $list ? $mapped : (object) $mapped;
    }

    public function testFindAnswersAsTheWalkWithoutShortcuts(): void
    {
        $reader = static fn(string $path) => Conditions::missingValue();
        $sets = [null, ['input'], ['input', 'other'], ['other', 'input'], ['operator', 'input'], ['input', 'value'],
            ['attribute'], ['variable', 'input'], ['and']];
        $checked = 0;
        foreach (self::leaves() as $leaf) {
            foreach (self::forms($leaf) as $form) {
                foreach ($sets as $names) {
                    $readers = $names === null ? null : array_fill_keys($names, $reader);
                    $expected = self::reference($form, $readers);
                    self::assertSame($expected, Supported::find($form, $readers), json_encode([$form, $names]));
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(50000, $checked);
    }

    public function testConditionsFromJsonAreNormalizedAndCheckedAsInTwoWalks(): void
    {
        $texts = ['{}', '[{}]', '[]', '{"and":{}}', '{"and":[]}', '{"not":[{}]}', '"segment"', '5', 'null', '[null, 1, "*"]',
            '{"0":{"attribute":"a","operator":"equals","value":1}}', '{"and":[],"or":[]}', '{"or":{"attribute":"a"}}',
            '[[{"attribute":"a","operator":"in","value":["x"]}],"s"]', '{"attribute":"a","operator":"equals","value":{"0":1}}'];
        foreach (self::leaves() as $leaf) {
            foreach (self::forms($leaf) as $form) $texts[] = (string) json_encode($form);
        }
        foreach ($texts as $text) {
            $decoded = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            $found = null;
            $fast = Supported::fromJson($decoded, $found);
            $slow = JsonValues::normalizeConditionsValue(json_decode($text, false, 512, JSON_THROW_ON_ERROR), true);
            self::assertSame(serialize($slow), serialize($fast), $text);
            $expected = is_array($slow) || $slow instanceof \stdClass ? Supported::find($slow) : null;
            self::assertSame($expected, $found, $text);
            self::assertSame($expected, self::reference($slow, null), $text);
        }
    }

    /**
     * The unknown check as runtime.md words it, with no shortcut: every object is
     * walked key by key. Lists are walked in one pass, and a key out of order makes
     * the array a record, after checking the items before it.
     *
     * @param mixed $conditions
     * @param array<string|int, callable>|null $readers
     */
    private static function reference($conditions, ?array $readers): ?string
    {
        $object = $conditions instanceof \stdClass;
        if ($object) $conditions = get_object_vars($conditions);
        elseif (!is_array($conditions)) return null;
        if (isset($conditions['attribute'])) return self::referenceLeaf($conditions, self::KEYS['attribute'], null, $readers);
        if (!$object && ($conditions === [] || array_key_exists(0, $conditions))) {
            $index = 0;
            $list = true;
            foreach ($conditions as $position => $item) {
                if ($position !== $index++) {
                    $list = false;
                    break;
                }
                $found = self::reference($item, $readers);
                if ($found !== null) return $found;
            }
            if ($list) return null;
        }
        foreach ($readers ?? [] as $name => $_) {
            if (array_key_exists($name, $conditions)) {
                return self::referenceLeaf($conditions, ['operator', 'value', 'valueFrom', 'regexFlags'], (string) $name, $readers);
            }
        }
        foreach (['and', 'or', 'not'] as $group) {
            if (!array_key_exists($group, $conditions)) continue;
            foreach (self::keysOf($conditions) as $key) if ($key !== $group) return 'key '.$key;
            return self::reference($conditions[$group], $readers);
        }
        foreach (['variable', 'feature', 'attribute'] as $kind) {
            if (array_key_exists($kind, $conditions)) return self::referenceLeaf($conditions, self::KEYS[$kind], null, $readers);
        }
        return 'comparison '.implode(',', self::keysOf($conditions));
    }

    /**
     * @param array<string|int, mixed> $leaf
     * @param list<string> $known
     * @param array<string|int, callable>|null $readers
     */
    private static function referenceLeaf(array $leaf, array $known, ?string $own, ?array $readers): ?string
    {
        foreach (self::keysOf($leaf) as $key) {
            if (!in_array($key, $known, true) && $key !== $own) return 'key '.$key;
        }
        $operator = $leaf['operator'] ?? null;
        if (is_string($operator) && !in_array($operator, self::OPERATORS, true)) return 'operator '.$operator;
        if (!array_key_exists('valueFrom', $leaf)) return null;
        $from = $leaf['valueFrom'];
        if ($from instanceof \stdClass) $from = get_object_vars($from);
        if (!is_array($from)) return 'valueFrom ';
        $source = null;
        foreach (['feature', 'attribute', 'variable'] as $kind) {
            if (array_key_exists($kind, $from)) {
                $source = $kind;
                break;
            }
        }
        if ($source === null) {
            foreach ($readers ?? [] as $name => $_) {
                if (array_key_exists($name, $from)) {
                    $source = (string) $name;
                    break;
                }
            }
        }
        $known = $source !== null && is_string($from[$source]);
        foreach ($from as $key => $_) {
            if ($key !== $source && !in_array($key, self::SOURCES[$source] ?? [], true)) $known = false;
        }
        if ($source === 'feature' && !is_string($from['variable'] ?? null)) $known = false;
        return $known ? null : 'valueFrom '.implode(',', self::keysOf($from));
    }

    /**
     * A record's keys in order of code points, as every SDK words a construct.
     *
     * @param array<int|string, mixed> $record
     * @return array<int, string>
     */
    private static function keysOf(array $record): array
    {
        $keys = array_map('strval', array_keys($record));
        sort($keys, SORT_STRING);
        return $keys;
    }
}
