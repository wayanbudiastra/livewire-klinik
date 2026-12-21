<?php

namespace App\Livewire\Farmasi;

use App\Models\Barang;
use App\Models\Hl7Unit;
use App\Models\ItemKfaMapping;
use App\Models\KfaFormHl7Map;
use App\Services\Farmasi\KfaMappingService;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Livewire\Attributes\Computed;
use Livewire\Component;

/**
 * Form mapping KFA satu barang. Input manual sampai sinkronisasi API KFA dibuat.
 */
class KfaMappingForm extends Component
{
    public int $barangId;

    public string $kfaPoa = '';

    public string $kfaPov = '';

    public string $kfaBza = '';

    public string $kfaPoak = '';

    public string $kfaDisplay = '';

    public string $dosageFormName = '';

    public string $routeName = '';

    public ?int $hl7UnitId = null;

    public string $infocomCode = '';

    public bool $notApplicable = false;

    public string $status = ItemKfaMapping::STATUS_UNMAPPED;

    public function mount(int $barangId): void
    {
        $this->authorize('obat.view');
        $this->barangId = $barangId;

        $mapping = ItemKfaMapping::where('barang_id', $barangId)->first();
        if ($mapping) {
            $this->kfaPoa = (string) $mapping->kfa_poa;
            $this->kfaPov = (string) $mapping->kfa_pov;
            $this->kfaBza = (string) $mapping->kfa_bza;
            $this->kfaPoak = (string) $mapping->kfa_poak;
            $this->kfaDisplay = (string) $mapping->kfa_display;
            $this->dosageFormName = (string) $mapping->dosage_form_name;
            $this->routeName = (string) $mapping->route_name;
            $this->hl7UnitId = $mapping->hl7_unit_id;
            $this->infocomCode = (string) $mapping->infocom_code;
            $this->notApplicable = $mapping->status === ItemKfaMapping::STATUS_NOT_APPLICABLE;
            $this->status = $mapping->status;
        }
    }

    #[Computed]
    public function barang(): Barang
    {
        return Barang::findOrFail($this->barangId);
    }

    #[Computed]
    public function bentukSediaan(): Collection
    {
        return KfaFormHl7Map::orderBy('dosage_form_name')->get(['dosage_form_name']);
    }

    #[Computed]
    public function satuanHl7(): Collection
    {
        return Hl7Unit::where('is_active', true)->orderBy('code')->get(['id', 'code', 'display']);
    }

    public function simpan(KfaMappingService $service): void
    {
        $this->authorize('obat.edit');

        try {
            $mapping = $service->simpan($this->barang, [
                'kfa_bza' => $this->kfaBza,
                'kfa_pov' => $this->kfaPov,
                'kfa_poa' => $this->kfaPoa,
                'kfa_poak' => $this->kfaPoak,
                'kfa_display' => $this->kfaDisplay,
                'dosage_form_name' => $this->dosageFormName,
                'route_name' => $this->routeName,
                'hl7_unit_id' => $this->hl7UnitId,
                'infocom_code' => $this->infocomCode,
                'not_applicable' => $this->notApplicable,
            ], auth()->user());
        } catch (InvalidArgumentException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());

            return;
        }

        $this->status = $mapping->status;
        $this->dispatch('notify', type: 'success', message: 'Mapping KFA disimpan. Status: '.str_replace('_', ' ', $mapping->status).'.');
    }

    public function render()
    {
        return view('livewire.farmasi.kfa-mapping-form');
    }
}
