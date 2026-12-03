---
title: "Generating secrets"
parent: Security
nav_order: 2
---

# Generating secrets

Envault can create many secrets itself, in the format each framework expects. The generator appears under the value when you edit a variable, and in the Rotate dialog.

| Kind | Examples | What Envault creates |
|---|---|---|
| Laravel app key | `APP_KEY` | `base64:` key for the cipher in `APP_CIPHER` (AES-256-CBC by default) |
| Key pairs | `PASSPORT_PRIVATE_KEY` + `PASSPORT_PUBLIC_KEY`, `VAPID_PUBLIC_KEY` + `VAPID_PRIVATE_KEY` | An RSA-4096 pair (like `php artisan passport:keys`) or a P-256 Web Push pair |
| Passwords | `DB_PASSWORD`, `REDIS_PASSWORD`, `MailSettings__Password` | A password with adjustable length, numbers and `.env`-safe symbols |
| JWT and HMAC secrets | `JWT_SECRET`, `MERCURE_JWT_SECRET`, `MERCURE_PUBLISHER_JWT_KEY`, `Jwt__SigningKey`, `*_SALT` | 256-bit random hex, like `openssl rand -hex 32` |
| Framework secrets | Rails `SECRET_KEY_BASE`, Django `SECRET_KEY`, Symfony `APP_SECRET`, Auth.js `AUTH_SECRET`, `BETTER_AUTH_SECRET`, `PAYLOAD_SECRET`, Craft `CRAFT_SECURITY_KEY` | Each in its framework's expected length and encoding |
| Strapi and WordPress | `APP_KEYS`, `API_TOKEN_SALT`, `ADMIN_JWT_SECRET`, `AUTH_KEY`, `NONCE_SALT` and friends | Strapi's comma-separated keys; WordPress 64-character keys and salts |
| Laravel Reverb | `REVERB_APP_ID`, `REVERB_APP_KEY`, `REVERB_APP_SECRET` | A numeric app id and random credentials |
| Webhook secrets you choose | `WEBHOOK_SECRET`, `GITHUB_WEBHOOK_SECRET` | Random hex to paste into the sending service too |

### Generated and saved immediately

Key pairs and `APP_KEY` are generated and saved on the server after you confirm, rather than shown in the form first:

- A key pair writes every key in the pair, creating any that are missing.
- Replacing `APP_KEY` moves the outgoing key to the front of `APP_PREVIOUS_KEYS`, so Laravel can still decrypt existing data and sessions keep working.
- Replacing Passport keys signs out every connected OAuth client. Replacing VAPID keys ends existing push subscriptions.

Every save is a normal new version: audited, reversible with a [rollback](rolling-back.md), and it clears an open [rotation flag](rotations.md).

### Values Envault can't generate

Credentials issued by another service can only come from that service: Stripe and AWS keys, other API keys and tokens, OAuth client secrets, DSNs and connection strings. For these, Envault shows where the new value has to come from instead of a generator.
