<?php

declare(strict_types=1);

namespace Featurevisor;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use OpenFeature\implementation\common\Metadata;
use OpenFeature\implementation\provider\AbstractProvider;
use OpenFeature\implementation\provider\ResolutionDetails;
use OpenFeature\implementation\provider\ResolutionError;
use OpenFeature\interfaces\common\Metadata as MetadataInterface;
use OpenFeature\interfaces\flags\EvaluationContext;
use OpenFeature\interfaces\provider\ErrorCode;
use OpenFeature\interfaces\provider\Reason;
use OpenFeature\interfaces\provider\ResolutionDetails as ResolutionDetailsInterface;

/** OpenFeature provider backed by Featurevisor. Requires PHP 8 and open-feature/sdk. */
final class OpenFeatureProvider extends AbstractProvider
{
    private Featurevisor $featurevisor;
    private string $targetingKeyField;
    private string $keySeparator;
    private string $variationKey;
    private string $globalVariablePrefix;
    /** @var callable|null */
    private $onTrack;
    /** @var callable */
    private $datafileUnsubscribe;
    /** @var callable */
    private $errorUnsubscribe;
    private ?string $datafileError = null;
    private bool $ownsFeaturevisor;
    private bool $closed = false;

    /**
     * @param array<string, mixed> $options Featurevisor options
     * @param callable|null $onTrack function(string, ?EvaluationContext, ?array): void
     */
    public function __construct(
        array $options = [],
        ?Featurevisor $featurevisor = null,
        string $targetingKeyField = 'userId',
        string $keySeparator = ':',
        string $variationKey = 'variation',
        string $globalVariablePrefix = 'variable',
        ?callable $onTrack = null
    ) {
        $this->targetingKeyField = $targetingKeyField !== '' ? $targetingKeyField : 'userId';
        $this->keySeparator = $keySeparator !== '' ? $keySeparator : ':';
        $this->variationKey = $variationKey !== '' ? $variationKey : 'variation';
        $this->globalVariablePrefix = $globalVariablePrefix !== '' ? $globalVariablePrefix : 'variable';
        if (strpos($this->globalVariablePrefix, $this->keySeparator) !== false) {
            throw new \InvalidArgumentException('globalVariablePrefix cannot contain keySeparator');
        }
        $this->onTrack = $onTrack;
        $this->ownsFeaturevisor = $featurevisor === null;
        $datafile = null;
        if ($featurevisor !== null) {
            $this->featurevisor = $featurevisor;
        } else {
            $datafile = $options['datafile'] ?? null;
            unset($options['datafile']);
            $options['onDiagnostic'] = $options['onDiagnostic'] ?? static function (array $diagnostic): void {};
            $this->featurevisor = Featurevisor::createFeaturevisor($options);
        }
        $this->datafileUnsubscribe = $this->featurevisor->on('datafile_set', function (): void {
            $this->datafileError = null;
        });
        $this->errorUnsubscribe = $this->featurevisor->on('error', function (array $event): void {
            $diagnostic = $event['diagnostic'] ?? [];
            if (($diagnostic['code'] ?? null) === 'invalid_datafile') {
                $this->datafileError = (string) $diagnostic['message'];
            }
        });
        if ($this->ownsFeaturevisor && $datafile !== null) {
            $this->featurevisor->setDatafile($datafile, true);
        }
    }

    public function getFeaturevisor(): Featurevisor
    {
        return $this->featurevisor;
    }

    public function getMetadata(): MetadataInterface
    {
        return new Metadata('Featurevisor');
    }

    public function shutdown(): void
    {
        if ($this->closed) {
            return;
        }

        $this->closed = true;
        ($this->datafileUnsubscribe)();
        ($this->errorUnsubscribe)();
        if ($this->ownsFeaturevisor) {
            $this->featurevisor->close();
        }
    }

    /** @param array<string, mixed>|null $details */
    public function track(string $name, ?EvaluationContext $context = null, ?array $details = null): void
    {
        if ($this->onTrack !== null) {
            ($this->onTrack)($name, $context, $details);
        }
    }

