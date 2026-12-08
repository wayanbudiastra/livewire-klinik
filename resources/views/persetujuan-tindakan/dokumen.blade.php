<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<style>
    body { font-family:'DejaVu Sans',sans-serif; font-size:9.5px; color:#111; margin:0; padding:24px 32px; }
    .judul { text-align:center; margin:14px 0 10px; }
    .judul h2 { font-size:14px; font-weight:bold; text-transform:uppercase; letter-spacing:1px; margin:0; text-decoration:underline; }
    .nomor { text-align:center; font-size:9px; color:#555; margin-bottom:12px; }
    .section-title { font-size:10px; font-weight:bold; color:#0a3d62; text-transform:uppercase; border-bottom:1px solid #0a3d62; padding-bottom:2px; margin:12px 0 5px; }
    .info-header-table td { padding:2px 4px; vertical-align:top; }
    .info-header-table .label { width:160px; color:#444; }
    .dokumentasi-table { width:100%; border-collapse:collapse; margin-top:4px; }
    .dokumentasi-table th { background:#f1f5f9; text-align:left; font-size:8.5px; text-transform:uppercase; padding:4px 6px; border:1px solid #cbd5e1; }
    .dokumentasi-table td { padding:4px 6px; font-size:9px; border:1px solid #cbd5e1; vertical-align:top; }
    .dokumentasi-table .col-no { width:24px; text-align:center; }
    .dokumentasi-table .col-jenis { width:150px; }
    .dokumentasi-table .col-tanda { width:50px; text-align:center; }
    .klausul-box { border:1px solid #ddd; border-radius:3px; padding:6px 10px; background:#fafafa; margin:8px 0; }
    .klausul-box p { margin:4px 0; font-size:8.5px; line-height:1.5; }
    .identitas-table td { padding:2px 4px; vertical-align:top; }
    .identitas-table .label { width:150px; color:#444; }
    .isi { margin:14px 0; line-height:1.8; text-align:justify; }
    .page-break { page-break-after: always; }
    .ttd-section { margin-top:40px; }
    .ttd-col { width:33%; text-align:center; vertical-align:top; }
    .footer { margin-top:24px; font-size:7px; color:#aaa; text-align:center; border-top:1px solid #eee; padding-top:6px; }
</style>
</head>
<body>
@php
    $d = $dokumen->data;
    $judul = $dokumen->status === 'disetujui' ? 'PERSETUJUAN TINDAKAN MEDIS' : 'PENOLAKAN TINDAKAN MEDIS';
    $labelPernyataan = $dokumen->status === 'disetujui' ? 'Persetujuan' : 'Penolakan';
    $penutup = $dokumen->status === 'disetujui'
        ? 'Saya memahami perlunya dan manfaat tindakan tersebut sebagaimana telah dijelaskan seperti di atas kepada saya, termasuk risiko dan komplikasi yang mungkin timbul. Saya juga menyadari bahwa oleh karena ilmu kedokteran bukanlah ilmu pasti, maka keberhasilan tindakan kedokteran bukanlah keniscayaan, melainkan sangat bergantung kepada izin Tuhan Yang Maha Esa.'
        : 'Saya memahami perlunya dan manfaat tindakan tersebut sebagaimana telah dijelaskan seperti di atas kepada saya, termasuk risiko dan komplikasi yang mungkin timbul apabila tindakan tersebut tidak dilakukan. Saya bertanggungjawab secara penuh atas segala akibat yang mungkin timbul sebagai akibat tidak dilakukannya tindakan kedokteran tersebut. Demikian pernyataan ini saya buat dengan penuh kesadaran dan tanpa paksaan dari pihak manapun.';

    $opsiHubungan = [
        'sendiri' => 'Saya Sendiri', 'istri' => 'Istri Saya', 'suami' => 'Suami Saya',
        'anak' => 'Anak Saya', 'ibu' => 'Ibu Saya',
    ];
    $labelHubungan = $dokumen->data['hubungan_dengan_pasien'] === 'lainnya'
        ? ($dokumen->data['hubungan_lainnya'] ?: 'Lainnya')
        : ($opsiHubungan[$dokumen->data['hubungan_dengan_pasien']] ?? $dokumen->data['hubungan_dengan_pasien']);

    $pemberi = $d['pemberi_persetujuan'];
    $pasienTindakan = $d['pasien_tindakan'];
    $tglLahirPemberi = $pemberi['tanggal_lahir']
        ? \Carbon\Carbon::parse($pemberi['tanggal_lahir'])->translatedFormat('d F Y')
        : '-';
    $tglLahirPasien = $pasienTindakan['tanggal_lahir']
        ? \Carbon\Carbon::parse($pasienTindakan['tanggal_lahir'])->translatedFormat('d F Y')
        : '-';
    $jkLabel = fn (?string $jk) => $jk === 'L' ? 'Laki-laki' : ($jk === 'P' ? 'Perempuan' : '-');
@endphp

<div class="page">
@include('surat._kop')

<div class="section-title">Dokumentasi Pemberian Informasi</div>
<table class="info-header-table" style="width:100%;">
    <tr><td class="label">Dokter Pelaksana</td><td>: {{ $dokter->user->nama ?? '-' }}</td></tr>
    <tr><td class="label">Pemberi Informasi</td><td>: {{ $d['pemberi_informasi'] ?: '-' }}</td></tr>
    <tr><td class="label">Penerima Informasi{{ $dokumen->status === 'ditolak' ? ' / Pemberi Penolakan' : '' }}</td><td>: {{ $d['penerima_informasi'] ?: '-' }}</td></tr>
</table>

<table class="dokumentasi-table">
    <tr>
        <th class="col-no">No</th>
        <th class="col-jenis">Jenis Informasi</th>
        <th>Isi Informasi</th>
        <th class="col-tanda">Tanda (&#10003;)</th>
    </tr>
    @foreach($d['dokumentasi_informasi'] as $i => $row)
    <tr>
        <td class="col-no">{{ $i + 1 }}</td>
        <td>{{ \App\Services\Pemeriksaan\PersetujuanTindakanService::JENIS_DOKUMENTASI_INFORMASI[$row['jenis']] ?? $row['jenis'] }}</td>
        <td>{{ $row['isi'] ?: '-' }}</td>
        <td class="col-tanda">{{ $row['tanda'] ? '✓' : '' }}</td>
    </tr>
    @endforeach
</table>

<div class="klausul-box">
    <p>Dengan ini menyetujui untuk menerima dan membuka data pasien dari Fasilitas Pelayanan Kesehatan lainnya melalui SATUSEHAT untuk kepentingan pelayanan kesehatan dan/atau rujukan.</p>
    <p>Dengan ini mengetahui dan menyetujui bahwa berdasarkan Peraturan Menteri Kesehatan Nomor 24 tahun 2022 tentang Rekam Medis, fasilitas pelayanan kesehatan wajib membuka akses dan mengirim data rekam medis kepada Kementerian Kesehatan melalui Platform SATUSEHAT.</p>
    <p>Dengan ini menyatakan bahwa saya telah menerangkan hal-hal di atas secara benar dan jujur dan memberikan kesempatan untuk bertanya dan/atau berdiskusi.</p>
    <p>Dengan ini menyatakan bahwa saya telah menerima informasi sebagaimana di atas yang saya beri tanda/paraf di kolom kanannya, dan telah memahaminya.</p>
</div>

<div class="judul"><h2>{{ $judul }}</h2></div>
<div class="nomor">No: {{ $dokumen->nomor_dokumen }}</div>

<p>Saya yang bertanda tangan di bawah ini, saya,</p>
<table class="identitas-table" style="width:100%;">
    <tr><td class="label">Nama</td><td>: <strong>{{ $pemberi['nama'] }}</strong></td></tr>
    <tr><td class="label">Tempat/Tgl. Lahir</td><td>: {{ $pemberi['tempat_lahir'] ?: '-' }} / {{ $tglLahirPemberi }}</td></tr>
    <tr><td class="label">Jenis Kelamin</td><td>: {{ $jkLabel($pemberi['jenis_kelamin']) }}</td></tr>
    <tr><td class="label">Alamat</td><td>: {{ $pemberi['alamat'] ?: '-' }}</td></tr>
    <tr><td class="label">Bukti diri KTP</td><td>: {{ $pemberi['no_ktp'] ?: '-' }}</td></tr>
    <tr><td class="label">No. Telepon</td><td>: {{ $pemberi['no_telepon'] ?: '-' }}</td></tr>
</table>

<div class="isi">
    dengan ini menyatakan dengan sesungguhnya, bahwa saya memberikan: <strong>{{ $labelPernyataan }}</strong>
    <br>untuk dilakukan tindakan medis berupa: <strong>{{ $d['nama_tindakan'] }}</strong>
    <br>Terhadap diri <strong>{{ $labelHubungan }}</strong>, sebagai berikut:
</div>

<table class="identitas-table" style="width:100%;">
    <tr><td class="label">Nama</td><td>: <strong>{{ $pasienTindakan['nama'] }}</strong></td></tr>
    <tr><td class="label">No. Rekam Medis</td><td>: {{ $pasienTindakan['no_rm'] ?: '-' }}</td></tr>
    <tr><td class="label">Tempat/Tgl. Lahir</td><td>: {{ $pasienTindakan['tempat_lahir'] ?: '-' }} / {{ $tglLahirPasien }}</td></tr>
    <tr><td class="label">Jenis Kelamin</td><td>: {{ $jkLabel($pasienTindakan['jenis_kelamin']) }}</td></tr>
</table>
</div>

<div class="page-break"></div>

<div class="page">
<p style="line-height:1.6;">{{ $penutup }}</p>

@php
    $kota = explode(',', $klinik->alamat ?? '')[0] ?: 'Denpasar';
    $tglDibuat = $dokumen->dibuat_pada->translatedFormat('d F Y');
    $pukulDibuat = $dokumen->dibuat_pada->format('H:i');
@endphp
<p style="text-align:right; margin-top:16px;">{{ $kota }}, tanggal {{ $tglDibuat }}, pukul {{ $pukulDibuat }}</p>

<div class="ttd-section">
    <table style="width:100%;">
        <tr>
            <td class="ttd-col">
                <div>Saksi-saksi,</div>
                <div style="height:55px;"></div>
                <div style="border-top:1px solid #333;display:inline-block;min-width:140px;padding-top:3px;">
                    {{ $d['nama_saksi'] ?: '&nbsp;' }}
                </div>
            </td>
            <td class="ttd-col">
                <div>Dokter,</div>
                <div style="height:55px;"></div>
                <div style="border-top:1px solid #333;display:inline-block;min-width:140px;padding-top:3px;">
                    <strong>{{ $dokter->user->nama ?? '-' }}</strong><br>
                    <span style="font-size:8px;">No. SIP: {{ $dokter->no_sip ?? '-' }}</span>
                </div>
            </td>
            <td class="ttd-col">
                <div>Yang Memberikan {{ $labelPernyataan }},</div>
                <div style="height:55px;"></div>
                <div style="border-top:1px solid #333;display:inline-block;min-width:140px;padding-top:3px;">
                    {{ $pemberi['nama'] }}
                </div>
            </td>
        </tr>
    </table>
</div>

<div class="footer">
    Dokumen ini diterbitkan oleh sistem EMR — {{ $klinik->nama }} | {{ $dokumen->nomor_dokumen }}
    @if($isCopy) | SALINAN (COPY) @endif
</div>
</div>
</body>
</html>
