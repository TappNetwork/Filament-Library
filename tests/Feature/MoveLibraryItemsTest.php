<?php

use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tapp\FilamentLibrary\FilamentLibraryPlugin;
use Tapp\FilamentLibrary\Models\LibraryItem;
use Tapp\FilamentLibrary\Models\LibraryItemTag;
use Tapp\FilamentLibrary\Resources\Pages\CreatedByMe;
use Tapp\FilamentLibrary\Resources\Pages\ListLibraryItems;
use Tapp\FilamentLibrary\Services\CannotMoveLibraryItemsException;
use Tapp\FilamentLibrary\Services\MoveLibraryItemsService;
use Tapp\FilamentLibrary\Support\LibraryFolderBreadcrumbPath;
use Tapp\FilamentLibrary\Traits\LibraryUser;

beforeEach(function (): void {
    Storage::fake('public');

    if (! Schema::hasTable('media')) {
        Schema::create('media', function (Blueprint $table): void {
            $table->id();
            $table->morphs('model');
            $table->uuid()->nullable()->unique();
            $table->string('collection_name');
            $table->string('name');
            $table->string('file_name');
            $table->string('mime_type')->nullable();
            $table->string('disk');
            $table->string('conversions_disk')->nullable();
            $table->unsignedBigInteger('size');
            $table->json('manipulations');
            $table->json('custom_properties');
            $table->json('generated_conversions');
            $table->json('responsive_images');
            $table->unsignedInteger('order_column')->nullable()->index();
            $table->nullableTimestamps();
        });
    }
});

afterEach(function (): void {
    FilamentLibraryPlugin::setLibraryAdminCallback(null);
    Auth::logout();
    Filament::setTenant(null);
    config()->set('filament-library.tenancy.enabled', false);
});

test('an admin can move a folder with nested folders and resources', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $nested = moveLibraryFolder($admin, 'Nested folder', $source->id);
    $file = moveLibraryFile($admin, 'Nested file', $nested->id);
    $link = moveLibraryLink($admin, 'Nested link', $nested->id);

    app(MoveLibraryItemsService::class)->move([$source->id], $destination->id);

    expect($source->fresh()->parent_id)->toBe($destination->id)
        ->and($nested->fresh()->parent_id)->toBe($source->id)
        ->and($file->fresh()->parent_id)->toBe($nested->id)
        ->and($link->fresh()->parent_id)->toBe($nested->id)
        ->and($nested->fresh()->id)->toBe($nested->id)
        ->and($file->fresh()->id)->toBe($file->id)
        ->and($link->fresh()->id)->toBe($link->id);
});

test('an admin can move a file and a link without changing stored data', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $file = moveLibraryFile($admin, 'Report file', $source->id);
    $link = moveLibraryLink($admin, 'Docs link', $source->id);

    $media = $file->addMedia(UploadedFile::fake()->create('report.pdf', 20, 'application/pdf'))
        ->toMediaCollection('files');
    $mediaId = $media->id;
    $mediaPath = $media->getPath();

    $tag = LibraryItemTag::query()->create([
        'name' => 'Reference',
        'slug' => 'reference',
    ]);
    $file->tags()->attach($tag->id);
    $file->favoritedBy()->newPivotStatement()->insert([
        'library_item_id' => $file->id,
        'user_id' => $admin->id,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $permission = $file->permissions()->create([
        'user_id' => $admin->id,
        'role' => 'owner',
    ]);
    $link->permissions()->create([
        'user_id' => $admin->id,
        'role' => 'editor',
    ]);

    $fileGeneralAccess = $file->general_access;
    $linkUrl = $link->external_url;

    app(MoveLibraryItemsService::class)->move([$file->id], $destination->id);
    app(MoveLibraryItemsService::class)->move([$link->id], $destination->id);

    $file->refresh();
    $link->refresh();
    $media->refresh();

    expect($file->parent_id)->toBe($destination->id)
        ->and($link->parent_id)->toBe($destination->id)
        ->and($file->getFirstMedia('files')?->id)->toBe($mediaId)
        ->and($media->getPath())->toBe($mediaPath)
        ->and(file_exists($mediaPath))->toBeTrue()
        ->and($link->external_url)->toBe($linkUrl)
        ->and($file->tags()->pluck('library_item_tags.id')->all())->toBe([$tag->id])
        ->and($file->favoritedBy()->newPivotQuery()->where('user_id', $admin->id)->exists())->toBeTrue()
        ->and($file->permissions()->whereKey($permission->id)->exists())->toBeTrue()
        ->and($file->general_access)->toBe($fileGeneralAccess)
        ->and($link->permissions()->where('role', 'editor')->exists())->toBeTrue();
});

test('an admin can move an item to the root', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $folder = moveLibraryFolder($admin, 'Source folder');
    $file = moveLibraryFile($admin, 'Root file', $folder->id);

    app(MoveLibraryItemsService::class)->move([$file->id], null);

    expect($file->fresh()->parent_id)->toBeNull();
});

