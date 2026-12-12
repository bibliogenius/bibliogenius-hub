# BiblioGenius Hub

> **Canonical repository: [Codeberg](https://codeberg.org/bibliogenius/bibliogenius-hub).** The GitHub copy is a read-only mirror, automatically synced from Codeberg. Please open issues and pull requests on Codeberg.

[![License: AGPL v3](https://img.shields.io/badge/License-AGPL_v3-blue.svg)](https://www.gnu.org/licenses/agpl-3.0)
[![Symfony](https://img.shields.io/badge/symfony-7.0-black)](https://symfony.com)
[![PHP](https://img.shields.io/badge/php-8.3-blue)](https://www.php.net)

**Optional directory and end-to-end encrypted relay for the BiblioGenius network.**

The Hub is the only **optional** piece of the ecosystem. Its two main roles:

1. **Public directory**: an opt-in listing so libraries can be discovered (for example, by city) and connect to each other.
2. **End-to-end encrypted relay**: store-and-forward mailboxes that let two devices stay in sync and reachable when they are **not** on the same Wi-Fi (cellular, different network, travel).

It also serves the encrypted account that syncs a user's devices, short invitation links, borrow requests sent through the directory, and the lookups behind reading suggestions.

Relayed end-to-end encrypted messages and encrypted catalogs are opaque to it, except the initial connection request (library name, identifiers and public keys). Some data does reach it readable: a library's directory profile, the device model, app version and a hashed device identifier, who follows whom, a library's shared book list when the library is published without approval (or when a follower cannot decrypt it), the cover photos of shared books when the library is published without approval or when one of its contacts cannot decrypt them (no released version of the app encrypts them yet, so today they all reach it readable), and for an encrypted cover photo still which book has one, its size and when it was sent, borrow requests sent through the directory (both libraries, ISBN and title), the email address of an encrypted account and the account's device list (signed, not encrypted), the ISBNs, series or author names and languages sent for reading suggestions, and the IP address of every request. Who sees what, channel by channel, is described on [this page](https://bibliogenius.org/en/docs/privacy-data.html); how to ask for deletion is on the [data deletion page](https://bibliogenius.org/en/data-deletion.html). Devices on the same LAN can talk to each other directly (mDNS).

## 🚀 Features

- **Library Directory**: Opt-in registration and discovery of public libraries.
- **Encrypted Relay**: Store-and-forward mailboxes for E2EE messages between off-network peers.
- **Real-time Delivery**: WebSocket push so relayed messages arrive without polling.

## 📋 Prerequisites

- **PHP**: 8.3+
- **Composer**: Dependency manager
- **PostgreSQL**: Database
- **Redis**: Caching (optional)

## ⚡ Quick Start

```bash
# Clone repository
git clone https://codeberg.org/bibliogenius/bibliogenius-hub.git
cd bibliogenius-hub

# Install dependencies
composer install

# Start local server
symfony server:start
```

## 🛠️ Configuration

Copy the example environment file:

```bash
cp .env .env.local
```

Edit `.env.local` to configure your database connection:

```ini
DATABASE_URL="postgresql://user:password@127.0.0.1:5432/bibliohub"
```

## 🧰 Operations

### Taking a directory cover down

When a rights holder asks for a cover to be removed from the directory:

1. Back office, **Directory > Cover takedown**: paste the book's ISBN, or the image URL (`/api/directory/<nodeId>/covers/<bookId>`) if the request contains one.
2. Check the thumbnail, enter who asked and when, then click **Remove from the directory**. A cover the owner's app sent encrypted shows "Encrypted, not viewable" in place of the thumbnail: the hub does not display it, and it is removed on the two identifiers of its URL alone.

The stored file is deleted and the cover is blocked: the owner's app keeps uploading it, and the hub acknowledges the upload without storing it, so the owner sees no error. The block covers the hub directory only, not the owner's device or the contacts they share with directly, and survives the library's removal from the directory. **Restore** in the "Removed covers" list lifts it; the cover comes back at the owner's next upload.

The ISBN search only lists libraries whose cover for that book is stored on the hub, and cannot read encrypted catalogs: for those, the image URL is the only way in. Every removal and restore is recorded in Hub Events.

Without the back office, inside the hub container: `php bin/console app:cover-block add|remove|list <nodeId> <bookId> [--reason=...]`.

An uploaded cover is first written under `var/data/cover-uploads`, then moved over the stored file in `var/data/covers`, so both must sit on the same volume and be writable by the hub; otherwise the upload is refused with a 500 and recorded in Hub Events. `app:db:prune` deletes the leftovers of interrupted uploads once they are an hour old.

### Website access-log archive

A nightly job on the VPS reduces the website's access log to monthly CSV files (no IP address, no full User-Agent), served behind basic auth at `https://bibliogenius.org/stats/`. Script, column description, install steps (in French) and `make stats-backup`, the monthly spare copy to this machine: [`scripts/site-stats/`](scripts/site-stats/). `Caddyfile.vps` imports the host-only accounts file `/etc/caddy/stats-users`: create it before reloading or restarting Caddy, including after `make vps-setup` (a missing file stops Caddy, hub included).

## 🔗 Related Repositories

- [**bibliogenius**](https://codeberg.org/bibliogenius/bibliogenius): The library nodes that register with and relay through this Hub.
- [**bibliogenius-app**](https://codeberg.org/bibliogenius/bibliogenius-app): The app users install; it talks to the Hub only for directory and off-network sync.

## 📄 License

This project is licensed under the GNU Affero General Public License v3.0 - see the [LICENSE](LICENSE) file for details.
