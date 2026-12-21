<div>
    @if ($open)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/40 p-4" wire:key="dialog-alergi-overlay">
        <div class="bg-white dark:bg-gray-900 rounded-lg shadow-xl w-full max-w-3xl max-h-[90vh] overflow-y-auto">
            <div class="flex items-center justify-between px-5 py-3 border-b dark:border-gray-700">
                <h3 class="font-semibold text-gray-800 dark:text-gray-100">Isian Alergi</h3>
                <button type="button" wire:click="tutup" class="text-gray-500 hover:text-gray-700">✕</button>
            </div>

            <div class="p-5 space-y-4">
                {{-- Tipe alergi --}}
                <div>
                    <div class="form-label dark:text-gray-300 mb-1">Tipe Alergi</div>
                    <div class="grid grid-cols-3 rounded border dark:border-gray-600 overflow-hidden text-sm">
                        <button type="button" wire:click="pilihTipe('default')"
                                class="py-2 {{ $tipe === 'default' ? 'bg-blue-600 text-white' : 'bg-white dark:bg-gray-800 dark:text-gray-200' }}">
                            Default (SNOMED CT)
                        </button>
                        <button type="button" wire:click="pilihTipe('zat_aktif')"
                                class="py-2 border-l dark:border-gray-600 {{ $tipe === 'zat_aktif' ? 'bg-blue-600 text-white' : 'bg-white dark:bg-gray-800 dark:text-gray-200' }}">
                            Zat Aktif Obat
                        </button>
                        <button type="button" disabled title="Belum tersedia"
                                class="py-2 border-l dark:border-gray-600 bg-gray-100 text-gray-400 cursor-not-allowed">
                            Kelompok Alergi Obat (belum tersedia)
                        </button>
                    </div>
                </div>

                {{-- Formulir --}}
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div class="form-group sm:col-span-2">
                        <label class="form-label dark:text-gray-300">Nama alergi / {{ $tipe === 'default' ? 'substansi atau produk' : 'zat aktif obat' }}</label>
                        <input type="text" wire:model="zatNama" maxlength="150" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"
                               placeholder="Contoh: House dust / Debu rumah">
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">
                            Kode {{ $tipe === 'default' ? 'SNOMED CT' : 'KFA' }}
                        </label>
                        <input type="text" wire:model="kode" inputmode="numeric" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200"
                               placeholder="{{ $tipe === 'default' ? 'Angka 6 sampai 18 digit' : 'Angka 6 sampai 12 digit' }}">
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Kategori</label>
                        <select wire:model="kategori" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                            <option value="">Pilih kategori</option>
                            <option value="food">Makanan (food)</option>
                            <option value="medication">Obat (medication)</option>
                            <option value="environment">Lingkungan (environment)</option>
                            <option value="biologic">Biologi (biologic)</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Reaction Manifestation</label>
                        <select wire:model="reaksi" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                            <option value="">Pilih reaksi</option>
                            @foreach ($this->pilihanReaksi as $pilihan)
                                <option value="{{ $pilihan }}">{{ $pilihan }}</option>
                            @endforeach
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Notes</label>
                        <input type="text" wire:model="catatan" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Severity <span class="text-red-500 text-xs">*wajib</span></label>
                        <select wire:model="severity" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                            <option value="">Pilih severity</option>
                            <option value="mild">Mild</option>
                            <option value="moderate">Moderate</option>
                            <option value="severe">Severe</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Clinical Status <span class="text-red-500 text-xs">*wajib</span></label>
                        <select wire:model="statusKlinis" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                            <option value="">Pilih status</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                            <option value="resolved">Resolved</option>
                        </select>
                    </div>

                    <div class="form-group">
                        <label class="form-label dark:text-gray-300">Verification Status <span class="text-red-500 text-xs">*wajib</span></label>
                        <select wire:model="verifikasi" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                            <option value="">Pilih verifikasi</option>
                            <option value="unconfirmed">Unconfirmed</option>
                            <option value="presumed">Presumed</option>
                            <option value="confirmed">Confirmed</option>
                            <option value="refuted">Refuted</option>
                            <option value="entered-in-error">Entered in Error</option>
                        </select>
                    </div>
                </div>

                <div class="flex justify-end">
                    <button type="button" wire:click="simpan" wire:loading.attr="disabled" class="btn-primary">
                        Tambah alergi
                    </button>
                </div>

                {{-- Daftar alergi kunjungan ini --}}
                <div>
                    <div class="form-label dark:text-gray-300 mb-1">List Alergi (kunjungan ini)</div>
                    @if ($this->daftarAlergi->isEmpty())
                        <p class="text-sm text-gray-500">Belum ada alergi yang dicatat di kunjungan ini.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="w-full text-sm border dark:border-gray-700">
                                <thead class="bg-gray-50 dark:bg-gray-800 text-left">
                                    <tr>
                                        <th class="px-2 py-1">Nama</th>
                                        <th class="px-2 py-1">Reaksi</th>
                                        <th class="px-2 py-1">Severity</th>
                                        <th class="px-2 py-1">Status</th>
                                        <th class="px-2 py-1">Verifikasi</th>
                                        <th class="px-2 py-1">Nonaktifkan</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($this->daftarAlergi as $alergi)
                                        <tr class="border-t dark:border-gray-700 align-top">
                                            <td class="px-2 py-1">
                                                {{ $alergi->zat_nama }}
                                                <div class="text-xs text-red-500">Kategori: {{ $alergi->kategori }}</div>
                                            </td>
                                            <td class="px-2 py-1">{{ $alergi->manifestasi_display ?? '-' }}</td>
                                            <td class="px-2 py-1">{{ $alergi->severity }}</td>
                                            <td class="px-2 py-1">{{ $alergi->status_klinis }}</td>
                                            <td class="px-2 py-1">{{ $alergi->verifikasi }}</td>
                                            <td class="px-2 py-1">
                                                @if ($alergi->status_klinis !== 'inactive')
                                                    <div class="flex gap-1">
                                                        <input type="text" wire:model="alasanNonaktif.{{ $alergi->id }}" placeholder="Alasan (min 5 karakter)"
                                                               class="form-input text-xs dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                                                        <button type="button" wire:click="nonaktifkan({{ $alergi->id }})" class="btn-secondary btn-sm whitespace-nowrap">Nonaktifkan</button>
                                                    </div>
                                                @else
                                                    <span class="text-xs text-gray-500">Nonaktif</span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>

                <p class="text-xs italic text-red-600 dark:text-red-400">
                    Alergi tersimpan saat tombol "Tambah alergi" ditekan dan tercatat di log. Setelah SOAP final, perubahan harus lewat revisi SOAP.
                </p>
            </div>

            <div class="flex justify-end px-5 py-3 border-t dark:border-gray-700">
                <button type="button" wire:click="tutup" class="btn-secondary">Tutup</button>
            </div>
        </div>
    </div>
    @endif
</div>
