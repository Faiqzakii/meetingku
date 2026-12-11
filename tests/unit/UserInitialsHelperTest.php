<?php

use CodeIgniter\Test\CIUnitTestCase;

final class UserInitialsHelperTest extends CIUnitTestCase
{
    public function testWorstCaseNames(): void
    {
        $this->assertSame('AW', user_initials('Aleksandra Wiśniewska-Kowalczyk'));
        $this->assertSame('CM', user_initials('Christopher Alexander Montgomery III'));
        $this->assertSame('JO', user_initials('Jo'));
        $this->assertSame('J', user_initials('J'));
        $this->assertSame('ÓÓ', user_initials('Ólafur Darri Ólafsson'));
        $this->assertSame('ĐH', user_initials('Đặng Thị Ngọc Hân'));
        $this->assertSame('王秀', user_initials('王秀英'));
        $this->assertSame('DA', user_initials('dana'));
        $this->assertSame('FO', user_initials('🦊 Fox'));
        $this->assertSame('PR', user_initials('👩🏽‍💻 Priya'));
        $this->assertSame('SL', user_initials('  Sam   Lee '));
        $this->assertSame('?', user_initials(''));
        $this->assertSame('?', user_initials('   '));
        $this->assertSame('?', user_initials(null));
    }
}
