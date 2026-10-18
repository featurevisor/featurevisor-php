<?php

namespace FeaturevisorCLI;

require_once __DIR__.'/Segments.php';

use Featurevisor\CompareVersions;
use Featurevisor\Conditions;
use RuntimeException;
use Throwable;

final class CheckPreflightError extends RuntimeException
{
    public string $expected;
    public array $path;

    public function __construct(Throwable $cause, string $expected, array $path)
    {
        parent::__construct($cause->getMessage(), 0, $cause);
        $this->expected = $expected;
        $this->path = $path;
    }
}

final class TestChecks
{
    private const VALUELESS = ['exists', 'notExists', 'isNull', 'notNull', 'empty', 'notEmpty'];
    private const OPERATORS = [
        'exists', 'notExists', 'isNull', 'notNull', 'empty', 'notEmpty', 'equals', 'notEquals',
        'greaterThan', 'greaterThanOrEquals', 'lessThan', 'lessThanOrEquals',
        'contains', 'notContains', 'startsWith', 'endsWith', 'matches', 'notMatches',
        'semverEquals', 'semverNotEquals', 'semverGreaterThan',
        'semverGreaterThanOrEquals', 'semverLessThan', 'semverLessThanOrEquals',
        'before', 'after', 'in', 'notIn', 'includes', 'notIncludes', 'includesAny', 'notIncludesAny',
    ];
    private const UNSAFE_PATH_PARTS = ['__proto__', 'prototype', 'constructor'];
    private const MAX_SAFE_INTEGER = 9007199254740991;
    private static ?object $missing = null;

    /** @return list<string> */
    public static function evaluate($evaluator, $datafile, $checks, ?string $ownerVariable, array &$diagnostics, string $prefix = 'checks', array $segments = [], array $context = []): array
    {
        return self::evaluateResult($evaluator, $datafile, $checks, $ownerVariable, $diagnostics, $prefix, null, $segments, $context)['failures'];
    }

    /** @return array{passed:bool,error:bool,failures:list<string>,errors:list<array<string,mixed>>} */
    public static function evaluateResult($evaluator, $datafile, $checks, ?string $ownerVariable, array &$diagnostics, string $prefix = 'checks', ?array $authoredBase = null, array $segments = [], array $context = []): array
    {
        $authoredBase = $authoredBase ?? self::authoredPrefix($prefix);
        if (!is_array($checks) || count($checks) === 0 || !self::isList($checks)) {
            $failures = ["$prefix: checks must be a nonempty array"];
            return [
                'passed' => false,
                'error' => true,
                'failures' => $failures,
                'errors' => [[
                    'type' => 'check',
                    'message' => $failures[0],
                    'path' => $authoredBase,
                    'expected' => 'valid checks',
                    'actual' => $checks,
                    'details' => ['evaluated' => []],
                ]],
            ];
        }
        $decoded = is_string($datafile) ? json_decode($datafile, true, 512, JSON_THROW_ON_ERROR) : $datafile;
        $validationErrors = [];
        try {
            self::validateSiblingKeys(array_values($checks), $prefix);
        } catch (Throwable $error) {
            $validationErrors[] = $error->getMessage();
        }
        foreach (array_values($checks) as $index => $check) {
            $path = "{$prefix}[$index]";
            try {
                self::validateNode($check, $ownerVariable, $path);
            } catch (Throwable $error) {
                $message = $error->getMessage();
                $validationErrors[] = strpos($message, $path) === 0 ? $message : "$path: $message";
            }
        }
        if (count($validationErrors) > 0) {
            return [
                'passed' => false,
                'error' => true,
                'failures' => $validationErrors,
                'errors' => array_map(static fn(string $message): array => [
                    'type' => 'check',
                    'message' => $message,
                    'path' => $authoredBase,
                    'expected' => 'valid checks',
                    'actual' => $checks,
                    'details' => ['evaluated' => []],
                ], $validationErrors),
            ];
        }
        try {
            foreach (array_values($checks) as $index => $check) {
                self::preflightNode($check, $decoded, $ownerVariable, $segments, "{$prefix}[$index]");
            }
        } catch (Throwable $error) {
            return [
                'passed' => false,
                'error' => true,
                'failures' => [$error->getMessage()],
                'errors' => [[
                    'type' => 'check',
                    'message' => $error->getMessage(),
                    'path' => $authoredBase,
                    'expected' => 'valid references',
                    'actual' => $checks,
                    'details' => ['evaluated' => []],
                ]],
            ];
        }
        $errors = [];
        $errorObjects = [];
        $hasError = false;
        foreach (array_values($checks) as $index => $check) {
            $path = "{$prefix}[$index]";
            $authoredPath = array_merge($authoredBase, [$index]);
            $evaluated = [];
            $details = [
                'checkIndex' => $index,
            ];
            if (array_key_exists('key', $check)) $details['checkKey'] = $check['key'];
            if (array_key_exists('description', $check)) $details['checkDescription'] = $check['description'];
            try {
                [$matched, $detail] = self::evaluateNode($check, $evaluator, $decoded, $ownerVariable, $diagnostics, $path, $authoredPath, $evaluated, $segments, $context);
                if (!$matched) {
                    $errors[] = $detail;
                    $details['evaluated'] = $evaluated;
                    $errorObjects[] = [
                        'type' => 'check',
                        'message' => $detail,
                        'path' => $authoredPath,
                        'expected' => true,
                        'actual' => false,
                        'details' => $details,
                    ];
                }
            } catch (Throwable $error) {
                $hasError = true;
                $message = $error->getMessage();
                $message = strpos($message, $path) === 0 ? $message : "$path: $message";
                $errors[] = $message;
                $details['evaluated'] = $evaluated;
                $errorObjects[] = [
                    'type' => 'check',
                    'message' => $message,
                    'path' => $authoredPath,
                    'expected' => 'successful comparison',
                    'actual' => $error->getMessage(),
                    'details' => $details,
                ];
            }
        }
        return ['passed' => count($errors) === 0, 'error' => $hasError, 'failures' => $errors, 'errors' => $errorObjects];
    }

