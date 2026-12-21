<x-app-layout>
    <x-slot name="title">Mapping KFA</x-slot>

    <div class="page-header">
        <div>
            <h1 class="page-title">Mapping KFA</h1>
            <p class="page-subtitle">Menghubungkan barang obat dan alat kesehatan dengan kode Kamus Farmasi dan Alat Kesehatan (KFA).</p>
        </div>
        <a href="{{ route('inventory.index') }}" class="btn-secondary whitespace-nowrap">Kembali ke Master Barang</a>
    </div>

    <div class="card">
        <div class="card-body space-y-3 text-sm text-gray-600 dark:text-gray-300">
            @if ($barang)
                <p>Obat yang dipilih: <span class="font-semibold text-gray-800 dark:text-gray-100">{{ $barang->nama }}</span> ({{ $barang->kode }})</p>
            @endif
            <p class="font-medium">Halaman ini masih dalam persiapan.</p>
            <p>
                Mapping akan aktif setelah template KFA disiapkan. Belum ada barang yang dihubungkan dengan kode KFA,
                dan tidak ada data barang yang diubah dari halaman ini.
            </p>
        </div>
    </div>
</x-app-layout>
