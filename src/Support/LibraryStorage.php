<?php

namespace Tapp\FilamentLibrary\Support;

use Filament\Forms\Components\FileUpload;
use Tapp\FilamentLibrary\Models\LibraryItem;

class LibraryStorage
{
    /**
     * Disk that keeps library files private.
     *
     * The public disk is rejected so previews are not served from /storage.
     */
    public static function disk(): string
    {
        $configured = config('filament-library.filesystem_disk');

        if (is_string($configured) && $configured !== '' && $configured !== 'public') {
            return $configured;
        }

        $default = config('filesystems.default');

        if (is_string($default) && $default !== '' && $default !== 'public') {
            return $default;
        }

        return 'local';
    }

    public static function uploadField(string $name = 'file'): FileUpload
    {
        return LibraryUploads::fileUploadField($name);
    }

    public static function attachUploadedFile(LibraryItem $libraryItem, string $storedPath, ?string $disk = null): void
    {
        $disk = static::privateDisk($disk);
        $fileName = basename($storedPath);

        $libraryItem->addMediaFromDisk($storedPath, $disk)
            ->usingName($fileName)
            ->usingFileName($fileName)
            ->toMediaCollection('default', $disk);
    }

    /**
     * Disk for a new upload. The public disk is never accepted.
     */
    public static function privateDisk(?string $disk = null): string
    {
        if (is_string($disk) && $disk !== '' && $disk !== 'public') {
            return $disk;
        }

        return static::disk();
    }
}
