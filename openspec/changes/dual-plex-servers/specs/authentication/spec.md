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

### Requirement: Preserve existing installations
Marquee SHALL use the same credentials, galleries, and databases after container recreation when the same storage is attached. Protected updates SHALL stop before initializing missing data.

#### Scenario: An empty path is mounted during an update
- **WHEN** an operator requires existing data and a configured profile lacks its database or connection file
- **THEN** startup reports the missing files before serving an empty gallery

### Requirement: Direct server actions
Each server shortcut SHALL expose a menu for its own gallery and connection page.

#### Scenario: Managing the other connection
- **WHEN** a user opens the other server's connection from the dropdown
- **THEN** the browser requests that server's connection page directly, subject to its own authentication checks
