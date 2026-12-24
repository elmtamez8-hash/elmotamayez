import { api } from "./api";
import type { UploadTicket } from "./media";

/**
 * The teacher's store: books and notes, digital or printed (spec 011 · US1).
 *
 * The types below mirror `StoreItemResource`, `StoreOrderResource` and
 * `ShipmentResource` field for field. Read the PHP resource before changing one:
 * a type that claims a field the API does not send renders a blank with no error
 * anywhere, which is how `/enrollments` spent four phases showing «كورس رقم »
 * and nothing after it.
 *
 * ⚠️ NO `teacher_net_minor` AND NO `amount_minor` ANYWHERE IN THIS FILE. The
 * server does not send either — the teacher's share is derived in the browser
 * from the price and the published rate, and the buyer's money key is
 * `total_minor`. A field added here that the API does not have is a field
 * somebody will later "fix" by adding it to the Resource, which fails the build
 * in `ContextIsolationTest`.
 */

export type StoreItemKind = "digital" | "physical";

export type ShipmentStatus = "pending" | "packed" | "shipped" | "delivered" | "returned";

export interface StoreItem {
  uuid: string;
  kind: StoreItemKind;
  kind_label: string;
  title: string;
  excerpt: string | null;
  description: string | null;
  price_minor: number;
  currency: string;
  shipping_fee_minor: number | null;
  /**
   * ⚠️ `null` MEANS «CANNOT RUN OUT», NOT ZERO. A digital item has no stock, and
   * a screen that renders `stock ?? 0` tells every buyer the file is sold out.
   */
  stock: number | null;
  is_active: boolean;
  cover_url: string | null;
  course?: { uuid: string | null; title: string | null };
  created_at: string | null;
}

/** The teacher's view: the buyer's fields plus the shelf-only ones (`ManageStoreItemResource`). */
export interface ManagedStoreItem extends StoreItem {
  /** Basis points. 1000 = 10%. Integers all the way, never a float. Never sent to a buyer. */
  commission_bps: number;
  /** Major units («150.00») — what the form fills from; it never converts. */
  price: string;
  shipping_fee: string | null;
  /** For the subject picker; the public store's subject filter. */
  subject_slug?: string | null;
  file?: { uuid: string; name: string | null; status: string } | null;
  /** The replaced file, while it can still be brought back (thirty days). */
  previous_file?: { uuid: string; name: string | null; kept_until: string | null } | null;
}

export interface Shipment {
  uuid: string;
  status: ShipmentStatus;
  status_label: string;
  /**
   * ⚠️ SENT BY THE SERVER, NEVER DERIVED HERE. The ladder is a list rather than
   * an order — `returned` follows a delivery attempt and nothing else — and a
   * client that guessed it would offer «مُرتجَع» after «وصل». Two spellings of
   * one rule put one answer on the screen and another at the door.
   */
  next_statuses: Array<{ value: ShipmentStatus; label: string }>;
  tracking_ref: string | null;
  status_changed_at: string | null;
  /** Present only for a reader holding `store.shipments.manage`. */
  recipient_name?: string;
  phone?: string;
  address_line?: string;
  notes?: string | null;
}

export interface StorePurchase {
  uuid: string;
  quantity: number;
  unit_price_minor: number;
  discount_minor: number;
  shipping_minor: number;
  /**
   * ⚠️ WHAT THE BUYER MUST TRANSFER, POSTAGE INCLUDED. It omitted the shipping
   * once: a printed purchase showed 50 while the order was waiting for 65, so the
   * buyer sent what this screen told them and the payment callback answered
   * `mismatch` — no delivery, no refund, and a reconciliation case opened over
   * our own arithmetic.
   */
  total_minor: number;
  currency: string;
  is_fulfilled: boolean;
  opened_at: string | null;
  refunded_at: string | null;
  /**
   * ⚠️ READ, NEVER RECOMPUTED. The two conditions are a clock and a flag, and a
   * button enabled by a client-side guess is a button the server then refuses.
   */
  is_refundable: boolean;
  purchased_at: string | null;
  item?: StoreItem;
  shipment?: Shipment;
}

type Paginated<T> = { data: T[]; meta?: { total: number; current_page: number; last_page: number } };

/**
 * The shape a product form submits, named so `updateItem` can reuse it.
 * `Parameters<typeof store.createItem>[0]` would make `store` reference itself
 * inside its own initialiser — TS7022, and the whole object silently becomes
 * `any`.
 */
export interface StoreItemInput {
  kind: StoreItemKind;
  title: string;
  /** Major units as typed («150» or «150.50»); the server converts. */
  price: string;
  description?: string | null;
  excerpt?: string | null;
  course_uuid?: string | null;
  /** `""` or absent falls back to the linked course's subject. */
  subject_slug?: string | null;
  media_asset_uuid?: string | null;
  stock?: number | null;
  shipping_fee?: string | null;
  is_active?: boolean;
}

/**
 * «150.50» ⇒ 15050, for the share preview only — the server converts what is
 * saved (`MinorUnits`). Parsed as text like the server does, never `* 100`
 * (0.29 * 100 is 28.999…). null when it is not an amount with ≤ 2 decimals.
 */
export function majorToMinor(major: string): number | null {
  const match = /^(\d{1,9})(?:\.(\d{1,2}))?$/.exec(major.trim());

  return match === null ? null : Number(match[1]) * 100 + Number((match[2] ?? "").padEnd(2, "0"));
}

/**
 * What the teacher keeps, in minor units.
 *
 * Computed in the browser from the two numbers the server sends, because sending
 * the net itself would put the platform's cut one subtraction away from anybody
 * who can open the network tab — including the student.
 *
 * Floors, matching `StoreSettings::commissionOn()`. A different rounding here
 * shows the teacher a riyal they will not receive.
 */
