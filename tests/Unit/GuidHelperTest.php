<?php

declare(strict_types=1);

namespace Adis\Tests\Unit;

use Adis\Utils\GuidHelper;
use PHPUnit\Framework\TestCase;

final class GuidHelperTest extends TestCase
{
    public function testNormalizeAndFormat(): void
    {
        $normalized = GuidHelper::normalizeGuid('{AABBCCDD-EEFF-0011-2233-445566778899}');
        $this->assertSame('aabbccddeeff00112233445566778899', $normalized);
        $this->assertTrue(GuidHelper::isValidGuid('aabbccdd-eeff-0011-2233-445566778899'));
        $this->assertSame(
            'aabbccdd-eeff-0011-2233-445566778899',
            GuidHelper::formatGuid('AABBCCDDEEFF00112233445566778899')
        );
        $this->assertNull(GuidHelper::normalizeGuid('not-a-guid'));
    }

    public function testPackAndUnpackRoundTripUsesMixedEndian(): void
    {
        $guid = '00112233-4455-6677-8899-aabbccddeeff';
        $packed = GuidHelper::packGuid($guid);

        $this->assertSame(16, strlen($packed));
        $this->assertSame('33221100554477668899aabbccddeeff', bin2hex($packed));
        $this->assertSame('00112233445566778899aabbccddeeff', GuidHelper::unpackGuid($packed));
        $this->assertSame(bin2hex($packed), GuidHelper::toDatabaseHex($guid));
        $this->assertSame('00112233445566778899aabbccddeeff', GuidHelper::fromDatabase($packed));
    }

    public function testLdapFilterEscapesPackedBytes(): void
    {
        $guid = '00112233-4455-6677-8899-aabbccddeeff';
        $assertion = GuidHelper::toLdapFilterAssertion($guid);

        $this->assertSame('\\33\\22\\11\\00\\55\\44\\77\\66\\88\\99\\aa\\bb\\cc\\dd\\ee\\ff', $assertion);
        $this->assertSame('\\00\\ff', GuidHelper::escapeLdapFilterValue("\x00\xff"));
    }
}
