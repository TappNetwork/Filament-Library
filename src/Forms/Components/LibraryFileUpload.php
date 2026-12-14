<?php

namespace Tapp\FilamentLibrary\Forms\Components;

use Filament\Forms\Components\FileUpload;
use Tapp\FilamentLibrary\Forms\Components\Concerns\EnforcesMediaLibraryUploadLimit;

class LibraryFileUpload extends FileUpload
{
    use EnforcesMediaLibraryUploadLimit;

    protected function setUp(): void
    {
        parent::setUp();

        $this->enforceMediaLibraryUploadLimit();
    }
}
