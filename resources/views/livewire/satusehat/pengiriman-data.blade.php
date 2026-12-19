<div @if($this->adaYangBerjalan) wire:poll.10s @endif class="space-y-5">

    {{-- Notifikasi (dispatch 'notify' dari komponen). Tanpa ini pesan tidak tampil di halaman ini. --}}
    <div x-data="{ show:false, type:'success', message:'' }"
         x-on:notify.window="show=true; type=$event.detail.type; message=$event.detail.message; setTimeout(()=>show=false,3500)"
         x-show="show" x-transition class="fixed bottom-5 right-5 z-50 min-w-72">
        <div :class="{ 'bg-emerald-50 border-emerald-400 text-emerald-800': type==='success',
                        'bg-red-50 border-red-400 text-red-800': type==='error',
                        'bg-amber-50 border-amber-400 text-amber-800': type==='warning' }"
             class="flex items-center gap-3 rounded-xl border px-4 py-3 shadow-lg text-sm font-medium">
            <span x-text="message"></span>
        </div>
    </div>

    {{-- Banner environment --}}
    @if($this->environment === 'production' && $this->cfg->is_active)
    <div class="rounded-lg border border-red-300 bg-red-50 dark:bg-red-900/20 dark:border-red-700 p-3 text-sm text-red-700 dark:text-red-300">
        <strong>PRODUCTION aktif.</strong> Data yang dikirim dari halaman ini masuk ke SATUSEHAT sungguhan.
    </div>
    @elseif(! $this->cfg->is_active)
    <div class="rounded-lg border border-amber-300 bg-amber-50 dark:bg-amber-900/20 dark:border-amber-700 p-3 text-sm text-amber-700 dark:text-amber-300">
        Integrasi SATUSEHAT belum aktif. Aktifkan di <a href="{{ route('satusehat.setup') }}" class="underline">Setup IHS</a>.
    </div>
    @endif

    {{-- Pengaturan kirim otomatis --}}
    <div class="card">
        <div class="card-body space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <div class="text-sm font-semibold text-gray-800 dark:text-gray-100">
                        Environment: <span class="font-mono">{{ strtoupper($this->environment) }}</span>
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        Kirim otomatis saat pemeriksaan selesai dan saat diagnosa direvisi. Default mati; pengiriman manual tetap bisa dilakukan dari tabel.
                    </p>
                </div>
                <button type="button" wire:click="simpanPengaturanKirim" wire:loading.attr="disabled" class="btn-primary text-sm">
                    Simpan pengaturan
                </button>
            </div>

            <div class="flex flex-wrap items-center gap-6 text-sm">
                <label class="inline-flex items-center gap-2">
                    <input type="checkbox" wire:model="kirimOtomatis" class="rounded border-gray-300">
                    Kirim otomatis
                </label>

                @if($this->environment === 'production')
                <label class="inline-flex items-center gap-2 text-red-600 dark:text-red-400">
                    <input type="checkbox" wire:model="konfirmasiProduksi" class="rounded border-gray-300">
                    Saya mengerti ini mengirim data pasien sungguhan ke production
                </label>
                @endif
            </div>
        </div>
    </div>

    {{-- Ringkasan --}}
    <div class="grid grid-cols-2 md:grid-cols-6 gap-3">
        @foreach([
            ['label' => 'Kunjungan selesai', 'value' => $this->ringkasan['selesai'], 'color' => 'text-gray-800 dark:text-gray-100'],
            ['label' => 'Encounter terkirim', 'value' => $this->ringkasan['encounter_terkirim'], 'color' => 'text-emerald-600 dark:text-emerald-400'],
            ['label' => 'Gagal', 'value' => $this->ringkasan['gagal'], 'color' => 'text-red-600 dark:text-red-400'],
            ['label' => 'Terblokir master', 'value' => $this->ringkasan['blokir'], 'color' => 'text-amber-600 dark:text-amber-400'],
            ['label' => 'Diagnosa terkirim', 'value' => $this->ringkasan['kondisi_terkirim'].' / '.$this->ringkasan['kondisi_total'], 'color' => 'text-indigo-600 dark:text-indigo-400'],
            ['label' => 'Kelengkapan', 'value' => $this->ringkasan['selesai'] ? round(100 * $this->ringkasan['encounter_terkirim'] / $this->ringkasan['selesai']).'%' : '—', 'color' => 'text-gray-800 dark:text-gray-100'],
        ] as $kartu)
        <div class="card">
            <div class="card-body py-3">
                <div class="text-xs text-gray-500 dark:text-gray-400">{{ $kartu['label'] }}</div>
                <div class="text-xl font-bold {{ $kartu['color'] }}">{{ $kartu['value'] }}</div>
            </div>
        </div>
        @endforeach
    </div>

    {{-- Filter & aksi massal --}}
    <div class="card">
        <div class="card-body">
            <div class="grid grid-cols-1 md:grid-cols-6 gap-3 items-end">
                <div>
                    <label class="form-label">Dari</label>
                    <input type="date" wire:model.live="tanggalMulai" class="form-input">
                </div>
                <div>
                    <label class="form-label">Sampai</label>
                    <input type="date" wire:model.live="tanggalSelesai" class="form-input">
                </div>
                <div>
                    <label class="form-label">Poli</label>
                    <select wire:model.live="poliId" class="form-input">
                        <option value="">Semua poli</option>
                        @foreach($this->polis as $p)
                        <option value="{{ $p->id }}">{{ $p->nama }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label">Dokter</label>
                    <select wire:model.live="dokterId" class="form-input">
                        <option value="">Semua dokter</option>
                        @foreach($this->dokters as $d)
                        <option value="{{ $d->id }}">{{ $d->user->nama }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label class="form-label">Status</label>
                    <select wire:model.live="filterStatus" class="form-input">
                        <option value="">Semua</option>
                        <option value="terkirim">Terkirim</option>
                        <option value="gagal">Gagal</option>
                        <option value="blokir">Terblokir master</option>
                        <option value="belum">Belum dikirim</option>
                        <option value="koreksi">Perlu koreksi</option>
                    </select>
                </div>
                <div>
                    <button type="button" wire:click="kirimUlangGagal" wire:loading.attr="disabled"
                            class="btn-secondary w-full text-sm">
                        Kirim ulang yang gagal (maks. 20)
                    </button>
                </div>
            </div>
        </div>
    </div>

    {{-- Tabel kunjungan --}}
    <div class="card overflow-hidden">
        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50 dark:bg-gray-800/60 text-xs uppercase text-gray-500 dark:text-gray-400">
                    <tr>
                        <th class="px-4 py-2 text-left">Tanggal</th>
                        <th class="px-4 py-2 text-left">Antrean</th>
                        <th class="px-4 py-2 text-left">Pasien</th>
                        <th class="px-4 py-2 text-left">Dokter / Poli</th>
                        <th class="px-4 py-2 text-left">Encounter</th>
                        <th class="px-4 py-2 text-left">Diagnosa</th>
                        <th class="px-4 py-2 text-left">Keterangan</th>
                        <th class="px-4 py-2 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-gray-100 dark:divide-gray-700">
                    @forelse($this->daftarKunjungan as $k)
                        @php
                            $st = $this->statusHalaman[$k->id] ?? ['encounter' => null, 'kondisi_total' => 0, 'kondisi_terkirim' => 0];
                            $enc = $st['encounter'];
                            $label = match (true) {
                                $k->status === 'dibatalkan' => ['Dibatalkan', 'bg-gray-100 text-gray-600'],
                                ! $enc => ['Belum dikirim', 'bg-gray-100 text-gray-600'],
                                $enc->status === 'sent' => ['Terkirim', 'bg-emerald-100 text-emerald-700'],
                                $enc->status === 'failed' => ['Gagal', 'bg-red-100 text-red-700'],
                                $enc->status === 'timeout' => ['Timeout', 'bg-amber-100 text-amber-700'],
                                $enc->status === 'blocked_master' => ['Terblokir', 'bg-amber-100 text-amber-700'],
                                $enc->status === 'perlu_koreksi' => ['Perlu koreksi', 'bg-purple-100 text-purple-700'],
                                default => [$enc->status, 'bg-gray-100 text-gray-600'],
                            };
                            $bisaKirim = $k->status !== 'dibatalkan' && (! $enc || in_array($enc->status, ['failed', 'timeout', 'blocked_master'], true));
                        @endphp
                        <tr class="hover:bg-gray-50 dark:hover:bg-gray-800/40">
                            <td class="px-4 py-2 whitespace-nowrap text-gray-600 dark:text-gray-300">{{ $k->tanggal->format('d/m/Y H:i') }}</td>
                            <td class="px-4 py-2 font-mono text-xs">{{ $k->nomor_antrean }}</td>
                            <td class="px-4 py-2">{{ $k->pasien?->nama }}</td>
                            <td class="px-4 py-2 text-xs text-gray-600 dark:text-gray-300">
                                {{ $k->dokter?->user?->nama ?? '—' }}<br>
                                <span class="text-gray-400">{{ $k->poli?->nama ?? '—' }}</span>
                            </td>
                            <td class="px-4 py-2">
                                <span class="px-2 py-0.5 rounded text-xs font-medium {{ $label[1] }}">{{ $label[0] }}</span>
                            </td>
                            <td class="px-4 py-2 text-xs">
                                @if($st['kondisi_total'] > 0)
                                    {{ $st['kondisi_terkirim'] }} / {{ $st['kondisi_total'] }}
                                @else
                                    <span class="text-gray-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-xs text-gray-500 dark:text-gray-400 max-w-xs truncate" title="{{ $enc?->error_msg }}">
                                {{ $enc?->error_msg ?? '' }}
                            </td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">
                                <button type="button" wire:click="bukaPreview({{ $k->id }})" class="text-xs text-emerald-700 hover:underline mr-3">Payload</button>
                                <button type="button" wire:click="bukaLog({{ $k->id }})" class="text-xs text-indigo-600 hover:underline mr-3">Log</button>
                                @if($bisaKirim)
                                <button type="button" wire:click="kirimUlang({{ $k->id }})" wire:loading.attr="disabled"
                                        class="text-xs text-[#0a3d62] font-semibold hover:underline">Kirim ulang</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-10 text-center text-gray-400">Tidak ada kunjungan selesai dalam rentang ini.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="px-4 py-3 border-t border-gray-100 dark:border-gray-700">
            {{ $this->daftarKunjungan->links() }}
        </div>
    </div>

    {{-- Location ID per poli --}}
    <div class="card">
        <div class="card-header">
            <h3 class="text-sm font-semibold text-gray-800 dark:text-gray-100">Location ID per poli</h3>
            <p class="text-xs text-gray-400">Salin dari dashboard SATUSEHAT untuk environment {{ strtoupper($this->environment) }}. Tanpa ini, kunjungan di poli tersebut tidak bisa dikirim.</p>
        </div>
        <div class="card-body">
            @forelse($this->polis as $p)
            <div class="flex flex-wrap items-center gap-3 py-2 border-b border-gray-100 dark:border-gray-700 last:border-0">
                <div class="w-56 text-sm">{{ $p->nama }} <span class="text-xs text-gray-400">({{ $p->kode }})</span></div>
                <input type="text" wire:model="lokasi.{{ $p->id }}" maxlength="64" placeholder="Location ID"
                       class="form-input font-mono flex-1 min-w-[12rem]">
                <button type="button" wire:click="cekLocation({{ $p->id }})" wire:loading.attr="disabled" wire:target="cekLocation({{ $p->id }})"
                        class="btn-secondary text-xs">Cek ke SATUSEHAT</button>
                <button type="button" wire:click="simpanLocation({{ $p->id }})" wire:loading.attr="disabled"
                        class="btn-secondary text-xs">Simpan</button>
                @if(isset($hasilCekLokasi[$p->id]))
                    @php $cek = $hasilCekLokasi[$p->id]; @endphp
                    <div class="w-full text-xs rounded px-2 py-1 {{ ! $cek['ok'] || ! ($cek['cocok_org'] ?? false) ?'bg-red-50 text-red-700 dark:bg-red-900/20 dark:text-red-300' : 'bg-emerald-50 text-emerald-700 dark:bg-emerald-900/20 dark:text-emerald-300' }}">
                        @if($cek['ok'])
                            <strong>{{ $cek['nama'] }}</strong>@if($cek['status']) · status {{ $cek['status'] }}@endif — {{ $cek['pesan'] }}
                        @else
                            {{ $cek['pesan'] }}
                        @endif
                    </div>
                @endif
            </div>
            @empty
            <p class="text-sm text-gray-400">Belum ada poli aktif.</p>
            @endforelse
        </div>
    </div>

    {{-- Modal pratinjau payload (dry-run, tidak mengirim apa pun) --}}
    @if($previewKunjunganId && $this->pratinjau)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:click.self="tutupPreview">
        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-3xl max-h-[85vh] overflow-y-auto">
            <div class="flex items-center justify-between px-5 py-3 border-b border-gray-200 dark:border-gray-700">
                <div>
                    <h4 class="text-sm font-bold text-gray-900 dark:text-white">Pratinjau payload · {{ strtoupper($this->environment) }}</h4>
                    <p class="text-xs text-gray-500">Hanya tampilan. Tidak ada yang dikirim ke SATUSEHAT.</p>
                </div>
                <button type="button" wire:click="tutupPreview" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <div class="p-5 space-y-4 text-xs">
                @if($this->pratinjau['kurang'])
                    <div class="rounded bg-amber-50 dark:bg-amber-900/20 text-amber-700 dark:text-amber-300 p-3">
                        Belum bisa dikirim: {{ implode(', ', $this->pratinjau['kurang']) }}.
                    </div>
                @elseif($this->pratinjau['error'])
                    <div class="rounded bg-red-50 dark:bg-red-900/20 text-red-700 dark:text-red-300 p-3">
                        Data belum valid: {{ $this->pratinjau['error'] }}
                    </div>
                @else
                    <div>
                        <div class="font-semibold mb-1">Encounter (POST, Mode B)</div>
                        <pre class="whitespace-pre-wrap break-all bg-gray-50 dark:bg-gray-700/50 rounded p-3 text-[11px]">{{ json_encode($this->pratinjau['encounter'], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    </div>
                    @foreach($this->pratinjau['conditions'] as $i => $cond)
                    <div>
                        <div class="font-semibold mb-1">Condition {{ $i + 1 }} (POST setelah Encounter, ID Encounter akan diisi server)</div>
                        <pre class="whitespace-pre-wrap break-all bg-gray-50 dark:bg-gray-700/50 rounded p-3 text-[11px]">{{ json_encode($cond, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    </div>
                    @endforeach
                @endif
            </div>
        </div>
    </div>
    @endif

    {{-- Modal log --}}
    @if($logKunjunganId)
    <div class="fixed inset-0 z-50 flex items-center justify-center bg-black/50 p-4" wire:click.self="tutupLog">
        <div class="bg-white dark:bg-gray-800 rounded-2xl shadow-2xl w-full max-w-3xl max-h-[85vh] overflow-y-auto">
            <div class="flex items-center justify-between px-5 py-3 border-b border-gray-200 dark:border-gray-700">
                <h4 class="text-sm font-bold text-gray-900 dark:text-white">Log pengiriman</h4>
                <button type="button" wire:click="tutupLog" class="text-gray-400 hover:text-gray-600">&times;</button>
            </div>
            <div class="p-5 space-y-2 text-xs">
                @forelse($this->logKunjungan as $log)
                <div class="rounded-lg bg-gray-50 dark:bg-gray-700/50 p-3">
                    <div class="flex flex-wrap gap-2 items-center">
                        <span class="font-mono text-gray-500">{{ $log->created_at->format('d/m/Y H:i:s') }}</span>
                        <span class="font-semibold">{{ $log->resource_type }}</span>
                        <span class="font-mono">{{ $log->method }}</span>
                        <span class="px-1.5 rounded {{ ($log->response_code ?? 0) >= 200 && ($log->response_code ?? 0) < 300 ? 'bg-emerald-100 text-emerald-700' : 'bg-red-100 text-red-700' }}">
                            HTTP {{ $log->response_code ?? '—' }}
                        </span>
                        <span class="text-gray-500">{{ $log->response_ringkas['kategori'] ?? '' }}</span>
                        <span class="text-gray-400">percobaan ke-{{ $log->attempt }}</span>
                    </div>
                    @if(!empty($log->response_ringkas['pesan']))
                    <div class="mt-1 text-red-600 dark:text-red-400">{{ $log->response_ringkas['pesan'] }}</div>
                    @endif
                    <details class="mt-1">
                        <summary class="cursor-pointer text-gray-500">Ringkasan request</summary>
                        <pre class="mt-1 whitespace-pre-wrap break-all text-[11px]">{{ json_encode($log->request_ringkas, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                    </details>
                </div>
                @empty
                <p class="text-gray-400">Belum ada log untuk kunjungan ini.</p>
                @endforelse
            </div>
        </div>
    </div>
    @endif

    {{-- Paket per pasien (tahap 5). Komponen dipanggil dengan nama kelas lengkap, lihat catatan di atas. --}}
    @can('satusehat.kirim')
        @livewire(\App\Livewire\SatuSehat\PaketPasien::class)
    @endcan
</div>
