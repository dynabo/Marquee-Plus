## ADDED Requirements

### Requirement: Independent Plex owners
The application SHALL isolate the two Plex connections, galleries and logins when PLEX_SERVER_URL_2 is supplied.

#### Scenario: Independent Plex owners
- **WHEN** a visitor switches to the second server with login required
- **THEN** the first server login grants no access to the second gallery
