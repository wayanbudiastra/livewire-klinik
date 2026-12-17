<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Kunjungan extends Model
{
    protected $table = 'kunjungan';

    protected $fillable = [
        'appointment_id', 'nomor_antrean', 'pasien_id', 'dokter_id', 'poli_id',
        'tanggal', 'keluhan', 'status', 'tipe_pembayaran',
        'waktu_panggil', 'completed_at', 'asal_kedatangan', 'catatan_penting', 'pasien_asuransi_id',
    ];

    protected function casts(): array
    {
        return [
            'tanggal'       => 'datetime',
            'waktu_panggil' => 'datetime',
            'completed_at'  => 'datetime',
        ];
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function pasien()
    {
        return $this->belongsTo(Pasien::class);
    }

    public function dokter()
    {
        return $this->belongsTo(Dokter::class);
    }

    public function poli()
    {
        return $this->belongsTo(Poli::class);
    }

    public function asesmenPerawat()
    {
        return $this->hasOne(AsesmenPerawat::class);
    }

    public function permintaanPenunjang()
    {
        return $this->hasMany(PermintaanPenunjang::class);
    }

    public function tindakan()
    {
        return $this->hasMany(Tindakan::class);
    }

    public function pemakaianAlkes()
    {
        return $this->hasMany(PemakaianAlkes::class);
    }

    public function resep()
    {
        return $this->hasMany(Resep::class);
    }

    public function invoice()
    {
        return $this->hasOne(Invoice::class)->latestOfMany();
    }

    public function penggunaanAlat()
    {
        return $this->hasMany(PenggunaanAlat::class);
    }

    public function soapNote()
    {
        return $this->hasOne(SoapNote::class);
    }

    public function pasienAsuransi()
    {
        return $this->belongsTo(PasienAsuransi::class, 'pasien_asuransi_id');
    }

    public function getWaktuTungguAttribute(): ?string
    {
        if (! $this->waktu_panggil) return null;
        $menit = (int) $this->tanggal->diffInMinutes($this->waktu_panggil);
        if ($menit < 60) return "{$menit} mnt";
        $jam = intdiv($menit, 60);
        $sisa = $menit % 60;
        return "{$jam}j {$sisa}m";
    }

    /**
     * Label pasien (permintaan user) cuma boleh dicetak selama kunjungan
     * masih aktif (belum selesai/dibatalkan) DAN billing-nya belum
     * ditutup (belum lunas) -- lihat routes/web.php (kunjungan.label.cetak)
     * & resources/views/livewire/kunjungan/list-pendaftaran.blade.php.
     */
    public function getBisaCetakLabelAttribute(): bool
    {
        if (in_array($this->status, ['selesai', 'dibatalkan'], true)) {
            return false;
        }

        return optional($this->invoice)->status !== 'lunas';
    }
}
