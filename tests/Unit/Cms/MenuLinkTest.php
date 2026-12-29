<?php

declare(strict_types=1);

namespace App\Tests\Unit\Cms;

use App\Cms\Domain\MenuLink;
use PHPUnit\Framework\TestCase;

final class MenuLinkTest extends TestCase
{
    public function testMailSubjectCanBeUsedInSafePageBuilderLinks(): void
    {
        self::assertTrue(MenuLink::isSafe('mailto:sklep@banat.pl?subject=Dobor%20pompy'));
        self::assertFalse(MenuLink::isSafe('mailto:sklep@banat.pl?subject=Dobor%0D%0ABcc:test@example.com'));
        self::assertFalse(MenuLink::isSafe('mailto:sklep@banat.pl?subject=bad%GG'));
        self::assertFalse(MenuLink::isSafe('mailto:sklep@banat.pl?body=unexpected'));
    }
}
