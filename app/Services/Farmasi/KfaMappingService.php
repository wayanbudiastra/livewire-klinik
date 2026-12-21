<?php

namespace App\Services\Farmasi;

use App\Models\Barang;
use App\Models\Hl7Unit;
use App\Models\ItemKfaMapping;
use App\Models\KfaFormHl7Map;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Menyimpan mapping KFA satu barang (prd/PRD Mapping KFA SATUSEHAT livewire-klinik.md, bagian data).
 *
 * Input masih manual karena sinkronisasi ke API KFA belum dibuat. Status dihitung dari
 * kelengkapan data: mapped hanya jika kode KFA, bentuk sediaan, rute, dan Satuan HL7 sudah ada.
 */
final class KfaMappingService
{
    /** Kolom yang dicatat ke activity log saat berubah. */
    private const KOLOM_LOG = [
        'kfa_bza', 'kfa_pov', 'kfa_poa', 'kfa_poak', 'kfa_display',
        'dosage_form_name', 'route_name', 'hl7_unit_id', 'infocom_code', 'status',
    ];

    /**
     * @param  array{kfa_bza?: ?string, kfa_pov?: ?string, kfa_poa?: ?string, kfa_poak?: ?string,
     *     kfa_display?: ?string, dosage_form_name?: ?string, route_name?: ?string,
     *     hl7_unit_id?: ?int, infocom_code?: ?string, not_applicable?: bool}  $data
     */
    public function simpan(Barang $barang, array $data, User $user): ItemKfaMapping
    {
        $kode = [
            'kfa_bza' => $this->kodeKfa($data['kfa_bza'] ?? null, 'BZA'),
            'kfa_pov' => $this->kodeKfa($data['kfa_pov'] ?? null, 'POV'),
            'kfa_poa' => $this->kodeKfa($data['kfa_poa'] ?? null, 'POA'),
            'kfa_poak' => $this->kodeKfa($data['kfa_poak'] ?? null, 'POAK'),
        ];

        $namaForm = $this->teks($data['dosage_form_name'] ?? null);
        $bentuk = $namaForm ? KfaFormHl7Map::whereRaw('LOWER(dosage_form_name) = ?', [mb_strtolower($namaForm)])->first() : null;

        $hl7UnitId = isset($data['hl7_unit_id']) && $data['hl7_unit_id'] ? (int) $data['hl7_unit_id'] : $bentuk?->hl7_unit_id;
        if ($hl7UnitId && ! Hl7Unit::whereKey($hl7UnitId)->exists()) {
            throw new InvalidArgumentException('Satuan HL7 tidak dikenal.');
        }

        $rute = $this->teks($data['route_name'] ?? null);
        $infocom = $this->teks($data['infocom_code'] ?? null);
        $kfaDisplay = $this->teks($data['kfa_display'] ?? null);

        return DB::transaction(function () use ($barang, $data, $user, $kode, $namaForm, $rute, $infocom, $kfaDisplay, $hl7UnitId, $bentuk) {
            $mapping = ItemKfaMapping::firstOrNew(['barang_id' => $barang->id]);
            // Null berarti mapping baru, sehingga pembuatan pertama tetap tercatat di log.
            $sebelum = $mapping->exists ? $mapping->only(self::KOLOM_LOG) : null;

            $lengkap = ($kode['kfa_poa'] || $kode['kfa_pov']) && $namaForm && $rute && $hl7UnitId;
            $status = match (true) {
                ! empty($data['not_applicable']) => ItemKfaMapping::STATUS_NOT_APPLICABLE,
                $lengkap => ItemKfaMapping::STATUS_MAPPED,
                ($kode['kfa_poa'] || $kode['kfa_pov'] || $namaForm || $rute) => ItemKfaMapping::STATUS_NEED_REVIEW,
                default => ItemKfaMapping::STATUS_UNMAPPED,
            };

            $mapping->fill($kode + [
                'kfa_display' => $kfaDisplay,
                'dosage_form_code' => $bentuk?->dosage_form_code,
                'dosage_form_name' => $namaForm,
                'route_name' => $rute,
                'route_code' => $mapping->route_code,
                'hl7_unit_id' => $hl7UnitId,
                'infocom_code' => $infocom,
                'status' => $status,
                'is_overridden' => $sebelum !== null && ($sebelum['dosage_form_name'] ?? null) !== $namaForm,
                'mapped_by' => $user->id,
            ]);
            $mapping->barang_id = $barang->id;
            $mapping->save();

            $sesudah = $mapping->only(self::KOLOM_LOG);
            if ($sebelum !== $sesudah) {
                activity('kfa_mapping')
                    ->performedOn($barang)
                    ->causedBy($user)
                    ->withProperties(['sebelum' => $sebelum, 'sesudah' => $sesudah])
                    ->log('Mapping KFA diubah');
            }

            return $mapping;
        });
    }

    /** Kode KFA kosong dibiarkan null. Yang diisi harus angka dengan panjang masuk akal. */
    private function kodeKfa(?string $nilai, string $label): ?string
    {
        $nilai = trim((string) $nilai);
        if ($nilai === '') {
            return null;
        }

        if (! preg_match('/^\d{6,12}$/', $nilai)) {
            throw new InvalidArgumentException("Kode {$label} harus berupa angka 6 sampai 12 digit.");
        }

        return $nilai;
    }

    private function teks(?string $nilai): ?string
    {
        $nilai = trim((string) $nilai);

        return $nilai === '' ? null : $nilai;
    }
}
