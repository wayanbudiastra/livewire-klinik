<?php

namespace App\Livewire\Pemeriksaan;

use App\Models\AsesmenPerawat;
use App\Models\IcdDiagnosis;
use App\Models\PasienAlergi;
use App\Models\Kunjungan;
use App\Models\SoapLampiran as SoapLampiranModel;
use App\Models\SoapNote as SoapNoteModel;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;
use Livewire\WithFileUploads;

class SoapNote extends Component
{
    use WithFileUploads;

    /** Kolom isi SOAP yang dicatat before/after tiap revisi ke activity_log. */
    private const KOLOM_ISI = [
        's_chief_complaint', 's_hpi', 's_past_medical', 's_past_surgical', 's_allergies', 's_other',
        'o_physical_exam', 'o_supporting_examination',
        'icd_codes', 'a_primary_diagnosis', 'a_differential_diagnosis',
        'p_treatment', 'p_advice', 'p_transportation', 'p_escort', 'p_notes',
    ];

    /**
     * Kolom TTV di asesmen_perawat yang ikut dicatat before/after saat
     * revisi. TTV disimpan di tabel terpisah (asesmen_perawat), bukan di
     * soap_note, jadi jejaknya dicatat sendiri -- lihat simpanRevisi().
     */
    private const KOLOM_TTV = [
        'berat_badan', 'tinggi_badan', 'tekanan_darah', 'nadi', 'frekuensi_napas', 'suhu', 'saturasi', 'gds',
    ];

    public int $kunjunganId;

    public string $activeSection = 's';

    // ── Subjective ────────────────────────────────────────────
    /** Keluhan singkat -- default terisi dari asesmen_perawat.anamnesis_awal / kunjungan.keluhan, bisa diedit. */
    public string $sChiefComplaint = '';
    public string $sHpi           = '';
    public string $sPastMedical   = '';
    public string $sPastSurgical  = '';
    public string $sAllergies     = '';
    /** Centang "Tidak Ada Alergi": alergi_status = tidak_ada. Wajib dipilih jika tidak ada alergi tercatat. */
    public bool $tidakAdaAlergi   = false;
    public string $sOther         = '';

    // ── Objective (vitals auto dari asesmen) ─────────────────
    public string $oPhysicalExam  = '';
    public string $oSupportingExamination = '';

    // ── Assessment ────────────────────────────────────────────
    public string $searchIcd      = '';
    public array  $diagnoses      = [];
    public string $aPrimaryDiagnosis      = '';
    public string $aDifferentialDiagnosis = '';

    // ── Planning ──────────────────────────────────────────────
    public string $pTreatment      = '';
    public string $pAdvice         = '';
    public string $pTransportation = ''; // '', fit_to_fly, not_fit_to_fly
    public string $pEscort         = ''; // '', medical_escort, non_medical_escort, no_escort
    public string $pNotes          = '';

    // ── State ─────────────────────────────────────────────────
    public bool   $isFinal        = false;
    public ?int   $soapId         = null;

    // ── Revisi (setelah finalisasi, khusus role dokter) ───────
    public bool   $sedangRevisi     = false;
    public bool   $showRevisiPrompt = false;
    public string $alasanRevisi     = '';

    // ── TTV (Tanda Vital) — bisa direvisi saat sedang revisi SOAP ──
    public string $beratBadan      = '';
    public string $tinggiBadan     = '';
    public string $tekananDarah    = '';
    public string $nadi            = '';
    public string $frekuensiNapas  = '';
    public string $suhu            = '';
    public string $saturasi        = '';
    public string $gds             = '';

    // ── Lampiran (foto luka, hasil jahitan, radiologi, dll) ───
    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $lampiranBaru = null;
    public string $kategoriLampiran   = '';
    public string $keteranganLampiran = '';

