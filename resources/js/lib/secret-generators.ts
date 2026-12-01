import { generate as generateAppKey } from "@/wayfinder/actions/App/Http/Controllers/AppKeyController";

/**
 * How Envault can produce a new value for a variable:
 * - app-key:  Laravel's APP_KEY format, generated server-side for the configured cipher
 * - password: a human-style password with adjustable length, numbers and symbols
 * - random:   a 256-bit random hex secret the app itself checks (JWT secrets and
 *             HMAC signing keys such as MERCURE_JWT_SECRET, salts), the same as
 *             `openssl rand -hex 32`
 * - external: issued by another service (API keys, OAuth client secrets, DSNs), so it
 *             can't be generated here; `issuer` names the provider when known
 */
export type SecretKind =
  | { kind: "app-key" }
  | { kind: "password" }
  | { kind: "random" }
  | { kind: "external"; issuer: string | null };

/** Services that issue their own credentials, keyed by the key prefix they use. */
const PROVIDERS: Record<string, string> = {
  ALGOLIA: "Algolia",
  ANTHROPIC: "Anthropic",
  AWS: "AWS",
  AZURE: "Azure",
  CLOUDFLARE: "Cloudflare",
  DIGITALOCEAN: "DigitalOcean",
  GITHUB: "GitHub",
  GITLAB: "GitLab",
  GOOGLE: "Google",
  MAILGUN: "Mailgun",
  MAILCHIMP: "Mailchimp",
  OPENAI: "OpenAI",
  PADDLE: "Paddle",
  POSTMARK: "Postmark",
  PUSHER: "Pusher",
  RESEND: "Resend",
  SENDGRID: "SendGrid",
  SENTRY: "Sentry",
  SLACK: "Slack",
  STRIPE: "Stripe",
  TWILIO: "Twilio",
  VONAGE: "Vonage",
};

const PASSWORD_WORDS = ["PASSWORD", "PASSWD", "PASS", "PWD"];
const RANDOM_WORDS = [
  "SECRET",
  "TOKEN",
  "SALT",
  "SIGNING",
  "HMAC",
  "PEPPER",
  "NONCE",
];

/** Word pairs that mean a credential issued by another service, whatever the prefix. */
const EXTERNAL_PHRASES = [
  ["API", "KEY"],
  ["API", "TOKEN"],
  ["API", "SECRET"],
  ["ACCESS", "TOKEN"],
  ["ACCESS", "KEY"],
  ["AUTH", "TOKEN"],
  ["CLIENT", "SECRET"],
  ["CONSUMER", "SECRET"],
  ["REFRESH", "TOKEN"],
  ["SECRET", "KEY"],
];
const EXTERNAL_WORDS = ["DSN", "WEBHOOK", "CONNECTION"];

/** Splits snake_case, kebab-case, dotted and camel/PascalCase keys into upper-case words. */
export function keyWords(key: string): string[] {
  return key
    .trim()
    .replace(/([a-z0-9])([A-Z])/g, "$1_$2")
    .replace(/([A-Z]+)([A-Z][a-z])/g, "$1_$2")
    .toUpperCase()
    .split(/[^A-Z0-9]+/)
    .filter(Boolean);
}

function hasPhrase(words: string[], phrase: string[]): boolean {
  return words.some((_, i) => phrase.every((part, j) => words[i + j] === part));
}

