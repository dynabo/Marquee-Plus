## ADDED Requirements

### Requirement: Background and thumbnail editing
The application SHALL restrict backgrounds to movies, shows and seasons and require consent before copying a background or episode thumbnail.

#### Scenario: Choose an episode
- **WHEN** a user chooses an episode from a show or season
- **THEN** the editor offers only the thumbnail and rejects episode background requests

#### Scenario: Copy an episode thumbnail
- **WHEN** the other server has a unique match for the series, season and episode and the user confirms both servers
- **THEN** the same thumbnail is sent to the matching episode after the active server accepts it
