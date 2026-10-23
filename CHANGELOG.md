# Changelog

All notable changes to `filament-crm-sync` are documented in this file, in [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) format.

## [Unreleased]

## [1.0.1] - 2026-10-23

### Fixed

- A sync run in the request that hit a rate limit longer than `max_wait_seconds` (or HubSpot's daily limit) left the
  record "Queued" with no job behind it. The objects not yet sent are now queued as a job delayed by `Retry-After`
  (or marked Failed when queueing is off), and the action says so.
- The bulk Sync action is hidden from users who may not sync (it used to show and then skip their records).
- Deleting a mapped record removes its sync-log rows (soft-deleted records keep them until a force delete).

### Changed

- README and CHANGELOG describe exactly when unchanged records are skipped (automatic syncs only), what `when()` does,
  which models "Check mappings" covers, and when the queued job gives up.

## [1.0.0] - 2026-10-23

### Added

- HubSpot driver over the CRM v3/v4 API with a private-app token: contacts (upsert by email), companies and deals
  (match by any property, else the stored ID), default associations, record reads, recent activity (notes, emails,
  calls, meetings, tasks) and property lists. Waits for `Retry-After` on 429 in the request; retries network errors
  and 5xx twice; masks tokens in every message.
- Field mapping in code: `SyncsToCrm` on a model or `CrmSync::map()` for any model; attributes, dot paths and
  closures; `identifyBy`, `associate`, `when`, `syncOnSave`, `keepNulls`. Values converted to HubSpot's formats.
- `crm_sync_links` table: each record's CRM ID, status, last error and payload hash (automatic syncs skip unchanged
  records).
- Queued sync job: unique per record, rate-limited across workers, released on 429 for `Retry-After`, gives up after
  6 hours of rate limits or 3 unexpected exceptions and marks the record failed.
- Filament UI: "Sync to HubSpot" row/page action, bulk action, "Open in HubSpot" action, sync status column, CRM
  record and activity widgets, and a CRM sync page with connection test, mapping check, sync log and retry.
- Authorization through `authorizeUsing()`, the `viewCrmSync` and `syncToCrm` gates, or the record's policy.
- A driver contract (`CrmDriver`) and `CrmSync::extend()` for more CRMs.
