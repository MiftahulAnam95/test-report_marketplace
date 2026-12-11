<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Services\UploadService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UploadIdTest extends TestCase
{
    public function test_accepts_32_lowercase_hex_characters(): void
    {
        $this->assertTrue(UploadService::validId(str_repeat('a', 32)));
        $this->assertTrue(UploadService::validId('0123456789abcdef0123456789abcdef'));
    }

    #[DataProvider('invalidIds')]
    public function test_rejects_malformed_ids(string $id): void
    {
        $this->assertFalse(UploadService::validId($id));
    }

    /**
     * @return array<string,array{0:string}>
     */
    public static function invalidIds(): array
    {
        return [
            'kosong' => [''],
            'terlalu pendek' => [str_repeat('a', 31)],
            'terlalu panjang' => [str_repeat('a', 33)],
            'huruf besar' => [str_repeat('A', 32)],
            'karakter non-hex' => [str_repeat('g', 32)],
            'path traversal' => ['../'.str_repeat('a', 29)],
            'baris baru di akhir' => [str_repeat('a', 32)."\n"],
        ];
    }
}
