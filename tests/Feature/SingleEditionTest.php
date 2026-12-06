<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Notifications\SetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** The single edition (APP_SINGLE): no signing up; administrators add people, who set their own password. */
class SingleEditionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['customers.single' => true]);
        Notification::fake();
    }

    private function admin(): User
    {
        $user = User::factory()->create();
        $user->roles()->attach(Role::firstOrCreate(['code' => Role::ADMIN], ['name' => 'Administrator'])->id);

        return $user;
    }

    /** The link the person was emailed. */
    private function linkFor(User $user): string
    {
        $url = '';
        Notification::assertSentTo($user, SetPasswordLink::class, function (SetPasswordLink $mail) use (&$url) {
            $url = $mail->url;

            return true;
        });

        return $url;
    }

    public function test_no_one_can_sign_up_make_or_join_a_customer(): void
    {
        $this->postJson('/api/register', ['name' => 'New', 'email' => 'new@example.com', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'])
            ->assertForbidden();
        $this->assertSame(0, User::where('email', 'new@example.com')->count());
        $this->getJson('/api/auth/providers')->assertOk()->assertJson(['register' => false, 'single' => true]);

        Sanctum::actingAs($this->admin());
        $this->postJson('/api/customers', ['name' => 'Another'])->assertForbidden();
        $this->postJson('/api/customers/join', ['code' => 'ABCD2345'])->assertForbidden();
        $this->postJson('/api/customer/invites', ['role_ids' => []])->assertForbidden();
    }

    public function test_an_admin_adds_a_person_who_sets_a_password_and_signs_in(): void
    {
        $clerk = Role::create(['code' => 'clerk', 'name' => 'Clerk']);
        Sanctum::actingAs($this->admin());

        $res = $this->postJson('/api/users', ['name' => 'Saraa', 'email' => ' Saraa@Example.com ', 'role_ids' => [$clerk->id]])
            ->assertCreated()
            ->assertJsonPath('user.email', 'saraa@example.com')
            ->assertJsonPath('user.roles.0.code', 'clerk')
            ->assertJsonPath('email_sent', true);
        $this->assertNull($res->json('link'));
        $person = User::where('email', 'saraa@example.com')->firstOrFail();
        $this->assertTrue($person->isIn($this->testCustomer));

        // Their link sets the password and signs them in, into the one customer.
        parse_str((string) parse_url($this->linkFor($person), PHP_URL_QUERY), $query);
        $this->assertSame('saraa@example.com', $query['email']);
        $this->postJson('/api/set-password', ['token' => $query['token'], 'email' => $query['email'], 'password' => 'a-good-pass-1', 'password_confirmation' => 'a-good-pass-1'])
            ->assertOk()
            ->assertJsonPath('customers.0.code', 'test')
            ->assertJsonStructure(['token']);
        $this->assertNotNull($person->fresh()->email_verified_at);
        $this->postJson('/api/login', ['email' => 'saraa@example.com', 'password' => 'a-good-pass-1'])->assertOk();

        // A link works once.
        $this->postJson('/api/set-password', ['token' => $query['token'], 'email' => $query['email'], 'password' => 'another-pass-2', 'password_confirmation' => 'another-pass-2'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('token');
    }

    public function test_someone_already_here_is_refused_and_a_new_link_can_be_sent(): void
    {
        Sanctum::actingAs($this->admin());
        $here = User::factory()->create(['email' => 'here@example.com']);

        $this->postJson('/api/users', ['name' => 'Here', 'email' => 'here@example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson("/api/users/{$here->id}/password-link")->assertOk()->assertJsonPath('email_sent', true);
        Notification::assertSentTo($here, SetPasswordLink::class);
    }

    public function test_someone_not_in_the_customer_cannot_sign_in(): void
    {
        $outside = User::factory()->outside()->create(['email' => 'out@example.com', 'password' => 'their-pass-1']);

        $this->postJson('/api/login', ['email' => 'out@example.com', 'password' => 'their-pass-1'])->assertForbidden();

        // Added by an administrator, they can.
        Sanctum::actingAs($this->admin());
        $this->postJson('/api/users', ['name' => 'Out', 'email' => 'out@example.com'])->assertCreated();
        $this->assertTrue($outside->fresh()->isIn($this->testCustomer));
        $this->postJson('/api/login', ['email' => 'out@example.com', 'password' => 'their-pass-1'])->assertOk();
    }

    public function test_only_admins_add_people(): void
    {
        Sanctum::actingAs(User::factory()->create());

        $this->postJson('/api/users', ['name' => 'X', 'email' => 'x@example.com'])->assertForbidden();
        $this->assertSame(0, User::where('email', 'x@example.com')->count());
    }

    public function test_in_the_many_customer_edition_an_account_elsewhere_gets_an_invite_code_instead(): void
    {
        config(['customers.single' => false]);
        User::factory()->outside()->create(['email' => 'elsewhere@example.com']);
        Sanctum::actingAs($this->admin());

        $this->postJson('/api/users', ['name' => 'E', 'email' => 'elsewhere@example.com'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/users', ['name' => 'Brand new', 'email' => 'brandnew@example.com'])->assertCreated();
    }
}
