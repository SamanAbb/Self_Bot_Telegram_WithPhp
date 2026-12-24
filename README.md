<div align="center">
  <img src="assets/banner.svg" width="100%" alt="Telegram Self-Bot — Async PHP & MadelineProto" />
</div>

<br/>

<div align="center">
  <a href="https://github.com/SamanAbb/Self_Bot_Telegram_WithPhp/actions/workflows/deploy.yml">
    <img src="https://img.shields.io/github/actions/workflow/status/SamanAbb/Self_Bot_Telegram_WithPhp/deploy.yml?branch=main&style=for-the-badge&label=CI%2FCD&color=34D399&labelColor=0F172A" alt="CI/CD Status" />
  </a>
  <img src="https://img.shields.io/badge/PHP-8.2%2B-F5A524?style=for-the-badge&logo=php&logoColor=white&labelColor=0F172A" alt="PHP" />
  <img src="https://img.shields.io/badge/MadelineProto-8.4-26A5E4?style=for-the-badge&logo=telegram&logoColor=white&labelColor=0F172A" alt="MadelineProto" />
  <img src="https://img.shields.io/badge/Runtime-Amphp%20v3-38BDF8?style=for-the-badge&labelColor=0F172A" alt="Amphp v3" />
  <a href="LICENSE">
    <img src="https://img.shields.io/badge/License-MIT-CBD5E1?style=for-the-badge&labelColor=0F172A" alt="MIT License" />
  </a>
</div>

<p align="center">
  <strong>Production-hardened, asynchronous Telegram Userbot (Self-Bot)</strong> built for group moderation, P2P trade safety, real-time currency/crypto conversion, AI workflows, and automated VPS deployment.
</p>

---

## Architecture

<div align="center">
  <img src="assets/architecture.svg" width="100%" alt="System Architecture & CI/CD Flow" />
</div>

---

## Core Capabilities

<table>
  <tr>
    <td width="50%" valign="top">
      <h3>Group Security &amp; RBAC</h3>
      <ul>
        <li><strong>4-Tier Permission Engine</strong> (<code>.setperm</code>, <code>.delperm</code>, <code>.perms</code>) with owner-only audit logs (<code>.loga</code>).</li>
        <li><strong>Staged Anti-Spam</strong> with whole-word profanity filtering and progressive penalties (warn → 10m mute → ban).</li>
        <li><strong>Admin Anti-Raid</strong> listening to <code>ChannelParticipant</code> updates — auto-demotes rogue admins (<code>3+ bans / 30s</code>) and alerts Saved Messages.</li>
        <li><strong>Per-Group Isolation</strong> (<code>.addgroup</code>, <code>.delgroup</code>, <code>.groups</code>) &amp; configurable <strong>Auto-Delete Timer</strong> (<code>.autodel</code>, <code>.digibot</code>).</li>
      </ul>
    </td>
    <td width="50%" valign="top">
      <h3>Trade Trust &amp; Live Markets</h3>
      <ul>
        <li><strong>Matter/Antimatter Reputation</strong> (<code>0..5</code>) — positive &amp; negative scores cancel out cleanly, with progress bars, tier labels &amp; leaderboards (<code>.points</code>).</li>
        <li><strong>Multi-Identifier Blacklist</strong> (<code>.scam</code>, <code>.check</code>) linking numeric IDs, <code>@usernames</code> &amp; normalized 16-digit card numbers per group.</li>
        <li><strong>Numbered Escrow &amp; Rules</strong> (<code>.setvaset</code>, <code>.delvaset</code>, <code>.vaset</code>, <code>.rules</code>) scoped independently per chat.</li>
        <li><strong>Async Market Engine</strong> (<code>.arz</code>, <code>.price</code>, <code>50 ترون</code>) combining Nobitex, ExchangeRate &amp; CoinGecko with 20s auto-delete.</li>
      </ul>
    </td>
  </tr>
  <tr>
    <td width="50%" valign="top">
      <h3>Personal &amp; Sleep Mode</h3>
      <ul>
        <li><strong>AFK / Sleep Mode</strong> (<code>.imsleep</code>, <code>.imwokeup</code>) with 30-min anti-spam cooldown, bot filtering &amp; structured Saved Messages cards with direct message links.</li>
        <li><strong>Real RTT Ping</strong> (<code>/ping</code>, <code>.ping</code>) measuring live Telegram DC round-trip latency in milliseconds.</li>
        <li><strong>User Lookup</strong> (<code>.user</code>, <code>.whois</code>, <code>.id &lt;id&gt;</code>) resolving names, usernames &amp; profile links from numeric IDs.</li>
      </ul>
    </td>
    <td width="50%" valign="top">
      <h3>AI, Media &amp; Games</h3>
      <ul>
        <li><strong>Groq Integration</strong> — fast LLM chat (<code>.gpt</code> with anti-spam ban), Whisper STT (<code>.stt</code>), chat summary &amp; sentiment analysis.</li>
        <li><strong>Image &amp; Media Tools</strong> — Stable Horde image generation (<code>.image</code>) and SSRF-safe <code>yt-dlp</code>/<code>ffmpeg</code> downloaders (<code>.yt</code>, <code>.ig</code>).</li>
        <li><strong>Chain-Word Game</strong> (<code>.game</code>, <code>.join</code>, <code>.startgame</code>, <code>.endgame</code>) with lobby, turn timers &amp; scoring.</li>
      </ul>
    </td>
  </tr>
