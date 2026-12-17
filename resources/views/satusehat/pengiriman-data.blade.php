<x-app-layout>
    <x-slot name="title">Pengiriman Data — SatuSehat</x-slot>

    <div class="page-content">
        <div class="page-header">
            <div>
                <h1 class="page-title">Pengiriman Data</h1>
                <p class="page-subtitle">Kirim Encounter dan Condition (diagnosa) pemeriksaan ke platform SatuSehat Kementerian Kesehatan RI</p>
            </div>
        </div>
        {{-- Class disebut langsung, bukan lewat nama komponen. Livewire mengubah nama
             "satusehat.pengiriman-data" menjadi namespace "Satusehat" (h kecil), yang
             tidak ditemukan di Linux karena folder aslinya "SatuSehat". --}}
        @livewire(\App\Livewire\SatuSehat\PengirimanData::class)
    </div>
</x-app-layout>
