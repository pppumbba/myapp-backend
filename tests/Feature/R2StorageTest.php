<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Support\CustomerSchema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class R2StorageTest extends TestCase
{
    use RefreshDatabase;

    private const R2 = ['R2_BUCKET' => 'wand-files', 'R2_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com', 'R2_ACCESS_KEY_ID' => 'key', 'R2_SECRET_ACCESS_KEY' => 'secret'];

    /** The filesystem config as it reads with $env set. */
    private function filesystemsWith(array $env): array
    {
        foreach ($env as $name => $value) {
            putenv("{$name}={$value}");
        }
        try {
            return require config_path('filesystems.php');
        } finally {
            foreach (array_keys($env) as $name) {
                putenv($name);
            }
        }
    }

    public function test_with_r2_set_the_private_disks_are_folders_of_the_bucket(): void
    {
        $disks = $this->filesystemsWith(self::R2)['disks'];

        foreach (['local' => 'private', 'avatars' => 'avatars', 'app-images' => 'app-images'] as $disk => $folder) {
            $this->assertSame('s3', $disks[$disk]['driver']);
            $this->assertSame('wand-files', $disks[$disk]['bucket']);
            $this->assertSame('https://acct.r2.cloudflarestorage.com', $disks[$disk]['endpoint']);
            $this->assertSame($folder, $disks[$disk]['root']);
        }
        // Cloudflare also shows the endpoint with /<bucket> on the end: only the account's address is used.
        $withBucket = $this->filesystemsWith(['R2_ENDPOINT' => 'https://acct.r2.cloudflarestorage.com/wand-files'] + self::R2)['disks'];
        $this->assertSame('https://acct.r2.cloudflarestorage.com', $withBucket['local']['endpoint']);
        $this->assertSame('local', $disks['public']['driver']);
    }

    public function test_without_r2_files_stay_on_the_servers_disk(): void
    {
        $disks = $this->filesystemsWith([])['disks'];

        $this->assertSame('local', $disks['local']['driver']);
        $this->assertSame(storage_path('app/private'), $disks['local']['root']);
    }

    public function test_in_r2_each_other_customer_gets_its_own_folder_and_the_first_keeps_the_root(): void
    {
        config(['filesystems.disks' => $this->filesystemsWith(self::R2)['disks']]);
        $first = Customer::create(['code' => config('customers.first_code'), 'name' => 'First', 'schema_name' => 'first']);
        $other = Customer::create(['code' => 'acme', 'name' => 'Acme', 'schema_name' => 'acme']);
        $named = Customer::create(['code' => 'beta', 'name' => 'Beta', 'schema_name' => 'beta', 'files_folder' => 'customers\\beta']);

        CustomerSchema::use($first);
        $this->assertSame('private', config('filesystems.disks.local.root'));
        CustomerSchema::use($other);
        $this->assertSame('private/customers/'.$other->id, config('filesystems.disks.local.root'));
        CustomerSchema::use($named);
        $this->assertSame('private/customers/beta', config('filesystems.disks.local.root'));
        CustomerSchema::forget();
        $this->assertSame('private', config('filesystems.disks.local.root'));
    }
}
