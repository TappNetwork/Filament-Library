<?php

namespace Tapp\FilamentLibrary\Support;

use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Filesystem\FileNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use League\Flysystem\FilesystemException;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileDoesNotExist;
use Spatie\MediaLibrary\MediaCollections\Exceptions\FileIsTooBig;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Forms\Components\LibraryFileUpload;
use Tapp\FilamentLibrary\Models\LibraryItem;

class LibraryUploads
{
    /**
     * Spatie stores this limit in bytes. Filament's FileUpload maxSize uses kilobytes.
     */
    public static function maxFileSizeBytes(): int
    {
        $configured = config('media-library.max_file_size');

        if (is_numeric($configured)) {
            return max(0, (int) $configured);
        }

        return 10 * 1024 * 1024;
    }

    public static function maxFileSizeKilobytes(): int
    {
        return intdiv(static::maxFileSizeBytes(), 1024);
    }

    public static function fileUploadField(string $name = 'file'): LibraryFileUpload
    {
        $disk = LibraryStorage::disk();

        $upload = LibraryFileUpload::make($name)
            ->label('Upload File')
            ->required()
            ->disk($disk)
            ->directory('library-files')
            ->preserveFilenames();

        if (config("filesystems.disks.{$disk}.driver") === 'local') {
            $upload->visibility('private');
        }

        return $upload;
    }

    /**
     * Create the library item and attach its file in one transaction.
     *
     * The file is read from and stored on `$disk` when that disk is private.
     * A missing disk, or the public disk, uses {@see LibraryStorage::disk()} so
     * the upload is not left on a world-readable `/storage` URL.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function createLibraryFile(array $attributes, string $storedPath, ?string $disk = null, string $errorKey = 'file'): LibraryItem
    {
        try {
            $libraryItem = DB::transaction(function () use ($attributes, $storedPath, $disk): LibraryItem {
                $libraryItem = FilamentLibraryPlugin::libraryItemModelClass()::create($attributes);

                LibraryStorage::attachUploadedFile($libraryItem, $storedPath, $disk);

                return $libraryItem;
            });

            return $libraryItem;
        } catch (FileIsTooBig) {
            static::fail($errorKey, static::tooBigMessage());
        } catch (FileDoesNotExist | FileNotFoundException | FilesystemException) {
            static::fail($errorKey, static::missingUploadMessage());
        }
    }

    public static function errorKeyFor(Schema $schema, string $name = 'file'): string
    {
        $component = $schema->getComponent($name);

        if (! $component instanceof Component) {
            return $name;
        }

        $statePath = $component->getStatePath();

        return is_string($statePath) && $statePath !== '' ? $statePath : $name;
    }

    public static function tooBigMessage(): string
    {
        return 'This file is larger than the maximum allowed size of ' . static::formatBytes(static::maxFileSizeBytes()) . '. Choose a smaller file.';
    }

    public static function missingUploadMessage(): string
    {
        return 'This upload is no longer available. Choose the file and upload it again.';
    }

    public static function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024 && $bytes % (1024 * 1024) === 0) {
            return (int) ($bytes / (1024 * 1024)) . ' MB';
        }

        if ($bytes >= 1024 && $bytes % 1024 === 0) {
            return (int) ($bytes / 1024) . ' KB';
        }

        return $bytes . ' bytes';
    }

    protected static function fail(string $errorKey, string $message): never
    {
        Notification::make()
            ->title('Upload failed')
            ->body($message)
            ->danger()
            ->send();

        throw ValidationException::withMessages([
            $errorKey => $message,
        ]);
    }
}
