<?php

namespace App\Services;

use App\Models\ProductImage;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Keeps exact image keys recoverable when both the database outbox and the
 * immediate object-store cleanup are unavailable.
 */
class ProductImageDeletionRecoveryManifest
{
    private const PATH = 'furimadeck/product-image-deletion-recovery.jsonl';

    private const LOCK_PATH = 'furimadeck/product-image-deletion-recovery.lock';

    private const MAX_BATCH_SIZE = 100;

    /** @param array<string, array<int, string>> $pathsByDisk */
    public function retainFailedPaths(array $pathsByDisk, int $userId): int
    {
        $records = [];
        foreach ($pathsByDisk as $disk => $paths) {
            if (! $this->isDiskAllowed($disk)) {
                continue;
            }

            foreach (array_values(array_unique($paths)) as $path) {
                if (! is_string($path) || ! $this->isSafePath($path, $userId)) {
                    continue;
                }

                $records[] = Crypt::encryptString(json_encode([
                    'version' => 1,
                    'disk' => $disk,
                    'user_id' => $userId,
                    'object_key' => $path,
                ], JSON_THROW_ON_ERROR));
            }
        }

        if ($records === []) {
            return 0;
        }

        $this->withLockedManifest(function (string $path) use ($records): void {
            $contents = $this->readManifest($path);
            if ($contents !== '' && ! str_ends_with($contents, "\n")) {
                $contents .= "\n";
            }
            $contents .= implode("\n", $records)."\n";
            $this->replaceManifestAtomically($path, $contents);
        });

        return count($records);
    }

    /** @return array{attempted: int, deleted: int, pending: int} */
    public function process(): array
    {
        $attempted = 0;
        $deleted = 0;
        $pending = 0;

        if (! $this->privateDisk()->exists(self::PATH)) {
            return compact('attempted', 'deleted', 'pending');
        }

        $this->withLockedManifest(function (string $path) use (&$attempted, &$deleted, &$pending): void {
            $contents = $this->readManifest($path);
            $lines = preg_split('/\r\n|\n|\r/', $contents, -1, PREG_SPLIT_NO_EMPTY) ?: [];

            $remaining = [];
            foreach ($lines as $index => $line) {
                if ($index >= self::MAX_BATCH_SIZE) {
                    $remaining[] = $line;

                    continue;
                }

                $attempted++;
                $record = $this->decodeRecord($line);
                if ($record === null) {
                    $remaining[] = $line;
                    $pending++;

                    continue;
                }

                try {
                    if (! Storage::disk($record['disk'])->delete([$record['object_key']])) {
                        $remaining[] = $line;
                        $pending++;

                        continue;
                    }
                    $deleted++;
                } catch (Throwable $exception) {
                    $remaining[] = $line;
                    $pending++;
                    Log::warning('Product image recovery retry failed.', [
                        'error_class' => $exception::class,
                    ]);
                }
            }

            $this->replaceManifestAtomically($path, $remaining === [] ? '' : implode("\n", $remaining)."\n");
        });

        return compact('attempted', 'deleted', 'pending');
    }

