<?php

declare(strict_types=1);

namespace Dotify\Lumos\Calculator;

/**
 * A calculator's formula: numbers, the names of its fields, + - * / and brackets, as (basic + extra) * size.
 * assets/calculator.js reads it the same way in the visitor's browser. Dividing by zero gives zero.
 */
final class Formula
{
    public const NAME = '/^[a-z][a-z0-9_]{0,31}$/';

    /** @var list<string> */
    private array $tokens = [];

    private int $at = 0;

    /** @param array<string, float> $values by field name */
    private function __construct(private readonly array $values)
    {
    }

    /**
     * Why the formula cannot be worked out with these names, or null when it can.
     *
     * @param list<string> $names
     */
    public static function problem(string $formula, array $names): ?string
    {
        try {
            self::evaluate($formula, array_fill_keys($names, 1.0));
        } catch (\InvalidArgumentException $exception) {
            return $exception->getMessage();
        }

        return null;
    }

    /**
     * @param array<string, float> $values by field name
     * @throws \InvalidArgumentException when the formula is not one
     */
    public static function evaluate(string $formula, array $values): float
    {
        $parser = new self($values);
        if (preg_match_all('/\s*(?:(\d+(?:[.,]\d+)?)|([a-z][a-z0-9_]*)|([-+*\/()])|(\S))/', $formula, $matches, PREG_SET_ORDER) === false) {
            throw new \InvalidArgumentException('Write the formula with names, numbers, + - * / and brackets.');
        }
        foreach ($matches as $match) {
            if (($match[4] ?? '') !== '') {
                throw new \InvalidArgumentException('Write the formula with names, numbers, + - * / and brackets.');
            }
            $parser->tokens[] = trim($match[0]);
        }
        if ($parser->tokens === []) {
            throw new \InvalidArgumentException('Write the formula.');
        }
        $result = $parser->sum();
        if ($parser->at < count($parser->tokens)) {
            throw new \InvalidArgumentException('The formula has a bracket or sign too many.');
        }

        return $result;
    }

    private function sum(): float
    {
        $value = $this->product();
        while (in_array($this->tokens[$this->at] ?? null, ['+', '-'], true)) {
            $value = $this->tokens[$this->at++] === '+' ? $value + $this->product() : $value - $this->product();
        }

        return $value;
    }

    private function product(): float
    {
        $value = $this->factor();
        while (in_array($this->tokens[$this->at] ?? null, ['*', '/'], true)) {
            if ($this->tokens[$this->at++] === '*') {
                $value *= $this->factor();
            } else {
                $divisor = $this->factor();
                $value = $divisor == 0.0 ? 0.0 : $value / $divisor;
            }
        }

        return $value;
    }

    private function factor(): float
    {
        $token = $this->tokens[$this->at++] ?? null;
        if ($token === '-') {
            return -$this->factor();
        }
        if ($token === '(') {
            $value = $this->sum();
            if (($this->tokens[$this->at++] ?? null) !== ')') {
                throw new \InvalidArgumentException('The formula has a bracket that is not closed.');
            }

            return $value;
        }
        if ($token !== null && is_numeric(str_replace(',', '.', $token))) {
            return (float) str_replace(',', '.', $token);
        }
        if ($token !== null && preg_match(self::NAME, $token) === 1) {
            return $this->values[$token] ?? throw new \InvalidArgumentException('The formula names a field that is not here.');
        }
        throw new \InvalidArgumentException('The formula has a bracket or sign too many.');
    }
}
