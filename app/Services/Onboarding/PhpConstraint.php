<?php

namespace App\Services\Onboarding;

/** Whether a PHP minor version such as 8.5 can run what composer.json asks for in `require.php`. */
final class PhpConstraint
{
    public static function allows(string $constraint, string $version): bool
    {
        foreach (preg_split('/\s*\|\|?\s*/', trim($constraint)) ?: [] as $alternative) {
            if (self::allowsAll($alternative, $version)) {
                return true;
            }
        }

        return false;
    }

    private static function allowsAll(string $constraints, string $version): bool
    {
        // "8.2 - 8.4" is a range, and ">= 8.2" is one constraint.
        $constraints = (string) preg_replace('/(\S+)\s+-\s+(\S+)/', '>=$1 <=$2', $constraints);
        $constraints = (string) preg_replace('/([<>=!~^])\s+/', '$1', $constraints);

        foreach (preg_split('/[\s,]+/', trim($constraints), flags: PREG_SPLIT_NO_EMPTY) ?: [] as $constraint) {
            if (! self::allowsOne($constraint, $version)) {
                return false;
            }
        }

        return true;
    }

    private static function allowsOne(string $constraint, string $version): bool
    {
        if (preg_match('/^(\^|~|>=|<=|>|<|!=|=)?v?(\d+)(?:\.(\d+|\*|x))?(?:\.(\d+|\*|x))?/', $constraint, $m) !== 1) {
            return true; // `*`, or a form this doesn't know: the build will tell.
        }

        $operator = $m[1];
        $major = $m[2];
        $minor = $m[3] ?? '';
        $hasMinor = $minor !== '' && ctype_digit($minor);
        $hasPatch = ctype_digit($m[4] ?? '');
        $wanted = $major.'.'.($hasMinor ? $minor : '0');
        $sameMajor = explode('.', $version)[0] === $major;
        $atLeast = version_compare($version, $wanted, '>=');

        // Versions here are minors: 8.5 stands for its newest patch, so a patch bound never rules it out.
        return match ($operator) {
            '^' => $sameMajor && $atLeast,
            '~' => $hasPatch ? $version === $wanted : $sameMajor && $atLeast,
            '>=', '>' => $atLeast,
            '<' => version_compare($version, $wanted, $hasPatch && $m[4] !== '0' ? '<=' : '<'),
            '<=' => version_compare($version, $wanted, '<='),
            '!=' => $hasPatch || $version !== $wanted,
            default => $hasMinor ? $version === $wanted : $sameMajor,
        };
    }
}
