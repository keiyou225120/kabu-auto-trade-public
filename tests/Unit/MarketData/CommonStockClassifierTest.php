<?php

namespace Tests\Unit\MarketData;

use App\Domain\MarketData\CommonStockClassifier;
use PHPUnit\Framework\TestCase;

class CommonStockClassifierTest extends TestCase
{
    public function test_プライム_スタンダード_グロースの普通株は普通株(): void
    {
        $c = new CommonStockClassifier;

        $this->assertTrue($c->isCommonStock('72030', '0111', '3700'));
        $this->assertTrue($c->isCommonStock('10030', '0112', '6100'));
        $this->assertTrue($c->isCommonStock('10040', '0113', '3250'));
    }

    public function test_その他市場のetfやreitは除外(): void
    {
        $this->assertFalse((new CommonStockClassifier)->isCommonStock('13060', '0109', '9999'));
    }

    public function test_業種がその他なら除外(): void
    {
        $this->assertFalse((new CommonStockClassifier)->isCommonStock('10010', '0111', '9999'));
    }

    public function test_コード末尾が0以外の優先株は除外(): void
    {
        $this->assertFalse((new CommonStockClassifier)->isCommonStock('25935', '0111', '3050'));
    }

    public function test_業種や市場が不明なら除外(): void
    {
        $c = new CommonStockClassifier;

        $this->assertFalse($c->isCommonStock('10010', null, '3650'));
        $this->assertFalse($c->isCommonStock('10010', '0111', null));
        $this->assertFalse($c->isCommonStock('1001', '0111', '3650'));
    }
}
