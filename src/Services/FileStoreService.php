<?php

declare(strict_types=1);

namespace Storely\Services;

use Illuminate\Support\Facades\DB;
use Storely\Contracts\StorageDriver;
use Storely\Contracts\SupportsTemporaryUrls;
use Storely\DriverFactory;
use Storely\Enums\LocationRole;
use Storely\Enums\SpaceStatus;
use Storely\Events\FileStored;
use Storely\Events\SpaceCapacityWarning;
use Storely\Events\SpaceFailover;
use Storely\Exceptions\AllSpacesFailedException;
use Storely\Exceptions\NoUsableSpaceException;
use Storely\Exceptions\StorelyException;
use Storely\Jobs\MirrorFileJob;
use Storely\Models\StorelyFile;
use Storely\Models\StorelyFileLocation;
use Storely\Models\StorelySpace;
use Throwable;

/**
 * Content-addressed file store over the space drivers: SHA-256 dedup, several locations
 * per file, automatic failover on writes and reads, verified copies. Callers authorize
 * the user action; this class does not know about permissions.
 */
class FileStoreService
{
    /**
     * How many empty reads in a row before a stream is called dead. A blocking
     * file or HTTP body never returns one before its end; a socket can.
     */
    private const EMPTY_READ_LIMIT = 1000;

    public function __construct(
        private readonly DriverFactory $drivers,
        private readonly SpaceResolver $resolver,
        private readonly SpaceService $spaces,
    ) {}

    /**
     * Stores the bytes once, on the first writable space in fill order; on failure it
     * fails over to the next candidate. Identical content (same SHA-256 and size)
     * returns the existing file.
     *
     * @param  resource  $stream
     *
     * @throws NoUsableSpaceException when no space can accept the file
     * @throws AllSpacesFailedException when every candidate rejected the write
     */
    public function store($stream, string $name, ?string $mime = null, string $category = 'general'): StorelyFile
    {
        [$path, $sha, $size] = $this->spool($stream);

        try {
            if ($existing = $this->findLive($sha, $size)) {
                $copies = $this->inspectCopies($existing);

                if ($copies['live'] instanceof StorelyFileLocation) {
                    FileStored::dispatch($existing, $copies['live'], true);

                    return $existing;
                }

                // The index says these bytes are here and no space actually has
                // them: a copy deleted out of band, a crashed move, a bucket
                // lifecycle rule. Handing the record back would tell the caller
                // their upload is stored when it is not, so the dead rows go and
                // the bytes are stored again below.
                foreach ($copies['missing'] as $dead) {
                    $dead->forceDelete();
                }
            }

            $candidates = $this->resolver->candidates($size, $category);
            if ($candidates === []) {
                throw new NoUsableSpaceException('No active storage space with a passing check can accept this file.');
            }

            $failures = [];
            foreach ($candidates as $index => $candidate) {
                $space = $candidate['space'];
                $driver = $this->drivers->make($space);
                $key = $this->keyFor($sha);
                $handle = fopen($path, 'rb');
                if ($handle === false) {
                    throw new StorelyException('Could not re-open the spooled upload.');
                }
                try {
                    $locator = $driver->put($key, $handle, $mime);
                } catch (StorelyException $e) {
                    $failures[$space->id] = $e->getMessage();
                    $next = $candidates[$index + 1]['space'] ?? null;
                    if ($next !== null) {
                        SpaceFailover::dispatch($space, $next, $e->getMessage());
                    }

                    continue;
                } finally {
                    fclose($handle);
                }

                try {
                    $stored = $this->record($sha, $size, $name, $mime, $space, $driver, $locator);
                } catch (Throwable $e) {
                    $this->quietDelete($driver, $locator);
                    throw $e;
                }

                $this->afterStore($space, $stored, $size, $candidate['mirror']);

                return $stored;
            }

            throw new AllSpacesFailedException($failures);
        } finally {
            @unlink($path);
        }
    }

