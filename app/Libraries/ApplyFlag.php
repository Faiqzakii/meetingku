<?php

namespace App\Libraries;

final class ApplyFlag
{
    public static function parse(string $command, array $params): ?bool
    {
        $apply = $params === ['apply' => null];
        if (!$apply && $params !== []) {
            return null;
        }

        // Spark strips leading dashes and keeps only the last value of repeated options.
        $args = array_slice($_SERVER['argv'] ?? [], 1);
        if (in_array($command, $args, true) && $args !== ($apply ? [$command, '--apply'] : [$command])) {
            return null;
        }

        return $apply;
    }
}
