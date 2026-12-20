<?php

namespace Tests\Unit;

use App\Services\CustomerDuplicateFinder;
use App\Services\CustomerNameNormalizer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class CustomerNameNormalizerTest extends TestCase
{
    public static function sameCustomerProvider(): array
    {
        return [
            'kis/nagybetű' => ['Kiss Anna', 'kiss anna'],
            'ékezet' => ['Tóth Ádám', 'Toth Adam'],
            'szlovák ékezet' => ['Čeri Marika', 'Ceri Marika'],
            'sorrend' => ['Anna Kiss', 'Kiss Anna'],
            'napi sorszám' => ['Manci 2', 'Manci'],
            'római sorszám' => ['Manci II', 'Manci'],
            'római sorszám ponttal' => ['Manci I.', 'Manci III'],
            'pont és szóköz' => ['Radv. Éva', 'Radv Éva'],
            'kötőjel' => ['Matus-Mayer Beatrix', 'Matus Mayer Beatrix'],
            'zárójeles megjegyzés' => ['Kürti Ildikó (Lujza)', 'Kürti Ildikó'],
            'titulus' => ['Dr. Nagy Péter', 'Nagy Péter'],
            'dupla szóköz' => ['Kis  kenyér   Anna', 'Kis kenyér Anna'],
        ];
    }

    #[DataProvider('sameCustomerProvider')]
    public function test_same_key(string $a, string $b): void
    {
        $this->assertSame(CustomerNameNormalizer::key($a), CustomerNameNormalizer::key($b));
    }

    public static function differentCustomerProvider(): array
    {
        return [
            'Zuzana ≠ Zsuzsa' => ['Zuzana', 'Zsuzsa'],
            'becenév nem automatikus' => ['Szabó Dóri', 'Szabó Dóra'],
            'Mária ≠ Márta' => ['Benkó Mária', 'Benkó Márta'],
            'Kis ≠ Kiss' => ['Kis Anna', 'Kiss Anna'],
            'Ivi nem római szám' => ['Kondé Ivi', 'Kondé'],
            'egytagú római szám marad' => ['Vi', ''],
        ];
    }

    #[DataProvider('differentCustomerProvider')]
    public function test_different_key(string $a, string $b): void
    {
        $this->assertNotSame(CustomerNameNormalizer::key($a), CustomerNameNormalizer::key($b));
    }

    public function test_anonymous(): void
    {
        $this->assertTrue(CustomerNameNormalizer::isAnonymous('#12345'));
        $this->assertTrue(CustomerNameNormalizer::isAnonymous('   '));
        $this->assertTrue(CustomerNameNormalizer::isAnonymous(null));
        $this->assertTrue(CustomerNameNormalizer::isAnonymous('123'));
        $this->assertFalse(CustomerNameNormalizer::isAnonymous('Manci 2'));
    }

    public function test_clean_display_name(): void
    {
        $this->assertSame('Manci', CustomerNameNormalizer::clean(' Manci  2 '));
        $this->assertSame('Manci', CustomerNameNormalizer::clean('Manci II'));
        $this->assertSame('Manci', CustomerNameNormalizer::clean('Manci I.'));
        $this->assertSame('Kondé Ivi', CustomerNameNormalizer::clean('Kondé Ivi'));
        $this->assertSame('Kiss Anna', CustomerNameNormalizer::clean('Kiss   Anna'));
        $this->assertSame('123', CustomerNameNormalizer::clean('123'));
    }

    public function test_fuzzy_tokens_match_nicknames_and_spelling_variants(): void
    {
        $fuzzy = fn (string $name) => CustomerDuplicateFinder::fuzzyTokens(CustomerNameNormalizer::key($name));

        $this->assertSame($fuzzy('Szabó Dóra'), $fuzzy('Szabó Dóri'));
        $this->assertSame($fuzzy('Linda Baginová'), $fuzzy('Linda Bagin'));
        $this->assertSame($fuzzy('Kosztolányi Dia'), $fuzzy('Kostolányi Diana'));
        $this->assertSame($fuzzy('Čeri Marika'), $fuzzy('Cseri Mária'));
        $this->assertNotSame($fuzzy('Benkó Mária'), $fuzzy('Benkó Márta'));
    }
}
