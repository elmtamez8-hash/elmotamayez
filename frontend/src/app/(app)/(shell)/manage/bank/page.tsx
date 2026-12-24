"use client";

import { useCallback, useEffect, useMemo, useState } from "react";
import Link from "next/link";

import { Alert } from "@/components/ui/Alert";
import { Badge } from "@/components/ui/Badge";
import { Button } from "@/components/ui/Button";
import { Card } from "@/components/ui/Card";
import { PageHeader } from "@/components/ui/PageHeader";
import { QuestionBankIcon } from "@/components/icons";
import { CheckboxField, SelectField, TextField } from "@/components/ui/Field";
import { Table, type Column } from "@/components/ui/Table";
import { ConceptManager } from "@/components/bank/ConceptManager";
import { NO_PLACEMENT, QuestionPlacement } from "@/components/bank/QuestionPlacement";
import { useAuth } from "@/lib/auth-context";
import { userMessage } from "@/lib/errors";
import { can, P } from "@/lib/permissions";
import { useNewest } from "@/lib/use-newest";
import {
  BLOOM_LEVELS,
  DIFFICULTIES,
  bank,
  bloomLabel,
  difficultyLabel,
  questionTypeLabel,
  type BankFilters,
  type BankQuestion,
  type BloomLevel,
  type Concept,
  type Difficulty,
} from "@/lib/bank";
import { arabicNumber } from "@/lib/numerals";

/**
 * The teacher's question bank.
 *
 * ⚠️ THE FILTERS AND THE SEARCH BOX ARE ONE REQUEST, NOT TWO. The server runs
 * them in different engines — filters as an indexed query, free text through the
 * search index — and picks per request. Splitting them here would mean a screen
 * that filters what it already searched, which is the N+1 of relevance: rows the
 * engine paid to return and this page throws away.
 */
