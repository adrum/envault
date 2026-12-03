---
title: "JSON mode for .NET config"
parent: Working with variables
nav_order: 2
---

# JSON mode for .NET config

JSON mode is an opt-in convenience for teams who manage .NET configuration (used by ASP.NET Core, worker services, and any host built on `IConfiguration`). It lets you view and edit your variables as a nested JSON document — the same shape you'd paste into `appsettings.json` — while Envault continues to store them as flat `KEY=value` entries using the `__` separator convention.

## Enabling the feature

JSON mode is **disabled by default**. To turn it on, set the following in your `.env`:

```
FEATURE_JSON_MODE=true
```

Then clear the config cache if you cache config in production:

```
php artisan config:clear
```

The flag is read once on each full page load and shared with the frontend through Inertia.

## How variables are stored

.NET's configuration system uses double-underscores (`__`) to express hierarchy in environment variables. Envault stores these as-is — JSON mode is purely a **UI abstraction** for reading and editing them. For example, the following `appsettings.json`:

```json
{
  "MailSettings": {
    "Host": "mail.example.com",
    "Port": 1025
  },
  "MailboxConfig": [
    { "EmailAddress": "first@example.com", "FromName": "First" },
    { "EmailAddress": "second@example.com", "FromName": "Second" }
  ]
}
```

is stored as:

```
MailSettings__Host=mail.example.com
MailSettings__Port=1025
MailboxConfig__0__EmailAddress=first@example.com
MailboxConfig__0__FromName=First
MailboxConfig__1__EmailAddress=second@example.com
MailboxConfig__1__FromName=Second
```

Numeric path segments (`0`, `1`, …) are interpreted as array indices when converting to JSON.

## Auto-detection

When the feature flag is enabled, Envault inspects your variables for keys containing the `__` separator. If any keys look nested:

- **Bulk Edit** opens in JSON mode by default.
- The **Copy** button defaults to **Copy .env.json**.

You can always override the default — flip the JSON mode switch in Bulk Edit, or hold **Option (⌥)** while clicking Copy to invert the format.

## Editing as JSON in Bulk Edit

1. Open an app and click **Bulk Edit**.
2. If your variables look nested, the modal opens in JSON mode automatically. Otherwise, toggle the **JSON mode** switch in the bottom-left.
3. The editor shows a nested JSON view of your variables.
4. Edit the JSON freely — including adding, removing, or reordering keys.
5. Click **Save**. Envault converts the JSON back to flat keys before saving.

If your JSON is invalid, the **Save** button is disabled and the parse error is shown above the editor.

You can toggle the switch off at any time to flip back to flat `.env` view; your in-progress edits are converted in place.

## Copying as `appsettings.json`

On an app's variables page, the **Copy** button copies whichever format matches your variables:

- If your keys look nested (contain `__`), the default is **Copy .env.json** — a JSON document ready to paste into `appsettings.json`.
- Otherwise, the default is **Copy .env** — flat `KEY=value` lines.

**Hold Option (⌥) while clicking** to invert the default.

## Type coercion

When converting flat keys to JSON, Envault infers basic types so the JSON looks natural:

| Stored value     | JSON output        |
| ---------------- | ------------------ |
| `1025`           | `1025` (number)    |
| `true` / `false` | `true` / `false`   |
| `null`           | `null`             |
| anything else    | string             |

When converting back, booleans become `true`/`false` and numbers are stringified — your stored values stay exactly as before.
