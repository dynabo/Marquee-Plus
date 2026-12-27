<?php

declare(strict_types=1);

namespace App\Plex\Connection;

use App\Auth\SessionAuthenticator;
use App\Config\AuthConfig;
use App\Config\ServerProfile;

/** Cached display information for one server. Never contacts Plex. */
final readonly class ServerBadge
{
    public string $name;
    public bool $connected;

    public function __construct(
        public ServerProfile $profile,
        AuthConfig $auth,
        SessionAuthenticator $session,
        PlexConnectionStatus $connection,
    ) {
        $visible = !$auth->plexLoginRequired || $session->hasLiveSession();
        $state = $visible ? $connection->current() : null;
        $this->connected = $state?->isConnected() ?? false;
        $this->name = $state?->serverName ?: $profile->label;
    }

    public function alongside(self $other): string
    {
        return $this->name === $other->name
            ? $this->name . ($this->profile->second ? ' (2)' : ' (1)')
            : $this->name;
    }
}
