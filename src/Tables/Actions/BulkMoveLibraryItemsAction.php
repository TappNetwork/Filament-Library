<?php

namespace Tapp\FilamentLibrary\Tables\Actions;

use Filament\Actions\BulkAction;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Collection;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Services\CannotMoveLibraryItemsException;
use Tapp\FilamentLibrary\Services\MoveLibraryItemsService;

class BulkMoveLibraryItemsAction extends BulkAction
{
    public static function getDefaultName(): ?string
    {
        return 'move';
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->label('Move to…')
            ->icon('heroicon-o-folder-arrow-down')
            ->color('gray')
            ->visible(fn (): bool => auth()->user() && FilamentLibraryPlugin::isLibraryAdmin(auth()->user()))
            ->authorize(fn (): bool => FilamentLibraryPlugin::isLibraryAdmin(auth()->user()))
            ->schema([
                Select::make('destination_id')
                    ->label('Destination')
                    ->searchable()
                    ->required()
                    ->options(function (Collection $records): array {
                        return app(MoveLibraryItemsService::class)->destinationOptions(
                            $records->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                        );
                    }),
            ])
            ->modalHeading('Move items')
            ->modalDescription(MoveLibraryItemsService::CONFIRMATION_MESSAGE)
            ->modalSubmitActionLabel('Move')
            ->requiresConfirmation()
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records, array $data): void {
                if (! FilamentLibraryPlugin::isLibraryAdmin(auth()->user())) {
                    Notification::make()
                        ->title('Unable to move items')
                        ->body('Only library administrators can move items.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    app(MoveLibraryItemsService::class)->move(
                        $records->pluck('id')->map(fn ($id): int => (int) $id)->all(),
                        $data['destination_id'] ?? null,
                    );

                    Notification::make()
                        ->title('Items moved')
                        ->success()
                        ->send();
                } catch (CannotMoveLibraryItemsException $exception) {
                    Notification::make()
                        ->title('Unable to move items')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }
}
