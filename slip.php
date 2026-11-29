<?php
require_once __DIR__ . '/denda_helper.php';
require_once __DIR__ . '/lembur_helper.php';
include "koneksi.php";  // sesuaikan koneksi

$id_karyawan = $_GET['id'];
$tanggal_mulai = $_GET['ttgl1'];
$tanggal_akhir = $_GET['ttgl2'];

$bulanIndo = [
    '01' => 'Januari', '02' => 'Februari', '03' => 'Maret', '04' => 'April',
    '05' => 'Mei', '06' => 'Juni', '07' => 'Juli', '08' => 'Agustus',
    '09' => 'September', '10' => 'Oktober', '11' => 'November', '12' => 'Desember'
];
$bulan_angka = date("m", strtotime($tanggal_mulai));
$bulan = $bulanIndo[$bulan_angka];

// 1. Ambil Nama Karyawan untuk filename
$q_kar = $koneksi->query("SELECT nama_karyawan FROM ms_karyawan WHERE id_karyawan = '$id_karyawan'");
$d_kar = $q_kar->fetch_assoc();
$nama_file = $d_kar ? str_replace(' ', '_', $d_kar['nama_karyawan']) : "Karyawan_$id_karyawan";
// 2026-11-13: kalau master sudah dihapus, nama file ikut snapshot history Realisasi.
if (!$d_kar) {
    $q_nm = $koneksi->query("SELECT nama_karyawan_manual FROM tb_realisasi_detail WHERE id_karyawan = '$id_karyawan' AND nama_karyawan_manual IS NOT NULL AND nama_karyawan_manual <> '' ORDER BY id_realisasi_detail DESC LIMIT 1");
    $d_nm = $q_nm ? $q_nm->fetch_assoc() : null;
    if ($d_nm && $d_nm['nama_karyawan_manual'] !== '') $nama_file = str_replace(' ', '_', $d_nm['nama_karyawan_manual']);
}
$tgl_file = date('d-m-Y', strtotime($tanggal_mulai));

// Gate OS (file download langsung, di luar router index.php): Excel slip
// hanya boleh untuk karyawan OS yang login. Harus sebelum header() Excel.
if (session_status() === PHP_SESSION_NONE) session_start();
include "os_helper.php";
if (function_exists('os_is_os') && os_is_os()) {
    $os_cek = $koneksi->query("SELECT id_os_dhk FROM ms_karyawan WHERE id_karyawan = '" . (int)$id_karyawan . "' LIMIT 1");
    $os_row = $os_cek ? $os_cek->fetch_assoc() : null;
    if (!$os_row || (int)$os_row['id_os_dhk'] !== (int)os_id()) {
        die('Akses ditolak: slip ini bukan milik OS Anda.');
    }
}
header("Content-Type: application/vnd.ms-excel");
header("Content-Disposition: attachment; filename=Slip_Upah_".$nama_file."_".$tgl_file.".xls");
header("Pragma: no-cache");
header("Expires: 0");
echo "<meta charset='UTF-8'>";

function rupiah($angka){
    return "Rp " . number_format($angka, 0, ',', '.');
}

// 2. Ambil denda global
$q_denda = $koneksi->query("SELECT * FROM tb_denda LIMIT 1");
$d_denda = $q_denda->fetch_assoc();

$globalDendaMasuk = $d_denda['denda_masuk'] ?? 0;
$globalDendaIstirahatKeluar = $d_denda['denda_istirahat_keluar'] ?? 0;
$globalDendaIstirahatMasuk = $d_denda['denda_istirahat_masuk'] ?? 0;
$globalDendaPulang = $d_denda['denda_pulang'] ?? 0;
$globalDendaTidakLengkap = $d_denda['denda_tidak_lengkap'] ?? 0;

// 3. Query join lengkap (PENTING: Gunakan LEFT JOIN agar data tidak hilang jika jabatan/dept kosong)
$sql = "SELECT
    r.id_realisasi_detail,
    r.id_pengganti,
    r.tgl_realisasi_detail,
    r.r_upah,
    r.r_jam_masuk,
    r.r_jam_keluar,
    r.r_istirahat_masuk,
    r.r_istirahat_keluar,
    r.ra_masuk,
    r.ra_keluar,
    r.ra_istirahat_masuk,
    r.ra_istirahat_keluar,
    r.r_potongan_lainnya,
    r.lembur,
    j.jabatan,
    d.nama_departmen,
    COALESCE(k.nama_karyawan, r.nama_karyawan_manual) AS nama_karyawan,
    jd.jam_masuk,
    jd.jam_keluar,
    jd.istirahat_masuk,
    jd.istirahat_keluar,
    jd.keterangan as shift_ket,
    rd.status_rkk,
    os.OS_DHK
