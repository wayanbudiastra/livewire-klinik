<div class="space-y-4">

    {{-- Header SOAP + Status --}}
    <div class="flex items-center justify-between">
        <div>
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">SOAP Note Dokter</h3>
            @if($isFinal && !$sedangRevisi)
            <div class="flex items-center gap-2 mt-1 flex-wrap">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold
                             bg-emerald-100 text-emerald-700 dark:bg-emerald-900/40 dark:text-emerald-300">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/>
                    </svg>
                    FINALISASI — Read Only
                </span>
                @if($this->soapModel?->revision_count > 0)
                <span class="text-[11px] text-gray-400" title="{{ $this->soapModel?->revision_reason }}">
                    Direvisi {{ $this->soapModel->revision_count }}x terakhir oleh
                    {{ $this->soapModel->revisedBy?->nama ?? '-' }},
                    {{ $this->soapModel->revised_at?->translatedFormat('d M Y H:i') }}
                </span>
                @endif
            </div>
            @elseif($sedangRevisi)
            <div class="flex items-center gap-2 mt-1">
                <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-xs font-bold
                             bg-amber-100 text-amber-700 dark:bg-amber-900/40 dark:text-amber-300 animate-pulse">
                    <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
                    </svg>
                    MODE REVISI AKTIF
                </span>
            </div>
            @endif
        </div>

        @if(!$isFinal)
        <div class="flex gap-2">
            <button wire:click="simpan" class="btn-secondary btn-sm" wire:loading.attr="disabled">
                <span wire:loading.remove wire:target="simpan">Simpan Draft</span>
                <span wire:loading wire:target="simpan" class="flex items-center gap-1">
                    <div class="spinner h-3 w-3 border-gray-500 border-t-transparent"></div> Menyimpan...
                </span>
            </button>
            <x-confirm-button
                action="finalisasi"
                title="Finalisasi SOAP Note?"
                text="Data akan dikunci dan tidak dapat diubah lagi. Pastikan semua data sudah benar."
                confirm="Ya, Finalisasi"
                type="success"
                class="btn-primary btn-sm">
                Simpan & Finalisasi
            </x-confirm-button>
        </div>
        @elseif($sedangRevisi)
        <div class="flex gap-2">
            <button wire:click="batalRevisi" class="btn-secondary btn-sm" wire:loading.attr="disabled">
                Batal Revisi
            </button>
            <x-confirm-button
                action="simpanRevisi"
                title="Simpan Revisi SOAP Note?"
                text="Perubahan akan tercatat di jejak audit beserta alasan revisi."
                confirm="Ya, Simpan Revisi"
                type="success"
                class="btn-primary btn-sm">
                Simpan Revisi
            </x-confirm-button>
        </div>
        @else
        @can('soap.revisi')
        <button wire:click="mulaiRevisi" class="btn-secondary btn-sm inline-flex items-center gap-1.5">
            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/>
            </svg>
            Revisi SOAP
        </button>
        @endcan
        @endif
    </div>

    {{-- Prompt alasan revisi --}}
    @if($showRevisiPrompt)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:click.self="batalPromptRevisi">
        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md p-5 space-y-3">
            <h4 class="text-sm font-bold text-gray-900 dark:text-white">Alasan Revisi SOAP Note</h4>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                SOAP Note ini sudah difinalisasi. Tuliskan alasan revisi -- akan tercatat di jejak audit
                bersama data sebelum & sesudah perubahan.
            </p>
            <textarea wire:model="alasanRevisi" rows="3" placeholder="mis. Koreksi diagnosa sekunder yang terlewat saat pemeriksaan"
                      class="form-input dark:bg-gray-700 dark:border-gray-600 dark:text-gray-200"></textarea>
            @error('alasanRevisi') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
            <div class="flex justify-end gap-2 pt-1">
                <button wire:click="batalPromptRevisi" class="btn-secondary btn-sm">Batal</button>
                <button wire:click="konfirmasiRevisi" class="btn-primary btn-sm" wire:loading.attr="disabled">
                    Lanjut Revisi
                </button>
            </div>
        </div>
    </div>
    @endif

    @error('diagnoses')
    <div class="rounded-lg border border-red-400 bg-red-50 dark:bg-red-900/20 px-4 py-2 text-sm text-red-700 dark:text-red-400">
        ⚠ {{ $message }}
    </div>
    @enderror

    {{-- Tanda Vital (dari Asesmen Perawat) -- tampil di atas tab, terlepas dari section yang aktif --}}
    @if(count($this->vitals) > 0)
    <div class="card p-3">
        <div class="flex items-center justify-between gap-2 mb-2">
            <p class="text-[10px] uppercase tracking-wider text-gray-400 dark:text-gray-500">Tanda Vital (dari Asesmen Perawat)</p>
            @if($sedangRevisi && $activeSection !== 'o')
            <button type="button" wire:click="$set('activeSection', 'o')"
                    class="text-[11px] font-medium text-amber-700 dark:text-amber-400 hover:underline">
                Revisi TTV di tab Objective →
            </button>
            @endif
        </div>
        <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
            @foreach($this->vitals as $label => $val)
            <div class="text-center">
                <p class="text-[10px] text-gray-400 uppercase tracking-wide">{{ $label }}</p>
                <p class="font-bold text-sm text-gray-800 dark:text-gray-200">{{ $val }}</p>
            </div>
            @endforeach
        </div>
    </div>
    @else
    <div class="rounded-lg border border-amber-200 bg-amber-50 dark:bg-amber-900/10 px-3 py-2 text-xs text-amber-700 dark:text-amber-400">
        Belum ada data vital dari asesmen perawat untuk kunjungan ini.
        @if($sedangRevisi && $activeSection !== 'o')
        <button type="button" wire:click="$set('activeSection', 'o')" class="ml-1 font-medium hover:underline">
            Isi di tab Objective →
        </button>
        @endif
    </div>
    @endif

    {{-- Tab Navigasi S / O / A / P / Lampiran --}}
    <div class="border-b border-gray-200 dark:border-gray-700 overflow-x-auto">
        <nav class="flex gap-0 -mb-px">
            @foreach([
                's'    => ['label' => 'S — Subjective', 'color' => 'blue'],
                'o'    => ['label' => 'O — Objective',  'color' => 'green'],
                'a'    => ['label' => 'A — Assessment',  'color' => 'amber'],
                'p'    => ['label' => 'P — Planning',    'color' => 'purple'],
                'lamp' => ['label' => 'Lampiran',        'color' => 'gray'],
            ] as $key => $tab)
            <button type="button" wire:click="$set('activeSection', '{{ $key }}')"
                    @class([
                        'px-4 py-2.5 text-sm font-medium border-b-2 transition-colors whitespace-nowrap',
                        'border-[#0a3d62] text-[#0a3d62] dark:border-blue-400 dark:text-blue-400' => $activeSection === $key,
                        'border-transparent text-gray-500 hover:text-gray-700 dark:text-gray-400'  => $activeSection !== $key,
                    ])>
                {{ $tab['label'] }}
                @if($key === 'a' && count($diagnoses) > 0)
                <span class="ml-1.5 inline-flex items-center justify-center h-4 w-4 rounded-full text-[10px] font-bold bg-[#0a3d62] text-white">
                    {{ count($diagnoses) }}
                </span>
                @endif
                @if($key === 'lamp' && count($this->daftarLampiran) > 0)
                <span class="ml-1.5 inline-flex items-center justify-center h-4 w-4 rounded-full text-[10px] font-bold bg-[#0a3d62] text-white">
                    {{ count($this->daftarLampiran) }}
                </span>
                @endif
            </button>
            @endforeach
        </nav>
    </div>

    {{-- ══════════ SUBJECTIVE ══════════ --}}
    @if($activeSection === 's')
    <div class="space-y-3">
        <div class="grid grid-cols-1 gap-3">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">
                    Chief Complaint
                    @if($this->kunjungan?->keluhan || $this->kunjungan?->asesmenPerawat?->anamnesis_awal)
                    <span class="text-xs text-gray-400 font-normal">(otomatis dari keluhan pendaftaran/asesmen perawat, bisa diedit)</span>
                    @endif
                </label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'sChiefComplaint' }}" rows="2"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Keluhan utama pasien secara singkat..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sChiefComplaint }}</textarea>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">History of Present Illness</label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'sHpi' }}" rows="3"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Pasien datang dengan keluhan... sejak... disertai..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sHpi }}</textarea>
            </div>
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Past Medical History</label>
                    <textarea wire:model="{{ $this->isLocked() ? '' : 'sPastMedical' }}" rows="2"
                              @if($this->isLocked()) readonly @endif
                              placeholder="Hipertensi, DM, penyakit lain..."
                              class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sPastMedical }}</textarea>
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Past Surgical History</label>
                    <textarea wire:model="{{ $this->isLocked() ? '' : 'sPastSurgical' }}" rows="2"
                              @if($this->isLocked()) readonly @endif
                              placeholder="Riwayat operasi..."
                              class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sPastSurgical }}</textarea>
                </div>
            </div>
            <livewire:pemeriksaan.dialog-alergi :kunjungan-id="$this->kunjunganId" :key="'dialog-alergi-'.$this->kunjunganId" />
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="form-group">
                    <div class="flex items-center justify-between gap-2">
                    <label class="form-label dark:text-gray-300">
                        Allergies
                        @if(!empty($this->kunjungan?->pasien?->alergi))
                        <span class="text-red-500 text-xs ml-1">(Data dari rekam medis: {{ $this->kunjungan->pasien->alergi }})</span>
                        @endif
                    </label>
                    <div class="flex items-center gap-3">
                        <label class="inline-flex items-center gap-1 text-sm dark:text-gray-300 whitespace-nowrap">
                            <input type="checkbox" wire:model.live="tidakAdaAlergi" @disabled($this->isLocked())
                                   class="rounded border-gray-300 dark:bg-gray-800">
                            Tidak Ada Alergi
                        </label>
                        <button type="button" wire:click="$dispatch('buka-dialog-alergi')" @disabled($tidakAdaAlergi)
                                class="btn-secondary btn-sm whitespace-nowrap {{ $tidakAdaAlergi ? 'opacity-50 cursor-not-allowed' : '' }}">Kelola alergi</button>
                    </div>
                    </div>
                    <textarea wire:model="{{ $this->isLocked() ? '' : 'sAllergies' }}" rows="2"
                              @if($this->isLocked()) readonly @endif
                              placeholder="Alergi obat, makanan, lainnya..."
                              class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sAllergies }}</textarea>
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Other (Subjective)</label>
                    <textarea wire:model="{{ $this->isLocked() ? '' : 'sOther' }}" rows="2"
                              @if($this->isLocked()) readonly @endif
                              placeholder="Catatan subjektif lainnya..."
                              class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $sOther }}</textarea>
                </div>
            </div>
        </div>
    </div>

    {{-- ══════════ OBJECTIVE ══════════ --}}
    @elseif($activeSection === 'o')
    <div class="space-y-3">
        {{-- TTV cuma bisa diedit saat mode revisi; di luar itu tetap read-only
             di kartu "Tanda Vital" di atas tab. Sumber datanya asesmen_perawat,
             jadi perubahan di sini ikut terbaca di modul lain (resume medis,
             surat keterangan) yang membacanya dari tabel yang sama. --}}
        @if($sedangRevisi)
        <div class="card p-4 border-amber-300 dark:border-amber-700 bg-amber-50/40 dark:bg-amber-900/10">
            <div class="flex items-start justify-between gap-3 mb-3">
                <div>
                    <p class="text-sm font-semibold text-gray-800 dark:text-gray-200">Revisi Tanda Vital</p>
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">
                        Perbaikan di sini menimpa data asesmen perawat untuk kunjungan ini dan tercatat di jejak revisi.
                    </p>
                </div>
            </div>

            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Berat Badan <span class="text-gray-400 font-normal">(kg)</span></label>
                    <input wire:model="beratBadan" type="number" step="0.01" min="1" max="500" placeholder="60"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('beratBadan') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Tinggi Badan <span class="text-gray-400 font-normal">(cm)</span></label>
                    <input wire:model="tinggiBadan" type="number" step="0.01" min="1" max="300" placeholder="165"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('tinggiBadan') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Tekanan Darah <span class="text-gray-400 font-normal">(mmHg)</span></label>
                    <input wire:model="tekananDarah" type="text" maxlength="20" placeholder="120/80"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('tekananDarah') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Nadi <span class="text-gray-400 font-normal">(bpm)</span></label>
                    <input wire:model="nadi" type="number" min="1" max="300" placeholder="80"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('nadi') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">RR <span class="text-gray-400 font-normal">(x/mnt)</span></label>
                    <input wire:model="frekuensiNapas" type="number" min="1" max="100" placeholder="20"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('frekuensiNapas') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Suhu <span class="text-gray-400 font-normal">(°C)</span></label>
                    <input wire:model="suhu" type="number" step="0.1" min="30" max="45" placeholder="36.5"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('suhu') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">SpO2 <span class="text-gray-400 font-normal">(%)</span></label>
                    <input wire:model="saturasi" type="number" min="1" max="100" placeholder="98"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('saturasi') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">GDS <span class="text-gray-400 font-normal">(mg/dL)</span></label>
                    <input wire:model="gds" type="number" step="0.01" min="0" max="9999" placeholder="110"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    @error('gds') <p class="text-xs text-red-600 mt-1">{{ $message }}</p> @enderror
                </div>
            </div>
        </div>
        @endif

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Physical Examination</label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'oPhysicalExam' }}" rows="3"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Keadaan umum: baik, composmentis. Vital signs: ..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $oPhysicalExam }}</textarea>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Supporting Examination</label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'oSupportingExamination' }}" rows="3"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Hasil lab, radiologi, EKG, dan pemeriksaan penunjang lainnya..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $oSupportingExamination }}</textarea>
            </div>
        </div>
    </div>

    {{-- ══════════ ASSESSMENT ══════════ --}}
    @elseif($activeSection === 'a')
    <div class="space-y-4">
        {{-- ICD-10 Search --}}
        <div class="form-group">
            <label class="form-label dark:text-gray-300">
                Diagnosis ICD-10
                <span class="text-red-500">*</span>
                <span class="text-xs text-gray-400 ml-1">(wajib minimal 1 diagnosa utama)</span>
            </label>

            @if(!$this->isLocked())
            <div x-data="{ open: false }" class="relative">
                <div class="relative">
                    <span class="absolute inset-y-0 left-3 flex items-center text-gray-400 pointer-events-none">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 11A6 6 0 1 1 5 11a6 6 0 0 1 12 0z"/>
                        </svg>
                    </span>
                    <input wire:model.live.debounce.350ms="searchIcd"
                           @focus="open = true"
                           @click.away="open = false"
                           type="text"
                           placeholder="Cari kode (J06.9) atau nama penyakit..."
                           class="form-input pl-9 dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"/>
                    <div class="absolute inset-y-0 right-0 flex items-center pr-3 pointer-events-none">
                        <svg wire:loading wire:target="searchIcd" class="animate-spin h-4 w-4 text-gray-400" fill="none" viewBox="0 0 24 24">
                            <circle class="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>
                            <path class="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8v8H4z"></path>
                        </svg>
                    </div>
                </div>

                {{-- Dropdown ICD-10 --}}
                @if(strlen($searchIcd) >= 2)
                <div x-show="open" x-transition
                     class="absolute z-50 w-full mt-1 bg-white dark:bg-gray-800 rounded-xl border border-gray-200 dark:border-gray-600 shadow-xl max-h-64 overflow-y-auto">
                    @forelse($this->icdSuggestions as $icd)
                    <button type="button"
                            wire:click="addDiagnosis('{{ $icd->kode }}', @js($icd->nama))"
                            @click="open = false"
                            class="w-full text-left px-4 py-2.5 hover:bg-blue-50 dark:hover:bg-gray-700 border-b border-gray-100 dark:border-gray-700 last:border-0 transition-colors">
                        <div class="flex items-start gap-3">
                            <span class="font-mono font-bold text-[#0a3d62] dark:text-blue-400 text-sm flex-shrink-0 mt-0.5">{{ $icd->kode }}</span>
                            <div>
                                <span class="text-sm text-gray-900 dark:text-gray-100">{{ $icd->nama }}</span>
                                @if($icd->kategori)
                                <span class="block text-[10px] text-gray-400 mt-0.5">{{ $icd->kategori }}</span>
                                @endif
                            </div>
                        </div>
                    </button>
                    @empty
                    <div class="px-4 py-3 text-sm text-gray-400 text-center">Tidak ada hasil untuk "{{ $searchIcd }}"</div>
                    @endforelse
                </div>
                @endif
            </div>
            @endif

            {{-- Daftar Diagnosa Terpilih --}}
            @if(count($diagnoses) > 0)
            <div class="mt-3 space-y-2">
                @foreach($diagnoses as $i => $d)
                <div wire:key="dx-{{ $i }}" class="flex items-center gap-2 rounded-lg border px-3 py-2
                     {{ $d['is_primary'] ? 'border-[#0a3d62] bg-blue-50/50 dark:bg-blue-900/10' : 'border-gray-200 dark:border-gray-600 bg-gray-50 dark:bg-gray-700/50' }}">
                    <div class="flex-1 min-w-0">
                        <div class="flex items-center gap-2">
                            <span class="font-mono font-bold text-[#0a3d62] dark:text-blue-400 text-sm">{{ $d['kode'] }}</span>
                            @if($d['is_primary'])
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-bold
                                         bg-[#0a3d62] text-white uppercase">UTAMA</span>
                            @else
                            <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium
                                         bg-gray-200 text-gray-600 dark:bg-gray-600 dark:text-gray-300 uppercase">Sekunder</span>
                            @endif
                        </div>
                        <p class="text-xs text-gray-600 dark:text-gray-400 truncate mt-0.5">{{ $d['nama'] }}</p>
                    </div>
                    @if(!$this->isLocked())
                    <div class="flex gap-1.5 flex-shrink-0">
                        @if(!$d['is_primary'])
                        <button wire:click="setPrimary({{ $i }})" title="Jadikan Utama"
                                class="text-xs text-blue-500 hover:text-blue-700 px-1.5 py-0.5 rounded border border-blue-200 hover:bg-blue-50">
                            ★ Utama
                        </button>
                        @endif
                        <button wire:click="removeDiagnosis({{ $i }})"
                                class="text-gray-400 hover:text-red-500 transition-colors p-1">
                            <svg class="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                            </svg>
                        </button>
                    </div>
                    @endif
                </div>
                @endforeach
            </div>
            @elseif(!$this->isLocked())
            <p class="mt-2 text-xs text-gray-400 italic">Belum ada diagnosa. Cari dan pilih dari ICD-10 di atas.</p>
            @endif
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Primary Diagnosis</label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'aPrimaryDiagnosis' }}" rows="2"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Diagnosis utama (naratif)..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $aPrimaryDiagnosis }}</textarea>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Differential Diagnosis</label>
                <textarea wire:model="{{ $this->isLocked() ? '' : 'aDifferentialDiagnosis' }}" rows="2"
                          @if($this->isLocked()) readonly @endif
                          placeholder="Diagnosis banding..."
                          class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $aDifferentialDiagnosis }}</textarea>
            </div>
        </div>
    </div>

    {{-- ══════════ PLANNING ══════════ --}}
    @elseif($activeSection === 'p')
    <div class="space-y-3">
        <div class="form-group">
            <label class="form-label dark:text-gray-300">Treatment</label>
            <textarea wire:model="{{ $this->isLocked() ? '' : 'pTreatment' }}" rows="3"
                      @if($this->isLocked()) readonly @endif
                      placeholder="Tindakan/terapi yang diberikan..."
                      class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $pTreatment }}</textarea>
        </div>

        {{-- Prescription Medicine -- ringkasan read-only dari modul Resep, bukan input ulang --}}
        <div class="card p-3">
            <div class="flex items-center justify-between mb-2">
                <p class="text-[10px] uppercase tracking-wider text-gray-400 dark:text-gray-500">Prescription Medicine</p>
                <button type="button" wire:click="keTabMedication" class="text-xs text-blue-500 hover:text-blue-700 font-medium">
                    Kelola Resep →
                </button>
            </div>
            @forelse($this->resepSummary as $item)
            <div class="flex items-center justify-between text-sm py-1 border-b border-gray-100 dark:border-gray-700 last:border-0">
                <div>
                    <span class="font-medium text-gray-800 dark:text-gray-200">{{ $item['nama'] }}</span>
                    <span class="block text-xs text-gray-400">{{ $item['aturan_pakai'] }}</span>
                </div>
                <span class="text-xs text-gray-500 dark:text-gray-400 whitespace-nowrap ml-2">{{ $item['jumlah'] }} {{ $item['satuan'] }}</span>
            </div>
            @empty
            <p class="text-xs text-gray-400 italic">Belum ada resep obat untuk kunjungan ini.</p>
            @endforelse
        </div>

        <div class="form-group">
            <label class="form-label dark:text-gray-300">Advice (Saran & Instruksi untuk Pasien)</label>
            <textarea wire:model="{{ $this->isLocked() ? '' : 'pAdvice' }}" rows="4"
                      @if($this->isLocked()) readonly @endif
                      placeholder="Anjuran diet, aktivitas, kontrol ulang, rujukan... "
                      class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $pAdvice }}</textarea>
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Transportation</label>
                <select wire:model="{{ $this->isLocked() ? '' : 'pTransportation' }}"
                        @if($this->isLocked()) disabled @endif
                        class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">
                    <option value="">-- Pilih --</option>
                    @foreach(\App\Models\SoapNote::opsiTransportation() as $val => $label)
                    <option value="{{ $val }}" @selected($pTransportation === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Escort</label>
                <select wire:model="{{ $this->isLocked() ? '' : 'pEscort' }}"
                        @if($this->isLocked()) disabled @endif
                        class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">
                    <option value="">-- Pilih --</option>
                    @foreach(\App\Models\SoapNote::opsiEscort() as $val => $label)
                    <option value="{{ $val }}" @selected($pEscort === $val)>{{ $label }}</option>
                    @endforeach
                </select>
            </div>
        </div>

        <div class="form-group">
            <label class="form-label dark:text-gray-300">Notes</label>
            <textarea wire:model="{{ $this->isLocked() ? '' : 'pNotes' }}" rows="2"
                      @if($this->isLocked()) readonly @endif
                      placeholder="Catatan perencanaan lainnya..."
                      class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200 {{ $this->isLocked() ? 'bg-gray-50 cursor-not-allowed' : '' }}">{{ $pNotes }}</textarea>
        </div>
    </div>

    {{-- ══════════ LAMPIRAN ══════════ --}}
    @elseif($activeSection === 'lamp')
    <div class="space-y-3">
        <div class="rounded-lg border border-blue-200 dark:border-blue-800 bg-blue-50/50 dark:bg-blue-900/10 px-3 py-2 text-xs text-blue-700 dark:text-blue-300">
            Upload foto luka, foto hasil jahitan, gambaran radiologis, file ekspertise radiologi, surat persetujuan tindakan, atau dokumen pendukung lainnya.
            Format JPEG/PDF, ukuran maksimal 1 MB per file. Lampiran tetap bisa ditambah kapan saja, termasuk setelah SOAP Note difinalisasi.
        </div>

        {{-- Form upload --}}
        <div class="card p-3 space-y-3">
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">Kategori Dokumen <span class="text-red-500">*</span></label>
                    <select wire:model="kategoriLampiran" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                        <option value="">-- Pilih Kategori --</option>
                        @foreach(\App\Models\SoapLampiran::opsiKategori() as $val => $label)
                        <option value="{{ $val }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('kategoriLampiran') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                <div class="form-group">
                    <label class="form-label dark:text-gray-300">File (JPEG/PDF, maks. 1 MB) <span class="text-red-500">*</span></label>
                    <input type="file" wire:model="lampiranBaru" accept=".jpg,.jpeg,.pdf,image/jpeg,application/pdf"
                           class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"/>
                    <div wire:loading wire:target="lampiranBaru" class="text-xs text-gray-400 mt-1">Mengunggah...</div>
                    @error('lampiranBaru') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Keterangan (opsional)</label>
                <input type="text" wire:model="keteranganLampiran" placeholder="mis. Luka kaki kanan, hasil rontgen thorax..."
                       class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"/>
            </div>
            <div class="flex justify-end">
                <button type="button" wire:click="uploadLampiran" class="btn-primary btn-sm" wire:loading.attr="disabled" wire:target="uploadLampiran,lampiranBaru">
                    <span wire:loading.remove wire:target="uploadLampiran">Upload Lampiran</span>
                    <span wire:loading wire:target="uploadLampiran">Menyimpan...</span>
                </button>
            </div>
        </div>

        {{-- Daftar lampiran --}}
        <div class="space-y-2">
            @forelse($this->daftarLampiran as $lampiran)
            <div wire:key="lampiran-{{ $lampiran->id }}" class="flex items-center gap-3 rounded-lg border border-gray-200 dark:border-gray-600 px-3 py-2">
                <a href="{{ route('pemeriksaan.lampiran.unduh', $lampiran->id) }}" target="_blank" class="flex-shrink-0">
                    @if($lampiran->is_gambar)
                    <img src="{{ route('pemeriksaan.lampiran.unduh', $lampiran->id) }}" alt="{{ $lampiran->nama_file }}"
                         class="h-12 w-12 object-cover rounded border border-gray-200 dark:border-gray-600"/>
                    @else
                    <div class="h-12 w-12 flex items-center justify-center rounded border border-gray-200 dark:border-gray-600 bg-red-50 dark:bg-red-900/20">
                        <svg class="w-6 h-6 text-red-500" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/>
                        </svg>
                    </div>
                    @endif
                </a>
                <div class="flex-1 min-w-0">
                    <div class="flex items-center gap-2 flex-wrap">
                        <span class="inline-flex items-center px-1.5 py-0.5 rounded text-[10px] font-medium bg-gray-100 text-gray-600 dark:bg-gray-700 dark:text-gray-300 uppercase">
                            {{ $lampiran->label_kategori }}
                        </span>
                        <a href="{{ route('pemeriksaan.lampiran.unduh', $lampiran->id) }}" target="_blank"
                           class="text-sm text-[#0a3d62] dark:text-blue-400 hover:underline truncate">{{ $lampiran->nama_file }}</a>
                    </div>
                    @if($lampiran->keterangan)
                    <p class="text-xs text-gray-500 dark:text-gray-400 mt-0.5">{{ $lampiran->keterangan }}</p>
                    @endif
                    <p class="text-[11px] text-gray-400 mt-0.5">
                        {{ $lampiran->ukuran_label }} · diupload {{ $lampiran->uploader?->nama ?? '-' }},
                        {{ $lampiran->created_at?->translatedFormat('d M Y H:i') }}
                    </p>
                </div>
                <x-confirm-button
                    action="hapusLampiran({{ $lampiran->id }})"
                    title="Hapus lampiran ini?"
                    text="File '{{ $lampiran->nama_file }}' akan dihapus permanen."
                    confirm="Ya, Hapus"
                    type="danger"
                    class="text-gray-400 hover:text-red-500 transition-colors p-1 flex-shrink-0">
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/>
                    </svg>
                </x-confirm-button>
            </div>
            @empty
            <p class="text-xs text-gray-400 italic">Belum ada lampiran untuk kunjungan ini.</p>
            @endforelse
        </div>
    </div>
    @endif

    {{-- Footer navigation --}}
    @if(!$this->isLocked())
    <div class="flex justify-between pt-2 border-t border-gray-100 dark:border-gray-700">
        <div>
            @if($activeSection !== 's')
            <button wire:click="$set('activeSection', '{{ ['o'=>'s','a'=>'o','p'=>'a','lamp'=>'p'][$activeSection] }}')"
                    class="btn-secondary btn-sm">← Sebelumnya</button>
            @endif
        </div>
        <div>
            @if($activeSection !== 'lamp')
            <button wire:click="$set('activeSection', '{{ ['s'=>'o','o'=>'a','a'=>'p','p'=>'lamp'][$activeSection] }}')"
                    class="btn-primary btn-sm">Selanjutnya →</button>
            @else
            <div class="flex gap-2">
                <button wire:click="simpan" class="btn-secondary btn-sm" wire:loading.attr="disabled">
                    Simpan Draft
                </button>
                <x-confirm-button
                    action="finalisasi"
                    title="Finalisasi SOAP Note?"
                    text="Data akan dikunci dan tidak dapat diubah lagi."
                    confirm="Ya, Finalisasi"
                    type="success"
                    class="btn-primary btn-sm">
                    Simpan & Finalisasi
                </x-confirm-button>
            </div>
            @endif
        </div>
    </div>
    @endif

</div>
