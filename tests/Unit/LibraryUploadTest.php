<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use League\Flysystem\UnableToRetrieveMetadata;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tapp\FilamentLibrary\Forms\Components\LibraryFileUpload;
use Tapp\FilamentLibrary\Forms\Components\LibraryMediaLibraryFileUpload;
use Tapp\FilamentLibrary\Models\LibraryItem;
use Tapp\FilamentLibrary\Support\LibraryStorage;
use Tapp\FilamentLibrary\Support\LibraryUploads;

test('upload fields use the media library limit in kilobytes', function () {
    config(['media-library.max_file_size' => 10 * 1024 * 1024]);
    config(['filament-library.filesystem_disk' => 'public']);
    config(['filesystems.default' => 's3']);
    config(['filesystems.disks.s3.driver' => 's3']);

    $upload = LibraryUploads::fileUploadField()->maxSize(512000);
    $legacy = LibraryStorage::uploadField()->maxSize(512000);
    $media = LibraryMediaLibraryFileUpload::make('files')->maxSize(512000);

    expect(LibraryUploads::maxFileSizeKilobytes())->toBe(10240)
        ->and($upload)->toBeInstanceOf(LibraryFileUpload::class)
        ->and($legacy)->toBeInstanceOf(LibraryFileUpload::class)
        ->and($upload->getMaxSize())->toBe(10240)
        ->and($legacy->getMaxSize())->toBe(10240)
        ->and($upload->getDiskName())->toBe('s3')
        ->and($legacy->getDiskName())->toBe('s3')
        ->and($upload->getDiskName())->not->toBe('public')
        ->and($media->getMaxSize())->toBe(10240);

    config(['media-library.max_file_size' => 1500]);

    expect($upload->getMaxSize())->toBe(1)
        ->and(LibraryUploads::maxFileSizeBytes())->toBe(1500);
});

test('an oversized temporary upload is a validation error', function () {
    config(['media-library.max_file_size' => 10 * 1024 * 1024]);

    $file = temporaryLibraryUpload();
    $file->shouldReceive('getSize')->andReturn(12_020_000);
    $file->shouldReceive('isValid')->andReturn(true);

    $errors = validateLibraryUpload($file);

    expect($errors)->toContain('Choose a smaller file.')
        ->and($errors)->toContain('10 MB');
});

test('a missing temporary upload is a validation error', function () {
    config(['media-library.max_file_size' => 10 * 1024 * 1024]);

    $file = temporaryLibraryUpload();
    $file->shouldReceive('getSize')->andThrow(
        UnableToRetrieveMetadata::create('livewire-tmp/missing.pdf', 'file_size', 'HeadObject 404')
    );
    $file->shouldReceive('isValid')->andReturn(true);

    $errors = validateLibraryUpload($file);

    expect($errors)->toContain('Choose the file and upload it again.');
});

test('an oversized stored upload does not leave a library item', function () {
    config(['media-library.max_file_size' => 100]);
    config(['filament-library.filesystem_disk' => 's3']);
    Storage::fake('s3');

    $userId = libraryUploadUser();
    Storage::disk('s3')->put('library-files/too-big.pdf', str_repeat('a', 200));

    expect(fn () => LibraryUploads::createLibraryFile([
        'name' => 'too-big.pdf',
        'type' => 'file',
        'created_by' => $userId,
        'updated_by' => $userId,
    ], 'library-files/too-big.pdf', disk: 'public'))
        ->toThrow(ValidationException::class, 'Choose a smaller file.');

    expect(LibraryItem::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('public')->exists('library-files/too-big.pdf'))->toBeFalse();
});

test('a stored upload is attached on the private disk', function () {
    config(['media-library.max_file_size' => 10 * 1024 * 1024]);
    config(['filament-library.filesystem_disk' => 's3']);
    Storage::fake('s3');
    Queue::fake();

    $this->artisan('vendor:publish', [
        '--tag' => 'medialibrary-migrations',
        '--force' => true,
    ]);
    $this->artisan('migrate');

    $userId = libraryUploadUser();
    Storage::disk('s3')->put('library-files/notes.pdf', '%PDF-1.4');

    $item = LibraryUploads::createLibraryFile([
        'name' => 'notes.pdf',
        'type' => 'file',
        'created_by' => $userId,
        'updated_by' => $userId,
    ], 'library-files/notes.pdf');

    $media = $item->getPreviewMedia();

    expect($media)->not->toBeNull()
        ->and($media->disk)->toBe('s3')
        ->and($media->disk)->not->toBe('public')
        ->and($item->getSecureUrl())->toContain('/library/files/')
        ->and($item->getSecureUrl())->not->toContain('/storage/');
});

test('a missing stored upload does not leave a library item', function () {
    $userId = libraryUploadUser();

    expect(fn () => LibraryUploads::createLibraryFile([
        'name' => 'gone.pdf',
        'type' => 'file',
        'created_by' => $userId,
        'updated_by' => $userId,
    ], 'library-files/gone.pdf'))
        ->toThrow(ValidationException::class, 'Choose the file and upload it again.');

    expect(LibraryItem::withTrashed()->count())->toBe(0);
});

function libraryUploadUser(): int
{
    return DB::table('users')->insertGetId([
        'name' => 'Librarian',
        'email' => 'librarian@example.com',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
}

function temporaryLibraryUpload(): TemporaryUploadedFile
{
    $file = Mockery::mock(TemporaryUploadedFile::class);
    $file->shouldReceive('isValid')->andReturn(true);
    $file->shouldReceive('getPath')->andReturn(sys_get_temp_dir());
    $file->shouldReceive('getRealPath')->andReturn(sys_get_temp_dir() . '/missing.pdf');
    $file->shouldReceive('getClientOriginalName')->andReturn('missing.pdf');
    $file->shouldReceive('getClientOriginalExtension')->andReturn('pdf');
    $file->shouldReceive('getMimeType')->andReturn('application/pdf');
    $file->shouldReceive('getFilename')->andReturn('missing.pdf');

    return $file;
}

function validateLibraryUpload(TemporaryUploadedFile $file): string
{
    $validator = Validator::make(
        ['file' => ['upload' => $file]],
        ['file' => LibraryUploads::fileUploadField()->getValidationRules()],
    );

    expect($validator->fails())->toBeTrue();

    return (string) $validator->errors()->first();
}
