<?php

namespace Featurevisor\Internal;

use Featurevisor\Helpers;

final class JsonValues
{
    private const DICTIONARY_ENTRIES = [
        'features' => 'feature',
        'segments' => 'segment',
        'variables' => 'variable',
        'variableSchemas' => 'variableSchema',
        'variableOverrides' => 'override',
    ];

    private const FIELD_CONTEXTS = [
        'datafile' => ['features' => 'features', 'segments' => 'segments', 'variables' => 'variables'],
        'feature' => ['variablesSchema' => 'variableSchemas', 'force' => 'selection', 'traffic' => 'selection',
            'variations' => 'selection', 'conditions' => 'condition'],
        'segment' => ['conditions' => 'condition'],
        'variable' => ['defaultValue' => 'runtime', 'disabledValue' => 'runtime', 'overrides' => 'override',
            'overrideProgram' => 'override', 'conditions' => 'condition'],
        'variableSchema' => ['defaultValue' => 'runtime', 'disabledValue' => 'runtime'],
        'selection' => ['variables' => 'runtimeMap', 'variableOverrides' => 'variableOverrides',
            'conditions' => 'condition'],
        'override' => ['value' => 'runtime', 'operations' => 'operation', 'children' => 'override',
            'conditions' => 'condition'],
        'operation' => ['value' => 'runtime'],
        'condition' => ['value' => 'runtime', 'and' => 'condition', 'or' => 'condition', 'not' => 'condition'],
        'requirement' => ['value' => 'runtime', 'and' => 'requirement', 'or' => 'requirement', 'not' => 'requirement'],
    ];

    /** @param mixed $value @return mixed */
    public static function normalizeDatafileValue($value)
    {
        return self::normalize($value, 'datafile', true);
    }

    /** @param mixed $value @return mixed */
    public static function normalizeConditionsValue($value, bool $preserveGroupObjects = false)
    {
        return self::normalize($value, 'condition', $preserveGroupObjects);
    }

    /** @param mixed $value @return mixed */
    private static function normalize($value, string $context, bool $preserveGroupObjects = false)
    {
        if ($context === 'runtime') return Helpers::copyValue($value);
        if (!is_array($value) && !$value instanceof \stdClass) return $value;

        $object = $value instanceof \stdClass;
        $entries = $object ? get_object_vars($value) : $value;
        $result = [];
        foreach ($entries as $key => $item) {
            if ($preserveGroupObjects && $context === 'condition' && in_array($key, ['and', 'or', 'not'], true) && $item instanceof \stdClass) {
                $result[$key] = Helpers::copyValue($item);
                continue;
            }
            if ($context === 'runtimeMap') {
                $childContext = 'runtime';
            } elseif (isset(self::DICTIONARY_ENTRIES[$context])) {
                $childContext = self::DICTIONARY_ENTRIES[$context];
            } elseif (!$object) {
                $childContext = $context;
            } elseif ($context === 'datafile' && !isset(self::FIELD_CONTEXTS['datafile'][$key])) {
                // Every other top level value, such as a schemas section, keeps its JSON objects.
                $childContext = 'runtime';
            } else {
                $childContext = self::FIELD_CONTEXTS[$context][$key] ?? 'metadata';
            }
            $result[$key] = self::normalize($item, $childContext, $preserveGroupObjects);
        }
        return $result;
    }
}
