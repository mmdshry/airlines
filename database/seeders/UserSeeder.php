<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $demoUsers = [
            [
                'email' => 'unshields@gmail.com',
                'name' => 'محمد',
                'elo_rating' => 1120,
                'is_admin' => true,
            ],
            [
                'email' => 'majid@gmail.com',
                'name' => 'مجید',
                'elo_rating' => 1080,
                'is_admin' => false,
            ],
            [
                'email' => 'sara@gmail.com',
                'name' => 'سارا',
                'elo_rating' => 1040,
                'is_admin' => false,
            ],
        ];

        foreach ($demoUsers as $data) {
            $user = User::updateOrCreate(
                ['email' => $data['email']],
                [
                    'name' => $data['name'],
                    'password' => Hash::make('123456789'),
                    'elo_rating' => $data['elo_rating'],
                    'is_admin' => $data['is_admin'],
                ]
            );

            $user->forceFill(['email_verified_at' => now()])->save();
        }
    }
}
