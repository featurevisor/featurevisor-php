<?php

namespace Featurevisor;

function json_decode($json, $associative = null, $depth = 512, $flags = 0)
{
    if (str_starts_with($json, '{')) $GLOBALS['selectorParses']++;
    return \json_decode($json, $associative, $depth, $flags);
}

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$GLOBALS['selectorParses'] = 0;
$count = (int) $_SERVER['argv'][1];
$datafile = ['schemaVersion' => '4', 'revision' => '1', 'features' => [], 'segments' => [], 'variables' => []];
for ($i = 0; $i < $count; $i++) {
    $datafile['features']['f' . $i] = ['hash' => 'f', 'conditions' => '{"variable":"source","operator":"equals","value":1}'];
    $datafile['segments']['s' . $i] = ['conditions' => '{"attribute":"id","operator":"equals","value":1}'];
}
$datafile['variables']['source'] = ['hash' => '1', 'type' => 'integer', 'defaultValue' => 1];
$sdk = Featurevisor::createFeaturevisor(['datafile' => $datafile, 'logLevel' => 'fatal']);
// The index this probe counts exists for datafile_set details, which a listener reads.
$sdk->on('datafile_set', function (array $details): void {});
$counts = [$GLOBALS['selectorParses']];
for ($i = 2; $i <= 3; $i++) {
    $GLOBALS['selectorParses'] = 0;
    $patch = ['schemaVersion' => '4', 'revision' => (string) $i, 'features' => [], 'segments' => [],
        'variables' => ['source' => ['hash' => (string) $i, 'type' => 'integer', 'defaultValue' => $i,
            'conditions' => '{"attribute":"id","operator":"equals","value":1}']]];
    if (!$sdk->setDatafile($patch)) throw new \RuntimeException('Update rejected');
    $counts[] = $GLOBALS['selectorParses'];
}
$datafile['variables'] = $patch['variables'];
foreach ([false, true] as $replace) {
    $GLOBALS['selectorParses'] = 0;
    if (!$sdk->setDatafile($datafile, $replace)) throw new \RuntimeException('Update rejected');
    $counts[] = $GLOBALS['selectorParses'];
}
$datafile['features']['f0']['conditions'] = '{"variable":"other","operator":"equals","value":1}';
$GLOBALS['selectorParses'] = 0;
if (!$sdk->setDatafile($datafile, true)) throw new \RuntimeException('Update rejected');
$counts[] = $GLOBALS['selectorParses'];
$datafile['features']['f1']['metadata'] = ['conditions' => '{"variable":"ignored"}'];
$GLOBALS['selectorParses'] = 0;
if (!$sdk->setDatafile($datafile, true)) throw new \RuntimeException('Update rejected');
$counts[] = $GLOBALS['selectorParses'];
$sdk->close();
echo \json_encode($counts, JSON_THROW_ON_ERROR);
