-- Migration 001: Scheduled Publishing
-- Adds an optional publish_at column to documents.
-- NULL means "published immediately" (backward compatible with all existing documents).
-- A future datetime means the document is not yet visible to recipients.
ALTER TABLE documents ADD COLUMN publish_at TEXT DEFAULT NULL;
