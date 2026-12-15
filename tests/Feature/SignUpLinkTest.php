<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\SignUpLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Signing up with an email: a link emailed to it opens the rest of sign-up. */
class SignUpLinkTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** @return array{email: string, proof: string} what the link emailed to $email carries */
    private function linkFor(string $email): array
    {
        $query = [];
        Notification::assertSentTo(new AnonymousNotifiable, SignUpLink::class, function (SignUpLink $mail, array $channels, AnonymousNotifiable $to) use ($email, &$query) {
            if (($to->routes['mail'] ?? null) !== $email) {
                return false;
            }
            parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $query);

            return str_contains($mail->url, '/register?');
        });

        return ['email' => $query['email'], 'proof' => $query['proof']];
    }

    /** @return array<string, string> */
    private function account(string $email, ?string $proof): array
    {
        return ['name' => 'New Person', 'email' => $email, 'password' => 'secret-pass-123', 'password_confirmation' => 'secret-pass-123', 'email_proof' => (string) $proof];
    }

    public function test_the_emailed_link_lets_the_account_be_made(): void
    {
        $this->postJson('/api/register/link', ['email' => 'new@example.com'])->assertOk();
        $link = $this->linkFor('new@example.com');

        $this->postJson('/api/register', $this->account($link['email'], $link['proof']))->assertCreated();
        $this->assertNotNull(User::where('email', 'new@example.com')->value('email_verified_at'));
    }

    public function test_no_account_without_the_links_proof_for_that_email(): void
    {
        $this->postJson('/api/register', $this->account('new@example.com', null))->assertUnprocessable()->assertJsonValidationErrors('email_proof');
        $this->postJson('/api/register', $this->account('new@example.com', 'forged'))->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->postJson('/api/register/link', ['email' => 'mine@example.com'])->assertOk();
        $this->postJson('/api/register', $this->account('other@example.com', $this->linkFor('mine@example.com')['proof']))
            ->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertSame(0, User::whereIn('email', ['new@example.com', 'other@example.com'])->count());
    }

    public function test_the_link_runs_out_and_a_new_one_waits_a_minute(): void
    {
        $this->postJson('/api/register/link', ['email' => 'new@example.com'])->assertOk();
        $this->postJson('/api/register/link', ['email' => 'new@example.com'])->assertStatus(429);
        $link = $this->linkFor('new@example.com');

        $this->travel(61)->minutes();
        $this->postJson('/api/register', $this->account($link['email'], $link['proof']))->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/register/link', ['email' => 'new@example.com'])->assertOk();
    }

    public function test_an_email_with_an_account_gets_no_link(): void
    {
        $user = User::factory()->create();

        $this->postJson('/api/register/link', ['email' => $user->email])->assertUnprocessable()->assertJsonValidationErrors('email');
        Notification::assertNothingSent();
    }
}
