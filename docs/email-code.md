---
title: "Email code"
parent: Authentication
nav_order: 1
---

# Email code

Envault's default login method is passwordless sign-in via a one-time code sent to your email. No password is required — just access to your inbox.

### Signing in with an email code

1. From the Envault login page, enter your email address and click “continue”.
2. Check your inbox for an email from Envault containing a 16-character code.
3. Paste the code into the login screen and click “sign in”.

Codes are single-use and expire after a short period. If your code expires or you don't receive it, you can request a new one from the login page.

### Rate limits

To protect against abuse, requesting and verifying codes is limited to 5 attempts per minute per email and IP address. If you exceed this, wait a minute and try again.

### Troubleshooting

- **The email didn't arrive.** Check your spam folder. If you still don't see it, confirm with an admin that your account exists and that the server's mail configuration is working.
- **The code is rejected.** Codes expire quickly and can only be used once. Request a new code and try again.
- **I want to use a password or SSO instead.** See [Passwords](passwords.md) or [SSO](sso.md). These methods must be enabled by your Envault administrator.
