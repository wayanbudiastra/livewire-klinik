<?php

namespace App\Livewire\Pemeriksaan;

use App\Models\AsesmenPerawat;
use App\Models\Kunjungan;
use App\Services\KunjunganService;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;
use Livewire\Component;

class DetailPemeriksaan extends Component
{
    #[Url]
    public ?int $kunjunganId = null;

    public string $activeSection = 'identitas';

    // Vitals & asesmen
    public string $beratBadan    = '';
    public string $tinggiBadan   = '';
    public string $tekananDarah  = '';
    // Sistolik dan diastolik diisi terpisah. $tekananDarah dihitung dari keduanya.
    public string $tekananSistolik  = '';
    public string $tekananDiastolik = '';
    public string $nadi          = '';
    public string $frekuensiNapas = '';
    public string $suhu          = '';
    public string $saturasi      = '';
    public string $gds           = '';
    public string $anamnesisAwal = '';

    // Kunjungan fields
    public string $asalKedatangan = '';
    public string $catatanPenting = '';

    public function mount(): void
    {
        if ($this->kunjunganId) {
            $this->loadData();
        }
    }

    public function updatedKunjunganId(): void
    {
        $this->loadData();
        $this->activeSection = 'identitas';
    }

    /** Dipicu dari link "Kelola Resep" di SOAP Note Planning -- lihat SoapNote::keTabMedication(). */
    #[On('switch-section')]
    public function switchSection(string $section): void
    {
        $this->activeSection = $section;
    }

    private function loadData(): void
    {
        $k = Kunjungan::with('asesmenPerawat')->find($this->kunjunganId);
        if (! $k) return;

        $this->asalKedatangan = $k->asal_kedatangan ?? '';
        $this->catatanPenting = $k->catatan_penting ?? '';

        if ($k->asesmenPerawat) {
            $a = $k->asesmenPerawat;
            $this->beratBadan   = $a->berat_badan   ? (string) $a->berat_badan   : '';
            $this->tinggiBadan  = $a->tinggi_badan  ? (string) $a->tinggi_badan  : '';
            // Data lama yang hanya punya string tekanan_darah dipecah untuk ditampilkan di dua input.
            [$sis, $dia] = $a->tekanan_sistolik !== null
                ? [$a->tekanan_sistolik, $a->tekanan_diastolik]
                : AsesmenPerawat::pecahTekanan($a->tekanan_darah);
            $this->tekananSistolik = $sis !== null ? (string) $sis : '';
            $this->tekananDiastolik = $dia !== null ? (string) $dia : '';
            $this->tekananDarah = $a->tekanan_darah ?? '';
            $this->nadi         = $a->nadi          ? (string) $a->nadi          : '';
            $this->frekuensiNapas = $a->frekuensi_napas ? (string) $a->frekuensi_napas : '';
            $this->suhu       = $a->suhu          ? (string) $a->suhu          : '';
            $this->saturasi     = $a->saturasi      ? (string) $a->saturasi      : '';
            $this->gds          = $a->gds           ? (string) $a->gds           : '';
            $this->anamnesisAwal = $a->anamnesis_awal ?? '';
        }

        // Kalau perawat belum isi Anamnesis/Keluhan Utama, pre-fill dari
        // keluhan yang sudah dicatat petugas saat pendaftaran (kunjungan.keluhan)
        // -- supaya tidak perlu diketik ulang. Tetap bisa diedit/dilengkapi
        // perawat sebelum disimpan, bukan field read-only.
        if (!$this->anamnesisAwal && $k->keluhan) {
            $this->anamnesisAwal = $k->keluhan;
        }
    }

    #[Computed]
    public function kunjungan()
    {
        if (! $this->kunjunganId) return null;
        return Kunjungan::with([
            'pasien',
            'dokter.user:id,nama',
            'poli:id,nama',
            'asesmenPerawat',
            'appointment:id,kode_booking',
        ])->find($this->kunjunganId);
    }