    /** @return array{version: int, disk: string, user_id: int, object_key: string}|null */
    private function decodeRecord(string $line): ?array
    {
        try {
            $decoded = json_decode(Crypt::decryptString($line), true, flags: JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($decoded)
            || ($decoded['version'] ?? null) !== 1
            || ! is_string($decoded['disk'] ?? null)
            || ! $this->isDiskAllowed($decoded['disk'])
            || ! is_int($decoded['user_id'] ?? null)
            || $decoded['user_id'] < 1
            || ! is_string($decoded['object_key'] ?? null)
            || ! $this->isSafePath($decoded['object_key'], $decoded['user_id'])) {
            return null;
        }

        return $decoded;
    }

    private function isDiskAllowed(string $disk): bool
    {
        return in_array($disk, (array) config('furimadeck.product_images.allowed_disks', []), true)
            && array_key_exists($disk, (array) config('filesystems.disks', []))
            && ProductImage::isStorageDiskAllowedInCurrentEnvironment($disk);
    }

    private function isSafePath(string $path, int $userId): bool
    {
        return $path !== ''
            && ! str_contains($path, '..')
            && ! str_starts_with($path, '/')
            && ! str_starts_with($path, '\\')
            && str_starts_with($path, 'products/'.$userId.'/');
    }

    /** @param callable(string): mixed $callback */
    private function withLockedManifest(callable $callback): mixed
    {
        $disk = $this->privateDisk();
        $root = realpath(rtrim($disk->path(''), DIRECTORY_SEPARATOR));
        $directoryPath = $disk->path('furimadeck');
        if (! is_dir($directoryPath) && ! mkdir($directoryPath, 0700, true) && ! is_dir($directoryPath)) {
            throw new RuntimeException('Product image recovery directory could not be created.');
        }

        $directory = realpath($directoryPath);
        $rootPrefix = $root === false ? '' : rtrim($root, DIRECTORY_SEPARATOR).DIRECTORY_SEPARATOR;
        if ($root === false || $directory === false || strncasecmp($directory.DIRECTORY_SEPARATOR, $rootPrefix, strlen($rootPrefix)) !== 0) {
            throw new RuntimeException('Product image recovery path is outside the private storage disk.');
        }

        $path = $disk->path(self::PATH);
        $lockPath = $disk->path(self::LOCK_PATH);
        if (is_link($path) || is_link($lockPath)) {
            throw new RuntimeException('Product image recovery manifest must not be a symbolic link.');
        }
        if ((file_exists($lockPath) && ! is_file($lockPath)) || (file_exists($path) && ! is_file($path))) {
            throw new RuntimeException('Product image recovery path must be a regular file.');
        }

        $handle = fopen($lockPath, 'c+');
        if ($handle === false) {
            throw new RuntimeException('Product image recovery lock could not be opened.');
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                throw new RuntimeException('Product image recovery lock could not be acquired.');
            }
            @chmod($lockPath, 0600);
            $result = $callback($path);
            flock($handle, LOCK_UN);

            return $result;
        } finally {
            fclose($handle);
        }
    }

    private function readManifest(string $path): string
    {
        if (is_link($path) || (file_exists($path) && ! is_file($path))) {
            throw new RuntimeException('Product image recovery manifest must be a regular file.');
        }

        if (! file_exists($path)) {
            return '';
        }

        $contents = file_get_contents($path);
        if ($contents === false) {
            throw new RuntimeException('Product image recovery manifest could not be read.');
        }

        return $contents;
    }

    private function replaceManifestAtomically(string $path, string $contents): void
    {
        $temporaryPath = dirname($path).DIRECTORY_SEPARATOR.'.product-image-recovery-'.bin2hex(random_bytes(16)).'.tmp';
        $handle = fopen($temporaryPath, 'x+b');
        if ($handle === false) {
            throw new RuntimeException('Product image recovery temporary file could not be created.');
        }

        try {
            try {
                $offset = 0;
                $length = strlen($contents);
                while ($offset < $length) {
                    $written = fwrite($handle, substr($contents, $offset));
                    if ($written === false || $written === 0) {
                        throw new RuntimeException('Product image recovery temporary file could not be written.');
                    }
                    $offset += $written;
                }

                if (! fflush($handle)) {
                    throw new RuntimeException('Product image recovery temporary file could not be flushed.');
                }
                if (function_exists('fsync') && ! fsync($handle)) {
                    throw new RuntimeException('Product image recovery temporary file could not be synchronized.');
                }
                if (DIRECTORY_SEPARATOR !== '\\' && ! chmod($temporaryPath, 0600)) {
                    throw new RuntimeException('Product image recovery temporary file permissions could not be restricted.');
                }
            } finally {
                fclose($handle);
            }

            if (! rename($temporaryPath, $path)) {
                throw new RuntimeException('Product image recovery manifest could not be atomically replaced.');
            }
        } finally {
            if (file_exists($temporaryPath)) {
                @unlink($temporaryPath);
            }
        }
    }

    private function privateDisk(): Filesystem
    {
        return app('filesystem')->disk(ProductImage::PRIVATE_STORAGE_DISK);
    }
}
