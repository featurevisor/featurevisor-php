<?php

namespace Featurevisor\Internal;

use Closure;
use Featurevisor\Conditions;

/**
 * A package's conditions, such as a schema mutation's, as Core writes them.
 * Groups, JSON text and leaves only the package knows, such as input, are
 * answered here, and every other leaf by the instance's engine.
 */
final class PackageConditions
{
    private const OWN_LEAVES = ['attribute', 'variable', 'feature'];

    /** @var array<string, callable> */
    private array $readers;
    private Closure $engine;
    private Closure $getRegex;
    /** Parses JSON text, once per text for the datafile when the instance keeps a cache. */
    private ?Closure $parse;

    /** @param array<string, callable> $readers */
    public function __construct(array $readers, Closure $engine, Closure $getRegex, ?Closure $parse = null)
    {
        $this->readers = $readers;
        $this->engine = $engine;
        $this->getRegex = $getRegex;
        $this->parse = $parse;
    }

    /** @param mixed $conditions */
    public function matches($conditions): bool
    {
        if (is_string($conditions)) {
            if ($conditions === '*') return true;
            $text = ltrim($conditions);
            // Conditions written as JSON text, as Core writes them by default. A bare segment key stays a key.
            if ($text !== '' && strpos('{["', $text[0]) !== false) {
                try {
                    $parsed = $this->parse !== null
                        ? ($this->parse)($conditions)
                        : json_decode($text, false, 512, JSON_THROW_ON_ERROR);
                } catch (\JsonException $error) {
                    return false;
                }
                return $this->matches($parsed);
            }
            return ($this->engine)($conditions);
        }
        if (is_array($conditions) && Normalize::isList($conditions)) {
            if ($conditions === []) return false;
            foreach ($conditions as $child) if (!$this->matches($child)) return false;
            return true;
        }
        if (!is_array($conditions) && !$conditions instanceof \stdClass) return false;

        $leaf = $conditions instanceof \stdClass ? get_object_vars($conditions) : $conditions;
        foreach (self::OWN_LEAVES as $name) {
            if (array_key_exists($name, $leaf)) return ($this->engine)(JsonValues::normalizeConditionsValue($conditions));
        }
        // A leaf only a package knows, such as input, is read through the package's reader.
        foreach ($leaf as $name => $_) {
            if (isset($this->readers[$name])) return $this->readerLeafMatches($leaf, (string) $name);
        }
        foreach (['and', 'or', 'not'] as $group) {
            if (!array_key_exists($group, $leaf)) continue;
            $children = $leaf[$group];
            if (!is_array($children) || $children === [] || !Normalize::isList($children)) return false;
            if ($group === 'or') {
                foreach ($children as $child) if ($this->matches($child)) return true;
                return false;
            }
            $result = true;
            foreach ($children as $child) {
                if (!$this->matches($child)) {
                    $result = false;
                    break;
                }
            }
            return $group === 'not' ? !$result : $result;
        }
        return false;
    }

    /** @param array<string|int, mixed> $leaf */
    private function readerLeafMatches(array $leaf, string $kind): bool
    {
        $operator = $leaf['operator'] ?? null;
        if (!is_string($operator)) return false;

        // value is always a value. valueFrom reads the other side, such as another input.
        $missing = Conditions::missingValue();
        $compared = array_key_exists('value', $leaf) ? $leaf['value'] : $missing;
        if (array_key_exists('valueFrom', $leaf)) {
            $source = $leaf['valueFrom'];
            $source = $source instanceof \stdClass ? get_object_vars($source) : $source;
            $other = null;
            if (is_array($source)) {
                foreach ($source as $name => $_) {
                    if (isset($this->readers[$name])) {
                        $other = (string) $name;
                        break;
                    }
                }
            }
            // A source no reader answers matches nothing, and a pattern read from a value is one nobody reviewed, so it never runs.
            if ($other === null || str_ends_with($operator, 'atches')) return false;
            $compared = ($this->readers[$other])(self::path($source[$other]));
        }
        $read = ($this->readers[$kind])(self::path($leaf[$kind]));
        if ($compared === $missing) {
            // Without a value to compare, JavaScript compares with undefined, which only an absent read equals.
            if ($operator === 'equals') return $read === $missing;
            if ($operator === 'notEquals') return $read !== $missing;
            $compared = null;
        }
        $condition = ['operator' => $operator, 'value' => $compared];
        if (is_string($leaf['regexFlags'] ?? null)) $condition['regexFlags'] = $leaf['regexFlags'];
        return Conditions::valueIsMatched($read === $missing ? null : $read, $condition, $this->getRegex, $read !== $missing);
    }

    /** @param mixed $path */
    private static function path($path): string
    {
        return is_scalar($path) ? (string) $path : '';
    }
}
