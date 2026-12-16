<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * The integrations a company can switch on (one Provider each) and the ones it has: its own SMS
 * gateway and email sender take over from the platform's (.env) while switched on; chat ones post
 * the queued rows of chat_posts. Written by the team only: there is no way to add a provider
 * from the app.
 */
class Integrations
{
    /** @var list<class-string<Provider>> */
    public const PROVIDERS = [
        Telegram::class,
        Slack::class,
        MicrosoftTeams::class,
        Discord::class,
        GoogleChat::class,
        Mattermost::class,
        TwilioSms::class,
        HttpSms::class,
        UnitelSms::class,
        MobicomSms::class,
        SkytelSms::class,
        GMobileSms::class,
        OndoSms::class,
        SmtpEmail::class,
        ResendEmail::class,
        GoogleSheets::class,
        Claude::class,
        OpenAiCompatible::class,
        KhanBank::class,
        GolomtBank::class,
        TdbBank::class,
        QPay::class,
        GolomtPay::class,
        MonPay::class,
        EBarimt::class,
        MetaMessaging::class,
        Viber::class,
        WhatsApp::class,
        Figma::class,
        Canva::class,
    ];

    /** @return array<string, Provider> by key */
    public static function providers(): array
    {
        static $providers = null;

        return $providers ??= collect(self::PROVIDERS)->map(fn (string $class) => new $class)->keyBy(fn (Provider $p) => $p->key())->all();
    }

    public static function provider(?string $key): ?Provider
    {
        return $key === null ? null : (self::providers()[$key] ?? null);
    }

    /**
     * The company's switched-on integration of this kind (the first made, if several), or null when
     * it has none and the platform's own setup is used.
     */
    public static function active(string $kind): ?Integration
    {
        $keys = collect(self::providers())->filter(fn (Provider $p) => $p->kind() === $kind)->keys()->all();
        if ($keys === [] || ! Schema::hasTable('integrations')) {
            return null;
        }

        return Integration::whereIn('provider', $keys)->where('is_active', true)->orderBy('id')->first();
    }

    /**
     * The company's SMS integration for this number: its operator's own one when that is switched
     * on (MongolianOperator), else the first other one switched on, else null (the platform's).
     *
     * @param  Collection<int, Integration>|null  $active  the SMS integrations switched on, by id, when already read
     */
    public static function smsFor(string $to, ?Collection $active = null): ?Integration
    {
        $active ??= self::allActive('sms');
        $operator = MongolianOperator::operatorOfAny($to);
        $own = fn (Integration $i) => $i->provider() instanceof MongolianOperator;

        return ($operator ? $active->first(fn (Integration $i) => $own($i) && $i->provider()->operator() === $operator) : null)
            ?? $active->first(fn (Integration $i) => ! $own($i));
    }

    /** @return Collection<int, Integration> every integration of this kind switched on, by id */
    public static function allActive(string $kind): Collection
    {
        $keys = collect(self::providers())->filter(fn (Provider $p) => $p->kind() === $kind)->keys()->all();
        if ($keys === [] || ! Schema::hasTable('integrations')) {
            return new Collection;
        }

        return Integration::whereIn('provider', $keys)->where('is_active', true)->orderBy('id')->get();
    }
}
