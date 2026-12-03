/**
 * Browser-side password generation for the edit form's password options.
 * Which generator suits a key is decided on the server
 * (App\Support\Generators\SecretGenerators), as are all other formats.
 */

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