test('bulk move works and a failure rolls back all items', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $first = moveLibraryFile($admin, 'First file', $source->id);
    $second = moveLibraryFile($admin, 'Second file', $source->id);
    $invalidDestination = moveLibraryFile($admin, 'Not a folder', $source->id);

    app(MoveLibraryItemsService::class)->move([$first->id, $second->id], $destination->id);

    expect($first->fresh()->parent_id)->toBe($destination->id)
        ->and($second->fresh()->parent_id)->toBe($destination->id);

    $first->refresh()->update(['parent_id' => $source->id]);
    $second->refresh()->update(['parent_id' => $source->id]);

    expect(fn () => app(MoveLibraryItemsService::class)->move([$first->id, $second->id], $invalidDestination->id))
        ->toThrow(CannotMoveLibraryItemsException::class);

    expect($first->fresh()->parent_id)->toBe($source->id)
        ->and($second->fresh()->parent_id)->toBe($source->id);
});

test('bulk move keeps a selected descendant inside its selected ancestor folder', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $folder = moveLibraryFolder($admin, 'Parent folder');
    $child = moveLibraryFolder($admin, 'Child folder', $folder->id);
    $destination = moveLibraryFolder($admin, 'Destination folder');

    app(MoveLibraryItemsService::class)->move([$folder->id, $child->id], $destination->id);

    expect($folder->fresh()->parent_id)->toBe($destination->id)
        ->and($child->fresh()->parent_id)->toBe($folder->id);
});

test('moving a folder into itself a child or a deeper descendant is rejected', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $folder = moveLibraryFolder($admin, 'Parent folder');
    $child = moveLibraryFolder($admin, 'Child folder', $folder->id);
    $grandchild = moveLibraryFolder($admin, 'Grandchild folder', $child->id);

    expect(fn () => app(MoveLibraryItemsService::class)->move([$folder->id], $folder->id))
        ->toThrow(CannotMoveLibraryItemsException::class)
        ->and(fn () => app(MoveLibraryItemsService::class)->move([$folder->id], $child->id))
        ->toThrow(CannotMoveLibraryItemsException::class)
        ->and(fn () => app(MoveLibraryItemsService::class)->move([$folder->id], $grandchild->id))
        ->toThrow(CannotMoveLibraryItemsException::class);

    expect($folder->fresh()->parent_id)->toBeNull();
});

test('moving into a file or a deleted folder is rejected', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $folder = moveLibraryFolder($admin, 'Source folder');
    $file = moveLibraryFile($admin, 'Target file', $folder->id);
    $deletedFolder = moveLibraryFolder($admin, 'Deleted folder');
    $deletedFolder->delete();
    $item = moveLibraryFile($admin, 'Movable file', $folder->id);

    expect(fn () => app(MoveLibraryItemsService::class)->move([$item->id], $file->id))
        ->toThrow(CannotMoveLibraryItemsException::class)
        ->and(fn () => app(MoveLibraryItemsService::class)->move([$item->id], $deletedFolder->id))
        ->toThrow(CannotMoveLibraryItemsException::class);

    expect($item->fresh()->parent_id)->toBe($folder->id);
});

test('an unknown or non-numeric destination id is rejected', function (int | string $destinationId): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $folder = moveLibraryFolder($admin, 'Source folder');
    $item = moveLibraryFile($admin, 'Movable file', $folder->id);

    expect(fn () => app(MoveLibraryItemsService::class)->move([$item->id], $destinationId))
        ->toThrow(CannotMoveLibraryItemsException::class);

    expect($item->fresh()->parent_id)->toBe($folder->id);
})->with([
    'missing id' => 999999,
    'zero' => 0,
    'non-numeric' => 'not-a-folder',
]);