    #[Computed]
    public function riwayatKunjungan()
    {
        if (! $this->kunjungan) return collect();
        return Kunjungan::with(['dokter.user:id,nama', 'poli:id,nama', 'asesmenPerawat'])
            ->where('pasien_id', $this->kunjungan->pasien_id)
            ->where('id', '!=', $this->kunjunganId)
            ->whereIn('status', ['selesai', 'dibatalkan'])
            ->latest('tanggal')
            ->limit(20)
            ->get();
    }

    public function getBmi(): ?float
    {
        $bb = (float) $this->beratBadan;
        $tb = (float) $this->tinggiBadan;
        if ($bb > 0 && $tb > 0) {
            $tbMeter = $tb / 100;
            return round($bb / ($tbMeter * $tbMeter), 1);
        }
        return null;
    }

    public function getBmiLabel(): string
    {
        $bmi = $this->getBmi();
        if ($bmi === null) return '';
        if ($bmi < 18.5) return 'Kurus';
        if ($bmi < 25.0) return 'Normal';
        if ($bmi < 30.0) return 'Gemuk';
        return 'Obesitas';
    }

    public function simpanVitals(KunjunganService $service): void
    {
        $this->authorize('asesmen.edit');

        try {
            $this->persistVitals($service);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Error validasi field (beratBadan dst.) dilempar ulang supaya
            // tampil di bawah input; error dari service (TTV sudah final)
            // ditampilkan sebagai notifikasi.
            if (! isset($e->errors()['id'])) throw $e;
            $this->dispatch('notify', type: 'error', message: $e->errors()['id'][0]);
            return;
        }

        unset($this->kunjungan);
        $this->dispatch('notify', type: 'success', message: 'Data vital & asesmen berhasil disimpan.');
    }

    public function updatedTekananSistolik(): void
    {
        $this->tekananDarah = (string) AsesmenPerawat::gabungTekanan(
            $this->tekananSistolik !== '' ? (int) $this->tekananSistolik : null,
            $this->tekananDiastolik !== '' ? (int) $this->tekananDiastolik : null,
        );
    }

    public function updatedTekananDiastolik(): void
    {
        $this->updatedTekananSistolik();
    }

    private function persistVitals(KunjunganService $service): void
    {
        $this->validate([
            'beratBadan'  => 'nullable|numeric|min:1|max:500',
            'tinggiBadan' => 'nullable|numeric|min:1|max:300',
            'tekananSistolik'  => 'nullable|integer|min:40|max:300',
            'tekananDiastolik' => 'nullable|integer|min:20|max:200',
            'nadi'        => 'nullable|integer|min:1|max:300',
            'frekuensiNapas' => 'nullable|integer|min:1|max:100',
            'suhu'        => 'nullable|numeric|min:30|max:45',
            'saturasi'    => 'nullable|integer|min:1|max:100',
            'gds'         => 'nullable|numeric|min:0|max:9999',
        ]);

        // Sistolik dan diastolik harus diisi berdua, dan sistolik harus lebih besar.
        $sis = $this->tekananSistolik !== '' ? (int) $this->tekananSistolik : null;
        $dia = $this->tekananDiastolik !== '' ? (int) $this->tekananDiastolik : null;
        if (($sis === null) !== ($dia === null)) {
            throw ValidationException::withMessages([
                'tekananDiastolik' => 'Tekanan darah harus diisi sistolik dan diastolik.',
            ]);
        }
        if ($sis !== null && $sis <= $dia) {
            throw ValidationException::withMessages([
                'tekananSistolik' => 'Sistolik harus lebih besar dari diastolik.',
            ]);
        }

        $service->simpanAsesmen($this->kunjunganId, [
            'berat_badan'    => $this->beratBadan   ?: null,
            'tinggi_badan'   => $this->tinggiBadan  ?: null,
            'tekanan_sistolik'  => $sis,
            'tekanan_diastolik' => $dia,
            'tekanan_darah'  => AsesmenPerawat::gabungTekanan($sis, $dia),
            'nadi'           => $this->nadi         ?: null,
            'frekuensi_napas' => $this->frekuensiNapas ?: null,
            'suhu'           => $this->suhu         ?: null,
            'saturasi'       => $this->saturasi     ?: null,
            'gds'            => $this->gds          ?: null,
            'anamnesis_awal' => $this->anamnesisAwal ?: null,
        ]);

        Kunjungan::where('id', $this->kunjunganId)->update([
            'asal_kedatangan' => $this->asalKedatangan ?: null,
            'catatan_penting' => $this->catatanPenting ?: null,
        ]);
    }

