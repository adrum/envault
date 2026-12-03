---
title: "API overview"
parent: API
nav_order: 1
---

# API overview

Envault exposes an HTTP API under `/api` that can be used to read your variables programmatically, integrate with third-party tools, or wire up your own automation.

### Authentication

Most API endpoints require a personal access token (Envault uses [Laravel Sanctum](https://laravel.com/docs/sanctum) under the hood). Tokens can be passed in either of the following headers:

- `Authorization: Bearer <token>`
- `X-Vault-Token: <token>` (for Vault-compatible endpoints)

### Managing API tokens

Tokens are managed from **Settings → API Tokens** in your Envault dashboard.

- **Creating a token** — Enter a descriptive name (e.g. “Kubernetes Production Cluster”) and click “create”. The full token value is shown once, immediately after creation — copy it and store it somewhere safe. Envault will never display it again.
- **Renaming a token** — Click the pencil icon next to a token to update its name. This does not change the token value.
- **Revoking a token** — Click the trash icon to delete a token. Any clients using it will immediately lose access.
- **Last used** — Each token shows a `last used at` timestamp, which is useful for spotting tokens that are no longer in use and can safely be revoked.

Tokens inherit the permissions of the user that created them. If a user is removed or their role changes, their tokens are affected accordingly.

Treat tokens like passwords — store them in a secrets manager, never commit them to source control, and revoke any that leak.

### Versioning

All API endpoints live under the `/api/v1` prefix, with the exception of `/api/version` which returns the current server version.

### Endpoints

#### General

- `GET /api/version` — Returns the current server version. No auth required.

#### CLI endpoints

These endpoints are used by the [Envault CLI](syncing-your-env.md) but can also be called directly.

- `POST /api/v1/apps/{app}/setup/{token}` — Exchanges a short-lived setup token (valid 10 minutes) for a long-lived auth token and a copy of the environment's variables. The token remembers that environment.
- `POST /api/v1/apps/{app}/update` — Returns the latest variables of the environment the token was set up for. Pass `?environment=<slug or id>` to read another environment of the same app.

Both responses include the environment's `id`, `label` and `slug`. Commented-out variables are never returned.

#### Vault-compatible (KV v2) endpoints

Envault implements a subset of the HashiCorp Vault KV v2 API, which makes it compatible with tools that already know how to talk to Vault — including [Kubernetes External Secrets](kubernetes-external-secrets.md).

- `GET /api/v1/sys/health` — Health check. No auth required.
- `GET /api/v1/auth/token/lookup-self` — Validates the current token and returns metadata about it.
- `GET /api/v1/secret/data/{app-slug}/{environment-slug}` — Returns the variables for a given app and environment. The `{app-slug}` and `{environment-slug}` values are shown on each app's and environment's edit page in the dashboard, directly below the slug field (which is labelled “Used in the API”).
- `GET /api/v1/secret/metadata` — Lists all apps the token can access.
- `GET /api/v1/secret/metadata/{app-slug}` — Lists the environments available on a given app.

#### Example

```
curl https://vault.envault.dev/api/v1/secret/data/my-app/production \
  -H "X-Vault-Token: <your-token>"
```

Returns:

```json
{
  "data": {
    "data": {
      "APP_KEY": "base64:...",
      "DB_PASSWORD": "secret"
    },
    "metadata": {
      "created_time": "2026-04-19T12:00:00+00:00",
      "custom_metadata": { "app": "My App", "environment": "Production" },
      "version": 3
    }
  }
}
```

### Permissions

API tokens inherit the permissions of the user that created them. A token can only read variables for apps its owner has access to.
