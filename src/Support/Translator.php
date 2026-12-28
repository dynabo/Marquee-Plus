<?php

declare(strict_types=1);

namespace App\Support;

use App\Settings\SettingKey;
use App\Settings\SettingsStore;

/** Request-scoped language. Only interface strings enter this catalogue. */
final class Translator
{
    /** @var array<string,string> */
    private array $messages = [];

    public readonly string $language;

    public function __construct(SettingsStore $settings)
    {
        $this->language = $settings->string(SettingKey::Language) === 'fr' ? 'fr' : 'en';
        if ($this->language === 'fr') {
            /** @var array<string,string> $messages */
            $messages = json_decode((string) file_get_contents(__DIR__ . '/fr.json'), true, flags: JSON_THROW_ON_ERROR);
            $this->messages = $messages;
        }
    }

    /** @return array<string,string> */
    public function browserMessages(): array
    {
        return $this->messages;
    }

    public function text(string $value): string
    {
        if ($this->language === 'en' || $value === '') {
            return $value;
        }
        $key = trim($value);
        if (isset($this->messages[$key])) {
            return str_replace($key, $this->messages[$key], $value);
        }
        // Keep identifiers and interpolated server names intact.
        foreach ([
            '/^Connect and sign in to (.+) to copy posters\.$/u' => 'Connectez-vous à $1 pour copier les affiches.',
            '/^No unique imported match on (.+)\.$/u' => 'Aucune correspondance unique importée sur $1.',
            '/^Could not save the poster on (.+)\.$/u' => 'Impossible d’enregistrer l’affiche sur $1.',
            '/^Poster also applied to (.+)\.$/u' => 'Affiche également appliquée sur $1.',
            '/^Saved in the (.+) gallery. Plex did not confirm the update\.$/u' => 'Affiche enregistrée dans la galerie de $1. Plex n’a pas confirmé la mise à jour.',
            '/^Removed (\d+) orphaned posters?\.$/' => 'Affiches orphelines supprimées : $1.',
            '/^(\d+) movies? in this collection (?:is|are) now hidden from the wall\.$/' => 'Films de cette collection masqués sur le mur : $1.',
            '/^(\d+) movies? in this collection (?:is|are) now shown on the wall\.$/' => 'Films de cette collection affichés sur le mur : $1.',
            '/^Check (PLEX_SERVER_URL_[12]) and that the Plex server is running\.$/' => 'Vérifiez $1 et assurez-vous que le serveur Plex fonctionne.',
        ] as $pattern => $replacement) {
            if (preg_match($pattern, $key)) {
                return (string) preg_replace($pattern, $replacement, $key);
            }
        }
        if (preg_match('/^(Sort by |Sorted by )?(title|Title|date added|release|Date added|Release|A–Z|Z–A), (.+?)(?: — (?:activate|click) for (.+))?$/u', $key, $parts)) {
            $order = $this->text($parts[2]) . ', ' . $this->text($parts[3]);
            $prefix = match ($parts[1]) {
                'Sort by ' => 'Trier par ',
                'Sorted by ' => 'Tri par ',
                default => '',
            };

            return $prefix . $order . (isset($parts[4]) ? ' · Inverser le tri (' . $this->text($parts[4]) . ')' : '');
        }
        foreach ([
            'Keep the site title to %d characters or fewer.',
            'Enter a whole number between %d and %d.',
            'That file is too large. The maximum size is %s MB.',
            'Imported %d poster%s.', 'Skipped %d unchanged.', '%d could not be imported.',
            'Locked %d in Plex.', 'Unlocked %d in Plex.', '%d could not be locked in Plex.', '%d could not be unlocked in Plex.',
        ] as $format) {
            $pattern = strtr(preg_quote($format, '/'), ['%d' => '(\d+)', '%s' => '(s|[0-9.]+)?']);
            if (preg_match('/^' . $pattern . '$/', $key, $args)) {
                array_shift($args);

                return sprintf($this->messages[$format], ...$args);
            }
        }

        if (str_contains($key, '. ')) {
            $sentences = explode("\n", str_replace('. ', ".\n", $key));

            return implode(' ', array_map($this->text(...), $sentences));
        }
        return $value;
    }
}
