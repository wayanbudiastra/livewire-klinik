<x-app-layout>
    <x-slot name="title">Mapping KFA</x-slot>

    <div class="page-header">
        <div>
            <h1 class="page-title">Mapping KFA</h1>
            <p class="page-subtitle">Menghubungkan obat dengan kode Kamus Farmasi dan Alat Kesehatan (KFA).</p>
        </div>
        <a href="{{ route('farmasi.stok.index') }}" class="btn-secondary whitespace-nowrap">Kembali ke Stok Obat &amp; Alkes</a>
    </div>

    @if ($barang)
        @livewire(\App\Livewire\Farmasi\KfaMappingForm::class, ['barangId' => $barang->id])
    @else
        <div class="card">
            <div class="card-body text-sm text-gray-600 dark:text-gray-300">
                Pilih obat dari tab Stok Obat &amp; Alkes, lalu klik tombol KFA di barisnya.
            </div>
        </div>
    @endif
</x-app-layout>
