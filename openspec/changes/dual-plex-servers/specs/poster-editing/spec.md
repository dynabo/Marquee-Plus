## ADDED Requirements

### Requirement: Confirmed poster copy
The application SHALL offer a copy only for a unique match accessible on the other server.

#### Scenario: Confirmed poster copy
- **WHEN** the user changes a poster and declines the copy
- **THEN** the other gallery and its Plex server remain unchanged

### Requirement: Centered copy confirmation
The gallery SHALL show a centered in-app dialog with the poster and destination before applying a copy.

#### Scenario: Dismissing a copy offer
- **WHEN** the visitor cancels the dialog or presses Escape
- **THEN** no copy is sent and the gallery remains usable
