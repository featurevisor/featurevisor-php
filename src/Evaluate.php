<?php

namespace Featurevisor;

use Featurevisor\Internal\Diagnostics;

class Evaluate
{
    public static function evaluateWithModules(array $opts): array
    {
        $session = $opts['__featurevisorSession'] ?? new EvaluationSession();
        $opts['__featurevisorSession'] = $session;
        $prerequisite = !empty($opts['__featurevisorPrerequisite']);
        if ($prerequisite) {
            if (isset($opts['__featurevisorStickyFeaturesSource'])) $opts['stickyFeatures'] = $opts['__featurevisorStickyFeaturesSource']();
            if (isset($opts['__featurevisorStickyVariablesSource'])) $opts['stickyVariables'] = $opts['__featurevisorStickyVariablesSource']();
            $opts['dependencyOf'] = $session->dependencyOf();
            $opts['dependencyPurpose'] = $opts['dependencyPurpose'] ?? 'condition';
        }
        $modulesManager = $opts['modulesManager'];
        // The options the evaluation is named by, once every beforeEvaluation has returned, so a
        // failure after them is named as a success would be. Left null by a memo hit, which ran
        // nothing, and by a beforeEvaluation that threw, which leaves none of its changes.
        $named = null;
        try {
            $evaluation = $session->run($opts, $prerequisite, function () use ($opts, $session, $modulesManager, &$named): array {
                $options = $modulesManager->runBeforeEvaluationModules($opts);
                // Options are written only where they change, so without modules the options
                // the call began with are used as they are, never copied.
                if (($options['__featurevisorSession'] ?? null) !== $session) $options['__featurevisorSession'] = $session;
                $session->updateCurrent($options);
                foreach (['stickyFeatures', 'stickyVariables'] as $field) {
                    $sourceKey = '__featurevisor'.ucfirst($field).'Source';
                    // Existing PHP value semantics treat an equal array as unchanged.
                    if (($options[$field] ?? null) !== ($opts[$field] ?? null)) {
                        $value = $options[$field] ?? [];
                        $options[$sourceKey] = static fn(): array => $value;
                    } elseif (isset($options[$sourceKey])) {
                        // Usually the very array the options hold, which === tells at once.
                        $current = $options[$sourceKey]();
                        if ($current !== ($options[$field] ?? null)) $options[$field] = $current;
                    }
                }

                // Named after the options are last written, so they are never copied for it.
                $named = $options;
                $evaluation = self::evaluate($options);

                // default: variation, withDefault's rule written out on the path every evaluation takes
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

                // The entry read, after every beforeEvaluation, so a redirected feature names itself.
                $evaluation['key'] = $options['featureKey'];

                // Only an evaluation that completes goes to modules: one that failed while
                // evaluating, such as a bucketKey hook that threw, is seen by observers alone.
                if ($evaluation['reason'] === Evaluation::ERROR) return $evaluation;
                return $modulesManager->runAfterEvaluationModules($evaluation, $options);
            });
            if ($named === null) return $evaluation;
        } catch (\Throwable $e) {
            if ($e instanceof RequirementError && $prerequisite) throw $e;
            $named ??= $opts;
            $featureKey = $named['featureKey'] ?? $opts['featureKey'];
            $evaluation = [
                'type' => $named['type'] ?? $opts['type'],
                'key' => $featureKey,
                'featureKey' => $featureKey,
                'variableKey' => $named['variableKey'] ?? null,
                'reason' => Evaluation::ERROR,
                'error' => $e
            ];

            Diagnostics::reportEvaluation($opts, $evaluation, 'Error during evaluation', 'error', 'evaluation_error');
            // The call's default applies whatever failed, after the diagnostic is reported.
            $evaluation = self::withDefault($evaluation, $named);
        }
        // Observed once the evaluation's frame of the session has ended, so an observer that
        // evaluates starts a session of its own. Where it came from is read from the options the
        // call began with, which no module returns.
        if ($modulesManager->observers !== []) {
            $modulesManager->observe(
                $evaluation,
                is_array($named['context'] ?? null) ? $named['context'] : [],
                $prerequisite ? 'dependency' : (isset($opts['__featurevisorBulk']) ? 'bulk' : 'application')
            );
        }
        return $evaluation;
    }

    /**
     * Gives a variation or a variable the call's default when it has no value of its own:
     * one that failed, wherever it failed, or one with nothing to serve.
     *
     * @param array<string, mixed> $evaluation
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function withDefault(array $evaluation, array $options): array
    {
        $type = $evaluation['type'] ?? null;
        if (
            $type === 'variation' &&
            array_key_exists('defaultVariationValue', $options) &&
            !array_key_exists('variationValue', $evaluation) &&
            !array_key_exists('variation', $evaluation)
        ) {
            $evaluation['variationValue'] = $options['defaultVariationValue'];
        } elseif (
            $type === 'variable' &&
            array_key_exists('defaultVariableValue', $options) &&
            !array_key_exists('variableValue', $evaluation)
        ) {
            $evaluation['variableValue'] = $options['defaultVariableValue'];
        }
        return $evaluation;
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

    /**
     * A flag's, a variation's or a variable's evaluation. A variation and a variable read their
     * flag first, as flagOnly: a flag that fails fails them, and is reported once, by them.
     */
    public static function evaluate(array $options, bool $flagOnly = false): array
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
                ]), true);
                // A flag that failed fails this evaluation, which reports it once.
                if ($flag['reason'] === Evaluation::ERROR) throw $flag['error'];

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

            if (!$flagOnly) Diagnostics::reportEvaluation($options, $evaluation, 'Error during evaluation', 'error', 'evaluation_error');

            return $evaluation;
        }
    }
}
