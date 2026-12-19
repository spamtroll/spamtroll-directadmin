<?php
/**
 * Localization helpers for the DirectAdmin plugin panels.
 *
 * DirectAdmin passes the current account language in the LANGUAGE
 * environment variable to plugin scripts. The plugin ships its own
 * message catalogs under lang/<locale>.json and falls back to English
 * when the language is unknown or a key is missing.
 */

const SPAMTROLL_DEFAULT_LOCALE = 'en';

/**
 * Languages offered by DirectAdmin Evolution, keyed by their canonical
 * plugin locale codes. English is the source language and default.
 *
 * @return list<string>
 */
function spamtroll_available_locales(): array
{
    return [
        'en',
        'cs',
        'da',
        'de',
        'es',
        'fa',
        'fr',
        'hi',
        'hu',
        'it',
        'ja',
        'ko',
        'lt',
        'nl',
        'pl',
        'pt_BR',
        'sk',
        'sl',
        'sv',
        'th',
        'tr',
        'uk',
        'zh_Hant',
    ];
}

/**
 * Map an environment locale value to one of the shipped catalogs.
 * Returns null when the value is empty or not supported.
 */
function spamtroll_match_locale(?string $locale): ?string
{
    if ($locale === null) {
        return null;
    }

    $locale = trim($locale);
    if ($locale === '') {
        return null;
    }

    // LANGUAGE may contain a gettext-style colon-separated preference
    // list (for example "pl_PL:pl:en"); use the first supported entry.
    $normalized = str_replace([';', ','], ':', $locale);
    foreach (explode(':', $normalized) as $part) {
        $matched = spamtroll_match_locale_part($part);
        if ($matched !== null) {
            return $matched;
        }
    }
    return null;
}

/**
 * Match one locale token such as pl_PL.UTF-8, pt-BR or zh-Hant-TW.
 */
function spamtroll_match_locale_part(string $locale): ?string
{
    $candidate = trim($locale);
    if ($candidate === '') {
        return null;
    }

    // Drop encoding/modifier suffixes: pl_PL.UTF-8 -> pl_PL.
    $candidate = preg_replace('/[.@].*$/', '', $candidate) ?? $candidate;
    $candidate = str_replace('-', '_', $candidate);
    $lower = strtolower($candidate);

    if ($lower === 'c' || $lower === 'posix') {
        return null;
    }

    $aliases = [
        'en' => 'en',
        'en_us' => 'en',
        'en_gb' => 'en',
        'cs' => 'cs',
        'cs_cz' => 'cs',
        'da' => 'da',
        'da_dk' => 'da',
        'de' => 'de',
        'de_de' => 'de',
        'de_at' => 'de',
        'de_ch' => 'de',
        'es' => 'es',
        'es_es' => 'es',
        'fa' => 'fa',
        'fa_ir' => 'fa',
        'fa_af' => 'fa',
        'fr' => 'fr',
        'fr_fr' => 'fr',
        'hi' => 'hi',
        'hi_in' => 'hi',
        'hu' => 'hu',
        'hu_hu' => 'hu',
        'it' => 'it',
        'it_it' => 'it',
        'ja' => 'ja',
        'ja_jp' => 'ja',
        'ko' => 'ko',
        'ko_kr' => 'ko',
        'lt' => 'lt',
        'lt_lt' => 'lt',
        'nl' => 'nl',
        'nl_nl' => 'nl',
        'pl' => 'pl',
        'pl_pl' => 'pl',
        'pt' => 'pt_BR',
        'pt_br' => 'pt_BR',
        'pt_pt' => 'pt_BR',
        'ptbr' => 'pt_BR',
        'sk' => 'sk',
        'sk_sk' => 'sk',
        'sl' => 'sl',
        'sl_si' => 'sl',
        'sv' => 'sv',
        'sv_se' => 'sv',
        'th' => 'th',
        'th_th' => 'th',
        'tr' => 'tr',
        'tr_tr' => 'tr',
        'uk' => 'uk',
        'uk_ua' => 'uk',
        'ua' => 'uk',
        'zh_hant' => 'zh_Hant',
        'zh_tw' => 'zh_Hant',
        'zh_hk' => 'zh_Hant',
        'zh_mo' => 'zh_Hant',
        'zh_hant_tw' => 'zh_Hant',
        'zh_hant_hk' => 'zh_Hant',
        'zh_hant_mo' => 'zh_Hant',
    ];

    if (isset($aliases[$lower])) {
        return $aliases[$lower];
    }

    // Accept regional variants of the same language (es_MX -> es,
    // en_AU -> en). Generic "zh" is intentionally not mapped because
    // only Traditional Chinese (zh_Hant) is shipped.
    $base = explode('_', $lower)[0];
    $baseLanguages = [
        'en', 'cs', 'da', 'de', 'es', 'fa', 'fr', 'hi', 'hu', 'it',
        'ja', 'ko', 'lt', 'nl', 'pl', 'sk', 'sl', 'sv', 'th', 'tr', 'uk',
    ];
    if (in_array($base, $baseLanguages, true)) {
        return $base;
    }
    if ($base === 'pt') {
        return 'pt_BR';
    }

    return null;
}

