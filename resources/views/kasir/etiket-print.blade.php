<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Etiket Obat — {{ $billing->kunjungan->pasien->nama }}</title>
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 12px; color: #111; background: #e5e7eb; }

        .toolbar { background:#f3f4f6; padding:12px 24px; display:flex; align-items:center; gap:12px; border-bottom:1px solid #e5e7eb; }
        .toolbar button { border:none; padding:8px 20px; border-radius:8px; cursor:pointer; font-size:13px; font-weight:600; }
        .btn-print { background:#1d4ed8; color:#fff; }
        .btn-close { background:#fff; color:#374151; border:1px solid #d1d5db !important; }

        .sheet { max-width: 900px; margin: 20px auto; padding: 0 16px 40px; }
        .sheet-title { font-size:13px; color:#374151; margin-bottom:12px; }

        /* Ukuran label mengikuti mockup: ±7 x 4.5 cm */
        .label-grid { display:grid; grid-template-columns: repeat(2, 1fr); gap: 12px; }
        .label {
            background:#fff; border:2px solid #1e3a8a; border-radius:14px;
            padding:10px 14px 8px; width:100%; min-height:7.5cm; display:flex; flex-direction:column;
            break-inside: avoid;
        }

        /* Header: logo dan nama klinik di kiri, telepon di kanan */
        .header { display:flex; align-items:center; gap:10px; padding-bottom:8px; border-bottom:2px solid #1e3a8a; }
        .header .logo { width:46px; height:46px; object-fit:contain; flex-shrink:0; }
        .header .nama-klinik { font-size:17px; font-weight:800; color:#1e3a8a; line-height:1.05; text-transform:uppercase; }
        .header .divider { width:2px; align-self:stretch; background:#1e3a8a; margin:0 4px; }
        .header .telepon { margin-left:auto; font-size:12px; font-weight:600; color:#1e3a8a; white-space:nowrap; }

        /* Nama obat dan aturan pakai */
        .obat { font-size:20px; font-weight:800; color:#1e3a8a; margin-top:8px; line-height:1.15; }
        .jumlah { font-size:11px; color:#374151; }
        .aturan { font-size:14px; font-weight:600; color:#1e3a8a; margin-top:4px; line-height:1.3; }
        .aturan.kosong { font-style:italic; color:#9ca3af; font-weight:400; }

        /* Kotak data pasien */
        .pasien-box { background:#dbeafe; border-radius:10px; padding:6px 10px; margin-top:8px; }
        .pasien-box table { width:100%; border-collapse:collapse; font-size:11.5px; color:#1e3a8a; }
        .pasien-box td { vertical-align:top; padding:1px 0; }
        .pasien-box td.label-kolom { width:88px; font-weight:600; }
        .pasien-box td.titik { width:10px; }
        .pasien-box td.nilai { font-weight:700; text-transform:uppercase; }

        /* Footer */
        .footer { margin-top:auto; padding-top:6px; border-top:2px solid #1e3a8a; }
        .footer .telepon-footer { font-size:11px; font-weight:700; color:#1e3a8a; }
        .footer .catatan { font-size:9px; font-style:italic; font-weight:700; color:#1e3a8a; text-transform:uppercase; margin-top:2px; }

        .empty-box {
            background:#fff; border:1px solid #e5e7eb; border-radius:8px; padding:32px 24px;
            text-align:center; color:#6b7280; font-size:13px;
        }

        @media print {
            body { background:#fff; }
            .no-print { display:none !important; }
            .sheet { max-width:100%; margin:0; padding:0 8px; }
            .label { border-width:1.5px; }
            .pasien-box, .header, .footer { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>
</head>
<body>

<div class="toolbar no-print">
    <button class="btn-print" onclick="window.print()">🖨️ Cetak / Print</button>
    <button class="btn-close" onclick="window.close()">Tutup</button>
    <span style="font-size:12px;color:#6b7280;margin-left:8px;">{{ $billing->nomor_invoice }}</span>
</div>

<div class="sheet">
    <p class="sheet-title no-print">
        Etiket obat untuk <strong>{{ $billing->kunjungan->pasien->nama }}</strong>
        — kunjungan {{ $billing->kunjungan->tanggal?->format('d/m/Y') }}.
        Hanya resep non-racikan yang sudah dikonfirmasi apoteker.
        Racikan dicetak dari menu Farmasi.
    </p>

    @php
        $items = $resepList->flatMap(fn ($resep) => $resep->itemResep);
        $pasien = $billing->kunjungan->pasien;
        $namaKlinik = $klinik?->nama ?? config('app.name', 'Klinik');
        $gender = match ($pasien->jenis_kelamin) { 'L' => 'M', 'P' => 'F', default => '-' };
    @endphp

    @if ($items->isEmpty())
    <div class="empty-box no-print">
        Belum ada resep non-racikan yang dikonfirmasi apoteker untuk kunjungan ini.
        Etiket baru bisa dicetak setelah resep dikonfirmasi di menu Farmasi.
    </div>
    @else
    <div class="label-grid">
        @foreach ($items as $item)
        <div class="label">
            <div class="header">
                @if ($klinik?->logo_url)
                    <img src="{{ $klinik->logo_url }}" alt="" class="logo">
                @endif
                <div class="nama-klinik">{{ $namaKlinik }}</div>
                @if ($klinik?->telepon)
                    <div class="divider"></div>
                    <div class="telepon">☎ {{ $klinik->telepon }}</div>
                @endif
            </div>

            <div class="obat">{{ $item->barang?->nama ?? '(barang dihapus)' }}</div>
            <div class="jumlah">{{ (int) $item->jumlah }} {{ $item->barang?->satuan ?? '' }}</div>

            @if (trim((string) $item->aturan_pakai) !== '')
                <div class="aturan">{{ $item->aturan_pakai }}</div>
            @else
                <div class="aturan kosong">(aturan pakai belum diisi)</div>
            @endif

            <div class="pasien-box">
                <table>
                    <tr>
                        <td class="label-kolom">Patient Name</td><td class="titik">:</td>
                        <td class="nilai">{{ $pasien->nama }}</td>
                    </tr>
                    <tr>
                        <td class="label-kolom">DOB</td><td class="titik">:</td>
                        <td class="nilai">{{ $pasien->tanggal_lahir?->format('d/m/Y') ?? '-' }}</td>
                    </tr>
                    <tr>
                        <td class="label-kolom">Gender</td><td class="titik">:</td>
                        <td class="nilai">{{ $gender }}</td>
                    </tr>
                </table>
            </div>

            <div class="footer">
                @if ($klinik?->telepon)
                    <div class="telepon-footer">☎ {{ $namaKlinik }}</div>
                @endif
                <div class="catatan">Medication is not refundable.</div>
            </div>
        </div>
        @endforeach
    </div>
    @endif
</div>

</body>
</html>
