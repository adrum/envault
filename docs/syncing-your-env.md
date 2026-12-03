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

### Connecting a project

Each environment tab on an app's page shows a setup command. Run it in your project folder:

```sh
envault envault.example.com 84632 iCNaGGLou6v0mRas
```

The token is single-use and expires after 10 minutes. The command connects the project to **that environment**, saves the connection in your user config folder (`~/.config/envault`, so no token is left in the project), and updates your `.env`.

### Pulling changes

After setup, pull the latest values from the same environment with:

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

The original `npx envault` CLI still works with the same setup command. It keeps its connection in a `.envault.json` file in the project; the new CLI reads that file and offers to move it into your config folder, so projects can switch without setting up again.

See the [CLI documentation](https://adrum.github.io/envault-cli/) for every command and option.
