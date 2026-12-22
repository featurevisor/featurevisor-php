<?php

namespace Featurevisor\Schemas;

/**
 * The HTML validation attributes a field's rules imply, null where the rules set none.
 */
final class FieldConstraints implements \JsonSerializable
{
    public bool $required;
    public ?int $minLength;
    public ?int $maxLength;
    /** @var int|float|null */
    public $min;
    /** @var int|float|null */
    public $max;
    /** @var int|float|null */
    public $step;
    public bool $multiple;
    /** A list's own limits. */
    public ?int $minItems;
    public ?int $maxItems;

    /**
     * @param int|float|null $min
     * @param int|float|null $max
     * @param int|float|null $step
     */
    public function __construct(bool $required = false, ?int $minLength = null, ?int $maxLength = null, $min = null, $max = null, $step = null, bool $multiple = false, ?int $minItems = null, ?int $maxItems = null)
    {
        $this->required = $required;
        $this->minLength = $minLength;
        $this->maxLength = $maxLength;
        $this->min = $min;
        $this->max = $max;
        $this->step = $step;
        $this->multiple = $multiple;
        $this->minItems = $minItems;
        $this->maxItems = $maxItems;
    }

    /**
     * The constraints as HTML attributes, only those set.
     *
     * @return array<string, mixed>
     */
    public function attributes(): array
    {
        return array_filter([
            'required' => $this->required ?: null, 'minlength' => $this->minLength, 'maxlength' => $this->maxLength,
            'min' => $this->min, 'max' => $this->max, 'step' => $this->step, 'multiple' => $this->multiple ?: null,
        ], static fn($value): bool => $value !== null);
    }

    /**
     * The constraints as JavaScript's FieldConstraints, with the names it has and only what is set.
     *
     * @return \stdClass
     */
    #[\ReturnTypeWillChange]
    public function jsonSerialize()
    {
        return (object) array_filter([
            'required' => $this->required ?: null, 'minLength' => $this->minLength, 'maxLength' => $this->maxLength,
            'min' => $this->min, 'max' => $this->max, 'step' => $this->step, 'multiple' => $this->multiple ?: null,
            'minItems' => $this->minItems, 'maxItems' => $this->maxItems,
        ], static fn($value): bool => $value !== null);
    }
}
