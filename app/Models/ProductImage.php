<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class ProductImage extends Model
{
    public const LEGACY_STORAGE_DISK = 'public';

    public const PRIVATE_STORAGE_DISK = 'local';

    public const DEVELOPMENT_R2_DISK = 'furimadeck_r2_dev';

    public const PRODUCTION_R2_DISK = 'furimadeck_r2';

    protected $fillable = [
        'original_path',
        'derived_path',
        'storage_disk',
        'mime_type',
        'file_size',
        'position',
        'is_primary',
    ];

    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'position' => 'integer',
            'is_primary' => 'boolean',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function hasOwnedPrivateImagePaths(int $userId): bool
    {
        if ($userId < 1 || ! is_string($this->storage_disk)
            || $this->storage_disk === self::LEGACY_STORAGE_DISK
            || $this->storage_disk !== $this->storageDisk()) {
            return false;
        }

        $prefix = 'products/'.$userId.'/';
        foreach ([$this->original_path, $this->derived_path] as $index => $path) {
            if ($index === 1 && $path === null) {
                continue;
            }

            if (! is_string($path) || ! str_starts_with($path, $prefix)
                || preg_match('/\A[A-Za-z0-9_-]+(?:\.[A-Za-z0-9_-]+)*\z/D', substr($path, strlen($prefix))) !== 1) {
                return false;
            }
        }

        return true;
    }

    public function storageDisk(): string
    {
        if ($this->storage_disk === null || $this->storage_disk === self::LEGACY_STORAGE_DISK) {
            return self::LEGACY_STORAGE_DISK;
        }

        $disk = (string) $this->storage_disk;
        $allowedDisks = config('furimadeck.product_images.allowed_disks', [self::PRIVATE_STORAGE_DISK]);
        $configuredDisks = config('filesystems.disks', []);

        if (! in_array($disk, $allowedDisks, true)
            || ! array_key_exists($disk, $configuredDisks)
            || ! self::isStorageDiskAllowedInCurrentEnvironment($disk)
            || ! self::hasRequiredR2Configuration($disk)) {
            throw new InvalidArgumentException('商品画像の保存先設定が無効です。');
        }

        return $disk;
    }

    public static function privateStorageDisk(): string
    {
        $configuredDisk = config('furimadeck.product_images.disk');
        $disk = is_string($configuredDisk) && trim($configuredDisk) !== ''
            ? trim($configuredDisk)
            : self::defaultPrivateStorageDisk();
        $allowedDisks = config('furimadeck.product_images.allowed_disks', [self::PRIVATE_STORAGE_DISK]);
        $configuredDisks = config('filesystems.disks', []);

        if (! is_string($disk)
            || ! in_array($disk, $allowedDisks, true)
            || ! array_key_exists($disk, $configuredDisks)
            || ! self::isPrivateStorageDiskAllowedInCurrentEnvironment($disk)
            || ! self::hasRequiredR2Configuration($disk)) {
            throw new InvalidArgumentException('商品画像の保存先設定が無効です。');
        }

        return $disk;
    }

    private static function defaultPrivateStorageDisk(): string
    {
        $environment = (string) config('app.env', 'local');
        if ($environment === 'production') {
            return config('furimadeck_beta.free_beta_enabled', false)
                ? self::PRODUCTION_R2_DISK
                : self::PRIVATE_STORAGE_DISK;
        }
        if ($environment === 'testing') {
            return self::PRIVATE_STORAGE_DISK;
        }

        $developmentDisk = config('filesystems.disks.'.self::DEVELOPMENT_R2_DISK, []);
        $configuredValues = array_map(
            static fn (string $setting): bool => is_array($developmentDisk)
                && is_string($developmentDisk[$setting] ?? null)
                && trim($developmentDisk[$setting]) !== '',
            ['key', 'secret', 'bucket', 'endpoint'],
        );
        if (count(array_filter($configuredValues)) === 0) {
            return self::PRIVATE_STORAGE_DISK;
        }
        if (count(array_filter($configuredValues)) !== count($configuredValues)) {
            throw new InvalidArgumentException('開発用R2の接続設定が不足しています。保存先を確認してください。');
        }

        return self::DEVELOPMENT_R2_DISK;
    }

    public static function isStorageDiskAllowedInCurrentEnvironment(string $disk): bool
    {
        $environment = (string) config('app.env', 'local');
        if ($environment === 'testing') {
            return true;
        }

        return $environment === 'production'
            ? $disk !== self::DEVELOPMENT_R2_DISK
            : $disk !== self::PRODUCTION_R2_DISK;
    }

    public static function isPrivateStorageDiskAllowedInCurrentEnvironment(string $disk): bool
    {
        $environment = (string) config('app.env', 'local');
        if ($environment === 'testing') {
            return true;
        }

        return $environment === 'production'
            ? $disk === self::PRODUCTION_R2_DISK
                || ($disk === self::PRIVATE_STORAGE_DISK && ! config('furimadeck_beta.free_beta_enabled', false))
            : $disk !== self::PRODUCTION_R2_DISK;
    }

    private static function hasRequiredR2Configuration(string $disk): bool
    {
        if (! in_array($disk, [self::DEVELOPMENT_R2_DISK, self::PRODUCTION_R2_DISK], true)) {
            return true;
        }

        $settings = config('filesystems.disks.'.$disk, []);
        foreach (['key', 'secret', 'bucket', 'endpoint'] as $key) {
            if (! is_string($settings[$key] ?? null) || trim($settings[$key]) === '') {
                return false;
            }
        }

        return true;
    }
}
