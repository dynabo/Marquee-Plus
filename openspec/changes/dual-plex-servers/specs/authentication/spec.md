## ADDED Requirements

### Requirement: Independent Plex owners
The application SHALL isolate the two Plex connections, galleries and logins when PLEX_SERVER_URL_2 is supplied.

#### Scenario: Independent Plex owners
- **WHEN** a visitor switches to the second server with login required
- **THEN** the first server login grants no access to the second gallery

### Requirement: Server selection in the header
The header SHALL show both server names on the right, with the selected server highlighted like the Wall action.

#### Scenario: Switching to another gallery
- **WHEN** a user selects the other server name
- **THEN** its gallery or sign-in page opens and its name is highlighted
