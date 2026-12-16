<?php

namespace Tests\Feature;

use App\Models\DesignImport;
use App\Models\Integration;
use App\Models\Meta;
use App\Models\MetaParam;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Figma and Canva: pictures kept from them, a Figma frame as a drawing, Canva's sign-in and a
 * brand template filled from a record. The services' answers are made up, shaped as their API
 * references show.
 */
class DesignImportsTest extends TestCase
{
    use RefreshDatabase;

    /** A 1×1 PNG. */
    private string $png;

    /** What a rendered Figma frame looks like now (Refresh gets the next one). */
    private string $rendered;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Sleep::fake();
        Sanctum::actingAs(User::factory()->admin()->create());
        $this->png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==');
        $this->rendered = $this->png;
        Http::fake([
            'api.figma.com/v1/me' => Http::response(['handle' => 'Designer']),
            'api.figma.com/v1/files/AbCdEf12345/nodes*' => Http::response(['nodes' => ['1:2' => ['document' => $this->frameNode()]]]),
            'api.figma.com/v1/files/AbCdEf12345/images' => Http::response(['meta' => ['images' => ['ref1' => 'https://files.example/fill.png']]]),
            'api.figma.com/v1/files/AbCdEf12345*' => Http::response(['name' => 'Brand', 'document' => ['children' => [['name' => 'Page 1', 'children' => [
                ['id' => '1:2', 'name' => 'Hero', 'type' => 'FRAME', 'absoluteBoundingBox' => ['x' => 0, 'y' => 0, 'width' => 1440, 'height' => 900]],
                ['id' => '1:9', 'name' => 'Note', 'type' => 'TEXT', 'absoluteBoundingBox' => ['x' => 0, 'y' => 0, 'width' => 10, 'height' => 10]],
            ]]]]]),
            'api.figma.com/v1/images/AbCdEf12345*' => fn (Request $r) => Http::response(['images' => collect(explode(',', (string) ($r->data()['ids'] ?? '')))->mapWithKeys(fn ($id) => [$id => 'https://files.example/render/'.str_replace(':', '-', $id).'.png'])->all()]),
            'files.example/*' => fn () => Http::response($this->rendered, 200, ['Content-Type' => 'image/png']),
            'api.canva.com/rest/v1/oauth/token' => fn (Request $r) => Http::response(['access_token' => 'access-'.($r->data()['grant_type'] ?? ''), 'refresh_token' => 'refresh-next', 'expires_in' => 14400]),
            'api.canva.com/rest/v1/users/me/profile' => Http::response(['profile' => ['display_name' => 'Brand team']]),
            'api.canva.com/rest/v1/designs*' => Http::response(['items' => [['id' => 'DAF123', 'title' => 'Poster', 'page_count' => 2, 'thumbnail' => ['url' => 'https://files.example/t.png'], 'urls' => ['edit_url' => 'https://www.canva.com/design/DAF123/edit']]]]),
            'api.canva.com/rest/v1/exports' => Http::response(['job' => ['id' => 'ex1', 'status' => 'in_progress']]),
            'api.canva.com/rest/v1/exports/ex1' => Http::response(['job' => ['id' => 'ex1', 'status' => 'success', 'urls' => ['https://files.example/export/page1.png']]]),
            'api.canva.com/rest/v1/brand-templates/BT1/dataset' => Http::response(['dataset' => ['supplier' => ['type' => 'text'], 'note' => ['type' => 'text'], 'chart' => ['type' => 'chart']]]),
            'api.canva.com/rest/v1/autofills' => Http::response(['job' => ['id' => 'af1', 'status' => 'in_progress']]),
            'api.canva.com/rest/v1/autofills/af1' => Http::response(['job' => ['id' => 'af1', 'status' => 'success', 'result' => ['type' => 'create_design', 'design' => ['id' => 'DAF999', 'urls' => ['edit_url' => 'https://www.canva.com/design/DAF999/edit']]]]]),
        ]);
    }

    private function frameNode(): array
    {
        return [
            'id' => '1:2', 'name' => 'Card', 'type' => 'FRAME', 'absoluteBoundingBox' => ['x' => 100, 'y' => 200, 'width' => 320, 'height' => 200],
            'fills' => [['type' => 'SOLID', 'color' => ['r' => 1, 'g' => 1, 'b' => 1, 'a' => 1]]], 'cornerRadius' => 12, 'clipsContent' => true,
            'children' => [
                ['id' => '1:3', 'name' => 'Title', 'type' => 'TEXT', 'characters' => 'Hello', 'absoluteBoundingBox' => ['x' => 116, 'y' => 216, 'width' => 200, 'height' => 24],
                    'fills' => [['type' => 'SOLID', 'color' => ['r' => 0, 'g' => 0, 'b' => 0, 'a' => 1]]], 'style' => ['fontSize' => 20, 'fontWeight' => 600, 'textAlignHorizontal' => 'CENTER', 'lineHeightPx' => 24],
                    'constraints' => ['horizontal' => 'LEFT_RIGHT', 'vertical' => 'TOP']],
                ['id' => '1:4', 'name' => 'Box', 'type' => 'RECTANGLE', 'absoluteBoundingBox' => ['x' => 116, 'y' => 250, 'width' => 40, 'height' => 40],
                    'fills' => [['type' => 'SOLID', 'color' => ['r' => 1, 'g' => 0, 'b' => 0, 'a' => 1], 'opacity' => 0.5]], 'cornerRadius' => 4],
                ['id' => '1:5', 'name' => 'Logo', 'type' => 'VECTOR', 'absoluteBoundingBox' => ['x' => 300, 'y' => 250, 'width' => 24, 'height' => 24]],
                ['id' => '1:6', 'name' => 'Photo', 'type' => 'RECTANGLE', 'absoluteBoundingBox' => ['x' => 200, 'y' => 250, 'width' => 80, 'height' => 60],
                    'fills' => [['type' => 'IMAGE', 'imageRef' => 'ref1', 'scaleMode' => 'FILL']]],
            ],
        ];
    }

    private function figma(): int
    {
        return $this->postJson('/api/integrations', ['provider' => 'figma', 'secrets' => ['access_token' => 'figd_test']])->assertCreated()->json('id');
    }

    private function canva(bool $connected = true): Integration
    {
        $id = $this->postJson('/api/integrations', ['provider' => 'canva', 'settings' => ['client_id' => 'OC-abc'], 'secrets' => ['client_secret' => 'shh']])->assertCreated()->json('id');
        $integration = Integration::find($id);
        if ($connected) {
            $integration->forceFill(['secrets' => [...$integration->secrets, 'refresh_token' => 'refresh-first']])->save();
        }

        return $integration;
    }

    public function test_a_figma_frame_is_listed_kept_served_and_refreshed_at_the_same_address(): void
    {
        $figma = $this->figma();
        $this->postJson("/api/integrations/{$figma}/test")->assertOk()->assertJsonPath('message', 'Signed in to Figma as Designer.');

        $this->postJson('/api/design/figma/frames', ['integration_id' => $figma, 'link' => 'https://www.figma.com/design/AbCdEf12345/Brand?node-id=1-2&t=x'])->assertOk()
            ->assertJsonPath('file_key', 'AbCdEf12345')->assertJsonPath('node_id', '1:2')->assertJsonPath('name', 'Brand')
            ->assertJsonCount(1, 'frames')->assertJsonPath('frames.0.name', 'Hero')->assertJsonPath('frames.0.thumbnail', 'https://files.example/render/1-2.png');
        $this->postJson('/api/design/figma/frames', ['integration_id' => $figma, 'link' => 'https://example.com/x'])->assertUnprocessable();

        $picture = $this->postJson('/api/design-imports', ['integration_id' => $figma, 'source_key' => 'AbCdEf12345', 'source_node' => '1:2', 'name' => 'Hero', 'format' => 'png', 'scale' => 2])
            ->assertCreated()->assertJsonPath('width', 1)->assertJsonPath('mime', 'image/png')->json();
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/v1/images/AbCdEf12345') && $r->data()['ids'] === '1:2' && $r->data()['scale'] == 2 && $r->header('X-Figma-Token') === ['figd_test']);
        $this->assertMatchesRegularExpression('~/api/design-images/[\w-]+/'.$picture['uid'].'$~', $picture['url']);
        $path = (string) parse_url($picture['url'], PHP_URL_PATH);

        $this->get($path)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->get(str_replace($picture['uid'], str_repeat('x', 40), $path))->assertNotFound();
        $this->get(preg_replace('~design-images/[\w-]+/~', 'design-images/nobody/', $path))->assertNotFound();

        $this->rendered = (string) base64_decode('R0lGODlhAQABAAAAACw=');
        $this->postJson("/api/design-imports/{$picture['id']}/refresh")->assertOk()->assertJsonPath('mime', 'image/gif')->assertJsonPath('uid', $picture['uid']);
        $this->assertCount(1, Storage::disk('local')->files('design-imports'));

        $this->deleteJson("/api/design-imports/{$picture['id']}")->assertNoContent();
        $this->assertSame([], Storage::disk('local')->files('design-imports'));
    }

    public function test_a_figma_frame_becomes_a_drawing_with_its_vectors_and_image_fills_kept_as_pictures(): void
    {
        $figma = $this->figma();

        $drawing = $this->postJson('/api/design/figma/drawing', ['integration_id' => $figma, 'link' => 'https://www.figma.com/file/AbCdEf12345/Brand?node-id=1-2'])->assertOk()->json('drawing');

        $this->assertSame(['w' => 320, 'h' => 200, 'fill' => '#ffffff', 'radius' => 12, 'clip' => true], array_intersect_key($drawing, array_flip(['w', 'h', 'fill', 'radius', 'clip'])));
        [$title, $box, $logo, $photo] = $drawing['shapes'];
        $this->assertEquals(['type' => 'text', 'text' => 'Hello', 'x' => 16, 'y' => 16, 'fontSize' => 20, 'fontWeight' => 600, 'align' => 'center', 'lineHeight' => 1.2, 'ch' => 'stretch'],
            array_intersect_key($title, array_flip(['type', 'text', 'x', 'y', 'fontSize', 'fontWeight', 'align', 'lineHeight', 'ch'])));
        $this->assertSame(['type' => 'rect', 'fill' => 'rgba(255, 0, 0, 0.5)', 'radius' => 4], array_intersect_key($box, array_flip(['type', 'fill', 'radius'])));
        $this->assertSame('image', $logo['type']);
        $this->assertSame('image', $photo['type']);
        $this->assertSame('cover', $photo['fit']);
        $this->assertSame(2, DesignImport::count());
        $this->assertStringContainsString('/api/design-images/', $logo['src']);
        $this->assertSame(DesignImport::where('source_node', 'fill:ref1')->first()->url(), $photo['src']);
        // The vector was rendered with the other pictures in one call.
        Http::assertSentCount(5);
    }

    public function test_canva_signs_in_keeps_its_rotating_token_and_exports_a_design_page(): void
    {
        $canva = $this->canva(false);
        $this->assertSame(url('/api/canva/callback'), $canva->setting('redirect_url'));

        $url = $this->postJson("/api/integrations/{$canva->id}/connect")->assertOk()->json('url');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $this->assertStringStartsWith('https://www.canva.com/api/oauth/authorize?', $url);
        $this->assertSame(['OC-abc', 's256'], [$query['client_id'], $query['code_challenge_method']]);

        $this->get('/api/canva/callback?code=c0de&state='.$query['state'])->assertRedirectContains('/admin/integrations?connected='.$canva->id);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth/token') && $r['grant_type'] === 'authorization_code' && $r['code'] === 'c0de' && strlen($r['code_verifier']) === 96
            && $r->header('Authorization') === ['Basic '.base64_encode('OC-abc:shh')]);
        $canva->refresh();
        $this->assertSame('refresh-next', $canva->secret('refresh_token'));
        $this->assertSame('Brand team', $canva->setting('connected_as'));
        $this->get('/api/canva/callback?code=c0de&state='.$query['state'])->assertRedirectContains('connect_error=');

        // Editing the fields keeps the sign-in.
        $this->putJson("/api/integrations/{$canva->id}", ['name' => 'Canva', 'settings' => ['client_id' => 'OC-abc']])->assertOk();
        $this->assertSame('refresh-next', $canva->fresh()->secret('refresh_token'));

        Cache::flush();
        $this->getJson("/api/design/canva/{$canva->id}/designs?query=post")->assertOk()->assertJsonPath('items.0.id', 'DAF123')->assertJsonPath('items.0.pages', 2);
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/oauth/token') && $r['grant_type'] === 'refresh_token' && $r['refresh_token'] === 'refresh-next');

        $this->postJson('/api/design-imports', ['integration_id' => $canva->id, 'source_key' => 'DAF123', 'source_node' => '2', 'name' => 'Poster', 'format' => 'png'])
            ->assertCreated()->assertJsonPath('provider', 'canva')->assertJsonPath('format', 'png');
        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/exports') && $r['design_id'] === 'DAF123' && $r['format'] === ['type' => 'png', 'pages' => [2]]);
    }

    public function test_a_canva_template_is_filled_from_a_record_and_kept_in_its_file_field(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        $form = Meta::where('code', 'proc_order_form')->first();
        MetaParam::create(['main_meta_id' => $form->id, 'field_path' => 'poster', 'param_name' => 'poster', 'label_name' => 'Poster', 'data_type' => 'singlefile', 'order_number' => 99, 'is_show' => true]);
        $order = (int) DB::table('proc_purchase_orders')->value('id');
        DB::table('proc_purchase_orders')->where('id', $order)->update(['notes' => 'Deliver to gate 2']);
        $canva = $this->canva();
        $form->forceFill(['json_config' => [...($form->json_config ?? []), 'canva' => [
            'integration_id' => $canva->id, 'template_id' => 'BT1', 'template_name' => 'Order poster', 'format' => 'png', 'file_field' => 'poster',
            'fields' => ['supplier' => 'supplier_id', 'note' => 'notes', 'chart' => 'notes'],
        ]]])->save();

        $answer = $this->postJson("/api/metas/{$form->id}/records/{$order}/canva")->assertCreated()
            ->assertJsonPath('design_url', 'https://www.canva.com/design/DAF999/edit')->assertJsonPath('content.file_extension', 'png')->json();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/v1/autofills') && $r['brand_template_id'] === 'BT1'
            && json_decode($r->body(), true)['data']['note'] === ['type' => 'text', 'text' => 'Deliver to gate 2'] && (json_decode($r->body(), true)['data']['supplier']['type'] ?? null) === 'text' && ! isset(json_decode($r->body(), true)['data']['chart']));
        $this->assertTrue(DB::table('content_map')->where('content_id', $answer['content']['id'])->where('record_id', $order)->exists());

        // Again: the single-file field keeps only the newest.
        $this->postJson("/api/metas/{$form->id}/records/{$order}/canva")->assertCreated();
        $this->assertSame(1, DB::table('content_map')->where('workflow_meta_id', $form->id)->where('record_id', $order)->count());
    }
}
