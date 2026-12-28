<?php

namespace App\Services;

use App\Models\Keluarga;
use App\Models\Individu;
use App\Models\Demographic;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Writer\Xls;

class DtsenImportService
{
    /**
     * Kamus Lengkap Sinonim & Sandi Kode Variabel Acuan Metadata BAST DTSEN 2026
     */
    public static function getSynonymDictionary(): array
    {
        return [
            // Demografi Utama (Set Individu)
            'nomor_induk_kependudukan' => ['nik', 'nomor_induk_kependudukan', 'no_nik', 'id_penduduk', 'no_ktp', 'nomor_ktp', 'nik_ktp', 'b1_r101', 'r101', 'kd_nik', 'sandi_nik', 'v101', '101'],
            'nomor_kartu_keluarga' => ['kk', 'no_kk', 'nomor_kartu_keluarga', 'no_kartu_keluarga', 'id_kk', 'nokk', 'b1_r102', 'r102', 'kd_kk', 'sandi_kk', 'v102', '102'],
            'nama' => ['nama', 'nama_lengkap', 'nama_subjek', 'nama_warga', 'name', 'fullname', 'nama_penduduk', 'b4_r401', 'r401', 'nama_art', 'v401', '401'],
            'tanggal_lahir' => ['tanggal_lahir', 'tgl_lahir', 'dob', 'birth_date', 'tgl_birth', 'b4_r404', 'r404', 'tgl_lhr', 'v404', '404'],
            'jenis_kelamin' => ['jenis_kelamin', 'jk', 'gender', 'sex', 'kelamin', 'b4_r403', 'r403', 'kd_jk', 'v403', '403'],
            'status_hubungan_keluarga' => ['status_hubungan_keluarga', 'hub_keluarga', 'hub_kel', 'shdk', 'hubungan_keluarga', 'relationship', 'b4_r402', 'r402', 'v402', '402'],
            'status_kawin' => ['status_kawin', 'status_pernikahan', 'marital_status', 'st_kawin', 'st_nikah', 'b4_r406', 'r406', 'v406', '406'],
            'usia' => ['usia', 'umur', 'age', 'tahun_usia', 'b4_r405', 'r405', 'umur_thn', 'v405', '405'],
            'gaji' => ['gaji', 'gaji_bulanan', 'pendapatan', 'penghasilan', 'salary', 'income', 'gaji_pokok', 'upah', 'take_home_pay', 'pendapatan_bulanan', 'b4_r409', 'r409', 'gaji_val', 'v409', '409'],

            // Jaminan Sosial & Pendidikan
            'pbi_nas' => ['pbi_nas', 'pbi_nasional', 'pbi_apbn', 'pbi_jkn', 'bpjs_pbi_nasional', 'b4_r407a', 'r407a', 'pbi_n'],
            'pbi_pemda' => ['pbi_pemda', 'pbi_daerah', 'pbi_apbd', 'bpjs_pbi_pemda', 'b4_r407b', 'r407b', 'pbi_d'],
            'partisipasi_sekolah' => ['partisipasi_sekolah', 'partisipasi_sekolah_tingkat', 'status_sekolah', 'sekolah', 'school_participation', 'b4_r407', 'r407', 'v407', '407'],
            'jenjang_tertinggi_yang_diduduki' => ['jenjang_tertinggi_yang_diduduki', 'jenjang_tertinggi', 'jenjang_diduduki', 'tingkat_sekolah', 'b4_r408a', 'r408a'],
            'kelas_tertinggi_yang_diduduki' => ['kelas_tertinggi_yang_diduduki', 'kelas_tertinggi', 'kelas_diduduki', 'kelas_sekolah', 'b4_r408b', 'r408b'],
            'ijazah_tertinggi_yang_dimiliki' => ['ijazah_tertinggi_yang_dimiliki', 'ijazah_tertinggi', 'ijazah', 'pendidikan_terakhir', 'education_level', 'b4_r408c', 'r408c'],

            // Pekerjaan & Ekonomi
            'status_bekerja' => ['status_bekerja', 'pekerjaan', 'pekerjaan_utama', 'status_kerja', 'work_status', 'occupation', 'b4_r408', 'r408', 'is_working', 'st_kerja', 'v408', '408'],
            'lapangan_usaha_dari_pekerjaan_utama' => ['lapangan_usaha_dari_pekerjaan_utama', 'lapangan_usaha', 'sektor_pekerjaan', 'bidang_usaha', 'industry', 'b4_r410', 'r410', 'v410', '410'],
            'status_dalam_pekerjaan_utama' => ['status_dalam_pekerjaan_utama', 'status_pekerjaan', 'kedudukan_bekerja', 'job_status', 'b4_r411', 'r411'],
            'kepemilikan_usaha' => ['kepemilikan_usaha', 'memiliki_usaha', 'punya_usaha', 'has_business', 'b4_r412', 'r412'],
            'jumlah_usaha' => ['jumlah_usaha', 'jml_usaha', 'banyak_usaha', 'business_count', 'b4_r413', 'r413'],
            'lapangan_usaha_dari_usaha_utama' => ['lapangan_usaha_dari_usaha_utama', 'lapangan_usaha_omzet', 'sektor_usaha', 'b4_r414', 'r414'],
            'jumlah_pekerja_yang_dibayar_dari_usaha_utama' => ['jumlah_pekerja_yang_dibayar_dari_usaha_utama', 'pekerja_dibayar', 'karyawan_dibayar', 'b4_r415', 'r415'],
            'jumlah_pekerja_yang_tidak_dibayar_dari_usaha_utama' => ['jumlah_pekerja_yang_tidak_dibayar_dari_usaha_utama', 'pekerja_tidak_dibayar', 'karyawan_keluarga', 'b4_r416', 'r416'],
            'omzet_usaha_utama' => ['omzet_usaha_utama', 'omzet', 'omset', 'pendapatan_usaha', 'business_turnover', 'b4_r417', 'r417'],

            // Kesehatan & Disabilitas
            'kondisi_gizi' => ['kondisi_gizi', 'stunting', 'wasting', 'gizi', 'nutritional_status', 'b4_r423', 'r423'],
            'penglihatan' => ['penglihatan', 'gangguan_penglihatan', 'mata', 'vision', 'b4_r424a', 'r424a'],
            'pendengaran' => ['pendengaran', 'gangguan_pendengaran', 'telinga', 'hearing', 'b4_r424b', 'r424b'],
            'berjalan_atau_naik_tangga' => ['berjalan_atau_naik_tangga', 'berjalan', 'mobilitas', 'walking', 'b4_r424c', 'r424c'],
            'menggunakan_tangan_jari' => ['menggunakan_tangan_jari', 'penggunaan_tangan', 'motorik_halus', 'hands_use', 'b4_r424d', 'r424d'],
            'belajar_kemampuan_intelektual' => ['belajar_kemampuan_intelektual', 'kemampuan_belajar', 'intelektual', 'learning_ability', 'b4_r424e', 'r424e'],
            'pengendalian_perilaku' => ['pengendalian_perilaku', 'perilaku', 'behavior_control', 'b4_r424f', 'r424f'],
            'berbicara_komunikasi' => ['berbicara_komunikasi', 'berbicara', 'komunikasi', 'speaking', 'b4_r424g', 'r424g'],
            'mengurus_diri' => ['mengurus_diri', 'kemandirian', 'self_care', 'b4_r424h', 'r424h'],
            'mengingat_berkonsentrasi' => ['mengingat_berkonsentrasi', 'mengingat', 'konsentrasi', 'memory_focus', 'b4_r424i', 'r424i'],
            'kesedihan_depresi' => ['kesedihan_depresi', 'depresi', 'kesehatan_mental', 'depression', 'b4_r424j', 'r424j'],
            'penyakit_kronis' => ['penyakit_kronis', 'penyakit_menahun', 'chronic_disease', 'b4_r425', 'r425'],

            // Alamat KTP & Wilayah
            'provinsi' => ['provinsi', 'prov', 'provinsi_ktp', 'kd_prov', 'b1_r101_prov'],
            'kabupaten_kota' => ['kabupaten_kota', 'kabupaten', 'kota', 'kab', 'kab_kota', 'kota_kabupaten', 'kd_kab'],
            'kecamatan' => ['kecamatan', 'kec', 'kd_kec'],
            'kelurahan_desa' => ['kelurahan_desa', 'kelurahan', 'desa', 'kel', 'kd_kel', 'kd_desa'],
            'rt_ktp' => ['rt_ktp', 'rt', 'no_rt'],
            'rw_ktp' => ['rw_ktp', 'rw', 'no_rw'],
            'alamat_ktp' => ['alamat_ktp', 'alamat_e_ktp', 'alamat_ktpel', 'alamat_identitas'],
            'alamat' => ['alamat', 'alamat_lengkap', 'alamat_keluarga', 'alamat_rumah', 'nama_jalan', 'domisili', 'address'],
            'status_daerah' => ['status_daerah', 'status_daerah_pencacahan', 'r105', 'b1_r105'],
            'status_pemerintahan_desa' => ['status_pemerintahan_desa', 'status_desa', 'status_kelurahan', 'r301', 'b1_r301'],
            'pekerjaan_ktp' => ['pekerjaan_ktp', 'pekerjaan_ktp_elektronik', 'pekerjaan_ktpel'],
            'pendidikan_akhir_ktp' => ['pendidikan_akhir_ktp', 'pendidikan_ktp', 'ijazah_ktp'],

            // Variabel Rumah Tangga / Keluarga
            'desil_nasional' => ['desil', 'desil_nasional', 'desil_kesejahteraan', 'desil_ekonomi', 'quintile', 'kategori_desil', 'desil_pdt', 'desil_dtsen', 'desil_sosial', 'b1_r104', 'r104'],
            'desil_provinsi' => ['desil_provinsi', 'desil_prov', 'desil_p'],
            'desil_kabupaten_kota' => ['desil_kabupaten_kota', 'desil_kab', 'desil_kota', 'desil_k'],
            'id_pelanggan_pln' => ['id_pelanggan_pln', 'id_pln', 'no_pln', 'nomor_pln', 'pln_id', 'b3_r301', 'r301'],
            'status_kepemilikan_rumah' => ['status_kepemilikan_rumah', 'kepemilikan_bangunan', 'status_rumah', 'house_ownership', 'b2_r204', 'r204'],
            'jenis_lantai_terluas' => ['jenis_lantai_terluas', 'jenis_lantai', 'lantai', 'lantai_terluas', 'floor_type', 'b2_r201', 'r201', '201'],
            'luas_lantai' => ['luas_lantai', 'luas_bangunan', 'luas_rumah', 'floor_area', 'b2_r205', 'r205'],
            'jenis_dinding_terluas' => ['jenis_dinding_terluas', 'jenis_dinding', 'dinding', 'wall_type', 'b2_r203', 'r203'],
            'jenis_atap_terluas' => ['jenis_atap_terluas', 'jenis_atap', 'atap', 'atap_terluas', 'roof_type', 'b2_r202', 'r202', '202'],
            'sumber_air_minum_utama' => ['sumber_air_minum_utama', 'sumber_air_minum', 'sumber_air', 'air_minum', 'water_source', 'b2_r206', 'r206', '206'],
            'sumber_penerangan_utama' => ['sumber_penerangan_utama', 'sumber_penerangan', 'penerangan', 'listrik', 'light_source', 'b3_r302', 'r302'],
            'daya_terpasang' => ['daya_terpasang', 'daya_listrik', 'watt_pln', 'power_capacity', 'b3_r303', 'r303'],
            'bahan_bakar_utama_memasak' => ['bahan_bakar_utama_memasak', 'bahan_bakar_memasak', 'memasak', 'cooking_fuel', 'b2_r207', 'r207'],
            'fasilitas_bab' => ['fasilitas_bab', 'tempat_bab', 'sanitasi_bab', 'toilet', 'b2_r208', 'r208'],
            'jenis_kloset' => ['jenis_kloset', 'kloset', 'closet_type', 'b2_r209', 'r209'],
            'pembuangan_akhir_tinja' => ['pembuangan_akhir_tinja', 'septic_tank', 'pembuangan_tinja', 'b2_r210', 'r210'],

            // Aset Bergerak
            'aset_bergerak_tabung_gas' => ['aset_bergerak_tabung_gas', 'tabung_gas', 'gas_5kg', 'aset_gas', 'b3_r304a', 'r304a'],
            'aset_bergerak_lemari_es' => ['aset_bergerak_lemari_es', 'lemari_es', 'kulkas', 'refrigerator', 'b3_r304b', 'r304b'],
            'aset_bergerak_ac' => ['aset_bergerak_ac', 'ac', 'pendingin_ruangan', 'b3_r304c', 'r304c'],
            'aset_bergerak_pemanas_air' => ['aset_bergerak_pemanas_air', 'pemanas_air', 'water_heater', 'b3_r304d', 'r304d'],
            'aset_bergerak_telepon_rumah' => ['aset_bergerak_telepon_rumah', 'telepon_rumah', 'telp_kabel', 'b3_r304e', 'r304e'],
            'aset_bergerak_tv_datar' => ['aset_bergerak_tv_datar', 'tv_datar', 'tv_lcd', 'tv_led', 'b3_r304f', 'r304f'],
            'aset_bergerak_emas_perhiasan' => ['aset_bergerak_emas_perhiasan', 'emas', 'perhiasan', 'gold', 'b3_r304g', 'r304g'],
            'aset_bergerak_komputer_laptop_tablet' => ['aset_bergerak_komputer_laptop_tablet', 'laptop', 'komputer', 'tablet', 'b3_r304h', 'r304h'],
            'aset_bergerak_sepeda_motor' => ['aset_bergerak_sepeda_motor', 'sepeda_motor', 'motor', 'motorcycle', 'b3_r304i', 'r304i'],
            'aset_bergerak_sepeda' => ['aset_bergerak_sepeda', 'sepeda', 'bicycle', 'b3_r304j', 'r304j'],
            'aset_bergerak_mobil' => ['aset_bergerak_mobil', 'mobil', 'car', 'b3_r304k', 'r304k'],
            'aset_bergerak_perahu' => ['aset_bergerak_perahu', 'perahu', 'boat', 'b3_r304l', 'r304l'],
            'aset_bergerak_kapal_perahu_motor' => ['aset_bergerak_kapal_perahu_motor', 'perahu_motor', 'kapal_motor', 'b3_r304m', 'r304m'],
            'aset_bergerak_smartphone' => ['aset_bergerak_smartphone', 'smartphone', 'hp', 'handphone', 'b3_r304n', 'r304n'],

            // Aset Tidak Bergerak & Ternak
            'aset_tidak_bergerak_lahan_lainnya' => ['aset_tidak_bergerak_lahan_lainnya', 'lahan_lain', 'tanah_lain', 'b3_r305a', 'r305a'],
            'aset_tidak_bergerak_rumah_lainnya' => ['aset_tidak_bergerak_rumah_lainnya', 'rumah_lain', 'properti_lain', 'b3_r305b', 'r305b'],
            'jumlah_ternak_sapi' => ['jumlah_ternak_sapi', 'ternak_sapi', 'sapi', 'b3_r306a', 'r306a'],
            'jumlah_ternak_kerbau' => ['jumlah_ternak_kerbau', 'ternak_kerbau', 'kerbau', 'b3_r306b', 'r306b'],
            'jumlah_ternak_kuda' => ['jumlah_ternak_kuda', 'ternak_kuda', 'kuda', 'b3_r306c', 'r306c'],
            'jumlah_ternak_babi' => ['jumlah_ternak_babi', 'ternak_babi', 'babi', 'b3_r306d', 'r306d'],
            'jumlah_ternak_kambing_domba' => ['jumlah_ternak_kambing_domba', 'ternak_kambing', 'kambing', 'domba', 'b3_r306e', 'r306e'],
        ];
    }

