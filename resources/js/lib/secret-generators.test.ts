import { describe, expect, it } from "vite-plus/test";

import { randomPassword, SAFE_SYMBOLS } from "./secret-generators";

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
