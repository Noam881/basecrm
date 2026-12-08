import { defineConfig, devices } from "@playwright/test";
export default defineConfig({
    testDir: ".",
    testMatch: "staff-journey.spec.ts",
    fullyParallel: false,
    workers: 1,
    timeout: 180000,
    expect: { timeout: 15000 },
    retries: 0,
    outputDir: "../../../../test-results/signatures-acceptance",
    reporter: [["list"]],
    use: {
        baseURL: "http://127.0.0.1:8122",
        actionTimeout: 15000,
        trace: "off",
        screenshot: "only-on-failure",
    },
    projects: [
        { name: "desktop", use: { ...devices["Desktop Chrome"] } },
        {
            name: "mobile",
            use: { ...devices["iPhone 13"], defaultBrowserType: "chromium" },
        },
    ],
});