    public function resolveBooleanValue(string $flagKey, bool $defaultValue, ?EvaluationContext $context = null): ResolutionDetailsInterface
    {
        return $this->resolve($flagKey, $defaultValue, $context, 'boolean');
    }

    public function resolveStringValue(string $flagKey, string $defaultValue, ?EvaluationContext $context = null): ResolutionDetailsInterface
    {
        return $this->resolve($flagKey, $defaultValue, $context, 'string');
    }

    public function resolveIntegerValue(string $flagKey, int $defaultValue, ?EvaluationContext $context = null): ResolutionDetailsInterface
    {
        return $this->resolve($flagKey, $defaultValue, $context, 'integer');
    }

    public function resolveFloatValue(string $flagKey, float $defaultValue, ?EvaluationContext $context = null): ResolutionDetailsInterface
    {
        return $this->resolve($flagKey, $defaultValue, $context, 'number');
    }

    /** @param mixed[] $defaultValue */
    public function resolveObjectValue(string $flagKey, array $defaultValue, ?EvaluationContext $context = null): ResolutionDetailsInterface
    {
        return $this->resolve($flagKey, $defaultValue, $context, 'object');
    }

    /** @param bool|string|int|float|mixed[] $defaultValue */
    private function resolve(string $flagKey, $defaultValue, ?EvaluationContext $evaluationContext, string $expectedType): ResolutionDetailsInterface
    {
        if ($this->datafileError !== null) {
            return $this->error($defaultValue, ErrorCode::PARSE_ERROR(), $this->datafileError);
        }
        $position = strpos($flagKey, $this->keySeparator);
        $featureKey = $position === false ? $flagKey : substr($flagKey, 0, $position);
        $selector = $position === false ? null : substr($flagKey, $position + strlen($this->keySeparator));
        $context = $this->context($evaluationContext);

        if ($featureKey === $this->globalVariablePrefix && $selector !== null && $selector !== '') {
            $evaluation = $this->featurevisor->evaluateVariable($selector, $context);
            $value = $evaluation['variableValue'] ?? null;
            if (($evaluation['variable']['type'] ?? null) === 'json' && !isset($evaluation['variable']['compose']) && is_string($value)) {
                $parsed = json_decode($value, false);
                if (json_last_error() === JSON_ERROR_NONE) $value = $parsed;
            }
        } elseif ($selector === null || $selector === '') {
            if ($expectedType !== 'boolean') {
                return $this->typeMismatch($flagKey, $defaultValue, $expectedType);
            }
            $evaluation = $this->featurevisor->evaluateFlag($featureKey, $context);
            $value = $evaluation['enabled'] ?? null;
        } elseif ($selector === $this->variationKey) {
            $evaluation = $this->featurevisor->evaluateVariation($featureKey, $context);
            $value = $evaluation['variationValue'] ?? ($evaluation['variation']['value'] ?? null);
        } else {
            $evaluation = $this->featurevisor->evaluateVariable($featureKey, $selector, $context);
            $value = $evaluation['variableValue'] ?? null;
            if (($evaluation['variableSchema']['type'] ?? null) === 'json' && is_string($value)) {
                $parsed = json_decode($value, false);
                if (json_last_error() === JSON_ERROR_NONE) {
                    $value = $parsed;
                }
            }
        }

        $errorCode = $this->errorCode($evaluation['reason']);
        if ($errorCode !== null) {
            return $this->error($defaultValue, $errorCode, $this->errorMessage($evaluation));
        }
        if ($expectedType === 'object') {
            $value = Helpers::objectValueToArray($value);
        }
        if ($value === null) {
            $value = $defaultValue;
        } elseif (!$this->matches($value, $expectedType)) {
            return $this->typeMismatch($flagKey, $defaultValue, $expectedType);
        } elseif ($expectedType === 'number' && is_int($value)) {
            $value = (float) $value;
        }

        $details = new ResolutionDetails();
        $details->setValue($value);
        $details->setReason($this->reason($evaluation['reason']));
        $variant = $evaluation['variationValue'] ?? ($evaluation['variation']['value'] ?? null);
        if ($variant !== null) {
            $details->setVariant((string) $variant);
        }
        return $details;
    }

