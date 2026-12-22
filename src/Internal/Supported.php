<?php

namespace Featurevisor\Internal;

/**
 * Conditions this SDK can read. A comparison of a kind, with an operator, or
 * with a key it does not know was written for a newer release. Matching it
 * anyway would answer without that part, and `not` around such an answer would
 * match everyone, so its whole conditions block does not match instead, as
 * conditions that fail to parse do.
 *
 * Only shapes a newer release could write count. Segment keys, `*` and values
 * that are not objects keep the answers they have always had.
 */
final class Supported
{
    /** Every operator the condition engine compares. */
    private const OPERATORS = [
        'equals' => true, 'notEquals' => true, 'exists' => true, 'notExists' => true, 'isNull' => true, 'notNull' => true,
        'empty' => true, 'notEmpty' => true, 'greaterThan' => true, 'greaterThanOrEquals' => true, 'lessThan' => true,
        'lessThanOrEquals' => true, 'contains' => true, 'notContains' => true, 'startsWith' => true, 'endsWith' => true,
        'semverEquals' => true, 'semverNotEquals' => true, 'semverGreaterThan' => true, 'semverGreaterThanOrEquals' => true,
        'semverLessThan' => true, 'semverLessThanOrEquals' => true, 'before' => true, 'after' => true, 'includes' => true,
        'notIncludes' => true, 'includesAny' => true, 'notIncludesAny' => true, 'matches' => true, 'notMatches' => true,
        'in' => true, 'notIn' => true,
    ];

    /** The keys each kind of comparison may have. */
    private const ATTRIBUTE_KEYS = ['attribute' => true, 'operator' => true, 'value' => true, 'valueFrom' => true, 'regexFlags' => true];
    /** An attribute compared with a value, without valueFrom, which reads another side. */
    private const PLAIN_KEYS = ['attribute' => true, 'operator' => true, 'value' => true, 'regexFlags' => true];
    private const VARIABLE_KEYS = ['variable' => true, 'feature' => true, 'path' => true, 'operator' => true, 'value' => true,
        'valueFrom' => true, 'regexFlags' => true];
    private const FEATURE_KEYS = ['feature' => true, 'enabled' => true, 'variation' => true];
    /** A package's reads, such as input, take these beside their own key. */
    private const READER_KEYS = ['operator' => true, 'value' => true, 'valueFrom' => true, 'regexFlags' => true];

    /** What valueFrom reads, with the keys each source takes. A reader's key takes nothing beside it. */
    private const SOURCES = [
        'attribute' => ['attribute' => true],
        'variable' => ['variable' => true, 'path' => true],
        'feature' => ['feature' => true, 'variable' => true, 'path' => true],
    ];

    /**
     * A record's keys in order of code points, so every SDK words a construct alike, whatever order a map keeps.
     *
     * @param array<int|string, mixed> $record
     * @return array<int, string>
     */
    private static function sorted(array $record): array
    {
        $keys = array_map('strval', array_keys($record));
        sort($keys, SORT_STRING);
        return $keys;
    }