    public static function preflight($datafile, $checks, ?string $ownerVariable, array $segments = [], array $pathBase = ['checks']): void
    {
        try {
            if (!is_array($checks) || count($checks) === 0 || !self::isList($checks)) {
                throw new RuntimeException('checks must be a nonempty array');
            }
            self::validateSiblingKeys(array_values($checks), 'checks');
        } catch (Throwable $error) {
            throw new CheckPreflightError($error, 'valid checks', $pathBase);
        }
        foreach (array_values($checks) as $index => $check) {
            try {
                self::validateNode($check, $ownerVariable, "checks[$index]");
            } catch (Throwable $error) {
                throw new CheckPreflightError($error, 'valid checks', array_merge($pathBase, [$index]));
            }
        }
        $decoded = is_string($datafile) ? json_decode($datafile, true, 512, JSON_THROW_ON_ERROR) : $datafile;
        foreach (array_values($checks) as $index => $check) {
            try {
                self::preflightNode($check, $decoded, $ownerVariable, $segments, "checks[$index]");
            } catch (Throwable $error) {
                throw new CheckPreflightError($error, 'valid references', array_merge($pathBase, [$index]));
            }
        }
    }

    private static function authoredPrefix(string $prefix): array
    {
        if (preg_match('/^children\[(\d+)\]\.checks$/', $prefix, $matches)) {
            return ['children', (int) $matches[1], 'checks'];
        }
        return [$prefix];
    }

    /** @param list<mixed> $nodes */
    private static function validateSiblingKeys(array $nodes, string $path): void
    {
        $seen = [];
        foreach ($nodes as $index => $node) {
            if (!is_array($node) || !array_key_exists('key', $node)) continue;
            $key = $node['key'];
            if (!is_string($key) || $key === '') throw new RuntimeException("{$path}[$index].key: key must be a nonempty string");
            if (array_key_exists($key, $seen)) {
                throw new RuntimeException("{$path}[$index].key: duplicate sibling key \"$key\", first used at {$path}[{$seen[$key]}]");
            }
            $seen[$key] = $index;
        }
    }

    private static function missing(): object
    {
        if (self::$missing === null) self::$missing = new \stdClass();
        return self::$missing;
    }

    private static function validateNode($node, ?string $ownerVariable, string $path): void
    {
        if (!is_array($node)) throw new RuntimeException("$path: check must be an object");
        if (array_key_exists('key', $node) && (!is_string($node['key']) || $node['key'] === '')) {
            throw new RuntimeException("$path.key: key must be a nonempty string");
        }
        if (array_key_exists('description', $node) && !is_string($node['description'])) {
            throw new RuntimeException("$path.description: description must be a string");
        }
        if (self::isSegmentCheck($node)) {
            self::validateSegmentCheck($node, $path);
            return;
        }
        $groups = array_values(array_filter(['and', 'or', 'not'], static fn($key) => array_key_exists($key, $node)));
        if (count($groups) > 0) {
            $allowed = [$groups[0], 'key', 'description'];
            if (count($groups) !== 1 || count(array_diff(array_keys($node), $allowed)) > 0) {
                throw new RuntimeException("$path: group must contain exactly one of and, or or not plus optional key and description");
            }
            $group = $groups[0];
            $children = $node[$group];
            if (!is_array($children) || count($children) === 0 || !self::isList($children)) throw new RuntimeException("$path.$group: group must be a nonempty array");
            self::validateSiblingKeys(array_values($children), "$path.$group");
            foreach (array_values($children) as $index => $child) self::validateNode($child, $ownerVariable, "{$path}.{$group}[$index]");
            return;
        }
        if (self::isFeatureCheck($node)) {
            self::validateFeatureCheck($node, $path);
            return;
        }
        $operator = $node['operator'] ?? null;
        $allowed = ['variable', 'feature', 'path', 'operator', 'value', 'compareTo', 'regexFlags', 'key', 'description'];
        $unknown = current(array_values(array_diff(array_keys($node), $allowed)));
        if ($unknown !== false) throw new RuntimeException("$path: unknown check property \"$unknown\"");
        if (!is_string($operator) || !in_array($operator, self::OPERATORS, true)) throw new RuntimeException("$path: unknown check operator ".self::json($operator));
        self::validateReference($node, $ownerVariable, $path);
        $supplied = (array_key_exists('value', $node) ? 1 : 0) + (array_key_exists('compareTo', $node) ? 1 : 0);
        if (in_array($operator, self::VALUELESS, true)) {
            if ($supplied !== 0) throw new RuntimeException("$path: operator \"$operator\" accepts neither value nor compareTo");
        } elseif ($supplied !== 1) {
            throw new RuntimeException("$path: exactly one of value or compareTo is required");
        }
        if (array_key_exists('regexFlags', $node)) {
            if (!in_array($operator, ['matches', 'notMatches'], true)) throw new RuntimeException("$path: regexFlags are only allowed with matches or notMatches");
            self::regexFlags($node['regexFlags'], false);
        }
        if (array_key_exists('compareTo', $node)) {
            $other = $node['compareTo'];
            if (!is_array($other)) throw new RuntimeException("$path.compareTo: reference must be an object");
            $unknown = current(array_values(array_diff(array_keys($other), ['variable', 'feature', 'path'])));
            if ($unknown !== false) throw new RuntimeException("$path.compareTo: unknown reference property \"$unknown\"");
            self::validateReference($other, $ownerVariable, "$path.compareTo");
        } elseif (array_key_exists('value', $node)) {
            self::validateLiteral($operator, $node['value'], $node['regexFlags'] ?? null, $path);
        }
    }

