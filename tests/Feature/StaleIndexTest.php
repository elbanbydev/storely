<?php

declare(strict_types=1);

use Storely\DriverFactory;
use Storely\Enums\SpaceStatus;
use Storely\Exceptions\StorelyException;
use Storely\Models\StorelyFile;
use Storely\Models\StorelyFileLocation;
use Storely\Services\FileStoreService;

/**
 * The database is an index, not the storage. A row can outlive its object: a
 * copy deleted in the provider's console, a bucket lifecycle rule, a move that
 * died between deleting the object and deleting the row. Trusting the row in
 * those moments is how a storage package loses data quietly.
 */
function deleteBehindTheIndex(StorelyFileLocation $location): void
{
    $space = $location->space;
    app(DriverFactory::class)->make($space)->delete($location->locator);
}

/**
 * A stream that hands back an empty read in the middle, the way a socket with
 * nothing buffered does. With a null tail it never sends anything again.
 */
final class StallingStreamWrapper
{
    public static string $head = '';

    public static ?string $tail = null;

    public static int $step = 0;

    public static bool $registered = false;

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$opened): bool
    {
        $opened = $path;
        self::$step = 0;

        return true;
    }

    public function stream_read(int $count): string
    {
        $step = self::$step++;

        return match (true) {
            $step === 0 => self::$head,
            $step === 1 => '',
            default => self::$tail ?? '',
        };
    }

    public function stream_eof(): bool
    {
        // With a tail the stream ends after sending it once; with no tail it
        // never ends, which is what a dead upload looks like.
        return self::$tail !== null && self::$step > 2;
    }

    public function stream_stat(): array
    {
        return [];
    }
}

function stallingStream(string $head, ?string $tail)
{
    if (! StallingStreamWrapper::$registered) {
        stream_wrapper_register('storelystall', StallingStreamWrapper::class);
        StallingStreamWrapper::$registered = true;
    }

    StallingStreamWrapper::$head = $head;
    StallingStreamWrapper::$tail = $tail;

    $handle = fopen('storelystall://stream', 'rb');

    if ($handle === false) {
        throw new RuntimeException('Could not open the test stream.');
    }

    return $handle;
}

function storeContents(string $contents, string $name = 'file.txt'): StorelyFile
{
    return app(FileStoreService::class)->store(streamOf($contents), $name);
}

it('stores the bytes again when the deduplicated record points at a copy that is gone', function () {
    makeLocalSpace('Only');

    $first = storeContents('recoverable-bytes', 'a.txt');
    deleteBehindTheIndex($first->locations()->first());

    // Same content, so the index says "we already have this". It does not: the
    // object is gone, and returning that record would tell the caller their
    // upload is stored when nothing can open it.
    $second = storeContents('recoverable-bytes', 'b.txt');

    expect($second->id)->toBe($first->id)
        ->and($second->locations()->count())->toBe(1);

    $read = app(FileStoreService::class)->read($second);
    expect(stream_get_contents($read['stream']))->toBe('recoverable-bytes');
});

it('keeps the record untouched when a copy cannot be confirmed, only when it is confirmed gone', function () {
    $space = makeLocalSpace('Flaky');
    $file = storeContents('kept-bytes', 'a.txt');
    $location = $file->locations()->first();

    // The space is unreachable, so nothing can be confirmed either way. The row
    // stays: a network error is not proof that the copy is gone.
    $space->status = SpaceStatus::Disabled;
    $space->save();

    storeContents('kept-bytes', 'b.txt');

    expect(StorelyFileLocation::query()->where('storely_file_id', $file->id)->count())->toBe(1);
});

it('copies again instead of reporting a copy that is not there', function () {
    $a = makeLocalSpace('Source', 10);
    $b = makeLocalSpace('Target', 20);

    $file = storeContents('copy-me', 'a.txt');
    $service = app(FileStoreService::class);

    $copied = $service->copyTo($file, $b);
    deleteBehindTheIndex($copied->refresh());

    $again = $service->copyTo($file, $b);

    expect($again->id)->toBe($copied->id);

    $read = $service->read($again->file, $a->id);
    expect(stream_get_contents($read['stream']))->toBe('copy-me')
        ->and($read['space']->id)->toBe($b->id);
});

it('does not empty a space onto a target whose copy has vanished', function () {
    $a = makeLocalSpace('Old', 10);
    $b = makeLocalSpace('New', 20);

    $file = storeContents('drain-me', 'a.txt');
    $service = app(FileStoreService::class);

    // A copy was recorded on the target and the object then disappeared: the
    // state a crashed move leaves behind.
    $onTarget = $service->copyTo($file, $b);
    deleteBehindTheIndex($onTarget->refresh());

    $source = StorelyFileLocation::query()->where('storely_file_id', $file->id)->where('storely_space_id', $a->id)->sole();
    $service->move($source, $b);

    $left = StorelyFileLocation::query()->where('storely_file_id', $file->id)->get();
    expect($left)->toHaveCount(1)
        ->and($left->first()->storely_space_id)->toBe($b->id);

    $read = $service->read($file->refresh());
    expect(stream_get_contents($read['stream']))->toBe('drain-me')
        ->and($read['space']->id)->toBe($b->id);
});

it('does not treat an empty read as the end of the upload', function () {
    makeLocalSpace('Streams');

    // A socket with nothing buffered yet answers fread() with an empty string
    // while the upload is still going. Stopping there stores a truncated file
    // under the hash of the truncated bytes, which nothing downstream can see.
    $stream = stallingStream('first-half-', 'second-half');

    $file = app(FileStoreService::class)->store($stream, 'streamed.txt');

    expect($file->size)->toBe(strlen('first-half-second-half'))
        ->and($file->sha256)->toBe(hash('sha256', 'first-half-second-half'));

    $read = app(FileStoreService::class)->read($file);
    expect(stream_get_contents($read['stream']))->toBe('first-half-second-half');
});

it('gives up on a stream that stops sending data instead of storing what it has', function () {
    makeLocalSpace('Dead');

    expect(fn () => app(FileStoreService::class)->store(stallingStream('start', null), 'dead.txt'))
        ->toThrow(StorelyException::class, 'stopped sending data');
});
