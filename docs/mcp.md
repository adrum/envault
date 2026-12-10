---
title: "MCP server"
parent: Security
nav_order: 3
---

# MCP server

Envault includes a [Model Context Protocol](https://modelcontextprotocol.io) server, so AI agents such as Claude Code can report secrets they find and replace ones Envault can generate. **Agents never see secret values**: no tool returns or accepts one.

### Connecting a client

Your server URL is shown under **Settings → MCP**, for example `https://envault.example.com/mcp`. Connections use OAuth: you approve each client in the browser, optionally as read-only.

**Claude Code**

```sh
claude mcp add --transport http envault https://envault.example.com/mcp
```

Then run `/mcp` in Claude Code, choose envault and sign in when the browser opens. Don't add an `Authorization` header.

**Claude Desktop and claude.ai**: open Settings → Connectors → Add custom connector, paste the server URL, choose **No client ID, register automatically**, then approve in the browser.

**Other clients**: any client that supports remote MCP servers over HTTP with OAuth works the same way.

Add this line to your `CLAUDE.md` or `AGENTS.md` so your agent uses Envault on its own:

```
When you find an exposed secret, follow the envault MCP's found-a-secret-prompt: hash it locally, never paste the value.
```

### What agents can do

| Tool | What it does |
|---|---|
| `get-started-tool` | Explains the workflow and summarizes your apps |
| `list-apps-tool`, `list-variables-tool` | Apps, environments and variable keys (never values) |
| `match-secret-tool` | Finds which variable a leaked value belongs to from its SHA-256, and whether it's still the live value |
| `list-rotation-requests-tool` | Open rotation flags |
| `propose-rotation-flags-tool`, `apply-rotation-flags-tool` | Flag secrets for rotation |
| `propose-secret-generation-tool`, `apply-secret-generation-tool` | Replace secrets with values Envault generates itself. Applying queues the change on the **Proposals** page; the values are only generated when someone approves it there. |

Every change takes two steps: the agent proposes it, shows you the plan, and applies it only after you agree. A proposal works once, only for the person who made it, and expires after 15 minutes.

A typical flow: the agent finds a leaked key, hashes it locally (`printf '%s' "$VALUE" | shasum -a 256`), matches it to a variable, flags it with a reason, and, if Envault can generate the replacement, offers to rotate it. Provider-issued keys still need a person to create the new value at the provider.

### Access

- Agents act as you, limited to the apps you can see; writes need edit rights on the app.
- A read-only connection can look things up but can't flag or generate anything.
- Dismissing a flag and editing values directly are only possible in the web app.
- **Settings → MCP** lists your connections; revoking one takes effect immediately.

Server administrators can limit where OAuth clients may redirect with `MCP_REDIRECT_DOMAINS`. See [deploying Envault](deployment.md).
