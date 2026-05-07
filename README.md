# Folio Take-Home

A small document-sharing app. You'll be extending it with features that customers have been asking for.

## Setup

Requires Docker (with Compose). That's it — PHP, SQLite, and everything else ship inside the container.

```
docker compose up
```

Open http://localhost:8000. The first run builds the image (~30 seconds); subsequent runs start instantly.

Each `docker compose up` re-seeds `db.sqlite` from scratch, so you always start with a known state. Stop with `Ctrl+C`.

To run the tests:

```
docker compose exec app php tests/test.php
```

You edit files on your host machine in your normal editor — the container has them mounted, so changes show up immediately on browser refresh.

## Background

Folio is a small tool that lets staff create documents and share them with recipients via one-time links. This repo contains a staff admin page, document creation, share-link generation, and a recipient view. The schema (`schema.sql`) and helpers (`lib/bootstrap.php`) are meant to feel representative of a real internal tool.

Take some time to read the code before you start building.

## Agent setup

How you configure this repo for AI-assisted work is part of the exercise. That can include context files, permissions, hooks, custom commands, conventions to follow, orchestration (subagents, parallel tasks, custom skills or commands) — whatever fits how you work.

We're not prescribing specifics. Commit what you'd commit on a real project. If you decide setup isn't worth it for a three-hour exercise, say so in your video and explain why.

## Your Task

Customers have asked for three things. Pick an order, scope as you see fit, and build as much as you can in the time you have.

### 1. Scheduled publishing

Staff should be able to prepare a document in advance and have it become visible to recipients at a specific date and time. Before that time, someone hitting the share link should see a "not yet available" message instead of the document.

### 2. Human-readable document IDs

Today documents are identified by auto-increment integers (`#1`, `#2`) and share links use opaque hex tokens. Customers want each document to have a **short, readable ID** — something a person could say out loud, type into a URL, or paste into an email. Examples of the shape (not prescriptive): `welcome-2026`, `onboarding-packet-3k`, `FOLIO-7QX4`.

The exact format, length, and URL structure are your call. Think about collisions, guessability, and how this interacts with the existing share-token mechanism.

### 3. Share by name

Staff should be able to find a document to share by searching for it by title, not just by scrolling a list. Decide what "search" means here — exact match, prefix, fuzzy, something else — and justify your choice.

## What we're intentionally not specifying

- Whether readable IDs **replace** the existing share-token mechanism or **complement** it (there are real tradeoffs either way — privacy, guessability, link permanence)
- The URL structure for viewing a document
- How you structure and run schema migrations (see below)
- How the three features interact with each other

Make these calls yourself and explain your reasoning in your video. We care about your judgment as much as your code.

## Requirements

- **Schema changes go through a migration file (or files) you add to the repo**, not by editing `schema.sql` directly. There is no migration system yet — you decide how to organize one. Explain your approach in your video.
- At least one test covers each feature you build (see `tests/test.php` for the existing pattern).
- Document creation, scheduling changes, and share actions should be logged to `audit_log` (pattern is in `lib/bootstrap.php`).
- The `docker compose up` flow should still work from a fresh clone for anyone reviewing your branch.

## Deliverables

1. A branch with your changes and a commit log that tells the story of your work
2. A short video (~5 min) walking us through your approach, covering:
   - What you built and what you scoped out
   - The design decisions you made and the alternatives you rejected
   - Anything in the existing code you noticed worth flagging
   - What you'd do with more time
   - **Your AI workflow**: what you leaned on AI for, what you did yourself, a moment you pushed back on a suggestion, and anything you noticed about where AI helped or hurt
3. *(Optional)* Share chat transcripts or links if it's easy — a thoughtful minute in the video is worth more than an unedited log.

## Time

Budget ~3 hours. You probably won't finish all three features — **that's expected**. Prioritize, ship what you can finish well, and explain what you skipped and why. Partial + thoughtful beats rushed + complete.

## What we're looking for

- How you handle ambiguity (the spec is intentionally fuzzy)
- How you gather context before writing code
- How you set up and work with AI tools — including when you push back on their suggestions
- How you verify your own work
- How you communicate tradeoffs and anything surprising you found

Finished-but-sloppy loses to unfinished-but-thoughtful.

---

## Submission Notes

### What was implemented

1. **Migration system** — A simple, numbered-file migration runner (`migrate.php`) that tracks applied migrations in a `schema_migrations` table. Migration SQL files live in `migrations/`. Runs automatically on `docker compose up` after seeding.

2. **Scheduled publishing** — Staff can set an optional "Publish at" datetime when creating a document. Documents with a future `publish_at` show a "not yet available" message to recipients instead of the document body (HTTP 403). Staff can also update the schedule for any existing document via an inline form on the admin page. All schedule changes are logged to `audit_log`.

3. **Search by document title** — A search bar on the admin page filters documents by title using case-insensitive substring matching (`LIKE '%term%'`). When no query is provided, all documents are shown (preserving default behavior).

### How to run

```
docker compose up          # seeds DB, runs migrations, starts server on :8000
docker compose exec app php tests/test.php   # runs all tests
```

### Design tradeoffs

| Decision | Rationale |
|---|---|
| `publish_at` is nullable, not a boolean+datetime | NULL means "publish immediately" — backward compatible with all existing documents, no data backfill needed. |
| Publish gate in `view.php`, not `share.php` | Staff can pre-create share links for scheduled documents. Recipients see "not yet available" until the publish time, then the same link works. |
| `LIKE '%term%'` for search | Good enough for an internal tool with a modest document count. SQLite FTS5 would be overkill and adds deployment complexity. |
| `datetime-local` input without explicit timezone | Treated as local time consistent with the app's `America/Chicago` setting in `bootstrap.php`. A production system would store UTC and convert on display. |
| No migration rollback support | Not needed for this scope. The runner is append-only and dead simple, which makes it easy to understand and audit. |

### Why human-readable document IDs were not implemented

Readable IDs (e.g., `welcome-packet-7qx4`) were scoped as a stretch goal. The plan was to add them as an **additive** `slug` column — staff-facing only, never replacing secure share tokens for recipient access. This preserves the security property that share links can't be guessed. The feature was deferred because scheduled publishing and search delivered more direct customer value within the time budget, and adding slugs safely (collision handling, uniqueness constraints, deciding URL structure) deserved more deliberate attention than rushing would allow.

### How AI assistance was used

AI tooling was used as a pair-programming partner throughout this exercise:

- **Repository analysis**: AI read every file before any code was written, producing a structured walkthrough that caught forward-looking CSS styles, the hardcoded auth model, and the `entity_id` INTEGER constraint in `audit_log`.
- **Implementation planning**: AI proposed the migration system design, file-change list, and test plan. I reviewed and adjusted priorities (e.g., deferring readable IDs, requiring schedule-edit capability).
- **Code generation**: AI wrote the migration runner, scheduled publishing logic, search implementation, and tests. Each change was verified by running the test suite and visually inspecting the UI.
- **Pushback moments**: I kept the scope tight — AI initially suggested implementing all three features, but I prioritized shipping two features well over three features rushed. I also insisted on keeping share tokens as the sole recipient-access mechanism rather than allowing readable IDs in URLs.