    public function mount(): void
    {
        // Sebelumnya TIDAK ADA pengecekan otorisasi sama sekali di sini --
        // halaman /pemeriksaan cuma digerbang permission asesmen.view, yang
        // dimiliki dokter MAUPUN perawat, padahal permission soap.view/
        // create/edit sudah ada khusus utk membatasi SOAP Note ke dokter.
        // Perawat (asesmen.view tanpa soap.*) sebelumnya bisa buka tab
        // Medical Notes dan bahkan memfinalisasi SOAP Note dokter.
        $this->authorize('soap.view');

        $this->loadExisting();
        $this->loadTtv();
        $this->autoFillAllergies();
        $this->autoFillChiefComplaint();
    }

    private function loadExisting(): void
    {
        $soap = SoapNoteModel::where('kunjungan_id', $this->kunjunganId)->first();
        if (! $soap) return;

        $this->soapId       = $soap->id;
        $this->isFinal      = $soap->is_final;

        $this->sChiefComplaint = $soap->s_chief_complaint ?? '';
        // s_hpi baru -- fallback ke s_cc_hpi (kolom lama, gabungan) utk
        // rekam medis yang dibuat sebelum field ini dipisah.
        $this->sHpi           = $soap->s_hpi ?? $soap->s_cc_hpi ?? '';
        $this->sPastMedical  = $soap->s_past_medical  ?? '';
        $this->sPastSurgical = $soap->s_past_surgical ?? '';
        $this->sAllergies    = $soap->s_allergies     ?? '';
        $this->tidakAdaAlergi = ($soap->alergi_status ?? null) === 'tidak_ada';
        $this->sOther        = $soap->s_other         ?? '';

        $this->oPhysicalExam          = $soap->o_physical_exam         ?? '';
        $this->oSupportingExamination = $soap->o_supporting_examination ?? '';

        $this->diagnoses             = $soap->icd_codes              ?? [];
        $this->aPrimaryDiagnosis     = $soap->a_primary_diagnosis    ?? '';
        $this->aDifferentialDiagnosis = $soap->a_differential_diagnosis ?? '';

        $this->pTreatment       = $soap->p_treatment      ?? '';
        $this->pAdvice          = $soap->p_advice         ?? '';
        $this->pTransportation  = $soap->p_transportation ?? '';
        $this->pEscort          = $soap->p_escort         ?? '';
        $this->pNotes           = $soap->p_notes          ?? '';
    }

    /** TTV ikut di-load ke form supaya bisa direvisi bareng SOAP -- sumber datanya tetap asesmen_perawat. */
    private function loadTtv(): void
    {
        $asesmen = AsesmenPerawat::where('kunjungan_id', $this->kunjunganId)->first();
        if (! $asesmen) return;

        $this->beratBadan      = $this->formatAngka($asesmen->berat_badan);
        $this->tinggiBadan     = $this->formatAngka($asesmen->tinggi_badan);
        $this->tekananDarah    = $asesmen->tekanan_darah ?? '';
        $this->nadi            = $this->formatAngka($asesmen->nadi);
        $this->frekuensiNapas  = $this->formatAngka($asesmen->frekuensi_napas);
        $this->suhu            = $this->formatAngka($asesmen->suhu);
        $this->saturasi        = $this->formatAngka($asesmen->saturasi);
        $this->gds             = $this->formatAngka($asesmen->gds);
    }