FROM tb_realisasi_detail r
LEFT JOIN ms_karyawan k ON r.id_karyawan = k.id_karyawan
LEFT JOIN ms_jabatan j ON k.id_jabatan = j.id_jabatan
LEFT JOIN ms_departmen d ON k.id_departmen = d.id_departmen
LEFT JOIN tb_jadwal jd ON r.id_jadwal = jd.id_jadwal
LEFT JOIN tb_rkk_detail rd ON r.id_rkk_detail = rd.id_rkk_detail
LEFT JOIN ms_os_dhk os ON k.id_os_dhk = os.id_os_dhk
WHERE (r.id_karyawan = '$id_karyawan'
     OR (r.id_pengganti IS NOT NULL AND r.id_pengganti = '$id_karyawan' AND r.id_pengganti <> 0))
  AND r.tgl_realisasi_detail BETWEEN '$tanggal_mulai' AND '$tanggal_akhir'
ORDER BY r.tgl_realisasi_detail ASC
";

$result = $koneksi->query($sql);

// 2026-11-13 (borongan): peta total borongan per id_realisasi_detail Ã¢â‚¬â€
// upah ikut total borongan, bukan gaji pokok (sama seperti Kelola).
$bor_map_slip = [];
$ckBorSlip = $koneksi->query("SHOW TABLES LIKE 'tb_realisasi_borongan'");
if ($ckBorSlip && $ckBorSlip->num_rows > 0) {
    $qBorSlip = $koneksi->query("SELECT b.id_realisasi_detail, SUM(ROUND(b.qty * b.tarif)) AS total FROM tb_realisasi_borongan b JOIN tb_realisasi_detail d ON b.id_realisasi_detail = d.id_realisasi_detail WHERE (d.id_karyawan = '$id_karyawan' OR d.id_pengganti = '$id_karyawan') AND d.tgl_realisasi_detail BETWEEN '$tanggal_mulai' AND '$tanggal_akhir' GROUP BY b.id_realisasi_detail");
    while ($qBorSlip && ($br = $qBorSlip->fetch_assoc())) $bor_map_slip[(int)$br['id_realisasi_detail']] = (int)$br['total'];
}

// MULAI OUTPUT EXCEL (format tabel HTML)
$row1 = $result->fetch_assoc();
$namaKaryawan = $row1 ? $row1['nama_karyawan'] : 'TIDAK ADA DATA';

echo "<table border='1'>";
echo '
<tr>
    <td rowspan="2" style="width:80px; font-weight:bold; text-align:center; vertical-align:middle;">Bulan ' . $bulan . '</td>

    <td colspan="9" style="font-weight:bold; text-align:center; font-size:14pt;">SLIP UPAH</td>

    <td colspan="3" rowspan="2" style="font-weight:bold; text-align:center; vertical-align:middle;">OUTSOURCING : ' . ($row1['OS_DHK'] ?? '-') . '</td>
</tr>

<tr>
    <td colspan="9" style="font-weight:bold; text-align:left;">NAMA : ' . $namaKaryawan . '</td>
</tr>

<tr>
    <th>Tanggal</th>
    <th>Upah</th>
    <th>Jam Masuk</th>
    <th>Jam Pulang</th>
    <th>Istirahat Masuk</th>
    <th>Pot Telat</th>
    <th>Pot Istirahat</th>
    <th>Pot Pulang</th>
    <th>Pot Tidak Absen</th>
    <th>Pot Lainnya</th>
    <th>Lembur</th>
    <th>Total</th>

    <th>Karyawan Setuju</th>
    <th>OS</th>
    <th>HRD ' . ($row1['OS_DHK'] ?? 'DHK') . '</th>