test('an admin drag and drop request with an unknown destination is rejected', function (): void {
    $admin = moveLibraryUser('admin');
    $folder = moveLibraryFolder($admin, 'Source folder');
    $file = moveLibraryFile($admin, 'Nested file', $folder->id);

    moveLibraryActAs($admin, isAdmin: true);

    Livewire::actingAs($admin)
        ->withQueryParams(['parent' => $folder->id])
        ->test(ListLibraryItems::class)
        ->call('dropLibraryItem', $file->id, 999999)
        ->assertNotified('Unable to move item');

    expect($file->fresh()->parent_id)->toBe($folder->id);
});

test('destination options include the full folder path', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $parent = moveLibraryFolder($admin, 'Parent folder');
    $child = moveLibraryFolder($admin, 'Child folder', $parent->id);

    $options = app(MoveLibraryItemsService::class)->destinationOptions();

    expect($options[MoveLibraryItemsService::ROOT_DESTINATION])->toBe('Library root')
        ->and($options[(string) $parent->id])->toBe('Parent folder')
        ->and($options[(string) $child->id])->toBe('Parent folder/Child folder');
});

test('a slug collision including with a soft deleted item gets a unique slug', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');

    $moving = moveLibraryFile($admin, 'Shared name', $source->id);
    $existing = moveLibraryFile($admin, 'Shared name', $destination->id);
    $deleted = moveLibraryFile($admin, 'Deleted name', $destination->id);
    $deleted->delete();
    $movingDeletedCollision = moveLibraryFile($admin, 'Deleted name', $source->id);

    app(MoveLibraryItemsService::class)->move([$moving->id], $destination->id);
    app(MoveLibraryItemsService::class)->move([$movingDeletedCollision->id], $destination->id);

    expect($moving->fresh()->slug)->not->toBe($existing->slug)
        ->and($moving->fresh()->parent_id)->toBe($destination->id)
        ->and($movingDeletedCollision->fresh()->slug)->not->toBe($deleted->slug)
        ->and($movingDeletedCollision->fresh()->parent_id)->toBe($destination->id);
});

test('breadcrumbs show the new path after a move', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $originalParent = moveLibraryFolder($admin, 'Original parent');
    $destination = moveLibraryFolder($admin, 'New parent');
    $folder = moveLibraryFolder($admin, 'Moved folder', $originalParent->id);
    $child = moveLibraryFolder($admin, 'Child folder', $folder->id);

    expect(LibraryFolderBreadcrumbPath::ancestorsForFolder($child))->toBe([
        ['id' => $originalParent->id, 'name' => 'Original parent'],
        ['id' => $folder->id, 'name' => 'Moved folder'],
        ['id' => $child->id, 'name' => 'Child folder'],
    ]);

    app(MoveLibraryItemsService::class)->move([$folder->id], $destination->id);

    expect(LibraryFolderBreadcrumbPath::ancestorsForFolder($child->fresh()))->toBe([
        ['id' => $destination->id, 'name' => 'New parent'],
        ['id' => $folder->id, 'name' => 'Moved folder'],
        ['id' => $child->id, 'name' => 'Child folder'],
    ]);
});

test('a non admin user cannot see move controls or move items', function (string $role): void {
    $owner = moveLibraryUser('owner');
    $actor = moveLibraryUser($role);
    $folder = moveLibraryFolder($owner, 'Source folder');
    $destination = moveLibraryFolder($owner, 'Destination folder');
    $file = moveLibraryFile($owner, 'Owned file', $folder->id);

    if ($role === 'creator') {
        $file->update(['created_by' => $actor->id]);
    }

    if ($role === 'editor') {
        $file->permissions()->create([
            'user_id' => $actor->id,
            'role' => 'editor',
        ]);
        $folder->permissions()->create([
            'user_id' => $actor->id,
            'role' => 'editor',
        ]);
    }

    moveLibraryActAs($actor, isAdmin: false);

    Livewire::actingAs($actor)
        ->withQueryParams(['parent' => $folder->id])
        ->test(ListLibraryItems::class)
        ->assertTableActionHidden('move', $file)
        ->assertTableBulkActionHidden('move');

    expect($file->fresh()->parent_id)->toBe($folder->id);

    Livewire::actingAs($actor)
        ->withQueryParams(['parent' => $folder->id])
        ->test(ListLibraryItems::class)
        ->call('dropLibraryItem', $file->id, $destination->id)
        ->assertNotified('Unable to move item');

    expect(fn () => app(MoveLibraryItemsService::class)->move([$file->id], $destination->id))
        ->toThrow(CannotMoveLibraryItemsException::class, 'Only library administrators can move items.');

    expect($file->fresh()->parent_id)->toBe($folder->id);
})->with(['creator', 'editor', 'viewer']);

