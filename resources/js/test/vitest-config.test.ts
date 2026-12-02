import { describe, expect, it } from "vitest";
import config from "../../../vitest.config";

describe("Vitest configuration", () => {
  it("allows slow interaction tests to finish under full-suite load", () => {
    expect(config.test?.testTimeout).toBeGreaterThanOrEqual(15_000);
    expect(config.test?.maxWorkers).toBeLessThanOrEqual(4);
  });
});