    private static function isFeatureCheck(array $node): bool
    {
        return array_key_exists('enabled', $node)
            || array_key_exists('variation', $node)
            || (array_key_exists('feature', $node) && !array_key_exists('variable', $node) && !array_key_exists('operator', $node));
    }

    private static function isSegmentCheck(array $node): bool
    {
        return array_key_exists('segment', $node) || array_key_exists('matches', $node);
    }

    private static function validateSegmentCheck(array $node, string $path): void
    {
        $unknown = current(array_values(array_diff(array_keys($node), ['segment', 'matches', 'key', 'description'])));
        if ($unknown !== false) throw new RuntimeException("$path: segment check cannot contain property \"$unknown\"");
        if (!is_string($node['segment'] ?? null) || $node['segment'] === '') {
            throw new RuntimeException("$path: segment check requires a nonempty segment");
        }
        if (!array_key_exists('matches', $node) || !is_bool($node['matches'])) {
            throw new RuntimeException("$path: segment \"{$node['segment']}\" matches must be a boolean");
        }
    }

    private static function validateFeatureCheck(array $node, string $path): void
    {
        $unknown = current(array_values(array_diff(array_keys($node), ['feature', 'enabled', 'variation', 'key', 'description'])));
        if ($unknown !== false) throw new RuntimeException("$path: feature check cannot contain property \"$unknown\"");
        if (!is_string($node['feature'] ?? null) || $node['feature'] === '') throw new RuntimeException("$path: feature must be a nonempty string");
        if (!array_key_exists('enabled', $node) && !array_key_exists('variation', $node)) {
            throw new RuntimeException("$path: feature check requires enabled or variation");
        }
        if (array_key_exists('enabled', $node) && !is_bool($node['enabled'])) throw new RuntimeException("$path: enabled must be a boolean");
        if (array_key_exists('variation', $node) && !is_string($node['variation']) && $node['variation'] !== null) {
            throw new RuntimeException("$path: variation must be a string or null");
        }
    }

    private static function validateReference(array $reference, ?string $ownerVariable, string $path): void
    {
        if (array_key_exists('variable', $reference) && (!is_string($reference['variable']) || $reference['variable'] === '')) {
            throw new RuntimeException("$path: variable must be a nonempty string");
        }
        if (array_key_exists('feature', $reference) && (!is_string($reference['feature']) || $reference['feature'] === '')) {
            throw new RuntimeException("$path: feature must be a nonempty string");
        }
        if (array_key_exists('feature', $reference) && !array_key_exists('variable', $reference)) {
            throw new RuntimeException("$path: a feature reference requires an explicit variable");
        }
        if (!array_key_exists('variable', $reference) && $ownerVariable === null) {
            throw new RuntimeException("$path: variable reference requires an explicit variable");
        }
        if (array_key_exists('path', $reference) && $reference['path'] === null) {
            throw new RuntimeException("$path: path must not be null");
        }
        self::pathParts($reference['path'] ?? null);
    }

    private static function validateReferenceMembership(array $reference, array $datafile, ?string $ownerVariable, string $path): void
    {
        $variable = $reference['variable'] ?? $ownerVariable;
        $feature = $reference['feature'] ?? null;
        if ($feature !== null) {
            $definition = $datafile['features'][$feature] ?? null;
            if (!is_array($definition)) throw new RuntimeException("$path: feature \"$feature\" is absent from the selected datafile");
            if (!array_key_exists($variable, $definition['variablesSchema'] ?? [])) {
                throw new RuntimeException("$path: variable \"$variable\" is absent from feature \"$feature\" in the selected datafile");
            }
        } elseif (!array_key_exists($variable, $datafile['variables'] ?? [])) {
            throw new RuntimeException("$path: global variable \"$variable\" is absent from the selected datafile");
        }
    }

