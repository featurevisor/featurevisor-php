<?php

namespace Featurevisor\Schemas;

/**
 * The HTML validation attributes a field's rules imply, null where the rules set none.
 */
final class Constraints
{
    public bool $required;
    public ?int $minLength;
    public ?int $maxLength;
    /** @var int|float|null */
    public $min;
    /** @var int|float|null */
    public $max;
    public ?int $step;
    public bool $multiple;

    /**
     * @param int|float|null $min
     * @param int|float|null $max
     */
    public function __construct(bool $required = false, ?int $minLength = null, ?int $maxLength = null, $min = null, $max = null, ?int $step = null, bool $multiple = false)
    {
        $this->required = $required;
        $this->minLength = $minLength;
        $this->maxLength = $maxLength;
        $this->min = $min;
        $this->max = $max;
        $this->step = $step;
        $this->multiple = $multiple;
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
}