    /**
     * Cast decimal di AsesmenPerawat mengembalikan "98.0"/"65.50" -- nol di
     * belakang koma dibuang, kalau tidak "98.0" gagal rule integer saturasi
     * di simpanRevisi() walau dokter tidak menyentuh field TTV sama sekali.
     */
    private function formatAngka($nilai): string
    {
        if ($nilai === null || $nilai === '') return '';
        $s = (string) $nilai;
        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    private function autoFillAllergies(): void
    {
        if ($this->sAllergies) return;
        $kunjungan = Kunjungan::with('pasien:id,alergi')->find($this->kunjunganId);
        if ($kunjungan?->pasien?->alergi) {
            $this->sAllergies = $kunjungan->pasien->alergi;
        }
    }

    /**
     * Kalau dokter belum isi Chief Complaint, pre-fill dari rantai yang
     * sudah ada: Anamnesis/Keluhan Utama perawat (asesmen_perawat.
     * anamnesis_awal, yang sendiri sudah auto-terisi dari kunjungan.keluhan
     * saat pendaftaran -- lihat DetailPemeriksaan::loadData()) atau kalau
     * itu juga kosong, langsung dari kunjungan.keluhan. Tetap bisa diedit,
     * bukan field read-only.
     */
    private function autoFillChiefComplaint(): void
    {
        if ($this->sChiefComplaint) return;

        $kunjungan = Kunjungan::with('asesmenPerawat')->find($this->kunjunganId);
        $this->sChiefComplaint = $kunjungan?->asesmenPerawat?->anamnesis_awal
            ?: $kunjungan?->keluhan
            ?: '';
    }

    #[Computed]
    public function kunjungan()
    {
        return Kunjungan::with(['pasien:id,nama,alergi', 'asesmenPerawat'])->find($this->kunjunganId);
    }

    /** Model SoapNote tersimpan saat ini -- dipakai buat tampilkan info revisi (revised_by, revision_count, dst) di header. */
    #[Computed]
    public function soapModel(): ?SoapNoteModel
    {
        if (! $this->soapId) return null;
        return SoapNoteModel::with('revisedBy:id,nama')->find($this->soapId);
    }

    #[Computed]
    public function icdSuggestions()
    {
        if (strlen($this->searchIcd) < 2) return collect();
        return IcdDiagnosis::search($this->searchIcd);
    }

    #[Computed]
    public function vitals(): array
    {
        $a = $this->kunjungan?->asesmenPerawat;
        if (! $a) return [];

        $bmi = null;
        if ($a->berat_badan && $a->tinggi_badan) {
            $tb  = $a->tinggi_badan / 100;
            $bmi = round($a->berat_badan / ($tb * $tb), 1);
        }

        return array_filter([
            'BB'    => $a->berat_badan  ? $a->berat_badan.' kg'   : null,
            'TB'    => $a->tinggi_badan ? $a->tinggi_badan.' cm'  : null,
            'BMI'   => $bmi             ? (string) $bmi            : null,
            'TD'    => $a->tekanan_darah ?: null,
            'Nadi'  => $a->nadi         ? $a->nadi.' bpm'         : null,
            'RR'    => $a->frekuensi_napas ? $a->frekuensi_napas.' x/mnt' : null,
            'Suhu'  => $a->suhu         ? $a->suhu.'°C'           : null,
            'SpO2'  => $a->saturasi     ? $a->saturasi.'%'        : null,
            'GDS'   => $a->gds          ? $a->gds.' mg/dL'        : null,
        ]);
    }

    /**
     * Ringkasan obat yang sudah diresepkan (dari modul Resep/Medication) --
     * read-only di sini, sesuai keputusan user: SOAP Planning cuma
     * menampilkan, bukan input ulang. Hanya resep yang sudah is_locked
     * (dikunci/di-charge) yang dihitung, sama seperti pola di
     * SuratKeteranganService::buildDataResumeMedis().
     */
    #[Computed]
    public function resepSummary()
    {
        $kunjungan = Kunjungan::with(['resep.itemResep.barang', 'resep.racikan.bahanRacikan.barang'])
            ->find($this->kunjunganId);

        $ringkasan = collect();
        foreach ($kunjungan?->resep->where('is_locked', true) ?? [] as $resep) {
            foreach ($resep->itemResep as $ir) {
                $ringkasan->push([
                    'nama'         => $ir->barang->nama ?? '-',
                    'aturan_pakai' => $ir->aturan_pakai ?? '-',
                    'jumlah'       => $ir->jumlah,
                    'satuan'       => $ir->barang->satuan ?? '-',
                ]);
            }
            foreach ($resep->racikan as $racikan) {
                $ringkasan->push([
                    'nama'         => $racikan->nama_racikan . ' (racikan)',
                    'aturan_pakai' => $racikan->aturan_pakai ?? '-',
                    'jumlah'       => 1,
                    'satuan'       => 'racikan',
                ]);
            }
        }

        return $ringkasan;
    }

    /** Pindah ke tab Medication di DetailPemeriksaan -- dipicu dari link "Kelola Resep" di Planning. */
    public function keTabMedication(): void
    {
        $this->dispatch('switch-section', section: 'obat');
    }

    /**
     * Lampiran dokumen/foto (foto luka, hasil jahitan, radiologi, dll --
     * permintaan user). Ditautkan ke kunjungan_id, jadi bisa diupload
     * kapan saja terlepas dari status finalisasi SOAP Note.
     */
    #[Computed]
    public function daftarLampiran()
    {
        return SoapLampiranModel::with('uploader:id,nama')
            ->where('kunjungan_id', $this->kunjunganId)
            ->latest()
            ->get();
    }

    public function uploadLampiran(): void
    {
        $this->validate([
            'lampiranBaru'     => ['required', 'file', 'mimes:jpg,jpeg,pdf', 'max:1024'],
            'kategoriLampiran' => ['required', 'in:' . implode(',', array_keys(SoapLampiranModel::opsiKategori()))],
        ], [
            'lampiranBaru.required'     => 'Pilih file terlebih dahulu.',
            'lampiranBaru.mimes'        => 'File harus berformat JPEG atau PDF.',
            'lampiranBaru.max'          => 'Ukuran file maksimal 1 MB.',
            'kategoriLampiran.required' => 'Pilih kategori dokumen terlebih dahulu.',
        ]);

        $path = $this->lampiranBaru->store("lampiran-soap/{$this->kunjunganId}", 'local');

        $lampiran = SoapLampiranModel::create([
            'kunjungan_id' => $this->kunjunganId,
            'kategori'     => $this->kategoriLampiran,
            'nama_file'    => $this->lampiranBaru->getClientOriginalName(),
            'path'         => $path,
            'mime_type'    => $this->lampiranBaru->getMimeType(),
            'ukuran'       => $this->lampiranBaru->getSize(),
            'keterangan'   => $this->keteranganLampiran ?: null,
            'uploaded_by'  => auth()->id(),
        ]);

        activity('soap_lampiran')
            ->performedOn($lampiran)
            ->causedBy(auth()->user())
            ->withProperties(['kategori' => $lampiran->kategori, 'nama_file' => $lampiran->nama_file])
            ->log('Lampiran SOAP Note diupload');

        $this->reset(['lampiranBaru', 'kategoriLampiran', 'keteranganLampiran']);
        unset($this->daftarLampiran);
        $this->dispatch('notify', type: 'success', message: 'Lampiran berhasil diupload.');
    }

    public function hapusLampiran(int $id): void
    {
        $lampiran = SoapLampiranModel::where('kunjungan_id', $this->kunjunganId)->findOrFail($id);

        Storage::disk('local')->delete($lampiran->path);

        activity('soap_lampiran')
            ->performedOn($lampiran)
            ->causedBy(auth()->user())
            ->withProperties(['kategori' => $lampiran->kategori, 'nama_file' => $lampiran->nama_file])
            ->log('Lampiran SOAP Note dihapus');

        $lampiran->delete();

        unset($this->daftarLampiran);
        $this->dispatch('notify', type: 'success', message: 'Lampiran berhasil dihapus.');
    }

    /** Field sedang bisa diedit sekarang? (belum final, ATAU final tapi lagi mode revisi). */
    public function isLocked(): bool
    {
        return $this->isFinal && ! $this->sedangRevisi;
    }

    /** Jumlah alergi terstruktur yang sudah tercatat di kunjungan ini (semua status). */
    private function jumlahAlergi(): int
    {
        return PasienAlergi::where('kunjungan_id', $this->kunjunganId)->count();
    }

    /** Nilai alergi_status untuk disimpan: ada jika ada catatan alergi, tidak_ada jika dicentang. */
    private function alergiStatus(): ?string
    {
        if ($this->jumlahAlergi() > 0) {
            return 'ada';
        }

        return $this->tidakAdaAlergi ? 'tidak_ada' : null;
    }

    /**
     * SOAP hanya boleh disimpan jika ada alergi tercatat, atau pasien memang tidak punya alergi
     * (centang "Tidak Ada Alergi"). Keduanya tidak boleh terjadi bersamaan.
     */
    private function pastikanAlergiTerisi(): bool
    {
        $jumlah = $this->jumlahAlergi();

        if ($jumlah > 0 && $this->tidakAdaAlergi) {
            $this->dispatch('notify', type: 'error', message: 'Sudah ada alergi tercatat. Hapus centang "Tidak Ada Alergi" dulu.');

            return false;
        }

        if ($jumlah === 0 && ! $this->tidakAdaAlergi) {
            $this->dispatch('notify', type: 'error', message: 'Isi alergi pasien, atau centang "Tidak Ada Alergi" sebelum menyimpan SOAP.');

            return false;
        }

        return true;
    }

    public function updatedTidakAdaAlergi(bool $value): void
    {
        if ($this->isLocked()) {
            return;
        }

        if ($value && $this->jumlahAlergi() > 0) {
            $this->tidakAdaAlergi = false;
            $this->dispatch('notify', type: 'error', message: 'Sudah ada alergi tercatat, centang "Tidak Ada Alergi" tidak bisa dipakai.');

            return;
        }

        // Saat tidak dicentang, form alergi langsung terbuka supaya alergi bisa diisi.
        if (! $value) {
            $this->dispatch('buka-dialog-alergi');
        }
    }

    /** Dipanggil dialog alergi setelah alergi ditambah: centang tidak lagi berlaku. */
    #[On('alergi-berubah')]
    public function alergiBerubah(): void
    {
        if ($this->jumlahAlergi() > 0) {
            $this->tidakAdaAlergi = false;
        }
    }

    public function addDiagnosis(string $kode, string $nama): void
    {
        if ($this->isLocked()) return;

        // Cegah duplikat
        foreach ($this->diagnoses as $d) {
            if ($d['kode'] === $kode) {
                $this->searchIcd = '';
                return;
            }
        }

        $this->diagnoses[] = [
            'kode'       => $kode,
            'nama'       => $nama,
            'is_primary' => count($this->diagnoses) === 0,
        ];

        $this->searchIcd = '';
    }

    public function removeDiagnosis(int $index): void
    {
        if ($this->isLocked()) return;

        array_splice($this->diagnoses, $index, 1);

        // Pastikan selalu ada primary jika masih ada diagnosa
        if (count($this->diagnoses) > 0) {
            $hasPrimary = collect($this->diagnoses)->contains('is_primary', true);
            if (! $hasPrimary) {
                $this->diagnoses[0]['is_primary'] = true;
            }
        }
    }

    public function setPrimary(int $index): void
    {
        if ($this->isLocked()) return;

        foreach ($this->diagnoses as $i => $d) {
            $this->diagnoses[$i]['is_primary'] = ($i === $index);
        }
    }

    public function simpan(): void
    {
        if ($this->isFinal) return;
        if (! $this->doSimpan()) return;
        $this->dispatch('notify', type: 'success', message: 'SOAP Note berhasil disimpan.');
    }

    public function finalisasi(): void
    {
        if ($this->isFinal) return;
        $this->validateMinimalDiagnosis();
        
        // Pastikan primary diagnosis valid
        $hasPrimary = collect($this->diagnoses)->contains('is_primary', true);
        if (!$hasPrimary && count($this->diagnoses) > 0) {
            $this->diagnoses[0]['is_primary'] = true;
        }

        if (! $this->doSimpan()) return;

        SoapNoteModel::where('id', $this->soapId)->update([
            'is_final'     => true,
            'finalized_at' => now(),
            'finalized_by' => auth()->id(),
        ]);

        $this->isFinal = true;
        $this->dispatch('notify', type: 'success', message: 'SOAP Note telah difinalisasi dan dikunci.');
    }

    /** Buka prompt alasan revisi. Cuma dokter (permission soap.revisi) yang bisa. */
    public function mulaiRevisi(): void
    {
        if (! $this->isFinal) return;
        $this->authorize('soap.revisi');

        $this->alasanRevisi     = '';
        $this->showRevisiPrompt = true;
    }

    public function batalPromptRevisi(): void
    {
        $this->showRevisiPrompt = false;
        $this->alasanRevisi     = '';
    }

    /** Alasan sudah diisi -> buka kunci field untuk diedit. Belum benar-benar disimpan. */
    public function konfirmasiRevisi(): void
    {
        if (! $this->isFinal) return;
        $this->authorize('soap.revisi');

        $this->validate([
            'alasanRevisi' => 'required|string|min:5|max:500',
        ], [
            'alasanRevisi.required' => 'Alasan revisi wajib diisi.',
            'alasanRevisi.min'      => 'Alasan revisi minimal 5 karakter, tuliskan yang jelas.',
        ]);

        $this->sedangRevisi     = true;
        $this->showRevisiPrompt = false;
    }

    /** Batalkan mode revisi -- buang perubahan yang belum disimpan, kembali ke data tersimpan. */
    public function batalRevisi(): void
    {
        $this->sedangRevisi = false;
        $this->alasanRevisi = '';
        $this->resetValidation();
        $this->loadExisting();
        $this->loadTtv();
        unset($this->kunjungan, $this->soapModel);
    }

    /** Simpan hasil revisi. Field is_final/finalized_at/finalized_by tidak berubah -- yang di-update cuma isi & jejak revisi. */
    public function simpanRevisi(): void
    {
        if (! $this->isFinal || ! $this->sedangRevisi) return;
        $this->authorize('soap.revisi');
        $this->validateMinimalDiagnosis();
        $this->validate([
            'beratBadan'      => 'nullable|numeric|min:1|max:500',
            'tinggiBadan'     => 'nullable|numeric|min:1|max:300',
            'nadi'            => 'nullable|integer|min:1|max:300',
            'frekuensiNapas'  => 'nullable|integer|min:1|max:100',
            'suhu'            => 'nullable|numeric|min:30|max:45',
            'saturasi'        => 'nullable|integer|min:1|max:100',
            'gds'             => 'nullable|numeric|min:0|max:9999',
        ]);

        $sebelum    = SoapNoteModel::find($this->soapId)?->only(self::KOLOM_ISI);
        $asesmenLama = AsesmenPerawat::where('kunjungan_id', $this->kunjunganId)->first();
        $ttvSebelum = $asesmenLama?->only(self::KOLOM_TTV);

        // TTV final = dasar pembayaran kasir. Mengubahnya wajib lewat "Buka
        // Finalisasi TTV" (KunjunganService::bukaFinalisasiTtv), yg juga menolak
        // kalau tagihan sudah lunas. Sebelumnya revisi SOAP menimpa TTV final
        // langsung via updateOrCreate & melewati kedua penjagaan itu. Dicek
        // SEBELUM doSimpan() supaya SOAP tidak tersimpan setengah jalan.
        if ($asesmenLama?->is_final && $this->ttvBerubah($asesmenLama)) {
            $this->dispatch('notify', type: 'error',
                message: 'Tanda vital sudah difinalisasi perawat. Buka finalisasi TTV terlebih dahulu untuk mengubah nilainya, atau kembalikan nilai TTV ke semula.');
            return;
        }

        if (! $this->doSimpan()) return;

        $asesmen = $this->simpanTtv();

        $soap = SoapNoteModel::find($this->soapId);
        $soap->update([
            'revised_at'       => now(),
            'revised_by'       => auth()->id(),
            'revision_count'   => $soap->revision_count + 1,
            'revision_reason'  => $this->alasanRevisi,
        ]);

        activity('soap_note')
            ->performedOn($soap)
            ->causedBy(auth()->user())
            ->withProperties([
                'sebelum'     => $sebelum,
                'sesudah'     => $soap->only(self::KOLOM_ISI),
                'ttv_sebelum' => $ttvSebelum,
                'ttv_sesudah' => $asesmen?->only(self::KOLOM_TTV),
                'alasan'      => $this->alasanRevisi,
            ])
            ->log('SOAP Note direvisi setelah finalisasi');

        // Revisi diagnosa setelah Encounter terkirim ke SATUSEHAT (tahap 4).
        // Gagal menjadwalkan tidak boleh menggagalkan revisi SOAP yang sudah tersimpan.
        try {
            app(\App\Services\SatuSehat\PengirimanKunjunganService::class)
                ->jadwalkanRevisiDiagnosa($soap->kunjungan()->first());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Gagal menjadwalkan revisi diagnosa SATUSEHAT', [
                'soap_note_id' => $soap->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->sedangRevisi = false;
        $this->alasanRevisi = '';
        $this->dispatch('notify', type: 'success', message: 'Revisi SOAP Note & Tanda Vital berhasil disimpan.');
    }

    /**
     * Simpan TTV ke asesmen_perawat -- dipanggil dari simpanRevisi() saja
     * (TTV di SOAP Note cuma bisa diedit saat mode revisi, lihat
     * isLocked()). Perawat_id yang sudah ada dipertahankan, bukan ditimpa
     * jadi dokter yang merevisi.
     */
    /**
     * Nilai TTV di form berbeda dgn yg tersimpan? Angka dibandingkan sbg float
     * (DB menyimpan "70.00", form berisi "70"), tekanan darah sbg string.
     */
    private function ttvBerubah(?AsesmenPerawat $asesmen): bool
    {
        $form = [
            'berat_badan' => $this->beratBadan, 'tinggi_badan' => $this->tinggiBadan,
            'tekanan_darah' => $this->tekananDarah, 'nadi' => $this->nadi,
            'frekuensi_napas' => $this->frekuensiNapas, 'suhu' => $this->suhu,
            'saturasi' => $this->saturasi, 'gds' => $this->gds,
        ];

        foreach ($form as $kolom => $nilaiForm) {
            $nilaiDb = $asesmen?->{$kolom};

            $sama = $kolom === 'tekanan_darah'
                ? (string) ($nilaiDb ?? '') === (string) ($nilaiForm ?: '')
                : (($nilaiDb === null || $nilaiDb === '') ? null : (float) $nilaiDb)
                    === (($nilaiForm === '' || $nilaiForm === null) ? null : (float) $nilaiForm);

            if (! $sama) return true;
        }

        return false;
    }

    private function simpanTtv(): AsesmenPerawat
    {
        $asesmen = AsesmenPerawat::where('kunjungan_id', $this->kunjunganId)->first();

        // TTV final tidak ditulis ulang -- simpanRevisi() sudah menolak lebih
        // dulu kalau nilainya diubah, jadi di sini nilainya pasti sama.
        if ($asesmen?->is_final) {
            return $asesmen;
        }

        $asesmen = AsesmenPerawat::updateOrCreate(
            ['kunjungan_id' => $this->kunjunganId],
            [
                'berat_badan'    => $this->beratBadan      ?: null,
                'tinggi_badan'   => $this->tinggiBadan     ?: null,
                'tekanan_darah'  => $this->tekananDarah    ?: null,
                // Kolom terpisah ikut diperbarui, supaya data yang dikirim ke SATUSEHAT sama dengan yang tampil.
                'tekanan_sistolik'  => AsesmenPerawat::pecahTekanan($this->tekananDarah ?: null)[0],
                'tekanan_diastolik' => AsesmenPerawat::pecahTekanan($this->tekananDarah ?: null)[1],
                'nadi'           => $this->nadi            ?: null,
                'frekuensi_napas' => $this->frekuensiNapas ?: null,
                'suhu'           => $this->suhu            ?: null,
                'saturasi'       => $this->saturasi        ?: null,
                'gds'            => $this->gds             ?: null,
            ]
        );

        unset($this->kunjungan);

        return $asesmen;
    }

    /**
     * Wajib minimal 1 diagnosa ICD-10 -- tapi cuma dicek saat FINALISASI/
     * REVISI, bukan saat Simpan Draft. Sebelumnya validasi ini ada di
     * doSimpan() (jalan utk ketiga aksi termasuk Simpan Draft), jadi
     * dokter yang baru mulai isi Subjective/Objective dan belum sampai ke
     * tab Assessment tidak bisa menyimpan progresnya sama sekali.
     */
    private function validateMinimalDiagnosis(): void
    {
        $this->validate([
            'diagnoses' => 'required|array|min:1',
        ], [
            'diagnoses.required' => 'Minimal satu diagnosa ICD-10 wajib diisi sebelum finalisasi.',
            'diagnoses.min'      => 'Minimal satu diagnosa ICD-10 wajib diisi sebelum finalisasi.',
        ]);
    }

    /** @return bool berhasil disimpan atau tidak -- caller pakai ini utk memutuskan lanjut dispatch notify sukses atau tidak. */
    private function doSimpan(): bool
    {
        // Satu titik enforcement utk simpan()/finalisasi()/simpanRevisi()
        // (ketiganya lewat sini). soap.revisi sudah dicek sebelumnya di
        // simpanRevisi() sendiri, jadi ini aman jalan bareng.
        $this->authorize($this->soapId ? 'soap.edit' : 'soap.create');

        if (! $this->pastikanAlergiTerisi()) {
            return false;
        }

        // Sebelumnya TIDAK ADA pengecekan status kunjungan sama sekali --
        // SOAP Note bisa terus disimpan/difinalisasi/direvisi walau
        // kunjungannya sendiri sudah dibatalkan.
        if ($this->kunjungan?->status === 'dibatalkan') {
            $this->dispatch('notify', type: 'error', message: 'SOAP Note tidak bisa disimpan -- kunjungan ini sudah dibatalkan.');
            return false;
        }

        $soap = SoapNoteModel::updateOrCreate(
            ['kunjungan_id' => $this->kunjunganId],
            [
                's_chief_complaint'        => $this->sChiefComplaint        ?: null,
                's_hpi'                    => $this->sHpi                   ?: null,
                's_past_medical'           => $this->sPastMedical           ?: null,
                's_past_surgical'          => $this->sPastSurgical          ?: null,
                's_allergies'              => $this->sAllergies             ?: null,
                'alergi_status'            => $this->alergiStatus(),
                's_other'                  => $this->sOther                 ?: null,
                'o_physical_exam'          => $this->oPhysicalExam          ?: null,
                'o_supporting_examination' => $this->oSupportingExamination ?: null,
                'icd_codes'                => $this->diagnoses,
                'a_primary_diagnosis'      => $this->aPrimaryDiagnosis      ?: null,
                'a_differential_diagnosis' => $this->aDifferentialDiagnosis ?: null,
                'p_treatment'              => $this->pTreatment             ?: null,
                'p_advice'                 => $this->pAdvice                ?: null,
                'p_transportation'         => $this->pTransportation        ?: null,
                'p_escort'                 => $this->pEscort                ?: null,
                'p_notes'                  => $this->pNotes                 ?: null,
            ]
        );

        $this->soapId = $soap->id;
        unset($this->kunjungan, $this->soapModel);

        return true;
    }

    public function render()
    {
        return view('livewire.pemeriksaan.soap-note');
    }
}
