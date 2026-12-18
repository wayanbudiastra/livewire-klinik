<?php

namespace App\Services\SatuSehat;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Helper format bersama untuk builder FHIR SATUSEHAT (tahap 2, lihat
 * prd/pengiriman_data_satusehat.md §4.3).
 *
 * Waktu selalu dikirim dengan offset WITA (+08:00), sesuai dokumen
 * persiapan. Zona dipaksa ke Asia/Makassar, bukan mengandalkan zona
 * default aplikasi, supaya hasilnya tidak berubah kalau config berubah.
 */
final class SatuSehatFormat
{
    public const ZONA_WAKTU = 'Asia/Makassar';

    public const SISTEM_KODE_ENCOUNTER_AMB = 'http://terminology.hl7.org/CodeSystem/v3-ActCode';

    /** Format ISO 8601 dengan offset eksplisit, misalnya 2026-12-17T08:00:00+08:00. */
    public static function waktu(mixed $nilai): string
    {
        if ($nilai === null || $nilai === '') {
            throw new InvalidArgumentException('Waktu wajib diisi untuk pengiriman SATUSEHAT.');
        }

        // Objek tanggal membawa zonanya sendiri. String tanpa offset dianggap WITA
        // (bukan zona default PHP, yang bisa berbeda antar lingkungan).
        $carbon = $nilai instanceof CarbonInterface || $nilai instanceof DateTimeInterface
            ? Carbon::instance($nilai)
            : Carbon::parse((string) $nilai, self::ZONA_WAKTU);

        return $carbon->setTimezone(self::ZONA_WAKTU)->format('Y-m-d\TH:i:sP');
    }

    /** ID SATUSEHAT (organisasi, pasien, nakes, lokasi) hanya huruf, angka, dan tanda hubung. */
    public static function idValid(?string $id, string $label): string
    {
        $id = trim((string) $id);

        if ($id === '' || ! preg_match('/^[A-Za-z0-9-]+$/', $id)) {
            throw new InvalidArgumentException("{$label} tidak valid untuk pengiriman SATUSEHAT.");
        }

        return $id;
    }

    /**
     * Kode Organisasi (angka) untuk identifier SATUSEHAT, misalnya 10000005.
     * Beda dengan Organization ID (UUID) yang dipakai untuk referensi.
     */
    public static function kodeOrganisasi(?string $kode): string
    {
        $kode = trim((string) $kode);

        if ($kode === '' || ! preg_match('/^\d{1,20}$/', $kode)) {
            throw new InvalidArgumentException('Kode Organisasi (angka) tidak valid untuk pengiriman SATUSEHAT.');
        }

        return $kode;
    }

    /**
     * Kode ICD-10 sesuai format master (titik setelah 3 karakter, misalnya
     * J06.9, atau tanpa titik untuk kode kategori seperti A90).
     */
    public static function kodeIcd10(?string $kode): string
    {
        $kode = strtoupper(trim((string) $kode));

        if (! preg_match('/^[A-Z][0-9]{2}(\.[0-9A-Z]{1,4})?$/', $kode)) {
            throw new InvalidArgumentException("Kode ICD-10 \"{$kode}\" tidak valid.");
        }

        return $kode;
    }
}