test('an admin can move an item with the row and bulk actions', function (): void {
    $admin = moveLibraryUser('admin');
    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $file = moveLibraryFile($admin, 'Action file', $source->id);
    $link = moveLibraryLink($admin, 'Action link', $source->id);

    moveLibraryActAs($admin, isAdmin: true);

    Livewire::actingAs($admin)
        ->withQueryParams(['parent' => $source->id])
        ->test(ListLibraryItems::class)
        ->assertTableActionVisible('move', $file)
        ->callTableAction('move', $file, ['destination_id' => (string) $destination->id])
        ->assertHasNoTableActionErrors();

    expect($file->fresh()->parent_id)->toBe($destination->id);

    Livewire::actingAs($admin)
        ->withQueryParams(['parent' => $source->id])
        ->test(ListLibraryItems::class)
        ->callTableBulkAction('move', [$link], ['destination_id' => (string) $destination->id])
        ->assertHasNoTableBulkActionErrors();

    expect($link->fresh()->parent_id)->toBe($destination->id);
});

test('the library root drop target is hidden on the library root page', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAs($admin, isAdmin: true);
    moveLibraryFile($admin, 'Root file');

    Livewire::actingAs($admin)
        ->test(ListLibraryItems::class)
        ->assertDontSee('Drop here to move to the library root');
});

test('the library root drop target is shown inside a folder', function (): void {
    $admin = moveLibraryUser('admin');
    $folder = moveLibraryFolder($admin, 'Source folder');
    moveLibraryFile($admin, 'Nested file', $folder->id);

    moveLibraryActAs($admin, isAdmin: true);

    Livewire::actingAs($admin)
        ->withQueryParams(['parent' => $folder->id])
        ->test(ListLibraryItems::class)
        ->assertSee('Drop here to move to the library root');
});

test('non-admins do not see the library root drop target inside a folder', function (): void {
    $admin = moveLibraryUser('admin');
    $viewer = moveLibraryUser('viewer');
    $folder = moveLibraryFolder($admin, 'Source folder');
    moveLibraryFile($admin, 'Nested file', $folder->id);

    $folder->update(['general_access' => 'anyone_can_view']);

    moveLibraryActAs($viewer, isAdmin: false);

    Livewire::actingAs($viewer)
        ->withQueryParams(['parent' => $folder->id])
        ->test(ListLibraryItems::class)
        ->assertDontSee('Drop here to move to the library root');
});

test('an admin drag and drop request asks for confirmation before moving', function (): void {
    $admin = moveLibraryUser('admin');
    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $file = moveLibraryFile($admin, 'Drag file', $source->id);

    moveLibraryActAs($admin, isAdmin: true);

    $component = Livewire::actingAs($admin)
        ->test(ListLibraryItems::class)
        ->call('dropLibraryItem', $file->id, $destination->id)
        ->assertActionMounted('confirmDroppedMove');

    expect($file->fresh()->parent_id)->toBe($source->id);

    $component->callMountedAction();

    expect($file->fresh()->parent_id)->toBe($destination->id);
});

