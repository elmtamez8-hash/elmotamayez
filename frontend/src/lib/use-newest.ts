import { useCallback, useRef } from "react";

/**
 * Only the newest request may answer.
 *
 * A screen that re-reads when a filter or a child is switched has two requests
 * in flight, and the OLDER may land last: «القادمة» showed «لا حصص قادمة» over a
 * teacher's real week, because today's empty list arrived after it. Wrap the
 * call — a superseded one never settles, so its `then`, `catch` and `finally`
 * are all skipped.
 */
export function useNewest() {
  const latest = useRef(0);

  return useCallback(<T,>(request: Promise<T>): Promise<T> => {
    const ticket = ++latest.current;

    return new Promise<T>((resolve, reject) => {
      request.then(
        (value) => ticket === latest.current && resolve(value),
        (cause) => ticket === latest.current && reject(cause),
      );
    });
  }, []);
}
