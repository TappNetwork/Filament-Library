<?php

declare(strict_types=1);

namespace Tapp\FilamentLibrary\Support;

use Filament\Facades\Filament;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Models\LibraryItem;

final class LibraryFolderBreadcrumbPath
{
    /**
     * @return list<array{id: int, name: string}>
     */
    public static function ancestorsForParentId(?int $parentId): array
    {
        if ($parentId === null) {
            return [];
        }

        $cacheKey = self::cacheKey($parentId);
        $cacheTtl = (int) config('filament-library.cache.breadcrumbs_ttl_seconds', 300);

        /** @var list<array{id: int, name: string}> $path */
        $path = cache()->remember($cacheKey, $cacheTtl, function () use ($parentId): array {
            return self::buildPath($parentId);
        });

        return $path;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    public static function ancestorsForFolder(LibraryItem $folder): array
    {
        $folderId = $folder->getKey();

        if (! is_int($folderId)) {
            return self::buildPathFromFolder($folder);
        }

        $cacheKey = self::cacheKey($folderId);
        $cacheTtl = (int) config('filament-library.cache.breadcrumbs_ttl_seconds', 300);

        /** @var list<array{id: int, name: string}> $path */
        $path = cache()->remember($cacheKey, $cacheTtl, function () use ($folder): array {
            return self::buildPathFromFolder($folder);
        });

        return $path;
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private static function buildPath(int $parentId): array
    {
        /** @var class-string<LibraryItem> $modelClass */
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();

        $folder = $modelClass::query()->find($parentId);

        if ($folder === null) {
            return [];
        }

        return self::buildPathFromFolder($folder);
    }

    /**
     * @return list<array{id: int, name: string}>
     */
    private static function buildPathFromFolder(LibraryItem $folder): array
    {
        $path = [];
        $current = $folder;

        while ($current) {
            $currentId = $current->getKey();

            if (! is_int($currentId)) {
                break;
            }

            array_unshift($path, [
                'id' => $currentId,
                'name' => (string) $current->name,
            ]);

            $current = $current->parent;
        }

        return $path;
    }

    public static function forgetForItemAndDescendantFolders(LibraryItem $item): void
    {
        foreach (self::folderIdsForItemAndDescendants($item) as $folderId) {
            cache()->forget(self::cacheKey($folderId));
        }
    }

    /**
     * @return list<int>
     */
    private static function folderIdsForItemAndDescendants(LibraryItem $item): array
    {
        $itemId = $item->getKey();

        if (! is_int($itemId) && ! is_numeric($itemId)) {
            return [];
        }

        $itemId = (int) $itemId;

        $ids = [$itemId];

        if ($item->type !== 'folder') {
            return $ids;
        }

        /** @var class-string<LibraryItem> $modelClass */
        $modelClass = FilamentLibraryPlugin::libraryItemModelClass();
        $queue = [$itemId];

        while ($queue !== []) {
            $parentId = array_shift($queue);

            $childIds = $modelClass::query()
                ->withTrashed()
                ->where('parent_id', $parentId)
                ->where('type', 'folder')
                ->pluck('id')
                ->all();

            foreach ($childIds as $childId) {
                if (! is_int($childId) && ! is_numeric($childId)) {
                    continue;
                }

                $childId = (int) $childId;
                $ids[] = $childId;
                $queue[] = $childId;
            }
        }

        return $ids;
    }

    private static function cacheKey(int $folderId): string
    {
        $tenantSegment = 'global';

        if (config('filament-library.tenancy.enabled') && class_exists(Filament::class)) {
            $tenant = Filament::getTenant();

            if ($tenant !== null) {
                $tenantKey = $tenant->getKey();
                $tenantSegment = is_int($tenantKey) || is_string($tenantKey)
                    ? (string) $tenantKey
                    : 'global';
            }
        }

        return "filament-library.breadcrumbs.{$tenantSegment}.{$folderId}";
    }
}