</tr>
';
if($result->num_rows > 0) {
    $result->data_seek(0);
}
$no=1;
$totalKeseluruhan = 0;
while($row = $result->fetch_assoc()){
    // 2026-11-13: lembur tampil = jam Ãƒâ€” tarif EFEKTIF MASTER terkini.
    $row['lembur'] = lembur_display_rp($koneksi, $row);
    // Baris digantikan: tampil hanya di slip PENGGANTI (sebagai "Hadir").
    $id_pengganti_slip = (int)($row['id_pengganti'] ?? 0);
    $this_is_pg_slip = ($id_pengganti_slip > 0 && $id_pengganti_slip === (int)$id_karyawan);
    if ($id_pengganti_slip > 0 && !$this_is_pg_slip) continue;
    $shift_ket = $row['shift_ket'] ?? '';
    $is_flexible = (strpos(strtoupper($shift_ket), 'FLEXI') !== false);
    if ($id_pengganti_slip > 0) $is_flexible = true;

    $isLate = (!$is_flexible && !empty($row['ra_masuk']) && $row['ra_masuk'] != '00:00:00' && !empty($row['jam_masuk']) && $row['jam_masuk'] != '00:00:00' && strtotime($row['ra_masuk']) > strtotime($row['jam_masuk']));
    $isLateBreak = (!$is_flexible && !empty($row['ra_istirahat_masuk']) && $row['ra_istirahat_masuk'] != '00:00:00' && !empty($row['istirahat_masuk']) && $row['istirahat_masuk'] != '00:00:00' && strtotime($row['ra_istirahat_masuk']) > strtotime($row['istirahat_masuk']));
    $isEarlyOut = (!$is_flexible && !empty($row['ra_keluar']) && $row['ra_keluar'] != '00:00:00' && !empty($row['jam_keluar']) && $row['jam_keluar'] != '00:00:00' && strtotime($row['ra_keluar']) < strtotime($row['jam_keluar']));

    // Incomplete Logs
    $ada_masuk = !empty($row['ra_masuk']) && $row['ra_masuk'] != '00:00:00';
    $ada_keluar = !empty($row['ra_keluar']) && $row['ra_keluar'] != '00:00:00';
    $ada_ist = (!empty($row['ra_istirahat_masuk']) && $row['ra_istirahat_masuk'] != '00:00:00') || (!empty($row['ra_istirahat_keluar']) && $row['ra_istirahat_keluar'] != '00:00:00');
    $hasIncompleteMain = (($ada_masuk xor $ada_keluar) || (!$ada_masuk && !$ada_keluar && $ada_ist));
    // 2026-11-10: Denda tidak lengkap TIDAK lagi menghitung istirahat (samakan dengan preview web).
    $hasIncompleteBreak = false;

    $isEarlyBreak = (!$is_flexible && !empty($row['ra_istirahat_keluar']) && $row['ra_istirahat_keluar'] != '00:00:00' && !empty($row['istirahat_keluar']) && $row['istirahat_keluar'] != '00:00:00' && strtotime($row['ra_istirahat_keluar']) < strtotime($row['istirahat_keluar']));

    // Skip Denda if wage is 0 or status is "Digantikan"
    if ($row['r_upah'] == 0 || $row['status_rkk'] == 'Digantikan') {
        $potTelatValue = 0;
        $potIstirahatValue = 0;
        $potPulangValue = 0;
        $potTidakLengkapValue = 0;
    } else {
        $potTelatValue = $isLate ? $globalDendaMasuk : 0;
        $potIstirahatValue = ($isEarlyBreak ? $globalDendaIstirahatKeluar : 0) + ($isLateBreak ? $globalDendaIstirahatMasuk : 0);
        $potPulangValue = $isEarlyOut ? $globalDendaPulang : 0;
        $potTidakLengkapValue = ($hasIncompleteMain || $hasIncompleteBreak) ? $globalDendaTidakLengkap : 0;
    }
    if (!denda_aktif($koneksi, $row['tgl_realisasi_detail'] ?? '')) {
        $potTelatValue = 0; $potIstirahatValue = 0; $potPulangValue = 0; $potTidakLengkapValue = 0;
    }

    // 2026-11-13 (borongan): upah ikut total borongan, bukan gaji pokok.
    $bor_total_row = $bor_map_slip[(int)($row['id_realisasi_detail'] ?? 0)] ?? 0;
    if ($bor_total_row > 0) {
        $row['r_upah'] = $bor_total_row;
        $row['lembur'] = 0;
        // 2026-11-13 (revisi): denda telat & pulang awal TETAP kena buat borongan (Reza).
        $potIstirahatValue = 0;
        $potTidakLengkapValue = 0;
        $row['r_potongan_lainnya'] = 0;
    }

    $totalRow = ($row['r_upah'] + $row['lembur']) - ($potTelatValue + $potIstirahatValue + $potPulangValue + $potTidakLengkapValue + $row['r_potongan_lainnya']);

    echo "
    <tr>
     <td style='mso-number-format:\@; font-size: 8pt; white-space: nowrap;'>".date('d/m/Y', strtotime($row['tgl_realisasi_detail']))."</td>
        <td>".rupiah($row['r_upah'])."</td>
         <td>".$row['ra_masuk']."</td>
         <td>".$row['ra_keluar']."</td>
         <td>".(!empty($row['ra_istirahat_masuk']) && $row['ra_istirahat_masuk'] != '00:00:00' ? substr($row['ra_istirahat_masuk'], 0, 5) : '-')."</td>
          <td>".rupiah($potTelatValue)."</td>
        <td>".rupiah($potIstirahatValue)."</td>
        <td>".rupiah($potPulangValue)."</td>
        <td>".rupiah($potTidakLengkapValue)."</td>
        <td>".rupiah($row['r_potongan_lainnya'])."</td>
         <td>".rupiah($row['lembur'])."</td>
         <td style='font-weight:bold;'>".rupiah($totalRow)."</td>

        <td></td>
        <td></td>
         <td></td>
        
    </tr>
    ";

    $totalKeseluruhan += $totalRow;
    $no++;
}

