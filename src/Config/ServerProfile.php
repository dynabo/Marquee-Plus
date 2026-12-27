<?php

declare(strict_types=1);

namespace App\Config;

use App\Support\Env;

final readonly class ServerProfile
{
    public const SECOND_PATH = '/server-2';

    public string $prefix;
    public string $label;
    public string $urlKey;

    private function __construct(public bool $dual, public bool $second)
    {
        $this->prefix = $second ? self::SECOND_PATH : '';
        $this->urlKey = $second ? 'PLEX_SERVER_URL_2' : 'PLEX_SERVER_URL_1';
        $name = trim(Env::str($second ? 'PLEX_SERVER_NAME_2' : 'PLEX_SERVER_NAME', ''));
        $this->label = $name !== '' ? $name : ($second ? 'Server 2' : 'Server 1');
    }

    public static function primary(): self
    {
        return new self(trim(Env::str('PLEX_SERVER_URL_2', '')) !== '', false);
    }

    public function other(): self
    {
        if (!$this->dual) {
            throw new \LogicException('Second server is disabled.');
        }

        return new self(true, !$this->second);
    }
}
