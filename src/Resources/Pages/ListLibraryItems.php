<?php

namespace Tapp\FilamentLibrary\Resources\Pages;

use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Models\LibraryItem;
use Tapp\FilamentLibrary\Resources\LibraryItemResource;
use Tapp\FilamentLibrary\Services\CannotMoveLibraryItemsException;
use Tapp\FilamentLibrary\Services\MoveLibraryItemsService;
use Tapp\FilamentLibrary\Support\LibraryFolderBreadcrumbPath;
use Tapp\FilamentLibrary\Support\LibraryUploads;

class ListLibraryItems extends ListRecords
{
    protected static string $resource = LibraryItemResource::class;

    public ?int $parentId = null;

    public ?LibraryItem $parentFolder = null;

    public function mount(): void
    {
        parent::mount();

        $this->parentId = request()->get('parent');

        if ($this->parentId) {
            $this->parentFolder = FilamentLibraryPlugin::libraryItemModelClass()::find($this->parentId);
        }

    }

    protected function getHeaderActions(): array
    {
        $actions = [];

        // Add "Up One Level" action if we're in a subfolder
        if ($this->parentId && $this->parentFolder) {
            $actions[] = Action::make('up_one_level')
                ->label('Up One Level')
                ->icon('heroicon-o-arrow-up')
                ->url(
                    fn (): string => $this->parentFolder->parent_id
                        ? static::getResource()::getUrl('index', ['parent' => $this->parentFolder->parent_id])
                        : static::getResource()::getUrl('index')
                )
                ->color('gray');

            // Add "Edit" action for the current folder
            $actions[] = Action::make('edit_folder')
                ->label('Edit')
                ->icon('heroicon-o-pencil')
                ->color('gray')
                ->visible(function () {
                    $user = auth()->user();
                    if (! $user || ! $this->parentFolder) {
                        return false;
                    }

                    return $this->parentFolder->hasPermission($user, 'edit');
                })
                ->url(
                    fn (): string => static::getResource()::getUrl('edit', ['record' => $this->parentFolder])
                );
        }

        // Add "+ New" dropdown action group
        $actions[] = ActionGroup::make([
            Action::make('create_folder')
                ->label('Create Folder')
                ->icon('heroicon-o-folder-plus')
                ->visible(function () {
                    $user = auth()->user();
                    if (! $user) {
                        return false;
                    }

                    // If we're in a folder, check if user has upload permission
                    if ($this->parentId && $this->parentFolder) {
                        return $this->parentFolder->hasPermission($user, 'upload');
                    }

                    // At root level, only allow admins
                    return FilamentLibraryPlugin::isLibraryAdmin($user);
                })
                ->schema([
                    TextInput::make('name')
                        ->label('Folder Name')
                        ->required()
                        ->maxLength(255)
                        ->placeholder('Enter folder name'),
                ])
                ->action(function (array $data): void {
                    FilamentLibraryPlugin::libraryItemModelClass()::create([
                        'name' => $data['name'],
                        'type' => 'folder',
                        'parent_id' => $this->parentId,
                        'created_by' => auth()->user()?->id,
                        'updated_by' => auth()->user()?->id,
                    ]);

                    $this->redirect(static::getResource()::getUrl('index', $this->parentId ? ['parent' => $this->parentId] : []));
                }),
            Action::make('upload_file')
                ->label('Upload File')
                ->icon('heroicon-o-document-plus')
                ->visible(function () {
                    $user = auth()->user();
                    if (! $user) {
                        return false;
                    }

                    // If we're in a folder, check if user has upload permission
                    if ($this->parentId && $this->parentFolder) {
                        return $this->parentFolder->hasPermission($user, 'upload');
                    }

                    // At root level, only allow admins
                    return FilamentLibraryPlugin::isLibraryAdmin($user);
                })
                ->schema([
                    LibraryUploads::fileUploadField(),
                ])
                ->action(function (array $data, Schema $schema): void {
                    $filePath = $data['file'];
                    $fileName = basename($filePath);

                    LibraryUploads::createLibraryFile([
                        'name' => $fileName,
                        'type' => 'file',
                        'parent_id' => $this->parentId,
                        'created_by' => auth()->user()?->id,
                        'updated_by' => auth()->user()?->id,
                    ], $filePath, errorKey: LibraryUploads::errorKeyFor($schema));

                    $this->redirect(static::getResource()::getUrl('index', $this->parentId ? ['parent' => $this->parentId] : []));
                }),
            Action::make('create_link')
                ->label('Add Link')
                ->icon('heroicon-o-link')
                ->visible(function () {
                    $user = auth()->user();
                    if (! $user) {
                        return false;
                    }

                    // If we're in a folder, check if user has upload permission
                    if ($this->parentId && $this->parentFolder) {
                        return $this->parentFolder->hasPermission($user, 'upload');
                    }

                    // At root level, only allow admins
                    return FilamentLibraryPlugin::isLibraryAdmin($user);
                })
                ->schema([
                    TextInput::make('name')
                        ->label('Link Name')
                        ->required()
                        ->maxLength(255)
                        ->placeholder('Enter link name'),
                    TextInput::make('external_url')
                        ->label('URL')
                        ->required()
                        ->url()
                        ->placeholder('https://example.com'),
                    Textarea::make('link_description')
                        ->label('Description')
                        ->rows(3)
                        ->placeholder('Optional description'),
                ])
                ->action(function (array $data): void {
                    FilamentLibraryPlugin::libraryItemModelClass()::create([
                        'name' => $data['name'],
                        'type' => 'link',
                        'external_url' => $data['external_url'],
                        'link_description' => $data['link_description'] ?? null,
                        'parent_id' => $this->parentId,
                        'created_by' => auth()->user()?->id,
                        'updated_by' => auth()->user()?->id,
                    ]);

                    $this->redirect(static::getResource()::getUrl('index', $this->parentId ? ['parent' => $this->parentId] : []));
                }),
        ])
            ->label('New')
            ->icon('heroicon-o-plus')
            ->color('primary')
            ->button()
            ->visible(function () {
                // Show the action group if we're in a subfolder (always allow)
                // Or if we're at root level and user is admin
                if ($this->parentId !== null) {
                    return true; // Always allow in subfolders
                }

                // At root level, only allow admins
                return FilamentLibraryPlugin::isLibraryAdmin(auth()->user());
            });

        return $actions;
    }

