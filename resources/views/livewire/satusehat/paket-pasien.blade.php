<div @if($aktif) wire:poll.10s @endif class="card">
    <div class="card-header">
        <h3 class="card-title">Paket pengiriman per pasien</h3>
        <p class="text-xs text-gray-500 dark:text-gray-400">
            Environment <strong>{{ strtoupper($environment) }}</strong>. Paket dibangun dan diperiksa dulu, lalu dikirim berurutan. Data tidak berubah setelah paket dibangun.
        </p>
    </div>

    <div class="card-body space-y-5">
        {{-- Bangun paket --}}
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
            <div class="form-group">
                <label class="form-label dark:text-gray-300">Pasien</label>
                <select wire:model.live="pasienId" class="form-input dark:bg-gray-800 dark:border-gray-600 dark:text-gray-200">
                    <option value="">— pilih pasien —</option>
                    @foreach($this->daftarPasien as $p)
                        <option value="{{ $p->id }}">{{ $p->nama }} ({{ $p->nomor_rm }})</option>
                    @endforeach
                </select>
                @error('pasienId') <p class="form-error">{{ $message }}</p> @enderror
            </div>

            <div class="form-group">
                <label class="form-label dark:text-gray-300">Kunjungan selesai</label>
                @forelse($this->daftarKunjungan as $k)
                    <label class="flex items-center gap-2 text-sm dark:text-gray-300">
                        <input type="checkbox" wire:model="kunjunganIds" value="{{ $k->id }}" class="rounded" />
                        {{ optional($k->tanggal)->format('d/m/Y') }} · {{ $k->nomor_antrean }}
                    </label>
                @empty
                    <p class="text-sm text-gray-400">Pilih pasien dulu.</p>
                @endforelse
                @error('kunjunganIds') <p class="form-error">{{ $message }}</p> @enderror
            </div>
        </div>

        <div>
            <button type="button" wire:click="bangunPaket" wire:loading.attr="disabled"
                    class="rounded-lg bg-indigo-600 px-4 py-2 text-sm font-medium text-white hover:bg-indigo-700 disabled:opacity-50">
                Bangun paket
            </button>
        </div>

        {{-- Daftar paket --}}
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-gray-500 dark:text-gray-400 border-b dark:border-gray-700">
                        <th class="py-2 pr-3">Dibangun</th>
                        <th class="py-2 pr-3">Pasien</th>
                        <th class="py-2 pr-3">Status</th>
                        <th class="py-2 pr-3 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($this->pakets as $paket)
                        <tr class="border-b dark:border-gray-800">
                            <td class="py-2 pr-3">{{ optional($paket->dibangun_at)->format('d/m/Y H:i') }}</td>
                            <td class="py-2 pr-3">{{ $paket->pasien?->nama ?? '—' }}</td>
                            <td class="py-2 pr-3">
                                <span class="rounded-full px-2 py-0.5 text-xs bg-gray-100 dark:bg-gray-700 dark:text-gray-200">{{ str_replace('_', ' ', $paket->status) }}</span>
                            </td>
                            <td class="py-2 pr-3 text-right space-x-3">
                                <button type="button" wire:click="lihatPaket({{ $paket->id }})" class="text-indigo-600 hover:underline">Rincian</button>
                                @if(in_array($paket->status, ['siap', 'sebagian'], true))
                                    <button type="button" wire:click="kirimPaket({{ $paket->id }})" wire:confirm="Kirim paket ini ke SATUSEHAT {{ strtoupper($environment) }}?"
                                            class="text-emerald-600 hover:underline">Kirim paket</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="4" class="py-4 text-center text-gray-400">Belum ada paket untuk environment ini.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{-- Rincian paket --}}
        @if($this->paketDetail)
            @php($detail = $this->paketDetail)
            <div class="rounded-lg border dark:border-gray-700 p-4 space-y-3">
                <div class="flex items-center justify-between">
                    <p class="font-medium dark:text-gray-200">Rincian paket #{{ $detail->id }} · {{ $detail->pasien?->nama }}</p>
                    <span class="text-xs text-gray-500">{{ str_replace('_', ' ', $detail->status) }}</span>
                </div>

                @if($detail->status === 'tidak_lengkap')
                    <div class="rounded-md bg-amber-50 dark:bg-amber-900/20 p-3 text-sm text-amber-800 dark:text-amber-300">
                        <p class="font-medium">Belum bisa dikirim. Perbaiki dulu:</p>
                        <ul class="list-disc ml-5 mt-1">
                            @foreach((array) $detail->kekurangan as $k)
                                @foreach($k['daftar'] as $pesan)
                                    <li>@if($k['kunjungan_id'])Kunjungan #{{ $k['kunjungan_id'] }}: @endif{{ $pesan }}</li>
                                @endforeach
                            @endforeach
                        </ul>
                    </div>
                @else
                    <table class="w-full text-sm">
                        <thead>
                            <tr class="text-left text-gray-500 border-b dark:border-gray-700">
                                <th class="py-1 pr-3">Urutan</th>
                                <th class="py-1 pr-3">Tipe</th>
                                <th class="py-1 pr-3">Kunci lokal</th>
                                <th class="py-1 pr-3">Status</th>
                                <th class="py-1 pr-3">Keterangan</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($detail->items as $item)
                                <tr class="border-b dark:border-gray-800">
                                    <td class="py-1 pr-3">{{ $item->urutan }}</td>
                                    <td class="py-1 pr-3">{{ ['encounter' => 'Encounter', 'condition' => 'Diagnosa (Condition)', 'observation' => 'Pemeriksaan fisik', 'encounter_diagnosis' => 'Hubungkan diagnosa ke Encounter (PUT)'][$item->tipe] ?? $item->tipe }}</td>
                                    <td class="py-1 pr-3 font-mono text-xs">{{ $item->kunci_lokal }}</td>
                                    <td class="py-1 pr-3">{{ str_replace('_', ' ', $item->status) }}</td>
                                    <td class="py-1 pr-3 text-xs text-gray-500">{{ $item->error_msg ?? ($item->remote_id ? 'ID '.$item->remote_id : '') }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                @endif
            </div>
        @endif
    </div>
</div>
