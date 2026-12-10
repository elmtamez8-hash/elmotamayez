"use client";

import { createContext } from "react";

import type { Conversation } from "@/lib/conversations";

/**
 * The conversation list the `/messages` layout already holds, handed to the thread
 * beside it so opening a thread does not read the whole list a second time to pick
 * one row out of it.
 *
 * ⚠️ ONE ANSWER TO «WHO AM I TALKING TO», STILL. The rows are the layout's own
 * `GET /conversations`; the thread reads them and asks by name (`?include=`) only
 * when the list cannot carry its row — a thread with no message yet, which the list
 * leaves out. `null` (no provider) means there is no list beside the thread at all.
 *
 * Its own module because a Next layout file may export nothing but the layout.
 */
export type ConversationRows = {
  /** `null` until the layout's first read lands. */
  rows: Conversation[] | null;
  /** The first read failed, so `rows` will stay `null` until a retry. */
  failed: boolean;
};

export const ConversationRowsContext = createContext<ConversationRows | null>(null);
