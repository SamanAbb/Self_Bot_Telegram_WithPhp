# Security Policy

## Reporting a Vulnerability

If you discover a security issue in this project, please do **not** open a public issue with sensitive details. Reach out directly via Telegram: **[@SamanAbbaspoorr](https://t.me/SamanAbbaspoorr)**.

## Built-in Security Practices

- **No committed secrets:** Credentials live only in `config.php` (gitignored). Use `config.example.php` as a template.
- **SSRF protection:** Media downloaders restrict URLs to HTTPS on explicit allowlisted domains and reject private, loopback, and reserved IP ranges.
- **Resource limits:** Size caps (`50M` for `yt-dlp`, `20MB` for voice transcription), `--no-playlist`, per-user cooldowns, and concurrency caps protect host stability.
- **Least-privilege storage & runtime:** State files use atomic writes with `0600` permissions; production runs as a dedicated non-root `selfbot` user under `systemd` (`NoNewPrivileges=true`, `PrivateTmp=true`).
