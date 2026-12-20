"use client";

import Link from "next/link";
import { useCallback, useEffect, useState } from "react";
import { PurchaseDialog } from "@/components/store/PurchaseDialog";
import { StoreItemCard } from "@/components/store/StoreItemCard";
import { Alert } from "@/components/ui/Alert";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { PageHeader } from "@/components/ui/PageHeader";
import { SectionHeading } from "@/components/ui/SectionHeading";
import { ShopIcon, StoreIcon } from "@/components/icons";
import { ConfirmButton } from "@/components/ui/ConfirmButton";
import { EmptyState } from "@/components/ui/states/EmptyState";
import { ErrorState } from "@/components/ui/states/ErrorState";
import { RowsSkeleton } from "@/components/ui/states/LoadingSkeleton";
import { userMessage } from "@/lib/errors";
import { formatMinorMoney } from "@/lib/labels";
import { store, type StoreItem, type StorePurchase } from "@/lib/store";
import { api } from "@/lib/api";
import { SelectField } from "@/components/ui/Field";
import type { Enrollment } from "@/lib/types";
import { useNewest } from "@/lib/use-newest";

/** The note after a purchase, which carries the way to pay. */
const PURCHASED = "purchased";

/**
 * The buyer's store: what they have bought, and what they can buy.
 *
 * ⚠️ «افتح» IS A DESTRUCTIVE CONTROL AND SAYS SO BEFORE THE PRESS. Opening a
 * digital purchase stamps `first_accessed_at` on the server, which closes the
 * refund window for ever — so it goes through `ConfirmButton`, whose two-press
 * arm is the whole point: a control that cannot be taken back must be asked
 * about first, and telling the buyer afterwards is not telling them.
 *
 * ⚠️ AND `is_refundable` IS READ, NEVER RECOMPUTED. The two conditions are a
 * clock and a flag; a button enabled by a client-side guess is a button the
 * server then refuses, with the buyer reading a failure they were invited into.
 */

