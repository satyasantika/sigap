<?php

namespace App\Support\Impor;

use RuntimeException;

/**
 * Menguraikan tempelan dari Excel, Google Sheets, atau Word.
 *
 * Pemisah dideteksi TAB lebih dulu, baru titik koma, baru koma. Urutannya
 * penting: tempelan dari spreadsheet selalu bertab, sementara judul bukti
 * sering mengandung koma ("SK Dekan, 2401") — menebak koma lebih dulu akan
 * memecah judul menjadi dua kolom.
 */
class PenguraiTempelan
{
    /** Lebih dari ini, tempelannya ditolak — bukan dipotong diam-diam. */
    public const BATAS_BARIS = 1000;

    /**
     * @return array{pemisah: string, kepala: array<int, string>, baris: array<int, array<int, string>>}
     */
    public static function urai(string $tempelan, bool $barisPertamaKepala = true): array
    {
        $teks = str_replace(["\r\n", "\r"], "\n", trim($tempelan));

        if ($teks === '') {
            throw new RuntimeException('Tempelannya kosong.');
        }

        $pemisah = self::tebakPemisah($teks);
        $barisMentah = self::pecahBaris($teks, $pemisah);

        if (count($barisMentah) > self::BATAS_BARIS) {
            throw new RuntimeException(
                'Tempelan berisi '.count($barisMentah).' baris, melebihi batas '.self::BATAS_BARIS.'. '
                .'Bagi menjadi beberapa tempelan — memotongnya diam-diam akan membuat sebagian data hilang tanpa disadari.'
            );
        }

        $kepala = [];

        if ($barisPertamaKepala && $barisMentah !== []) {
            $kepala = array_shift($barisMentah);
        }

        return ['pemisah' => $pemisah, 'kepala' => $kepala, 'baris' => array_values($barisMentah)];
    }

    /** Baris pertama dianggap kepala bila tidak mengandung angka sama sekali. */
    public static function barisPertamaTampakKepala(string $tempelan): bool
    {
        $baris = strtok(trim($tempelan), "\n") ?: '';

        return preg_match('/\d/', $baris) !== 1;
    }

    private static function tebakPemisah(string $teks): string
    {
        $barisPertama = strtok($teks, "\n") ?: '';

        foreach (["\t", ';', ','] as $kandidat) {
            if (str_contains($barisPertama, $kandidat)) {
                return $kandidat;
            }
        }

        return "\t";
    }

