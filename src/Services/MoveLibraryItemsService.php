<?php

namespace Tapp\FilamentLibrary\Services;

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Models\LibraryItem;
use Tapp\FilamentLibrary\Support\LibraryFolderBreadcrumbPath;

class MoveLibraryItemsService
{
    public const ROOT_DESTINATION = 'root';

    public const CONFIRMATION_MESSAGE = 'Access inherited from the destination folder will apply to the moved item and its contents.';

    /**
     * @param  list<int>  $itemIds
     */
    public function move(array $itemIds, int | string | null $destinationId): void
    {
        $this->assertLibraryAdmin();

        $destinationId = $this->normalizeDestinationId($destinationId);
        $itemIds = array_values(array_unique(array_map(intval(...), $itemIds)));

        if ($itemIds === []) {
            throw new CannotMoveLibraryItemsException('No items were selected to move.');
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $movedItems = [];

        $modelClass::query()->getConnection()->transaction(function () use ($modelClass, $itemIds, $destinationId, &$movedItems): void {
            $this->assertLibraryAdmin();

            /** @var Collection<int, LibraryItem> $items */
            $items = $modelClass::query()
                ->withTrashed()
                ->whereIn('id', $itemIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($items->count() !== count($itemIds)) {
                throw new CannotMoveLibraryItemsException('One or more items could not be found.');
            }

            $destination = $this->lockDestination($destinationId);
            $this->assertDestinationFound($destinationId, $destination);

            foreach ($items as $item) {
                $this->assertCanMoveItem($item, $destination);
            }

            $itemsToMove = $this->topLevelItems($items);

            foreach ($itemsToMove as $item) {
                if ($this->moveItem($item, $destination)) {
                    $movedItems[] = $item;
                }
            }
        });

        foreach ($movedItems as $movedItem) {
            LibraryFolderBreadcrumbPath::forgetForItemAndDescendantFolders($movedItem);
        }
    }

    /**
     * @param  list<int>  $itemIds
     */
    public function assertCanMove(array $itemIds, int | string | null $destinationId): void
    {
        $this->assertLibraryAdmin();

        $destinationId = $this->normalizeDestinationId($destinationId);
        $itemIds = array_values(array_unique(array_map(intval(...), $itemIds)));

        if ($itemIds === []) {
            throw new CannotMoveLibraryItemsException('No items were selected to move.');
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();

        /** @var Collection<int, LibraryItem> $items */
        $items = $modelClass::query()
            ->withTrashed()
            ->whereIn('id', $itemIds)
            ->get()
            ->keyBy('id');

        if ($items->count() !== count($itemIds)) {
            throw new CannotMoveLibraryItemsException('One or more items could not be found.');
        }

        $destination = $destinationId === null
            ? null
            : $modelClass::query()->withTrashed()->find($destinationId);

        $this->assertDestinationFound($destinationId, $destination);

        foreach ($items as $item) {
            $this->assertCanMoveItem($item, $destination);
        }
    }

    /**
     * @param  list<int>  $movingItemIds
     * @return array<string, string>
     */
    public function destinationOptions(array $movingItemIds = []): array
    {
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $excludedIds = $this->excludedDestinationIds($movingItemIds);

        $query = $modelClass::query()
            ->folders()
            ->orderBy('name');

        $this->constrainToCurrentTenant($query);

        $options = [
            self::ROOT_DESTINATION => 'Library root',
        ];

        /** @var Collection<int, LibraryItem> $folders */
        $folders = $query->get()->keyBy('id');

        foreach ($folders as $folder) {
            if (in_array($folder->id, $excludedIds, true)) {
                continue;
            }

            $options[(string) $folder->id] = $this->pathFromLoadedFolders($folder, $folders);
        }

        return $options;
    }

    public function isPersonalFolder(LibraryItem $item): bool
    {
        return in_array($item->id, $this->personalFolderIds(), true);
    }

    public function normalizeDestinationId(int | string | null $destinationId): ?int
    {
        if ($destinationId === null || $destinationId === '' || $destinationId === self::ROOT_DESTINATION) {
            return null;
        }

        if (is_int($destinationId) && $destinationId > 0) {
            return $destinationId;
        }

        if (is_string($destinationId) && ctype_digit($destinationId) && (int) $destinationId > 0) {
            return (int) $destinationId;
        }

        throw new CannotMoveLibraryItemsException('Items can only be moved into an existing folder or the library root.');
    }

    protected function assertLibraryAdmin(): void
    {
        if (! FilamentLibraryPlugin::isLibraryAdmin(auth()->user())) {
            throw new CannotMoveLibraryItemsException('Only library administrators can move items.');
        }
    }

    protected function lockDestination(?int $destinationId): ?LibraryItem
    {
        if ($destinationId === null) {
            return null;
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();

        /** @var LibraryItem|null $destination */
        $destination = $modelClass::query()
            ->withTrashed()
            ->lockForUpdate()
            ->find($destinationId);

        return $destination;
    }

    protected function assertDestinationFound(?int $destinationId, ?LibraryItem $destination): void
    {
        if ($destinationId !== null && $destination === null) {
            throw new CannotMoveLibraryItemsException('Items can only be moved into an existing folder or the library root.');
        }
    }

    protected function assertCanMoveItem(LibraryItem $item, ?LibraryItem $destination): void
    {
        if ($item->trashed()) {
            throw new CannotMoveLibraryItemsException('Deleted items cannot be moved.');
        }

        $this->assertSameTenant($item);

        if ($this->isPersonalFolder($item)) {
            throw new CannotMoveLibraryItemsException('A personal folder cannot be moved.');
        }

        if ($destination === null) {
            return;
        }

        if ($destination->trashed() || $destination->type !== 'folder') {
            throw new CannotMoveLibraryItemsException('Items can only be moved into an existing folder or the library root.');
        }

        $this->assertSameTenant($destination);

        if ($item->type === 'folder' && $this->isSelfOrDescendant($item, $destination)) {
            throw new CannotMoveLibraryItemsException('A folder cannot be moved into itself or one of its descendants.');
        }
    }

    protected function assertSameTenant(LibraryItem $item): void
    {
        if (! config('filament-library.tenancy.enabled')) {
            return;
        }

        $tenant = Filament::getTenant();

        if (! $tenant) {
            throw new CannotMoveLibraryItemsException('Items can only be moved within the current tenant.');
        }

        $column = $item::getTenantColumnName();
        $itemTenantId = $item->getAttribute($column);
        $currentTenantId = $tenant->getKey();

        if ((string) $itemTenantId !== (string) $currentTenantId) {
            throw new CannotMoveLibraryItemsException('Items can only be moved within the current tenant.');
        }
    }

    /**
     * @param  Collection<int, LibraryItem>  $items
     * @return Collection<int, LibraryItem>
     */
    protected function topLevelItems(Collection $items): Collection
    {
        $selectedIds = $items->keys()->all();
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();

        return $items->filter(function (LibraryItem $item) use ($selectedIds, $modelClass): bool {
            $parentId = $item->parent_id;

            while ($parentId) {
                if (in_array($parentId, $selectedIds, true)) {
                    return false;
                }

                $parentId = $modelClass::query()
                    ->withTrashed()
                    ->whereKey($parentId)
                    ->value('parent_id');
            }

            return true;
        })->values();
    }

    protected function moveItem(LibraryItem $item, ?LibraryItem $destination): bool
    {
        $destinationId = $destination?->id;

        if ((int) $item->parent_id === (int) $destinationId || ($item->parent_id === null && $destinationId === null)) {
            return false;
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();

        $slugTaken = $modelClass::query()
            ->withTrashed()
            ->where('slug', $item->slug)
            ->where('parent_id', $destinationId)
            ->where('id', '!=', $item->id)
            ->exists();

        $item->parent_id = $destinationId;

        if ($slugTaken) {
            $item->slug = $modelClass::generateUniqueSlug($item->name, $destinationId, $item->id);
        }

        $item->save();

        return true;
    }

    /**
     * @param  Collection<int, LibraryItem>  $folders
     */
    protected function pathFromLoadedFolders(LibraryItem $folder, Collection $folders): string
    {
        $names = [$folder->name];
        $parentId = $folder->parent_id;
        $guard = 0;

        while ($parentId && $guard < 1000) {
            $parent = $folders->get($parentId);

            if (! $parent instanceof LibraryItem) {
                break;
            }

            array_unshift($names, $parent->name);
            $parentId = $parent->parent_id;
            $guard++;
        }

        return implode('/', $names);
    }

    /**
     * @return list<int>
     */
    protected function personalFolderIds(): array
    {
        $request = request();
        $cacheKey = 'filament-library.personal_folder_ids';

        if ($request->attributes->has($cacheKey)) {
            /** @var list<int> $cachedIds */
            $cachedIds = $request->attributes->get($cacheKey);

            return $cachedIds;
        }

        $userModel = $this->userModelClass();

        if (! class_exists($userModel)) {
            $request->attributes->set($cacheKey, []);

            return [];
        }

        /** @var list<int> $ids */
        $ids = $userModel::query()
            ->whereNotNull('personal_folder_id')
            ->pluck('personal_folder_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $request->attributes->set($cacheKey, $ids);

        return $ids;
    }

    protected function isSelfOrDescendant(LibraryItem $folder, LibraryItem $destination): bool
    {
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $current = $destination;

        while ($current) {
            if ((int) $current->id === (int) $folder->id) {
                return true;
            }

            if (! $current->parent_id) {
                return false;
            }

            $current = $modelClass::query()
                ->withTrashed()
                ->lockForUpdate()
                ->find($current->parent_id);
        }

        return false;
    }

    /**
     * @param  list<int>  $movingItemIds
     * @return list<int>
     */
    protected function excludedDestinationIds(array $movingItemIds): array
    {
        if ($movingItemIds === []) {
            return [];
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $excluded = [];

        $folders = $modelClass::query()
            ->withTrashed()
            ->whereIn('id', $movingItemIds)
            ->where('type', 'folder')
            ->get();

        foreach ($folders as $folder) {
            $excluded[] = $folder->id;
            $excluded = [...$excluded, ...$this->descendantFolderIds($folder)];
        }

        return array_values(array_unique($excluded));
    }

    /**
     * @return list<int>
     */
    protected function descendantFolderIds(LibraryItem $folder): array
    {
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $ids = [];
        $queue = [$folder->id];

        while ($queue !== []) {
            $parentId = array_shift($queue);

            $childIds = $modelClass::query()
                ->withTrashed()
                ->where('parent_id', $parentId)
                ->where('type', 'folder')
                ->pluck('id')
                ->all();

            foreach ($childIds as $childId) {
                $ids[] = (int) $childId;
                $queue[] = (int) $childId;
            }
        }

        return $ids;
    }

    /**
     * @param  Builder<LibraryItem>  $query
     */
    protected function constrainToCurrentTenant($query): void
    {
        if (! config('filament-library.tenancy.enabled')) {
            return;
        }

        $tenant = Filament::getTenant();

        if (! $tenant) {
            $query->whereRaw('1 = 0');

            return;
        }

        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $query->where($modelClass::getTenantColumnName(), $tenant->getKey());
    }

    /**
     * @return class-string<Model>
     */
    protected function userModelClass(): string
    {
        /** @var class-string<Model> $userModel */
        $userModel = config('filament-library.user_model', config('auth.providers.users.model', 'App\\Models\\User'));

        return $userModel;
    }
}
