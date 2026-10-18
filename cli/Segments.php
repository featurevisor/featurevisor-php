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
        $expression = static function ($value) use (&$expression, &$pending): void {
            if (is_string($value)) {
                if (preg_match('/^\s*[\{\[\"]/', $value) === 1) {
                    try { $expression(json_decode($value, true, 512, JSON_THROW_ON_ERROR)); } catch (\JsonException $error) {}
                } elseif ($value !== '*') $pending[] = ['segment', $value, null];
            } elseif (is_array($value)) {
                if (isset($value['variable'])) $pending[] = isset($value['feature'])
                    ? ['feature', $value['feature'], $value['variable']] : ['variable', $value['variable'], null];
                elseif (isset($value['feature'])) $pending[] = ['feature', $value['feature'], null];
                elseif (Normalize::isList($value)) foreach ($value as $child) $expression($child);
                else foreach (['and', 'or', 'not'] as $operator) if (isset($value[$operator])) $expression($value[$operator]);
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
