<?php

namespace App\Console\Commands;

use App\Models\ConfigSatuSehat;
use App\Services\SatuSehat\StrukturPoliService;
use Illuminate\Console\Command;
use InvalidArgumentException;
use RuntimeException;

class SatuSehatBuatStrukturPoli extends Command
{
    protected $signature = 'satusehat:buat-struktur-poli
        {--environment= : sandbox atau production}
        {--file= : path file JSON data klinik, di luar folder repo}
        {--dry-run : tampilkan body yang akan dikirim tanpa mengirim apa pun}';

    protected $description = 'Membuat Organization UKP, Organization Poli, dan Location Ruang di SATUSEHAT (hanya yang belum ada).';

    private const JSON_OPSI = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

    public function handle(StrukturPoliService $service): int
    {
        $environment = (string) $this->option('environment');
        if (! in_array($environment, ['sandbox', 'production'], true)) {
            $this->error('Isi --environment=sandbox atau --environment=production.');

            return self::FAILURE;
        }

        $path = (string) $this->option('file');
        if ($path === '' || ! is_file($path)) {
            $this->error('File data tidak ditemukan. Isi --file dengan path file JSON.');

            return self::FAILURE;
        }

        $d = json_decode((string) file_get_contents($path), true);
        if (! is_array($d)) {
            $this->error('File data bukan JSON yang valid.');

            return self::FAILURE;
        }

        try {
            $service->validasi($d);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($this->option('dry-run')) {
            return $this->pratinjau($service, $d);
        }

        $cfg = ConfigSatuSehat::config();
        if ($cfg->environment !== $environment) {
            $this->error("Environment di Setup IHS saat ini '{$cfg->environment}'. Ganti dulu ke '{$environment}' di Setup IHS jika memang ingin menjalankan {$environment}.");

            return self::FAILURE;
        }

        $this->warn("Perintah ini MEMBUAT data permanen di SATUSEHAT {$environment}.");
        $ketik = (string) $this->ask('Ketik '.strtoupper($environment).' untuk melanjutkan');
        if ($ketik !== strtoupper($environment)) {
            $this->info('Dibatalkan. Tidak ada request yang dikirim.');

            return self::FAILURE;
        }

        try {
            $hasil = $service->jalankan($cfg, $environment, $d);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $label = [
            'ukp' => 'Organization UKP',
            'poli_org' => 'Organization Poli',
            'lokasi' => 'Location Ruang',
        ];

        foreach ($label as $kunci => $nama) {
            $l = $hasil['langkah'][$kunci] ?? null;
            if ($l === null) {
                $this->line("{$nama}: tidak dijalankan karena langkah sebelumnya gagal.");

                continue;
            }

            $this->line("{$nama}: {$l['status']}".($l['id'] ? " (ID {$l['id']})" : ''));
            if ($l['status'] === 'gagal') {
                $this->line('   kategori: '.($l['kategori'] ?? '-').' — '.($l['pesan'] ?? '-'));
            }
        }

        if (! $hasil['ok']) {
            $gagal = collect($hasil['langkah'])->first(fn ($l) => $l !== null && $l['status'] === 'gagal');
            $this->error('Berhenti di langkah yang gagal. Tidak ada percobaan ulang otomatis.');

            if (($gagal['kategori'] ?? null) === 'timeout') {
                $this->warn('Permintaan timeout: data mungkin sudah terbentuk di SATUSEHAT. Cek dulu sebelum menjalankan ulang.');
            }

            return self::FAILURE;
        }

        $this->info('Selesai. Location ID poli sudah tersimpan untuk environment ini.');

        return self::SUCCESS;
    }

    private function pratinjau(StrukturPoliService $service, array $d): int
    {
        $this->info('DRY RUN: tidak ada request yang dikirim ke SATUSEHAT.');

        $this->line('--- Organization UKP (induk = Organization ID faskes) ---');
        $this->line((string) json_encode($service->bodyUkp($d, '<ID Organization faskes>'), self::JSON_OPSI));

        $this->line('--- Organization Poli (induk = ID UKP) ---');
        $this->line((string) json_encode($service->bodyPoli($d, '<ID UKP>'), self::JSON_OPSI));

        $this->line('--- Location Ruang (induk = ID Poli) ---');
        $this->line((string) json_encode($service->bodyLokasi($d, '<ID Poli>'), self::JSON_OPSI));

        return self::SUCCESS;
    }
}
