import { fireEvent, render, screen, waitFor } from "@testing-library/react";
import { beforeEach, describe, expect, it, vi } from "vitest";

const fileSource = vi.fn((path: string) => ({ url: `/api/v1${path}`, httpHeaders: { Authorization: "Bearer t" } }));
const download = vi.fn();
const openPdf = vi.fn();

vi.mock("@/lib/api", async (importOriginal) => ({
  ...(await importOriginal<typeof import("@/lib/api")>()),
  api: { fileSource: (p: string) => fileSource(p), download: (...a: unknown[]) => download(...a) },
}));
vi.mock("@/lib/whiteboard/pdf-pages", () => ({ openPdf: (...a: unknown[]) => openPdf(...a) }));

import { PdfBookViewer } from "./PdfBookViewer";

describe("PdfBookViewer", () => {
  beforeEach(() => {
    download.mockReset();
    openPdf.mockReset();
  });

  it("draws one canvas per page, never an iframe", async () => {
    openPdf.mockResolvedValue({
      pdf: { numPages: 3, getPage: vi.fn(() => new Promise(() => undefined)) },
      task: { destroy: vi.fn(async () => undefined) },
    });

    const { container } = render(<PdfBookViewer path="/books/b1/file" title="رياضيات" />);

    expect(screen.getByRole("status").textContent).toContain("جارٍ تحميل");
    await waitFor(() => expect(container.querySelectorAll("canvas")).toHaveLength(3));
    expect(container.querySelector("iframe")).toBeNull();
    expect(openPdf).toHaveBeenCalledWith({ url: "/api/v1/books/b1/file", httpHeaders: { Authorization: "Bearer t" } });
  });

  it("shows a retryable error when the file cannot be fetched", async () => {
    openPdf.mockRejectedValueOnce(new Error("boom")).mockResolvedValueOnce({
      pdf: { numPages: 1, getPage: vi.fn(() => new Promise(() => undefined)) },
      task: { destroy: vi.fn(async () => undefined) },
    });

    const { container } = render(<PdfBookViewer path="/books/b1/file" title="رياضيات" />);

    await screen.findByText("تعذّر فتح الكتاب");
    fireEvent.click(screen.getByRole("button", { name: /إعادة|أعد/ }));
    await waitFor(() => expect(container.querySelectorAll("canvas")).toHaveLength(1));
  });

  it("downloads under the book's title", () => {
    openPdf.mockReturnValue(new Promise(() => undefined));
    render(<PdfBookViewer path="/books/b1/file" title="رياضيات" />);

    fireEvent.click(screen.getByRole("button", { name: "تنزيل" }));
    expect(download).toHaveBeenCalledWith("/books/b1/file", "رياضيات.pdf");
  });
});
