<?php

namespace FeaturevisorCLI;

use Featurevisor\Internal\JsonValues;
use Featurevisor\Internal\Normalize;

final class Segments
{
    public static function prepare($datafile, array $segments): array
    {
        if (is_string($datafile)) $datafile = JsonValues::normalizeDatafileValue(json_decode($datafile, false, 512, JSON_THROW_ON_ERROR));
        $datafile['segments'] = array_replace($segments, $datafile['segments'] ?? []);
        $datafile['_segmentTestKeys'] = [];
        foreach ($segments as $key => $_) {
            $helper = '__featurevisor_segment_test__'.$key;
            while (array_key_exists($helper, $datafile['features'] ?? [])) $helper .= '_';
            $datafile['_segmentTestKeys'][$key] = $helper;
            $datafile['features'][$helper] = ['bucketBy' => '__segment_test__', 'conditions' => (string) $key,
                'traffic' => [['key' => 'segment', 'conditions' => '*', 'percentage' => 100000]]];
        }
        return $datafile;
    }

    /** Inspect authored reference closure without invoking SDK getters. */
    public static function preflight(string $key, array $datafile, array $segments): void
    {
        $pending = [['segment', $key, null]];
        $seen = [];
        // Adds the variable or the feature one side of a comparison reads, and says whether it read one.
        $read = static function (array $side) use (&$pending): bool {
            if (isset($side['variable'])) $pending[] = isset($side['feature'])
                ? ['feature', $side['feature'], $side['variable']] : ['variable', $side['variable'], null];
            elseif (isset($side['feature'])) $pending[] = ['feature', $side['feature'], null];
            else return false;
            return true;
        };
        $expression = static function ($value) use (&$expression, &$pending, $read): void {
            if (is_string($value)) {
                if (preg_match('/^\s*[\{\[\"]/', $value) === 1) {
                    try { $expression(json_decode($value, true, 512, JSON_THROW_ON_ERROR)); } catch (\JsonException $error) {}
                } elseif ($value !== '*') $pending[] = ['segment', $value, null];
            } elseif (is_array($value)) {
                if (!$read($value)) {
                    if (Normalize::isList($value)) foreach ($value as $child) $expression($child);
                    else foreach (['and', 'or', 'not'] as $operator) if (isset($value[$operator])) $expression($value[$operator]);
                }
                // A comparison's other side can read a variable or a feature's variable too.
                if (is_array($value['valueFrom'] ?? null)) $read($value['valueFrom']);
            }
        };
        $selector = static function (array $entry) use ($expression): void { $expression($entry['conditions'] ?? null); };
        for ($cursor = 0; $cursor < count($pending); $cursor++) {
            [$kind, $name, $variable] = $pending[$cursor];
            $identity = json_encode($pending[$cursor], JSON_THROW_ON_ERROR);
            if (isset($seen[$identity])) continue;
            $seen[$identity] = true;
            $definition = $kind === 'segment' ? ($segments[$name] ?? $datafile['segments'][$name] ?? null)
                : ($datafile[$kind === 'feature' ? 'features' : 'variables'][$name] ?? null);
            if (!is_array($definition)) throw new \RuntimeException($kind.' "'.$name.'" is absent from the selected datafile and test definitions');
            if ($variable !== null && !array_key_exists($variable, $definition['variablesSchema'] ?? [])) {
                throw new \RuntimeException('variable "'.$variable.'" is absent from feature "'.$name.'" in the selected datafile');
            }
            [$normalized] = Normalize::entity($kind, $name, $definition);
            $selector($normalized);
            if ($kind === 'feature') {
                foreach (array_merge($normalized['force'] ?? [], $normalized['traffic'] ?? []) as $entry) $selector($entry);
                if ($variable !== null) foreach (array_merge($normalized['traffic'] ?? [], $normalized['variations'] ?? []) as $entry) {
                    foreach ($entry['variableOverrides'][$variable] ?? [] as $override) $selector($override);
                }
            } elseif ($kind === 'variable') {
                foreach (array_merge($normalized['overrides'] ?? [], $normalized['overrideProgram'] ?? []) as $entry) $selector($entry);
                $compose = $normalized['compose'] ?? null;
                if (is_string($compose)) $pending[] = ['variable', $compose, null];
                elseif (is_array($compose)) foreach ($compose as $entry) $expression($entry);
            }
        }
    }
}
