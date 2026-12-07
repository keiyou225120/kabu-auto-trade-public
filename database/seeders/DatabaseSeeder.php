<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        // Laravel 標準の見本ユーザー（V1 はログインなし）。何度実行しても 1 人だけになるようにする
        User::firstOrCreate(['email' => 'test@example.com'], User::factory()->raw(['name' => 'Test User', 'email' => 'test@example.com']));

        // シミュレーション条件の初期データ（同じ名前の条件は上書き）
        $this->call(SimulationConditionSeeder::class);
    }
}
