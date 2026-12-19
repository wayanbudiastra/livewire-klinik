<?php

namespace App\Livewire\Pengaturan\Masterdata;

use App\Models\Poli;
use App\Services\MasterdataService;
use Illuminate\Validation\Rule;
use Livewire\Component;

class PoliForm extends Component
{
    public bool   $showModal = false;
    public ?int   $poliId    = null;
    public bool   $isEdit    = false;

    public string $kode = '';
    public string $nama = '';

    public function getRules(): array
    {
        $uniqueKode = Rule::unique('poli', 'kode');
        if ($this->isEdit) {
            $uniqueKode = $uniqueKode->ignore($this->poliId);
        }

        return [
            'kode' => ['required', 'string', 'max:20', $uniqueKode],
            'nama' => ['required', 'string', 'min:3', 'max:100'],
        ];
    }

    public function openCreate(): void
    {
        $this->authorize('masterdata.create');
        $this->reset(['poliId', 'kode', 'nama']);
        $this->isEdit    = false;
        $this->showModal = true;
        $this->resetValidation();
    }

    public function openEdit(int $id): void
    {
        $this->authorize('masterdata.edit');
        $poli = Poli::findOrFail($id);
        $this->poliId    = $id;
        $this->kode      = $poli->kode;
        $this->nama      = $poli->nama;
        $this->isEdit    = true;
        $this->showModal = true;
        $this->resetValidation();
    }

    public function save(MasterdataService $service): void
    {
        $this->authorize($this->isEdit ? 'masterdata.edit' : 'masterdata.create');

        // Normalisasi DULU sebelum validasi unique, supaya "a001" dan
        // "A001" dianggap kode yang sama (kode selalu disimpan kapital).
        $this->kode = strtoupper(trim($this->kode));
        $this->nama = trim($this->nama);

        $this->validate($this->getRules());

        $data = ['kode' => $this->kode, 'nama' => $this->nama];

        if ($this->isEdit) {
            $service->updatePoli($this->poliId, $data);
        } else {
            $service->createPoli($data + ['is_active' => true]);
        }

        $this->showModal = false;
        $this->dispatch('poli-saved');
        $this->dispatch('notify', type: 'success',
            message: $this->isEdit ? 'Poli diupdate.' : 'Poli ditambahkan.');
    }

    public function render()
    {
        return view('livewire.pengaturan.masterdata.poli-form');
    }
}
