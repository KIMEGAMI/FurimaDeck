<?php

namespace App\Services;

use App\Models\ProductImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

class ProductImageDeletionOutbox
{
    private const TABLE = 'product_image_deletion_outbox';

    public const MAX_BATCH_SIZE = 100;

    public function __construct(private ProductImageDeletionRecoveryManifest $recoveryManifest) {}

    /** @param iterable<ProductImage> $images @return array<int, int> */
    public function enqueueImages(iterable $images, int $userId): array
    {
        $pathsByDisk = [];
        foreach ($images as $image) {
            $pathsByDisk[$image->storageDisk()][] = $image->original_path;
            if (is_string($image->derived_path) && $image->derived_path !== '') {
                $pathsByDisk[$image->storageDisk()][] = $image->derived_path;
            }
        }

        return $this->enqueuePathsByDisk($pathsByDisk, $userId);
    }

    /** @return array<int, int> */
    public function enqueueAuctionItemImagesForUser(int $userId): array
    {
        if ($userId < 1) {
            throw new InvalidArgumentException('出品画像の所有者が無効です。');
        }

        $schema = DB::connection()->getSchemaBuilder();
        if (! $schema->hasTable('auction_items')) {
            return [];
        }

        $connection = DB::connection();
        $items = $connection->table('auction_items')
            ->where('user_id', $userId)
            ->get(['id', 'image_path', 'sold_image_path']);
        $paths = $items
            ->flatMap(fn (object $item) => [$item->image_path, $item->sold_image_path])
            ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
            ->all();

        if ($items->isNotEmpty() && $schema->hasTable('auction_item_images')) {
            $additionalPaths = $connection->table('auction_item_images')
                ->whereIn('auction_item_id', $items->pluck('id'))
                ->pluck('path')
                ->filter(fn (mixed $path): bool => is_string($path) && $path !== '')
                ->all();
            $paths = array_merge(
                $paths,
                $additionalPaths,
            );
        }

        return $this->enqueueAuctionItemImagePaths(array_values(array_unique($paths)));
    }

