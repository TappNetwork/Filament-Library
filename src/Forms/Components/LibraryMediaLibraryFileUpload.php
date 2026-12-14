<?php

namespace Tapp\FilamentLibrary\Forms\Components;

use Filament\Forms\Components\SpatieMediaLibraryFileUpload;
use Tapp\FilamentLibrary\Forms\Components\Concerns\EnforcesMediaLibraryUploadLimit;

class LibraryMediaLibraryFileUpload extends SpatieMediaLibraryFileUpload
{
    use EnforcesMediaLibraryUploadLimit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enforceMediaLibraryUploadLimit();
    }
}
