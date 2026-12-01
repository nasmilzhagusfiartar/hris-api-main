<?php

namespace App\Enums;

enum ProjectType: string
{
    case EVENT_EXHIBITION = 'event_exhibition';
    case BAZAAR = 'bazaar';
    case PROMO_CAMPAIGN = 'promo_campaign';
    case STOCK_OPNAME = 'stock_opname';
    case STORE_OPENING = 'store_opening';
    case RENOVATION = 'renovation';
    case OTHER = 'other';

    public function label(): string
    {
        return match ($this) {
            self::EVENT_EXHIBITION => 'Event / Exhibition',
            self::BAZAAR => 'Bazaar',
            self::PROMO_CAMPAIGN => 'Promo Campaign',
            self::STOCK_OPNAME => 'Stock Opname',
            self::STORE_OPENING => 'Store Opening',
            self::RENOVATION => 'Renovation',
            self::OTHER => 'Other',
        };
    }

    public function toArray(): array
    {
        return [
            'value' => $this->value,
            'label' => $this->label(),
            'checklist_template' => self::checklistTemplateFor($this->value),
        ];
    }

    /**
     * Optional default checklist tasks per store event / project type.
     *
     * @return list<string>
     */
    public static function checklistTemplateFor(string $type): array
    {
        return match ($type) {
            self::EVENT_EXHIBITION->value => [
                'Booking venue & izin lokasi',
                'Desain booth & materi visual',
                'Persiapan stok & display produk',
                'Promosi media sosial & materi promo',
                'Penjadwalan staf jaga event',
                'Evaluasi & laporan penjualan event',
            ],
            self::BAZAAR->value => [
                'Konfirmasi slot & lokasi bazaar',
                'Seleksi & pengiriman barang bazaar',
                'Setup kasir/POS portable',
                'Penjadwalan staf jaga bazaar',
                'Rekonsiliasi stok & laporan pasca bazaar',
            ],
            self::PROMO_CAMPAIGN->value => [
                'Finalisasi mekanisme & daftar produk promo',
                'Pembuatan materi POP, banner & konten digital',
                'Update harga & kode promo di sistem kasir',
                'Briefing staf toko mengenai promo',
                'Evaluasi performa penjualan promo',
            ],
            self::STOCK_OPNAME->value => [
                'Pembekuan mutasi stok & persiapan cut-off',
                'Pembagian area & lembar hitung tim',
                'Penghitungan fisik stok area display & gudang',
                'Verifikasi selisih & rekonsiliasi sistem',
                'Laporan berita acara stock opname',
            ],
            self::STORE_OPENING->value => [
                'Serah terima unit & fit-out toko',
                'Instalasi kasir/POS, jaringan & CCTV',
                'Pengiriman & penataan stok awal (merchandising)',
                'Rekrutmen & onboarding staf toko',
                'Soft opening & grand opening',
            ],
            self::RENOVATION->value => [
                'Finalisasi desain & RAB renovasi',
                'Koordinasi izin pengelola mall/gedung',
                'Pengamanan stok & area kerja',
                'Supervisi progres pekerjaan kontraktor',
                'Inspeksi akhir & serah terima',
            ],
            default => [],
        };
    }
}
