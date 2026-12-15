import { api } from "./api";

/**
 * The grading board: papers waiting on a person, and what that person does.
 *
 * ⚠️ `auto_score` IS NOT THE STUDENT'S RESULT, and the screen must never label
 * it as one. It is the machine-marked half of a paper whose essays nobody has
 * read — on a paper worth 11 with one multiple-choice question, a student who
 * wrote flawless essays shows 9٪ here.
 *
 * ⚠️ AND `student` IS ABSENT RATHER THAN NULL WHEN ANONYMITY IS ON (FR-033).
 * The server drops the key; nothing here reconstructs a placeholder name, which
 * would be a redaction the payload never asked for.
 */

export interface GradingQueueRow {
  uuid: string;
  exam_title: string | null;
  submitted_at: string;
  auto_score: number;
  pending_count: number;
  student?: { uuid: string; name: string };
  is_anonymous: boolean;
}

export interface RubricCriterion {
  id: number;
  label: string;
  max_points: number;
}

export interface GradingMark {
  criterion_id: number | null;
  points: number;
  comment: string | null;
  revision_reason?: string | null;
}

export interface GradingAnswer {
  uuid: string;
  question: { uuid: string; content: string; explanation: string | null } | null;
  answer_text: string | null;
  points_possible: number;
  points_awarded: number;
  is_graded: boolean;
  graded_at: string | null;
  grading_version: number;
  criteria: RubricCriterion[];
  marks: GradingMark[];
}

export interface GradingPaper {
  uuid: string;
  exam_title: string | null;
  submitted_at: string;
  status: string;
  auto_score: number;
  is_anonymous: boolean;
  student: { uuid: string; name: string } | null;
  answers: GradingAnswer[];
}

/**
 * One handed-in paper on the staff list (`GET /manage/attempts`).
 *
 * ⚠️ `score`, `percentage` and `passed` are null until the paper is `graded`: a
 * `pending_grading` paper's score is the machine-marked half alone. And
 * `student` is ABSENT (not null) when grading is anonymous, as on the queue.
 */
export interface StaffAttemptRow {
  uuid: string;
  status: "pending_grading" | "graded";
  student?: { uuid: string; name: string } | null;
  exam: { uuid: string; title: string } | null;
  course: { uuid: string; title: string } | null;
  score: number | null;
  max_score: number | null;
  percentage: number | null;
  passed: boolean | null;
  submitted_at: string | null;
}

type Meta = { total: number; current_page: number; last_page: number };

/** The queue's meta carries the workspace setting too — an empty queue has no row to read it off. */
type QueueMeta = Meta & { anonymous: boolean };

/** What the grader is submitting for one answer. */
export interface MarkInput {
  criterion_id?: number | null;
  points: number;
  comment?: string | null;
}

export const grading = {
  queue: (page = 1, perPage = 20) =>
    api.get<{ data: GradingQueueRow[]; meta: QueueMeta }>(
      `/manage/grading/queue?page=${page}&per_page=${perPage}`,
    ),

  /**
   * How many papers are waiting — the sidebar badge and the dashboard card.
   * A COUNT on the queue's own filters (a confined assistant's included), so a
   * reader that wants one number no longer fetches a page of rows to get it.
   */
  pendingCount: () =>
    api.get<{ data: { total: number } }>("/manage/grading/queue/count").then((response) => response.data.total),

  paper: (attemptUuid: string) =>
    api.get<{ data: GradingPaper }>(`/manage/grading/attempts/${attemptUuid}`),

  grade: (answerUuid: string, marks: MarkInput[]) =>
    api.post<{ data: GradingAnswer }>(`/manage/grading/answers/${answerUuid}`, { marks }),

  // A revision carries its reason on the wire because it carries it in the
  // table: FR-032 makes a changed grade with no stated cause impossible to
  // answer when the student asks.
  revise: (answerUuid: string, marks: MarkInput[], reason: string) =>
    api.patch<{ data: GradingAnswer }>(`/manage/grading/answers/${answerUuid}`, { marks, reason }),

  /**
   * Hide student names on the board for the whole workspace (FR-033). Needs
   * `settings.update` — the owner's, not every grader's. Turning it OFF is
   * audited server-side, which is why the screen asks before sending `false`.
   */
  setAnonymous: (anonymous: boolean) =>
    api.patch<{ data: { anonymous: boolean } }>("/manage/grading/settings", { anonymous }),

  /**
   * The workspace's latest handed-in papers, newest first — `attempts.view.all`,
   * NOT `grading.perform`: reading results is not marking them. The server
   * confines an assistant to their own courses.
   */
  latestAttempts: (perPage = 5) =>
    api.get<{ data: StaffAttemptRow[]; meta: QueueMeta }>(`/manage/attempts?per_page=${perPage}`),
};
