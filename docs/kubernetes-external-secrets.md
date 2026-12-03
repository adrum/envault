---
title: "Kubernetes External Secrets"
parent: API
nav_order: 2
---

# Kubernetes External Secrets

Envault implements a subset of the HashiCorp Vault KV v2 API, which means you can use it as a backend for the [External Secrets Operator (ESO)](https://external-secrets.io/) in your Kubernetes cluster. ESO will sync your Envault variables into native Kubernetes `Secret` resources, which your pods can then mount as files or inject as environment variables.

### Prerequisites

- A Kubernetes cluster with the External Secrets Operator installed. See the [ESO installation guide](https://external-secrets.io/latest/introduction/getting-started/).
- An Envault personal access token. Create one under **Settings → API Tokens** in your Envault dashboard.
- An app and environment already configured in Envault.

### Step 1: Store your Envault token as a Kubernetes secret

ESO needs access to your Envault token to authenticate. Store it in a Kubernetes secret:

```sh
kubectl create secret generic envault-token \
  --from-literal=token=<your-envault-token> \
  -n my-namespace
```

### Step 2: Create a `SecretStore`

The `SecretStore` tells ESO where to find your Envault server and how to authenticate. Envault speaks the Vault KV v2 protocol, so we use the `vault` provider.

```yaml
apiVersion: external-secrets.io/v1
kind: SecretStore
metadata:
  name: envault
  namespace: my-namespace
spec:
  provider:
    vault:
      server: "https://vault.envault.dev"
      path: "secret"
      version: "v2"
      auth:
        tokenSecretRef:
          name: envault-token
          key: token
```

If you want to share the store across namespaces, use a `ClusterSecretStore` instead.

### Step 3: Create an `ExternalSecret`

The `ExternalSecret` defines which variables to pull and the name of the Kubernetes `Secret` that will hold them. The `key` should follow the pattern `{app-slug}/{environment-slug}`.

> **Where to find your slugs:** Open your app's edit page in Envault and look at the “slug” field — the helper text reads “Used in the API (e.g. `/v1/secret/data/<slug>/<env>`)”. The same field appears on each environment's edit page. Use those two values (case-insensitive) as your `key`.

```yaml
apiVersion: external-secrets.io/v1
kind: ExternalSecret
metadata:
  name: my-app-production
  namespace: my-namespace
spec:
  refreshInterval: 1m
  secretStoreRef:
    name: envault
    kind: SecretStore
  target:
    name: my-app-production
    creationPolicy: Owner
  dataFrom:
    - extract:
        key: my-app/production
```

This will create a Kubernetes secret named `my-app-production` containing every variable from the “Production” environment of the “My App” app, refreshed once a minute.

If you only need specific variables, use `data` instead of `dataFrom`:

```yaml
  data:
    - secretKey: DB_PASSWORD
      remoteRef:
        key: my-app/production
        property: DB_PASSWORD
```

### Step 4: Consume the secret in your pods

Reference the synced `Secret` from your deployment like any other Kubernetes secret:

```yaml
envFrom:
  - secretRef:
      name: my-app-production
```

### Troubleshooting

- **`permission denied`** — The token's user does not have access to the requested app. Check the app's collaborators.
- **`no app found with slug`** / **`no environment found`** — Verify the slugs in your `ExternalSecret` match those shown in your Envault dashboard. Slugs are case-insensitive.
- **ESO health checks fail** — Confirm your cluster can reach your Envault server over HTTPS, and that `GET /api/v1/sys/health` responds successfully.

For more detail on the underlying endpoints, see the [API overview](api.md).
