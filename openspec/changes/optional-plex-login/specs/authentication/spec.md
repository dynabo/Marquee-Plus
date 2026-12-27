## MODIFIED Requirements

### Requirement: Protected routes require authentication

The system SHALL require a valid authenticated session for protected routes when `PLEX_LOGIN_REQUIRED` is enabled. The login route, the routes that start and poll a Plex sign-in, the logout route, health, the web app manifest, static assets and Poster Wall routes SHALL remain accessible without authentication.

Polling SHALL report only the outcome of the requesting browser's authorization request.

#### Scenario: Unauthenticated access is redirected
- **WHEN** an unauthenticated user requests a protected route with login required
- **THEN** the system redirects to the login page

#### Scenario: Health and assets remain public
- **WHEN** an unauthenticated user requests `/health` or a static asset
- **THEN** the system serves the response without requiring authentication

#### Scenario: Signing in is reachable without a session
- **WHEN** an unauthenticated visitor starts or polls a Plex sign-in
- **THEN** the system serves the request rather than redirecting to login

#### Scenario: Polling discloses nothing but the outcome
- **WHEN** an unauthenticated visitor polls a sign-in
- **THEN** the response reports only the status of that authorization request

## ADDED Requirements

### Requirement: Optional browser login with persistent Plex connection

The system SHALL read `PLEX_LOGIN_REQUIRED` from the process environment at bootstrap. Only an explicit case-insensitive value of `false` SHALL disable the browser login.

With login disabled, library access SHALL require a server URL and a persisted Plex credential. Linking and renewal SHALL verify the owner without authenticating the browser. Writes SHALL require CSRF tokens. The disconnect action SHALL be unavailable.

#### Scenario: A new installation requires owner approval
- **WHEN** a visitor opens the gallery with login disabled and no Plex connection configured
- **THEN** Marquee shows the setup screen and verifies the owner before saving a credential

#### Scenario: A new browser uses an existing connection
- **WHEN** a visitor opens the gallery with login disabled and a configured Plex connection
- **THEN** Marquee allows reading and editing posters without a Plex login in that browser

#### Scenario: Authentication is re-enabled
- **WHEN** the operator enables login and a visitor lacks an authenticated session
- **THEN** Marquee requires Plex login before allowing access
