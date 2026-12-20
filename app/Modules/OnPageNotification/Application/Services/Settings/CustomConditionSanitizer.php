<?php

namespace Notifal\Modules\OnPageNotification\Application\Services\Settings;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Class CustomConditionSanitizer
 *
 * Sanitizes and validates the "Custom JavaScript Condition" of the custom
 * trigger. The condition is a single JavaScript expression that Notifal Pro
 * evaluates with `new Function('window', 'document', 'return (...)')`.
 *
 * The scanner understands string literals, so comment removal and
 * whitespace normalization never touch text inside quotes (for example
 * URLs such as 'https://...'). Comparison operators such as `<` and `>`
 * are kept, HTML tag stripping is not applied to JavaScript.
 *
 * @since 3.0.4
 * @author Hossein <hossein@notifal.com>
 * @package Notifal\Modules\OnPageNotification\Application\Services\Settings
 */
class CustomConditionSanitizer
{
    /**
     * Maximum accepted condition length in characters.
     *
     * @since 3.0.4
     */
    public const MAX_LENGTH = 4000;

    /**
     * Blocked patterns keyed by a stable rule id.
     *
     * Patterns are precise on purpose: `Function(` only as the constructor
     * (case sensitive, word boundary), `on...=` only as a handler
     * assignment and never as `==` or `===`.
     *
     * @since 3.0.4
     * @var array<string, string>
     */
    private const BLOCKED_PATTERNS = [
        'script_tag'           => '/<\s*\/?\s*script\b/i',
        'javascript_protocol'  => '/javascript\s*:/i',
        'eval'                 => '/\beval\s*\(/',
        'function_constructor' => '/\bFunction\s*\(/',
        'set_timeout'          => '/\bsetTimeout\s*\(/',
        'set_interval'         => '/\bsetInterval\s*\(/',
        'event_handler'        => '/\bon[a-z]+\s*=(?!=)/i',
    ];

    /**
     * Normalize a condition and return it, or an empty string when it is blocked.
     *
     * Behaves like the previous sanitizer for callers that only need a
     * string, use validate() first to show the reason to the admin.
     *
     * @since 3.0.4
     * @param string $code Raw condition.
     * @return string Normalized condition, or empty string.
     */
    public function sanitize(string $code): string
    {
        // Normalize first so the blocked check runs on what will be stored.
        $normalized = $this->normalize($code);

        // Stored conditions never contain a blocked pattern.
        return null === $this->findBlockedRule($normalized) ? $normalized : '';
    }

    /**
     * Return the id of the first rule that blocks the condition, or null when it is allowed.
     *
     * Ids: too_long, script_tag, javascript_protocol, eval, function_constructor,
     * set_timeout, set_interval, event_handler.
     *
     * @since 3.0.4
     * @param string $code Raw condition.
     * @return string|null
     */
    public function validate(string $code): ?string
    {
        // Empty conditions are handled by the trigger validity check, not here.
        $normalized = $this->normalize($code);
        if ('' === $normalized) {
            return null;
        }

        // Very long conditions are almost always pasted scripts.
        if (strlen($normalized) > self::MAX_LENGTH) {
            return 'too_long';
        }

        return $this->findBlockedRule($normalized);
    }

    /**
     * Remove comments and collapse whitespace outside string literals.
     *
     * @since 3.0.4
     * @param string $code Raw condition.
     * @return string
     */
    public function normalize(string $code): string
    {
        // Drop invalid UTF-8 and control characters other than whitespace.
        $code = function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8($code) : $code;
        $code = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $code);

        $out    = '';
        $length = strlen($code);
        $quote  = '';
        $space  = false;

        for ($i = 0; $i < $length; $i++) {
            $char = $code[$i];
            $next = $i + 1 < $length ? $code[$i + 1] : '';

            // Inside a string literal: copy as is, honour escapes, close on the same quote.
            if ('' !== $quote) {
                $out .= $char;
                if ('\\' === $char && '' !== $next) {
                    $out .= $next;
                    $i++;
                } elseif ($char === $quote) {
                    $quote = '';
                }
                continue;
            }

            // Line comment: skip to the end of the line.
            if ('/' === $char && '/' === $next) {
                $end   = strpos($code, "\n", $i);
                $i     = false === $end ? $length : $end - 1;
                $space = true;
                continue;
            }

            // Block comment: skip to the closing marker.
            if ('/' === $char && '*' === $next) {
                $end   = strpos($code, '*/', $i + 2);
                $i     = false === $end ? $length : $end + 1;
                $space = true;
                continue;
            }

            // Whitespace outside strings collapses into a single space.
            if (ctype_space($char)) {
                $space = true;
                continue;
            }

            // Emit one pending space between tokens.
            if ($space && '' !== $out) {
                $out .= ' ';
            }
            $space = false;

            // Opening quote of a string or template literal.
            if ('\'' === $char || '"' === $char || '`' === $char) {
                $quote = $char;
            }

            $out .= $char;
        }

        return trim($out);
    }

    /**
     * Translated admin message for a rule id returned by validate().
     *
     * @since 3.0.4
     * @param string $rule Rule id.
     * @return string
     */
    public function getMessage(string $rule): string
    {
        // Human readable names of the blocked constructs.
        $labels = [
            'script_tag'           => '<script>',
            'javascript_protocol'  => 'javascript:',
            'eval'                 => 'eval()',
            'function_constructor' => 'Function()',
            'set_timeout'          => 'setTimeout()',
            'set_interval'         => 'setInterval()',
            'event_handler'        => 'on...= (event handler assignment)',
        ];

        // Length limit has its own message.
        if ('too_long' === $rule) {
            /* translators: %d: maximum number of characters. */
            return sprintf(__('The custom JavaScript condition is too long. Keep it under %d characters.', 'notifal'), self::MAX_LENGTH);
        }

        $label = $labels[$rule] ?? $rule;

        /* translators: %s: blocked JavaScript construct, for example eval(). */
        return sprintf(__('The custom JavaScript condition was not saved because it contains %s, which is not allowed for security reasons. Remove it and keep the condition a single expression.', 'notifal'), $label);
    }

    /**
     * Find the first blocked rule that matches.
     *
     * @since 3.0.4
     * @param string $code Normalized condition.
     * @return string|null
     */
    private function findBlockedRule(string $code): ?string
    {
        foreach (self::BLOCKED_PATTERNS as $rule => $pattern) {
            if (preg_match($pattern, $code)) {
                return $rule;
            }
        }

        return null;
    }
}