export function teacherNetMinor(priceMinor: number, commissionBps: number): number {
  return priceMinor - Math.floor((priceMinor * commissionBps) / 10_000);
}

export type CouponSubjectKind = "store_item" | "course" | "credit_package";

/**
 * ONE discount and where it came from — mirrors `AppliedDiscount::toArray()`.
 *
 * ⚠️ SINGULAR, BECAUSE THE POLICY IS «THE HIGHEST ALONE APPLIES». A list here
 * would invite a component to sum it, which is the stacking rule being
 * re-decided in TypeScript by somebody who does not know they are deciding it.
 *
 * ⚠️ AND THE SERVER SENDS NO COUPON DETAIL — no ceiling, no remaining count, no
 * scope. A preview that returned them would be a free enumeration tool on the
 * one endpoint built to be guessed at. `label` is the sentence to show; the
 * client does not compose one.
 */
export interface AppliedDiscount {
  discount_minor: number;
  source: "none" | "coupon" | "sibling";
  label: string | null;
}

export const store = {
  // ── The teacher ──────────────────────────────────────────────────────────
  items: () => api.get<Paginated<ManagedStoreItem>>("/store/items"),

  /*
   * ⚠️ THE BARE RESOURCE, NOT `{ data }`. `StoreItemController` and
   * `ShipmentController` return a Resource directly, and `JsonResource::
   * withoutWrapping()` is global — so the body IS the item. Typed as `{ data }`
   * these three read `undefined` after a successful write: the shipment screen
   * threw inside its own `try` and printed an error over a move that had
   * happened, and the item form handed `undefined` to `onSaved`.
   */
  createItem: (body: StoreItemInput) => api.post<ManagedStoreItem>("/store/items", body),

  updateItem: (uuid: string, body: StoreItemInput) =>
    api.put<ManagedStoreItem>(`/store/items/${uuid}`, body),

  /** The product's own upload: reserve, send the bytes (`media.uploadTo`), complete. */
  requestFile: (uuid: string, body: { filename: string; size_bytes?: number }) =>
    api.post<{ asset: { uuid: string }; upload: Pick<UploadTicket, "url" | "method" | "headers"> }>(`/store/items/${uuid}/file`, body),

  completeFile: (uuid: string, assetUuid: string) =>
    api.post<{ uuid: string; status: string }>(`/store/items/${uuid}/file/${assetUuid}/complete`),

  uploadCover: (uuid: string, file: File) => {
    const form = new FormData();
    form.append("cover", file);

    return api.upload<ManagedStoreItem>(`/store/items/${uuid}/cover`, form);
  },

  shipments: () =>
    api.get<Paginated<Shipment> & { meta?: { statuses?: Record<string, string> } }>("/store/shipments"),

  advanceShipment: (uuid: string, body: { status: ShipmentStatus; tracking_ref?: string | null }) =>
    api.patch<Shipment>(`/store/shipments/${uuid}`, body),

  // ── The buyer ────────────────────────────────────────────────────────────
  catalogue: (workspaceUuid: string) =>
    api.get<Paginated<StoreItem>>(`/store/catalogue?workspace_uuid=${encodeURIComponent(workspaceUuid)}`),

  purchases: () => api.get<Paginated<StorePurchase>>("/store/purchases"),

  /**
   * ⚠️ THE IDEMPOTENCY KEY IS THE CLIENT'S JOB, AND WITHOUT IT THE MIDDLEWARE
   * IS A NO-OP. `Idempotent::handle()` returns early when the header is absent
   * — so a double-tapped buy button on a slow connection writes two orders,
   * each waiting for its own bank transfer, and the route's `idempotent` reads
   * as a guard that is not there. Generated here rather than passed in: the key
   * belongs to one attempt, and a caller holding it across retries of a
   * DIFFERENT purchase would replay the wrong order.
   */
  buy: (
    body: {
      item_uuid: string;
      quantity?: number;
      recipient_name?: string;
      phone?: string;
      address_line?: string;
      notes?: string;
      coupon_code?: string;
    },
    idempotencyKey: string,
  ) =>
    api.postIdempotent<StorePurchase>("/store/purchases", body, idempotencyKey),

  /**
   * ⚠️ OPENING IS IRREVERSIBLE FOR THE REFUND. The screen must say so BEFORE the
   * press, not after — the server stamps `first_accessed_at` on the way in.
   */
  open: (uuid: string) => api.post<{ grant_uuid: string }>(`/store/purchases/${uuid}/open`, {}),

  refund: (uuid: string, idempotencyKey: string) =>
    api.postIdempotent<StorePurchase>(
      `/store/purchases/${uuid}/refund`,
      {},
      idempotencyKey,
    ),

  /**
   * What a code is worth, before anything is paid (spec 011 · FR-011).
   *
   * ⚠️ IT CONSUMES NO CEILING, so it is safe to call as the buyer types — but it
   * carries the tightest rate limiter in the product (`throttle:coupon`, ten a
   * minute) because it is the one endpoint whose purpose is to be guessed at.
   * Call it on SUBMIT, never on keystroke.
   *
   * ⚠️ AND `code` MAY BE OMITTED. That is how the family discount reaches a
   * buyer who never types anything: FR-011 asks for the discount to be shown
   * before payment, and an automatic one is still a discount.
   */
  previewDiscount: (body: { kind: CouponSubjectKind; uuid: string; code?: string }) =>
    api.post<AppliedDiscount>("/billing/coupons/preview", body),

  /** One key per attempt. `crypto.randomUUID` is available in every browser this product supports. */
  newIdempotencyKey: (): string => crypto.randomUUID(),
};
