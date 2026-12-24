"use client";

import { useEffect, useState } from "react";

import { SelectField } from "@/components/ui/Field";
import { api } from "@/lib/api";
import { courses } from "@/lib/courses";
import { userMessage } from "@/lib/errors";

interface Choice {
  uuid: string;
  title: string;
}

export interface Placement {
  course: string;
  lesson: string;
}

export const NO_PLACEMENT: Placement = { course: "", lesson: "" };

/**
 * Where a question lives: the course, and one of its lessons when it has one.
 *
 * `courseRequired` for a teacher in somebody else's academy (spec 043): a question
 * with no course belongs to the owner alone. The lesson is never required — a file
 * covers a whole course (owner decision 2026-12-25).
 */
export function QuestionPlacement({
  value,
  onChange,
  courseRequired,
  withLesson = true,
  errors = {},
}: {
  value: Placement;
  onChange: (placement: Placement) => void;
  courseRequired: boolean;
  withLesson?: boolean;
  errors?: Record<string, string>;
}) {
  const [options, setOptions] = useState<Choice[]>([]);
  const [lessons, setLessons] = useState<Choice[]>([]);
  const [problem, setProblem] = useState<string | undefined>(undefined);
  const { course } = value;

  useEffect(() => {
    api
      .get<{ data: Choice[] }>("/courses/options")
      .then((response) => setOptions(response.data ?? []))
      .catch((err: unknown) => setProblem(userMessage(err)));
  }, []);

  useEffect(() => {
    setLessons([]);
    if (course === "" || !withLesson) return;

    let live = true;
    setProblem(undefined);
    courses
      .tree(course)
      .then((tree) => {
        if (!live) return;
        setLessons(
          tree.sections.flatMap((section) =>
            section.chapters.flatMap((chapter) => chapter.lessons.map(({ uuid, title }) => ({ uuid, title }))),
          ),
        );
      })
      .catch((err: unknown) => {
        if (live) setProblem(userMessage(err));
      });

    return () => {
      live = false;
    };
  }, [course, withLesson]);

  return (
    <>
      <SelectField
        id="course_id"
        label="الكورس"
        value={course}
        onChange={(next) => onChange({ course: next, lesson: "" })}
        placeholder={courseRequired ? "اختر الكورس" : "بلا كورس"}
        required={courseRequired}
        error={errors.course_id ?? problem}
        options={options.map((option) => ({ value: option.uuid, label: option.title }))}
      />
      {withLesson && (
        <SelectField
          id="lesson_id"
          label="الدرس (اختياري)"
          value={value.lesson}
          onChange={(lesson) => onChange({ course, lesson })}
          placeholder="بلا درس"
          disabled={course === ""}
          error={errors.lesson_id}
          options={lessons.map((lesson) => ({ value: lesson.uuid, label: lesson.title }))}
        />
      )}
    </>
  );
}
