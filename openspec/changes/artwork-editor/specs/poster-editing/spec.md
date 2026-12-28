## ADDED Requirements

### Requirement: Independent artwork targets
The editor SHALL support file, URL, Plex and online selection for backgrounds and series sets, and distinguish episode thumbnails from backgrounds.

#### Scenario: Update an episode
- **WHEN** an editor applies an episode thumbnail to this server only
- **THEN** only the selected episode thumbnail on the active server changes

#### Scenario: Review a set
- **WHEN** an editor builds a series set
- **THEN** they can review and exclude items before applying it

### Requirement: Local import time
The scheduler SHALL respect the selected local hour on each server.

#### Scenario: Daily import
- **WHEN** the configured hour arrives
- **THEN** enabled libraries are imported once for that slot