    /** @param array<int, string> $paths @return array<int, int> */
    private function enqueueAuctionItemImagePaths(array $paths): array
    {
        $disk = ProductImage::LEGACY_STORAGE_DISK;
        if (! $this->isDiskAllowedForCurrentEnvironment($disk)) {
            throw new InvalidArgumentException('出品画像の削除先設定が無効です。');
        }

        $ids = [];
        foreach ($paths as $path) {
            if (! $this->isSafeAuctionItemImagePath($path)) {
                throw new InvalidArgumentException('出品画像の削除キーが無効です。');
            }

            $ids[] = (int) DB::connection()->table(self::TABLE)->insertGetId([
                'disk' => $disk,
                'object_key' => $path,
                'attempts' => 0,
                'last_error_class' => null,
                'last_attempted_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $ids;
    }

    /** @param array<string, array<int, string|null>> $pathsByDisk @return array<int, int> */
    public function enqueuePathsByDisk(array $pathsByDisk, int $userId): array
    {
        $ids = [];

        foreach ($pathsByDisk as $disk => $paths) {
            if (! $this->isDiskAllowedForCurrentEnvironment($disk)) {
                throw new InvalidArgumentException('商品画像の削除先設定が無効です。');
            }

            foreach (array_values(array_unique(array_filter($paths, 'is_string'))) as $path) {
                if (! $this->isSafeProductImagePath($path, $userId)) {
                    throw new InvalidArgumentException('商品画像の削除キーが無効です。');
                }

                $ids[] = (int) DB::connection()->table(self::TABLE)->insertGetId([
                    'disk' => $disk,
                    'object_key' => $path,
                    'attempts' => 0,
                    'last_error_class' => null,
                    'last_attempted_at' => null,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        }

        return $ids;
    }

    /** @param array<string, array<int, string>> $pathsByDisk */
    /** @return array<string, array<int, string>> */
    public function deletePathsBestEffort(array $pathsByDisk, int $userId): array
    {
        $failedPathsByDisk = [];

        foreach ($pathsByDisk as $disk => $paths) {
            if (! $this->isDiskAllowedForCurrentEnvironment($disk)) {
                Log::warning('Product image emergency cleanup skipped an unconfigured disk.', [
                    'object_count' => count($paths),
                ]);
                $failedPathsByDisk[$disk] = array_values(array_filter($paths, 'is_string'));

                continue;
            }

            $safePaths = array_values(array_unique(array_filter(
                $paths,
                fn (mixed $path): bool => is_string($path) && $this->isSafeProductImagePath($path, $userId),
            )));
            if ($safePaths === []) {
                continue;
            }

            try {
                if (! Storage::disk($disk)->delete($safePaths)) {
                    $failedPathsByDisk[$disk] = $safePaths;
                    Log::warning('Product image emergency cleanup could not delete all objects.', [
                        'disk' => $disk,
                        'object_count' => count($safePaths),
                        'error_class' => 'FilesystemDeleteReturnedFalse',
                    ]);
                }
            } catch (Throwable $exception) {
                $failedPathsByDisk[$disk] = $safePaths;
                Log::warning('Product image emergency cleanup failed.', [
                    'disk' => $disk,
                    'object_count' => count($safePaths),
                    'error_class' => $exception::class,
                ]);
            }
        }

        return $failedPathsByDisk;
    }

    /** @param array<int, int>|null $ids @return array{attempted: int, deleted: int, pending: int} */
    public function process(?array $ids = null): array
    {
        $recoveryResult = $ids === null
            ? $this->recoveryManifest->process()
            : ['attempted' => 0, 'deleted' => 0, 'pending' => 0];
        $connection = DB::connection();
        $query = $connection->table(self::TABLE)
            ->whereNull('completed_at')
            ->orderBy('attempts')
            ->orderBy('id')
            ->limit(self::MAX_BATCH_SIZE);
        $backoff = array_values(array_filter(
            (array) config('furimadeck.product_images.deletion_retry_backoff_seconds', []),
            static fn (mixed $seconds): bool => is_int($seconds) && $seconds > 0,
        ));
        if ($backoff === []) {
            throw new \LogicException('Product image deletion retry schedule is not configured.');
        }
        $query->where(function ($eligible) use ($backoff): void {
            $eligible->whereNull('last_attempted_at');
            foreach ($backoff as $index => $seconds) {
                $attemptNumber = $index + 1;
                $isFinalDelay = $index === array_key_last($backoff);
                $eligible->orWhere(function ($retry) use ($attemptNumber, $seconds, $isFinalDelay): void {
                    $isFinalDelay
                        ? $retry->where('attempts', '>=', $attemptNumber)
                        : $retry->where('attempts', $attemptNumber);
                    $retry->where('last_attempted_at', '<=', now()->subSeconds($seconds));
                });
            }
        });
        if ($ids !== null) {
            if ($ids === []) {
                return ['attempted' => 0, 'deleted' => 0, 'pending' => 0];
            }
            $query->whereIn('id', $ids);
        }

        $items = $query->get(['id', 'disk', 'object_key']);
        $deleted = 0;
        $failed = 0;

        foreach ($items as $item) {
            try {
                if (! $this->isDiskAllowedForCurrentEnvironment((string) $item->disk)) {
                    $this->retainForRetry((int) $item->id, 'StorageDiskNotAllowedInEnvironment');
                    $failed++;

                    continue;
                }

                if (! $this->isSafeOutboxObjectKey((string) $item->disk, (string) $item->object_key)) {
                    $this->retainForRetry((int) $item->id, 'UnsafeObjectKey');
                    $failed++;

                    continue;
                }

                if (! Storage::disk((string) $item->disk)->delete([(string) $item->object_key])) {
                    $this->retainForRetry((int) $item->id, 'FilesystemDeleteReturnedFalse');
                    $failed++;

                    continue;
                }
                $connection->table(self::TABLE)->where('id', $item->id)->update([
                    'completed_at' => now(),
                    'last_error_class' => null,
                    'updated_at' => now(),
                ]);
                $deleted++;
            } catch (Throwable $exception) {
                $this->retainForRetry((int) $item->id, $exception::class);
                $failed++;
            }
        }

        if ($failed > 0) {
            Log::warning('Product image deletion outbox has pending objects.', ['pending_count' => $failed]);
        }

        $pendingQuery = $connection->table(self::TABLE)->whereNull('completed_at');
        if ($ids !== null) {
            $pendingQuery->whereIn('id', $ids);
        }

        return [
            'attempted' => $recoveryResult['attempted'] + $items->count(),
            'deleted' => $recoveryResult['deleted'] + $deleted,
            'pending' => $recoveryResult['pending'] + (int) $pendingQuery->count(),
        ];
    }

    /** @param array<int, int> $ids @return array{attempted: int, deleted: int, pending: int} */
    public function processAndQueueRetries(array $ids): array
    {
        $result = $this->process($ids);
        if ($result['pending'] > 0) {
            try {
                ProcessProductImageDeletionJob::dispatch($ids);
            } catch (Throwable $exception) {
                Log::warning('Product image deletion retry could not be queued.', [
                    'error_class' => $exception::class,
                ]);
            }
        }

        return $result;
    }

    private function retainForRetry(int $id, string $errorClass): void
    {
        DB::connection()->table(self::TABLE)->where('id', $id)->update([
            'attempts' => DB::connection()->raw('attempts + 1'),
            'last_error_class' => substr($errorClass, 0, 255),
            'last_attempted_at' => now(),
            'updated_at' => now(),
        ]);
    }

    private function isDiskAllowedForCurrentEnvironment(mixed $disk): bool
    {
        $configuredDisks = config('filesystems.disks', []);
        $allowedDisks = array_merge(
            [ProductImage::LEGACY_STORAGE_DISK],
            (array) config('furimadeck.product_images.allowed_disks', []),
        );

        return is_string($disk)
            && in_array($disk, $allowedDisks, true)
            && is_array($configuredDisks)
            && array_key_exists($disk, $configuredDisks)
            && ProductImage::isStorageDiskAllowedInCurrentEnvironment($disk);
    }

    private function isSafeProductImagePath(string $path, int $userId): bool
    {
        return $this->isSafeRelativeObjectKey($path)
            && str_starts_with($path, 'products/'.$userId.'/');
    }

    private function isSafeOutboxObjectKey(string $disk, string $path): bool
    {
        if (! $this->isSafeRelativeObjectKey($path)) {
            return false;
        }

        if (preg_match('/\Aproducts\/[1-9][0-9]*\/.+\z/', $path) === 1) {
            return true;
        }

        return $disk === ProductImage::LEGACY_STORAGE_DISK
            && $this->isSafeAuctionItemImagePath($path);
    }

    private function isSafeAuctionItemImagePath(string $path): bool
    {
        return $this->isSafeRelativeObjectKey($path)
            && str_starts_with($path, 'auction-items/');
    }

    private function isSafeRelativeObjectKey(string $path): bool
    {
        if ($path === ''
            || str_contains($path, '..')
            || str_contains($path, '\\')
            || str_contains($path, "\0")
            || str_starts_with($path, '/')) {
            return false;
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                return false;
            }
        }

        return true;
    }
}
