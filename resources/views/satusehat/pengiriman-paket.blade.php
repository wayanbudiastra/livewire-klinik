<x-app-layout>
    <x-slot name="title">Pengiriman Paket — SatuSehat</x-slot>

    <div class="page-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Pengiriman Paket</h1>
                <p class="page-subtitle">Bangun paket per pasien (Encounter, diagnosa, dan pemeriksaan fisik), lalu kirim berurutan ke SatuSehat</p>
            </div>
        </div>
        {{-- Class disebut langsung, lihat catatan di satusehat/pengiriman-data.blade.php. --}}
        @livewire(\App\Livewire\SatuSehat\PaketPasien::class)
    </div>
</x-app-layout>
