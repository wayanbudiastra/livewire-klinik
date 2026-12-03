<?php

namespace App\Livewire\Pengaturan\Dokter;

use App\Models\ConfigSatuSehat;
use App\Models\Dokter;
use App\Services\SatuSehat\SatuSehatIhsService;
use Illuminate\Validation\Rule;
use Livewire\Component;

class DokterIhsForm extends Component
{
    public int    $dokterId;
    public string $nik = '';

    public function mount(int $dokterId): void
    {
        $this->dokterId = $dokterId;
        $dokter         = Dokter::find($dokterId);
        $this->nik      = $dokter?->nik ?? '';
    }

    public function simpanNik(): void
    {
        // Sebelumnya cuma 'max:16' tanpa 'size:16' -- NIK kurang dari 16
        // digit lolos validasi di sini, baru ketahuan salah setelah
        // SatuSehat membalas "tidak ditemukan", bukan ditolak dari awal.
        // Juga belum ada pengecekan keunikan, padahal NIK (DokterProfilForm)
        // sudah menerapkannya -- dua dokter bisa tersimpan dengan NIK yang
        // sama tanpa ditolak sistem.
        $this->validate([
            'nik' => ['nullable', 'string', 'size:16', 'regex:/^\d{16}$/',
                      Rule::unique('dokter', 'nik')->ignore($this->dokterId)],
        ], [
            'nik.size'   => 'NIK harus tepat 16 digit.',
            'nik.regex'  => 'NIK hanya boleh berisi angka.',
            'nik.unique' => 'NIK sudah digunakan dokter lain.',
        ]);

        Dokter::where('id', $this->dokterId)
            ->update(['nik' => $this->nik ?: null]);

        $this->dispatch('notify', type: 'success', message: 'NIK berhasil disimpan.');
    }

    public function fetchIhs(): void
    {
        if (! ConfigSatuSehat::aktif()) {
            $this->dispatch('notify', type: 'error', message: 'Integrasi SatuSehat belum diaktifkan.');
            return;
        }

        $dokter = Dokter::findOrFail($this->dokterId);

        try {
            $hasil = app(SatuSehatIhsService::class)->fetchDokter($dokter);

            if ($hasil['status'] === 'ditemukan') {
                $this->dispatch('notify', type: 'success', message: "IHS ditemukan: {$hasil['ihs_id']}");
            } else {
                // 'tidak_ditemukan' bukan kegagalan sistem -- lihat catatan
                // yang sama di PasienTable::fetchIhsSatu().
                $tipe = $hasil['status'] === 'tidak_ditemukan' ? 'warning' : 'error';
                $this->dispatch('notify', type: $tipe, message: $hasil['pesan']);
            }
        } catch (\RuntimeException $e) {
            $this->dispatch('notify', type: 'error', message: $e->getMessage());
        }
    }

    public function render()
    {
        $dokter = Dokter::find($this->dokterId);

        return view('livewire.pengaturan.dokter.dokter-ihs-form', [
            'dokter'         => $dokter,
            'satusehatAktif' => ConfigSatuSehat::aktif(),
            'environment'    => ConfigSatuSehat::config()->environment ?? 'sandbox',
            'baseUrl'        => ConfigSatuSehat::config()->getBaseUrl(),
        ]);
    }
}