    /**
     * Opens the file, trying the primary location first and then the mirrors.
     *
     * @return array{stream: resource, space: StorelySpace}
     */
    public function read(StorelyFile $file, ?int $excludeSpaceId = null): array
    {
        $locations = $file->locations()->with('space')->get()
            ->filter(fn (StorelyFileLocation $l) => $l->space !== null && $l->space->status !== SpaceStatus::Disabled && $l->storely_space_id !== $excludeSpaceId)
            ->sortBy(fn (StorelyFileLocation $l) => $l->role === LocationRole::Primary ? 0 : 1);

        foreach ($locations as $location) {
            /** @var StorelySpace $space */
            $space = $location->space;
            try {
                return ['stream' => $this->drivers->make($space)->read($location->locator), 'space' => $space];
            } catch (StorelyException) {
                continue; // failover to the next copy
            }
        }

        throw new StorelyException('No copy of the file is currently available.');
    }

    /**
     * Copies the file to another space and verifies the copy by SHA-256. Idempotent.
     */
    public function copyTo(StorelyFile $file, StorelySpace $target, LocationRole $role = LocationRole::Mirror): StorelyFileLocation
    {
        if ($existing = StorelyFileLocation::query()->where('storely_file_id', $file->id)->where('storely_space_id', $target->id)->first()) {
            // Idempotent only when the copy is really there. A row whose object
            // was deleted out of band must not be reported as done: a drain would
            // skip the copy, delete the source, and leave nothing behind.
            if ($this->confirmedAt($existing, $target)) {
                return $existing;
            }
        }
        if (! $target->status->acceptsWrites()) {
            throw new StorelyException('The target space does not accept writes.');
        }
        if (($max = $target->driver->maxFileBytes()) !== null && $file->size > $max) {
            throw new StorelyException('The file is larger than this space\'s per-file limit.');
        }

        $source = $this->read($file, $target->id)['stream'];
        $driver = $this->drivers->make($target);
        $locator = $driver->put($this->keyFor($file->sha256), $source, $file->mime);
        fclose($source);

        try {
            [$sha, $size] = $this->hashStream($driver->read($locator));
            if ($sha !== $file->sha256 || $size !== $file->size) {
                throw new StorelyException('SHA-256 verification of the new copy failed.');
            }

            return DB::transaction(function () use ($file, $target, $locator, $role): StorelyFileLocation {
                $dup = StorelyFileLocation::query()->where('storely_file_id', $file->id)->where('storely_space_id', $target->id)->lockForUpdate()->first();

                if ($dup === null) {
                    return $this->addLocation($file, $target, $locator, $role);
                }

                // A row that was already here (a stale one being repaired, or one
                // a concurrent copy created while this upload ran) keeps its place
                // and takes the locator that was just verified.
                if ($dup->locator !== $locator) {
                    $dup->forceFill(['locator' => $locator, 'verified_at' => now()])->save();
                }

                return $dup;
            });
        } catch (Throwable $e) {
            $this->quietDelete($driver, $locator);
            throw $e;
        }
    }

    /**
     * Moves one location to another space. The old copy is deleted only after the new one is verified.
     */
    public function move(StorelyFileLocation $from, StorelySpace $to): void
    {
        if ($from->storely_space_id === $to->id) {
            return;
        }
        /** @var StorelyFile $file */
        $file = $from->file;

        $new = $this->copyTo($file, $to, $from->role);
        if ($new->role !== $from->role && $from->role === LocationRole::Primary) {
            $new->forceFill(['role' => LocationRole::Primary])->save();
        }

        /** @var StorelySpace $fromSpace */
        $fromSpace = $from->space;
        $this->drivers->make($fromSpace)->delete($from->locator);
        $from->delete();
    }

    /** Removes one copy. The last copy of a live file cannot be removed this way. */
    public function removeLocation(StorelyFileLocation $location): void
    {
        /** @var StorelyFile $file */
        $file = $location->file;
        if ($file->locations()->count() <= 1) {
            throw new StorelyException('This is the last copy of the file.');
        }
        /** @var StorelySpace $space */
        $space = $location->space;
        $this->drivers->make($space)->delete($location->locator);
        $wasPrimary = $location->role === LocationRole::Primary;
        $location->delete();

        if ($wasPrimary) {
            $file->locations()->orderBy('id')->first()?->forceFill(['role' => LocationRole::Primary])->save();
        }
    }

