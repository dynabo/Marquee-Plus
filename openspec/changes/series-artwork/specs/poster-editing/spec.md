## ADDED Requirements

### Requirement: Search for series sets

The editor SHALL offer series sets from a show and its linked seasons, including related searches, and review the selection before changing posters.

#### Scenario: Series set selected from a season
- **WHEN** a user searches for a set on a linked season
- **THEN** the search uses its show and the review identifies the show and matching seasons

#### Scenario: User applies a selection
- **WHEN** the user applies the reviewed set
- **THEN** only selected posters are changed and copying to another server requires explicit consent

### Requirement: Plex backgrounds

The editor SHALL send validated background images only to the selected movie, show or season on the active Plex server.

#### Scenario: User confirms an image
- **WHEN** a user confirms a supported upload or public URL for a linked movie, show or season
- **THEN** Plex receives the background and an art lock request and the stored poster stays unchanged

#### Scenario: Invalid target or image
- **WHEN** the target is missing or excluded or the image is invalid
- **THEN** no artwork is written

### Requirement: Centered gallery and visible search reset

The gallery SHALL show eight centered posters per row on wide screens, adapt to narrower screens and highlight the search reset in the theme accent color.

#### Scenario: Wide screen with filtered results
- **WHEN** a desktop user searches a gallery
- **THEN** the reset action is yellow and a partial final row stays centered
