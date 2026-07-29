<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use PDOException;

/**
 * The suite runs against MySQL, which means a reviewer needs two databases
 * before anything works. Rather than making that a README step people skip,
 * this creates both from the credentials already in .env.
 */
class CreateDatabases extends Command
{
    protected $signature = 'shop:create-databases';

    protected $description = 'Create the application and test databases declared in .env';

    public function handle(): int
    {
        $databases = array_filter([
            config('database.connections.mysql.database'),
            env('DB_TEST_DATABASE', 'shop_api_test'),
        ]);

        // Connect without selecting a database, otherwise MySQL refuses the
        // connection outright when the database does not exist yet.
        config(['database.connections.mysql_bootstrap' => array_merge(
            config('database.connections.mysql'),
            ['database' => null],
        )]);

        try {
            $connection = DB::connection('mysql_bootstrap');

            foreach (array_unique($databases) as $database) {
                $connection->statement(sprintf(
                    'CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
                    str_replace('`', '', (string) $database),
                ));

                $this->components->info("Database `{$database}` is ready.");
            }
        } catch (PDOException $e) {
            $this->components->error('Could not connect to MySQL: '.$e->getMessage());
            $this->line('Check DB_HOST, DB_PORT, DB_USERNAME and DB_PASSWORD in your .env file.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
