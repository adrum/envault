---
title: "SSO"
parent: Authentication
nav_order: 3
---

# SSO

Envault supports single sign-on (SSO) via OAuth, so you can authenticate using your organization's existing identity provider instead of managing a separate password.

### Configuring SSO

SSO is configured by your Envault administrator. It connects to any OAuth 2.0 provider (for example, another Laravel Passport server) through the following environment variables:

```
LARAVELPASSPORT_CLIENT_ID=...
LARAVELPASSPORT_CLIENT_SECRET=...
LARAVELPASSPORT_REDIRECT_URI=https://your-envault-domain/login/laravelpassport/callback
LARAVELPASSPORT_HOST=https://your-identity-provider
LARAVELPASSPORT_LABEL="Sign in with Acme SSO"
LARAVELPASSPORT_LOGO=https://your-identity-provider/logo.svg
```

- `CLIENT_ID` / `CLIENT_SECRET` — issued by your OAuth provider when you register Envault as an application.
- `REDIRECT_URI` — must match the callback URL registered with your OAuth provider.
- `HOST` — base URL of your identity provider.
- `LABEL` — text displayed on the login button. Defaults to “Sign in with SSO”.
- `LOGO` — optional logo URL displayed next to the label.

Once the client ID is set, an SSO button will automatically appear on the login page.

### Signing in with SSO

1. From the login page, click the SSO button (labeled per your `LARAVELPASSPORT_LABEL`).
2. You'll be redirected to your identity provider to sign in and approve the connection.
3. On success, you'll be redirected back to Envault and logged in.

Accounts are matched by email address. If an Envault user already exists with the email returned by the provider, you'll be signed in as that user. If not, see below.

### First user and account creation

- If no users exist in Envault yet, the first SSO sign-in will automatically create an administrator account.
- After that, SSO will only sign in users whose email address matches an existing Envault account. Ask an administrator to [create a user](creating-a-user.md) for you first if you cannot sign in.

### Troubleshooting

- **“Invalid redirect URI” from the provider.** Make sure the URL registered with your OAuth provider exactly matches `LARAVELPASSPORT_REDIRECT_URI`.
- **“No user found with that email.”** Your email must match an existing Envault account. Ask an administrator to create one.
- **The SSO button doesn't appear.** Confirm `LARAVELPASSPORT_CLIENT_ID` is set and the server has been restarted since the change.
