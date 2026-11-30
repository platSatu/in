<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Registration Fee "Bayar di belakang" (30 November 2026).
 *
 *  - university_profile_degrees.registration_fee_pay_later: switch per Course (di samping kolom Registration Fee
 *    pada halaman University Profile -> Degree & Course). OFF = bayar di muka saat checkout (seperti sebelumnya),
 *    ON = Registration Fee yang sama ditagih admin di belakang ("Tagih & kirim via WhatsApp").
 *  - university_applications.registration_fee_pay_later: SNAPSHOT switch itu saat aplikasi dibuat
 *    (UniversityApplication::courseSnapshot), jadi mengubah switch tidak mengubah aplikasi yang sudah berjalan.
 *
 * Default false = semua data & alur lama tidak berubah.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('university_profile_degrees', function (Blueprint $table) {
            if (! Schema::hasColumn('university_profile_degrees', 'registration_fee_pay_later')) {
                $table->boolean('registration_fee_pay_later')->default(false)->after('registration_fee_amount');
            }
        });

        Schema::table('university_applications', function (Blueprint $table) {
            if (! Schema::hasColumn('university_applications', 'registration_fee_pay_later')) {
                $table->boolean('registration_fee_pay_later')->default(false)->after('registration_fee_due');
            }
        });
    }

    public function down(): void
    {
        Schema::table('university_applications', function (Blueprint $table) {
            if (Schema::hasColumn('university_applications', 'registration_fee_pay_later')) {
                $table->dropColumn('registration_fee_pay_later');
            }
        });

        Schema::table('university_profile_degrees', function (Blueprint $table) {
            if (Schema::hasColumn('university_profile_degrees', 'registration_fee_pay_later')) {
                $table->dropColumn('registration_fee_pay_later');
            }
        });
    }
};
