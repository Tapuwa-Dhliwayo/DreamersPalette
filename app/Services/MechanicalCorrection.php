<?php

namespace App\Services;

/** No model output supplies the replacement. The source and these rules determine it. */
final class MechanicalCorrection
{
    private const TYPOS = [
        'teh' => 'the', 'adn' => 'and', 'recieve' => 'receive', 'recieved' => 'received',
        'seperate' => 'separate', 'definately' => 'definitely', 'occured' => 'occurred',
        'untill' => 'until', 'becuase' => 'because', 'wierd' => 'weird',
    ];

    public static function replacement(string $source, int $start, string $original, string $category): ?string
    {
        if ($start < 0 || $original === '' || mb_substr($source, $start, mb_strlen($original)) !== $original) {
            return null;
        }
        $before = $start ? mb_substr($source, $start - 1, 1) : '';
        $after = mb_substr($source, $start + mb_strlen($original), 1);
        if (preg_match('/[\r\n\t\\\\`*_~\[\]<>|#{}]/u', $before.$after)) {
            return null;
        }

        return match ($category) {
            'spelling' => self::spelling($before, $original, $after),
            'spacing' => preg_match('/^ {2,8}$/D', $original) && $before !== '' && $after !== ''
                && ! preg_match('/\s/u', $before.$after) ? ' ' : null,
            'punctuation' => match ($original) {
                ',,' => ',',
                ' ,' => ',',
                ' .' => '.',
                default => null,
            },
            default => null,
        };
    }

    private static function spelling(string $before, string $word, string $after): ?string
    {
        if (preg_match('/[\p{L}\p{M}\p{N}’\x27-]/u', $before.$after)) {
            return null;
        }
        $lower = strtolower($word);
        $correct = self::TYPOS[$lower] ?? null;
        if (! $correct) {
            return null;
        }

        return match ($word) {
            $lower => $correct,
            ucfirst($lower) => ucfirst($correct),
            strtoupper($lower) => strtoupper($correct),
            default => null,
        };
    }

    public static function verified(string $source, array $finding): bool
    {
        return $finding['kind'] !== 'concern'
            && $finding['length'] === mb_strlen($finding['original'])
            && is_string($finding['replacement'])
            && self::replacement($source, $finding['start'], $finding['original'], $finding['category']) === $finding['replacement'];
    }
}