    private static function preflightNode(array $node, array $datafile, ?string $ownerVariable, array $segments, string $path): void
    {
        if (self::isSegmentCheck($node)) {
            $definition = $segments[$node['segment']] ?? null;
            if (!is_array($definition) || !array_key_exists('conditions', $definition)) {
                throw new RuntimeException("$path: segment \"{$node['segment']}\" definition is missing from the normalized test spec");
            }
            Segments::preflight($node['segment'], $datafile, $segments);
            return;
        }
        foreach (['and', 'or', 'not'] as $group) {
            if (!array_key_exists($group, $node)) continue;
            foreach (array_values($node[$group]) as $index => $child) {
                self::preflightNode($child, $datafile, $ownerVariable, $segments, "{$path}.{$group}[$index]");
            }
            return;
        }
        if (self::isFeatureCheck($node)) {
            if (!is_array($datafile['features'][$node['feature']] ?? null)) {
                throw new RuntimeException("$path: feature \"{$node['feature']}\" is absent from the selected datafile");
            }
            return;
        }
        self::validateReferenceMembership($node, $datafile, $ownerVariable, $path);
        if (array_key_exists('compareTo', $node)) {
            self::validateReferenceMembership($node['compareTo'], $datafile, $ownerVariable, "$path.compareTo");
        }
    }

    private static function validateLiteral(string $operator, $value, $regexFlags, string $path): void
    {
        if (in_array($operator, ['equals', 'notEquals'], true)) {
            if (!self::primitive($value)) throw new RuntimeException("$path: operator \"$operator\" requires a scalar literal");
            return;
        }
        if (in_array($operator, ['greaterThan', 'greaterThanOrEquals', 'lessThan', 'lessThanOrEquals'], true)) {
            if (!self::finiteNumber($value)) throw new RuntimeException("$path: operator \"$operator\" requires a numeric literal");
            return;
        }
        if (in_array($operator, ['contains', 'notContains', 'startsWith', 'endsWith'], true)) {
            if (!is_string($value)) throw new RuntimeException("$path: operator \"$operator\" requires a string literal");
            return;
        }
        if (in_array($operator, ['matches', 'notMatches'], true)) {
            if (!is_string($value)) throw new RuntimeException("$path: operator \"$operator\" requires a string literal");
            self::regex($value, $regexFlags);
            return;
        }
        if (strpos($operator, 'semver') === 0) {
            if (!is_string($value)) throw new RuntimeException("$path: operator \"$operator\" requires a string literal");
            CompareVersions::compare($value, $value);
            return;
        }
        if ($operator === 'before' || $operator === 'after') {
            self::date($value);
            return;
        }
        if ($operator === 'in' || $operator === 'notIn') {
            if (!is_array($value) || !self::isList($value) || count(array_filter($value, static fn($item) => !self::membershipPrimitive($item))) > 0) {
                throw new RuntimeException("$path: operator \"$operator\" requires a scalar array literal");
            }
            return;
        }
        if ($operator === 'includesAny' || $operator === 'notIncludesAny') {
            if (!is_array($value) || !self::isList($value)) throw new RuntimeException("$path: operator \"$operator\" requires a primitive array literal");
            foreach ($value as $candidate) {
                if (!self::primitive($candidate)) throw new RuntimeException("$path: operator \"$operator\" requires a primitive array literal");
            }
            return;
        }
        if ($operator === 'includes' || $operator === 'notIncludes') {
            if (!self::membershipPrimitive($value)) throw new RuntimeException("$path: operator \"$operator\" requires a scalar literal");
        }
    }

