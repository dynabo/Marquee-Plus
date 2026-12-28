<?php

declare(strict_types=1);

namespace App\Controller;

use App\Config\AppConfig;
use App\Config\ServerProfile;
use App\Settings\SettingsStore;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Serves the web app manifest, named after the product rather than SITE_TITLE:
 * the install name is written to the device's home screen once and is not
 * re-read later, so it must not follow a per-install setting.
 */
final class ManifestController
{
    public function __construct(private readonly SettingsStore $store, private readonly ServerProfile $server)
    {
    }

    public function icon(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $appearance = $this->store->appearance();
        $bytes = $appearance->logo;
        $type = 'image/png';
        if ($bytes === '') {
            $type = 'image/svg+xml';
            $bytes = strtr((string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/favicon.svg'), [
                '#1c1e24' => $appearance->colors['theme_background'],
                '#e5a00d' => $appearance->variables()['accent-text'] ?? $appearance->colors['theme_accent'],
            ]);
        }
        $response->getBody()->write($bytes);

        return $response->withHeader('Content-Type', $type)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'no-cache');
    }

    public function __invoke(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $appearance = $this->store->appearance();
        $manifest = [
            'name' => AppConfig::APP_NAME,
            'short_name' => AppConfig::APP_NAME,
            'start_url' => '/',
            'scope' => '/',
            'display' => 'standalone',
            'background_color' => $appearance->colors['theme_background'],
            'theme_color' => $appearance->colors['theme_background'],
            'icons' => [
                [
                    'src' => '/assets/icons/icon-192.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/assets/icons/icon-512.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'any',
                ],
                [
                    'src' => '/assets/icons/icon-192-maskable.png',
                    'sizes' => '192x192',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
                [
                    'src' => '/assets/icons/icon-512-maskable.png',
                    'sizes' => '512x512',
                    'type' => 'image/png',
                    'purpose' => 'maskable',
                ],
            ],
        ];

        if ($appearance->logo !== '') {
            $manifest['icons'] = [[
                'src' => $appearance->icon($this->server->prefix),
                'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any',
            ]];
        }
        $response->getBody()->write(json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $response->withHeader('Content-Type', 'application/manifest+json');
    }
}