    /**
     * The first construct in conditions this SDK does not know, described for a
     * diagnostic, or null when it knows them all. Readers are the package reads a
     * caller answers, such as input. Objects met where conditions nest, as JSON
     * decodes them, are read as the engine reads them.
     *
     * @param mixed $conditions
     * @param array<string, callable>|null $readers
     */
    public static function find($conditions, ?array $readers = null): ?string
    {
        $object = !is_array($conditions);
        if ($object) {
            if (!$conditions instanceof \stdClass) return null;
            $conditions = get_object_vars($conditions);
        }

        // Comparisons first, as they are most of what conditions hold, then lists and
        // groups. Something beside a group is unknown whichever is found first, only its
        // description differs.
        if (isset($conditions['attribute'])) {
            // The most common leaf counts the keys it may have, a few lookups rather than
            // a walk of its keys. When those are all it has, it has no other.
            $count = 1 + (int) array_key_exists('operator', $conditions) + (int) array_key_exists('value', $conditions)
                + (int) array_key_exists('valueFrom', $conditions) + (int) array_key_exists('regexFlags', $conditions);
            return self::leaf($conditions, $count === count($conditions) ? null : self::ATTRIBUTE_KEYS, null, $readers);
        }
        // An object is never a list, even an empty one. Keys are checked as items are, in
        // one walk, and one out of order makes the array a record after all.
        if (!$object && ($conditions === [] || array_key_exists(0, $conditions))) {
            $index = 0;
            foreach ($conditions as $position => $item) {
                if ($position !== $index++) {
                    $index = -1;
                    break;
                }
                if (is_array($item)) {
                    // A comparison, the most common leaf, is known without a call when it has
                    // only an attribute, or one reader's key, beside an operator it knows and
                    // a value or nothing. A reader named operator or value could take those,
                    // so then the call decides.
                    $count = count($item);
                    if (($count === 3 ? array_key_exists('value', $item) : $count === 2)
                        && is_string($operator = $item['operator'] ?? null) && isset(self::OPERATORS[$operator])) {
                        if (isset($item['attribute'])) continue;
                        if ($readers !== null && !isset($readers['operator']) && !isset($readers['value'])) {
                            foreach ($item as $key => $_) if ($key !== 'operator' && $key !== 'value') break;
                            if (isset($readers[$key])) continue;
                        }
                    }
                } elseif (!$item instanceof \stdClass) {
                    // Segment keys and other values that are not objects keep their answers.
                    continue;
                }
                $found = self::find($item, $readers);
                if ($found !== null) return $found;
            }
            if ($index !== -1) return null;
        }
        // A package's leaves next, when it has readers. A reader's key beside another kind's
        // is unknown whichever is found first.
        if ($readers !== null) {
            foreach ($readers as $own => $_) {
                if (!array_key_exists($own, $conditions)) continue;
                // A reader's key with an operator it knows, and a value or nothing, has no other key.
                $count = count($conditions);
                if ($own !== 'operator' && $own !== 'value' && ($count === 3 ? array_key_exists('value', $conditions) : $count === 2)
                    && is_string($operator = $conditions['operator'] ?? null) && isset(self::OPERATORS[$operator])) return null;
                return self::leaf($conditions, self::READER_KEYS, (string) $own, $readers);
            }
        }
        $group = array_key_exists('and', $conditions) ? 'and'
            : (array_key_exists('or', $conditions) ? 'or' : (array_key_exists('not', $conditions) ? 'not' : null));
        if ($group !== null) {
            if (count($conditions) > 1) {
                foreach (self::sorted($conditions) as $key) if ($key !== $group) return 'key '.$key;
            }
            return self::find($conditions[$group], $readers);
        }
        if (array_key_exists('variable', $conditions)) return self::leaf($conditions, self::VARIABLE_KEYS, null, $readers);
        if (array_key_exists('feature', $conditions)) return self::leaf($conditions, self::FEATURE_KEYS, null, $readers);
        if (array_key_exists('attribute', $conditions)) return self::leaf($conditions, self::ATTRIBUTE_KEYS, null, $readers);
        return 'comparison '.implode(',', self::sorted($conditions));
    }

    /**
     * Conditions as JSON decodes them to objects, normalized as
     * JsonValues::normalizeConditionsValue($decoded, true) does, with the first
     * construct this SDK does not know in them, or null, as find() gives it for the
     * result. One walk does both for lists, groups and the most common leaf, an
     * attribute compared with a value. Anything else is normalized and checked as
     * before, from where it is met.
     *
     * @param mixed $decoded
     * @return mixed
     */
    public static function fromJson($decoded, ?string &$found)
    {
        if (is_array($decoded)) {
            // A list, as JSON decodes one, of conditions, segment keys or other values.
            foreach ($decoded as $index => $item) {
                if (is_array($item) || $item instanceof \stdClass) $decoded[$index] = self::fromJson($item, $found);
            }
            return $decoded;
        }
        if (!$decoded instanceof \stdClass) return $decoded;
        $leaf = get_object_vars($decoded);
        if (is_string($leaf['attribute'] ?? null)) {
            // Normalized, such a leaf is its keys as they are, when each is one it may
            // have and holds no object, and only its value holds a list.
            if (self::isPlainAttributeLeaf($leaf)) return $leaf;
        } elseif (count($leaf) === 1) {
            $group = array_key_first($leaf);
            if (($group === 'and' || $group === 'or' || $group === 'not') && is_array($leaf[$group])) {
                return [$group => self::fromJson($leaf[$group], $found)];
            }
        }
        $normalized = JsonValues::normalizeConditionsValue($decoded, true);
        $found ??= self::find($normalized);
        return $normalized;
    }