    /**
     * Label Resmi Berdasarkan Acuan Metadata BAST DTSEN 2026
     */
    public static function getCanonicalLabels(): array
    {
        return [
            'gaji' => 'Gaji Bulanan (Rp)',
            'nomor_induk_kependudukan' => 'Nomor Induk Kependudukan (NIK)',
            'nomor_kartu_keluarga' => 'Nomor Kartu Keluarga (KK)',
            'nama' => 'Nama Lengkap',
            'usia' => 'Usia (Tahun)',
            'desil_nasional' => 'Desil Kesejahteraan',
            'jenis_kelamin' => 'Jenis Kelamin',
            'tanggal_lahir' => 'Tanggal Lahir',
            'alamat_ktp' => 'Alamat KTP',
            'provinsi' => 'Provinsi',
            'kabupaten_kota' => 'Kabupaten/Kota',
            'kecamatan' => 'Kecamatan',
            'kelurahan_desa' => 'Kelurahan/Desa',
            'rt_ktp' => 'RT',
            'rw_ktp' => 'RW',
            'status_bekerja' => 'Status Bekerja',
            'status_kawin' => 'Status Kawin',
            'status_hubungan_keluarga' => 'Status Hubungan Keluarga',
            'pbi_nas' => 'PBI Nasional',
            'pbi_pemda' => 'PBI Pemda',
            'partisipasi_sekolah' => 'Partisipasi Sekolah',
            'jenjang_tertinggi_yang_diduduki' => 'Jenjang Diduduki',
            'kelas_tertinggi_yang_diduduki' => 'Kelas Diduduki',
            'ijazah_tertinggi_yang_dimiliki' => 'Ijazah Dimiliki',
            'lapangan_usaha_dari_pekerjaan_utama' => 'Lapangan Usaha Utama',
            'status_dalam_pekerjaan_utama' => 'Status Pekerjaan Utama',
            'kepemilikan_usaha' => 'Kepemilikan Usaha',
            'jumlah_usaha' => 'Jumlah Usaha',
            'lapangan_usaha_dari_usaha_utama' => 'Lapangan Usaha Usaha Utama',
            'jumlah_pekerja_yang_dibayar_dari_usaha_utama' => 'Pekerja Dibayar',
            'jumlah_pekerja_yang_tidak_dibayar_dari_usaha_utama' => 'Pekerja Tidak Dibayar',
            'omzet_usaha_utama' => 'Omzet Usaha Utama',
            'kondisi_gizi' => 'Kondisi Gizi (Wasting/Stunting)',
            'penglihatan' => 'Penglihatan',
            'pendengaran' => 'Pendengaran',
            'berjalan_atau_naik_tangga' => 'Berjalan / Naik Tangga',
            'menggunakan_tangan_jari' => 'Penggunaan Tangan & Jari',
            'belajar_kemampuan_intelektual' => 'Kemampuan Intelektual',
            'pengendalian_perilaku' => 'Pengendalian Perilaku',
            'berbicara_komunikasi' => 'Berbicara / Komunikasi',
            'mengurus_diri' => 'Mengurus Diri',
            'mengingat_berkonsentrasi' => 'Mengingat & Konsentrasi',
            'kesedihan_depresi' => 'Depresi / Kesehatan Mental',
            'penyakit_kronis' => 'Penyakit Kronis',
            'provinsi_ktp' => 'Provinsi (KTP)',
            'kabupaten_kota_ktp' => 'Kabupaten/Kota (KTP)',
            'kecamatan_ktp' => 'Kecamatan (KTP)',
            'kelurahan_desa_ktp' => 'Kelurahan/Desa (KTP)',
            'pekerjaan_ktp' => 'Pekerjaan (KTP)',
            'pendidikan_akhir_ktp' => 'Pendidikan Akhir (KTP)',
            'desil_provinsi' => 'Desil Provinsi',
            'desil_kabupaten_kota' => 'Desil Kab/Kota',
            'id_pelanggan_pln' => 'ID Pelanggan PLN',
            'status_kepemilikan_rumah' => 'Status Kepemilikan Rumah',
            'jenis_lantai_terluas' => 'Jenis Lantai Terluas',
            'luas_lantai' => 'Luas Lantai (m2)',
            'jenis_dinding_terluas' => 'Jenis Dinding Terluas',
            'jenis_atap_terluas' => 'Jenis Atap Terluas',
            'sumber_air_minum_utama' => 'Sumber Air Minum Utama',
            'sumber_penerangan_utama' => 'Sumber Penerangan Utama',
            'daya_terpasang' => 'Daya Terpasang PLN',
            'bahan_bakar_utama_memasak' => 'Bahan Bakar Utama Memasak',
            'fasilitas_bab' => 'Fasilitas BAB',
            'jenis_kloset' => 'Jenis Kloset',
            'pembuangan_akhir_tinja' => 'Pembuangan Akhir Tinja',
            'aset_bergerak_tabung_gas' => 'Aset Tabung Gas (>=5.5kg)',
            'aset_bergerak_lemari_es' => 'Aset Lemari Es / Kulkas',
            'aset_bergerak_ac' => 'Aset AC',
            'aset_bergerak_pemanas_air' => 'Aset Pemanas Air',
            'aset_bergerak_telepon_rumah' => 'Aset Telepon Rumah',
            'aset_bergerak_tv_datar' => 'Aset TV Datar',
            'aset_bergerak_emas_perhiasan' => 'Aset Emas Perhiasan',
            'aset_bergerak_komputer_laptop_tablet' => 'Aset Laptop / Tablet',
            'aset_bergerak_sepeda_motor' => 'Aset Sepeda Motor',
            'aset_bergerak_sepeda' => 'Aset Sepeda',
            'aset_bergerak_mobil' => 'Aset Mobil',
            'aset_bergerak_perahu' => 'Aset Perahu',
            'aset_bergerak_kapal_perahu_motor' => 'Aset Kapal Perahu Motor',
            'aset_bergerak_smartphone' => 'Aset Smartphone',
            'aset_tidak_bergerak_lahan_lainnya' => 'Aset Lahan Lainnya',
            'aset_tidak_bergerak_rumah_lainnya' => 'Aset Rumah Lainnya',
            'jumlah_ternak_sapi' => 'Jumlah Ternak Sapi',
            'jumlah_ternak_kerbau' => 'Jumlah Ternak Kerbau',
            'jumlah_ternak_kuda' => 'Jumlah Ternak Kuda',
            'jumlah_ternak_babi' => 'Jumlah Ternak Babi',
            'jumlah_ternak_kambing_domba' => 'Jumlah Ternak Kambing / Domba',
        ];
    }