export default function StorePage() {
  const [purchases, setPurchases] = useState<StorePurchase[]>([]);
  const [state, setState] = useState<"loading" | "ready" | "error">("loading");
  const [buying, setBuying] = useState<StoreItem | null>(null);

  /*
   * ⚠️ THE CATALOGUE NEEDS A WORKSPACE, AND THE STUDENT'S OWN ENROLMENTS ARE
   * WHERE IT COMES FROM. `/store/catalogue` is filtered by an explicit workspace
   * rather than by the global scope — which is inert for a student — so a picker
   * built from anything else would offer teachers the endpoint then answers
   * nothing for. `EnrollmentResource` already sends `workspace_uuid`, so this
   * costs no new endpoint and leaves no surface unreachable.
   */
  const [teachers, setTeachers] = useState<Array<{ uuid: string; name: string }>>([]);
  const [teacherUuid, setTeacherUuid] = useState("");
  const [catalogue, setCatalogue] = useState<StoreItem[]>([]);
  const [problem, setProblem] = useState<string | null>(null);
  const [note, setNote] = useState<string | null>(null);
  const [fileLinks, setFileLinks] = useState<Record<string, string>>({});

  const load = useCallback(() => {
    setState("loading");

    store
      .purchases()
      .then((res) => {
        setPurchases(res.data ?? []);
        setState("ready");
      })
      .catch(() => setState("error"));
  }, []);

  useEffect(load, [load]);

  useEffect(() => {
    api
      .get<{ data: Enrollment[] }>("/enrollments")
      .then((res) => {
        const seen = new Map<string, string>();

        for (const enrolment of res.data ?? []) {
          if (enrolment.workspace_uuid) {
            seen.set(enrolment.workspace_uuid, enrolment.teacher_name ?? "مدرّسك");
          }
        }

        setTeachers([...seen].map(([uuid, name]) => ({ uuid, name })));
      })
      .catch(() => setTeachers([]));
  }, []);

  const newest = useNewest();
  useEffect(() => {
    if (!teacherUuid) {
      setCatalogue([]);

      return;
    }

    newest(store.catalogue(teacherUuid))
      .then((res) => setCatalogue(res.data ?? []))
      .catch(() => setCatalogue([]));
  }, [teacherUuid, newest]);

  async function open(purchase: StorePurchase) {
    setProblem(null);
    setNote(null);

    try {
      const { grant_uuid } = await store.open(purchase.uuid);
      /*
       * ⚠️ THE GRANT IS THE FILE, AND IT USED TO BE THROWN AWAY. This said «تجده
       * الآن في مكتبتك» about a library that does not exist, so a paid book was
       * never shown to its buyer. The grant streams through our own route
       * (`/playback/{grant}/stream`, relative — the same door a lesson's file
       * uses), and the buyer opens it with a click of their own: a tab opened
       * after an `await` is what popup blockers stop.
       */
      setFileLinks((links) => ({ ...links, [purchase.uuid]: `/api/v1/playback/${grant_uuid}/stream` }));
      // The grant lives `media.grant_ttl_seconds` (300 by default); take the link
      // down before it would answer a raw refusal. «افتح الملف» issues a new one.
      window.setTimeout(
        () => setFileLinks((links) => Object.fromEntries(Object.entries(links).filter(([key]) => key !== purchase.uuid))),
        240_000,
      );
      setNote("الملف جاهز. اضغط «اعرض الملف» لفتحه.");
      load();
    } catch (error) {
      setProblem(userMessage(error));
    }
  }

  async function refund(purchase: StorePurchase) {
    setProblem(null);
    setNote(null);

    try {
      await store.refund(purchase.uuid, store.newIdempotencyKey());
      setNote("سُجِّل طلب الاسترداد، ويصلك المبلغ بالطريقة التي دفعتَ بها.");
      load();
    } catch (error) {
      setProblem(userMessage(error));
    }
  }

  if (buying) {
    return (
      <PurchaseDialog
        item={buying}
        onDone={() => {
          setBuying(null);
          setNote(PURCHASED);
          load();
        }}
        onCancel={() => setBuying(null)}
      />
    );
  }

  return (
    <div className="space-y-6">
      <PageHeader
        Icon={StoreIcon}
        title="مشترياتي"
        description="الكتب والمذكّرات التي اشتريتَها من مدرّسيك، وحالة كلٍّ منها."
      />

      {problem && <Alert tone="danger" title={problem} />}
      {note === PURCHASED ? (
        // The next step is paying, and it lives on «الطلبات» — say where, with the link.
        <Alert tone="success" title="سُجِّل طلبك. الخطوة التالية: ادفع وارفع صورة الإيصال.">
          <Link href="/orders" className="font-medium text-primary-ink underline underline-offset-4">
            ادفع الآن من صفحة الطلبات
          </Link>
        </Alert>
      ) : (
        note && <Alert tone="success" title={note} />
      )}

      {state === "loading" && <RowsSkeleton count={4} />}
      {state === "error" && <ErrorState onRetry={load} />}

      {state === "ready" && purchases.length === 0 && (
        <EmptyState
          title="لا مشتريات بعد"
          description="تظهر هنا كل نسخة تشتريها من متجر مدرّسك، رقمية كانت أو مطبوعة."
        />
      )}

      {state === "ready" && purchases.length > 0 && (
        <ul className="grid gap-4 sm:grid-cols-2">
          {purchases.map((purchase) => (
            <li key={purchase.uuid}>
              <Card interactive>
                <div className="space-y-3">
                  <div className="flex items-start justify-between gap-3">
                    <h3 className="text-base font-semibold text-ink">
                      {purchase.item?.title ?? "منتَج"}
                    </h3>

                    {purchase.refunded_at ? (
                      <Badge tone="neutral">مُسترَدّ</Badge>
                    ) : purchase.is_fulfilled ? (
                      <Badge tone="success">جاهز</Badge>
                    ) : (
                      <Badge tone="warning">بانتظار اعتماد الدفع</Badge>
                    )}
                  </div>

                  <p className="text-sm text-ink-muted">
                    {formatMinorMoney(purchase.total_minor, purchase.currency)}
                    {purchase.quantity > 1 ? ` · ${purchase.quantity} نسخ` : ""}
                  </p>

                  {/* Every unpaid row says where paying happens — not only the one
                      just bought. */}
                  {!purchase.is_fulfilled && purchase.refunded_at === null && (
                    <Link href="/orders" className="text-sm font-medium text-primary-ink underline underline-offset-4">
                      ادفع الآن
                    </Link>
                  )}

                  {purchase.shipment && (
                    <p className="text-sm text-ink">
                      الشحنة: {purchase.shipment.status_label}
                    </p>
                  )}

                  {purchase.is_fulfilled &&
                    !purchase.refunded_at &&
                    purchase.item?.kind === "digital" && (
                      <ConfirmButton
                        confirmLabel={
                          purchase.opened_at
                            ? "تأكيد الفتح"
                            : "بالفتح يسقط الاسترداد — اضغط للتأكيد"
                        }
                        onConfirm={() => void open(purchase)}
                      >
                        افتح الملف
                      </ConfirmButton>
                    )}

                  {fileLinks[purchase.uuid] && (
                    <a
                      href={fileLinks[purchase.uuid]}
                      target="_blank"
                      rel="noopener"
                      className="text-sm font-medium text-primary-ink underline underline-offset-4"
                    >
                      اعرض الملف
                    </a>
                  )}

                  {purchase.is_refundable && (
                    <Button variant="ghost" size="sm" onClick={() => refund(purchase)}>
                      استرداد
                    </Button>
                  )}
                </div>
              </Card>
            </li>
          ))}
        </ul>
      )}

      {teachers.length > 0 && (
        <section aria-labelledby="store-teachers" className="space-y-4">
          <SectionHeading id="store-teachers" Icon={ShopIcon} title="متاجر مدرّسيك" />
          <p className="text-sm text-ink-muted">
            {"أو تصفّح "}
            <Link href="/store" className="font-medium text-primary-ink underline underline-offset-4">
              المتجر العام
            </Link>
            {" بكتب ومذكّرات كل المدرّسين."}
          </p>

          <SelectField
            id="teacher"
            label="اختر المدرّس"
            value={teacherUuid}
            onChange={setTeacherUuid}
            options={teachers.map((teacher) => ({ value: teacher.uuid, label: teacher.name }))}
            placeholder="—"
          />

          {teacherUuid && catalogue.length === 0 && (
            <EmptyState
              title="لا منتجات في هذا المتجر"
              description="لم يعرض هذا المدرّس كتباً أو مذكّرات بعد."
            />
          )}

          {catalogue.length > 0 && (
            <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
              {catalogue.map((item) => (
                <li key={item.uuid}>
                  <StoreItemCard item={item} onBuy={setBuying} />
                </li>
              ))}
            </ul>
          )}
        </section>
      )}

      <p className="text-xs text-ink-muted">
        الاسترداد متاح خلال 48 ساعة من الشراء وما لم يُفتَح الملف بعد. النسخة
        المطبوعة تُشحن بعد اعتماد الدفع، وتصلك رسالة مع كل خطوة.
      </p>
    </div>
  );
}
