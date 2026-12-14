<?php

namespace Tapp\FilamentLibrary\Forms\Components\Concerns;

use Closure;
use Tapp\FilamentLibrary\Rules\UploadedLibraryFile;
use Tapp\FilamentLibrary\Support\LibraryUploads;

trait EnforcesMediaLibraryUploadLimit
{
    protected bool $mediaLibraryUploadLimitEnforced = false;

    public function maxSize(int | Closure | null $size): static
    {
        $this->enforceMediaLibraryUploadLimit();

        return $this;
    }

    protected function enforceMediaLibraryUploadLimit(): void
    {
        $this->maxSize = fn (): int => LibraryUploads::maxFileSizeKilobytes();

        if ($this->mediaLibraryUploadLimitEnforced) {
            return;
        }

        $this->mediaLibraryUploadLimitEnforced = true;

        $this->rule(new UploadedLibraryFile);
    }
}