    /**
     * Memecah dengan menghormati tanda kutip: sel bertanda kutip boleh
     * mengandung pemisah maupun baris baru, dan itu sering terjadi pada kolom
     * keterangan yang disalin dari spreadsheet.
     *
     * @return array<int, array<int, string>>
     */
    private static function pecahBaris(string $teks, string $pemisah): array
    {
        $baris = [];
        $sel = [];
        $buffer = '';
        $dalamKutip = false;
        // Dipecah sekali; mb_substr($teks, $i, 1) di dalam loop bersifat
        // kuadratik pada UTF-8 dan membuat tempelan besar terasa macet.
        $huruf = preg_split('//u', $teks, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $panjang = count($huruf);

        for ($i = 0; $i < $panjang; $i++) {
            $h = $huruf[$i];

            if ($h === '"') {
                if ($dalamKutip) {
                    // Di dalam sel bertanda kutip: "" berarti satu kutip harfiah,
                    // kutip tunggal menutup sel (sahnya sudah dipastikan saat membuka).
                    if (($huruf[$i + 1] ?? null) === '"') {
                        $buffer .= '"';
                        $i++;
                    } else {
                        $dalamKutip = false;
                    }

                    continue;
                }

                // Kutip hanya membuka sel bila berada di awal sel DAN ada kutip
                // penutup yang sah. Judul seperti "Pendidikan" dan ... yang kutipnya
                // tak berpasangan harus jadi teks biasa, bukan menelan baris berikutnya.
                if (trim($buffer) === '' && self::adaPenutupSah($huruf, $i, $pemisah)) {
                    $dalamKutip = true;
                    $buffer = '';

                    continue;
                }

                $buffer .= '"';

                continue;
            }

            if (! $dalamKutip && $h === $pemisah) {
                $sel[] = trim($buffer);
                $buffer = '';

                continue;
            }

            if (! $dalamKutip && $h === "\n") {
                $sel[] = trim($buffer);
                $baris[] = $sel;
                $sel = [];
                $buffer = '';

                continue;
            }

            $buffer .= $h;
        }

        if ($buffer !== '' || $sel !== []) {
            $sel[] = trim($buffer);
            $baris[] = $sel;
        }

        return array_values(array_filter(
            $baris,
            fn (array $b) => collect($b)->filter(fn ($s) => $s !== '')->isNotEmpty(),
        ));
    }

    /**
     * Apakah kutip pada posisi $awal membuka sel bertanda kutip yang utuh:
     * ada kutip tunggal berikutnya yang disusul pemisah, baris baru, atau
     * akhir teks. Kutip tunggal yang disusul huruf lain berarti kutip itu
     * bagian dari isi, jadi kutip pembukanya pun bukan pembuka.
     *
     * @param  array<int, string>  $huruf
     */
    private static function adaPenutupSah(array $huruf, int $awal, string $pemisah): bool
    {
        $panjang = count($huruf);

        for ($j = $awal + 1; $j < $panjang; $j++) {
            if ($huruf[$j] !== '"') {
                continue;
            }

            if (($huruf[$j + 1] ?? null) === '"') {
                $j++;

                continue;
            }

            $berikut = $huruf[$j + 1] ?? null;

            return $berikut === null || $berikut === $pemisah || $berikut === "\n";
        }

        return false;
    }

    /**
     * Menebak pemetaan kolom dari kepala tabel.
     *
     * Tidak peka huruf besar-kecil, spasi, maupun garis bawah: "Tanggal
     * Kejadian", "tanggal_kejadian", dan "TanggalKejadian" semuanya cocok.
     *
     * @param  array<int, string>  $kepala
     * @param  array<string, array{label: string, wajib: bool, tipe: string, contoh: string}>  $medan
     * @return array<string, int|null> kunci medan => indeks kolom
     */
    public static function tebakPemetaan(array $kepala, array $medan): array
    {
        $rapikan = fn (string $s) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($s)) ?? '';

        $kepalaRapi = collect($kepala)->map($rapikan);
        $peta = [];
        $terpakai = [];

        foreach ($medan as $kunci => $def) {
            $calon = [$rapikan($kunci), $rapikan($def['label'])];
            $indeks = null;

            // Kolom tempelan yang sudah dipakai medan lain dilewati: dua
            // medan yang menunjuk kolom yang sama hampir pasti salah tebak.
            foreach ($calon as $c) {
                $ketemu = $kepalaRapi->search(fn (string $k, int $i) => $k === $c && ! isset($terpakai[$i]));

                if ($ketemu !== false) {
                    $indeks = $ketemu;
                    $terpakai[$ketemu] = true;
                    break;
                }
            }

            $peta[$kunci] = $indeks;
        }

        return $peta;
    }

    /**
     * Pemetaan untuk tempelan tanpa baris judul: kolom ke-n tempelan menjadi
     * medan ke-n, menurut urutan medan profilnya (yaitu urutan kolom tabel).
     *
     * @param  array<string, array{label: string, wajib: bool, tipe: string, contoh: string}>  $medan
     * @return array<string, int|null>
     */
    public static function petaUrut(int $jumlahKolom, array $medan): array
    {
        $peta = [];

        foreach (array_keys($medan) as $i => $kunci) {
            $peta[$kunci] = $i < $jumlahKolom ? $i : null;
        }

        return $peta;
    }
}
