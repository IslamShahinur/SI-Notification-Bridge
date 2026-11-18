# SI Notification Bridge

WordPress plugin that sends real-time event notifications to **Telegram** and **Slack**.
Two independent channel/event sets: **SI Insights** (site events) and **SI Commerce** (Easy Digital Downloads).

## Requirements

- WordPress 6.8+
- PHP 8.3+
- Easy Digital Downloads (optional, only for commerce events)

## Installation

**As a must-use plugin (recommended):** copy `si-notification-bridge.php` to `wp-content/mu-plugins/`.

**As a normal plugin:** copy the folder to `wp-content/plugins/` and activate it.

## Setup

1. Open **SI Bridge** in the WP admin menu.
2. Pick a tab (Insights or Plugin/Commerce), enter your channel credentials, save.
3. Choose which events to send, then use the test button to verify.

| Channel  | You need |
|----------|----------|
| Telegram | Bot API token (from @BotFather) and chat ID |
| Slack    | Incoming webhook URL |

## Events

- **Insights:** new user, new comment, post status change, failed login, user role change, PHP fatal errors
- **Commerce (EDD):** added to cart, completed purchase, payment status change, refund

## Security notes

- Credentials are stored in the WordPress options table. Never commit tokens or webhook URLs to this repo.
- Settings pages require the `manage_options` capability and nonces.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
