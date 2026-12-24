# Telegram Self-Bot (PHP / MadelineProto)

![PHP](https://img.shields.io/badge/PHP-8.2%2B-777BB4?logo=php&logoColor=white)
![MadelineProto](https://img.shields.io/badge/MadelineProto-8.4-26A5E4?logo=telegram&logoColor=white)
![Async](https://img.shields.io/badge/Runtime-Amphp%20v3-blue)
![CI/CD](https://img.shields.io/badge/CI%2FCD-GitHub%20Actions-2088FF?logo=githubactions&logoColor=white)

An asynchronous, event-driven Telegram Userbot (Self-Bot) built with **PHP 8.2+**, **MadelineProto 8**, and **Amphp v3**. Designed for high-throughput group moderation, peer-to-peer trade safety, live currency/crypto conversion, AI utilities, and 24/7 production deployment on Linux VPS via `systemd` and GitHub Actions CI/CD.

---

## Key Features

### Group Security & Moderation
- **4-Tier Permission System (`.setperm`, `.delperm`, `.perms`):** Granular role-based access control separating owner-only actions from delegated group moderators, with full audit logging (`.loga`).
- **Staged Anti-Spam & Profanity Filter (`.antispam`, `.addbad`, `.delbad`):** Whole-word matching and flood detection with progressive penalties (delete + warn -> 10m mute -> ban), automatically skipping group admins.
- **Admin Anti-Betrayal / Anti-Raid (`.antiraid`):** Monitors `ChannelParticipant` ban events in real time; automatically demotes rogue admins who mass-ban members (`3+ bans / 30s`) and alerts both the group and owner's Saved Messages.
- **Per-Group Isolation (`.addgroup`, `.delgroup`, `.groups`):** Moderation, reputation, escrow lists, rules, and anti-spam are strictly scoped per registered group.
- **Smart Auto-Delete Timer (`.autodel`, `.digibot`):** Automatically cleans up bot replies, command triggers, and designated third-party bot messages on a configurable timer.

### Trade Safety & Reputation Engine
- **Tabar / Scammer Blacklist (`.scam`, `.unscam`, `.scamlist`, `.check`):** Links Telegram numeric IDs, `@usernames`, and 16-digit bank card numbers (normalized across spaces/dashes) per group.
- **Matter/Antimatter Reputation System (`.rep`, `.unrep`, `.profile`, `.points`):** Net balance (`0..5`) where positive and negative points cancel each other out, complete with visual progress bars, custom tier labels, quick `+1`/`-1` reply shortcuts, and sorted group leaderboards.
- **Structured Escrow & Rules (`.setvaset`, `.delvaset`, `.vaset`, `.setrules`, `.rules`):** Clean numbered escrow directory per group.

### Live Market & Personal Productivity
- **Live Currency & Crypto Engine (`.arz`, `.price`, `قیمت`):** Async multi-source aggregator (Nobitex orderbook for live USDT/Toman, ExchangeRate API for fiat, CoinGecko for crypto) with built-in amount conversion (`50 ترون`, `100 usdt`) and 20s auto-delete.
- **Sleep / AFK Mode (`.imsleep`, `.imwokeup`):** Anti-spam-protected auto-reply (30-minute per-user cooldown, ignores bots) for DMs and group mentions/replies, forwarding structured cards with direct message links to Saved Messages.
- **AI & Media Tools (`.gpt`, `.stt`, `.image`, `.yt`, `.ig`, `.summary`, `.sentiment`):** Groq-powered chat & Whisper voice transcription, Stable Horde image generation, and `yt-dlp`/`ffmpeg` media downloads.

---

## Security Architecture

- **Zero Secrets in Source:** All API keys, Telegram credentials, and proxy settings live exclusively in `config.php` (gitignored), with `config.example.php` provided as a template.
- **SSRF & DoS Prevention:** `.yt` and `.ig` enforce strict HTTPS domain allowlists, block private/loopback/cloud-metadata IP ranges (`FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE`), cap file sizes (`50M` / `20MB`), and rate-limit concurrent heavy jobs.
- **Atomic File Storage:** JSON persistence uses atomic temp-file writes with `0600` file permissions.
- **Least-Privilege Production Runtime:** Runs under a dedicated unprivileged `selfbot` user with `systemd` (`NoNewPrivileges=true`, `PrivateTmp=true`, `Restart=always`) behind `ufw`.

---

## Quick Setup

### 1. Local / Server Configuration
```bash
git clone https://github.com/SamanAbb/Self_Bot_Telegram_WithPhp.git
cd Self_Bot_Telegram_WithPhp
composer install --no-dev --optimize-autoloader
cp config.example.php config.php
```
Edit `config.php` with your Telegram `api_id`, `api_hash`, and `groq_key`, then authenticate once:
```bash
php login.php
php bot.php
```

### 2. Production Deployment (Ubuntu/Debian VPS + `systemd`)
```bash
sudo apt update && sudo apt install -y php-cli php-mbstring php-xml php-curl php-zip php-gmp ffmpeg yt-dlp composer
```
Create `/etc/systemd/system/selfbot.service` running `/usr/bin/php /opt/selfbot/bot.php` under a non-root user and enable it:
```bash
sudo systemctl daemon-reload
sudo systemctl enable --now selfbot
```

---

## CI/CD Auto-Deployment

Every push to `main` triggers [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml):
1. **Lint Stage:** Validates PHP syntax across `bot.php`, `config.example.php`, and `login.php`.
2. **Deploy Stage:** Securely uploads updated source files to `/opt/selfbot`, installs production Composer dependencies, re-validates syntax on the server, and restarts `selfbot.service`.

Required GitHub Repository Secrets:
- `VPS_HOST` — Production server IP
- `VPS_USER` — SSH username
- `VPS_PASSWORD` — SSH password (or key)
