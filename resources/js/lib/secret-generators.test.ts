import { describe, expect, it } from "vite-plus/test";

import {
  keyWords,
  randomHex,
  randomPassword,
  SAFE_SYMBOLS,
  secretKindFor,
} from "./secret-generators";

describe("secretKindFor", () => {
  it.each([
    ["APP_KEY", { kind: "app-key" }],
    ["DB_PASSWORD", { kind: "password" }],
    ["MailSettings__Password", { kind: "password" }],
    ["REDIS_PASS", { kind: "password" }],
    ["JWT_SECRET", { kind: "random" }],
    ["SESSION_SECRET", { kind: "random" }],
    ["HASH_SALT", { kind: "random" }],
    ["MERCURE_JWT_SECRET", { kind: "random" }],
    ["MERCURE_PUBLISHER_JWT_KEY", { kind: "random" }],
    ["MERCURE_SUBSCRIBER_JWT_KEY", { kind: "random" }],
    ["JWT_KEY", { kind: "random" }],
    ["Jwt__SigningKey", { kind: "random" }],
    ["WEBHOOK_SIGNING_KEY", { kind: "random" }],
    ["JWT_PUBLIC_KEY", { kind: "external", issuer: null }],
    ["JWT_PRIVATE_KEY", { kind: "external", issuer: null }],
    ["JWT_PASSPHRASE", { kind: "external", issuer: null }],
    ["SUPABASE_JWT_SECRET", { kind: "random" }],
    ["STRIPE_SECRET", { kind: "external", issuer: "Stripe" }],
    ["AWS_SECRET_ACCESS_KEY", { kind: "external", issuer: "AWS" }],
    ["TWILIO_AUTH_TOKEN", { kind: "external", issuer: "Twilio" }],
    ["Stripe__ApiKey", { kind: "external", issuer: "Stripe" }],
    ["MAIL_PASSWORD", { kind: "password" }],
    ["MAILGUN_SECRET", { kind: "external", issuer: "Mailgun" }],
    ["OPENWEATHER_API_KEY", { kind: "external", issuer: null }],
    ["ACME_API_TOKEN", { kind: "external", issuer: null }],
    ["OAUTH_CLIENT_SECRET", { kind: "external", issuer: null }],
    ["SENTRY_LARAVEL_DSN", { kind: "external", issuer: "Sentry" }],
    [
      "MailSettings__AzureCommunicationServicesConnectionString",
      { kind: "external", issuer: "Azure" },
    ],
    ["LICENSE_KEY", { kind: "external", issuer: null }],
  ])("classifies %s", (key, expected) => {
    expect(secretKindFor(key)).toEqual(expected);
  });

  it.each([
    "APP_NAME",
    "DB_HOST",
    "MailSettings__FromEmail",
    "HtmlToPdfUrl",
    "",
  ])("treats %s as not a secret", (key) => {
    expect(secretKindFor(key)).toBeNull();
  });
});

describe("keyWords", () => {
  it("splits snake, camel and Pascal case", () => {
    expect(keyWords("MailSettings__SMTPPassword")).toEqual([
      "MAIL",
      "SETTINGS",
      "SMTP",
      "PASSWORD",
    ]);
  });
});

describe("randomPassword", () => {
  it("defaults to 32 letters and numbers, safe unquoted in a .env file", () => {
    const password = randomPassword();
    expect(password).toMatch(/^[A-Za-z0-9]{32}$/);
    expect(password).toMatch(/[0-9]/);
    expect(randomPassword()).not.toBe(password);
  });

  it("respects length and the numbers and symbols options", () => {
    expect(
      randomPassword({ length: 12, numbers: false, symbols: false }),
    ).toMatch(/^[A-Za-z]{12}$/);

    const withSymbols = randomPassword({
      length: 64,
      numbers: true,
      symbols: true,
    });
    expect(withSymbols).toHaveLength(64);
    expect([...withSymbols].some((c) => SAFE_SYMBOLS.includes(c))).toBe(true);
    expect(withSymbols).not.toMatch(/["'`$#\\\s]/);
  });
});

describe("randomHex", () => {
  it("makes hex secrets from the requested number of bytes", () => {
    expect(randomHex(32)).toMatch(/^[0-9a-f]{64}$/);
  });
});
