<?php

namespace App\Services\Pemeriksaan;

use App\Models\Kunjungan;
use App\Models\PasienAlergi;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Pencatatan dan penonaktifan alergi terstruktur (docs/PRD_alergi_satusehat.md).
 *
 * Alergi hanya bisa diubah selama SOAP kunjungan belum final. Setelah final, perubahan
 * harus lewat revisi SOAP (CLAUDE.md §5), yang belum dibuat di tahap ini.
 */
final class AlergiService
{
    /**
     * Mencatat satu alergi pada kunjungan.
     *
     * @param  array{kategori: string, tipe_input: string, zat_nama: string, kode: string,
     *     kode_display?: ?string, manifestasi_kode?: ?string, manifestasi_display?: ?string,
     *     catatan?: ?string, severity: string, status_klinis: string, verifikasi: string}  $data
     */
    public function tambah(Kunjungan $kunjungan, array $data, User $user): PasienAlergi
    {
        $this->pastikanBisaDiubah($kunjungan);
        $bersih = $this->validasi($data);

        return DB::transaction(function () use ($kunjungan, $bersih, $user) {
            $alergi = PasienAlergi::create($bersih + [
                'pasien_id' => $kunjungan->pasien_id,
                'kunjungan_id' => $kunjungan->id,
                'dicatat_oleh' => $user->id,
                'tercatat_pada' => now(),
            ]);

            activity('alergi')
                ->performedOn($alergi)
                ->causedBy($user)
                ->withProperties(['sebelum' => null, 'sesudah' => $alergi->only(array_keys($bersih))])
                ->log('Alergi dicatat');

            return $alergi;
        });
    }

    /**
     * Menonaktifkan alergi. Data tidak dihapus, hanya status_klinis yang berubah.
     */
    public function nonaktifkan(PasienAlergi $alergi, string $alasan, User $user): PasienAlergi
    {
        $alasan = trim($alasan);
        if (mb_strlen($alasan) < 5) {
            throw new InvalidArgumentException('Alasan penonaktifan minimal 5 karakter.');
        }

        $this->pastikanBisaDiubah($alergi->kunjungan);

        if ($alergi->status_klinis === 'inactive') {
            throw new InvalidArgumentException('Alergi ini sudah nonaktif.');
        }

        return DB::transaction(function () use ($alergi, $alasan, $user) {
            $sebelum = $alergi->status_klinis;
            $alergi->update(['status_klinis' => 'inactive']);

            activity('alergi')
                ->performedOn($alergi)
                ->causedBy($user)
                ->withProperties([
                    'sebelum' => ['status_klinis' => $sebelum],
                    'sesudah' => ['status_klinis' => 'inactive'],
                    'alasan' => $alasan,
                ])
                ->log('Alergi dinonaktifkan');

            return $alergi;
        });
    }

    private function pastikanBisaDiubah(Kunjungan $kunjungan): void
    {
        $soap = $kunjungan->soapNote;

        if ($soap && $soap->is_final) {
            throw new InvalidArgumentException('SOAP sudah final. Perubahan alergi harus lewat revisi SOAP.');
        }
    }

    /** @return array<string, mixed> */
    private function validasi(array $data): array
    {
        $kategori = $data['kategori'] ?? null;
        $tipe = $data['tipe_input'] ?? null;
        $zat = trim((string) ($data['zat_nama'] ?? ''));
        $kode = trim((string) ($data['kode'] ?? ''));

        if (! in_array($kategori, PasienAlergi::KATEGORI, true)) {
            throw new InvalidArgumentException('Kategori alergi tidak dikenal.');
        }
        if (! in_array($tipe, PasienAlergi::TIPE_INPUT, true)) {
            throw new InvalidArgumentException('Tipe input alergi tidak dikenal.');
        }
        if ($zat === '' || mb_strlen($zat) > 150) {
            throw new InvalidArgumentException('Nama alergi wajib diisi, maksimal 150 karakter.');
        }

        // Tipe Default memakai SNOMED CT, tipe Zat Aktif memakai KFA (sesuai tab di SIMRS).
        $sistem = $tipe === 'default' ? 'snomed' : 'kfa';
        $panjang = $sistem === 'snomed' ? '6,18' : '6,12';
        if (! preg_match('/^\d{'.$panjang.'}$/', $kode)) {
            throw new InvalidArgumentException("Kode {$sistem} harus berupa angka {$panjang} digit.");
        }

        $severity = $data['severity'] ?? null;
        $status = $data['status_klinis'] ?? null;
        $verifikasi = $data['verifikasi'] ?? null;

        // Ketiganya wajib dipilih manual, tanpa nilai default (docs/PRD_alergi_satusehat.md).
        if (! in_array($severity, PasienAlergi::SEVERITY, true)) {
            throw new InvalidArgumentException('Severity wajib dipilih.');
        }
        if (! in_array($status, PasienAlergi::STATUS_KLINIS, true)) {
            throw new InvalidArgumentException('Clinical Status wajib dipilih.');
        }
        if (! in_array($verifikasi, PasienAlergi::VERIFIKASI, true)) {
            throw new InvalidArgumentException('Verification Status wajib dipilih.');
        }

        $manifestasiKode = trim((string) ($data['manifestasi_kode'] ?? ''));
        if ($manifestasiKode !== '' && ! preg_match('/^\d{6,18}$/', $manifestasiKode)) {
            throw new InvalidArgumentException('Kode reaksi harus berupa angka 6 sampai 18 digit.');
        }

        return [
            'kategori' => $kategori,
            'tipe_input' => $tipe,
            'zat_nama' => $zat,
            'kode_sistem' => $sistem,
            'kode' => $kode,
            'kode_display' => $this->teks($data['kode_display'] ?? null),
            'manifestasi_kode' => $manifestasiKode === '' ? null : $manifestasiKode,
            'manifestasi_display' => $this->teks($data['manifestasi_display'] ?? null),
            'catatan' => $this->teks($data['catatan'] ?? null),
            'severity' => $severity,
            'status_klinis' => $status,
            'verifikasi' => $verifikasi,
        ];
    }

    private function teks(?string $nilai): ?string
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' ? null : $nilai;
    }
}
