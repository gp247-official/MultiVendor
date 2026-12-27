<?php

namespace App\GP247\Plugins\MultiVendor\Support;

/**
 * Check for a URL a vendor types that the storefront prints into an `href`.
 *
 * WHY not GP247\Front\Support\ContentUrl: it exists only from gp247/front 3.16.1 while the
 * plugin runs on older ones, and it does not read HTML entities (see runsCode()).
 *
 * @aidlc-unit multi-vendor-pro
 * @aidlc-story US-multi-vendor-pro-user-text-safe-output
 * @aidlc-adr multi-vendor_user-text-safe-output
 */
final class LinkUrl
{
    /** Schemes a browser runs as code, or opens as a page of the caller's making. */
    private const CODE_SCHEMES = ['javascript:', 'vbscript:', 'data:'];

    /**
     * Whether following the URL would run code instead of opening a page.
     *
     * Entities are decoded first: Blade keeps an entity that is already in the text
     * (`javascript&#58;…`), so the browser would decode it into the scheme. Then every
     * control, format and space character is dropped, because browsers ignore them inside
     * a scheme. Text that is not valid UTF-8 counts as code (fail closed).
     *
     * @param string $url URL as typed or as stored.
     * @return bool
     */
    public static function runsCode(string $url): bool
    {
        $decoded = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $compact = preg_replace('/[\p{C}\p{Z}\s]+/u', '', $decoded);
        if ($compact === null) {
            return true;
        }
        $compact = strtolower($compact);
        foreach (self::CODE_SCHEMES as $scheme) {
            if (str_starts_with($compact, $scheme)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validation rule refusing such a URL.
     *
     * @return \Closure(string, mixed, \Closure): void
     */
    public static function rule(): \Closure
    {
        return static function (string $attribute, $value, \Closure $fail): void {
            if (is_string($value) && self::runsCode($value)) {
                $fail(gp247_language_render('multi_vendor.banner.url_runs_code'));
            }
        };
    }
}
