<?php
// 2026-11-25 TARIK_SAMA: fungsi grouping tap yang SAMA dengan halaman Tarik Data.
// Dipakai sync realisasi supaya tanggal & pasangan masuk/pulang identik dengan
// tampilan halaman Tarik Data (merge shift malam maks 16 jam, label = tanggal
// tap pertama).
if (!function_exists('group_taps_by_pin_date')) {
    function group_taps_by_pin_date($koneksi, $tgl_awal, $tgl_akhir, $os_pin_sub = '', $shift_map = []) {
        $grouped = [];
        $qa = $koneksi->real_escape_string((string)$tgl_awal);
        $qb = $koneksi->real_escape_string((string)$tgl_akhir);
        $db_records = $koneksi->query("SELECT * FROM tb_record WHERE tgl BETWEEN '$qa' AND '$qb'" . $os_pin_sub . " ORDER BY tgl ASC, id_record ASC");
        if (!$db_records) return $grouped;

        // 2026-11-30 LUPA_PULANG: jumlah tap per PIN|tanggal dipakai untuk
        // memutuskan apakah tap dini hari boleh "dipinjam" sebagai pulang H-1.
        $tap_count = [];
        $qtc = $koneksi->query("SELECT TRIM(userid) AS pin, tgl, COUNT(*) AS jml FROM tb_record WHERE tgl BETWEEN '$qa' AND '$qb'" . $os_pin_sub . " GROUP BY TRIM(userid), tgl");
        while ($qtc && ($rtc = $qtc->fetch_assoc())) {
            $tap_count[trim((string)$rtc['pin']) . '_' . $rtc['tgl']] = (int)$rtc['jml'];
        }

        while ($row_rec = $db_records->fetch_assoc()) {
            $PIN = trim((string)$row_rec['userid']);
            $DateTime = $row_rec['detail_waktu'];
            $Status = $row_rec['status'];
            $rec_tgl = $row_rec['tgl'];

            $time = substr($DateTime, 11, 5);
            $is_merged = false;
            $prev_date = date('Y-m-d', strtotime('-1 day', strtotime($rec_tgl)));
            $prev_key = $PIN . '_' . $prev_date;

            // 2026-11-28 DINI_HARI: tap 00:00-06:00 biasanya PULANG dari shift
            // hari sebelumnya (shift 13-01 / 15-03). Kalau grup H-1 punya tap
            // terakhir dalam 8 jam sebelum tap ini, gabungkan ke grup H-1
            // supaya tap itu tidak dianggap MASUK hari ini.
            $shift_prev = $shift_map[$prev_key] ?? null;
            $is_shift_malam = ($shift_prev !== null && !empty($shift_prev['m']) && !empty($shift_prev['k'])
                && substr((string)$shift_prev['m'], 0, 2) >= '12' && substr((string)$shift_prev['k'], 0, 2) <= '12');
            $shift_mulai_sore = ($shift_prev !== null && !empty($shift_prev['m']) && substr((string)$shift_prev['m'], 0, 2) >= '10');
            $shift_hari_ini = $shift_map[$PIN . '_' . $rec_tgl] ?? null;
            // 2026-11-30: jadwal FLEKSIBEL (00:00-00:00) bukan jadwal nyata.
            // Kalau ikut dihitung, tap 01:03 selalu "cocok jadwal hari ini"
            // sehingga aturan gabung ke shift malam H-1 tidak pernah jalan.
            $m_hari_ini = (string)($shift_hari_ini['m'] ?? '');
            $k_hari_ini = (string)($shift_hari_ini['k'] ?? '');
            $jadwal_hari_ini_nyata = ($m_hari_ini !== '' && $k_hari_ini !== ''
                && !(substr($m_hari_ini, 0, 2) === '00' && substr($k_hari_ini, 0, 2) === '00'));
            $tap_cocok_jadwal_hari_ini = false;
            $dist_mulai_hari_ini = null;
            if ($jadwal_hari_ini_nyata) {
                $dist_mulai_hari_ini = abs(strtotime($rec_tgl . ' ' . $time) - strtotime($rec_tgl . ' ' . $m_hari_ini));
                $tap_cocok_jadwal_hari_ini = ($dist_mulai_hari_ini <= 2 * 3600);
            }
            // Jarak tap ke jam pulang jadwal H-1 (shift malam pulangnya besok).
            $dist_pulang_prev = null;
            $delta_pulang_prev = null;
            if ($is_shift_malam && !empty($shift_prev['k'])) {
                $out_date_prev = (substr((string)$shift_prev['k'], 0, 2) < substr((string)$shift_prev['m'], 0, 2)) ? $rec_tgl : $prev_date;
                $delta_pulang_prev = strtotime($rec_tgl . ' ' . $time) - strtotime($out_date_prev . ' ' . $shift_prev['k']);
                $dist_pulang_prev = abs($delta_pulang_prev);
            }
            $skip_klaim = false;
            if ($dist_pulang_prev !== null && $dist_mulai_hari_ini !== null && $dist_mulai_hari_ini < $dist_pulang_prev) {
                // Tap lebih dekat ke jam masuk H+1 -> itu MASUK, pulang H-1 tetap kosong.
                $skip_klaim = true;
            }
            if (($tap_count[$PIN . '_' . $rec_tgl] ?? 0) <= 1
                && !($delta_pulang_prev !== null && $delta_pulang_prev >= -1800 && $delta_pulang_prev <= 5 * 3600)) {
                // Cuma satu tap hari ini dan tidak masuk jendela pulang H-1
                // (maks 5 jam setelah jadwal): jangan dipinjam (lupa absen pulang).
                $skip_klaim = true;
            }
            if (!$tap_cocok_jadwal_hari_ini && !$skip_klaim && ($is_shift_malam || $shift_mulai_sore) && (int)substr($time, 0, 2) < 6 && isset($grouped[$prev_key]) && !empty($grouped[$prev_key]['masuk'])) {
                $g_prev = $grouped[$prev_key];
                $anchor_str = !empty($g_prev['pulang']) ? $g_prev['pulang'] : '';
                if ($anchor_str === '' && !empty($g_prev['raw_times'])) {
                    $last_rt = end($g_prev['raw_times']);
                    $anchor_str = $last_rt['time'] ?? '';
                }
                if ($anchor_str !== '') {
                    $anchor_ts = strtotime($prev_date . ' ' . $anchor_str);
                    $curr_ts_dini = strtotime($rec_tgl . ' ' . $time);
                    $diff_dini = ($curr_ts_dini - $anchor_ts) / 3600;
                    if (abs($diff_dini) * 3600 <= 600) {
                        // Tap kembar dari mesin (mis. 05:20:32 & 05:20:35):
                        // jangan dibuat grup hari ini lagi, biar tidak jadi
                        // "pulang" ganda di dua realisasi.
                        continue;
                    }
                    if ($diff_dini > 0 && $diff_dini <= 15) {
                        $grouped[$prev_key]['pulang'] = $time;
                        $grouped[$prev_key]['raw_times'][] = ['time' => $time, 'status' => $Status, 'tgl' => $rec_tgl];
                        continue;
                    }
                }
            }

            // Tap pagi hari ini bisa jadi PULANG dari shift malam hari sebelumnya
            // (mis. shift 19-07: masuk 19:04 H-1, pulang 07:13 H+1). Kalau tap
            // terakhir/pulang grup H-1 ada di sore/malam (>=18:00) dan jaraknya
            // <=16 jam, gabungkan ke grup H-1, jangan jadikan masuk hari ini.
            if (!$tap_cocok_jadwal_hari_ini && !$skip_klaim && $is_shift_malam && (int)substr($time, 0, 2) <= 12 && isset($grouped[$prev_key]) && !empty($grouped[$prev_key]['masuk'])) {
                $g_prev2 = $grouped[$prev_key];
                $anchor2 = !empty($g_prev2['pulang']) ? $g_prev2['pulang'] : '';
                if ($anchor2 === '' && !empty($g_prev2['raw_times'])) {
                    $last_rt2 = end($g_prev2['raw_times']);
                    $anchor2 = $last_rt2['time'] ?? '';
                }
                if ($anchor2 !== '' && (int)substr($anchor2, 0, 2) >= 18) {
                    $anchor_ts2 = strtotime($prev_date . ' ' . $anchor2);
                    $curr_ts2 = strtotime($rec_tgl . ' ' . $time);
                    $diff2 = ($curr_ts2 - $anchor_ts2) / 3600;
                    if ($diff2 > 0 && $diff2 <= 15) {
                        $grouped[$prev_key]['pulang'] = $time;
                        $grouped[$prev_key]['raw_times'][] = ['time' => $time, 'status' => $Status, 'tgl' => $rec_tgl];
                        continue;
                    }
                }
            }

            // Merge 16 jam dari jam MASUK H-1 hanya untuk grup yang mulai sore/malam
            // (>=18:00). Kalau H-1 mulai pagi/siang, tap dini hari hari ini lebih
            // mungkin MASUK hari ini, bukan pulang H-1.
            if (!$tap_cocok_jadwal_hari_ini && !$skip_klaim && isset($grouped[$prev_key]) && !empty($grouped[$prev_key]['masuk'])
                && (int)substr((string)$grouped[$prev_key]['masuk'], 0, 2) >= 18) {
                $prev_masuk = $grouped[$prev_key]['masuk'];
                $prev_pulang = $grouped[$prev_key]['pulang'] ?? '';

                $in_timestamp = strtotime($prev_date . ' ' . $prev_masuk);
                $curr_timestamp = strtotime($rec_tgl . ' ' . $time);
                $diff_hours = ($curr_timestamp - $in_timestamp) / 3600;

                if ($diff_hours > 0 && $diff_hours <= 15) {
                    $is_valid_merge = false;
                    if (empty($prev_pulang)) {
                        $is_valid_merge = true;
                    } else {
                        $prev_pulang_diff = (strtotime($prev_date . ' ' . $prev_pulang) - $in_timestamp) / 3600;
                        if ($prev_pulang_diff <= 15) $is_valid_merge = true;
                    }

                    if ($is_valid_merge) {
                        $prev_pulang_ts = !empty($prev_pulang) ? strtotime($prev_date . ' ' . $prev_pulang) : 0;
                        if (empty($prev_pulang) || $curr_timestamp > $prev_pulang_ts) {
                            $grouped[$prev_key]['pulang'] = $time;
                        }
                        $grouped[$prev_key]['raw_times'][] = ['time' => $time, 'status' => $Status, 'tgl' => $rec_tgl];
                        $is_merged = true;
                    }
                }
            }

            if (!$is_merged) {
                $key = $PIN . '_' . $rec_tgl;
                if (!isset($grouped[$key])) {
                    $grouped[$key] = [
                        'pin' => $PIN,
                        'date' => $rec_tgl,
                        'masuk' => '',
                        'istirahat_keluar' => '',
                        'istirahat_masuk' => '',
                        'pulang' => '',
                        'raw_times' => []
                    ];
                }

                $grouped[$key]['raw_times'][] = ['time' => $time, 'status' => $Status, 'tgl' => $rec_tgl];

                if ($Status == 0) {
                    if ($grouped[$key]['masuk'] == '' || $time < $grouped[$key]['masuk']) $grouped[$key]['masuk'] = $time;
                } elseif ($Status == 2) {
                    if ($grouped[$key]['istirahat_keluar'] == '' || $time < $grouped[$key]['istirahat_keluar']) $grouped[$key]['istirahat_keluar'] = $time;
                } elseif ($Status == 3) {
                    if ($grouped[$key]['istirahat_masuk'] == '' || $time < $grouped[$key]['istirahat_masuk']) $grouped[$key]['istirahat_masuk'] = $time;
                } elseif ($Status == 1) {
                    if ($grouped[$key]['pulang'] == '' || $time > $grouped[$key]['pulang']) $grouped[$key]['pulang'] = $time;
                }
            }
        }

        // Fallback jika tombol status tidak ditekan di mesin
        foreach ($grouped as $key => &$row) {
            if (empty($row['masuk']) && empty($row['pulang']) && !empty($row['raw_times'])) {
                usort($row['raw_times'], function($a, $b) {
                    return strcmp($a['time'], $b['time']);
                });
                $row['masuk'] = $row['raw_times'][0]['time'];
                if (count($row['raw_times']) > 1) {
                    $row['pulang'] = $row['raw_times'][count($row['raw_times']) - 1]['time'];
                }
            }
        }
        unset($row);

        // Fix: kalau masuk == pulang (1 tap kehitung 2x), kosongkan pulang
        foreach ($grouped as $key => &$row) {
            if (!empty($row['masuk']) && $row['masuk'] == $row['pulang']) {
                $row['pulang'] = '';
            }
        }
        unset($row);

        // FIX shift malam: merge lintas hari yang terpisah
        $keys = array_keys($grouped);
        sort($keys);
        foreach ($keys as $k) {
            if (!isset($grouped[$k])) continue;
            if (empty($grouped[$k]['masuk']) || !empty($grouped[$k]['pulang'])) continue;
            list($pin_k, $date_k) = explode('_', $k, 2);
            $next_date = date('Y-m-d', strtotime($date_k . ' +1 day'));
            $next_key = $pin_k . '_' . $next_date;
            if (!isset($grouped[$next_key])) continue;
            $next = $grouped[$next_key];
            if (!empty($next['masuk']) || empty($next['pulang'])) {
                if (empty($next['pulang']) && !empty($next['masuk']) && count($next['raw_times']) == 1) {
                    $tNext = $next['masuk'];
                    if (strtotime("1970-01-01 $tNext") < strtotime("1970-01-01 12:00:00")) {
                        $next['pulang'] = $next['masuk']; $next['masuk'] = '';
                    } else continue;
                } else continue;
            }
            $in_ts = strtotime($date_k . ' ' . $grouped[$k]['masuk']);
            $out_ts = strtotime($next_date . ' ' . $next['pulang']);
            $diff = ($out_ts - $in_ts) / 3600;
            if ($diff > 0 && $diff <= 15) {
                $grouped[$k]['pulang'] = $next['pulang'];
                $grouped[$k]['raw_times'] = array_merge($grouped[$k]['raw_times'], $next['raw_times']);
                unset($grouped[$next_key]);
            }
        }

        // Fix: tap tunggal berstatus pulang = anggap MASUK
        foreach ($grouped as $key => &$row) {
            if (empty($row['masuk']) && !empty($row['pulang']) && count($row['raw_times'] ?? []) <= 1) {
                $row['masuk'] = $row['pulang'];
                $row['pulang'] = '';
            }
        }
        unset($row);

        // Fix: mesin kirim semua status IN -> pulang tidak terisi
        foreach ($grouped as $key => &$row) {
            if (!empty($row['masuk']) && empty($row['pulang']) && count($row['raw_times'] ?? []) > 1) {
                $times = array_column($row['raw_times'], 'time');
                rsort($times);
                if ($times[0] !== $row['masuk']) $row['pulang'] = $times[0];
            }
        }
        unset($row);

        return $grouped;
    }
}