    /**
     * Normalisasi Header Variabel Menggunakan Kamus Sinonim BAST Metadata DTSEN 2026
     */
    public static function normalizeHeaderKey(string $header): array
    {
        $hStr = trim((string)$header);
        $baseStr = explode(',', $hStr)[0]; // Bersihkan akhiran tipe data DBF/ODS seperti ,C,25 atau ,N,1,0
        $cleaned = strtolower($baseStr);
        $cleaned = str_replace([' ', '-', '.', '/', '\\', '(', ')'], '_', $cleaned);
        $cleanKey = preg_replace('/[^a-z0-9_]/', '', $cleaned);
        $cleanKey = preg_replace('/_+/', '_', trim($cleanKey, '_'));

        // 1. Cek Kamus Resmi PODES 2021 (853 Variabel BPS)
        $podesLabel = MetadataTranslatorService::getPodesLabel($cleanKey);
        if ($podesLabel !== null) {
            return [
                'key' => $cleanKey,
                'label' => $podesLabel,
                'original' => $hStr
            ];
        }

        $synonymDictionary = self::getSynonymDictionary();
        $canonicalLabels = self::getCanonicalLabels();

        foreach ($synonymDictionary as $canonicalKey => $aliases) {
            if (in_array($cleanKey, $aliases)) {
                return [
                    'key' => $canonicalKey,
                    'label' => $canonicalLabels[$canonicalKey] ?? ucwords(str_replace('_', ' ', $canonicalKey)),
                    'original' => $hStr
                ];
            }
        }

        return [
            'key' => $cleanKey,
            'label' => ucwords(str_replace(['_', '-'], ' ', $baseStr)),
            'original' => $hStr
        ];
    }