test('when tenancy is enabled moving across tenants is rejected', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    Schema::create('teams', function (Blueprint $table): void {
        $table->id();
        $table->string('name');
        $table->timestamps();
    });

    Schema::table('library_items', function (Blueprint $table): void {
        $table->unsignedBigInteger('team_id')->nullable();
    });

    config()->set('filament-library.tenancy.enabled', true);
    config()->set('filament-library.tenancy.model', MoveLibraryTeam::class);
    config()->set('filament-library.tenancy.column', 'team_id');

    $currentTeam = MoveLibraryTeam::query()->create(['name' => 'Current team']);
    $otherTeam = MoveLibraryTeam::query()->create(['name' => 'Other team']);
    Filament::setTenant($currentTeam);

    $source = moveLibraryFolder($admin, 'Source folder');
    $destination = moveLibraryFolder($admin, 'Other tenant folder');
    $source->forceFill(['team_id' => $currentTeam->id])->save();
    $destination->forceFill(['team_id' => $otherTeam->id])->save();

    expect(fn () => app(MoveLibraryItemsService::class)->move([$source->id], $destination->id))
        ->toThrow(CannotMoveLibraryItemsException::class);

    expect($source->fresh()->parent_id)->toBeNull();
});

test('a personal root folder cannot be moved', function (): void {
    $admin = moveLibraryUser('admin');
    moveLibraryActAsAdmin($admin);

    $personalFolder = LibraryItem::ensurePersonalFolder($admin);
    $destination = moveLibraryFolder($admin, 'Destination folder');
    $nested = moveLibraryFile($admin, 'Personal file', $personalFolder->id);

    expect(fn () => app(MoveLibraryItemsService::class)->move([$personalFolder->id], $destination->id))
        ->toThrow(CannotMoveLibraryItemsException::class);

    app(MoveLibraryItemsService::class)->move([$nested->id], $destination->id);

    expect($personalFolder->fresh()->parent_id)->toBeNull()
        ->and($nested->fresh()->parent_id)->toBe($destination->id);
});

test('move actions are available on other listing pages that use the library table', function (): void {
    $admin = moveLibraryUser('admin');
    $folder = moveLibraryFolder($admin, 'Created folder');

    moveLibraryActAs($admin, isAdmin: true);

    Livewire::actingAs($admin)
        ->test(CreatedByMe::class)
        ->assertTableActionVisible('move', $folder)
        ->assertTableBulkActionVisible('move');
});

function moveLibraryActAsAdmin(MoveLibraryUser $user): void
{
    moveLibraryActAs($user, isAdmin: true);
}

function moveLibraryActAs(MoveLibraryUser $user, bool $isAdmin): void
{
    config()->set('filament-library.user_model', MoveLibraryUser::class);
    config()->set('auth.providers.users.model', MoveLibraryUser::class);
    FilamentLibraryPlugin::setLibraryAdminCallback(fn (): bool => $isAdmin);

    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Auth::login($user);
}

function moveLibraryUser(string $name): MoveLibraryUser
{
    return MoveLibraryUser::query()->create([
        'name' => ucfirst($name) . ' user',
        'email' => $name . '@example.com',
    ]);
}

function moveLibraryFolder(MoveLibraryUser $user, string $name, ?int $parentId = null): LibraryItem
{
    return LibraryItem::query()->create([
        'name' => $name,
        'type' => 'folder',
        'parent_id' => $parentId,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'general_access' => 'private',
    ]);
}

function moveLibraryFile(MoveLibraryUser $user, string $name, ?int $parentId = null): LibraryItem
{
    return LibraryItem::query()->create([
        'name' => $name,
        'type' => 'file',
        'parent_id' => $parentId,
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'general_access' => 'private',
    ]);
}

function moveLibraryLink(MoveLibraryUser $user, string $name, ?int $parentId = null): LibraryItem
{
    return LibraryItem::query()->create([
        'name' => $name,
        'type' => 'link',
        'parent_id' => $parentId,
        'external_url' => 'https://example.com/' . str($name)->slug(),
        'created_by' => $user->id,
        'updated_by' => $user->id,
        'general_access' => 'private',
    ]);
}

class MoveLibraryUser extends Authenticatable
{
    use LibraryUser;

    protected $table = 'users';

    protected $guarded = [];

    public function favoriteLibraryItems(): BelongsToMany
    {
        return $this->belongsToMany(LibraryItem::class, 'library_item_favorites', 'user_id', 'library_item_id')
            ->withTimestamps();
    }
}

class MoveLibraryTeam extends Model
{
    protected $table = 'teams';

    protected $guarded = [];
}
