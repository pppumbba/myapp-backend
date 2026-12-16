<?php

namespace App\Jobs;

use App\Jobs\Middleware\InCustomer;
use App\Mail\NotificationMail;
use App\Models\User;
use App\Models\UserNotification;
use App\Support\CustomerSchema;
use App\Support\Integrations\EmailProvider;
use App\Support\Integrations\Integrations;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Emails notifications that Notifier queued for email (email_status 'queued'), one mail per
 * person, and marks each sent or failed. They go out through the company's own email integration
 * (from its address) when it has one switched on, else through the platform's mailer. A row that is no longer queued is skipped, so a job
 * run twice doesn't mail twice.
 */
class SendNotificationEmail implements ShouldQueue
{
    use Queueable;

    /** @param  list<int>  $ids  user_notifications rows */
    /** The customer the notifications belong to: the job runs inside it (InCustomer). */
    public ?int $customerId;

    public function __construct(public array $ids)
    {
        $this->customerId = CustomerSchema::current()?->id;
    }

    /** @return list<object> */
    public function middleware(): array
    {
        return [new InCustomer];
    }

    public function handle(): void
    {
        $rows = UserNotification::whereIn('id', $this->ids)->where('email_status', 'queued')->get();
        $users = User::whereIn('id', $rows->pluck('user_id')->unique())->get()->keyBy('id');
        $via = Integrations::active('email');
        $provider = $via?->provider();
        $own = $via && $provider instanceof EmailProvider;

        foreach ($rows as $row) {
            $user = $users->get($row->user_id);
            try {
                if (! $user?->email) {
                    throw new \RuntimeException('This person has no email address.');
                }
                $mail = (new NotificationMail($row))->locale($user->locale ?: config('app.locale'));
                if ($own) {
                    $via->track(function () use ($provider, $via, $mail, $user) {
                        $from = $provider->from($via);
                        $provider->mailer($via)->to($user->email)->send($mail->from($from->address, $from->name));
                    });
                } else {
                    Mail::to($user->email)->send($mail);
                }
                $row->forceFill(['email_status' => 'sent', 'email_error' => null, 'emailed_at' => now()])->save();
            } catch (Throwable $e) {
                report($e);
                $row->forceFill(['email_status' => 'failed', 'email_error' => Str::limit($e->getMessage(), 250)])->save();
            }
        }
    }
}