    /**
     * Helper Format Ukuran Berkas Bytes Ke KB / MB
     */
    public static function formatBytes($bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max((int)$bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);
        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    /**
     * Parse dan Impor data dari file CSV / XLS / XLSX
     */
    public static function parseAndImportFile(string $filePath, string $extension, ?string $originalName = null, ?int $fileSize = null): array
    {
        set_time_limit(0);
        ini_set('memory_limit', '1024M');
        $extension = strtolower($extension);
        $realSize = $fileSize ?? (is_file($filePath) ? filesize($filePath) : 0);
        $name = $originalName ?? ('dataset_dtsen.' . $extension);

        // All analytic data is imported into DuckDB. SQLite remains the Laravel
        // account/session database and must never be used as an ingest fallback.
        $supportedExtensions = ['csv', 'txt', 'dbf', 'xls', 'xlsx', 'xlsm', 'ods', 'parquet', 'pq', 'json', 'jsonl', 'ndjson', 'tsv', 'dat'];
        if (!in_array($extension, $supportedExtensions, true)) {
            throw new \RuntimeException("Format .{$extension} belum didukung oleh engine DuckDB.");
        }
        if (!is_file($filePath)) {
            throw new \RuntimeException('Berkas dataset tidak ditemukan.');
        }

        $python = self::findDuckDbPython();
        if ($python === null) {
            throw new \RuntimeException('Python dengan modul DuckDB tidak ditemukan. Pasang dependensi dari requirements.txt, lalu coba impor kembali.');
        }

        $script = base_path('scratch/fast_import.py');
        if (!is_file($script)) {
            throw new \RuntimeException('Script importer DuckDB tidak ditemukan.');
        }
        $command = $python . ' ' . escapeshellarg($script) . ' ' . escapeshellarg($filePath) . ' '
            . escapeshellarg(database_path('dataset.duckdb')) . ' ' . escapeshellarg($name) . ' 2>&1';
        $output = shell_exec($command) ?? '';
        if (!str_contains($output, '[DUCKDB_READY]') || !preg_match('/\[SUCCESS\] Impor\s+([0-9.,]+)\s+baris/', $output, $matches)) {
            \Illuminate\Support\Facades\Log::error('[DUCKDB IMPORT FAILED]', ['file' => $name, 'output' => mb_substr($output, 0, 4000)]);
            if (str_contains($output, 'Berkas ini kamus metadata BAST.')) {
                throw new \RuntimeException('Berkas ini kamus metadata BAST. Gunakan menu Metadata BAST > Latih Versi Baru. Dataset aktif dipertahankan.');
            }
            throw new \RuntimeException('Impor DuckDB gagal. Tidak ada fallback penyimpanan data ke SQLite. Periksa log aplikasi untuk detailnya.');
        }
        $totalRows = (int)str_replace(['.', ','], '', $matches[1]);
        \App\Services\MetadataTranslatorService::clearCache();
        BastMetadataQualityService::finalizeImportedMetadata();

        return [
            'total_rows' => $totalRows,
            'inserted' => $totalRows,
            'updated' => 0,
            'invalid' => 0,
            'engine' => 'DuckDB',
        ];
    }

    private static function findDuckDbPython(): ?string
    {
        $candidates = [];
        if ($configured = env('PYTHON_BINARY')) $candidates[] = $configured;
        $localWindowsPython = base_path('python/python.exe');
        if (PHP_OS_FAMILY === 'Windows' && is_file($localWindowsPython)) $candidates[] = $localWindowsPython;
        array_push($candidates, 'python3', 'python', 'py');
        foreach ($candidates as $candidate) {
            $quoted = escapeshellarg($candidate);
            $output = [];
            $exitCode = 1;
            @exec($quoted . ' -c ' . escapeshellarg('import duckdb') . ' 2>&1', $output, $exitCode);
            if ($exitCode === 0) return $quoted;
        }
        return null;
    }

    public static function generateSampleCsvContent(): string
    {
        $headers = [
            'nomor_induk_kependudukan',
            'nomor_kartu_keluarga',
            'nama',
            'tanggal_lahir',
            'jenis_kelamin',
            'status_hubungan_keluarga',
            'status_kawin',
            'status_bekerja',
            'desil_nasional',
            'jenis_lantai_terluas',
            'jenis_atap_terluas',
            'provinsi',
            'kabupaten_kota',
            'alamat_ktp'
        ];

        $sampleRow1 = [
            '3201011508840001',
            '3201012010180005',
            'Budi Santoso',
            '1984-08-15',
            'Laki-laki',
            'Kepala keluarga',
            'Kawin/nikah',
            'Ya',
            '2',
            '01',
            '1',
            'Jawa Barat',
            'Bogor',
            'Jl. Mawar No. 12'
        ];

        $sampleRow2 = [
            '3201014502900002',
            '3201012010180005',
            'Anisa Rahmawati',
            '1990-02-15',
            'Perempuan',
            'Istri',
            'Kawin/nikah',
            'Tidak',
            '2',
            '01',
            '1',
            'Jawa Barat',
            'Bogor',
            'Jl. Mawar No. 12'
        ];

        $output = "\xEF\xBB\xBF" . implode(',', $headers) . "\n";
        $output .= implode(',', $sampleRow1) . "\n";
        $output .= implode(',', $sampleRow2) . "\n";

        return $output;
    }

    /**
     * Respon Download Template File Excel (.xlsx / .xls) Lengkap dengan Sheet Kamus Variabel Metadata
     */
    public static function generateExcelTemplateResponse(string $format = 'xlsx')
    {
        $spreadsheet = new Spreadsheet();

        // SHEET 1: Set Data Anggota Keluarga (Data Sheet)
        $sheetData = $spreadsheet->getActiveSheet();
        $sheetData->setTitle('Set Data Anggota Keluarga');

        $headers = [
            'nomor_induk_kependudukan',
            'nomor_kartu_keluarga',
            'nama',
            'tanggal_lahir',
            'jenis_kelamin',
            'status_hubungan_keluarga',
            'status_kawin',
            'status_bekerja',
            'desil_nasional',
            'jenis_lantai_terluas',
            'jenis_atap_terluas',
            'provinsi',
            'kabupaten_kota',
            'alamat_ktp'
        ];

        $sheetData->fromArray($headers, NULL, 'A1');
        $sheetData->getStyle('A1:N1')->getFont()->setBold(true);
        $sheetData->getStyle('A1:N1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFE2EFDA');

        // Sample Row 1
        $sheetData->setCellValueExplicit('A2', '3201011508840001', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheetData->setCellValueExplicit('B2', '3201012010180005', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheetData->setCellValue('C2', 'Budi Santoso');
        $sheetData->setCellValue('D2', '1984-08-15');
        $sheetData->setCellValue('E2', 'Laki-laki');
        $sheetData->setCellValue('F2', 'Kepala keluarga');
        $sheetData->setCellValue('G2', 'Kawin/nikah');
        $sheetData->setCellValue('H2', 'Ya');
        $sheetData->setCellValue('I2', '2');
        $sheetData->setCellValue('J2', '01');
        $sheetData->setCellValue('K2', '1');
        $sheetData->setCellValue('L2', 'Jawa Barat');
        $sheetData->setCellValue('M2', 'Bogor');
        $sheetData->setCellValue('N2', 'Jl. Mawar No. 12');

        // Sample Row 2
        $sheetData->setCellValueExplicit('A3', '3201014502900002', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheetData->setCellValueExplicit('B3', '3201012010180005', \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        $sheetData->setCellValue('C3', 'Anisa Rahmawati');
        $sheetData->setCellValue('D3', '1990-02-15');
        $sheetData->setCellValue('E3', 'Perempuan');
        $sheetData->setCellValue('F3', 'Istri');
        $sheetData->setCellValue('G3', 'Kawin/nikah');
        $sheetData->setCellValue('H3', 'Tidak');
        $sheetData->setCellValue('I3', '2');
        $sheetData->setCellValue('J3', '01');
        $sheetData->setCellValue('K3', '1');
        $sheetData->setCellValue('L3', 'Jawa Barat');
        $sheetData->setCellValue('M3', 'Bogor');
        $sheetData->setCellValue('N3', 'Jl. Mawar No. 12');

        // SHEET 2: Kamus Variabel & Persamaan Sandi
        $sheetKamus = $spreadsheet->createSheet();
        $sheetKamus->setTitle('Kamus & Persamaan Sandi');

        $kamusHeaders = ['No', 'Key Database', 'Nama / Label BAST Resmi', 'Sandi Kode Acuan', 'Daftar Persamaan Sandi & Sinonim Terdaftar'];
        $sheetKamus->fromArray($kamusHeaders, NULL, 'A1');
        $sheetKamus->getStyle('A1:E1')->getFont()->setBold(true);
        $sheetKamus->getStyle('A1:E1')->getFill()->setFillType(\PhpOffice\PhpSpreadsheet\Style\Fill::FILL_SOLID)->getStartColor()->setARGB('FFD9E1F2');

        $dictionary = self::getSynonymDictionary();
        $labels = self::getCanonicalLabels();
        $rowIdx = 2;
        $no = 1;

        foreach ($labels as $key => $label) {
            $aliases = $dictionary[$key] ?? [$key];
            $sandiCodes = array_filter($aliases, function($a) {
                return preg_match('/^(b\d+_r\d+|r\d+|v\d+|\d{3})$/i', $a);
            });
            $synonyms = array_diff($aliases, $sandiCodes);

            $sheetKamus->setCellValue("A{$rowIdx}", $no++);
            $sheetKamus->setCellValue("B{$rowIdx}", $key);
            $sheetKamus->setCellValue("C{$rowIdx}", $label);
            $sheetKamus->setCellValue("D{$rowIdx}", implode(', ', array_map('strtoupper', $sandiCodes)));
            $sheetKamus->setCellValue("E{$rowIdx}", implode(', ', $synonyms));
            $rowIdx++;
        }

        $writer = new Xlsx($spreadsheet);
        $contentType = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $ext = 'xlsx';

        $tempPath = tempnam(sys_get_temp_dir(), 'dtsen_template_');
        $writer->save($tempPath);

        return response()->download($tempPath, 'template_dtsen_2026.' . $ext, [
            'Content-Type' => $contentType,
        ])->deleteFileAfterSend(true);
    }

    /**
     * Generasi dataset demo dengan beberapa anomali yang realistis untuk uji QC.
     */
    public static function generateDemoData(int $totalRows = 100): int
    {
        $tempDir = storage_path('app/temp_imports');
        if (!is_dir($tempDir)) mkdir($tempDir, 0755, true);
        $tempBase = tempnam($tempDir, 'padu_demo_');
        if ($tempBase === false) throw new \RuntimeException('Tidak dapat menyiapkan CSV demo.');
        $demoPath = $tempBase . '.csv';
        rename($tempBase, $demoPath);
        $handle = fopen($demoPath, 'wb');
        if ($handle === false) throw new \RuntimeException('Tidak dapat menulis CSV demo.');
        fputcsv($handle, ['nomor_induk_kependudukan', 'nomor_kartu_keluarga', 'nama', 'gaji_bulanan', 'desil_nasional', 'usia', 'jenis_kelamin', 'status_bekerja', 'provinsi', 'kabupaten_kota']);
        $firstNames = ['Budi', 'Siti', 'Ahmad', 'Rina', 'Eko', 'Dewi'];
        $lastNames = ['Santoso', 'Wijaya', 'Kusuma', 'Pratama', 'Nugroho', 'Lestari'];
        for ($i = 1; $i <= max(1, min($totalRows, 10000)); $i++) {
            // Keep most rows clean so the demo resembles a real dataset.
            $nik = '3201' . sprintf('%012d', $i);
            $nama = $firstNames[$i % count($firstNames)] . ' ' . $lastNames[$i % count($lastNames)];
            $desil = (string) random_int(1, 10);
            $usia = (string) random_int(18, 65);
            if ($i === 7) $nik = '32010712345'; // NIK terlalu pendek
            if ($i === 18) $nama = ''; // Nama kosong
            if ($i === 42) $desil = '11'; // Di luar rentang desil 1–10
            if ($i === 77) $usia = '150'; // Usia tidak realistis
            fputcsv($handle, [
                $nik,
                '327601' . sprintf('%010d', $i),
                $nama,
                (string)random_int(3500000, 15000000),
                $desil,
                $usia,
                $i % 2 === 0 ? 'Laki-laki' : 'Perempuan',
                $i % 3 === 0 ? 'Tidak' : 'Ya',
                'DKI Jakarta',
                'Jakarta Selatan',
            ]);
        }
        fclose($handle);
        try {
            $result = self::parseAndImportFile($demoPath, 'csv', 'Demo_Dataset_DTSEN_2026.csv', filesize($demoPath));
            return (int)($result['total_rows'] ?? 0);
        } finally {
            if (is_file($demoPath)) @unlink($demoPath);
        }
    }
}