/** Classify a key, or null when it doesn't look like a secret at all. */
export function secretKindFor(key: string): SecretKind | null {
  const words = keyWords(key);

  if (words.length === 0) {
    return null;
  }

  if (words.join("_") === "APP_KEY") {
    return { kind: "app-key" };
  }

  const provider = words.map((word) => PROVIDERS[word]).find(Boolean);
  const looksSecret =
    words.some((w) =>
      [
        ...PASSWORD_WORDS,
        ...RANDOM_WORDS,
        "KEY",
        "PASSPHRASE",
        ...EXTERNAL_WORDS,
      ].includes(w),
    ) || words.join("").includes("CONNECTIONSTRING");

  if (!looksSecret) {
    return null;
  }

  if (provider) {
    return { kind: "external", issuer: provider };
  }

  // JWT signing secrets (MERCURE_JWT_SECRET, MERCURE_PUBLISHER_JWT_KEY,
  // Jwt__SigningKey) are shared HMAC secrets the app generates itself. Public
  // and private keys are PEM key pairs and a passphrase protects one, so those
  // can't be random hex.
  if (
    (words.includes("JWT") || hasPhrase(words, ["SIGNING", "KEY"])) &&
    words.some((w) => ["SECRET", "KEY"].includes(w)) &&
    !words.some((w) => ["PUBLIC", "PRIVATE", "PASSPHRASE"].includes(w))
  ) {
    return { kind: "random" };
  }

  if (
    words.some((w) => ["PUBLIC", "PRIVATE", "PASSPHRASE"].includes(w)) &&
    words.includes("JWT")
  ) {
    return { kind: "external", issuer: null };
  }

  if (
    EXTERNAL_PHRASES.some((phrase) => hasPhrase(words, phrase)) ||
    words.some((w) => EXTERNAL_WORDS.includes(w)) ||
    words.join("").includes("CONNECTIONSTRING")
  ) {
    return { kind: "external", issuer: null };
  }

  if (words.some((w) => PASSWORD_WORDS.includes(w))) {
    return { kind: "password" };
  }

  if (words.some((w) => RANDOM_WORDS.includes(w))) {
    return { kind: "random" };
  }

  // A bare *_KEY with no known issuer: could be either, so don't guess.
  return { kind: "external", issuer: null };
}

function randomBytes(length: number): Uint8Array {
  const bytes = new Uint8Array(length);
  crypto.getRandomValues(bytes);
  return bytes;
}

/** Picks uniformly from an alphabet using rejection sampling. */
function randomFrom(alphabet: string, length: number): string {
  const limit = 256 - (256 % alphabet.length);
  let out = "";
  while (out.length < length) {
    for (const byte of randomBytes(length)) {
      if (byte < limit && out.length < length) {
        out += alphabet[byte % alphabet.length];
      }
    }
  }
  return out;
}

export type PasswordOptions = {
  length: number;
  numbers: boolean;
  symbols: boolean;
};

export const DEFAULT_PASSWORD_OPTIONS: PasswordOptions = {
  length: 32,
  numbers: true,
  symbols: false,
};

const LETTERS = "ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz";
const NUMBERS = "23456789";
/** Symbols that need no quoting or escaping in a .env file (no quotes, $, #, \\, spaces). */
export const SAFE_SYMBOLS = "!%*+-.:=?@^_~";

/**
 * A password like a password manager makes: letters, plus numbers and symbols
 * when enabled, with at least one of each enabled set.
 */
export function randomPassword(
  options: PasswordOptions = DEFAULT_PASSWORD_OPTIONS,
): string {
  const sets = [
    LETTERS,
    ...(options.numbers ? [NUMBERS] : []),
    ...(options.symbols ? [SAFE_SYMBOLS] : []),
  ];
  const alphabet = sets.join("");

  for (;;) {
    const password = randomFrom(alphabet, options.length);
    if (sets.every((set) => [...password].some((c) => set.includes(c)))) {
      return password;
    }
  }
}

export function randomHex(bytes = 32): string {
  return Array.from(randomBytes(bytes), (b) =>
    b.toString(16).padStart(2, "0"),
  ).join("");
}

/** Laravel's APP_KEY, generated server-side so it matches the configured cipher. */
export async function laravelAppKey(): Promise<string> {
  const response = await fetch(generateAppKey().url, {
    method: "POST",
    credentials: "same-origin",
    headers: {
      Accept: "application/json",
      "X-XSRF-TOKEN": decodeURIComponent(
        document.cookie
          .split("; ")
          .find((c) => c.startsWith("XSRF-TOKEN="))
          ?.split("=")[1] ?? "",
      ),
    },
  });
  const data = (await response.json()) as { key: string };
  return data.key;
}
