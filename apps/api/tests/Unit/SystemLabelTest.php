<?php

namespace Tests\Unit;

use App\Support\SystemLabel;
use PHPUnit\Framework\TestCase;

class SystemLabelTest extends TestCase
{
    public function test_api_is_feminine_and_the_other_systems_keep_the_masculine_article(): void
    {
        $this->assertSame('a API', SystemLabel::the('API'));
        $this->assertSame('na API', SystemLabel::in('API'));
        $this->assertSame('o cadastro de usuários', SystemLabel::the('cadastro de usuários'));
        $this->assertSame('no AX2012', SystemLabel::in('AX2012'));
    }
}
