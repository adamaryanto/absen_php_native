<?php 
$host = '127.0.0.1'; 
$user = 'root'; 
$pass = ''; 
$database = 'tes_import_13';

$koneksi = mysqli_connect($host, $user, $pass); 
mysqli_select_db($koneksi, $database); 

if (!$koneksi) {
    echo "failure";
}

// Tanggal mulai denda berlaku (kosong = semua tanggal)
function denda_mulai_tgl($koneksi)
{
    static $cached = null;
    if ($cached !== null) return $cached;
    $cached = '';
    $ck = @$koneksi->query("SHOW COLUMNS FROM tb_denda LIKE 'denda_mulai_tgl'");
    if ($ck && $ck->num_rows > 0) {
        $q = @$koneksi->query("SELECT denda_mulai_tgl FROM tb_denda LIMIT 1");
        if ($q && ($r = $q->fetch_assoc()) && !empty($r['denda_mulai_tgl'])) $cached = $r['denda_mulai_tgl'];
    }
    return $cached;
}

function denda_aktif($koneksi, $tgl)
{
    $mulai = denda_mulai_tgl($koneksi);
    return ($mulai === '' || $tgl >= $mulai);
}
?>
