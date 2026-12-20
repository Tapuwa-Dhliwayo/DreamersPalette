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
}