    /** @return array<string, mixed> */
    private function context(?EvaluationContext $context): array
    {
        $result = $context !== null ? $this->normalize($context->getAttributes()->toArray()) : [];
        if ($context !== null && $context->getTargetingKey() !== null) {
            $result[$this->targetingKeyField] = $context->getTargetingKey();
        }
        return $result;
    }

    private function reason(string $reason): string
    {
        if (in_array($reason, ['feature_not_found', 'variable_not_found', 'no_variations', 'error'], true)) return Reason::ERROR;
        if (in_array($reason, ['forced', 'sticky', 'rule', 'variable_override_variation', 'variable_override_rule', 'variable_composed'], true)) return Reason::TARGETING_MATCH;
        if ($reason === 'allocated') return Reason::SPLIT;
        if (in_array($reason, ['disabled', 'conditions_unmet', 'variation_disabled', 'variable_disabled'], true)) return Reason::DISABLED;
        return Reason::DEFAULT;
    }

    private function errorCode(string $reason): ?ErrorCode
    {
        if (in_array($reason, ['feature_not_found', 'variable_not_found', 'no_variations'], true)) return ErrorCode::FLAG_NOT_FOUND();
        if ($reason === 'error') return ErrorCode::GENERAL();
        return null;
    }

    /** @param array<string, mixed> $evaluation */
    private function errorMessage(array $evaluation): string
    {
        if (($evaluation['error'] ?? null) instanceof \Throwable) return $evaluation['error']->getMessage();
        if (is_string($evaluation['error'] ?? null) && $evaluation['error'] !== '') return $evaluation['error'];
        if ($evaluation['reason'] === 'feature_not_found') return sprintf('Feature "%s" was not found', $evaluation['featureKey']);
        if ($evaluation['reason'] === 'variable_not_found') {
            return isset($evaluation['featureKey'])
                ? sprintf('Variable "%s" was not found for feature "%s"', $evaluation['variableKey'] ?? '', $evaluation['featureKey'])
                : sprintf('Global variable "%s" was not found', $evaluation['variableKey'] ?? '');
        }
        if ($evaluation['reason'] === 'no_variations') return sprintf('Feature "%s" has no variations', $evaluation['featureKey']);
        return 'Featurevisor evaluation failed';
    }

    /** @param mixed $value */
    private function matches($value, string $expectedType): bool
    {
        if ($expectedType === 'boolean') return is_bool($value);
        if ($expectedType === 'string') return is_string($value);
        if ($expectedType === 'integer') return is_int($value);
        if ($expectedType === 'number') return (is_int($value) || is_float($value)) && is_finite((float) $value);
        return is_array($value);
    }

    /** @param mixed $value @return mixed */
    private function normalize($value)
    {
        if ($value instanceof DateTimeInterface) {
            return DateTimeImmutable::createFromInterface($value)
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d\TH:i:s.v\Z');
        }
        if (is_array($value)) return array_map(fn($item) => $this->normalize($item), $value);
        return $value;
    }

    /** @param bool|string|int|float|mixed[] $value */
    private function error($value, ErrorCode $code, string $message): ResolutionDetailsInterface
    {
        $details = new ResolutionDetails();
        $details->setValue($value);
        $details->setReason(Reason::ERROR);
        $details->setError(new ResolutionError($code, $message));
        return $details;
    }

    /** @param bool|string|int|float|mixed[] $value */
    private function typeMismatch(string $key, $value, string $expected): ResolutionDetailsInterface
    {
        return $this->error($value, ErrorCode::TYPE_MISMATCH(), sprintf('Flag "%s" did not resolve to a %s value', $key, $expected));
    }
}