export default function BankPage() {
  const { user } = useAuth();
  const mayWrite = can(user, P.questionsManage);
  const [questions, setQuestions] = useState<BankQuestion[]>([]);
  const [concepts, setConcepts] = useState<Concept[]>([]);
  const [loading, setLoading] = useState(true);
  const [failed, setFailed] = useState(false);

  const [q, setQ] = useState("");
  const [concept, setConcept] = useState("");
  const [difficulty, setDifficulty] = useState<Difficulty | "">("");
  const [bloom, setBloom] = useState<BloomLevel | "">("");
  const [showDisabled, setShowDisabled] = useState(false);
  const [loose, setLoose] = useState(false);
  const [page, setPage] = useState(1);
  const [lastPage, setLastPage] = useState(1);
  const [chosen, setChosen] = useState<string[]>([]);
  const [placement, setPlacement] = useState(NO_PLACEMENT);
  const [placing, setPlacing] = useState(false);
  const [placeError, setPlaceError] = useState("");
  const newest = useNewest();

  const load = useCallback((filters: BankFilters) => {
    setLoading(true);
    setFailed(false);
    // A tick on a row that left the screen would be moved unseen.
    setChosen([]);

    newest(bank.questions(filters))
      .then((response) => {
        setQuestions(response.data ?? []);
        setLastPage(response.meta?.last_page ?? 1);
      })
      .catch(() => setFailed(true))
      .finally(() => setLoading(false));
  }, [newest]);

  useEffect(() => {
    bank
      .concepts()
      .then((response) => setConcepts(response.data ?? []))
      .catch(() => setConcepts([]));
  }, []);

  const filters = useMemo<BankFilters>(
    () => ({ q, concept, difficulty, bloom, active: showDisabled ? "0" : "1", loose: loose ? "1" : "", page }),
    [q, concept, difficulty, bloom, showDisabled, loose, page],
  );

  // Another question asked is another list, so it is read from its first page.
  useEffect(() => setPage(1), [q, concept, difficulty, bloom, showDisabled, loose]);

  const place = async () => {
    setPlacing(true);
    setPlaceError("");

    try {
      await bank.place(chosen, placement.course, placement.lesson);
      load(filters);
    } catch (err: unknown) {
      setPlaceError(userMessage(err));
    } finally {
      setPlacing(false);
    }
  };

  useEffect(() => {
    // Debounced, because the free-text half of this reaches a search engine and
    // a request per keystroke is a request per keystroke however cheap the first
    // one looks.
    const timer = setTimeout(
      () => load(filters),
      300,
    );

    return () => clearTimeout(timer);
  }, [load, filters]);

  const columns: Column<BankQuestion>[] = [
    ...(mayWrite
      ? [
          {
            key: "choose",
            header: "تحديد",
            render: (row: BankQuestion) => (
              <CheckboxField
                id={`choose-${row.uuid}`}
                label={<span className="sr-only">حدِّد السؤال: {row.content.slice(0, 60)}</span>}
                checked={chosen.includes(row.uuid)}
                onChange={(checked) =>
                  setChosen((current) =>
                    checked ? [...current, row.uuid] : current.filter((uuid) => uuid !== row.uuid),
                  )
                }
              />
            ),
          },
        ]
      : []),
    {
      key: "content",
      header: "السؤال",
      /*
       * ⚠️ `text-ink`, NEVER `text-primary` — the maroon is a FILL, not a text
       * colour, and `globals.css` says so beside the token: «Maroon reaches
       * 1.7:1 on #191315 — as TEXT it is unreadable in the dark, which is the
       * whole reason this token exists apart from `--color-primary`». So the
       * question itself — the column a teacher actually reads — was invisible
       * on a dark screen while the badges and the concept beside it were fine.
       * `--color-ink` inverts with the theme (#f5efe9 dark · #2a2224 light), so
       * one class is legible in both; the underline carries the link, which is
       * what the colour was doing badly.
       */
      render: (row) => (
        <Link
          href={`/manage/bank/${row.uuid}`}
          className="text-ink underline-offset-4 hover:underline"
        >
          {row.content.length > 90 ? `${row.content.slice(0, 90)}…` : row.content}
        </Link>
      ),
    },
    {
      key: "concept",
      header: "الفكرة",
      render: (row) => row.concept?.name ?? "—",
    },
    {
      key: "place",
      header: "الكورس والدرس",
      render: (row) =>
        row.course == null ? "—" : row.lesson == null ? row.course.title : `${row.course.title} — ${row.lesson.title}`,
    },
    {
      key: "tags",
      header: "الوسوم",
      render: (row) => (
        <div className="flex flex-wrap gap-1">
          <Badge tone="neutral">{questionTypeLabel(row.type)}</Badge>
          <Badge tone={row.difficulty === "hard" ? "danger" : "info"}>
            {difficultyLabel(row.difficulty)}
          </Badge>
          <Badge tone="neutral">{bloomLabel(row.bloom_level)}</Badge>
        </div>
      ),
    },
    {
      key: "usage",
      header: "في اختبارات",
      numeric: true,
      // The number a teacher checks before rewriting a question. One question can
      // sit in three exams, and editing it changes all three.
      render: (row) => row.usage_count ?? 0,
    },
    {
      key: "state",
      header: "الحالة",
      render: (row) =>
        row.is_active ? <Badge tone="success">مفعَّل</Badge> : <Badge tone="warning">معطَّل</Badge>,
    },
  ];

  return (
    <div className="space-y-6">
      <PageHeader
        Icon={QuestionBankIcon}
        title="بنك الأسئلة"
        description="سؤالٌ واحد يخدم كلّ اختباراتك. عدّله مرّةً، ولن تتغيّر درجةُ محاولةٍ سابقة."
        actions={
          // An assistant READS the bank (`bank.view`) and writes nothing in it:
          // both doors ask `questions.manage`, which spec 008 kept off the role.
          mayWrite ? (
            <>
              <Button href="/manage/bank/import" variant="secondary">
                استيراد من ملف
              </Button>
              <Button href="/manage/bank/new">سؤال جديد</Button>
            </>
          ) : undefined
        }
      />

      <Card>
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
          <TextField
            id="q"
            label="بحث في نصّ الأسئلة"
            value={q}
            onChange={setQ}
            placeholder="اكتب كلمةً من السؤال"
          />
          <SelectField
            id="concept"
            label="الفكرة"
            value={concept}
            onChange={setConcept}
            placeholder="كلّ الأفكار"
            options={concepts.map((c) => ({
              value: c.uuid,
              label: c.questions_count === undefined ? c.name : `${c.name} (${arabicNumber(c.questions_count)})`,
            }))}
          />
          <SelectField
            id="difficulty"
            label="الصعوبة"
            value={difficulty}
            onChange={(value) => setDifficulty(value as Difficulty | "")}
            placeholder="كلّ المستويات"
            options={DIFFICULTIES.map((d) => ({ value: d, label: difficultyLabel(d) }))}
          />
          <SelectField
            id="bloom"
            label="المستوى المعرفي"
            value={bloom}
            onChange={(value) => setBloom(value as BloomLevel | "")}
            placeholder="كلّ المستويات"
            options={BLOOM_LEVELS.map((b) => ({ value: b, label: bloomLabel(b) }))}
          />
        </div>

        <div className="mt-4 flex flex-wrap gap-2">
          <Button
            variant={showDisabled ? "primary" : "ghost"}
            onClick={() => setShowDisabled((value) => !value)}
          >
            {showDisabled ? "عرض المفعَّل" : "عرض المعطَّل"}
          </Button>
          <Button variant={loose ? "primary" : "ghost"} onClick={() => setLoose((value) => !value)}>
            {loose ? "عرض كل الأسئلة" : "الأسئلة بلا درس"}
          </Button>
        </div>
      </Card>

      {mayWrite && chosen.length > 0 && (
        <Card>
          <div className="space-y-4">
            <p className="text-sm font-medium text-ink">
              المحدَّد: <bdi>{arabicNumber(chosen.length)}</bdi>
            </p>
            {placeError !== "" && <Alert tone="danger" title="تعذّر الربط">{placeError}</Alert>}
            <div className="grid gap-4 sm:grid-cols-2">
              <QuestionPlacement value={placement} onChange={setPlacement} courseRequired />
            </div>
            <div className="flex flex-wrap gap-2">
              <Button onClick={place} disabled={placing || placement.course === ""}>
                {placing ? "جارٍ الربط…" : "اربط المحدَّد"}
              </Button>
              <Button variant="ghost" onClick={() => setChosen([])}>
                إلغاء التحديد
              </Button>
            </div>
          </div>
        </Card>
      )}

      {mayWrite && questions.length > 0 && (
        <Button
          size="sm"
          variant="ghost"
          onClick={() => setChosen(chosen.length === questions.length ? [] : questions.map((row) => row.uuid))}
        >
          {chosen.length === questions.length ? "إلغاء تحديد الصفحة" : "حدِّد كل أسئلة الصفحة"}
        </Button>
      )}

      <Table
        columns={columns}
        rows={questions}
        rowKey={(row) => row.uuid}
        caption="أسئلة البنك بوسومها وعدد الاختبارات التي تضمّها"
        state={loading ? "loading" : failed ? "error" : questions.length === 0 ? "empty" : "ready"}
        emptyTitle={showDisabled ? "لا أسئلة معطَّلة" : "لا أسئلة بعد"}
        emptyDescription="ابدأ بسؤالٍ واحد، أو استورد ملفاً فيه مئات."
        emptyAction={mayWrite ? <Button href="/manage/bank/import">استيراد من ملف</Button> : undefined}
        onRetry={() => load(filters)}
      />

      {lastPage > 1 && (
        <nav aria-label="صفحات بنك الأسئلة" className="flex items-center justify-center gap-3">
          <Button size="sm" variant="secondary" disabled={page <= 1 || loading} onClick={() => setPage(page - 1)}>
            السابق
          </Button>
          <span className="text-sm text-ink-muted">
            <bdi>{arabicNumber(page)}</bdi> من <bdi>{arabicNumber(lastPage)}</bdi>
          </span>
          <Button size="sm" variant="secondary" disabled={page >= lastPage || loading} onClick={() => setPage(page + 1)}>
            التالي
          </Button>
        </nav>
      )}

      {/* A rename is `questions.manage` at the door (ConceptPolicy::update). */}
      {mayWrite && (
        <ConceptManager
          concepts={concepts}
          onRenamed={(renamed) =>
            setConcepts((current) => current.map((row) => (row.uuid === renamed.uuid ? renamed : row)))
          }
        />
      )}
    </div>
  );
}
