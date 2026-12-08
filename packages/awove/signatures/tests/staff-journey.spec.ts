import { test, expect, type Page, type TestInfo } from "@playwright/test";
import { execFileSync } from "node:child_process";
import { readFileSync, readdirSync, writeFileSync } from "node:fs";
import { resolve } from "node:path";
const origin = "http://127.0.0.1:8122";
const mailpit = "http://127.0.0.1:8028";
const catalogs: Record<string, string> = Object.assign(
    {},
    ...[
        "lang/he.json",
        ...readdirSync("vendor/awove")
            .sort()
            .map((name) => `vendor/awove/${name}/resources/lang/he.json`),
    ].map((path) => {
        try {
            return JSON.parse(readFileSync(path, "utf8"));
        } catch {
            return {};
        }
    }),
);
const h = (key: string) => catalogs[key] ?? key;
const backendCatalog = Object.assign(
    {},
    JSON.parse(readFileSync("lang/he.json", "utf8")),
    JSON.parse(
        readFileSync(
            "packages/awove/signatures/resources/lang/backend/he.json",
            "utf8",
        ),
    ),
);
const g = (key: string) => backendCatalog[key] ?? key;
function fixture(action: "reset" | "clean" | "inspect", project: string) {
    return JSON.parse(
        execFileSync(
            "php",
            [
                "packages/awove/signatures/tests/browser-fixtures.php",
                action,
                project,
            ],
            { timeout: 20000, encoding: "utf8" },
        ),
    );
}
function synthetic(email: string) {
    if (!/^[a-z0-9-]+@signatures\.example\.test$/.test(email))
        throw new Error("Synthetic local email required.");
}
async function messages(email: string) {
    synthetic(email);
    const response = await fetch(`${mailpit}/api/v1/messages`);
    if (!response.ok) throw new Error("Local Mailpit unavailable.");
    const inbox = (await response.json()) as {
        messages: { ID: string; To: { Address: string }[]; Created: string }[];
    };
    return inbox.messages
        .filter((m) => m.To.some((to) => to.Address === email))
        .sort((a, b) => Date.parse(b.Created) - Date.parse(a.Created));
}
async function newMail(email: string, previous: Set<string>) {
    let id: string | undefined;
    await expect
        .poll(
            async () => {
                id = (await messages(email)).find(
                    (m) => !previous.has(m.ID),
                )?.ID;
                return !!id;
            },
            { timeout: 15000 },
        )
        .toBe(true);
    const response = await fetch(`${mailpit}/api/v1/message/${id}`);
    if (!response.ok) throw new Error("Synthetic mail unavailable.");
    return (await response.json()) as { HTML: string; Text: string };
}
function localLink(mail: { HTML: string; Text: string }, pattern: RegExp) {
    const links =
        (mail.HTML + " " + mail.Text).match(/https?:\/\/[^\s<>"']+/g) ?? [];
    const href = links
        .map((s) => s.replace(/&amp;/g, "&"))
        .find((s) => pattern.test(s));
    if (!href || new URL(href).origin !== origin)
        throw new Error("Invitation must target the isolated local app.");
    return href;
}
async function layout(page: Page, info: TestInfo, name: string) {
    await expect(page.locator("html")).toHaveAttribute("dir", "rtl");
    expect(
        await page.evaluate(
            () => document.documentElement.scrollWidth <= innerWidth + 1,
        ),
    ).toBe(true);
    await page.screenshot({
        path: info.outputPath(name + ".png"),
        fullPage: true,
    });
}
test.beforeEach(({}, info) => {
    fixture("reset", info.project.name);
});
test.afterEach(({}, info) => {
    fixture("clean", info.project.name);
});
test("Hebrew RTL staff template placement through two independent recipients to retained final agreement", async ({
    page,
    browser,
}, info) => {
    const data = fixture("reset", info.project.name);
    const errors: string[] = [];
    page.on("pageerror", (e) => errors.push(e.message));
    const before = new Set((await messages(data.staff_email)).map((m) => m.ID));
    await page.goto("/login");
    await page.locator("#email").fill(data.staff_email);
    await page.locator('[data-test="login-button"]').click();
    const login = await newMail(data.staff_email, before);
    await page.goto(localLink(login, /\/magic-login\//));
    await expect(page).toHaveURL(origin + "/dashboard");
    await page.goto("/signatures/templates");
    await page.screenshot({
        path: info.outputPath("templates-initial-rtl.png"),
        fullPage: true,
    });
    await expect(
        page.getByRole("button", { name: h("Upload template"), exact: true }),
    ).toBeVisible();
    await page
        .getByRole("button", { name: h("Upload template"), exact: true })
        .click();
    await page
        .getByLabel(h("Template name"), { exact: true })
        .fill("Fictional agreement");
    await page
        .getByLabel(h("PDF document"), { exact: true })
        .setInputFiles(resolve("tests/Fixtures/signatures/demo.pdf"));
    await page
        .getByRole("combobox", {
            name: h("Recipient verification"),
            exact: true,
        })
        .selectOption("email");
    await page
        .getByLabel(h("Signing consent wording"), { exact: true })
        .fill("TEST ONLY — הסכם בדוי לבדיקת חתימה אלקטרונית, ללא עסקה אמיתית.");
    await page
        .getByRole("button", {
            name: h("Upload and place fields"),
            exact: true,
        })
        .click();
    await expect(page).toHaveURL(/\/signatures\/templates\/\d+$/);
    await expect(page.locator(".signatures-editor-page img")).toHaveCount(2);
    await expect
        .poll(() =>
            page
                .locator(".signatures-editor-page img")
                .evaluateAll((imgs) =>
                    imgs.every(
                        (img) =>
                            (img as HTMLImageElement).complete &&
                            (img as HTMLImageElement).naturalWidth > 0,
                    ),
                ),
        )
        .toBe(true);
    const roleLabel = page.getByLabel(
        h("Role {number}").replace("{number}", "1"),
        { exact: true },
    );
    await roleLabel.fill("Customer");
    await page
        .getByRole("button", { name: h("Add recipient role"), exact: true })
        .click();
    await page
        .getByLabel(h("Role {number}").replace("{number}", "2"), {
            exact: true,
        })
        .fill("Provider");
    async function place(
        type: string,
        label: string,
        key: string,
        pageNo: number,
        x: number,
        y: number,
        source?: string,
        role?: string,
    ) {
        await page.getByRole("button", { name: h(type), exact: true }).click();
        const canvas = page.locator(".signatures-editor-page").nth(pageNo - 1);
        await canvas.scrollIntoViewIfNeeded();
        const box = await canvas.boundingBox();
        if (!box) throw new Error("Page unavailable.");
        await canvas.click({
            position: { x: box.width * x, y: box.height * y },
        });
        await page.getByLabel(h("Field label"), { exact: true }).fill(label);
        await page.getByLabel(h("Field key"), { exact: true }).fill(key);
        if (source)
            await page
                .getByRole("combobox", {
                    name: h("Completed from"),
                    exact: true,
                })
                .selectOption(source);
        if (role)
            await page
                .getByRole("combobox", {
                    name: h("Recipient role"),
                    exact: true,
                })
                .selectOption(role);
    }
    await place(
        "Text",
        "Customer name",
        "customer_name",
        1,
        0.15,
        0.2,
        "contact.name",
    );
    await place("Text", "Fee ILS", "fee_ils", 1, 0.15, 0.35);
    await place(
        "Signature",
        "Customer signature",
        "customer_signature",
        1,
        0.15,
        0.7,
        "recipient",
        "signer",
    );
    const field = page.getByRole("button", {
        name: h("Select field {label}").replace(
            "{label}",
            "Customer signature",
        ),
        exact: true,
    });
    await page.getByLabel(h("Left (%)"), { exact: true }).fill("15");
    await field.focus();
    await field.press("ArrowRight");
    await expect(page.getByLabel(h("Left (%)"), { exact: true })).toHaveValue(
        "15.5",
    );
    await place(
        "Signature",
        "Provider signature",
        "provider_signature",
        2,
        0.15,
        0.6,
        "recipient",
        "signer_1",
    );
    await place(
        "Date",
        "Confirmation date",
        "confirmation_date",
        2,
        0.15,
        0.35,
        "recipient",
        "signer_1",
    );
    await layout(page, info, "template-editor-rtl");
    const editorForm = page.locator("form").filter({
        has: page.getByRole("button", {
            name: h("Save new template version"),
            exact: true,
        }),
    });
    expect(
        await editorForm.evaluate((form) =>
            (form as HTMLFormElement).checkValidity(),
        ),
    ).toBe(true);
    await page
        .getByRole("button", {
            name: h("Save new template version"),
            exact: true,
        })
        .click();
    await expect(
        page.getByRole("combobox", {
            name: h("Template version"),
            exact: true,
        }),
    ).toHaveValue("2");
    await page.reload();
    const initialData = await page
        .locator('script[data-page="app"]')
        .textContent();
    const initial = initialData ? JSON.parse(initialData) : null;
    expect(initial?.props?.version?.fields).toHaveLength(5);
    expect(
        initial.props.version.fields.every(
            (field: {
                page: unknown;
                font_size: unknown;
                x: unknown;
                y: unknown;
                width: unknown;
                height: unknown;
                required: unknown;
            }) =>
                [
                    field.page,
                    field.font_size,
                    field.x,
                    field.y,
                    field.width,
                    field.height,
                ].every((value) => typeof value === "number") &&
                typeof field.required === "boolean",
        ),
    ).toBe(true);
    expect(errors).toEqual([]);
    await expect(page.locator(".signatures-field")).toHaveCount(5);
    await page
        .getByRole("link", { name: h("Prepare document"), exact: true })
        .first()
        .click();
    await page.getByLabel(h("Search contacts"), { exact: true }).fill("Yael");
    await page
        .getByRole("combobox", { name: h("Contact"), exact: true })
        .selectOption(String(data.contact_id));
    await page.getByLabel("Fee ILS", { exact: false }).fill("1500");
    const signers = page.locator(".signatures-recipient");
    for (const [index, name, email] of [
        [0, "Yael Levi", data.first_email],
        [1, "Oren Cohen", data.second_email],
    ] as const) {
        await signers
            .nth(index)
            .getByLabel(h("Full name"), { exact: true })
            .fill(name);
        await signers
            .nth(index)
            .getByLabel(h("Email"), { exact: true })
            .fill(email);
        await signers
            .nth(index)
            .getByLabel(h("Asserted signing capacity"), { exact: false })
            .fill(index ? "Provider representative" : "Customer");
    }
    await layout(page, info, "prepare-rtl");
    await page
        .getByRole("button", {
            name: h("Create draft and review"),
            exact: true,
        })
        .click();
    await expect(page).toHaveURL(/\/signatures\/requests\/[a-f0-9-]+$/);
    const requestUrl = page.url();
    await page
        .getByRole("link", { name: h("Edit draft"), exact: true })
        .click();
    await expect(
        page
            .locator(".signatures-recipient")
            .first()
            .getByLabel(h("Full name"), { exact: true }),
    ).toHaveValue("Yael Levi");
    await expect(page.getByLabel("Fee ILS", { exact: false })).toHaveValue(
        "1500",
    );
    await page.getByLabel("Fee ILS", { exact: false }).fill("1600");
    await page
        .getByRole("button", { name: h("Save draft and review"), exact: true })
        .click();
    await expect(page).toHaveURL(requestUrl);

    await expect(
        page.getByRole("button", {
            name: h("Send signing invitations"),
            exact: true,
        }),
    ).toBeDisabled();
    await page
        .getByRole("checkbox", {
            name: h("I reviewed this document and the recipient details."),
            exact: true,
        })
        .check();
    const invitations = new Set(
        (await messages(data.first_email)).map((m) => m.ID),
    );
    await page
        .getByRole("button", {
            name: h("Send signing invitations"),
            exact: true,
        })
        .click();
    const first = await newMail(data.first_email, invitations);
    await expect(
        page.getByRole("button", { name: h("Send reminder"), exact: true }),
    ).toBeVisible();
    await layout(page, info, "request-sent-rtl");
    async function sign(
        email: string,
        mail: { HTML: string; Text: string },
        name: string,
        index: number,
    ) {
        const context = await browser.newContext({ ...info.project.use });
        const recipient = await context.newPage();
        recipient.on("pageerror", (e) => errors.push(e.message));
        await recipient.goto(localLink(mail, /\/sign\/invitation\//));
        await expect(recipient.locator("html")).toHaveAttribute("dir", "rtl");
        await recipient
            .getByRole("button", {
                name: g("Continue to verification"),
                exact: true,
            })
            .click();
        await expect(
            recipient.getByLabel(g("Verification code"), { exact: true }),
        ).toBeVisible();
        const signingSession = new URL(recipient.url()).searchParams.get(
            "signing_session_id",
        );
        expect(signingSession).toMatch(/^[a-f0-9-]{36}$/);
        const canonical = recipient.url();
        await recipient.goto("/sign");
        await expect(recipient).toHaveURL(canonical);
        await expect(
            recipient.locator(
                'form[action^="/sign/challenge"] input[name="signing_session_id"]',
            ),
        ).toHaveValue(signingSession!);
        await expect(
            recipient.locator(
                'form[action^="/sign/verify"] input[name="signing_session_id"]',
            ),
        ).toHaveValue(signingSession!);
        const prior = new Set((await messages(email)).map((m) => m.ID));
        await recipient
            .getByRole("button", {
                name: g("Send verification code"),
                exact: true,
            })
            .click();
        const otpMail = await newMail(email, prior);
        const code = (otpMail.Text + " " + otpMail.HTML).match(
            /\b\d{6}\b/,
        )?.[0];
        if (!code) throw new Error("Synthetic verification code unavailable.");
        await recipient
            .getByLabel(g("Verification code"), { exact: true })
            .fill(code);
        await recipient
            .getByRole("button", { name: g("Verify and review"), exact: true })
            .click();
        await expect(
            recipient.locator(".signature-document-pages img"),
        ).toHaveCount(2);
        await expect
            .poll(() =>
                recipient
                    .locator(".signature-document-pages img")
                    .evaluateAll((imgs) =>
                        imgs.every(
                            (img) =>
                                (img as HTMLImageElement).complete &&
                                (img as HTMLImageElement).naturalWidth > 0,
                        ),
                    ),
            )
            .toBe(true);
        await expect(recipient).toHaveURL(canonical);
        await expect(
            recipient.locator(
                'form[action^="/sign/accept"] input[name="signing_session_id"]',
            ),
        ).toHaveValue(signingSession!);
        await expect(
            recipient.locator(
                'form[action^="/sign/decline"] input[name="signing_session_id"]',
            ),
        ).toHaveValue(signingSession!);
        await expect(
            recipient.getByRole("link", {
                name: g("Download agreement"),
                exact: true,
            }),
        ).toHaveAttribute(
            "href",
            `/sign/document?signing_session_id=${signingSession}`,
        );
        for (const image of await recipient
            .locator(".signature-document-pages img")
            .all()) {
            expect(
                new URL(
                    (await image.getAttribute("src"))!,
                    origin,
                ).searchParams.get("signing_session_id"),
            ).toBe(signingSession);
        }
        await expect(recipient.getByRole("navigation")).toHaveCount(0);
        if (!index)
            await recipient.locator("#field-customer_signature").fill(name);
        else {
            const drawing = recipient.locator(
                '[data-signature-canvas="provider_signature"]',
            );
            await drawing.scrollIntoViewIfNeeded();
            const bounds = await drawing.boundingBox();
            if (!bounds) throw new Error("Signature canvas unavailable.");
            for (const points of [
                [
                    [0.1, 0.2],
                    [0.2, 0.35],
                    [0.3, 0.25],
                ],
                [
                    [0.55, 0.65],
                    [0.65, 0.5],
                    [0.75, 0.65],
                ],
                [[0.9, 0.15]],
            ] as [number, number][][]) {
                await recipient.mouse.move(
                    bounds.x + bounds.width * points[0][0],
                    bounds.y + bounds.height * points[0][1],
                );
                await recipient.mouse.down();
                for (const point of points.slice(1))
                    await recipient.mouse.move(
                        bounds.x + bounds.width * point[0],
                        bounds.y + bounds.height * point[1],
                        { steps: 3 },
                    );
                await recipient.mouse.up();
            }
            const vector = JSON.parse(
                await recipient
                    .locator('[data-signature-points="provider_signature"]')
                    .inputValue(),
            );
            expect(vector.strokes).toHaveLength(3);
            expect(vector.strokes[2]).toHaveLength(2);
            expect(vector.strokes[2][0]).toEqual(vector.strokes[2][1]);
        }
        if (index)
            await recipient
                .locator("#field-confirmation_date")
                .fill("2026-12-08");
        await recipient.locator('input[name="consent"]').check();
        await layout(recipient, info, `recipient-${index + 1}-review-rtl`);
        await recipient
            .getByRole("button", { name: g("Confirm and sign"), exact: true })
            .click();
        await expect(
            recipient.getByRole("heading", {
                name: g("Your signature was recorded"),
                exact: true,
            }),
        ).toBeVisible();
        await context.close();
    }
    const secondBefore = new Set(
        (await messages(data.second_email)).map((m) => m.ID),
    );
    await sign(data.first_email, first, "Yael Levi", 0);
    const second = await newMail(data.second_email, secondBefore);
    await sign(data.second_email, second, "Oren Cohen", 1);
    await page.goto(requestUrl);
    await expect(
        page.getByText(
            h("The completed document and evidence are retained below."),
            { exact: true },
        ),
    ).toBeVisible();
    await expect(
        page.getByRole("link", {
            name: h("Export agreement and evidence"),
            exact: true,
        }),
    ).toBeVisible();
    await layout(page, info, "request-completed-rtl");
    await expect(
        page.getByRole("button", {
            name: h("Resend completed copy"),
            exact: true,
        }),
    ).toHaveCount(2);
    const inspected = fixture("inspect", info.project.name);
    const records = inspected.requests;
    expect(records).toHaveLength(1);
    expect(records[0].status).toBe("completed");
    expect(records[0].acceptances).toBe(2);
    expect(
        records[0].recipients.map((p: { status: string }) => p.status),
    ).toEqual(["signed", "signed"]);
    expect(
        records[0].artifacts.some((a: { kind: string }) => a.kind === "final"),
    ).toBe(true);
    if (
        process.env.SIGNATURES_RECOVERY_CAPTURE === "1" &&
        info.project.name === "desktop"
    ) {
        const captured = execFileSync(
            "/usr/bin/python3",
            ["scripts/signatures-recovery-rehearsal.py", "capture"],
            { timeout: 90000, encoding: "utf8" },
        );
        writeFileSync(
            "/private/tmp/basecrm-signatures-recovery-capture.json",
            captured,
            { mode: 0o600 },
        );
    }
    const final = records[0].artifacts.find(
        (artifact: { kind: string }) => artifact.kind === "final",
    );
    const downloaded = page.waitForEvent("download");
    await page.locator(`a[href$="/artifacts/${final.id}"]`).click();
    const download = await downloaded;
    const pdfPath = info.outputPath("final-agreement.pdf");
    await download.saveAs(pdfPath);
    const pdfCheck = JSON.parse(
        execFileSync(
            inspected.pdf_python,
            ["packages/awove/signatures/tests/verify-browser-pdf.py", pdfPath],
            { encoding: "utf8", timeout: 20000 },
        ),
    );
    expect(pdfCheck.field_checks).toHaveLength(5);
    await page.goto(`/people/contacts/${data.contact_id}`);
    await expect(
        page.getByRole("heading", {
            name: g("Signatures and agreements"),
            exact: true,
        }),
    ).toBeVisible();
    await expect(
        page
            .getByRole("region", {
                name: h("Signature requests and completed agreements"),
                exact: true,
            })
            .getByRole("table"),
    ).toBeVisible();
    await layout(page, info, "contact-signatures-panel-rtl");
    expect(errors).toEqual([]);
});
