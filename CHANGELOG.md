# Changelog

All notable changes to Storely are documented here.

## v0.7.1 - 2026-12-12

### Fixed

- **A record was trusted over the storage itself, so an upload could be discarded and a drain could empty a space onto nothing.** `store()` deduplicated on SHA-256 and size by looking at the database alone: if the object behind that record had been deleted out of band (provider console, bucket lifecycle rule, a move that died between deleting the object and deleting its row), the new upload was thrown away and the caller was handed a file nothing could open. `copyTo()` had the same shape, and there it was worse: a recorded copy whose object was gone made a drain skip the copy, delete the source, and leave the file with no bytes anywhere. Both now confirm the copy exists before trusting it - `store()` re-stores the bytes and drops the dead rows, `copyTo()` copies again and repoints the row. A copy on an unreachable space is neither trusted nor deleted, because a network error is not proof that the bytes are gone.
- **An empty read in the middle of an upload was treated as the end of the file.** A socket with nothing buffered yet answers `fread()` with an empty string while the upload is still running, and the spool stopped there: the file was stored truncated, under the hash of the truncated bytes, so nothing downstream could notice. The spool now retries an empty read and, if the stream stops producing data altogether, refuses the upload instead of storing what it has.

`tests/Feature/StaleIndexTest.php` covers all of it: a deduplicated record whose copy is gone, an unconfirmable copy that must be left alone, a copy repaired on the second attempt, a move onto a target whose copy had vanished, a stream that stalls mid-upload, and a stream that dies.

## v0.7.0 - 2026-12-04

### Changed (breaking) - renamed from Makhzan

The package is now **Storely**. Behaviour, API shape and design are unchanged; every public name changed.

| Before (v0.6.0) | After (v0.7.0) |
| --- | --- |
| `elbanbydev/makhzan` | `elbanbydev/storely` |
| namespace `Makhzan\` | `Storely\` |
| `Makhzan` facade, `MakhzanServiceProvider` | `Storely`, `StorelyServiceProvider` |
| `MakhzanFile`, `MakhzanSpace`, `MakhzanFileLocation`, `MakhzanMove`, `MakhzanRoutingRule` | `StorelyFile`, `StorelySpace`, `StorelyFileLocation`, `StorelyMove`, `StorelyRoutingRule` |
| `MakhzanException` | `StorelyException` |
| `config/makhzan.php`, config key `makhzan.*` | `config/storely.php`, config key `storely.*` |
| `MAKHZAN_MAX_UPLOAD_BYTES`, `MAKHZAN_CAPACITY_WARNING_PERCENT`, `MAKHZAN_QUEUE`, `MAKHZAN_LOCAL_ROOT` | `STORELY_*` equivalents |
| publish tags `makhzan-config`, `makhzan-migrations` | `storely-config`, `storely-migrations` |
| tables `makhzan_spaces`, `makhzan_files`, `makhzan_file_locations`, `makhzan_moves`, `makhzan_routing_rules` | `storely_*` |
| commands `makhzan:usage`, `makhzan:health`, `makhzan:verify`, `makhzan:prune`, `makhzan:gc`, `makhzan:replicate` | `storely:*` |
| default local root `storage/app/makhzan` | `storage/app/storely` |

### Upgrading from v0.6.0

Nothing about how the package works changed, so the upgrade is mechanical. Do it in one deploy.

1. **Swap the package.** `composer remove elbanbydev/makhzan && composer require elbanbydev/storely:^0.7`
2. **Rename in your code.** `Makhzan\` -> `Storely\` everywhere (classes, events, exceptions, jobs), and the facade import `use Makhzan\Facades\Makhzan;` -> `use Storely\Facades\Storely;`. A find-and-replace on `Makhzan` -> `Storely` covers it.
3. **Config and env.** Rename `config/makhzan.php` to `config/storely.php` (or republish: `php artisan vendor:publish --tag=storely-config --force`) and change `config('makhzan.*')` calls to `config('storely.*')`. Rename the four `MAKHZAN_*` env vars to `STORELY_*` in `.env`.
4. **Rename the tables (keeps your data) and relabel the migration rows** so `php artisan migrate` treats the new migrations as already applied:

```sql
RENAME TABLE makhzan_spaces TO storely_spaces,
             makhzan_files TO storely_files,
             makhzan_file_locations TO storely_file_locations,
             makhzan_moves TO storely_moves,
             makhzan_routing_rules TO storely_routing_rules;

