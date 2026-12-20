import { render, screen } from "@testing-library/react";
import { describe, expect, it } from "vitest";

import { LegalDocument } from "./LegalDocument";

/*
| The contact lines come from the platform settings, and an empty setting drops
| its line rather than printing a label with nothing after it.
*/

const Icon = () => null;

function page(supportWhatsapp: string) {
  return render(
    <LegalDocument
      current="terms"
      icon={Icon}
      image="/x.webp"
      title="الشروط والأحكام"
      summary="ملخّص"
      updatedAt="26 سبتمبر 2026"
      platformName="المتميّز"
      supportWhatsapp={supportWhatsapp}
    >
      <p>نصّ البند</p>
    </LegalDocument>,
  );
}

describe("LegalDocument", () => {
  it("shows the text and its date, with no draft banner", () => {
    page("");

    expect(screen.queryByText(/مسودة/)).toBeNull();
    expect(screen.getByText("نصّ البند")).toBeDefined();
    expect(screen.getByText(/آخر تحديث: 26 سبتمبر 2026/)).toBeDefined();
  });

  it("names the platform from the settings", () => {
    page("");

    expect(screen.getByText("المتميّز")).toBeDefined();
  });

  it("drops the support line when no number is set", () => {
    page("");

    expect(screen.queryByText(/واتساب الدعم/)).toBeNull();
  });

  it("names who is responsible, and drops each line that is unset", () => {
    render(
      <LegalDocument
        current="refunds"
        icon={Icon}
        image="/x.webp"
        title="سياسة الاسترجاع"
        summary="ملخّص"
        updatedAt="26 سبتمبر 2026"
        platformName="المتميّز"
        supportWhatsapp=""
        legalName="شركة المتميّز للتعليم"
        postalAddress=""
        contactEmail="privacy@example.com"
      >
        <p>نصّ</p>
      </LegalDocument>,
    );

    expect(screen.getByText("شركة المتميّز للتعليم")).toBeDefined();
    expect(screen.getByText("privacy@example.com")).toBeDefined();
    expect(screen.queryByText(/العنوان:/)).toBeNull();
  });

  it("prints no legal lines at all when none is set", () => {
    page("");

    expect(screen.queryByText(/الجهة المسؤولة/)).toBeNull();
    expect(screen.queryByText(/البريد الإلكتروني:/)).toBeNull();
  });

  it("prints the support number when one is set, in Latin digits", () => {
    page("97455501234");

    // Digit by digit, never grouped — a phone number is text, not a quantity.
    expect(screen.getByText("+97455501234")).toBeDefined();
  });
});
