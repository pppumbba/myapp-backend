<?php

namespace Tests\Feature;

use App\Models\Meta;
use App\Support\DefaultMetas;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DefaultMetasTest extends TestCase
{
    use RefreshDatabase;

    /** A new customer: migrations made these metas here, but a schema built from the structure file has none. */
    protected function setUp(): void
    {
        parent::setUp();
        $codes = array_column(array_column(json_decode((string) file_get_contents(config('customers.default_metas_file')), true)['metas'], 'meta'), 'code');
        Meta::whereIn('code', $codes)->get()->each->delete();
    }

    public function test_the_default_apps_install_with_their_screens_and_menus_that_point_at_them(): void
    {
        $result = DefaultMetas::install();

        $this->assertSame([], $result['warnings']);
        $package = json_decode((string) file_get_contents(config('customers.default_metas_file')), true);
        $this->assertSame(count($package['metas']), $result['metas']);
        foreach (config('customers.default_apps') as $code) {
            $this->assertTrue(Meta::where('code', $code)->exists(), "{$code} is installed");
        }

        // The apps' menus point at the screens installed here, not at the ids of the database the file came from.
        $screenIds = DB::table('metas')->where('code', 'like', 'screen_%')->pluck('id')->all();
        // An app's menu items are its params, each opening a screen (ref_meta_id).
        $appIds = Meta::whereIn('code', config('customers.default_apps'))->pluck('id');
        $menuIds = DB::table('meta_params')->whereIn('main_meta_id', $appIds)->whereNotNull('ref_meta_id')->pluck('ref_meta_id')->map(fn ($id) => (int) $id)->all();
        $this->assertNotEmpty($menuIds);
        $this->assertSame([], array_values(array_diff($menuIds, $screenIds)));
    }

    public function test_installing_again_keeps_what_is_there(): void
    {
        DefaultMetas::install();
        $count = Meta::count();

        $this->assertSame(0, DefaultMetas::install()['metas']);
        $this->assertSame($count, Meta::count());
    }
}
