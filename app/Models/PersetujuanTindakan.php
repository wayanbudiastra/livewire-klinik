<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PersetujuanTindakan extends Model
{
    protected $table = 'persetujuan_tindakan';

    protected $fillable = [
        'nomor_dokumen', 'kunjungan_id', 'dokter_id', 'status',
        'data', 'dibuat_oleh', 'dibuat_pada',
        'dicetak_pertama_pada', 'jumlah_cetak',
        'revised_at', 'revised_by', 'revision_count', 'revision_reason',
    ];

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'dibuat_pada' => 'datetime',
            'dicetak_pertama_pada' => 'datetime',
            'revised_at' => 'datetime',
        ];
    }

    public function kunjungan()
    {
        return $this->belongsTo(Kunjungan::class);
    }

    public function dokter()
    {
        return $this->belongsTo(Dokter::class);
    }

    public function dibuatOleh()
    {
        return $this->belongsTo(User::class, 'dibuat_oleh');
    }

    public function revisedBy()
    {
        return $this->belongsTo(User::class, 'revised_by');
    }

    public function getLabelStatusAttribute(): string
    {
        return static::labelStatus($this->status);
    }

    public static function labelStatus(string $status): string
    {
        return match ($status) {
            'disetujui' => 'Disetujui',
            'ditolak' => 'Ditolak',
            default => $status,
        };
    }

    /** Generate nomor dokumen: PTM-YYYYMM-0001 */
    public static function generateNomorDokumen(): string
    {
        $bulan = now()->format('Ym');
        $like = "PTM-{$bulan}-%";

        // lockForUpdate: cegah 2 dokumen diterbitkan bersamaan membaca MAX
        // yg sama lalu insert nomor kembar (ditolak unique index). Lock baru
        // efektif kalau dipanggil dari dalam transaksi -- lihat
        // PersetujuanTindakanService::simpan().
        $last = static::where('nomor_dokumen', 'like', $like)
            ->orderByDesc('nomor_dokumen')
            ->lockForUpdate()
            ->value('nomor_dokumen');

        $urut = $last ? ((int) substr($last, -4)) + 1 : 1;

        return "PTM-{$bulan}-".str_pad($urut, 4, '0', STR_PAD_LEFT);
    }
}
