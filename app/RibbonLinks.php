<?php

namespace App;

class RibbonLinks
{
    public static function destination(string $path): string
    {
        $parts = parse_url(url($path));
        parse_str($parts['query'] ?? '',$query);
        ksort($query);
        return strtolower($parts['scheme'].'://'.$parts['host']).(isset($parts['port']) ? ':'.$parts['port'] : '')
            .(rtrim($parts['path'] ?? '/','/') ?: '/')
            .($query ? '?'.http_build_query($query) : '').(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }

    // Preserve the first section link and its icon, authorization and position.
    public static function groups(array $groups): array
    {
        $seen = $result = [];
        foreach ($groups as $caption=>$links) {
            foreach ($links as $path=>$link) {
                $key = self::destination($path);
                if (isset($seen[$key])) continue;
                $seen[$key] = true;
                $result[$caption][$path] = $link;
            }
        }
        return $result;
    }
}