UPDATE migrations SET migration = REPLACE(migration, 'makhzan', 'storely')
WHERE migration LIKE '%makhzan%';
```

5. **Published migrations.** If you published the package migrations, delete the four `*_create_makhzan_*_table.php` files (the SQL above already relabelled their `migrations` rows, so the new `*_create_storely_*` files will not run).
6. **Local space files.** If you use `local` driver spaces, `mv storage/app/makhzan storage/app/storely`, or set `STORELY_LOCAL_ROOT=app/makhzan` to keep the old path.
7. **Drain the queue first.** Serialized `Makhzan\Jobs\MirrorFileJob` / `MoveLocationJob` payloads cannot be unserialized once the classes are gone. Let mirror and drain jobs finish before you deploy.
8. **Scheduler.** Point scheduled commands at `storely:*` instead of `makhzan:*`.
9. **Clear caches.** `php artisan config:clear && php artisan cache:clear`.

## v0.6.0 - 2026-12-03

### Added
- Restore: `Storely::restore($file)` undoes a soft delete; it throws when every copy is already gone. Restoring a live file is a no-op.
- `storely:replicate <from> <to>`: copies every file on one space to another, SHA-256 verified, source untouched; existing copies are skipped and failures are listed per file (non-zero exit when any fail).

### Docs
- Refreshed the package description (composer.json + GitHub) and the README (EN + AR) feature overview so the public face reflects everything through v0.6.0: routing rules, temporary URLs, integrity verification, lifecycle commands and replication.

## v0.5.0 - 2026-12-03

### Added
- Temporary URLs: `Storely::temporaryUrl($file, $minutes)` returns a short-lived signed URL from the first live copy whose driver supports it (new `SupportsTemporaryUrls` contract, implemented by the Flysystem/S3-family driver). Drivers that cannot sign are skipped; a failed signing attempt falls through to the next copy; minutes are clamped to 1..10080.
- Garbage collection: `storely:gc` removes location rows on deleted spaces and reports files left with zero copies; `--check-remote` also drops locations whose copy is confirmed gone from its space (unreachable spaces are kept), `--purge` deletes the empty file records, `--dry-run` reports only. Backed by `GcService` and `Storely::gc()`.

## v0.4.0 - 2026-12-03

### Added
- Routing rules: steer files to a space by category and optional size range. Active rules are evaluated by ascending priority and add their spaces to the write candidates before the plain fill order; a rule with an optional per-rule mirror; broken rules (missing/full/failing space) fall through. `RuleService` with validated create/update/delete, `Storely::rules()`, and `Storely::store(..., $category)`.
- File deletion: `Storely::delete()` soft-deletes a file (copies stay), `Storely::forceDelete()` removes every copy from its space before deleting the record.
- `storely:prune` command: force-deletes files soft-deleted longer than `--days` (default 30), with `--dry-run`.

## v0.3.1 - 2026-12-03

### Added
- Factory coverage: every driver builds through `DriverFactory` without network calls.

## v0.3.0 - 2026-12-03

### Added
- `storely:verify` command: walks every recorded copy (optionally one space), checks it still exists on its space, refreshes `verified_at`, lists missing/unreachable copies and exits non-zero when any are found.

## v0.2.0 - 2026-12-03

### Fixed
- Drain start is now atomic: the "already running" check and the move creation happen in one locked transaction, so two concurrent drains of the same space can no longer both start.
- An instantly-completed (empty) drain now fires `MoveCompleted` like a worked drain.
- `FileStored` now fires on deduplicated stores too, with `deduplicated: true`.

### Added
- Tests for concurrent-drain refusal, missing-target mirror jobs, and drain event parity.

## v0.1.0 - 2026-12-03

### Added
- First public cut: storage spaces (local, R2, B2, generic S3, Google Drive, Telegram) with encrypted credentials, priority fill order, live health checks with test gating, automatic write/read failover, per-space usage with capacity warnings, mirroring, background drains, content-addressed dedup, `storely:health` and `storely:usage` commands, EN + AR docs.
