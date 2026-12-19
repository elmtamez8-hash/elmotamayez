import type { Page } from "@playwright/test";

/**
 * The sidebar, used the way a person uses it.
 *
 * One copy for every spec: each file carried its own `openNav` and clicked an
 * unscoped link, so the day the dashboard grew shortcuts with the same names
 * and the long groups learned to fold, thirty walks broke at once.
 */
export function navLink(page: Page, name: string | RegExp) {
  return page
    .getByRole("navigation", { name: "التنقّل الرئيسي" })
    .getByRole("link", { name, exact: typeof name === "string" });
}

/**
 * Opens the drawer (below `md`) and unfolds every group.
 *
 * Decided from the viewport, never from `isVisible()`: the shell renders
 * «جارٍ التحميل…» until auth resolves, so an immediate check answers false for
 * a button that is about to appear. Clicking auto-waits; the check does not.
 */
export async function openNav(page: Page): Promise<void> {
  if ((page.viewportSize()?.width ?? 1440) < 768) {
    await page.getByRole("button", { name: "فتح التنقّل" }).click();
  }

  const nav = page.getByRole("navigation", { name: "التنقّل الرئيسي" });
  await nav.waitFor();

  // Folded groups are <details>; their links are not clickable until opened.
  for (let folded = nav.locator("details:not([open]) > summary"); (await folded.count()) > 0; ) {
    await folded.first().click();
  }
}
