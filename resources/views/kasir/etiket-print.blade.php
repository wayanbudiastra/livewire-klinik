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

        .sheet { max-width: 820px; margin: 20px auto; padding: 0 16px 40px; }
        .sheet-title { font-size:13px; color:#374151; margin-bottom:12px; }

        /* Grid label etiket -- ukuran kira2 label obat umum (±7x4.5cm) */
        .label-grid { display:grid; grid-template-columns: repeat(2, 1fr); gap: 10px; }
        .label {
            background:#fff; border:1px dashed #9ca3af; border-radius:6px;
            padding:10px 12px; min-height:150px; display:flex; flex-direction:column;
        }
        .label .klinik { font-size:10px; font-weight:700; color:#1d4ed8; text-transform:uppercase; letter-spacing:0.5px; }
        .label .tanggal { font-size:9px; color:#6b7280; margin-top:1px; margin-bottom:6px; }
        .label .pasien { font-size:12px; font-weight:600; }
        .label .obat { font-size:13px; font-weight:700; margin-top:6px; }
        .label .jumlah { font-size:10.5px; color:#374151; margin-top:1px; }
        .label .signa-label { font-size:9px; color:#6b7280; text-transform:uppercase; margin-top:8px; letter-spacing:0.5px; }
        .label .signa { font-size:12px; font-weight:600; color:#111; margin-top:2px; line-height:1.3; }
        .label .signa.kosong { font-style:italic; color:#9ca3af; font-weight:400; }

        .empty-box {
            background:#fff; border:1px solid #e5e7eb; border-radius:8px; padding:32px 24px;
            text-align:center; color:#6b7280; font-size:13px;
        }

        @media print {
            body { background:#fff; }
            .no-print { display:none !important; }
            .sheet { max-width:100%; margin:0; padding:0 8px; }
            .label { border:1px solid #111; break-inside: avoid; }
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
    <p class="sheet-title">
        Etiket obat untuk <strong>{{ $billing->kunjungan->pasien->nama }}</strong>
        — kunjungan {{ $billing->kunjungan->tanggal?->format('d/m/Y') }}.
        Hanya resep non-racikan yang sudah dikonfirmasi apoteker.
        Racikan dicetak dari menu Farmasi.
    </p>

    @php $items = $resepList->flatMap(fn ($resep) => $resep->itemResep); @endphp

    @if ($items->isEmpty())
    <div class="empty-box">
        Belum ada resep non-racikan yang dikonfirmasi apoteker untuk kunjungan ini.
        Etiket baru bisa dicetak setelah resep dikonfirmasi di menu Farmasi.
    </div>
    @else
    <div class="label-grid">
        @foreach ($items as $item)
        <div class="label">
            <div class="klinik">{{ config('app.name', 'Klinik') }}</div>
            <div class="tanggal">{{ now()->format('d/m/Y H:i') }}</div>
            <div class="pasien">{{ $billing->kunjungan->pasien->nama }}</div>
            <div class="obat">{{ $item->barang?->nama ?? '(barang dihapus)' }}</div>
            <div class="jumlah">{{ (int) $item->jumlah }} {{ $item->barang?->satuan ?? '' }}</div>
            <div class="signa-label">Aturan Pakai</div>
            @if (trim((string) $item->aturan_pakai) !== '')
            <div class="signa">{{ $item->aturan_pakai }}</div>
            @else
            <div class="signa kosong">(belum diisi)</div>
            @endif
        </div>
        @endforeach
    </div>
    @endif
</div>

</body>
</html>
