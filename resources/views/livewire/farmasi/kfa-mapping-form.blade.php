<div class="card">
    <div class="card-header">
        <h3 class="card-title">Kode Lain-lain (KFA)</h3>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Obat: <strong>{{ $this->barang->nama }}</strong> ({{ $this->barang->kode }}).
            Status: <span class="font-semibold">{{ str_replace('_', ' ', $status) }}</span>.
        </p>
    </div>

    <div class="card-body space-y-4">
        <p class="text-xs text-amber-700 dark:text-amber-300 rounded-md bg-amber-50 dark:bg-amber-900/20 p-2">
            Kode diisi manual dari KFA Browser sampai sinkronisasi API KFA tersedia. Mapping dianggap lengkap jika kode KFA (POA atau POV), bentuk sediaan, rute, dan Satuan HL7 sudah terisi.
        </p>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">POA (kode utama)</label>
                <input wire:model="kfaPoa" type="text" inputmode="numeric" class="form-input font-mono" placeholder="93xxxxxx" />
                @error('kfaPoa') <p class="form-error">{{ $message }}</p> @enderror
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">POV</label>
                <input wire:model="kfaPov" type="text" inputmode="numeric" class="form-input font-mono" placeholder="92xxxxxx" />
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">BZA</label>
                <input wire:model="kfaBza" type="text" inputmode="numeric" class="form-input font-mono" placeholder="91xxxxxx" />
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">POAK (per kemasan, opsional)</label>
                <input wire:model="kfaPoak" type="text" inputmode="numeric" class="form-input font-mono" placeholder="94xxxxxx" />
            </div>
            <div class="form-group md:col-span-2">
                <label class="form-label dark:text-gray-300">Nama resmi KFA</label>
                <input wire:model="kfaDisplay" type="text" class="form-input" />
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Bentuk sediaan (Kode Form KFA)</label>
                <select wire:model.live="dosageFormName" class="form-input">
                    <option value="">— pilih —</option>
                    @foreach($this->bentukSediaan as $b)
                        <option value="{{ $b->dosage_form_name }}">{{ $b->dosage_form_name }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Route (rute pemberian)</label>
                <input wire:model="routeName" type="text" class="form-input" placeholder="contoh: Oral" />
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Satuan HL7</label>
                <select wire:model="hl7UnitId" class="form-input">
                    <option value="">— otomatis dari bentuk sediaan —</option>
                    @foreach($this->satuanHl7 as $u)
                        <option value="{{ $u->id }}">{{ $u->code }} · {{ $u->display }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Kode Infocom (opsional)</label>
                <input wire:model="infocomCode" type="text" class="form-input" />
            </div>
        </div>

        <label class="flex items-center gap-2 text-sm dark:text-gray-300">
            <input type="checkbox" wire:model="notApplicable" class="rounded" />
            Tidak berlaku (obat tidak terdaftar di KFA)
        </label>

        <div class="flex justify-end">
            <button type="button" wire:click="simpan" wire:loading.attr="disabled"
                    class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
                Simpan mapping
            </button>
        </div>
    </div>
</div>
