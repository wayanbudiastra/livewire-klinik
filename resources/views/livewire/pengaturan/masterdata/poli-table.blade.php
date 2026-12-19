<div>
    <div class="mb-4 flex flex-col sm:flex-row gap-3 justify-between">
        <div class="flex flex-wrap gap-2">
            <div class="relative">
                <span class="absolute inset-y-0 left-3 flex items-center text-gray-400 pointer-events-none">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/>
                    </svg>
                </span>
                <input wire:model.live.debounce.400ms="search" type="text"
                       placeholder="Cari kode / nama poli..."
                       class="form-input pl-9 w-56 dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"/>
            </div>

            <select wire:model.live="filterAktif"
                    class="form-select w-32 dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                <option value="">Semua</option>
                <option value="1">Aktif</option>
                <option value="0">Nonaktif</option>
            </select>
        </div>

        @can('masterdata.create')
        <div class="flex flex-wrap gap-2">
            <button wire:click="$dispatch('open-poli-create')" class="btn-primary whitespace-nowrap">
                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/>
                </svg>
                Tambah Poli
            </button>
        </div>
        @endcan
    </div>

    <div class="table-wrapper">
        <table class="table">
            <thead>
                <tr>
                    <th>Kode</th>
                    <th>Nama Poli</th>
                    <th>Status</th>
                    <th>Aksi</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($this->polis as $poli)
                <tr wire:key="p-{{ $poli->id }}">
                    <td class="font-mono text-xs text-gray-500 dark:text-gray-400">{{ $poli->kode }}</td>
                    <td class="font-medium text-gray-900 dark:text-gray-100">{{ $poli->nama }}</td>

                    {{-- Toggle Aktif/Nonaktif --}}
                    <td>
                        @can('masterdata.edit')
                        <x-confirm-button
                            action="toggleAktif({{ $poli->id }})"
                            title="{{ $poli->is_active ? 'Nonaktifkan Poli?' : 'Aktifkan Poli?' }}"
                            text="{{ $poli->nama }}"
                            icon="{{ $poli->is_active ? 'warning' : 'question' }}"
                            confirm="{{ $poli->is_active ? 'Ya, Nonaktifkan' : 'Ya, Aktifkan' }}"
                            type="{{ $poli->is_active ? 'danger' : 'success' }}"
                            @class([
                                'inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-medium transition-colors',
                                'bg-emerald-100 text-emerald-700 hover:bg-emerald-200 dark:bg-emerald-900/40 dark:text-emerald-300' => $poli->is_active,
                                'bg-red-100 text-red-700 hover:bg-red-200 dark:bg-red-900/40 dark:text-red-300'                    => !$poli->is_active,
                            ])>
                            <span class="h-1.5 w-1.5 rounded-full {{ $poli->is_active ? 'bg-emerald-500' : 'bg-red-500' }}"></span>
                            {{ $poli->is_active ? 'Aktif' : 'Nonaktif' }}
                        </x-confirm-button>
                        @else
                        <span @class(['badge', 'badge-success' => $poli->is_active, 'badge-danger' => !$poli->is_active])>
                            {{ $poli->is_active ? 'Aktif' : 'Nonaktif' }}
                        </span>
                        @endcan
                    </td>

                    <td>
                        @can('masterdata.edit')
                        <button wire:click="$dispatch('open-poli-edit', { id: {{ $poli->id }} })"
                                class="btn-info btn-sm">Edit</button>
                        @endcan
                    </td>
                </tr>
                @empty
                <tr>
                    <td colspan="4">
                        <div class="empty-state">
                            <p class="empty-state-text">Belum ada data poli</p>
                        </div>
                    </td>
                </tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div class="mt-4">{{ $this->polis->links() }}</div>
</div>
