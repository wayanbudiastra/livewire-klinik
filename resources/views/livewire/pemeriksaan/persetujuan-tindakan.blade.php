<div class="contents">
    {{-- ── Tombol Persetujuan Tindakan ──────────────────────── --}}
    @can('persetujuan_tindakan.buat')
    <button type="button" wire:click="buka"
            class="inline-flex items-center gap-1.5 px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium rounded-lg transition-colors shadow-sm">
        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
        </svg>
        Persetujuan Tindakan
    </button>
    @endcan

    {{-- ── Modal Form ────────────────────────────────────────── --}}
    @if($showModal)
    <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-black/50" wire:click.self="$set('showModal', false)">
        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-2xl max-h-[90vh] overflow-y-auto">

            {{-- Header modal --}}
            <div class="flex items-center justify-between px-6 py-4 border-b border-gray-200 dark:border-gray-700">
                <div class="flex items-center gap-2">
                    <svg class="w-5 h-5 text-rose-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75L11.25 15 15 9.75M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">
                        @if($editingDokumenId)Edit @endif Persetujuan/Penolakan Tindakan Medis
                    </h3>
                </div>
                <button type="button" wire:click="$set('showModal', false)" class="text-gray-400 hover:text-gray-600 dark:hover:text-gray-200 transition-colors">
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/>
                    </svg>
                </button>
            </div>

            <div class="px-6 py-5 space-y-4">

                {{-- Error --}}
                @if($errorMsg)
                <div class="flex gap-2 p-3 bg-red-50 border border-red-300 rounded-lg text-sm text-red-700">
                    <svg class="w-4 h-4 shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/>
                    </svg>
                    {{ $errorMsg }}
                </div>
                @endif

                {{-- Info pasien --}}
                @if($this->kunjungan)
                <div class="bg-gray-50 dark:bg-gray-700/50 rounded-lg p-3 text-sm">
                    <span class="font-semibold text-gray-800 dark:text-gray-100">{{ $this->kunjungan->pasien->nama }}</span>
                    <span class="text-gray-500 dark:text-gray-400 ml-2 text-xs">{{ $this->kunjungan->pasien->nomor_rm }}</span>
                </div>
                @endif

                {{-- Dokter Pelaksana --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Dokter Pelaksana <span class="text-red-500">*</span></label>
                    <select wire:model="dokterId" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        <option value="">-- Pilih Dokter --</option>
                        @foreach($this->dokterList as $d)
                        <option value="{{ $d->id }}">{{ $d->user->nama }}</option>
                        @endforeach
                    </select>
                    @error('dokterId') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Pemberi Informasi <span class="text-gray-400 text-xs font-normal">(opsional)</span></label>
                        <input type="text" wire:model="pemberiInformasi" placeholder="mis. dr. Gina Maharani"
                               class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                    </div>
                    <div>
                        <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Penerima Informasi <span class="text-gray-400 text-xs font-normal">(opsional)</span></label>
                        <input type="text" wire:model="penerimaInformasi" placeholder="mis. Ny. Siti (istri pasien)"
                               class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                    </div>
                </div>

                {{-- Dokumentasi Pemberian Informasi (10 baris) --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-2">
                        Dokumentasi Pemberian Informasi <span class="text-gray-400 text-xs font-normal">(isi dan tandai minimal 1 baris)</span>
                    </label>
                    @error('dokumentasiInformasi') <p class="text-xs text-red-500 mb-2">{{ $message }}</p> @enderror
                    <div class="border border-gray-200 dark:border-gray-600 rounded-lg divide-y divide-gray-100 dark:divide-gray-700">
                        @foreach($dokumentasiInformasi as $i => $row)
                        <div class="flex items-start gap-2 p-2">
                            <input type="checkbox" wire:model="dokumentasiInformasi.{{ $i }}.tanda"
                                   class="mt-2 rounded border-gray-300 text-rose-600 focus:ring-rose-500">
                            <div class="flex-1 min-w-0">
                                <label class="block text-xs font-medium text-gray-600 dark:text-gray-300">
                                    {{ \App\Services\Pemeriksaan\PersetujuanTindakanService::JENIS_DOKUMENTASI_INFORMASI[$row['jenis']] ?? $row['jenis'] }}
                                </label>
                                <input type="text" wire:model="dokumentasiInformasi.{{ $i }}.isi"
                                       placeholder="Isi informasi..."
                                       class="w-full mt-1 rounded border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-xs focus:ring-rose-500 focus:border-rose-500">
                            </div>
                        </div>
                        @endforeach
                    </div>
                </div>

                {{-- Status --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Status <span class="text-red-500">*</span></label>
                    <div class="flex gap-4">
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <input type="radio" wire:model="status" value="disetujui" class="text-emerald-600 focus:ring-emerald-500">
                            Disetujui
                        </label>
                        <label class="flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                            <input type="radio" wire:model="status" value="ditolak" class="text-red-600 focus:ring-red-500">
                            Ditolak
                        </label>
                    </div>
                    @error('status') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Nama tindakan --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Nama Tindakan Medis <span class="text-red-500">*</span></label>
                    <input type="text" wire:model="namaTindakan" placeholder="mis. Appendektomi (Operasi Usus Buntu)"
                           class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                    @error('namaTindakan') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>

                {{-- Hubungan dengan pasien --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Hubungan dengan Pasien <span class="text-red-500">*</span></label>
                    <select wire:model.live="hubunganDenganPasien" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        <option value="">-- Pilih --</option>
                        <option value="sendiri">Diri Sendiri</option>
                        <option value="istri">Istri Pasien</option>
                        <option value="suami">Suami Pasien</option>
                        <option value="anak">Anak Pasien</option>
                        <option value="ibu">Ibu Pasien</option>
                        <option value="lainnya">Lainnya</option>
                    </select>
                    @error('hubunganDenganPasien') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @if($hubunganDenganPasien === 'lainnya')
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Sebutkan Hubungan Lainnya <span class="text-red-500">*</span></label>
                    <input type="text" wire:model="hubunganLainnya" placeholder="mis. Kakak, Menantu, Wali"
                           class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                    @error('hubunganLainnya') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                </div>
                @endif

                {{-- Identitas pemberi persetujuan/penolakan --}}
                <div class="border-t border-gray-200 dark:border-gray-700 pt-3">
                    <p class="text-xs font-semibold text-gray-600 dark:text-gray-300 mb-2">Identitas Pemberi Persetujuan/Penolakan</p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Nama <span class="text-red-500">*</span></label>
                            <input type="text" wire:model="pemberiNama"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                            @error('pemberiNama') <p class="text-xs text-red-500 mt-1">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Jenis Kelamin</label>
                            <select wire:model="pemberiJenisKelamin" class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                                <option value="">-- Pilih --</option>
                                <option value="L">Laki-laki</option>
                                <option value="P">Perempuan</option>
                            </select>
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Tempat Lahir</label>
                            <input type="text" wire:model="pemberiTempatLahir"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Tanggal Lahir</label>
                            <input type="date" wire:model="pemberiTanggalLahir"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        </div>
                        <div class="sm:col-span-2">
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Alamat</label>
                            <input type="text" wire:model="pemberiAlamat"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Bukti Diri (No. KTP)</label>
                            <input type="text" wire:model="pemberiNoKtp"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">No. Telepon</label>
                            <input type="text" wire:model="pemberiNoTelepon"
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                        </div>
                    </div>
                </div>

                {{-- Identitas pasien yang dikenai tindakan --}}
                <div class="border-t border-gray-200 dark:border-gray-700 pt-3">
                    <p class="text-xs font-semibold text-gray-600 dark:text-gray-300 mb-2">
                        Identitas Pasien yang Dikenai Tindakan
                        @if($hubunganDenganPasien === 'sendiri')
                        <span class="text-gray-400 font-normal">(sama dengan pasien kunjungan, terkunci)</span>
                        @endif
                    </p>
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Nama</label>
                            <input type="text" wire:model="pasienNama" @if($hubunganDenganPasien === 'sendiri') readonly @endif
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500 {{ $hubunganDenganPasien === 'sendiri' ? 'bg-gray-50 dark:bg-gray-600 cursor-not-allowed' : '' }}">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">No. Rekam Medis</label>
                            <input type="text" wire:model="pasienNoRm" @if($hubunganDenganPasien === 'sendiri') readonly @endif
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500 {{ $hubunganDenganPasien === 'sendiri' ? 'bg-gray-50 dark:bg-gray-600 cursor-not-allowed' : '' }}">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Tempat Lahir</label>
                            <input type="text" wire:model="pasienTempatLahir" @if($hubunganDenganPasien === 'sendiri') readonly @endif
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500 {{ $hubunganDenganPasien === 'sendiri' ? 'bg-gray-50 dark:bg-gray-600 cursor-not-allowed' : '' }}">
                        </div>
                        <div>
                            <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Tanggal Lahir</label>
                            <input type="date" wire:model="pasienTanggalLahir" @if($hubunganDenganPasien === 'sendiri') readonly @endif
                                   class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500 {{ $hubunganDenganPasien === 'sendiri' ? 'bg-gray-50 dark:bg-gray-600 cursor-not-allowed' : '' }}">
                        </div>
                    </div>
                </div>

                {{-- Saksi --}}
                <div>
                    <label class="block text-xs font-medium text-gray-700 dark:text-gray-300 mb-1">Nama Saksi <span class="text-gray-400 text-xs font-normal">(opsional)</span></label>
                    <input type="text" wire:model="namaSaksi"
                           class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500">
                </div>
            </div>

            {{-- Footer modal --}}
            <div class="flex justify-end gap-3 px-6 py-4 border-t border-gray-200 dark:border-gray-700 bg-gray-50 dark:bg-gray-800/50 rounded-b-2xl">
                <button type="button" wire:click="{{ $editingDokumenId ? 'batalEdit' : '$set(\'showModal\', false)' }}"
                        class="px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-600 transition-colors">
                    Batal
                </button>
                <button type="button" wire:click="{{ $editingDokumenId ? 'simpanRevisi' : 'simpan' }}" wire:loading.attr="disabled"
                        class="inline-flex items-center gap-2 px-4 py-2 bg-rose-600 hover:bg-rose-700 disabled:opacity-50 disabled:cursor-not-allowed text-white text-sm font-medium rounded-lg transition-colors">
                    <span wire:loading.remove wire:target="simpan,simpanRevisi">{{ $editingDokumenId ? 'Simpan Revisi' : 'Simpan' }}</span>
                    <span wire:loading wire:target="simpan,simpanRevisi">Menyimpan...</span>
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- ── Prompt alasan revisi ─────────────────────────────── --}}
    @if($showRevisiPrompt)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:click.self="batalPromptRevisi">
        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-md p-5 space-y-3">
            <h4 class="text-sm font-bold text-gray-900 dark:text-white">Alasan Revisi Dokumen</h4>
            <p class="text-xs text-gray-500 dark:text-gray-400">
                Dokumen ini sudah tersimpan. Tuliskan alasan revisi -- akan tercatat di jejak audit
                bersama data sebelum & sesudah perubahan. Nomor dokumen & tanggal dibuat tidak berubah.
            </p>
            <textarea wire:model="alasanRevisi" rows="3" placeholder="mis. Salah isi Nama Tindakan, seharusnya..."
                      class="w-full rounded-lg border-gray-300 dark:border-gray-600 dark:bg-gray-700 text-sm focus:ring-rose-500 focus:border-rose-500"></textarea>
            @error('alasanRevisi') <p class="text-xs text-red-500">{{ $message }}</p> @enderror
            <div class="flex justify-end gap-2 pt-1">
                <button type="button" wire:click="batalPromptRevisi" class="px-4 py-2 text-sm font-medium text-gray-700 dark:text-gray-300 bg-white dark:bg-gray-700 border border-gray-300 dark:border-gray-600 rounded-lg hover:bg-gray-50 dark:hover:bg-gray-600 transition-colors">Batal</button>
                <button type="button" wire:click="konfirmasiRevisi" wire:loading.attr="disabled"
                        class="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white text-sm font-medium rounded-lg transition-colors">
                    Lanjut Edit
                </button>
            </div>
        </div>
    </div>
    @endif

    {{-- ── Riwayat Dokumen ───────────────────────────────────── --}}
    @if($this->riwayatDokumen->isNotEmpty())
    <div class="w-full basis-full mt-4" x-data="{ showRiwayat: false }">
        <button type="button" @click="showRiwayat = !showRiwayat"
                class="w-full flex items-center justify-between gap-2 text-xs font-semibold text-gray-500 dark:text-gray-400 uppercase tracking-wide hover:text-gray-700 dark:hover:text-gray-200 transition-colors">
            <span>Riwayat Persetujuan Tindakan ({{ $this->riwayatDokumen->count() }})</span>
            <svg class="w-3.5 h-3.5 shrink-0 transition-transform duration-150" :class="showRiwayat ? 'rotate-180' : ''" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/>
            </svg>
        </button>

        <div x-show="showRiwayat" x-transition class="space-y-1.5 mt-2" style="display:none;">
            @foreach($this->riwayatDokumen as $dok)
            <div class="px-3 py-2 bg-gray-50 dark:bg-gray-700/50 rounded-lg text-xs">
                <div class="flex items-center gap-2 flex-wrap">
                    <span @class([
                        'px-2 py-0.5 rounded text-xs font-medium shrink-0',
                        'bg-emerald-100 text-emerald-700' => $dok->status === 'disetujui',
                        'bg-red-100 text-red-700' => $dok->status === 'ditolak',
                    ])>{{ $dok->label_status }}</span>
                    <span class="font-mono text-gray-600 dark:text-gray-300 break-all">{{ $dok->nomor_dokumen }}</span>
                    @if(! $dok->dicetak_pertama_pada)
                    <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-700 text-[10px] font-medium">Belum Dicetak</span>
                    @else
                    <span class="px-1.5 py-0.5 rounded bg-gray-100 text-gray-600 text-[10px] font-medium">Dicetak {{ $dok->jumlah_cetak }}x</span>
                    @endif
                </div>

                <div class="text-gray-500 dark:text-gray-400 mt-1">{{ $dok->data['nama_tindakan'] ?? '-' }}</div>

                @if($dok->revision_count > 0)
                <div class="text-amber-600 dark:text-amber-400 italic mt-1" title="{{ $dok->revision_reason }}">
                    direvisi {{ $dok->revision_count }}x oleh {{ $dok->revisedBy?->nama ?? '-' }}
                </div>
                @endif

                <div class="flex items-center justify-between gap-2 mt-1.5 text-gray-400">
                    <span>{{ $dok->dibuat_pada->format('d/m/Y H:i') }}</span>
                    <div class="flex items-center gap-3 shrink-0">
                        @can('persetujuan_tindakan.revisi')
                        <button type="button" wire:click="mulaiEdit({{ $dok->id }})"
                                class="text-amber-600 hover:text-amber-800 dark:text-amber-400 font-medium transition-colors">
                            Edit
                        </button>
                        @endcan
                        <a href="{{ route('pemeriksaan.persetujuan-tindakan.unduh', $dok->id) }}" target="_blank"
                           class="text-rose-600 hover:text-rose-800 dark:text-rose-400 font-medium transition-colors">
                            Cetak
                        </a>
                    </div>
                </div>
            </div>
            @endforeach
        </div>
    </div>
    @endif
</div>