    private function record(string $sha, int $size, string $name, ?string $mime, StorelySpace $space, StorageDriver $driver, string $locator): StorelyFile
    {
        return DB::transaction(function () use ($sha, $size, $name, $mime, $space, $driver, $locator): StorelyFile {
            // Another upload of the same bytes may have won while we were uploading.
            $winner = StorelyFile::query()->where('sha256', $sha)->where('size', $size)->lockForUpdate()->first();
            if ($winner !== null && $winner->locations()->exists()) {
                $this->quietDelete($driver, $locator);

                return $winner;
            }

            $file = $winner ?? new StorelyFile;
            $file->fill(['original_name' => $this->cleanName($name), 'mime' => $mime]);
            $file->sha256 = $sha;
            $file->size = $size;
            $file->save();

            $this->addLocation($file, $space, $locator, LocationRole::Primary);

            return $file;
        });
    }

    private function afterStore(StorelySpace $space, StorelyFile $stored, int $size, ?StorelySpace $mirror): void
    {
        if ($mirror !== null) {
            MirrorFileJob::dispatch($stored->id, $mirror->id)->afterCommit();
        }

        $location = $stored->locations()->where('storely_space_id', $space->id)->first();
        if ($location !== null) {
            FileStored::dispatch($stored, $location, false);
        }

        $this->warnIfCapacityCrossed($space, $size);
    }

    /** Fires SpaceCapacityWarning only when this write crossed the configured line. */
    private function warnIfCapacityCrossed(StorelySpace $space, int $justWritten): void
    {
        if ($space->capacity_bytes === null) {
            return;
        }
        $usage = $this->spaces->usage($space);
        $threshold = $this->spaces->warningPercent();
        $percent = $usage['percent'];
        if ($percent === null || $percent < $threshold) {
            return;
        }
        $beforePercent = (int) floor(($usage['bytes'] - $justWritten) / $space->capacity_bytes * 100);
        if ($beforePercent < $threshold) {
            SpaceCapacityWarning::dispatch($space, $usage['bytes'], $space->capacity_bytes, $percent);
        }
    }

    /**
     * A short-lived URL to one live copy, from the first space (in fill order)
     * whose driver can sign one. Null when no copy can produce a URL.
     */
    public function temporaryUrl(StorelyFile $file, int $minutes = 5): ?string
    {
        $expiresAt = now()->addMinutes(max(1, min(10080, $minutes)));
        $locations = $file->locations()->with('space')->get()
            ->sortBy(fn (StorelyFileLocation $l) => $l->space instanceof StorelySpace ? $l->space->priority : PHP_INT_MAX);
        foreach ($locations as $location) {
            /** @var StorelySpace|null $space */
            $space = $location->space;
            if ($space === null) {
                continue;
            }
            $driver = $this->drivers->make($space);
            if (! $driver instanceof SupportsTemporaryUrls) {
                continue;
            }
            try {
                return $driver->temporaryUrl($location->locator, $expiresAt);
            } catch (StorelyException) {
                continue; // this copy cannot sign; try the next one
            }
        }

        return null;
    }

    /**
     * Soft-deletes the file. Remote copies stay in place until forceDelete() or
     * the storely:prune command removes them.
     */
    public function delete(StorelyFile $file): void
    {
        $file->delete();
    }

    /**
     * Undoes a soft delete. The remote copies were left in place by delete(), so
     * restoring only touches the record; it throws when every copy is already gone.
     */
    public function restore(StorelyFile $file): StorelyFile
    {
        if (! $file->trashed()) {
            return $file;
        }
        if ($file->locations()->count() === 0) {
            throw new StorelyException('The file has no copies left to restore.');
        }
        $file->restore();

        return $file;
    }

    /**
     * Permanently removes the file: every remote copy is deleted (best effort),
     * then the database rows go.
     */
    public function forceDelete(StorelyFile $file): void
    {
        foreach ($file->locations()->withTrashed()->with('space')->get() as $location) {
            /** @var StorelySpace|null $space */
            $space = $location->space;
            if ($space !== null) {
                $this->quietDelete($this->drivers->make($space), $location->locator);
            }
        }
        $file->locations()->withTrashed()->forceDelete();
        $file->forceDelete();
    }

    private function findLive(string $sha, int $size): ?StorelyFile
    {
        $file = StorelyFile::query()->where('sha256', $sha)->where('size', $size)->first();

        return $file && $file->locations()->exists() ? $file : null;
    }

