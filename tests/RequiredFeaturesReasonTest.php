<?php

namespace Featurevisor\Tests;

use Featurevisor\Evaluation;
use Featurevisor\Featurevisor;
use PHPUnit\Framework\TestCase;

final class RequiredFeaturesReasonTest extends TestCase
{
    public function testUnmetFeatureReasonInEvaluationAndCallbacks(): void
    {
        $observed = [];
        $f = Featurevisor::createFeaturevisor([
            'datafile' => [
                'schemaVersion' => '2', 'revision' => 'reason', 'segments' => [],
                'features' => ['subject' => [
                    'bucketBy' => 'userId', 'requiredFeatures' => ['missing'], 'traffic' => [],
                ]],
            ],
            'logLevel' => 'fatal',
            'modules' => [['name' => 'observe', 'afterEvaluation' => static function (array $evaluation, array $options) use (&$observed): array {
                if (($evaluation['featureKey'] ?? null) === 'subject') $observed[] = $evaluation['reason'];
                return $evaluation;
            }]],
        ]);
        try {
            $evaluation = $f->evaluateFlag('subject');
            self::assertSame(Evaluation::CONDITIONS_UNMET, $evaluation['reason']);
            self::assertFalse($evaluation['enabled']);
            self::assertSame(['conditions_unmet'], $observed);
            $wire = json_decode(json_encode($evaluation, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
            self::assertSame('conditions_unmet', $wire['reason']);
            self::assertSame([['feature' => 'missing']], $wire['conditions']);
            self::assertFalse(defined(Evaluation::class . '::REQUIRED'));
        } finally {
            $f->close();
        }
    }
}
