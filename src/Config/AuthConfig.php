<?php

declare(strict_types=1);

namespace App\Config;

use App\Settings\SettingKey;
use App\Settings\SettingsStore;
use App\Support\Env;

/**
 * Immutable authentication configuration, built once at bootstrap.
 *
 * The host controls whether browsers must sign in. The session duration comes
 * from the settings store, and Plex credentials live in the connection store.
 *
 * `AUTH_USERNAME`, `AUTH_PASSWORD`, and `AUTH_BYPASS` are no longer read here.
 * They are still reported to the user as retired — see
 * {@see \App\Settings\SupersededEnvironment}, which now owns that job for every
 * superseded variable rather than each configuration object carrying its own
 * flag for the ones it happened to know about.
 */
final class AuthConfig
{
    /**
     * The shortest session this will resolve, in seconds.
     *
     * A zero or negative duration would expire every session the instant it was
     * created, locking the install out of a login that is now the only way in.
     *
     * The floor lives here rather than in the store because it is a judgement
     * about what the value means, and the settings screen applies this same
     * constant — a value the screen accepted that bootstrap then corrected would
     * be a setting that silently does not stick.
     */
    public const MINIMUM_DURATION = 60;

    public function __construct(
        public readonly int $sessionDuration,
        public readonly bool $plexLoginRequired = true,
    ) {
    }

    public static function resolve(SettingsStore $store): self
    {
        return new self(
            sessionDuration: max(self::MINIMUM_DURATION, $store->int(SettingKey::SessionDuration)),
            plexLoginRequired: strtolower(trim(Env::str('PLEX_LOGIN_REQUIRED', 'true'))) !== 'false',
        );
    }
}
