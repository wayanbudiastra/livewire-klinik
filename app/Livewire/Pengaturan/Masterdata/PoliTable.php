<?php

namespace App\Livewire\Pengaturan\Masterdata;

use App\Models\Poli;
use App\Services\MasterdataService;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class PoliTable extends Component
{
    use WithPagination;

    #[Url(as: 'q')]
    public string $search      = '';

    #[Url]
    public string $filterAktif = '';   // '' | '1' | '0'

    public function updatingSearch(): void      { $this->resetPage(); }
    public function updatingFilterAktif(): void { $this->resetPage(); }

    #[Computed]
    public function polis()
    {
        return Poli::query()
            ->when($this->search, fn ($q, $s) =>
                $q->where('nama', 'like', "%{$s}%")
                  ->orWhere('kode', 'like', "%{$s}%"))
            ->when($this->filterAktif !== '',
                fn ($q) => $q->where('is_active', $this->filterAktif === '1'))
            ->orderBy('nama')
            ->paginate(10);
    }

    public function toggleAktif(int $id, MasterdataService $service): void
    {
        $this->authorize('masterdata.edit');
        $service->toggleAktifPoli($id);
        unset($this->polis);
        $this->dispatch('notify', type: 'success', message: 'Status aktif poli diupdate.');
    }

    #[On('poli-saved')]
    public function refresh(): void
    {
        unset($this->polis);
    }

    public function render()
    {
        return view('livewire.pengaturan.masterdata.poli-table');
    }
}