    public function dropLibraryItem(int $itemId, int | string | null $destinationId = null): void
    {
        if (! FilamentLibraryPlugin::isLibraryAdmin(auth()->user())) {
            Notification::make()
                ->title('Unable to move item')
                ->body('Only library administrators can move items.')
                ->danger()
                ->send();

            return;
        }

        $service = app(MoveLibraryItemsService::class);

        try {
            $service->assertCanMove([$itemId], $destinationId);
        } catch (CannotMoveLibraryItemsException $exception) {
            Notification::make()
                ->title('Unable to move item')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return;
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $item = $modelClass::query()->find($itemId);
        $normalizedDestinationId = $service->normalizeDestinationId($destinationId);

        if ($item && (($item->parent_id === null && $normalizedDestinationId === null) || (int) $item->parent_id === (int) $normalizedDestinationId)) {
            return;
        }

        $this->mountAction('confirmDroppedMove', [
            'itemId' => $itemId,
            'destinationId' => $normalizedDestinationId,
        ]);
    }

    public function confirmDroppedMoveAction(): Action
    {
        return Action::make('confirmDroppedMove')
            ->requiresConfirmation()
            ->modalHeading('Move item')
            ->modalDescription(MoveLibraryItemsService::CONFIRMATION_MESSAGE)
            ->modalSubmitActionLabel('Move')
            ->authorize(fn (): bool => FilamentLibraryPlugin::isLibraryAdmin(auth()->user()))
            ->action(function (array $arguments): void {
                if (! FilamentLibraryPlugin::isLibraryAdmin(auth()->user())) {
                    Notification::make()
                        ->title('Unable to move item')
                        ->body('Only library administrators can move items.')
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    app(MoveLibraryItemsService::class)->move(
                        [(int) ($arguments['itemId'] ?? 0)],
                        $arguments['destinationId'] ?? null,
                    );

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

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        if ($this->parentId) {
            $query->where('parent_id', $this->parentId);
        } else {
            $user = auth()->user();
            $showSharedInLibrary = (bool) config('filament-library.sharing.show_nested_shared_in_library', false);

            $query->where(function (Builder $visibility) use ($user, $showSharedInLibrary): void {
                $visibility->where(function (Builder $root) use ($user, $showSharedInLibrary): void {
                    $root->whereNull('parent_id')
                        ->where(function (Builder $access) use ($user, $showSharedInLibrary): void {
                            $access->where('general_access', 'anyone_can_view');

                            if ($user && FilamentLibraryPlugin::isLibraryAdmin($user)) {
                                $access->orWhereIn('general_access', ['private', 'inherit']);
                            }

                            if ($user) {
                                $access->orWhere('created_by', $user->id);

                                if ($showSharedInLibrary) {
                                    $access->orWhereHas('permissions', function (Builder $permissions) use ($user): void {
                                        $permissions->where('user_id', $user->id);
                                    });
                                }
                            }
                        });
                });

                if ($user && $showSharedInLibrary) {
                    $visibility->orWhere(function (Builder $sharedNested) use ($user): void {
                        $sharedNested->whereNotNull('parent_id')
                            ->whereHas('permissions', function (Builder $permissions) use ($user): void {
                                $permissions->where('user_id', $user->id);
                            });
                    });
                }
            })->where('name', 'not like', "%'s Personal Folder");
        }

        return $query;
    }

    public function getTitle(): string
    {
        if ($this->parentFolder && isset($this->parentFolder->name)) {
            return $this->parentFolder->name;
        }

        return 'Library';
    }

    public function getSubheading(): ?string
    {
        if ($this->parentFolder && isset($this->parentFolder->link_description) && $this->parentFolder->link_description) {
            return $this->parentFolder->link_description;
        }

        if (! $this->parentId) {
            return 'Publicly accessible files and folders';
        }

        return null;
    }

    public function getBreadcrumbs(): array
    {
        $breadcrumbs = [
            static::getResource()::getUrl() => 'Library',
        ];

        if ($this->parentFolder) {
            $baseUrl = static::getResource()::getUrl('index');

            foreach (LibraryFolderBreadcrumbPath::ancestorsForFolder($this->parentFolder) as $folder) {
                $breadcrumbs[$baseUrl . '?parent=' . $folder['id']] = $folder['name'];
            }
        }

        return $breadcrumbs;
    }
}
