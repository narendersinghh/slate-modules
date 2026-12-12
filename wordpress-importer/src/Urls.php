<?php
declare(strict_types=1);

namespace SlateModules\WpImport;

/**
 * Addresses of the old site → the new one, in any text: plain, JSON-escaped (https:\/\/) and double-escaped,
 * with or without www, http or https or protocol-relative. The host must end there, so example.com does not
 * match example.com.au or example.community.
 */
final class Urls
{
    /** Regex (without delimiters' flags) matching the old origin; group 1 holds the slash escaping. */
    public static function pattern(string $origin): ?string
    {
        $p = parse_url(trim($origin));
        $host = strtolower(preg_replace('/^www\./i', '', (string)($p['host'] ?? '')));
        if ($host === '') {
            return null;
        }
        $port = isset($p['port']) ? ':' . $p['port'] : '';
        return '~(?:https?:)?(\\\\*/)\\\\*/(?:www\.)?' . preg_quote($host . $port, '~') . '(?![\w-]|\.[a-z0-9]|:\d)~i';
    }

    /** Point every absolute address of $origin in $text at $to (default: this site). */
    public static function toSite(string $text, string $origin, ?string $to = null): string
    {
        $re = $text !== '' ? self::pattern($origin) : null;
        if ($re === null || !preg_match($re, $text)) {
            return $text;
        }
        $to = rtrim($to ?? site_url(), '/');
        return (string)preg_replace_callback($re, static fn($m) => str_replace('/', $m[1], $to), $text);
    }

    /** The same, inside arrays (custom fields, SEO, JSON documents); keys are kept. */
    public static function deep(mixed $v, string $origin, ?string $to = null): mixed
    {
        if (is_string($v)) {
            return self::toSite($v, $origin, $to);
        }
        if (is_array($v)) {
            foreach ($v as $k => $x) {
                $v[$k] = self::deep($x, $origin, $to);
            }
        }
        return $v;
    }
}
