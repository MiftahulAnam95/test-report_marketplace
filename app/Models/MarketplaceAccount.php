<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketplaceAccount extends Model
{
    protected $fillable = ['shop_id', 'marketplace', 'account_key', 'label', 'is_active'];

    protected $casts = ['is_active' => 'boolean'];

    public function shop(): BelongsTo
    {
        return $this->belongsTo(Shop::class);
    }

    /**
     * Kode marketplace yang didukung: marketplace aktif di config ditambah
     * marketplace lain yang sudah punya akun terdaftar (tabel marketplace_accounts).
     * Menambah marketplace baru = daftarkan akunnya, tanpa ubah logika validasi.
     *
     * @return array<int, string>
     */
    public static function supportedCodes(): array
    {
        $codes = [(string) config('marketplace.marketplace.key', 'shopee')];
        try {
            foreach (static::query()->distinct()->pluck('marketplace') as $mp) {
                $code = strtolower(trim((string) $mp));
                if ($code !== '' && ! in_array($code, $codes, true)) {
                    $codes[] = $code;
                }
            }
        } catch (\Throwable) {
        }

        return $codes;
    }

    /** @return array<int, array{code:string, label:string}> pilihan marketplace untuk form/filter */
    public static function options(): array
    {
        $out = [];
        foreach (static::supportedCodes() as $code) {
            $out[] = [
                'code' => $code,
                'label' => $code === (string) config('marketplace.marketplace.key', 'shopee')
                    ? (string) config('marketplace.marketplace.label', ucfirst($code))
                    : ucfirst($code),
            ];
        }

        return $out;
    }

    public function mappings(): HasMany
    {
        return $this->hasMany(ProductMarketplaceMapping::class);
    }
}
