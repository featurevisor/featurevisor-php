<?php

namespace Featurevisor;

use Featurevisor\Internal\Diagnostics;

class Evaluate
{
    public static function evaluateWithModules(array $opts): array
    {
        try {
            $session = $opts['__featurevisorSession'] ?? new EvaluationSession();
            $opts['__featurevisorSession'] = $session;
            if (!empty($opts['__featurevisorPrerequisite'])) {
                if (isset($opts['__featurevisorStickyFeaturesSource'])) $opts['stickyFeatures'] = $opts['__featurevisorStickyFeaturesSource']();
                if (isset($opts['__featurevisorStickyVariablesSource'])) $opts['stickyVariables'] = $opts['__featurevisorStickyVariablesSource']();
                $opts['dependencyOf'] = $session->dependencyOf();
                $opts['dependencyPurpose'] = $opts['dependencyPurpose'] ?? 'condition';
            }
            return $session->run($opts, !empty($opts['__featurevisorPrerequisite']), function () use ($opts, $session): array {
            $modulesManager = $opts['modulesManager'];

            $options = $modulesManager->runBeforeEvaluationModules($opts);
            $options['__featurevisorSession'] = $session;
            $session->updateCurrent($options);
            foreach (['stickyFeatures', 'stickyVariables'] as $field) {
                $sourceKey = '__featurevisor'.ucfirst($field).'Source';
                // Existing PHP value semantics treat an equal array as unchanged.
                if (($options[$field] ?? null) !== ($opts[$field] ?? null)) {
                    $value = $options[$field];
                    $options[$sourceKey] = static fn(): array => $value;
                } elseif (isset($options[$sourceKey])) {
                    $options[$field] = $options[$sourceKey]();
                }
            }

            // evaluate
            $evaluation = self::evaluate($options);

            // default: variation
            if (
                array_key_exists('defaultVariationValue', $options) &&
                $evaluation['type'] === 'variation' &&
                !array_key_exists('variationValue', $evaluation) &&
                !array_key_exists('variation', $evaluation)
            ) {
                $evaluation['variationValue'] = $options['defaultVariationValue'];
            }

            // default: variable
            if (
                array_key_exists('defaultVariableValue', $options) &&
                $evaluation['type'] === 'variable' &&
                !array_key_exists('variableValue', $evaluation)
            ) {
                $evaluation['variableValue'] = $options['defaultVariableValue'];
            }

            if ($evaluation['type'] === 'variable' && array_key_exists('variableValue', $evaluation)) {
                $evaluation['variableValue'] = Helpers::copyValue($evaluation['variableValue']);
            }

            $evaluation = $modulesManager->runAfterEvaluationModules($evaluation, $options);

            return $evaluation;
            });
        } catch (\Throwable $e) {
            if ($e instanceof RequirementError && !empty($opts['__featurevisorPrerequisite'])) throw $e;
            $type = $opts['type'];
            $featureKey = $opts['featureKey'];
            $variableKey = $opts['variableKey'] ?? null;
            $evaluation = [
                'type' => $type,
                'featureKey' => $featureKey,
                'variableKey' => $variableKey,
                'reason' => Evaluation::ERROR,
                'error' => $e
            ];

            Diagnostics::reportEvaluation($opts, $evaluation, 'Error during evaluation', 'error', 'evaluation_error');

            return $evaluation;
        }
    }

    private static function evaluateConditions(array $options, array $feature): ?array
    {
        if ($options['type'] !== 'flag' || !array_key_exists('conditions', $feature)
            || $options['datafile']['conditionsAreMatched']($feature['conditions'], $options)) return null;
        $evaluation = ['type' => 'flag', 'featureKey' => $options['featureKey'], 'enabled' => false,
            'reason' => Evaluation::CONDITIONS_UNMET,
            'conditions' => Internal\Normalize::publicConditions($feature['conditions'])];
        Diagnostics::reportEvaluation($options, $evaluation, 'root conditions did not match');
        return $evaluation;
    }

    public static function evaluate(array $options): array
    {
        $type = $options['type'];
        $featureKey = $options['featureKey'];
        $variableKey = $options['variableKey'] ?? null;
        $evaluation = null;

        try {
            // root
            $flag = null;

            if ($type !== 'flag') {
                // needed by variation and variable evaluations
                $flag = self::evaluate(array_merge($options, [
                    'type' => 'flag'
                ]));

                $disabledEvaluation = EvaluateDisabled::evaluate($options, $flag);
                if ($disabledEvaluation) {
                    return $disabledEvaluation;
                }
            }

            // sticky
            $stickyEvaluation = EvaluateSticky::evaluate($options);
            if ($stickyEvaluation) {
                return $stickyEvaluation;
            }

            // not found
            $notFoundResult = EvaluateNotFound::evaluate($options);

            if (isset($notFoundResult['evaluation'])) {
                return $notFoundResult['evaluation'];
            }

            $feature = $notFoundResult['feature'];
            $variableSchema = $notFoundResult['variableSchema'] ?? null;

            // forced
            $forcedResult = EvaluateForced::evaluate($options, $feature, $variableSchema);
            $force = $forcedResult['force'] ?? null;

            if (isset($forcedResult['evaluation'])) {
                return $forcedResult['evaluation'];
            }

            // required
            $requiredEvaluation = self::evaluateConditions($options, $feature);
            if ($requiredEvaluation) {
                return $requiredEvaluation;
            }

            // bucket
            $bucketingResult = EvaluateByBucketing::evaluate($options, $feature, $variableSchema, $force);
            $bucketKey = $bucketingResult['bucketKey'] ?? null;
            $bucketValue = $bucketingResult['bucketValue'] ?? null;

            if (isset($bucketingResult['evaluation'])) {
                return $bucketingResult['evaluation'];
            }

            // nothing matched
            $evaluation = [
                'type' => $type,
                'featureKey' => $featureKey,
                'reason' => Evaluation::NO_MATCH,
                'bucketKey' => $bucketKey,
                'bucketValue' => $bucketValue,
                'enabled' => false
            ];

            Diagnostics::reportEvaluation($options, $evaluation, 'nothing matched');

            return $evaluation;
        } catch (\Throwable $e) {
            if ($e instanceof RequirementError) throw $e;
            $evaluation = [
                'type' => $type,
                'featureKey' => $featureKey,
                'variableKey' => $variableKey,
                'reason' => Evaluation::ERROR,
                'error' => $e
            ];

            Diagnostics::reportEvaluation($options, $evaluation, 'Error during evaluation', 'error', 'evaluation_error');

            return $evaluation;
        }
    }
}
