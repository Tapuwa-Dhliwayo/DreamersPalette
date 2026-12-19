<?php

namespace App\Services;

class EditorialDiff
{
    public static function paragraphs(array $chunk): array
    {
        $offset = $chunk['start'];
        $lines = [];
        foreach (explode("\n", $chunk['text']) as $line) {
            if (trim($line) !== '') {
                $lines[$offset] = rtrim($line, "\r");
            }
            $offset += mb_strlen($line) + 1;
        }

        return $lines;
    }

    private static function tokens(string $text): array
    {
        preg_match_all('/[\p{L}\p{N}\p{M}]+(?:[’\x27][\p{L}\p{M}]+)*|\h+|\X/u', $text, $matches);

        return $matches[0];
    }

    // Backtrack a longest common subsequence. Keep just one row of scores
    // and one byte of direction per pair, even for long paragraphs.
    private static function matches(array $left, array $right): array
    {
        $width = count($right);
        if (count($left) * $width > 4000000) {
            // Fall back to one visible paragraph replacement for pathological lines.
            return [];
        }
        $scores = array_fill(0, $width + 1, 0);
        $rows = [];
        foreach ($left as $token) {
            $row = '';
            $previous = $scores;
            foreach ($right as $j => $candidate) {
                if ($token === $candidate) {
                    $row .= '=';
                    $scores[$j + 1] = $previous[$j] + 1;

                    continue;
                }
                $row .= $previous[$j + 1] >= $scores[$j] ? '-' : '+';
                $scores[$j + 1] = max($previous[$j + 1], $scores[$j]);
            }
            $rows[] = $row;
        }
        $i = count($left);
        $j = $width;
        $pairs = [];
        while ($i && $j) {
            switch ($rows[$i - 1][$j - 1]) {
                case '=': $pairs[] = [--$i, --$j];
                    break;
                case '-': $i--;
                    break;
                case '+': $j--;
                    break;
                default: throw new \LogicException('Invalid diff direction.');
            }
        }

        return array_reverse($pairs);
    }

    public static function changes(int $offset, string $source, string $text): iterable
    {
        $left = self::tokens($source);
        $right = self::tokens($text);
        $pairs = self::matches($left, $right);
        $pairs[] = [count($left), count($right)];
        $i = $j = 0;
        foreach ($pairs as [$a,$b]) {
            $original = implode('', array_slice($left, $i, $a - $i));
            $replacement = implode('', array_slice($right, $j, $b - $j));
            $length = mb_strlen($original);
            if ($original !== $replacement) {
                yield ['start' => $offset, 'length' => $length, 'original' => $original, 'replacement' => $replacement];
            }
            $offset += $length + mb_strlen($left[$a] ?? '');
            $i = $a + 1;
            $j = $b + 1;
        }
    }
}
