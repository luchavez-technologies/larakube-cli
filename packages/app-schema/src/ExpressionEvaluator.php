<?php

namespace LaraKube\AppSchema;

use InvalidArgumentException;

/**
 * Restricted conditional evaluator for `app.yaml` `when:` guards.
 *
 * Accepts ONLY conjunctive expressions (`&&`) of `inputs.<key>`, `cluster.<key>` or
 * `requires.<key>.<field>` operands (what the Commons gave the app, e.g.
 * `requires.database.engine == 'mysql'`), optional `!` negation, and `==` / `!=` comparisons
 * against scalar literals (quoted string, boolean, null, or number).
 */
final class ExpressionEvaluator
{
    private const string OPERAND_PATTERN = '/^(inputs|cluster|requires)\.([A-Za-z0-9_.-]+)$/';

    public function validate(string $expression): void
    {
        $this->parseClauses($expression);
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $cluster
     * @param  array<string, mixed>  $requires
     */
    public function evaluate(string $expression, array $inputs = [], array $cluster = [], array $requires = []): bool
    {
        $clauses = $this->parseClauses($expression);

        foreach ($clauses as $clause) {
            if (! $this->evaluateClause($clause, $inputs, $cluster, $requires)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array{type: 'unary'|'compare', root: 'inputs'|'cluster'|'requires', path: string, negate?: bool, operator?: '=='|'!=', literal?: string|int|float|bool|null}>
     */
    private function parseClauses(string $expression): array
    {
        $trimmed = trim($expression);
        if ($trimmed === '') {
            throw new InvalidArgumentException('Empty condition expression.');
        }

        $parts = $this->splitTopLevelAnd($trimmed);
        $clauses = [];

        foreach ($parts as $part) {
            $clauses[] = $this->parseClause(trim($part));
        }

        return $clauses;
    }

    /**
     * @return list<string>
     */
    private function splitTopLevelAnd(string $expression): array
    {
        $parts = [];
        $current = '';
        $quote = null;
        $length = strlen($expression);

        for ($i = 0; $i < $length; $i++) {
            $char = $expression[$i];

            if ($quote !== null) {
                $current .= $char;
                if ($char === '\\' && $i + 1 < $length) {
                    $current .= $expression[++$i];
                } elseif ($char === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $quote = $char;
                $current .= $char;

                continue;
            }

            if ($char === '&' && $i + 1 < $length && $expression[$i + 1] === '&') {
                if (trim($current) === '') {
                    throw new InvalidArgumentException("Invalid '&&' placement in expression '{$expression}'.");
                }
                $parts[] = $current;
                $current = '';
                $i++;

                continue;
            }

            if ($char === '|' && $i + 1 < $length && $expression[$i + 1] === '|') {
                throw new InvalidArgumentException("Logical OR ('||') is not allowed in condition expression '{$expression}'.");
            }

            $current .= $char;
        }

        if ($quote !== null) {
            throw new InvalidArgumentException("Unterminated string literal in expression '{$expression}'.");
        }

        if (trim($current) === '') {
            throw new InvalidArgumentException("Trailing '&&' in expression '{$expression}'.");
        }

        $parts[] = $current;

        return $parts;
    }

    /**
     * @return array{type: 'unary'|'compare', root: 'inputs'|'cluster'|'requires', path: string, negate?: bool, operator?: '=='|'!=', literal?: string|int|float|bool|null}
     */
    private function parseClause(string $clause): array
    {
        if (str_contains($clause, '(') || str_contains($clause, ')')) {
            throw new InvalidArgumentException("Parentheses and calls are not allowed in condition '{$clause}'.");
        }

        if (preg_match('/^(inputs|cluster|requires)\.([A-Za-z0-9_.-]+)\s*(==|!=)\s*(.+)$/', $clause, $m) === 1) {
            /** @var 'inputs'|'cluster'|'requires' $root */
            $root = $m[1];
            /** @var '=='|'!=' $operator */
            $operator = $m[3];

            return [
                'type' => 'compare',
                'root' => $root,
                'path' => $m[2],
                'operator' => $operator,
                'literal' => $this->parseLiteral(trim($m[4]), $clause),
            ];
        }

        $negate = str_starts_with($clause, '!');
        $operand = ltrim($clause, "! \t");

        if (preg_match(self::OPERAND_PATTERN, $operand, $m) !== 1) {
            throw new InvalidArgumentException("Unsupported condition clause '{$clause}'. Expected inputs.<key>, cluster.<key> or requires.<key>.<field> comparison.");
        }

        /** @var 'inputs'|'cluster'|'requires' $root */
        $root = $m[1];

        return [
            'type' => 'unary',
            'root' => $root,
            'path' => $m[2],
            'negate' => $negate,
        ];
    }

    private function parseLiteral(string $raw, string $clause): string|int|float|bool|null
    {
        if (preg_match("/^'((?:[^'\\\\]|\\\\.)*)'$/", $raw, $m) === 1) {
            return stripcslashes($m[1]);
        }

        if (preg_match('/^"((?:[^"\\\\]|\\\\.)*)"$/', $raw, $m) === 1) {
            return stripcslashes($m[1]);
        }

        return match ($raw) {
            'true' => true,
            'false' => false,
            'null' => null,
            default => preg_match('/^-?\d+(?:\.\d+)?$/', $raw) === 1
                ? (str_contains($raw, '.') ? (float) $raw : (int) $raw)
                : throw new InvalidArgumentException("Invalid literal '{$raw}' in condition '{$clause}'."),
        };
    }

    /**
     * @param  array{type: 'unary'|'compare', root: 'inputs'|'cluster'|'requires', path: string, negate?: bool, operator?: '=='|'!=', literal?: string|int|float|bool|null}  $clause
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $cluster
     * @param  array<string, mixed>  $requires
     */
    private function evaluateClause(array $clause, array $inputs, array $cluster, array $requires): bool
    {
        $source = match ($clause['root']) {
            'inputs' => $inputs,
            'cluster' => $cluster,
            'requires' => $requires,
        };
        $actual = $this->resolvePath($source, $clause['path']);

        if ($clause['type'] === 'unary') {
            $truthy = $this->isTruthy($actual);

            return ($clause['negate'] ?? false) ? ! $truthy : $truthy;
        }

        $literal = $clause['literal'] ?? null;
        $equal = $this->valuesEqual($actual, $literal);

        return ($clause['operator'] ?? '==') === '==' ? $equal : ! $equal;
    }

    /**
     * @param  array<string, mixed>  $source
     */
    private function resolvePath(array $source, string $path): mixed
    {
        if (array_key_exists($path, $source)) {
            return $source[$path];
        }

        $current = $source;
        foreach (explode('.', $path) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }

        return $current;
    }

    private function isTruthy(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if ($value === null) {
            return false;
        }

        if (is_string($value)) {
            return $value !== '' && strtolower($value) !== 'false' && $value !== '0';
        }

        return (bool) $value;
    }

    private function valuesEqual(mixed $actual, string|int|float|bool|null $literal): bool
    {
        if ($actual === null || $literal === null) {
            return $actual === $literal;
        }

        if (is_bool($literal)) {
            return is_bool($actual) ? $actual === $literal : $this->isTruthy($actual) === $literal;
        }

        if (is_int($literal) || is_float($literal)) {
            return is_numeric($actual) && (float) $actual === (float) $literal;
        }

        return (string) $actual === $literal;
    }
}