    /** @param list<array<string,mixed>> $evaluated @return array{bool,string} */
    private static function evaluateNode(array $node, $evaluator, array $datafile, ?string $ownerVariable, array &$diagnostics, string $path, array $authoredPath, array &$evaluated, array $segments, array $context): array
    {
        $labelledPath = self::checkLabel($path, $node);
        foreach (['and', 'or', 'not'] as $group) {
            if (!array_key_exists($group, $node)) continue;
            $evidence = [];
            if ($group === 'and' || $group === 'not') {
                foreach (array_values($node[$group]) as $index => $child) {
                    [$matched, $detail] = self::evaluateNode($child, $evaluator, $datafile, $ownerVariable, $diagnostics, "{$path}.{$group}[$index]", array_merge($authoredPath, [$group, $index]), $evaluated, $segments, $context);
                    $evidence[] = $detail;
                    if (!$matched) return [$group === 'not', "$labelledPath: $detail"];
                }
                return [$group !== 'not', $labelledPath.': '.($evidence[count($evidence) - 1] ?? 'group did not match')];
            }
            foreach (array_values($node[$group]) as $index => $child) {
                [$matched, $detail] = self::evaluateNode($child, $evaluator, $datafile, $ownerVariable, $diagnostics, "{$path}.{$group}[$index]", array_merge($authoredPath, [$group, $index]), $evaluated, $segments, $context);
                $evidence[] = $detail;
                if ($matched) return [true, $detail];
            }
            return [false, $labelledPath.': '.implode('; ', $evidence)];
        }
        if (self::isSegmentCheck($node)) {
            return self::evaluateSegmentCheck($node, $evaluator, $datafile, $diagnostics, $segments, $context, $labelledPath, $authoredPath, $evaluated);
        }
        if (self::isFeatureCheck($node)) {
            return self::evaluateFeatureCheck($node, $evaluator, $datafile, $diagnostics, $labelledPath, $authoredPath, $evaluated);
        }
        $leftReference = array_intersect_key($node, array_flip(['variable', 'feature', 'path']));
        if (!array_key_exists('variable', $leftReference) && $ownerVariable !== null) $leftReference['variable'] = $ownerVariable;
        $traceIndex = count($evaluated);
        $trace = [
            'path' => $authoredPath,
            'reference' => $leftReference,
            'operator' => $node['operator'],
            'actual' => '<unresolved>',
            'expected' => array_key_exists('value', $node) ? $node['value'] : ['$type' => 'missing'],
        ];
        if (!array_key_exists('value', $node) && !array_key_exists('compareTo', $node)) $trace['expectedMissing'] = true;
        if (array_key_exists('key', $node)) $trace['key'] = $node['key'];
        if (array_key_exists('description', $node)) $trace['description'] = $node['description'];
        if (array_key_exists('compareTo', $node)) {
            $trace['compareTo'] = $node['compareTo'];
            if (!array_key_exists('variable', $trace['compareTo']) && $ownerVariable !== null) $trace['compareTo']['variable'] = $ownerVariable;
        }
        $evaluated[] = $trace;
        try {
            $left = self::resolve($evaluator, $datafile, $leftReference, $ownerVariable, $diagnostics);
            $evaluated[$traceIndex]['actual'] = self::reportValue($left);
            if ($left === self::missing()) $evaluated[$traceIndex]['actualMissing'] = true;
        } catch (Throwable $error) {
            throw new RuntimeException("$path.left(".self::referenceLabel($leftReference, $ownerVariable).'): '.$error->getMessage(), 0, $error);
        }
        if (array_key_exists('compareTo', $node)) {
            $rightReference = $node['compareTo'];
            try {
                $right = self::resolve($evaluator, $datafile, $rightReference, $ownerVariable, $diagnostics);
                $evaluated[$traceIndex]['expected'] = self::reportValue($right);
                if ($right === self::missing()) $evaluated[$traceIndex]['expectedMissing'] = true;
            } catch (Throwable $error) {
                throw new RuntimeException("$path.compareTo(".self::referenceLabel($rightReference, $ownerVariable).'): '.$error->getMessage(), 0, $error);
            }
            $rightLabel = self::referenceLabel($rightReference, $ownerVariable);
        } else {
            $right = array_key_exists('value', $node) ? $node['value'] : self::missing();
            $rightLabel = 'literal';
        }
        $matched = self::compare($node['operator'], $left, $right, $node['regexFlags'] ?? null);
        return [$matched, "$labelledPath: ".self::referenceLabel($leftReference, $ownerVariable)." {$node['operator']} $rightLabel failed (left=".self::json($left).", right=".self::json($right).')'];
    }

    private static function checkLabel(string $path, array $node): string
    {
        $metadata = [];
        if (array_key_exists('key', $node)) $metadata[] = 'key='.self::json($node['key']);
        if (array_key_exists('description', $node)) $metadata[] = 'description='.self::json($node['description']);
        return count($metadata) > 0 ? $path.' ['.implode(', ', $metadata).']' : $path;
    }

    /** @param list<array<string,mixed>> $evaluated @return array{bool,string} */
    private static function evaluateSegmentCheck(array $node, $evaluator, array $datafile, array &$diagnostics, array $segments, array $context, string $path, array $authoredPath, array &$evaluated): array
    {
        $segment = $node['segment'];
        $definition = $segments[$segment] ?? null;
        if (!is_array($definition) || !array_key_exists('conditions', $definition)) {
            throw new RuntimeException("segment \"$segment\" definition is missing from the normalized test spec");
        }
        $diagnosticStart = count($diagnostics);
        $helper = $datafile['_segmentTestKeys'][$segment] ?? null;
        if ($helper === null) throw new RuntimeException('segment evaluations were not prepared');
        $evaluation = $evaluator->evaluateFlag($helper);
        if (($evaluation['reason'] ?? null) === 'error') throw new RuntimeException('segment evaluation failed');
        foreach (array_slice($diagnostics, $diagnosticStart) as $diagnostic) if (($diagnostic['level'] ?? null) === 'error') throw new RuntimeException($diagnostic['message'] ?? 'segment evaluation failed');
        $actual = ($evaluation['enabled'] ?? false) === true;
        $trace = [
            'path' => $authoredPath,
            'reference' => ['segment' => $segment],
            'property' => 'matches',
            'operator' => 'equals',
            'expected' => $node['matches'],
            'actual' => $actual,
        ];
        if (array_key_exists('key', $node)) $trace['key'] = $node['key'];
        if (array_key_exists('description', $node)) $trace['description'] = $node['description'];
        $evaluated[] = $trace;
        return [$actual === $node['matches'], "$path: segment \"$segment\" expected matches=".self::json($node['matches']).', actual matches='.self::json($actual)];
    }

