<?php

namespace App\Support\Integrations;

use App\Models\Integration;
use App\Support\Sms;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Text messages through one Mongolian operator's own gateway, with the company's own contract
 * with it (UnitelSms, MobicomSms, SkytelSms, GMobileSms, OndoSms). Each gateway delivers only
 * to its own subscribers, so each is its own integration: several can be on at once, and a
 * number goes to the one of its operator by the national numbering plan (Integrations::smsFor).
 * They allow calls only from the server addresses registered with them, and none returns
 * delivery reports or message ids. Their shapes follow the operators' manuals as the open-source
 * mn-sms package describes them (unverified against a live account).
 */
abstract class MongolianOperator extends Provider implements SmsProvider
{
    public const OPERATORS = ['unitel' => 'Unitel', 'mobicom' => 'Mobicom', 'skytel' => 'Skytel', 'gmobile' => 'G-Mobile', 'ondo' => 'ONDO'];

    /**
     * Number blocks per operator, as [first, last] of the 8-digit number (CRC numbering plan,
     * 2026). Numbers moved by number portability are not followed.
     */
    private const RANGES = [
        'unitel' => [[80000000, 80999999], [86000000, 86999999], [88000000, 88999999], [89000000, 89999999], [50000000, 50499999], [55000000, 55499999]],
        'mobicom' => [[99000000, 99999999], [95000000, 95999999], [94000000, 94999999], [85000000, 85999999], [50500000, 50999999], [55500000, 55999999]],
        'skytel' => [[91000000, 91999999], [90000000, 90999999], [96000000, 96999999], [69000000, 69099999], [69600000, 69699999], [69900000, 69999999]],
        'gmobile' => [[98000000, 98199999], [98800000, 98999999], [93000000, 93199999], [97000000, 97199999], [83000000, 83199999], [87000000, 87119999]],
        'ondo' => [[60000000, 60509999], [60600000, 60709999], [66000000, 66199999], [66600000, 66699999], [66900000, 66999999], [81810000, 81819999]],
    ];

    /** This operator's code in OPERATORS. */
    abstract public function operator(): string;

    /** Sends one piece (at most maxLength() characters) to an 8-digit number of this operator, or stops with an exception. */
    abstract protected function deliver(Integration $integration, string $number, string $text): void;

    /** The most characters a message takes (the gateway doesn't split longer ones), or null for no limit. */
    protected function maxLength(): ?int
    {
        return null;
    }

    public function key(): string
    {
        return 'sms_'.$this->operator();
    }

    public function kind(): string
    {
        return 'sms';
    }

    public function label(): string
    {
        return self::OPERATORS[$this->operator()];
    }

    /** One of each operator is used at a time, beside each other and beside one general SMS gateway. */
    public function group(): string
    {
        return $this->key();
    }

    public function testTo(): ?array
    {
        return ['label' => 'Phone number', 'placeholder' => '', 'required' => true];
    }

    public function test(Integration $integration, ?string $to): string
    {
        Sms::send((string) $to, __('Test message from :app.', ['app' => config('app.name')]), $integration);

        return __('Sent through :operator. Its gateway took it; it doesn’t say whether the phone got it.', ['operator' => $this->label()]);
    }

    public function send(Integration $integration, string $to, string $text): ?string
    {
        $number = self::local($to);
        $operator = self::operatorOf($number);
        throw_unless($operator === $this->operator(), RuntimeException::class, $operator
            ? __(':number is a :other number; :operator delivers only to its own.', ['number' => $to, 'other' => self::OPERATORS[$operator], 'operator' => $this->label()])
            : __(':number is not on a Mongolian operator’s numbers.', ['number' => $to]));

        foreach ($this->maxLength() ? self::parts($text, $this->maxLength()) : [$text] as $part) {
            $this->deliver($integration, $number, $part);
        }

        // No gateway gives a message id.
        return null;
    }

    /** A phone number as its 8 digits (without +976), or an exception when it isn't a Mongolian one. */
    public static function local(string $to): string
    {
        $digits = preg_replace('/\D/', '', $to);
        if (strlen($digits) === 13 && str_starts_with($digits, '00976')) {
            $digits = substr($digits, 5);
        } elseif (strlen($digits) === 11 && str_starts_with($digits, '976')) {
            $digits = substr($digits, 3);
        }
        throw_unless(strlen($digits) === 8, RuntimeException::class, __(':number is not a Mongolian phone number.', ['number' => $to]));

        return $digits;
    }

    /** The operator whose block an 8-digit number is in, or null. */
    public static function operatorOf(string $number): ?string
    {
        $n = (int) $number;
        foreach (self::RANGES as $operator => $ranges) {
            foreach ($ranges as [$first, $last]) {
                if ($n >= $first && $n <= $last) {
                    return $operator;
                }
            }
        }

        return null;
    }

    /** The operator of any phone number, or null when it isn't a Mongolian one. */
    public static function operatorOfAny(string $to): ?string
    {
        try {
            return self::operatorOf(self::local($to));
        } catch (RuntimeException) {
            return null;
        }
    }

    /**
     * The address fields, trimmed and without a trailing slash, with an error for one that
     * isn't http(s).
     *
     * @param  array<string, string|null>  $settings
     * @param  list<string>  $keys
     * @return array{0: array<string, string|null>, 1: array<string, string>}
     */
    protected static function addresses(array $settings, array $keys): array
    {
        $errors = [];
        foreach ($keys as $key) {
            $settings[$key] = rtrim(trim((string) ($settings[$key] ?? '')), '/') ?: null;
            if ($settings[$key] && ! preg_match('#^https?://[^\s/]+#i', $settings[$key])) {
                $errors["settings.{$key}"] = __('An address starts with http:// or https://.');
            }
        }

        return [$settings, $errors];
    }

    /** @return list<string> the text in pieces of at most $length characters, cut at spaces where it can */
    protected static function parts(string $text, int $length): array
    {
        $parts = [];
        while (mb_strlen($text) > $length) {
            $cut = mb_strrpos(mb_substr($text, 0, $length), ' ') ?: $length;
            $parts[] = rtrim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }

        return [...$parts, $text];
    }

    protected function call(callable $send): Response
    {
        try {
            return $send();
        } catch (ConnectionException) {
            throw new RuntimeException(__(':operator’s gateway did not answer. It may not allow this server’s address, or it may be down.', ['operator' => $this->label()]));
        }
    }

    /** What the gateway answered, short, for the error. */
    protected function said(Response $response): string
    {
        $body = trim(strip_tags($response->body()));

        return $body === '' ? 'HTTP '.$response->status() : Str::limit($body, 200);
    }

    protected function setting(Integration $integration, string $key, string $default = ''): string
    {
        return trim((string) ($integration->setting($key) ?? '')) ?: $default;
    }
}
