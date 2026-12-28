<?php

declare(strict_types=1);

namespace App\Settings;

/** UI-only settings stored alongside the site title in each server profile. */
final readonly class Appearance
{
    public const DEFAULTS = [
        'theme_background' => '#1c1e24',
        'theme_surface' => '#282a2d',
        'theme_accent' => '#e5a00d',
    ];

    /** @var array<string,string> */
    public array $colors;
    public string $logo;

    /** @param array<string,mixed> $stored */
    public function __construct(array $stored)
    {
        $colors = [];
        foreach (self::DEFAULTS as $field => $default) {
            $colors[$field] = self::hex($stored[$field] ?? null) ?? $default;
        }
        $this->colors = $colors;
        $logo = $stored['theme_logo'] ?? null;
        $bytes = is_string($logo) ? base64_decode($logo, true) : false;
        $this->logo = is_string($bytes) && str_starts_with($bytes, "\x89PNG\r\n\x1a\n") ? $bytes : '';
    }

    public static function hex(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^#?([a-f0-9]{6})$/iD', trim($value), $m)) {
            return null;
        }

        return '#' . strtolower($m[1]);
    }

    public function icon(string $prefix): string
    {
        if ($this->logo === '' && $this->colors === self::DEFAULTS) {
            return '/assets/favicon.svg';
        }

        $image = $this->logo !== '' ? $this->logo : implode('', $this->colors);

        return $prefix . '/brand-icon?v=' . substr(hash('sha256', $image), 0, 16);
    }

    /** @return array<string,string> */
    public function variables(): array
    {
        if ($this->colors === self::DEFAULTS) {
            return [];
        }
        $bg = $this->colors['theme_background'];
        $panel = $this->colors['theme_surface'];
        $accent = $this->colors['theme_accent'];
        $pageInk = $bg === self::DEFAULTS['theme_background'] ? '#e9e6df' : self::ink($bg);
        $panelInk = $panel === self::DEFAULTS['theme_surface'] ? '#e9e6df' : self::ink($panel);
        $buttonInk = self::ink($accent);

        return [
            'bg' => $bg, 'surface' => $panel, 'accent' => $accent,
            'ink' => $pageInk, 'panel-ink' => $panelInk, 'on-accent' => $buttonInk,
            'muted' => self::mix($bg, $pageInk, 0.72),
            'muted-on-chrome' => self::mix($bg, $pageInk, 0.83),
            'panel-muted' => self::mix($panel, $panelInk, 0.76),
            'accent-text' => self::readable($accent, $bg),
            'panel-accent' => self::readable($accent, $panel),
            'accent-dim' => self::mix($accent, $buttonInk === '#ffffff' ? '#000000' : '#ffffff', 0.15),
            'accent-hover' => self::mix($accent, $buttonInk === '#ffffff' ? '#000000' : '#ffffff', 0.1),
            'surface-2' => self::mix($panel, $panelInk, 0.07),
            'surface-3' => self::mix($panel, $panelInk, 0.13),
            'border' => self::mix($panel, $panelInk, 0.18),
            'border-strong' => self::mix($panel, $panelInk, 0.33),
            'chrome-tint' => $bg . 'f2',
            'wall-accent' => $accent, 'wall-bg' => $bg,
        ];
    }

    private static function luminance(string $color): float
    {
        $sum = 0.0;
        foreach ([1 => 0.2126, 3 => 0.7152, 5 => 0.0722] as $i => $weight) {
            $c = hexdec(substr($color, $i, 2)) / 255;
            $sum += $weight * ($c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4);
        }

        return $sum;
    }

    private static function ink(string $background): string
    {
        return self::luminance($background) > 0.179 ? '#000000' : '#ffffff';
    }

    /** Keep the chosen fill exact and adjust only text when contrast is low. */
    private static function readable(string $accent, string $background): string
    {
        $bg = self::luminance($background) + 0.05;
        $ink = self::ink($background);
        for ($i = 0; $i < 20; ++$i) {
            $candidate = self::mix($accent, $ink, $i / 20);
            $fg = self::luminance($candidate) + 0.05;
            if (max($fg, $bg) / min($fg, $bg) >= 4.5) {
                return $candidate;
            }
        }

        return $ink;
    }

    private static function mix(string $from, string $to, float $weight): string
    {
        $result = '#';
        foreach ([1, 3, 5] as $i) {
            $a = hexdec(substr($from, $i, 2));
            $b = hexdec(substr($to, $i, 2));
            $result .= sprintf('%02x', (int) round($a + ($b - $a) * $weight));
        }

        return $result;
    }
}