    /** @param list<array<string,mixed>> $evaluated @return array{bool,string} */
    private static function evaluateFeatureCheck(array $node, $evaluator, array $datafile, array &$diagnostics, string $path, array $authoredPath, array &$evaluated): array
    {
        $feature = $node['feature'];
        if (!is_array($datafile['features'][$feature] ?? null)) {
            throw new RuntimeException("feature \"$feature\" is absent from the selected datafile");
        }
        $expected = [];
        $actual = [];
        if (array_key_exists('enabled', $node)) {
            $expected['enabled'] = $node['enabled'];
            $traceIndex = count($evaluated);
            $evaluated[] = self::featureTrace($node, $authoredPath, 'enabled');
            $actual['enabled'] = self::featureGetter($evaluator, $feature, 'enabled', $diagnostics);
            $evaluated[$traceIndex]['actual'] = $actual['enabled'];
        }
        if (array_key_exists('variation', $node)) {
            $expected['variation'] = $node['variation'];
            $traceIndex = count($evaluated);
            $evaluated[] = self::featureTrace($node, $authoredPath, 'variation');
            $actual['variation'] = self::featureGetter($evaluator, $feature, 'variation', $diagnostics);
            $evaluated[$traceIndex]['actual'] = $actual['variation'];
        }
        $matched = true;
        $details = [];
        foreach ($expected as $key => $value) {
            $matched = $matched && self::strictEqual($actual[$key], $value);
            $details[] = 'expected '.$key.'='.self::json($value).', actual '.$key.'='.self::json($actual[$key]);
        }
        return [$matched, "$path: feature \"$feature\" expectations failed (".implode(', ', $details).')'];
    }

    /** @return array<string,mixed> */
    private static function featureTrace(array $node, array $path, string $property): array
    {
        $trace = [
            'path' => $path,
            'reference' => ['feature' => $node['feature']],
            'property' => $property,
            'operator' => 'equals',
            'actual' => '<unresolved>',
            'expected' => $node[$property],
        ];
        if (array_key_exists('key', $node)) $trace['key'] = $node['key'];
        if (array_key_exists('description', $node)) $trace['description'] = $node['description'];
        return $trace;
    }

    /** @return mixed */
    private static function reportValue($value)
    {
        return $value === self::missing() ? ['$type' => 'missing'] : $value;
    }

    private static function featureGetter($evaluator, string $feature, string $getter, array &$diagnostics)
    {
        $diagnosticStart = count($diagnostics);
        try {
            $value = $getter === 'enabled' ? $evaluator->isEnabled($feature, []) : $evaluator->getVariation($feature, []);
        } catch (Throwable $error) {
            throw new RuntimeException("feature \"$feature\" $getter getter failed: ".$error->getMessage(), 0, $error);
        }
        foreach (array_slice($diagnostics, $diagnosticStart) as $diagnostic) {
            if (($diagnostic['level'] ?? null) === 'error') {
                throw new RuntimeException("feature \"$feature\" $getter getter reported ".($diagnostic['code'] ?? 'an error').': '.($diagnostic['message'] ?? 'evaluation failed'));
            }
        }
        return $value;
    }

    private static function resolve($evaluator, array $datafile, array $reference, ?string $ownerVariable, array &$diagnostics)
    {
        $variable = $reference['variable'] ?? $ownerVariable;
        $feature = $reference['feature'] ?? null;
        if (!is_string($variable) || $variable === '') throw new RuntimeException('variable reference requires a nonempty variable');
        if ($feature !== null) {
            if (!is_string($feature) || $feature === '') throw new RuntimeException('feature reference requires a nonempty feature');
            $definition = $datafile['features'][$feature] ?? null;
            if (!is_array($definition)) throw new RuntimeException("feature \"$feature\" is absent from the selected datafile");
            if (!array_key_exists($variable, $definition['variablesSchema'] ?? [])) throw new RuntimeException("variable \"$variable\" is absent from feature \"$feature\" in the selected datafile");
        } elseif (!array_key_exists($variable, $datafile['variables'] ?? [])) {
            throw new RuntimeException("global variable \"$variable\" is absent from the selected datafile");
        }
        $diagnosticStart = count($diagnostics);
        try {
            $options = ['__featurevisorPreserveJsonObjects' => true];
            $value = $feature !== null ? $evaluator->getVariable($feature, $variable, [], $options) : $evaluator->getVariable($variable, [], $options);
        } catch (Throwable $error) {
            throw new RuntimeException('variable getter failed: '.$error->getMessage(), 0, $error);
        }
        foreach (array_slice($diagnostics, $diagnosticStart) as $diagnostic) {
            if (($diagnostic['level'] ?? null) === 'error') {
                throw new RuntimeException('variable getter reported '.($diagnostic['code'] ?? 'an error').': '.($diagnostic['message'] ?? 'evaluation failed'));
            }
        }
        return self::atPath($value, self::pathParts($reference['path'] ?? null));
    }

    /** @return list<int|string> */
    private static function pathParts($path): array
    {
        if ($path === null) return [];
        if (is_string($path)) {
            $parts = explode('.', $path);
            if (in_array('', $parts, true)) throw new RuntimeException('path must not contain empty dot components');
            foreach ($parts as $index => $part) {
                if (preg_match('/^(0|[1-9]\d*)$/', $part)) {
                    if (strlen($part) > 16 || (strlen($part) === 16 && strcmp($part, (string) self::MAX_SAFE_INTEGER) > 0)) {
                        throw new RuntimeException('path indices must be safe nonnegative integers');
                    }
                    $parts[$index] = (int) $part;
                }
            }
        } elseif (is_array($path)) {
            $parts = array_values($path);
        } else {
            throw new RuntimeException('path must be a dot separated string or an array');
        }
        foreach ($parts as $part) {
            if ((!is_string($part) && !is_int($part)) || (is_int($part) && ($part < 0 || $part > self::MAX_SAFE_INTEGER))) throw new RuntimeException('path entries must be string keys or safe nonnegative integer indices');
            if (is_string($part) && in_array($part, self::UNSAFE_PATH_PARTS, true)) throw new RuntimeException("unsafe path segment \"$part\" is not allowed");
            if ($part === '*') throw new RuntimeException('wildcards are not allowed in paths');
        }
        return $parts;
    }

