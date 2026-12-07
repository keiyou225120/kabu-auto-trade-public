<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NavigationTest extends TestCase
{
    // ダッシュボードは取得状況を DB から読むため、テスト用 DB を用意する
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
    }

    public function test_最初の画面は自動運用でヘッダーナビの先頭にある(): void
    {
        $response = $this->get('/');

        $response->assertOk()
            ->assertSee('自動運用')
            ->assertSeeInOrder([
                '自動運用',
                'データ管理',
                '売買ルール',
                'バックテスト実行',
                'バックテスト結果',
            ]);
    }

    public function test_ナビの各リンク先が表示できる(): void
    {
        foreach (['/data', '/conditions', '/backtests/create', '/backtests', '/trading/notifications', '/trading/portfolios/create'] as $path) {
            $this->get($path)->assertOk();
        }
    }
}
