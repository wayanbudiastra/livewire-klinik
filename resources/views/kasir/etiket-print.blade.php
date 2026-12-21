<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Etiket Obat — {{ $billing->kunjungan->pasien->nama }}</title>
    <style>
        /* Kertas etiket 80 x 50 mm, satu etiket per halaman.
           Di layar, setiap etiket ditampilkan dgn ukuran yang sama persis
           supaya pratinjau = hasil cetak. Set di dialog cetak: Margins = None,
           Scale = 100%, ukuran kertas sesuai printer label. */
        @page { size: 80mm 50mm; margin: 0; }

        * { box-sizing: border-box; margin: 0; padding: 0; }
        html, body { background: #e5e7eb; }
        body { font-family: 'Segoe UI', Arial, sans-serif; font-size: 7pt; color: #111; }

        .toolbar { background:#f3f4f6; padding:12px 24px; display:flex; align-items:center; gap:12px; border-bottom:1px solid #e5e7eb; }
        .toolbar button { border:none; padding:8px 20px; border-radius:8px; cursor:pointer; font-size:13px; font-weight:600; }
        .btn-print { background:#1d4ed8; color:#fff; }
        .btn-close { background:#fff; color:#374151; border:1px solid #d1d5db !important; }

        .sheet { margin: 20px auto; padding: 0 16px 40px; display:flex; flex-direction:column; align-items:center; }
        .sheet-title { font-size:13px; color:#374151; margin-bottom:12px; max-width:80mm; }

        /* ── Satu etiket = 80 x 50 mm ── */
        .label {
            width: 80mm; height: 50mm; overflow: hidden;
            background:#fff; border:0.35mm solid #1e3a8a; border-radius: 2.5mm;
            padding: 2mm 2.5mm; display:flex; flex-direction:column;
            margin-bottom: 8px;
        }

        /* Header: logo & nama klinik di kiri, telepon di kanan */
        .header { display:flex; align-items:center; gap:2mm; padding-bottom:1.5mm; border-bottom:0.35mm solid #1e3a8a; }
        .header .logo { width:7mm; height:7mm; object-fit:contain; flex-shrink:0; }
        .header .nama-klinik { font-size:7pt; font-weight:800; color:#1e3a8a; line-height:1.05; text-transform:uppercase; }
        .header .divider { width:0.35mm; align-self:stretch; background:#1e3a8a; margin:0 1mm; }
        .header .telepon { margin-left:auto; font-size:5.5pt; font-weight:600; color:#1e3a8a; white-space:nowrap; }

        /* Nama obat, jumlah, aturan pakai */
        .obat {
            font-size:9.5pt; font-weight:800; color:#1e3a8a; margin-top:1.5mm; line-height:1.1;
            display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;
        }
        .jumlah { font-size:5.5pt; color:#374151; margin-top:0.5mm; }
        .aturan {
            font-size:6.5pt; font-weight:600; color:#1e3a8a; margin-top:0.8mm; line-height:1.2;
            display:-webkit-box; -webkit-line-clamp:2; -webkit-box-orient:vertical; overflow:hidden;
        }
        .aturan.kosong { font-style:italic; color:#9ca3af; font-weight:400; }

        /* Kotak data pasien */
        .pasien-box { background:#dbeafe; border-radius:1.5mm; padding:0.8mm 1.8mm; margin-top:1.5mm; }
        .pasien-box table { width:100%; border-collapse:collapse; font-size:6pt; color:#1e3a8a; }
        .pasien-box td { vertical-align:top; padding:0.2mm 0; }
        .pasien-box td.label-kolom { width:19mm; font-weight:600; }
        .pasien-box td.titik { width:2mm; }
        .pasien-box td.nilai { font-weight:700; text-transform:uppercase; }

        /* Footer */
        .footer { margin-top:auto; padding-top:1mm; border-top:0.35mm solid #1e3a8a; }
        .footer .telepon-footer { font-size:5.5pt; font-weight:700; color:#1e3a8a; }
        .footer .catatan { font-size:4.5pt; font-style:italic; font-weight:700; color:#1e3a8a; text-transform:uppercase; margin-top:0.3mm; }

        .empty-box {
            background:#fff; border:1px solid #e5e7eb; border-radius:8px; padding:32px 24px;
            text-align:center; color:#6b7280; font-size:13px; max-width:80mm;
        }

        @media print {
            html, body { background:#fff; }
            .no-print { display:none !important; }
            .sheet { margin:0; padding:0; display:block; }
            .label {
                margin:0; border-radius:2mm;
                page-break-after: always; break-after: page;
                -webkit-print-color-adjust: exact; print-color-adjust: exact;
            }
            .label:last-child { page-break-after: auto; break-after: auto; }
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
    @endif
</div>

</body>
</html>
