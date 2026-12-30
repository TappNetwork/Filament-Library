@php
    $isLibraryAdmin = auth()->user() && \Tapp\FilamentLibrary\FilamentLibraryPlugin::isLibraryAdmin(auth()->user());
    $canDropToLibraryRoot = $canDropToLibraryRoot ?? false;
@endphp

@if ($isLibraryAdmin)
    @if ($canDropToLibraryRoot)
        <div
            class="library-move-root-target"
            data-library-drop-root="true"
            style="margin-bottom: 0.75rem; padding: 0.75rem 1rem; border: 1px dashed #9ca3af; border-radius: 0.5rem; color: #4b5563;"
        >
            Drop here to move to the library root
        </div>
    @endif

    <script>
        (function () {
            if (window.filamentLibraryMoveDragDropBound) {
                return;
            }

            window.filamentLibraryMoveDragDropBound = true;

            const itemType = 'application/x-filament-library-item';
            let draggedItemId = null;

            const isFileDrop = (event) => {
                const types = Array.from(event.dataTransfer?.types || []);

                return types.includes('Files') && ! types.includes(itemType);
            };

            const enableRows = () => {
                document.querySelectorAll('.library-move-item').forEach((row) => {
                    row.setAttribute('draggable', 'true');
                });

                document.querySelectorAll('.fi-breadcrumbs a, .fi-breadcrumbs-item a').forEach((link) => {
                    const href = link.getAttribute('href') || '';

                    if (href.includes('parent=')) {
                        const parentId = new URL(href, window.location.origin).searchParams.get('parent');

                        if (parentId) {
                            link.setAttribute('data-library-drop-folder', parentId);
                        }

                        return;
                    }

                    link.setAttribute('data-library-drop-root', 'true');
                });
            };

            const dropDestination = (target) => {
                const folder = target.closest('[data-library-drop-folder]');

                if (folder) {
                    return folder.getAttribute('data-library-drop-folder');
                }

                if (target.closest('[data-library-drop-root]')) {
                    return 'root';
                }

                const folderRow = target.closest('.library-move-folder');

                if (! folderRow) {
                    return null;
                }

                const match = Array.from(folderRow.classList).find((className) => className.startsWith('library-move-folder-') && className !== 'library-move-folder');

                return match ? match.replace('library-move-folder-', '') : null;
            };

            const livewireComponent = (element) => {
                const root = element.closest('[wire\\:id]');

                if (! root || ! window.Livewire) {
                    return null;
                }

                return window.Livewire.find(root.getAttribute('wire:id'));
            };

            document.addEventListener('dragstart', (event) => {
                if (isFileDrop(event)) {
                    return;
                }

                const row = event.target.closest('.library-move-item');

                if (! row) {
                    return;
                }

                const match = Array.from(row.classList).find((className) => className.startsWith('library-move-item-'));

                if (! match) {
                    return;
                }

                draggedItemId = match.replace('library-move-item-', '');
                event.dataTransfer.setData(itemType, draggedItemId);
                event.dataTransfer.effectAllowed = 'move';
            });

            document.addEventListener('dragend', () => {
                draggedItemId = null;
                document.querySelectorAll('.library-move-drop-hover').forEach((element) => {
                    element.classList.remove('library-move-drop-hover');
                });
            });

            document.addEventListener('dragover', (event) => {
                if (isFileDrop(event) || ! draggedItemId) {
                    return;
                }

                if (dropDestination(event.target) === null) {
                    return;
                }

                event.preventDefault();
                event.dataTransfer.dropEffect = 'move';
            });

            document.addEventListener('drop', (event) => {
                if (isFileDrop(event)) {
                    return;
                }

                const destinationId = dropDestination(event.target);
                const itemId = event.dataTransfer.getData(itemType) || draggedItemId;

                if (! itemId || destinationId === null) {
                    return;
                }

                event.preventDefault();

                const component = livewireComponent(event.target);

                if (component) {
                    component.call('dropLibraryItem', Number(itemId), destinationId === 'root' ? null : Number(destinationId));
                }
            });

            document.addEventListener('livewire:navigated', enableRows);
            document.addEventListener('livewire:init', enableRows);
            document.addEventListener('DOMContentLoaded', enableRows);
            enableRows();

            if (window.Livewire) {
                window.Livewire.hook('morph.updated', enableRows);
            }
        })();
    </script>
@endif