    /**
     * Whether an attribute leaf has only keys an attribute compared with a value may
     * have, a known operator if it is text, and no object anywhere, with a list of
     * values that are not lists only as its value. Such a leaf is known, and
     * normalizing it changes nothing.
     *
     * @param array<string|int, mixed> $leaf
     */
    private static function isPlainAttributeLeaf(array $leaf): bool
    {
        foreach ($leaf as $key => $item) {
            if (!isset(self::PLAIN_KEYS[$key])) return false;
            if (is_array($item)) {
                if ($key !== 'value') return false;
                foreach ($item as $value) if (is_array($value) || is_object($value)) return false;
            } elseif (is_object($item)) {
                return false;
            }
        }
        $operator = $leaf['operator'] ?? null;
        return !is_string($operator) || isset(self::OPERATORS[$operator]);
    }

    /**
     * The first construct a comparison holds that this SDK does not know: a key its
     * kind does not list, besides its own, an operator or a valueFrom.
     *
     * @param array<string|int, mixed> $leaf
     * @param array<string, true>|null $known Null when the keys are known to be known.
     * @param array<string, callable>|null $readers
     */
    private static function leaf(array $leaf, ?array $known, ?string $own, ?array $readers): ?string
    {
        if ($known !== null) {
            foreach (self::sorted($leaf) as $key) {
                if (!isset($known[$key]) && $key !== $own) return 'key '.$key;
            }
        }
        $operator = $leaf['operator'] ?? null;
        if (is_string($operator) && !isset(self::OPERATORS[$operator])) return 'operator '.$operator;
        if (!array_key_exists('valueFrom', $leaf)) return null;

        $from = $leaf['valueFrom'];
        if ($from instanceof \stdClass) $from = get_object_vars($from);
        return self::sourceIsKnown($from, $readers) ? null : 'valueFrom '.(is_array($from) ? implode(',', self::sorted($from)) : '');
    }

    /**
     * The key of a leaf one of a package's readers answers. A package has few
     * readers, so walking them is cheaper than walking the leaf.
     *
     * @param array<string|int, mixed> $leaf
     * @param array<string, callable>|null $readers
     */
    public static function readerKey(array $leaf, ?array $readers): ?string
    {
        if ($readers !== null) {
            foreach ($readers as $name => $_) if (array_key_exists($name, $leaf)) return (string) $name;
        }
        return null;
    }

    /**
     * Whether a valueFrom names one source the SDK or a reader reads, as text, with
     * only the keys that source takes. { feature, variable } reads a feature's
     * variable, so feature decides first.
     *
     * @param mixed $from
     * @param array<string, callable>|null $readers
     */
    private static function sourceIsKnown($from, ?array $readers): bool
    {
        if (!is_array($from)) return false;
        $source = array_key_exists('feature', $from) ? 'feature'
            : (array_key_exists('attribute', $from) ? 'attribute'
            : (array_key_exists('variable', $from) ? 'variable' : self::readerKey($from, $readers)));
        if ($source === null || !is_string($from[$source])) return false;
        $known = self::SOURCES[$source] ?? [];
        foreach ($from as $key => $_) {
            if (!isset($known[$key]) && $key !== $source) return false;
        }
        // A feature's source always names its variable.
        return $source !== 'feature' || is_string($from['variable'] ?? null);
    }

    /**
     * The warning for conditions with a construct this SDK does not know. The
     * entity's key is left out when a package gives none, and the release when the
     * datafile has none.
     *
     * @return array<string, mixed>
     */
    public static function diagnostic(string $entityType, ?string $entityKey, string $construct, ?string $featurevisorVersion): array
    {
        $details = ['entityType' => $entityType];
        if ($entityKey !== null) $details['entityKey'] = $entityKey;
        $details['construct'] = $construct;
        if ($featurevisorVersion !== null) $details['featurevisorVersion'] = $featurevisorVersion;
        return [
            'level' => 'warn',
            'code' => 'condition_unsupported',
            'message' => 'Conditions with '.$construct.' are newer than this SDK, so they do not match',
            'details' => $details,
        ];
    }
}
