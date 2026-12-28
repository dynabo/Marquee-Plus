<?php

declare(strict_types=1);

namespace App\Controller;

use App\Plex\PlexClient;
use App\Plex\PlexException;
use App\Plex\PlexFailureMessage;
use App\Plex\PlexLibrary;
use App\Poster\Wall\HiddenTitlesNotStored;
use App\Poster\Wall\WallVisibility;
use App\Settings\LogoUpload;
use App\Settings\SettingsForm;
use App\Settings\SettingsStore;
use App\Settings\SupersededEnvironment;
use App\Support\Flash;
use App\Support\LastCategory;
use App\Support\Session\SessionInterface;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Views\Twig;

/**
 * The settings screen: change the configuration without recreating the
 * container.
 *
 * Libraries are fetched with {@see PlexClient::allLibraries()} rather than
 * `libraries()`, and this is the only place in the application that does so.
 * The ordinary listing hides excluded libraries, which would make exclusion a
 * one-way door — the screen for undoing it could not see what to undo.
 *
 * A failed fetch is not a failed page. Configuration is what someone reaches for
 * when something is wrong, so a settings screen that needs a working Plex
 * connection would be unavailable exactly when it is wanted. The library section
 * explains itself and the rest of the form still saves.
 */
final class SettingsController
{
    public function __construct(
        private readonly Twig $twig,
        private readonly PlexClient $plex,
        private readonly SettingsForm $form,
        private readonly SettingsStore $store,
        private readonly SupersededEnvironment $superseded,
        private readonly PlexFailureMessage $plexMessage,
        private readonly Flash $flash,
        private readonly SessionInterface $session,
        private readonly WallVisibility $wallVisibility,
    ) {
    }

    public function show(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $values = $this->form->values();

        return $this->render($response, $values, []);
    }

    /**
     * Save, or re-render carrying what was typed.
     *
     * The libraries are fetched again here rather than trusted from the
     * submission. They bound which exclusions the save may change, so taking
     * them from the request would let the bound be set by the thing it bounds.
     * A server that has become unreachable between rendering and saving reports
     * nothing, which the merge reads as "change no exclusions" — the safe
     * direction.
     */
    public function save(ServerRequestInterface $request, ResponseInterface $response): ResponseInterface
    {
        $libraries = $this->libraries();

        $fields = self::fields($request->getParsedBody());
        $submission = $this->form->submit($fields, $libraries->titles);
        $errors = $submission->errors;
        $settings = $submission->settings;
        $file = $request->getUploadedFiles()['theme_logo'] ?? null;
        if (($fields['remove_logo'] ?? '') === '1') {
            $settings['theme_logo'] = '';
        } elseif ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            try {
                $settings['theme_logo'] = LogoUpload::encode($file);
                if ($errors !== []) {
                    $errors['theme_logo'] = 'Select your logo again after correcting the other fields.';
                }
            } catch (DomainException $e) {
                $errors['theme_logo'] = $e->getMessage();
            }
        }
        if ($errors !== []) {
            return $this->render($response, $submission->values, $errors, $libraries);
        }

        // A logo-only save must not round stored seconds and bytes to the
        // whole days and megabytes shown on the settings screen.
        if (isset($settings['theme_logo']) && !isset($fields[SettingsForm::FIELD_CLEAR_UNREPORTED])
            && $this->form->matchesCurrentValues($submission, $libraries->titles)) {
            $settings = ['theme_logo' => $settings['theme_logo']];
        }
        $this->store->setMany($settings);

        $show = $submission->values[SettingsForm::FIELD_WALL_SHOW] ?? [];
        try {
            $this->wallVisibility->showListed(is_array($show) ? $show : []);
            $this->flash->add('success', 'Settings saved.');
        } catch (HiddenTitlesNotStored) {
            $this->flash->add(
                'error',
                'Your settings were saved, but the titles you selected could not be put back on the '
                . 'Poster Wall. They are still hidden.',
            );
        }

        return $response->withHeader('Location', '/settings')->withStatus(302);
    }

    /**
     * @param array<string, string|bool|list<string>> $values
     * @param array<string, string>                   $errors
     */
    private function render(
        ResponseInterface $response,
        array $values,
        array $errors,
        ?SettingsLibraries $libraries = null,
    ): ResponseInterface {
        $libraries ??= $this->libraries();

        $excluded = $values[SettingsForm::FIELD_EXCLUDED] ?? [];

        return $this->twig->render($response, 'settings.html.twig', [
            'values' => $values,
            'errors' => $errors,
            'sort_options' => $this->form->sortOptions(),
            'import_timezone' => date_default_timezone_get(),
            'interval_options' => $this->form->intervalOptions(),
            'libraries' => $this->form->libraryChoices(
                $libraries->titles,
                is_array($excluded) ? $excluded : [],
            ),
            // Stored exclusions the server did not report — kept by the merge,
            // listed here so a stale one can be removed deliberately.
            'unreported_exclusions' => $this->form->unreportedExclusions($libraries->titles),
            'libraries_error' => $libraries->error,
            'hidden_titles' => $this->wallVisibility->hiddenTitles(),
            'plex_configured' => $this->plex->isConfigured(),
            // Relocated only. What replaced a retired variable is a different
            // sentence in a different place — see the connection screen.
            'superseded' => $this->superseded->relocatedNames(),
            'flash' => $this->flash->pull(),
            'back_url' => LastCategory::backUrl($this->session),
        ]);
    }

    /**
     * The parsed body as named fields.
     *
     * A parsed body is whatever the request carried; a form field has a name. A
     * numeric key cannot name one of these fields, so dropping those here means
     * the form works in field names alone.
     *
     * @return array<string, mixed>
     */
    private static function fields(mixed $body): array
    {
        if (!is_array($body)) {
            return [];
        }

        $fields = [];
        foreach ($body as $key => $value) {
            if (is_string($key)) {
                $fields[$key] = $value;
            }
        }

        return $fields;
    }

    private function libraries(): SettingsLibraries
    {
        if (!$this->plex->isConfigured()) {
            return new SettingsLibraries([], null);
        }

        try {
            return new SettingsLibraries(
                array_map(static fn (PlexLibrary $library): string => $library->title, $this->plex->allLibraries()),
                null,
            );
        } catch (PlexException $e) {
            return new SettingsLibraries([], $this->plexMessage->for($e));
        }
    }
}
