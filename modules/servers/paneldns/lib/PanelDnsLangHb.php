<?php

/**
 * LANG-01 (2.9.0): the texts a customer reads, in the customer's language.
 *
 * Every text is in lang/<language>.php as key => text; english.php decides which keys exist
 * and what they mean. A language without a file, a missing key and a broken file all give
 * English. ":word" in a text is a place the module fills in.
 *
 * The language is English until a customer's page calls set(). Pages for staff, logs and the
 * daily task stay English.
 */
final class PanelDnsLangHb
{
    const FALLBACK = 'english';

    /** Names and codes of languages => our file. HostBill's own names are not all documented. */
    const FILES = [
        'english' => 'english', 'en' => 'english',
        'german' => 'german', 'deutsch' => 'german', 'de' => 'german',
        'spanish' => 'spanish', 'espanol' => 'spanish', 'es' => 'spanish',
        'french' => 'french', 'francais' => 'french', 'fr' => 'french',
        'portuguese' => 'portuguese-pt', 'portuguese-pt' => 'portuguese-pt', 'pt' => 'portuguese-pt', 'pt-pt' => 'portuguese-pt',
        'portuguese-br' => 'portuguese-br', 'portuguese-brazil' => 'portuguese-br', 'portuguese-brazilian' => 'portuguese-br',
        'brazilian-portuguese' => 'portuguese-br', 'brazilian' => 'portuguese-br', 'pt-br' => 'portuguese-br',
    ];

    /** @var array<string,string>|null the texts in use; null = English, not read yet */
    private static ?array $texts = null;

    private static bool $english = true;

    /** The code of the language, for the page's `lang`. */
    private static string $code = 'en';

    /** @internal test seam: where the files are; null = the module's lang folder. */
    public static ?string $dir = null;

    /** Our file for a language's name or code; null when there is none. */
    public static function fileFor(string $language): ?string
    {
        $name = strtr(mb_strtolower(trim($language), 'UTF-8'), ['_' => '-', ' ' => '-', '(' => '', ')' => '', 'ñ' => 'n', 'ç' => 'c', 'ê' => 'e']);
        // de-at is German too; pt-br has its own entry.
        return self::FILES[$name] ?? (preg_match('/^([a-z]{2})-[a-z]{2}$/D', $name, $m) === 1 ? (self::FILES[$m[1]] ?? null) : null);
    }

    /** Use a language from here on. English when there is no file for it. */
    public static function set(string $language): void
    {
        $file          = self::fileFor($language) ?? self::FALLBACK;
        $own           = $file === self::FALLBACK ? [] : self::file($file);
        $english       = self::file(self::FALLBACK);
        self::$texts   = array_intersect_key($own, $english) + $english;
        self::$english = $own === [];
        self::$code    = self::$texts['html_lang'] ?? 'en';
    }

    /** Back to English. */
    public static function reset(): void
    {
        self::$texts   = null;
        self::$english = true;
        self::$code    = 'en';
    }

    /** Run something whose texts are for staff in English, whatever the page's language is. */
    public static function inEnglish(\Closure $do): mixed
    {
        $kept = [self::$texts, self::$english, self::$code];
        self::reset();
        try {
            return $do();
        } finally {
            [self::$texts, self::$english, self::$code] = $kept;
        }
    }

    /** @param array<string,string|int> $with values for the ":word" places */
    public static function t(string $key, array $with = []): string
    {
        if (self::$texts === null) {
            self::set(self::FALLBACK);
        }
        $places = [];
        foreach ($with as $name => $value) {
            $places[':' . $name] = (string) $value;
        }
        return strtr(self::$texts[$key] ?? '', $places);
    }

    public static function isEnglish(): bool
    {
        return self::$english;
    }

    public static function code(): string
    {
        return self::$code;
    }

    public static function number(int $n): string
    {
        return number_format($n, 0, '', self::t('thousands'));
    }

    /** @return array<string,string> [] when there is no such file, or it is broken */
    private static function file(string $name): array
    {
        $path = (self::$dir ?? dirname(__DIR__) . '/lang') . "/{$name}.php";
        if (!is_file($path)) {
            return [];
        }
        try {
            $texts = include $path;
        } catch (\Throwable $e) {
            return [];
        }
        return is_array($texts) ? array_filter($texts, static fn (mixed $v): bool => is_string($v) && $v !== '') : [];
    }
}