    private static function atPath($value, array $parts)
    {
        $current = $value;
        foreach ($parts as $part) {
            if ($current instanceof \stdClass) {
                if (!is_string($part) || !property_exists($current, $part)) return self::missing();
                $current = $current->{$part};
                continue;
            }
            if (is_int($part)) {
                if (!is_array($current) || !self::isList($current) || !array_key_exists($part, $current)) return self::missing();
            } elseif (is_array($current) && self::isList($current)) {
                if ($part === 'length') {
                    $current = count($current);
                    continue;
                }
                if (!preg_match('/^(0|[1-9]\d*)$/', $part) || !array_key_exists((int) $part, $current)) return self::missing();
                $part = (int) $part;
            } elseif (!is_array($current) || !array_key_exists($part, $current)) {
                return self::missing();
            }
            $current = $current[$part];
        }
        return $current;
    }

    private static function primitive($value): bool
    {
        return $value === null || is_string($value) || is_bool($value) || ((is_int($value) || is_float($value)) && is_finite((float) $value));
    }

    private static function membershipPrimitive($value): bool
    {
        return $value === null || is_string($value) || self::finiteNumber($value);
    }

    private static function finiteNumber($value): bool
    {
        return !is_bool($value) && (is_int($value) || is_float($value)) && is_finite((float) $value);
    }

    private static function strictEqual($left, $right): bool
    {
        if ((is_int($left) || is_float($left)) && (is_int($right) || is_float($right))) return (float) $left === (float) $right;
        return gettype($left) === gettype($right) && $left === $right;
    }

    private static function compare(string $operator, $left, $right, $regexFlags): bool
    {
        if ($operator === 'exists') return $left !== self::missing();
        if ($operator === 'notExists') return $left === self::missing();
        if ($operator === 'isNull') return $left === null;
        if ($operator === 'notNull') return $left !== self::missing() && $left !== null;
        if ($operator === 'empty' || $operator === 'notEmpty') {
            if ($left === self::missing() || $left === null) return false;
            if (is_string($left) || is_array($left)) {
                $size = is_string($left) ? strlen($left) : count($left);
            } elseif ($left instanceof \stdClass) {
                $size = count(get_object_vars($left));
            } else {
                throw new RuntimeException("operator \"$operator\" requires a string, array or object operand");
            }
            return $operator === 'empty' ? $size === 0 : $size > 0;
        }
        if ($left === self::missing() || $right === self::missing()) return false;
        if ($operator === 'equals' || $operator === 'notEquals') {
            if (!self::primitive($left) || !self::primitive($right)) throw new RuntimeException("operator \"$operator\" only supports scalar values");
            $matched = self::strictEqual($left, $right);
            return $operator === 'equals' ? $matched : !$matched;
        }
        if (in_array($operator, ['greaterThan', 'greaterThanOrEquals', 'lessThan', 'lessThanOrEquals'], true)) {
            if ((!is_int($left) && !is_float($left)) || (!is_int($right) && !is_float($right)) || !is_finite((float) $left) || !is_finite((float) $right)) throw new RuntimeException("operator \"$operator\" requires numeric operands");
            return ['greaterThan' => $left > $right, 'greaterThanOrEquals' => $left >= $right, 'lessThan' => $left < $right, 'lessThanOrEquals' => $left <= $right][$operator];
        }
        if (in_array($operator, ['contains', 'notContains', 'startsWith', 'endsWith', 'matches', 'notMatches'], true)) {
            if (!is_string($left) || !is_string($right)) throw new RuntimeException("operator \"$operator\" requires string operands");
            if ($operator === 'contains') return strpos($left, $right) !== false;
            if ($operator === 'notContains') return strpos($left, $right) === false;
            if ($operator === 'startsWith') return strpos($left, $right) === 0;
            if ($operator === 'endsWith') return $right === '' || substr($left, -strlen($right)) === $right;
            $matched = preg_match(self::regex($right, $regexFlags), $left) === 1;
            return $operator === 'matches' ? $matched : !$matched;
        }
        if (strpos($operator, 'semver') === 0) {
            if (!is_string($left) || !is_string($right)) throw new RuntimeException("operator \"$operator\" requires string operands");
            $compared = CompareVersions::compare($left, $right);
            return ['semverEquals' => $compared === 0, 'semverNotEquals' => $compared !== 0, 'semverGreaterThan' => $compared === 1, 'semverGreaterThanOrEquals' => $compared >= 0, 'semverLessThan' => $compared === -1, 'semverLessThanOrEquals' => $compared <= 0][$operator];
        }
        if ($operator === 'before' || $operator === 'after') {
            $leftDate = self::date($left); $rightDate = self::date($right);
            return $operator === 'before' ? $leftDate < $rightDate : $leftDate > $rightDate;
        }
        if ($operator === 'in' || $operator === 'notIn') {
            if (!self::membershipPrimitive($left) || !is_array($right) || !self::isList($right) || count(array_filter($right, static fn($value) => !self::membershipPrimitive($value))) > 0) throw new RuntimeException("operator \"$operator\" requires a scalar left operand and scalar array right operand");
            $matched = count(array_filter($right, static fn($value) => self::strictEqual($left, $value))) > 0;
            return $operator === 'in' ? $matched : !$matched;
        }
        if ($operator === 'includesAny' || $operator === 'notIncludesAny') {
            if (!is_array($left) || !self::isList($left) || !is_array($right) || !self::isList($right)) throw new RuntimeException("operator \"$operator\" requires an array left operand and primitive array right operand");
            foreach ($right as $candidate) {
                if (!self::primitive($candidate)) throw new RuntimeException("operator \"$operator\" requires an array left operand and primitive array right operand");
            }
            foreach ($right as $candidate) {
                foreach ($left as $actual) {
                    if (self::strictEqual($actual, $candidate)) return $operator === 'includesAny';
                }
            }
            return $operator === 'notIncludesAny';
        }
        if ($operator === 'includes' || $operator === 'notIncludes') {
            if (!is_array($left) || !self::isList($left) || !self::membershipPrimitive($right)) throw new RuntimeException("operator \"$operator\" requires an array left operand and scalar right operand");
            $matched = count(array_filter($left, static fn($value) => self::strictEqual($right, $value))) > 0;
            return $operator === 'includes' ? $matched : !$matched;
        }
        throw new RuntimeException("unknown check operator \"$operator\"");
    }

