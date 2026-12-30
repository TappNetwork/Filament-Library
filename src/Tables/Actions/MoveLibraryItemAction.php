<?php

namespace Tapp\FilamentLibrary\Tables\Actions;

use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Models\LibraryItem;
use Tapp\FilamentLibrary\Services\CannotMoveLibraryItemsException;
use Tapp\FilamentLibrary\Services\MoveLibraryItemsService;

class MoveLibraryItemAction extends Action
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
            ->visible(function (LibraryItem $record): bool {
                $user = auth()->user();

                if (! $user || ! FilamentLibraryPlugin::isLibraryAdmin($user)) {
                    return false;
                }

                if ($record->trashed()) {
                    return false;
                }

                return ! app(MoveLibraryItemsService::class)->isPersonalFolder($record);
            })
            ->authorize(fn (): bool => FilamentLibraryPlugin::isLibraryAdmin(auth()->user()))
            ->schema([
                Select::make('destination_id')
                    ->label('Destination')
                    ->searchable()
                    ->required()
                    ->options(function (LibraryItem $record): array {
                        return app(MoveLibraryItemsService::class)->destinationOptions([$record->id]);
                    }),
            ])
            ->modalHeading('Move item')
            ->modalDescription(MoveLibraryItemsService::CONFIRMATION_MESSAGE)
            ->modalSubmitActionLabel('Move')
            ->requiresConfirmation()
            ->action(function (LibraryItem $record, array $data): void {
                if (! FilamentLibraryPlugin::isLibraryAdmin(auth()->user())) {
                    Notification::make()
                        ->title('Unable to move item')
                        ->body('Only library administrators can move items.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    app(MoveLibraryItemsService::class)->move([$record->id], $data['destination_id'] ?? null);

                    Notification::make()
                        ->title('Item moved')
                        ->success()
                        ->send();
                } catch (CannotMoveLibraryItemsException $exception) {
                    Notification::make()
                        ->title('Unable to move item')
                        ->body($exception->getMessage())
                        ->danger()
                        ->send();
                }
            });
    }
}
