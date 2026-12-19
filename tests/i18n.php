<?php
/**
 * Checks DirectAdmin locale detection, translation lookup and the
 * completeness of the shipped language catalogs.
 *
 *   php tests/i18n.php
 */

require_once __DIR__ . '/../lib/i18n.php';

$pass = 0;
$fail = 0;

function check(string $label, bool $condition, string $detail = ''): void
{
    global $pass, $fail;
    if ($condition) {
        $pass++;
        printf("  ok   %s\n", $label);
        return;
    }
    $fail++;
    printf("  FAIL %s%s\n", $label, $detail !== '' ? " ($detail)" : '');
}

function placeholders(string $text): array
{
    preg_match_all('/\{[a-z0-9_]+\}/', $text, $matches);
    $found = array_values(array_unique($matches[0]));
    sort($found);
    return $found;
}

// Locale normalization and DirectAdmin language variants.
$normalization = [
    'pl' => 'pl',
    'pl_PL.UTF-8' => 'pl',
    'pl-PL' => 'pl',
    'pl_PL:pl:en' => 'pl',
    'xx:pl:en' => 'pl',
    'pt_BR.UTF-8' => 'pt_BR',
    'pt-BR' => 'pt_BR',
    'zh-Hant' => 'zh_Hant',
    'zh_Hant' => 'zh_Hant',
    'zh-Hant-TW' => 'zh_Hant',
    'zh_TW' => 'zh_Hant',
    'de_DE.UTF-8' => 'de',
    'es_MX' => 'es',
    'fr_CA' => 'fr',
    'fr_FR' => 'fr',
    'en_AU' => 'en',
    'zh_CN' => 'en',
    'uk_UA' => 'uk',
    'en_US.UTF-8' => 'en',
    'C.UTF-8' => 'en',
    'POSIX' => 'en',
    'xx_YY' => 'en',
    '' => 'en',
];
foreach ($normalization as $input => $expected) {
    check("normalize {$input} -> {$expected}", spamtroll_normalize_locale($input) === $expected, spamtroll_normalize_locale($input));
}
check('normalize null -> en', spamtroll_normalize_locale(null) === 'en');

// DirectAdmin passes the account language through LANGUAGE. The server
// locale (LANG/LC_*) must not override an unknown account language.
$envVariables = ['LANGUAGE', 'LC_ALL', 'LC_MESSAGES', 'LANG'];
$oldEnv = [];
foreach ($envVariables as $variable) {
    $oldEnv[$variable] = getenv($variable);
}
$setEnv = static function (string $variable, ?string $value): void {
    if ($value === null) {
        putenv($variable);
        return;
    }
    putenv($variable . '=' . $value);
};
putenv('LC_ALL');
putenv('LC_MESSAGES');
putenv('LANG=cs_CZ.UTF-8');
putenv('LANGUAGE=pl_PL.UTF-8');
check('detect LANGUAGE=pl_PL.UTF-8 -> pl', spamtroll_detect_locale() === 'pl');
putenv('LANGUAGE=zh-Hant-TW');
check('detect LANGUAGE=zh-Hant-TW -> zh_Hant', spamtroll_detect_locale() === 'zh_Hant');
putenv('LANGUAGE=xx:pl:en');
check('detect LANGUAGE=xx:pl:en -> pl', spamtroll_detect_locale() === 'pl');
putenv('LANGUAGE=C.UTF-8');
check('detect C LANGUAGE ignores server LANG', spamtroll_detect_locale() === 'en');
putenv('LANGUAGE=xx_YY');
check('detect unsupported LANGUAGE ignores server LANG', spamtroll_detect_locale() === 'en');
putenv('LANGUAGE');
putenv('LANG=pl_PL.UTF-8');
check('detect missing LANGUAGE ignores server LANG', spamtroll_detect_locale() === 'en');
foreach ($oldEnv as $variable => $value) {
    $setEnv($variable, $value === false ? null : $value);
}

// HTML lang/dir attributes.
check('html lang pl', spamtroll_html_lang('pl') === 'pl');
check('html lang pt_BR -> pt-BR', spamtroll_html_lang('pt_BR') === 'pt-BR');
check('html lang zh_Hant -> zh-Hant', spamtroll_html_lang('zh_Hant') === 'zh-Hant');
check('Persian direction is rtl', spamtroll_html_dir('fa') === 'rtl');
check('Polish direction is ltr', spamtroll_html_dir('pl') === 'ltr');
check('English direction is ltr', spamtroll_html_dir('en') === 'ltr');

// Message lookup and placeholders.
check('English dashboard label', spamtroll_t('nav.dashboard', [], 'en') === 'Dashboard');
check('unknown key returns key', spamtroll_t('missing.translation.key', [], 'en') === 'missing.translation.key');
check(
    'placeholder replacement',
    spamtroll_t('msg.connection_failed', ['error' => 'boom'], 'en') === 'Connection failed: boom',
    spamtroll_t('msg.connection_failed', ['error' => 'boom'], 'en')
);
check('html escaping helper', spamtroll_h('<tag attr="x">') === '&lt;tag attr=&quot;x&quot;&gt;');
check('unknown locale falls back to English catalog', spamtroll_t('nav.dashboard', [], 'xx_YY') === 'Dashboard');

// Catalog completeness: every shipped language has the same keys and
// the same placeholder tokens as English.
$langDir = dirname(__DIR__) . '/lang';
$enCatalog = spamtroll_load_catalog($langDir . '/en.json');
check('English catalog loads', $enCatalog !== []);
$enKeys = array_keys($enCatalog);
sort($enKeys);

$locales = spamtroll_available_locales();
check('English is the first/default locale', ($locales[0] ?? null) === 'en');
$catalogFiles = glob($langDir . '/*.json');
$catalogLocales = [];
foreach (is_array($catalogFiles) ? $catalogFiles : [] as $path) {
    $catalogLocales[] = basename($path, '.json');
}
sort($catalogLocales);
$expectedLocales = $locales;
sort($expectedLocales);
check('lang directory has exactly the supported catalogs', $catalogLocales === $expectedLocales, implode(',', $catalogLocales));
foreach ($locales as $locale) {
    $path = $langDir . '/' . $locale . '.json';
    check("{$locale}.json exists", is_readable($path));
    if (!is_readable($path)) {
        continue;
    }
    $raw = (string)file_get_contents($path);
    $decoded = json_decode($raw, true);
    check("{$locale}.json is valid JSON object", is_array($decoded), json_last_error_msg());
    if (!is_array($decoded)) {
        continue;
    }
    $catalog = spamtroll_load_catalog($path);
    $keys = array_keys($catalog);
    sort($keys);
    check("{$locale}.json has the same keys as English", $keys === $enKeys, 'missing=' . implode(',', array_diff($enKeys, $keys)) . ' extra=' . implode(',', array_diff($keys, $enKeys)));
    check("{$locale}.json has no empty values", count($catalog) === count($decoded));
    foreach ($enCatalog as $key => $english) {
        if (!isset($catalog[$key])) {
            continue;
        }
        $expectedTokens = placeholders($english);
        $actualTokens = placeholders($catalog[$key]);
        if ($expectedTokens !== $actualTokens) {
            check("{$locale} placeholders for {$key}", false, implode(',', $actualTokens) . ' != ' . implode(',', $expectedTokens));
        }
    }
}

printf("\npassed: %d  failed: %d\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