    public function batalkanRegistrasi(KunjunganService $service): void
    {
        $this->authorize('kunjungan.edit');

        try {
            $service->cancelKunjungan($this->kunjunganId);
            unset($this->kunjungan);
            $this->dispatch('notify', type: 'success', message: 'Registrasi berhasil dibatalkan.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('notify', type: 'error', message: $e->errors()[array_key_first($e->errors())][0]);
        }
    }

    public function selesaiPemeriksaan(KunjunganService $service): void
    {
        $this->authorize('kunjungan.edit');

        try {
            $service->selesaiPemeriksaan($this->kunjunganId);
            unset($this->kunjungan);
            // Pesan sebelumnya "Pasien siap diperiksa dokter" tidak nyambung
            // dengan aksinya sendiri (status kunjungan ini justru berubah
            // jadi 'selesai', bukan status antara "siap diperiksa dokter").
            $this->dispatch('notify', type: 'success', message: 'Pemeriksaan selesai.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('notify', type: 'error', message: $e->errors()[array_key_first($e->errors())][0]);
        }
    }

    // ── Finalisasi Tanda Vital ──────────────────────────────────

    /**
     * Perawat mengunci tanda vital -- begitu dikunci, kasir sudah boleh
     * memproses pembayaran tanpa menunggu dokter memfinalisasi SOAP Note.
     * Sejak 2026-11-09 (keputusan kebijakan klinik).
     */
    public function finalisasiTtv(KunjunganService $service): void
    {
        // asesmen.edit dimiliki perawat & dokter (lihat RolePermissionSeeder)
        // -- keduanya boleh mengunci TTV.
        $this->authorize('asesmen.edit');

        try {
            // Simpan dulu isian form terbaru -- jangan sampai yang terkunci
            // adalah data lama karena perawat langsung klik Finalisasi tanpa
            // Simpan. Dilewati kalau TTV sudah final (simpanAsesmen menolak).
            $sudahFinal = (bool) \App\Models\AsesmenPerawat::where('kunjungan_id', $this->kunjunganId)
                ->value('is_final');
            if (! $sudahFinal) {
                $this->persistVitals($service);
            }

            $service->finalisasiTtv($this->kunjunganId);
            unset($this->kunjungan);
            $this->dispatch('notify', type: 'success', message: 'Tanda vital berhasil difinalisasi. Kasir sudah boleh memproses pembayaran.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            // Error validasi field (beratBadan dst.) dilempar ulang supaya
            // tampil di bawah input masing-masing.
            if (! isset($e->errors()['id'])) throw $e;
            $this->dispatch('notify', type: 'error', message: $e->errors()['id'][0]);
        }
    }

    /**
     * Buka kunci TTV supaya bisa dikoreksi (jika belum ada pembayaran).
     */
    public function bukaFinalisasiTtv(KunjunganService $service): void
    {
        $this->authorize('asesmen.edit');

        try {
            $service->bukaFinalisasiTtv($this->kunjunganId);
            unset($this->kunjungan);
            $this->dispatch('notify', type: 'success', message: 'Finalisasi tanda vital sudah dibuka -- Anda dapat mengubah data vital sekarang.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->dispatch('notify', type: 'error', message: $e->errors()[array_key_first($e->errors())][0]);
        }
    }

    public function render()
    {
        return view('livewire.pemeriksaan.detail-pemeriksaan');
    }
}
