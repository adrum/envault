---
title: "Passwords"
parent: Authentication
nav_order: 2
---

# Passwords

Envault supports traditional email-and-password sign in as an alternative to [email code](email-code.md) login. Two-factor authentication can be enabled on top for additional security.

### Enabling password authentication

Password login is disabled by default. To turn it on, your Envault administrator must set the following in the server's `.env` file:

```
PASSWORD_AUTH_ENABLED=true
```

Once enabled, a “sign in with password” option will appear on the login page.

### Signing in with a password

1. From the login page, choose “sign in with password”.
2. Enter your email and password, then click “sign in”.
3. If two-factor authentication is enabled on your account, you'll be prompted for a code (see below).

### Password requirements

Passwords must be at least 8 characters long and contain at least one uppercase letter, one number, and one symbol.

### Resetting your password

If you've forgotten your password, click “forgot password?” on the login page to receive a reset link by email.

### Two-factor authentication (2FA)

Envault supports time-based one-time passwords (TOTP) using any authenticator app, such as 1Password, Authy, or Google Authenticator.

**Enabling 2FA:**

1. Go to **Settings → Security**.
2. Click “enable two-factor authentication”.
3. Scan the QR code with your authenticator app.
4. Enter the 6-digit code from your app to confirm.
5. Store your recovery codes somewhere safe — they can be used to sign in if you lose access to your authenticator.

**Signing in with 2FA:**

After entering your password, you'll be prompted for either a 6-digit code from your authenticator app or one of your recovery codes. Each recovery code can only be used once.

**Disabling 2FA:**

Return to **Settings → Security** and click “disable two-factor authentication”. You'll need to confirm your password.

### Rate limits

Login attempts and 2FA challenges are both limited to 5 per minute per email and IP address.