    /**
     * Look at every copy a file claims to have: the first one whose object is
     * really there, and the ones whose object is confirmed gone.
     *
     * A copy on an unreachable space is neither: the driver threw, so the answer
     * is unknown and it is left alone rather than deleted or trusted.
     *
     * @return array{live: StorelyFileLocation|null, missing: list<StorelyFileLocation>}
     */
    private function inspectCopies(StorelyFile $file): array
    {
        $locations = $file->locations()->with('space')->get()
            ->sortBy(fn (StorelyFileLocation $l) => $l->role === LocationRole::Primary ? 0 : 1);

        $live = null;
        $missing = [];

        foreach ($locations as $location) {
            /** @var StorelyFileLocation $location */
            $space = $location->space;

            if (! $space instanceof StorelySpace) {
                $missing[] = $location;

                continue;
            }

            try {
                $there = $this->drivers->make($space)->exists($location->locator);
            } catch (Throwable) {
                continue;
            }

            if ($there) {
                $live ??= $location;
            } else {
                $missing[] = $location;
            }
        }

        return ['live' => $live, 'missing' => $missing];
    }

    /**
     * Whether the recorded copy on this space can be opened. An unreachable
     * space answers no, so the caller copies again instead of assuming.
     */
    private function confirmedAt(StorelyFileLocation $location, StorelySpace $space): bool
    {
        try {
            return $this->drivers->make($space)->exists($location->locator);
        } catch (Throwable) {
            return false;
        }
    }

    private function addLocation(StorelyFile $file, StorelySpace $space, string $locator, LocationRole $role): StorelyFileLocation
    {
        // The unique (file, space) row may exist soft-deleted from an earlier move: reuse it.
        $location = StorelyFileLocation::withTrashed()->where('storely_file_id', $file->id)->where('storely_space_id', $space->id)->first();
        if ($location?->trashed()) {
            $location->restore();
        }
        $location ??= new StorelyFileLocation;
        $location->storely_file_id = $file->id;
        $location->storely_space_id = $space->id;
        $location->locator = $locator;
        $location->role = $role;
        $location->verified_at = now();
        $location->save();

        return $location;
    }

    private function keyFor(string $sha): string
    {
        return 'files/'.substr($sha, 0, 2).'/'.substr($sha, 2, 2).'/'.$sha;
    }

    private function cleanName(string $name): string
    {
        $name = trim(basename(str_replace('\\', '/', $name)));

        return mb_substr($name === '' ? 'file' : $name, 0, 255);
    }

    private function quietDelete(StorageDriver $driver, string $locator): void
    {
        try {
            $driver->delete($locator);
        } catch (Throwable) {
            // Best effort cleanup; an orphan object is harmless and content-addressed.
        }
    }

    /**
     * @param  resource  $stream
     * @return array{0: string, 1: string, 2: int}
     */
    private function spool($stream): array
    {
        $path = tempnam(sys_get_temp_dir(), 'mkz');
        if ($path === false) {
            throw new StorelyException('Could not create a temporary spool file.');
        }
        $out = fopen($path, 'wb');
        if ($out === false) {
            @unlink($path);
            throw new StorelyException('Could not open the spool file.');
        }
        $ctx = hash_init('sha256');
        $size = 0;
        $max = (int) config('storely.max_upload_bytes');
        $stalls = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);
            if ($chunk === false) {
                break;
            }
            if ($chunk === '') {
                // An empty read before end-of-file is not the end of the upload:
                // a socket that has nothing buffered yet answers like this, and
                // stopping here stores a truncated file under the hash of the
                // truncated bytes, which nothing downstream can notice.
                if (++$stalls > self::EMPTY_READ_LIMIT) {
                    fclose($out);
                    @unlink($path);

                    throw new StorelyException('The upload stream stopped sending data before it ended.');
                }
                usleep(1_000);

                continue;
            }
            $stalls = 0;
            $size += strlen($chunk);
            if ($size > $max) {
                fclose($out);
                @unlink($path);
                throw new StorelyException('The file is larger than the allowed maximum.');
            }
            hash_update($ctx, $chunk);
            fwrite($out, $chunk);
        }
        fclose($out);
        if ($size === 0) {
            @unlink($path);
            throw new StorelyException('The file is empty.');
        }

        return [$path, hash_final($ctx), $size];
    }

    /**
     * @param  resource  $stream
     * @return array{0: string, 1: int}
     */
    private function hashStream($stream): array
    {
        $ctx = hash_init('sha256');
        $size = 0;
        while (! feof($stream)) {
            $chunk = fread($stream, 1024 * 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $size += strlen($chunk);
            hash_update($ctx, $chunk);
        }
        fclose($stream);

        return [hash_final($ctx), $size];
    }
}
