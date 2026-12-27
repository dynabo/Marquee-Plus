## Why

Operators of trusted installations want to approve Marquee with the Plex server owner once and then manage posters from any browser on that installation.

## What Changes

- Add a Docker Compose switch for requiring a Plex login per browser.
- Keep owner verification for creating or renewing the persistent Plex connection.
- Allow the gallery and poster editing after setup when the operator explicitly disables the login.

## Capabilities

### Modified Capabilities

- `authentication`: Allow the operator to choose whether browsers require a Plex login after setup.

## Impact

The switch affects application routing and the Plex Connection screen. Existing installations default to requiring Plex login.
