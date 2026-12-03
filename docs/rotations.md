---
title: "Rotation flags"
parent: Security
nav_order: 1
---

# Rotation flags

When a secret is exposed (committed to a repository, pasted into a chat, printed in a CI log), flag it for rotation. The flag stays on the variable until someone saves a new value, so nothing is forgotten.

### Flagging a variable

Open a variable and choose **Flag for rotation**, then say where it was exposed. The reason is shown on the flag, in the audit log and in notifications.

### Flagging a whole environment

Choose **Flag for rotation** in the Variables header to flag several variables at once. Keys that look like secrets (`*_KEY`, `*_SECRET`, `*_PASSWORD`, tokens, DSNs, connection strings) are selected for you; publishable keys such as `STRIPE_KEY` are not. Use the search box to find and select variables. Selections hidden by a search are kept, and the count says how many are hidden.

### Seeing what needs rotating

- Flagged variables show an orange **Rotate** badge on the app page.
- Each environment shows how many of its variables need rotating, and the app list shows a count per app.
- The **Rotations** page lists every open flag on the apps you can see, oldest first.

### Rotating

On the Rotations page, **Rotate** opens the variable with the reason and a field for the new value. Saving a new value, from there or from the variable's edit form, clears the flag. Saving the exposed value again (or rolling back to it) leaves the flag open, and the Rotate dialog refuses it outright.

Where Envault can create the new value itself, the Rotate dialog offers a generator. See [generating secrets](generating-secrets.md).

### Dismissing a false positive

If a flag was a mistake (a test key, a wrong match), use the **⋯** menu on the Rotations page, or **Dismiss as false positive** on the variable, and add a note. Dismissing needs the same rights as editing the variable, so read-only collaborators can't hide a real leak.

### Notifications

Every flag, rotation and dismissal is recorded in the audit log and sent to the app's Slack channel when notifications are on. Webhooks receive `rotation.requested` and `rotation.resolved` events. Payloads never include secret values.

### Permissions

| Action | Who |
|---|---|
| Flag a variable | Anyone who can see the app |
| Rotate (save a new value) | Admins, owners and the app's admins |
| Dismiss a flag | Admins, owners and the app's admins |

AI agents can flag secrets they find through the [MCP server](mcp.md).