    private static function regex(string $pattern, $flags): string
    {
        $flags = self::regexFlags($flags);
        if (preg_match('/\(\?/', $pattern) || preg_match('/\\\\(?:[1-9]|k<|k\'|g<|g\')/', $pattern) || preg_match('/(?:[?*+]|\{\d+(?:,\d*)?\})\+/', $pattern)) throw new RuntimeException('regular expression uses syntax outside the portable subset');
        $delimiter = '~';
        $expression = $delimiter.str_replace($delimiter, '\\'.$delimiter, $pattern).$delimiter.str_replace('g', '', $flags);
        if (@preg_match($expression, '') === false) throw new RuntimeException('invalid regular expression');
        return $expression;
    }

    private static function regexFlags($flags, bool $allowNull = true): string
    {
        if ($flags === null && $allowNull) $flags = '';
        if (!is_string($flags) || !preg_match('/^[gims]*$/', $flags) || count(array_unique(str_split($flags))) !== strlen($flags)) throw new RuntimeException('regexFlags must contain unique characters from g, i, m and s');
        return $flags;
    }

    private static function date($value): int
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,9}))?(Z|[+-]\d{2}:\d{2})$/', $value, $parts)) {
            throw new RuntimeException('date comparisons require valid portable timestamps');
        }
        $year = (int) $parts[1]; $month = (int) $parts[2]; $day = (int) $parts[3];
        $hour = (int) $parts[4]; $minute = (int) $parts[5]; $second = (int) $parts[6];
        if ($year < 1 || $year > 9999 || !checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            throw new RuntimeException('date comparisons require valid portable timestamps');
        }
        $zone = $parts[8];
        $offset = 0;
        if ($zone !== 'Z') {
            $offsetHour = (int) substr($zone, 1, 2); $offsetMinute = (int) substr($zone, 4, 2);
            if ($offsetHour > 14 || $offsetMinute > 59 || ($offsetHour === 14 && $offsetMinute !== 0)) {
                throw new RuntimeException('date comparisons require valid portable timestamps');
            }
            $offset = $offsetHour * 3600 + $offsetMinute * 60;
            if ($zone[0] === '-') $offset = -$offset;
        }
        $days = self::daysBeforeYear($year) + self::daysBeforeMonth($year, $month) + $day - 1;
        $seconds = $days * 86400 + $hour * 3600 + $minute * 60 + $second - $offset;
        $maximum = (self::daysBeforeYear(10000) * 86400) - 1;
        if ($seconds < 0 || $seconds > $maximum) throw new RuntimeException('date comparisons require valid portable timestamps');
        $fraction = $parts[7] !== '' ? str_pad(substr($parts[7], 0, 3), 3, '0') : '000';
        return $seconds * 1000 + (int) $fraction;
    }

    private static function daysBeforeYear(int $year): int
    {
        $prior = $year - 1;
        return 365 * $prior + intdiv($prior, 4) - intdiv($prior, 100) + intdiv($prior, 400);
    }

    private static function daysBeforeMonth(int $year, int $month): int
    {
        $days = [0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334][$month - 1];
        $leap = $year % 4 === 0 && ($year % 100 !== 0 || $year % 400 === 0);
        return $days + ($leap && $month > 2 ? 1 : 0);
    }

    private static function referenceLabel(array $reference, ?string $ownerVariable): string
    {
        $variable = $reference['variable'] ?? $ownerVariable ?? '<missing variable>';
        $root = isset($reference['feature']) ? $reference['feature'].'.'.$variable : $variable;
        return !array_key_exists('path', $reference) || $reference['path'] === [] ? $root : $root.':'.self::json($reference['path']);
    }

    private static function isList(array $value): bool
    {
        return array_keys($value) === range(0, count($value) - 1) || $value === [];
    }

    private static function json($value): string
    {
        return $value === self::missing() ? '<missing>' : json_encode($value, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