// ===== Insentif bulanan dinamis (per orang, sama seperti preview slip.php) =====
$ins_bulanan = 0; $ins_rencana = 0; $ins_masuk = 0; $ins_diterima = 0; $ins_bulan_label = '';
$ckIns = $koneksi->query("SHOW COLUMNS FROM ms_karyawan LIKE 'insentif_bulanan'");
if ($ckIns && $ckIns->num_rows > 0) {
    $qIns = $koneksi->query("SELECT insentif_bulanan FROM ms_karyawan WHERE id_karyawan = '" . (int)$id_karyawan . "' LIMIT 1");
    $dIns = $qIns ? $qIns->fetch_assoc() : null;
    $ins_bulanan = (int)($dIns['insentif_bulanan'] ?? 0);
}
if ($ins_bulanan > 0 && !empty($tanggal_mulai)) {
    $ins_bln = date('Y-m', strtotime($tanggal_mulai));
    $ins_bulan_label = $bulanIndo[date('m', strtotime($tanggal_mulai))] . ' ' . date('Y', strtotime($tanggal_mulai));
    $qR = $koneksi->query("SELECT COUNT(DISTINCT R.tgl_rkk) AS j FROM tb_rkk R JOIN tb_rkk_detail RD ON RD.id_rkk = R.id_rkk WHERE RD.id_karyawan = '" . (int)$id_karyawan . "' AND DATE_FORMAT(R.tgl_rkk, '%Y-%m') = '$ins_bln'");
    $ins_rencana = (int)(($qR ? $qR->fetch_assoc() : null)['j'] ?? 0);
    $qM = $koneksi->query("SELECT COUNT(*) AS j FROM tb_realisasi_detail WHERE (id_karyawan = '" . (int)$id_karyawan . "' OR id_pengganti = '" . (int)$id_karyawan . "') AND DATE_FORMAT(tgl_realisasi_detail, '%Y-%m') = '$ins_bln' AND r_status = 'Hadir'");
    $ins_masuk = (int)(($qM ? $qM->fetch_assoc() : null)['j'] ?? 0);
    if ($ins_rencana > 0) {
        $ins_diterima = (int)round($ins_bulanan * min($ins_masuk, $ins_rencana) / $ins_rencana);
    }
}

// Tambahkan Baris Subtotal
echo "
<tr style='font-weight:bold; background-color:#f8f9fa;'>
    <td colspan='11' style='text-align:right; height:30px; vertical-align:middle;'>SUBTOTAL GAJI</td>
    <td style='text-align:right; vertical-align:middle; background-color:#e0f2fe; color:#1e40af;'>" . rupiah($totalKeseluruhan) . "</td>
    <td colspan='3'></td>
</tr>";

if ($ins_bulanan > 0) {
    echo "
<tr style='font-weight:bold; background-color:#fffbeb;'>
    <td colspan='11' style='text-align:right; height:30px; vertical-align:middle;'>INSENTIF BULANAN &mdash; " . $ins_bulan_label . "</td>
    <td style='text-align:right; vertical-align:middle;'>" . rupiah($ins_bulanan) . "</td>
    <td colspan='3'></td>
</tr>
<tr>
    <td colspan='11' style='text-align:right; vertical-align:middle;'>HARI KERJA RENCANA (SEBULAN)</td>
    <td style='text-align:right; vertical-align:middle;'>" . $ins_rencana . " hari</td>
    <td colspan='3'></td>
</tr>
<tr>
    <td colspan='11' style='text-align:right; vertical-align:middle;'>HARI MASUK (REALISASI)</td>
    <td style='text-align:right; vertical-align:middle;'>" . $ins_masuk . " hari</td>
    <td colspan='3'></td>
</tr>
<tr style='font-weight:bold; background-color:#ecfdf5;'>
    <td colspan='11' style='text-align:right; height:30px; vertical-align:middle;'>INSENTIF DITERIMA</td>
    <td style='text-align:right; vertical-align:middle; color:#065f46;'>" . rupiah($ins_diterima) . "</td>
    <td colspan='3'></td>
</tr>";
}

echo "</table>";
?>