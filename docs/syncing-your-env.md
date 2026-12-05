---
title: "Syncing your local .env"
parent: The basics
nav_order: 3
---

# Syncing your local .env

Use the [Envault CLI](https://adrum.github.io/envault-cli/) to keep a project's `.env` file in step with Envault. Install it once:

```sh
curl -fsSL https://raw.githubusercontent.com/adrum/envault-cli/main/install.sh | sh
```

### Signing in

Sign in once on each computer:

```sh
envault login envault.example.com
```

The CLI shows a short code and opens your browser. Check the code matches, then approve it, signing in with SSO or passkeys if you use them. Over SSH or on a machine without a browser, open the link it prints on any device, such as your phone, and enter the code there.

### Linking a project

In a project folder, connect it to an app and environment:

```sh
envault link
```

It lists the apps and environments you can see and asks which to use. The **Set up this app** panel on an app's page shows the exact command with `--app` and `--env` filled in. Nothing is written into the project except `.env`: the link lives in your user config folder (`~/.config/envault`).

### Pulling changes

After linking, pull the latest values from the same environment with:

```sh
envault
```

To pull a different environment for one run, pass its slug or id: `envault pull --env staging`.

### Running a command without a .env file

`envault run` fetches the variables and starts a command with them set, without writing them to disk:

```sh
envault run -- php artisan migrate
```

### Options

| Option | What it does |
|---|---|
| `--constructive`, `-c` | Also add variables that aren't in your `.env` yet (asks first). |
| `--force` | Answer yes to every prompt. |
| `--filename .myenv` | Use a different file than `.env`. |
| `--env staging` | Use another environment for this run (also `ENVAULT_ENV`). |

By default only variables already present in your `.env` are updated, so a pull never adds keys you didn't ask for.

### The Node.js CLI

The original `npx envault` CLI still works, using the one-time setup command under **Using `npx envault`?** in an app's **Set up this app** panel. It keeps its connection in a `.envault.json` file in the project; the new CLI reads that file and offers to move it into your config folder, so projects can switch without setting up again.

See the [CLI documentation](https://adrum.github.io/envault-cli/) for every command and option.
