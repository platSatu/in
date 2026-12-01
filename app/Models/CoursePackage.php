<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * Katalog produk kursus siap jual (1 baris = 1 SKU): kombinasi CourseType +
 * CourseClass + CourseLevel + duration + price + credits. Ini yang nanti
 * dipilih end user di menu "beli paket" (topup saldo -> pilih package ->
 * dapat credits sejumlah kolom `credits` di baris ini).
 */
class CoursePackage extends Model
{
    use HasUuids;

    protected $table = 'course_packages';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'user_id',
        'branch_id',
        'name',
        'course_type_id',
        'course_class_id',
        'course_level_id',
        'duration_value',
        'duration_unit',
        'price',
        'promo_price',
        'credits',
        'class_quota',
        'description',
        'status',
    ];

    protected $casts = [
        'duration_value' => 'integer',
        'price' => 'decimal:2',
        'promo_price' => 'decimal:2',
        'credits' => 'decimal:2',
        'class_quota' => 'integer',
    ];

    /**
     * Kuota siswa dalam 1 kelas (25 November 2026). Diisi admin di form
     * Course Package, mis. Private 2 orang, Group 15 orang. Siswa yang
     * memilih jam yang sama, pengajar yang sama, dan paket yang sama
     * belajar di kelas yang sama sampai kuota ini penuh.
     */
    public function seatsPerClass(): int
    {
        return max(1, (int) $this->class_quota);
    }

    /**
     * Kelompok kelas (1 Desember 2026): paket dengan Course Type, Course Class, Course Level & cabang yang sama
     * belajar di kelas yang sama walau Duration-nya beda (mis. paket 3 bulan & 5 bulan bertemu di jam yang sama).
     * Paket yang Type/Class/Level-nya belum diisi tetap jadi kelasnya sendiri (aturan lama: per paket).
     */
    public function classGroupKey(): string
    {
        if (! $this->course_type_id || ! $this->course_class_id || ! $this->course_level_id) {
            return 'package:'.$this->id;
        }

        return implode('|', [$this->course_type_id, $this->course_class_id, $this->course_level_id, $this->branch_id ?? '-']);
    }

    /**
     * FIX (16 September 2026, permintaan user): package "lagi promo" kalau
     * promo_price diisi DAN lebih kecil dari price aslinya (dijaga juga di
     * CoursePackageController lewat rule 'lt:price', ini jaring pengaman
     * kedua di sisi Model kalau ada baris lama/aneh di DB).
     */
    public function hasActivePromo(): bool
    {
        return $this->promo_price !== null && (float) $this->promo_price < (float) $this->price;
    }

    /**
     * Harga yang SEBENARNYA berlaku -- promo_price kalau lagi promo, price
     * biasa kalau tidak. Dipakai di tempat manapun butuh "harga jual
     * sekarang" tanpa perlu tahu logic promonya sendiri.
     */
    public function effectivePrice(): float
    {
        return $this->hasActivePromo() ? (float) $this->promo_price : (float) $this->price;
    }

    /**
     * "Nama · Type · Class · Level" dalam satu baris -- untuk pilihan
     * dropdown & kalimat. Urutannya sama dengan partial
     * student-portal/inayule/_package-info (versi bertumpuk). Eager-load
     * type, courseClass, level supaya tidak query per baris.
     */
    public function detailLabel(): string
    {
        return implode(' · ', array_filter([
            $this->name,
            $this->type?->name,
            $this->courseClass?->name,
            $this->level?->name,
        ]));
    }

    /** Cabang tempat paket ini dijual (25 November 2026). */
    public function branch()
    {
        return $this->belongsTo(CompanyBranch::class, 'branch_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function type()
    {
        return $this->belongsTo(CourseType::class, 'course_type_id');
    }

    public function courseClass()
    {
        return $this->belongsTo(CourseClass::class, 'course_class_id');
    }

    public function level()
    {
        return $this->belongsTo(CourseLevel::class, 'course_level_id');
    }
}
