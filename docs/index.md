---
title: Home
nav_order: 1
permalink: /
---

# Envault

Envault is a self-hosted place for your team's environment variables. Each app keeps its variables per environment (local, staging, production and so on), with every change versioned, audited and reversible.

- **Sync to a local `.env`** with the [Envault CLI](syncing-your-env.md), or inject variables into a command without writing them to disk.
- **Track exposed secrets.** [Flag variables for rotation](rotations.md) when a secret leaks; the flag clears itself once a new value is saved.
- **Generate new secrets** in the right format, from Laravel `APP_KEY`s to Passport key pairs: see [generating secrets](generating-secrets.md).
- **Connect AI agents** through the [MCP server](mcp.md), so they can report leaked secrets and replace generatable ones without ever seeing a value.
- **Read variables from your infrastructure** through a [Vault-compatible API](api.md), for example with [Kubernetes External Secrets](kubernetes-external-secrets.md).

New here? Start with [creating an app](creating-an-app.md). Running your own server? See [deploying Envault](deployment.md).
