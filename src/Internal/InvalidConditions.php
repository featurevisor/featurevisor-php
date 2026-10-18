<?php

namespace Featurevisor\Internal;

final class InvalidConditions implements \JsonSerializable
{
    public function jsonSerialize(): array
    {
        return ['or' => []];
    }
}
