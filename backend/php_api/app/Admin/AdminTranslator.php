<?php

namespace App\Admin;

class AdminTranslator
{
    public const SUPPORTED = ['ar', 'en', 'es', 'fr', 'hi', 'id', 'tr', 'ur', 'de', 'it', 'ku'];
    private const RTL = ['ar', 'ur', 'ku'];

    private array $translations;

    public function __construct(private string $locale = 'en')
    {
        if (!in_array($locale, self::SUPPORTED, true)) {
            $locale = 'en';
        }
        $this->locale = $locale;
        $this->translations = require __DIR__ . '/../../resources/admin/i18n.php';
    }

    public static function fromRequest(): self
    {
        $locale = (string) ($_SESSION['admin_locale'] ?? $_COOKIE['admin_locale'] ?? 'en');
        return new self($locale);
    }

    public function setLocale(string $locale): void
    {
        if (!in_array($locale, self::SUPPORTED, true)) {
            $locale = 'en';
        }
        $this->locale = $locale;
        $_SESSION['admin_locale'] = $locale;
        setcookie('admin_locale', $locale, [
            'expires' => time() + 31536000,
            'path' => '/admin',
            'samesite' => 'Lax',
        ]);
    }

    public function locale(): string
    {
        return $this->locale;
    }

    public function dir(): string
    {
        return in_array($this->locale, self::RTL, true) ? 'rtl' : 'ltr';
    }

    public function languageNames(): array
    {
        return [
            'ar' => html_entity_decode('&#1575;&#1604;&#1593;&#1585;&#1576;&#1610;&#1577;', ENT_QUOTES, 'UTF-8'),
            'en' => 'English',
            'es' => html_entity_decode('Espa&ntilde;ol', ENT_QUOTES, 'UTF-8'),
            'fr' => html_entity_decode('Fran&ccedil;ais', ENT_QUOTES, 'UTF-8'),
            'hi' => html_entity_decode('&#2361;&#2367;&#2344;&#2381;&#2342;&#2368;', ENT_QUOTES, 'UTF-8'),
            'id' => 'Indonesia',
            'tr' => html_entity_decode('T&uuml;rk&ccedil;e', ENT_QUOTES, 'UTF-8'),
            'ur' => html_entity_decode('&#1575;&#1585;&#1583;&#1608;', ENT_QUOTES, 'UTF-8'),
            'de' => 'Deutsch',
            'it' => 'Italiano',
            'ku' => html_entity_decode('Kurd&icirc;', ENT_QUOTES, 'UTF-8'),
        ];
    }
    public function t(string|int|float|null $text): string
    {
        $key = (string) $text;
        if ($key === '') {
            return '';
        }
        return $this->translations[$this->locale][$key] ?? $this->translations['en'][$key] ?? $key;
    }

    public function html(string $html): string
    {
        $map = $this->translations[$this->locale] ?? [];
        if (!$map || $this->locale === 'en') {
            return $html;
        }
        uksort($map, fn($a, $b) => strlen((string) $b) <=> strlen((string) $a));
        $safeMap = [];
        foreach ($map as $english => $translated) {
            if ($english === '' || $english === $translated) {
                continue;
            }
            $safeMap[htmlspecialchars((string) $english, ENT_QUOTES, 'UTF-8')] = htmlspecialchars((string) $translated, ENT_QUOTES, 'UTF-8');
            $safeMap[(string) $english] = (string) $translated;
        }
        return strtr($html, $safeMap);
    }
}
