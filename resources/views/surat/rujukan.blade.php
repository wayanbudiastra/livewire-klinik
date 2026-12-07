<!DOCTYPE html>
<html lang="{{ ($surat->data['bahasa'] ?? 'id') === 'en' ? 'en' : 'id' }}">
<head>
<meta charset="UTF-8">
<style>
    body { font-family:'DejaVu Sans',sans-serif; font-size:10px; color:#111; margin:0; padding:24px 32px; }
    .judul { text-align:center; margin:16px 0 10px; }
    .judul h2 { font-size:14px; font-weight:bold; text-transform:uppercase; letter-spacing:1px; margin:0; text-decoration:underline; }
    .nomor { text-align:center; font-size:9px; color:#555; margin-bottom:14px; }
    .identitas-table td { padding:2px 4px; vertical-align:top; }
    .identitas-table .label { width:150px; color:#444; }
    .section { margin:12px 0; }
    .section-title { font-weight:bold; font-size:9px; color:#0a3d62; text-transform:uppercase; border-bottom:1px solid #cce; margin-bottom:4px; padding-bottom:2px; }
    .diagnosa-table td { padding:2px 4px; font-size:9px; }
    .box { border:1px solid #ddd; border-radius:3px; padding:6px 10px; background:#fafafa; }
    .penunjang-item { font-size:9px; margin:2px 0; }
    .ttd-section { margin-top:40px; }
    .footer { margin-top:30px; font-size:7px; color:#aaa; text-align:center; border-top:1px solid #eee; padding-top:6px; }
</style>
</head>
<body>
@php
    $bahasa = ($surat->data['bahasa'] ?? 'id') === 'en' ? 'en' : 'id';
    $L = $bahasa === 'en' ? [
        'title' => 'Letter of Referral', 'opening' => 'The undersigned refers the following patient:',
        'referral_destination' => 'Referral Destination', 'facility' => 'Facility/Hospital',
        'referred_doctor' => 'Referred Doctor', 'diagnosis' => 'Diagnosis', 'primary' => 'Primary',
        'indication' => 'Indication / Reason for Referral',
        'supporting_history' => 'Supporting Examination History',
        'closing' => 'We thank you for your attention and cooperation, Doctor.',
    ] : [
        'title' => 'Surat Rujukan', 'opening' => 'Yang bertanda tangan di bawah ini merujuk pasien:',
        'referral_destination' => 'Tujuan Rujukan', 'facility' => 'Fasilitas/RS',
        'referred_doctor' => 'Dokter Tujuan', 'diagnosis' => 'Diagnosa', 'primary' => 'Utama',
        'indication' => 'Indikasi / Alasan Rujukan',
        'supporting_history' => 'Riwayat Pemeriksaan Penunjang',
        'closing' => 'Atas perhatian dan kerja sama Bapak/Ibu dokter, kami ucapkan terima kasih.',
    ];
@endphp
@include('surat._kop')

<div class="judul">
    <h2>{{ $L['title'] }}</h2>
</div>
<div class="nomor">No: {{ $surat->nomor_surat }}</div>

<p>{{ $L['opening'] }}</p>

@include('surat._identitas-pasien')

@php $d = $surat->data; @endphp

<div class="section">
    <div class="section-title">{{ $L['referral_destination'] }}</div>
    <div class="box">
        <strong>{{ $L['facility'] }} :</strong> {{ $d['tujuan_fasilitas'] }}<br>
        @if(!empty($d['tujuan_dokter']))
        <strong>{{ $L['referred_doctor'] }} :</strong> {{ $d['tujuan_dokter'] }}<br>
        @endif
    </div>
</div>

@if(!empty($d['diagnosa_snapshot']))
<div class="section">
    <div class="section-title">{{ $L['diagnosis'] }}</div>
    <table class="diagnosa-table" style="width:100%;">
        @foreach($d['diagnosa_snapshot'] as $dx)
        <tr>
            <td style="width:90px;font-family:monospace;font-weight:bold;">{{ $dx['kode'] }}</td>
            <td>{{ $dx['nama'] }}</td>
            <td style="width:60px;text-align:right;color:#0a3d62;">{{ $dx['is_primary'] ? $L['primary'] : '' }}</td>
        </tr>
        @endforeach
    </table>
</div>
@endif

<div class="section">
    <div class="section-title">{{ $L['indication'] }}</div>
    <div class="box" style="line-height:1.6;">{!! nl2br(e($d['indikasi'])) !!}</div>
</div>

@if(!empty($d['penunjang_snapshot']))
<div class="section">
    <div class="section-title">{{ $L['supporting_history'] }}</div>
    @foreach($d['penunjang_snapshot'] as $p)
    <div class="penunjang-item">• {{ $p['nama'] }}
        @if(!empty($p['tanggal'])) ({{ \Carbon\Carbon::parse($p['tanggal'])->locale($bahasa)->translatedFormat('d M Y') }})@endif
    </div>
    @endforeach
</div>
@endif

<p>{{ $L['closing'] }}</p>

@include('surat._ttd-dokter')

<div class="footer">
    {{ $bahasa === 'en' ? 'This letter was issued by the EMR System' : 'Surat ini diterbitkan oleh sistem EMR' }} — {{ $klinik->nama }} | {{ $surat->nomor_surat }}
</div>
</body>
</html>
