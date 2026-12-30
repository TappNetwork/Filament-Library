<?php

namespace Tapp\FilamentLibrary\Tests;

use Filament\Panel;
use Filament\PanelProvider;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Resources\LibraryItemResource;

class TestPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->plugin(FilamentLibraryPlugin::make())
            ->resources([
                LibraryItemResource::class,
            ]);
    }
}
