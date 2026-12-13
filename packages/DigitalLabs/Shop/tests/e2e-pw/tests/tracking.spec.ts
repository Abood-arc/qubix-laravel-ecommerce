/**
 * Shopping events for the Meta pixel and Google tag (packages/DigitalLabs/Tracking), end to end.
 *
 * The store sends them to whatever pixel and tag the admin's Custom JavaScript defines. This test
 * puts stand-ins there (fbq and gtag that only record their calls), walks a guest from a product
 * page to a placed order, and checks what each step sent. The stand-ins are removed afterwards.
 *
 * Needs the same throwaway setup as tests/shiprocket.spec.ts (its seed: INR store, Free Shipping,
 * Cash on Delivery, the product `shiprocket-e2e-bag`). Never point it at a live or shared database.
 *
 * Run: APP_URL=http://localhost:8282 npx playwright test tests/tracking.spec.ts
 */
import { type Browser, type Page, type TestInfo } from "@playwright/test";
import { test, expect } from "../setup";
import { loginAsAdmin } from "../utils/admin";

const PRODUCT_URL_KEY = "shiprocket-e2e-bag";

const ROUND_TRIP = { timeout: 60_000 };

const RECORDER = [
    "window.__tracked = [];",
    "window.fbq = function () { window.__tracked.push(['fbq'].concat([].slice.call(arguments))); };",
    "window.gtag = function () { window.__tracked.push(['gtag'].concat([].slice.call(arguments))); };",
].join("\n");

test.describe.configure({ timeout: 300_000 });

async function setCustomJavascript(page: Page, code: string) {
    await page.goto("admin/configuration/general/content");
    await page.waitForLoadState("networkidle");

    await page.locator('textarea[name$="[custom_scripts][custom_javascript]"]').fill(code);

    const saved = page.waitForResponse(
        (response) =>
            response.url().endsWith("admin/configuration/general/content") && response.request().method() === "POST",
        ROUND_TRIP
    );

    await page.getByRole("button", { name: "Save Configuration" }).click();

    expect((await saved).status()).toBe(302);
}

/**
 * The calls made on this page: ["fbq" | "gtag", ...arguments].
 */
async function tracked(page: Page): Promise<unknown[][]> {
    return page.evaluate(() => (window as unknown as { __tracked: unknown[][] }).__tracked ?? []);
}

async function metaEvent(page: Page, name: string) {
    await expect.poll(async () => (await tracked(page)).some((call) => call[0] === "fbq" && call[2] === name), ROUND_TRIP).toBe(true);

    return (await tracked(page)).find((call) => call[0] === "fbq" && call[2] === name)!;
}

async function googleEvent(page: Page, name: string) {
    await expect.poll(async () => (await tracked(page)).some((call) => call[0] === "gtag" && call[1] === "event" && call[2] === name), ROUND_TRIP).toBe(true);

    return (await tracked(page)).find((call) => call[0] === "gtag" && call[1] === "event" && call[2] === name)!;
}

async function asAdmin(browser: Browser, testInfo: TestInfo, work: (page: Page) => Promise<void>) {
    const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
    const page = await context.newPage();

    await loginAsAdmin(page);
    await work(page);
    await context.close();
}

test.describe.serial("Shopping events for the Meta pixel and Google tag", () => {
    test.beforeAll(async ({ browser }, testInfo) => {
        await asAdmin(browser, testInfo, (page) => setCustomJavascript(page, RECORDER));
    });

    test.afterAll(async ({ browser }, testInfo) => {
        await asAdmin(browser, testInfo, (page) => setCustomJavascript(page, ""));
    });

    test("a guest's visit, from the product page to the order", async ({ shopPage: page }) => {
        // Product page.
        await page.goto(PRODUCT_URL_KEY);

        const viewContent = await metaEvent(page, "ViewContent");

        expect(viewContent[3]).toMatchObject({ content_type: "product", currency: "INR", num_items: 1 });
        expect((viewContent[3] as { content_ids: string[] }).content_ids).toHaveLength(1);

        const sku = (viewContent[3] as { content_ids: string[] }).content_ids[0];

        expect(await googleEvent(page, "view_item")).toMatchObject([
            "gtag", "event", "view_item", { currency: "INR", items: [{ item_id: sku, quantity: 1 }] },
        ]);

        // Add to Cart, read off the cart's answer.
        await page.getByRole("button", { name: "Add To Cart" }).first().click();

        const addToCart = await metaEvent(page, "AddToCart");

        expect(addToCart[3]).toMatchObject({ content_ids: [sku], contents: [{ id: sku, quantity: 1 }], currency: "INR" });
        expect(await googleEvent(page, "add_to_cart")).toMatchObject(["gtag", "event", "add_to_cart", { items: [{ item_id: sku, quantity: 1 }] }]);

        // Checkout opened.
        await page.goto("checkout/onepage");

        expect((await metaEvent(page, "InitiateCheckout"))[3]).toMatchObject({ content_ids: [sku], num_items: 1, currency: "INR" });
        await googleEvent(page, "begin_checkout");

        // Address, delivery, payment.
        await page.locator('input[name="billing.first_name"]').fill("Asha");
        await page.locator('input[name="billing.last_name"]').fill("Guest");
        await page.locator('input[name="billing.email"]').fill("asha.tracking@example.test");
        await page.locator('input[name="billing.address.[0]"]').first().fill("12 Janpath Road");

        const countries = page.locator('select[name="billing.country"]');

        if (await countries.count()) {
            await countries.selectOption("IN");
        }

        await page.locator('select[name="billing.state"]').selectOption("DL");
        await page.locator('input[name="billing.city"]').fill("New Delhi");
        await page.locator('input[name="billing.postcode"]').fill("110001");
        await page.locator('input[name="billing.phone"]').fill("9876543210");
        await page.getByRole("button", { name: "Proceed" }).click();

        await page.getByText("Free Shipping").first().click(ROUND_TRIP);
        await page.getByAltText("Cash On Delivery").click(ROUND_TRIP);

        expect((await metaEvent(page, "AddPaymentInfo"))[3]).toMatchObject({ content_ids: [sku], currency: "INR" });
        expect(await googleEvent(page, "add_payment_info")).toMatchObject(["gtag", "event", "add_payment_info", { payment_type: "cashondelivery" }]);

        // Order placed: the thank-you page sends the purchase, numbered.
        await page.getByRole("button", { name: "Place Order" }).click();
        await expect(page.getByText("Thank you for your order!")).toBeVisible(ROUND_TRIP);

        const orderNumber = (await page.getByText(/Your order id is #/).innerText()).match(/#(\S+)/)![1];

        const purchase = await metaEvent(page, "Purchase");

        expect(purchase[3]).toMatchObject({ content_ids: [sku], currency: "INR" });
        expect(purchase[4]).toEqual({ eventID: `order-${orderNumber}` });
        expect(await googleEvent(page, "purchase")).toMatchObject([
            "gtag", "event", "purchase", { transaction_id: orderNumber, currency: "INR", items: [{ item_id: sku }] },
        ]);

        // Each sent once.
        const names = (await tracked(page)).filter((call) => call[0] === "fbq").map((call) => call[2]);

        expect(names.filter((name) => name === "Purchase")).toHaveLength(1);
    });
});
