<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;

class GenerateSaltCommand extends Command
{
    protected $signature = 'salt:generate {--show : Display a generated salt without changing .env} {--force : Allow changes in production}';

    protected $description = 'Generate an application salt for Hashids.';

    public function handle(): int
    {
        $salt = bin2hex(random_bytes(16));

        if ($this->option('show')) {
            $this->line($salt);

            return self::SUCCESS;
        }

        if (app()->environment('production') && ! $this->option('force')) {
            $this->error('Refusing to update APP_SALT in production without --force.');

            return self::FAILURE;
        }

        $envPath = base_path('.env');
        if (! is_file($envPath) || ! is_writable($envPath)) {
            $this->error('A writable .env file is required.');

            return self::FAILURE;
        }

        $contents = file_get_contents($envPath);
        if ($contents === false) {
            $this->error('Unable to read .env.');

            return self::FAILURE;
        }

        $replacementCount = 0;
        $updated = preg_replace('/^APP_SALT=.*$/m', 'APP_SALT='.$salt, $contents, 1, $replacementCount);
        if ($updated === null) {
            $this->error('Unable to update APP_SALT.');

            return self::FAILURE;
        }

        if ($replacementCount === 0) {
            $updated = rtrim($updated, "\r\n").PHP_EOL.'APP_SALT='.$salt.PHP_EOL;
        }

        if (file_put_contents($envPath, $updated, LOCK_EX) === false) {
            $this->error('Unable to write .env.');

            return self::FAILURE;
        }

        $this->info('APP_SALT updated in .env.');

        return self::SUCCESS;
    }
}
