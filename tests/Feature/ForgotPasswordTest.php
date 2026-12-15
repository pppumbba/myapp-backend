<?php

namespace Tests\Feature;

use App\Models\User;
use App\Notifications\ResetPasswordLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

/** Forgot password: an emailed link to the Set password page, good for an hour. */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Notification::fake();
    }

    /** @return array{token: string, email: string} the token and email in the link that was emailed */
    private function linkFor(User $user): array
    {
        $query = [];
        Notification::assertSentTo($user, ResetPasswordLink::class, function (ResetPasswordLink $mail) use (&$query) {
            parse_str((string) parse_url($mail->url, PHP_URL_QUERY), $query);

            return str_contains($mail->url, '/set-password?');
        });

        return ['token' => $query['token'], 'email' => $query['email']];
    }

    public function test_the_emailed_link_sets_a_new_password_and_signs_in(): void
    {
        $user = User::factory()->create(['password' => Hash::make('old-password-1')]);

        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();

        $this->postJson('/api/set-password', $this->linkFor($user) + ['password' => 'new-password-1', 'password_confirmation' => 'new-password-1'])
            ->assertOk()
            ->assertJsonStructure(['token', 'user']);
        $this->assertTrue(Hash::check('new-password-1', $user->fresh()->password));
    }

    public function test_an_unknown_email_gets_the_same_answer_and_no_email(): void
    {
        $known = User::factory()->create();

        $answer = $this->postJson('/api/forgot-password', ['email' => $known->email])->assertOk()->json('message');
        $this->postJson('/api/forgot-password', ['email' => 'nobody@example.com'])->assertOk()->assertJson(['message' => $answer]);

        Notification::assertSentTimes(ResetPasswordLink::class, 1);
    }

    public function test_the_link_runs_out_after_an_hour_and_works_once(): void
    {
        $user = User::factory()->create();
        $this->postJson('/api/forgot-password', ['email' => $user->email])->assertOk();
        $link = $this->linkFor($user) + ['password' => 'new-password-1', 'password_confirmation' => 'new-password-1'];

        $this->travel(61)->minutes();
        $this->postJson('/api/set-password', $link)->assertUnprocessable()->assertJsonValidationErrors('token');
        $this->travelBack();

        $this->postJson('/api/set-password', $link)->assertOk();
        $this->postJson('/api/set-password', $link)->assertUnprocessable()->assertJsonValidationErrors('token');
    }
}
