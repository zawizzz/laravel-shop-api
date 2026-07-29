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

    /**
     * Safe to run more than once.
     *
     * `db:seed` on a database that already has data is a natural thing to try,
     * and the accounts are keyed on a unique phone number — so without this the
     * second run dies on a duplicate-key error rather than doing nothing.
     */
    public function run(): void
    {
        $this->account(self::ADMIN_PHONE, 'Store Admin', admin: true);
        $this->account(self::CUSTOMER_PHONE, 'Sample Customer', admin: false);

        // Sample catalogue, only if there is not one already. Re-seeding should
        // not pile up another dozen products each time.
        if (Product::query()->doesntExist()) {
            Product::factory()->count(12)->create();

            // One deliberately empty, so the back-in-stock flow has something
            // to subscribe to straight away.
            Product::factory()->outOfStock()->create([
                'title' => 'Sold Out Sample Product',
                'description' => 'Deliberately out of stock, for trying the back-in-stock notification.',
            ]);
        }

        $this->command->newLine();
        $this->command->info('Seeded accounts (password: '.self::PASSWORD.')');
        $this->command->line('  admin:    '.self::ADMIN_PHONE);
        $this->command->line('  customer: '.self::CUSTOMER_PHONE);
    }

    private function account(string $phone, string $name, bool $admin): void
    {
        User::query()->firstOrCreate(
            ['phone' => $phone],
            [
                'name' => $name,
                'password' => Hash::make(self::PASSWORD),
                'is_admin' => $admin,
                'phone_verified_at' => now(),
            ],
        );
    }
}