</table>

<details>
  <summary><strong>Quick Command Reference</strong></summary>
  <br/>
  <table>
    <thead>
      <tr>
        <th align="left">Category</th>
        <th align="left">Commands</th>
        <th align="left">Access</th>
      </tr>
    </thead>
    <tbody>
      <tr>
        <td><strong>General</strong></td>
        <td><code>/help</code> · <code>.help</code> · <code>.menu</code> · <code>.arz</code> · <code>.price</code> · <code>50 ترون</code></td>
        <td>Everyone</td>
      </tr>
      <tr>
        <td><strong>Trade &amp; Group Info</strong></td>
        <td><code>.check</code> · <code>.profile</code> · <code>.points [+|-]</code> · <code>.scamlist</code> · <code>.rules</code> · <code>.vaset</code> · <code>.user</code></td>
        <td>Registered groups / Owner</td>
      </tr>
      <tr>
        <td><strong>Delegated Moderation</strong></td>
        <td><code>.warn</code> · <code>.unwarn</code> · <code>.warns</code> · <code>.rep</code> · <code>.unrep</code> · <code>+1..-5</code> · <code>.scam</code> · <code>.unscam</code></td>
        <td>Level 1–2 Admins</td>
      </tr>
      <tr>
        <td><strong>Owner Controls</strong></td>
        <td><code>.ban</code> · <code>.mute</code> · <code>.setperm</code> · <code>.addgroup</code> · <code>.autodel</code> · <code>.antispam</code> · <code>.antiraid</code> · <code>.arz on|off</code> · <code>.imsleep</code> · <code>.loga</code> · <code>/ping</code></td>
        <td>Owner only</td>
      </tr>
      <tr>
        <td><strong>AI &amp; Media</strong></td>
        <td><code>.gpt</code> · <code>.stt</code> · <code>.image</code> · <code>.yt</code> · <code>.ig</code> · <code>.summary</code> · <code>.sentiment</code></td>
        <td>Mixed (see <code>/help</code>)</td>
      </tr>
    </tbody>
  </table>
</details>

---

## Security &amp; Hardening

| Layer | Control |
| :--- | :--- |
| **Secrets Management** | All keys &amp; proxy settings isolated in gitignored `config.php` (`config.example.php` template committed). |
| **SSRF Defense** | `.yt` &amp; `.ig` enforce HTTPS-only exact domain allowlists; `.image` blocks private, loopback &amp; reserved IP ranges. |
| **DoS Protection** | `--no-playlist`, `50M` / `20MB` caps, 20s user cooldowns &amp; concurrency limits; temp files always cleaned in `finally`. |
| **Storage Safety** | Atomic temp-file + rename JSON writes with `0600` file permissions. |
| **OS Isolation** | Unprivileged `selfbot` user, `systemd` (`NoNewPrivileges=true`, `PrivateTmp=true`) &amp; `ufw` firewall. |

See [`SECURITY.md`](SECURITY.md) for reporting guidelines.

---

## Quick Start &amp; Production Deployment

```bash
git clone https://github.com/SamanAbb/Self_Bot_Telegram_WithPhp.git
cd Self_Bot_Telegram_WithPhp
composer install --no-dev --optimize-autoloader
cp config.example.php config.php
php login.php && php bot.php
```

<details>
  <summary><strong>Ubuntu / Debian VPS + <code>systemd</code> Setup</strong></summary>
  <br/>

```bash
sudo apt update && sudo apt install -y php-cli php-mbstring php-xml php-curl php-zip php-gmp ffmpeg yt-dlp composer ufw
sudo useradd -m -s /bin/bash selfbot
sudo chmod 600 /opt/selfbot/config.php /opt/selfbot/*.json
sudo chmod -R 700 /opt/selfbot/session.madeline
sudo systemctl enable --now selfbot
```

Common service commands:
```bash
journalctl -u selfbot -f      # live logs
systemctl restart selfbot     # restart service
systemctl stop selfbot        # stop service
```
</details>

### CI/CD Auto-Deployment

Every push to `main` (outside docs/assets) runs [`.github/workflows/deploy.yml`](.github/workflows/deploy.yml):
1. **Lint:** Runs `php -l` on `bot.php`, `config.example.php`, and `login.php`.
2. **Deploy:** Uploads updated source files via SSH secrets (`VPS_HOST`, `VPS_USER`, `VPS_PASSWORD`), installs production Composer dependencies, re-validates syntax on the VPS, and restarts `selfbot.service`.

---

<div align="center">
  <sub>Built &amp; maintained by <a href="https://github.com/SamanAbb"><strong>Saman Abbaspoor</strong></a> · <a href="https://id16.ir">id16.ir</a> · <a href="https://t.me/SamanAbbaspoorr">@SamanAbbaspoorr</a></sub>
</div>
