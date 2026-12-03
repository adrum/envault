---
title: "Deploying Envault"
parent: Self-hosting
nav_order: 1
---

# Deploying Envault

Envault is published as a Docker image for `linux/amd64` and `linux/arm64`:

```sh
docker pull ghcr.io/adrum/envault:3
```

Tags: `latest` (the newest release or `main`), `3` and `3.9` (the newest release in that line), `3.9.0` (an exact release) and `sha-<commit>`.

The container runs the web server ([FrankenPHP](https://frankenphp.dev)), the queue worker and the scheduler, and listens on port 80. On start it runs database migrations (set `RUN_MIGRATIONS=false` to skip) and caches config, routes and views. A health check answers on `/up`.

### Environment

Configure the container with the usual Laravel settings (`APP_KEY`, `APP_URL`, `DB_*`, `MAIL_*`, `CACHE_STORE`, `SESSION_DRIVER` and so on), plus:

| Variable | Purpose |
|---|---|
| `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` | Keys that sign MCP OAuth tokens. Keep them the same across deploys, or every connected AI client has to sign in again. |
| `MCP_REDIRECT_DOMAINS` | Comma-separated origins OAuth clients may redirect to. Defaults to `https://claude.ai,https://claude.com,http://localhost,http://127.0.0.1`. Setting it replaces the whole list. |
| `RUN_MIGRATIONS` | `false` to skip migrations on start. |

Generate the Passport keys once:

```sh
openssl genrsa -out oauth-private.key 4096
openssl rsa -in oauth-private.key -pubout -out oauth-public.key
```

Put each in your environment in double quotes; the value can span several lines:

```
PASSPORT_PRIVATE_KEY="-----BEGIN PRIVATE KEY-----
...
-----END PRIVATE KEY-----"
```

### Upgrading to 3.9

After the migrations run, fingerprint existing values once so leaked secrets can be matched to variables:

```sh
php artisan envault:fingerprint-versions
```

Run it with `--all` after changing `APP_KEY`, since fingerprints are keyed from it.

### Laravel Vapor

To run Envault serverless on AWS, see [Laravel Vapor](laravel-vapor.md).
