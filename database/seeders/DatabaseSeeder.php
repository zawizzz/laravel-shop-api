<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Product;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

/**
 * Gives a reviewer two accounts with known credentials and a catalogue to
 * order from, so the Postman collection can be run start to finish without
 * registering anything by hand.
 *
 * WithoutModelEvents keeps seeding quiet: without it, every seeded product
 * would fan a "new product" notification out to every seeded user.
 */
class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public const ADMIN_PHONE = '+201000000001';

    public const CUSTOMER_PHONE = '+201000000002';

    public const PASSWORD = 'password123';

    public function run(): void
    {
        User::factory()->admin()->create([
            'name' => 'Store Admin',
            'phone' => self::ADMIN_PHONE,
            'password' => Hash::make(self::PASSWORD),
        ]);

        User::factory()->create([
            'name' => 'Sample Customer',
            'phone' => self::CUSTOMER_PHONE,
            'password' => Hash::make(self::PASSWORD),
        ]);

        Product::factory()->count(12)->create();

        // One deliberately empty, so the back-in-stock flow has something to
        // subscribe to straight away.
        Product::factory()->outOfStock()->create([
            'title' => 'Sold Out Sample Product',
            'description' => 'Deliberately out of stock, for trying the back-in-stock notification.',
        ]);

        $this->command->newLine();
        $this->command->info('Seeded accounts (password: '.self::PASSWORD.')');
        $this->command->line('  admin:    '.self::ADMIN_PHONE);
        $this->command->line('  customer: '.self::CUSTOMER_PHONE);
    }
}
