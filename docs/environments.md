---
title: "Environments"
parent: Working with variables
nav_order: 4
---

# Environments

Each app in Envault can have multiple environments (for example, “Development”, “Staging”, and “Production”), allowing you to manage separate sets of variables for each stage of your project.

When an app is created, a “Default” environment is added automatically. You can rename it, change its colour, or add additional environments at any time.

### Creating an environment

From your app’s page, click the “+” button next to the environment tabs. Choose an environment type (such as “Production” or “Staging”), optionally set a custom label, and click “create”.

Some environment types may be limited to a fixed number of instances per app. If a type has reached its limit, it will not be available to select.

You can also create and fill an environment from the terminal with the [Envault CLI](https://adrum.github.io/envault-cli/commands.html#managing-environments-and-variables), without seeing any values. For example, to create one and add the keys from your `.env.example`, generating secrets Envault knows how to make:

```sh
envault envs create --app billing --type Staging
envault import .env.example --app billing --env staging --generate
```

This needs a CLI login approved with **Also allow changes**.

### Local development environments

Admins can mark an environment type as **Local development** under Settings → Environment types. Developers can then send their local `.env` up to environments of that type with `envault push`. Other environments never accept a push, so a laptop's `.env` can't overwrite staging or production.

### Switching between environments

Each environment has its own tab at the top of your app’s page. Click a tab to view and manage the variables for that environment. Variables are scoped to a single environment — adding or updating a variable in one environment will not affect the others.

### Updating an environment

To rename an environment, change its type, or update its colour, open the environment and click “edit”. Changes to an environment’s slug will update the URL used to reference it.

### Deleting an environment

To delete an environment, open it and click “delete”. You will be asked to confirm by typing the environment’s label. Deleting an environment will also delete all of its variables — this cannot be undone.

You cannot delete an app’s last remaining environment. Create another environment first if you need to remove the current one.

### Syncing a specific environment

Each environment has its own setup command on the app's page. Running it connects your local `.env` to that environment, and later pulls keep using it. To pull another environment for one run, use `envault pull --env <slug>`. See [Syncing your local .env](syncing-your-env.md) for more details.

### Permissions

Only admins and app owners can create, update, or delete environments. Collaborators without admin privileges can view and manage variables within existing environments, but cannot change the environments themselves.
