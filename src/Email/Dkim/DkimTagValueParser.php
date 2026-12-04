<?php

declare(strict_types=1);

namespace Infocyph\TalkingBytes\Email\Dkim;

final readonly class DkimTagValueParser
{
    /** @return array<string, string> */
    public static function parse(string $value): array
    {
        $parts = preg_split('/\s*;\s*/', trim($value)) ?: [];
        if (count($parts) > 32) {
            return [];
        }

        $tags = [];
        foreach ($parts as $part) {
            $pair = explode('=', $part, 2);
            if (count($pair) !== 2) {
                continue;
            }

            [$name, $tagValue] = $pair;
            $name = strtolower(trim($name));
            if ($name === '' || isset($tags[$name])) {
                return [];
            }

            $tags[$name] = trim($tagValue);
        }

        return $tags;
    }
}
