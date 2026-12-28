<?php

namespace App\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A fully qualified domain name. Domains end up in nginx config, certificate
 * paths and (for apps deployed before the app-id naming) config file names,
 * so nothing but hostname characters may get through.
 */
class DomainName implements ValidationRule
{
    private const LABELS = '(?:[a-z0-9](?:[a-z0-9-]*[a-z0-9])?\.)+';

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! self::isValid($value)) {
            $fail('Please enter a valid domain (e.g., example.com or sub.example.com)');
        }
    }

    public static function isValid(string $domain): bool
    {
        return (bool) preg_match('/^'.self::LABELS.'(?:[a-z]{2,}|xn--[a-z0-9-]*[a-z0-9])$/iD', $domain);
    }

    /**
     * Looser check for names that already exist (stored before validation, or
     * read from a server): also accepts wildcards and numeric endings, but
     * still never a path separator, whitespace or a bare word like "default".
     */
    public static function isServerName(string $name): bool
    {
        return (bool) preg_match('/^(?:\*\.)?'.self::LABELS.'(?:[a-z0-9-]*[a-z0-9])$/iD', $name);
    }
}