/**
 * Canonical locale code, falling back to English.
 */
function spamtroll_normalize_locale(?string $locale): string
{
    return spamtroll_match_locale($locale) ?? SPAMTROLL_DEFAULT_LOCALE;
}

/**
 * Detect the panel locale from the DirectAdmin process environment.
 *
 * DirectAdmin passes the account language in LANGUAGE. Server-wide
 * LANG/LC_* values describe the operating system, not the account, so
 * an unknown or missing LANGUAGE falls back to English instead of
 * picking up the server locale.
 */
function spamtroll_detect_locale(): string
{
    $value = getenv('LANGUAGE');
    if (!is_string($value) || trim($value) === '') {
        return SPAMTROLL_DEFAULT_LOCALE;
    }
    return spamtroll_match_locale($value) ?? SPAMTROLL_DEFAULT_LOCALE;
}

/**
 * Load the merged catalog for a locale (English fallback plus locale overrides).
 *
 * @return array<string, string>
 */
function spamtroll_translations(?string $locale = null): array
{
    static $cache = [];

    $locale = spamtroll_normalize_locale($locale ?? spamtroll_detect_locale());
    if (isset($cache[$locale])) {
        return $cache[$locale];
    }

    $langDir = dirname(__DIR__) . '/lang';
    $base = spamtroll_load_catalog($langDir . '/en.json');
    if ($locale !== 'en') {
        $base = array_merge($base, spamtroll_load_catalog($langDir . '/' . $locale . '.json'));
    }
    $cache[$locale] = $base;
    return $cache[$locale];
}

/**
 * @return array<string, string>
 */
function spamtroll_load_catalog(string $path): array
{
    if (!is_readable($path)) {
        return [];
    }
    $content = @file_get_contents($path);
    if ($content === false) {
        return [];
    }
    $decoded = json_decode($content, true);
    if (!is_array($decoded)) {
        return [];
    }
    $catalog = [];
    foreach ($decoded as $key => $value) {
        if (is_string($key) && is_string($value) && $value !== '') {
            $catalog[$key] = $value;
        }
    }
    return $catalog;
}

/**
 * Translate a message key and replace {placeholder} tokens.
 *
 * @param array<string, string|int|float> $replace
 */
function spamtroll_t(string $key, array $replace = [], ?string $locale = null): string
{
    $catalog = spamtroll_translations($locale);
    $text = $catalog[$key] ?? $key;
    if ($replace === []) {
        return $text;
    }
    $pairs = [];
    foreach ($replace as $name => $value) {
        $pairs['{' . $name . '}'] = (string)$value;
    }
    return strtr($text, $pairs);
}

/**
 * HTML escape helper shared by the plugin panels.
 */
function spamtroll_h(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

/**
 * HTML lang attribute value for the selected locale.
 */
function spamtroll_html_lang(?string $locale = null): string
{
    return str_replace('_', '-', spamtroll_normalize_locale($locale ?? spamtroll_detect_locale()));
}

/**
 * Text direction for the selected locale.
 */
function spamtroll_html_dir(?string $locale = null): string
{
    return spamtroll_normalize_locale($locale ?? spamtroll_detect_locale()) === 'fa' ? 'rtl' : 'ltr';
}
