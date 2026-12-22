# Xophz Bulletin Board (`xophz-compass-bulletin-board`)

> **Category:** Trajectory · **Version:** 26.8.25

An enterprise-grade WordPress forum engine, topic dispatcher, and community board manager natively integrated with YouMeOS, the Noosphere Observer, and standard WordPress theme environments.

## Description

**Xophz Bulletin Board** provides out-of-the-box forum software built directly on WordPress primitives (Custom Post Types, Hierarchical Taxonomies, and Comment Threading). It acts as the single unified data engine powering:

- **The Noosphere Observer & Global Pulse:** Synchronized spheres (`noo/*`) and decentralized community pulse tracking.
- **YouMeOS Sparks:** Headless forum windows for Cafeteria ("Food for Thought"), Suggestion Box, and Lunch Room.
- **Standard WordPress Frontends:** Native REST API endpoints and shortcodes for non-app visitors.

## Core Capabilities

- **Topics & Boards Architecture:** Clean WP Admin UI for organizing hierarchical boards, categories, and discussion threads.
- **Term Metadata:** First-class support for custom FontAwesome icons (`board_icon`) and visual sort ordering (`board_order`).
- **REST Telemetry & Stats:** Aggregates reply counts, view counts, and latest activity timestamps across all boards and threads.
- **User Subscriptions:** User-level board synchronization persisted via `/wp-json/xophz-compass/v1/subscriptions`.
- **Pre-Seeded Namespaces:** Automated initialization for Noosphere (`noo`), Suggestion Box (`suggestion-box`), and Lunch Room (`lunch-room`).

## Requirements

- WordPress 5.8+, PHP 7.4+
- Compatible standalone or bundled with Xophz COMPASS

## REST API Endpoints

| Method | Route | Description |
|---|---|---|
| `GET` | `/wp-json/wp/v2/cafeteria_topic` | Query topic threads (supports pagination, search, board filters, `_embed`) |
| `POST` | `/wp-json/wp/v2/cafeteria_topic` | Create a new topic thread |
| `GET` | `/wp-json/wp/v2/cafeteria_board` | Query boards hierarchy and stats |
| `GET` | `/wp-json/xophz-compass/v1/subscriptions` | Retrieve user subscribed boards |
| `POST` | `/wp-json/xophz-compass/v1/subscriptions` | Update user subscribed boards |
| `GET` | `/wp-json/xophz-bulletin-board/v1/pulse` | Aggregated global activity pulse |
| `POST` | `/wp-json/xophz-bulletin-board/v1/reactions` | Toggle the member's reaction on a topic or reply (`target`: `topic`\|`reply`, `id`, `reaction`) |

## Reactions

Members react to topics and replies with one tap. Topics and their comments carry a `reactions` REST field, `{ counts: { like: 2 }, mine: ["like"] }`, so lists and threads get them with no extra request. Keys: `like`, `love`, `haha`, `wow`, `fire`, `cheer` (filter `xophz_bb_reaction_keys`). Each reaction is one `_xophz_reaction` meta row (`<user id>:<key>`), and the Global Pulse reports a topic's reaction total, counted from those rows, as `upvotes`. `xophz_bb_reaction_toggled` fires after each toggle.

## Two-Way Discord Forum Sync

Boards (`cafeteria_board`) can be mapped to Discord forum channels using the `discord_channel_id` term meta field in WP Admin (**Topics > Boards**).

- **Credentials (WP Connectors API):** Configure `Discord Forum Bot Token` (`discord_bot_token`) and `Discord Forum Webhook URL` (`discord_forum_webhook_url`) under **Settings > Connectors** (or via `DISCORD_BOT_TOKEN` / `DISCORD_FORUM_WEBHOOK_URL` environment variables or constants).
- **Inbound Sync:** WP-Cron polls active and recently archived threads every minute (`xophz_bb_discord_sync_cron`), importing new threads as `cafeteria_topic` posts and replies as WordPress comments. Authors are matched via Event Horizon's `discord_oauth_id` user meta; unlinked Discord users appear as guests.
- **Outbound Sync:** Publishing a `cafeteria_topic` in a mapped board creates a Discord forum thread via the Bot API; posting a reply mirrors it into the thread via the channel webhook with the member's display name and avatar.
- **Loop Prevention:** Synced topics and comments record `_discord_thread_id` and `_discord_message_id`, and inbound polling ignores messages originating from our own webhook ID.

## License

GPL-2.0+
