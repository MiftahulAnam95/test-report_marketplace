<?php

namespace Tests\Unit;

use App\Services\Import\Fingerprint;
use App\Services\ProductMapping\ProductKey;
use App\Services\Transaction\StatusResolver;
use Tests\TestCase;

class FingerprintStatusTest extends TestCase
{
    public function test_fingerprint_stabil_untuk_konten_sama_dan_beda_untuk_konten_beda(): void
    {
        $row = ['order_no' => 'A1', 'product_name' => 'Produk A', 'sku' => 'SKU-A', 'variation' => 'M', 'quantity' => '1.00', 'price_after_discount' => '50000.00', 'subtotal' => '50000.00'];
        $same = ['order_no' => 'A1', 'product_name' => ' produk   a ', 'sku' => 'sku-a', 'variation' => 'm', 'quantity' => 1, 'price_after_discount' => 50000, 'subtotal' => '50000'];
        // Koreksi harga/jumlah adalah atribut item: identitas baris tetap, item diperbarui.
        $priceChanged = $row;
        $priceChanged['price_after_discount'] = '55000.00';
        $priceChanged['quantity'] = '2.00';
        // Produk/variasi/SKU berbeda = item berbeda.
        $otherProduct = $row;
        $otherProduct['sku'] = 'SKU-B';
        $otherVariation = $row;
        $otherVariation['variation'] = 'L';
        $otherType = $row;
        $otherType['order_no'] = 'A2';

        $this->assertSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('order_all', $same));
        $this->assertSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('order_all', $priceChanged));
        $this->assertNotSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('order_all', $otherProduct));
        $this->assertNotSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('order_all', $otherVariation));
        $this->assertNotSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('order_all', $otherType));
        // Tipe file berbeda tidak pernah bertabrakan fingerprint.
        $this->assertNotSame(Fingerprint::forRow('order_all', $row), Fingerprint::forRow('cancel', $row));
    }

    public function test_nomor_kemunculan_membedakan_baris_identik(): void
    {
        $fp = str_repeat('a', 40);

        $this->assertSame($fp.'-0001', Fingerprint::lineKey($fp, 1));
        $this->assertSame($fp.'-0002', Fingerprint::lineKey($fp, 2));
        $this->assertNotSame(Fingerprint::lineKey($fp, 1), Fingerprint::lineKey($fp, 2));
    }

    public function test_product_key_case_insensitive_dan_membedakan_sku(): void
    {
        $this->assertSame(ProductKey::make('Produk A', 'SKU-A', 'Merah L'), ProductKey::make(' produk  a ', 'sku-a', 'merah l'));
        $this->assertNotSame(ProductKey::make('Produk A', 'SKU-A', 'M'), ProductKey::make('Produk A', 'SKU-B', 'M'));
    }

    public function test_prioritas_status(): void
    {
        $resolver = new StatusResolver();

        // Status dengan prioritas lebih tinggi menang; yang lebih rendah tidak menimpa.
        $this->assertSame('cancelled', $resolver->resolve('completed', 'cancelled'));
        $this->assertSame('cancelled', $resolver->resolve('cancelled', 'completed'));
        $this->assertSame('failed_delivery', $resolver->resolve('completed', 'failed_delivery'));
        $this->assertSame('failed_delivery', $resolver->resolve('failed_delivery', 'cancelled') === 'cancelled' ? 'failed_delivery' : 'salah');
        $this->assertSame('completed', $resolver->resolve('processing', 'completed'));
        $this->assertSame('processing', $resolver->resolve('processing', 'unknown'));
        $this->assertSame('processing', $resolver->resolve(null, 'processing'));
        $this->assertSame('unknown', $resolver->resolve(null, 'unknown'));
    }

    public function test_status_dari_order_all(): void
    {
        $resolver = new StatusResolver();

        $this->assertSame('completed', $resolver->fromOrderAll('2026-10-05 10:00:00'));
        $this->assertSame('processing', $resolver->fromOrderAll(null));
        $this->assertSame('processing', $resolver->fromOrderAll(''));
    }
}
