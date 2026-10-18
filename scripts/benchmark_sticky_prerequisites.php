<?php

require dirname(__DIR__).'/vendor/autoload.php';

use Featurevisor\Featurevisor;

$iterations = isset($argv[1]) ? max(1, (int) $argv[1]) : 1000;
$exported = isset($argv[2]) ? json_decode(file_get_contents($argv[2]), true, 512, JSON_THROW_ON_ERROR) : null;
$traffic = [['key' => 'all', 'segments' => '*', 'percentage' => 100000]];
$datafile = $exported ?? ['schemaVersion' => '2', 'revision' => 'sticky-benchmark', 'segments' => [],
    'features' => [], 'variables' => []];
$datafile['features'] = array_merge($datafile['features'], [
        'leafFlag' => ['bucketBy' => 'userId', 'traffic' => $traffic],
    ]);
$datafile['variables'] = array_merge($datafile['variables'] ?? [], [
        'source' => ['type' => 'integer', 'defaultValue' => 1],
    ]);
// Add the nonsticky global gate only after loading or constructing the exported shape.
$datafile['variables']['featureGated'] =
        ['type' => 'integer', 'defaultValue' => 1,
            'requiredFeatures' => ['leafFlag', 'leafFlag']];
$datafile['variables']['gated'] =
        ['type' => 'integer', 'defaultValue' => 1,
            'conditions' => [
                ['variable' => 'source', 'operator' => 'equals', 'value' => 1],
                ['variable' => 'source', 'operator' => 'equals', 'value' => 1],
            ]];

echo "kind,size,owner,mean_microseconds_per_evaluation,iterations\n";
foreach (['features', 'variables'] as $kind) {
    foreach ([0, 100, 1000, 5000] as $size) {
        $sticky = [];
        for ($i = 0; $i < $size; $i++) {
            $sticky['unrelated'.$i] = $kind === 'features' ? ['enabled' => true] : $i;
        }
        foreach (['instance', 'child'] as $ownerName) {
            // The no op hook exercises the public sticky handoff and PHP array comparison path.
            $options = ['datafile' => $datafile, 'logLevel' => 'fatal',
                'modules' => [['beforeEvaluation' => static fn(array $evaluation): array => $evaluation]]];
            $options[$kind === 'features' ? 'stickyFeatures' : 'stickyVariables'] = $sticky;
            $sdk = Featurevisor::createFeaturevisor($options);
            $owner = $ownerName === 'child'
                ? $sdk->spawn([], [$kind === 'features' ? 'stickyFeatures' : 'stickyVariables' => $sticky])
                : $sdk;
            $read = $kind === 'features'
                ? static fn() => $owner->getVariable('featureGated', ['userId' => 'bench']) === 1
                : static fn() => $owner->getVariable('gated', ['userId' => 'bench']) === 1;
            for ($i = 0; $i < 100; $i++) if (!$read()) throw new RuntimeException('Incorrect warmup result');
            $total = 0;
            for ($i = 0; $i < $iterations; $i++) {
                $start = hrtime(true);
                if (!$read()) throw new RuntimeException('Incorrect benchmark result');
                $total += hrtime(true) - $start;
            }
            printf("%s,%d,%s,%.3f,%d\n", $kind, $size, $ownerName, $total / $iterations / 1000, $iterations);
            if ($ownerName === 'child') $owner->close();
            $sdk->close();
        }
    }
}
