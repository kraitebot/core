<?php

declare(strict_types=1);

namespace Kraite\Core\Support\ApiDataMappers\Concerns;

use InvalidArgumentException;

trait NormalisesSymbols
{
    /**
     * The exchange symbol in the form that local symbols use. A contract
     * with an unknown name, such as a quarterly one, keeps its own name:
     * one unusual contract of the customer must not hide all other positions.
     */
    protected function normaliseSymbol(string $symbol): string
    {
        try {
            $parts = $this->identifyBaseAndQuote($symbol);
        } catch (InvalidArgumentException) {
            return $symbol;
        }

        return (string) $this->baseWithQuote($parts['base'], $parts['quote']);
    }
}
