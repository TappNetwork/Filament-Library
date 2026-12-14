<?php

namespace Tapp\FilamentLibrary\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;
use League\Flysystem\FilesystemException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Tapp\FilamentLibrary\Support\LibraryUploads;

class UploadedLibraryFile implements ValidationRule
{
    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if ($value instanceof TemporaryUploadedFile) {
            $this->validateTemporaryFile($value, $fail);

            return;
        }

        if (! is_array($value)) {
            return;
        }

        foreach ($value as $file) {
            if ($file instanceof TemporaryUploadedFile) {
                $this->validateTemporaryFile($file, $fail);
            }
        }
    }

    /**
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    protected function validateTemporaryFile(TemporaryUploadedFile $file, Closure $fail): void
    {
        try {
            $bytes = $file->getSize();
        } catch (FilesystemException) {
            $fail(LibraryUploads::missingUploadMessage());

            return;
        }

        $maxBytes = LibraryUploads::maxFileSizeBytes();

        if ($bytes > $maxBytes) {
            $fail(LibraryUploads::tooBigMessage());
        }
    }
}
