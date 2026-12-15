<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * impor_batch.profil menyimpan nama profil impor. Untuk profil lembar DKPS
 * namanya adalah judul lembar (mis. "Tabel 1.x ..."), yang melebihi 50
 * karakter dan membuat impor gagal dengan "Data too long for column".
 *
 * SQL mentah, bukan ->change(), karena doctrine/dbal tidak terpasang
 * (lihat migrasi jadikan_periode_nullable_pada_impor_batch).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE impor_batch MODIFY profil VARCHAR(255) NOT NULL');
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE impor_batch MODIFY profil VARCHAR(50) NOT NULL');
    }
};
