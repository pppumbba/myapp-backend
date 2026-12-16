<?php

namespace Tests\Feature;

use App\Models\Chat;
use App\Models\Customer;
use App\Models\Meta;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\ProcurementDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** WhatsApp templates read from Meta and sent from a conversation or a notification; Meta's answers are made up in the Cloud API's shape. */
class WhatsAppTemplatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $agent;

    private int $integration;

    protected function setUp(): void
    {
        parent::setUp();
        Customer::create(['code' => 'shop', 'name' => 'Shop', 'schema_name' => 'cust_shop']);
        $this->agent = User::factory()->create();
        $role = Role::create(['code' => 'inbox', 'name' => 'Inbox']);
        $this->agent->roles()->attach($role->id);
        Http::fake([
            'graph.facebook.com/*/400/message_templates*' => Http::response(['data' => [
                ['name' => 'order_shipped', 'language' => 'en', 'status' => 'APPROVED', 'category' => 'UTILITY', 'components' => [['type' => 'BODY', 'text' => 'Hi {{1}}, order {{2}} is on its way.']]],
                ['name' => 'draft_promo', 'language' => 'en', 'status' => 'PENDING', 'category' => 'MARKETING', 'components' => [['type' => 'BODY', 'text' => 'Sale!']]],
            ]]),
            'graph.facebook.com/*/300/messages' => Http::response(['messaging_product' => 'whatsapp', 'messages' => [['id' => 'wamid.T1']]]),
        ]);
        $this->admin = User::factory()->admin()->create(['name' => 'Ana']);
        Sanctum::actingAs($this->admin);
        $this->postJson('/api/integrations', ['provider' => 'whatsapp', 'settings' => ['phone_number_id' => '300', 'waba_id' => '400', 'country_code' => '976', 'role_id' => (string) $role->id],
            'secrets' => ['access_token' => 'wtok', 'app_secret' => 'shh']])->assertCreated();
        $this->integration = (int) DB::table('integrations')->where('provider', 'whatsapp')->value('id');
    }

    public function test_approved_templates_are_listed_and_sent_from_a_closed_conversation(): void
    {
        DB::table('social_contacts')->insert(['integration_id' => $this->integration, 'platform' => 'whatsapp', 'sender_id' => '97699112233', 'name' => 'Bat',
            'last_incoming_at' => now()->subDays(3), 'created_at' => now(), 'updated_at' => now()]);
        $chat = Chat::create(['type' => Chat::SOCIAL, 'name' => 'Bat', 'social_contact_id' => DB::table('social_contacts')->value('id')]);
        DB::table('social_contacts')->update(['chat_id' => $chat->id]);
        $chat->members()->attach($this->agent->id);

        $this->getJson('/api/integrations/whatsapp')->assertExactJson([['id' => $this->integration, 'name' => 'WhatsApp']]);
        Sanctum::actingAs($this->agent);
        $this->getJson("/api/integrations/{$this->integration}/templates")->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.name', 'order_shipped')->assertJsonPath('0.variables', ['1', '2']);
        $this->postJson("/api/chats/{$chat->id}/template", ['name' => 'order_shipped', 'language' => 'en', 'values' => ['Bat']])->assertUnprocessable();
        $this->postJson("/api/chats/{$chat->id}/template", ['name' => 'order_shipped', 'language' => 'en', 'values' => ['Bat', 'PO-7']])->assertCreated();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/300/messages') && $r['to'] === '97699112233' && $r['type'] === 'template'
            && $r['template'] === ['name' => 'order_shipped', 'language' => ['code' => 'en'], 'components' => [['type' => 'body', 'parameters' => [['type' => 'text', 'text' => 'Bat'], ['type' => 'text', 'text' => 'PO-7']]]]]);
        $this->assertSame('Hi Bat, order PO-7 is on its way.', $chat->messages()->latest('id')->value('body'));

        // Someone not answering this connection, and not a builder, may not read its templates.
        Sanctum::actingAs(User::factory()->create());
        $this->getJson("/api/integrations/{$this->integration}/templates")->assertForbidden();
    }

    public function test_a_notification_sends_a_template_to_the_records_phone_number(): void
    {
        $this->seed(ProcurementDemoSeeder::class);
        $rule = Meta::where('code', 'proc_notify_new_request')->sole();
        $rule->update(['json_config' => [...$rule->json_config, 'whatsapp' => [
            'integration_id' => $this->integration, 'phone_field' => 'title', 'template' => 'order_shipped', 'language' => 'en', 'values' => ['{actor}', '{request_no}'],
        ]]]);

        $this->postJson('/api/metas/'.Meta::where('code', 'proc_request_form')->value('id').'/data', [
            'request_no' => 'PR-W-1', 'title' => '9911 2233', 'item_id' => DB::table('proc_items')->value('id'), 'quantity' => 1, 'status' => 'draft',
        ])->assertCreated();

        Http::assertSent(fn (Request $r) => str_ends_with($r->url(), '/300/messages') && $r['to'] === '97699112233'
            && $r['template']['components'][0]['parameters'] === [['type' => 'text', 'text' => 'Ana'], ['type' => 'text', 'text' => 'PR-W-1']]);
        $chat = Chat::where('type', Chat::SOCIAL)->sole();
        $this->assertSame('+97699112233', $chat->name);
        $this->assertSame('Hi Ana, order PR-W-1 is on its way.', $chat->messages()->value('body'));
    }
}
