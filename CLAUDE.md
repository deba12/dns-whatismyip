# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this project does

A single-file UDP DNS server that responds to any DNS query with the client's own connecting IP address — effectively a DNS-based "what is my IP" service. It supports both IPv4 (A records) and IPv6 (AAAA records), and responds with TTL 0 to prevent caching.

## Runtime requirements

- PHP with the **Swoole** extension (`ext-swoole`) — not installable via Composer, must be installed at the OS/PECL level
- Composer dependencies: `nette/neon` (config parsing) and `react/dns` (DNS protocol parsing/serialization)
- A `config.neon` file in the project root (not committed; must be created manually)

## Commands

```bash
# Install Composer dependencies
composer install

# Run the server (requires Swoole and root/CAP_NET_BIND_SERVICE for port 53)
php dns.php

# Static analysis (PHPStan level 9 + Psalm + CS check)
composer analyse

# Individual tools
composer phpstan
composer psalm
composer cs-check   # dry-run diff
composer cs-fix     # apply fixes
```

## Static analysis

| Tool | Config | Notes |
|---|---|---|
| PHPStan | `phpstan.neon` | Level 9; Swoole stubs errors suppressed (no stubs available) |
| Psalm | `psalm.xml` | Level 7; `InvalidScalarArgument` on `Swoole\Server::send` suppressed — Swoole stubs have wrong type signature |
| PHP CS Fixer | `.php-cs-fixer.php` | PSR-12 + `declare(strict_types=1)` + sorted imports |
| PHPMD | `phpmd-ruleset.xml` | **Currently broken** — `pdepend/pdepend` ≤ 2.16.2 is incompatible with PHP 8.4; no released fix yet |

## Config file

The server requires `config.neon` at the project root. Example:

```neon
network:
    address: 0.0.0.0
    port: 53

security:
    rate_limit_window: 1      # seconds per window
    rate_limit_max_hits: 5    # max queries per IP per window
```

## Architecture

Everything lives in `dns.php`. The flow is:

1. **Config** — `config.neon` is parsed via `Nette\Neon` on startup
2. **Rate limiting** — a `Swoole\Table` (shared memory, up to 65 536 entries) tracks per-IP hit counts within a sliding window; over-limit packets are silently dropped to prevent DNS amplification abuse
3. **Packet handling** — `React\Dns\Protocol\Parser` parses incoming UDP datagrams; `React\Dns\Protocol\BinaryDumper` serializes responses; `Swoole\Server` handles the event loop and UDP I/O
4. **Response** — always answers with a single A or AAAA record whose data is the client's connecting IP, regardless of the queried name or type
