# Changelog

All notable changes to the Xophz Compass Bulletin Board plugin are documented in this file.

## [2026-12-21]

### Added
- **Forum signatures (`includes/class-xophz-compass-bulletin-board-signatures.php`, #8086)**: Adds the `hall_signature` user meta. It is plain text, at most two lines and 200 characters, and only someone who can edit that user may write it, through `wp/v2/users/me`. Topics and comments carry the author's signature as an `author_signature` REST field.
